<?php
// ARCO · base comum da API (ligação, tabelas, sessões, limites, email). PHP 7.4+.
ini_set('display_errors', '0');
date_default_timezone_set('Europe/Lisbon');

const MAX_MEMBROS = 10;
const MAX_FICHEIRO = 26214400; // 25 MB
const SESSAO_DIAS = 14;

class Erro extends Exception {
  public $http; public $tipo;
  function __construct(string $m, int $http = 400, string $tipo = '') { parent::__construct($m); $this->http = $http; $this->tipo = $tipo; }
}

function cfg(string $k): string {
  static $c = null;
  if ($c === null) {
    $f = __DIR__ . '/config.php';
    $c = is_file($f) ? require $f : [];
    if (!is_array($c)) $c = [];
  }
  return (string)($c[$k] ?? '');
}

function db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  if (cfg('db_name') === '' || cfg('db_user') === '') throw new Erro('Falta preencher o ficheiro api/config.php.', 503, 'config');
  // aceita «servidor», «servidor:3307» ou «servidor:/caminho/mysql.sock», como o DB_HOST do WordPress
  $h = explode(':', cfg('db_host'), 2);
  $onde = 'host=' . $h[0];
  if (($h[1] ?? '') !== '') $onde = $h[1][0] === '/' ? 'unix_socket=' . $h[1] : $onde . ';port=' . (int)$h[1];
  $pdo = new PDO('mysql:' . $onde . ';dbname=' . cfg('db_name') . ';charset=utf8mb4', cfg('db_user'), cfg('db_pass'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
  ]);
  $pdo->exec("SET time_zone = '+00:00', sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
  return $pdo;
}
function run(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function one(string $sql, array $p = []): ?array { $r = run($sql, $p)->fetch(); return $r ?: null; }

function criar_tabelas(): void {
  $fim = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
  $T = [
    "CREATE TABLE IF NOT EXISTS artists (
      id CHAR(36) PRIMARY KEY, slug VARCHAR(80) NOT NULL UNIQUE, name VARCHAR(80) NOT NULL,
      discipline VARCHAR(200) NOT NULL DEFAULT '', photo VARCHAR(1000) NOT NULL DEFAULT '',
      bio_short TEXT NOT NULL, bio_lead TEXT NOT NULL, bio_long MEDIUMTEXT NOT NULL,
      agent_name VARCHAR(200) NOT NULL DEFAULT '', agent_email VARCHAR(200) NOT NULL DEFAULT '', territory VARCHAR(200) NOT NULL DEFAULT '',
      presskit_zip VARCHAR(1000) NOT NULL DEFAULT '', audio_url VARCHAR(1000) NOT NULL DEFAULT '', video_url VARCHAR(1000) NOT NULL DEFAULT '',
      photos MEDIUMTEXT NOT NULL, docs MEDIUMTEXT NOT NULL, links MEDIUMTEXT NOT NULL,
      sort INT NOT NULL DEFAULT 0, visible TINYINT NOT NULL DEFAULT 1, updated_at DATETIME NOT NULL)",
    "CREATE TABLE IF NOT EXISTS events (
      id CHAR(36) PRIMARY KEY, artist_id CHAR(36) NOT NULL, date DATE NOT NULL,
      event_name VARCHAR(200) NOT NULL DEFAULT '', venue VARCHAR(200) NOT NULL DEFAULT '', city VARCHAR(200) NOT NULL DEFAULT '',
      tickets_url VARCHAR(1000) NOT NULL DEFAULT '', visible TINYINT NOT NULL DEFAULT 1, updated_at DATETIME NOT NULL,
      KEY (date), CONSTRAINT arco_events_artist FOREIGN KEY (artist_id) REFERENCES artists(id) ON DELETE CASCADE)",
    "CREATE TABLE IF NOT EXISTS site_texts (`key` VARCHAR(60) PRIMARY KEY, value TEXT NOT NULL, updated_at DATETIME NOT NULL)",
    "CREATE TABLE IF NOT EXISTS settings (`key` VARCHAR(60) PRIMARY KEY, value TEXT NOT NULL, updated_at DATETIME NOT NULL)",
    "CREATE TABLE IF NOT EXISTS instagram_posts (
      id VARCHAR(64) PRIMARY KEY, url VARCHAR(1000) NOT NULL, image VARCHAR(1000) NOT NULL, caption TEXT NOT NULL,
      posted_at DATETIME NOT NULL, visible TINYINT NOT NULL DEFAULT 1, updated_at DATETIME NOT NULL)",
    "CREATE TABLE IF NOT EXISTS messages (
      id CHAR(36) PRIMARY KEY, kind VARCHAR(20) NOT NULL, artist VARCHAR(120) NOT NULL DEFAULT '', name VARCHAR(120) NOT NULL,
      email VARCHAR(200) NOT NULL, event_date DATE NULL, place VARCHAR(200) NOT NULL DEFAULT '', body TEXT NOT NULL,
      handled TINYINT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL)",
    "CREATE TABLE IF NOT EXISTS users (
      id CHAR(36) PRIMARY KEY, email VARCHAR(190) NOT NULL UNIQUE, pass VARCHAR(255) NOT NULL DEFAULT '',
      role VARCHAR(10) NOT NULL, artist_id CHAR(36) NULL UNIQUE, last_sign_in_at DATETIME NULL, created_at DATETIME NOT NULL,
      CONSTRAINT arco_users_artist FOREIGN KEY (artist_id) REFERENCES artists(id) ON DELETE SET NULL)",
    // sessões e links de password: guarda-se só o hash, nunca o código
    "CREATE TABLE IF NOT EXISTS tokens (
      hash CHAR(64) PRIMARY KEY, user_id CHAR(36) NOT NULL, kind VARCHAR(10) NOT NULL, expires_at DATETIME NOT NULL,
      CONSTRAINT arco_tokens_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE)",
    "CREATE TABLE IF NOT EXISTS attempts (id BIGINT AUTO_INCREMENT PRIMARY KEY, k CHAR(64) NOT NULL, at DATETIME NOT NULL, KEY (k, at))",
  ];
  foreach ($T as $t) db()->exec($t . $fim);
}

function agora(int $mais = 0): string { return gmdate('Y-m-d H:i:s', time() + $mais); }
function uuid(): string { $b = random_bytes(16); $b[6] = chr(ord($b[6]) & 15 | 64); $b[8] = chr(ord($b[8]) & 63 | 128); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)); }
function email_ok(string $e): bool { return strlen($e) <= 190 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false; }
function ip(): string { return $_SERVER['REMOTE_ADDR'] ?? ''; }

// Conta uma tentativa e recusa se já houve demasiadas.
function travao(string $nome, int $max, int $minutos): void {
  $k = hash('sha256', $nome);
  run('DELETE FROM attempts WHERE at < ?', [agora(-86400)]);
  $n = (int)run('SELECT COUNT(*) FROM attempts WHERE k = ? AND at > ?', [$k, agora(-60 * $minutos)])->fetchColumn();
  if ($n >= $max) throw new Erro('Demasiadas tentativas. Espere ' . $minutos . ' minutos e tente de novo.', 429);
  run('INSERT INTO attempts (k, at) VALUES (?, ?)', [$k, agora()]);
}

function novo_token(string $user, string $kind, int $seg): string {
  $t = bin2hex(random_bytes(32));
  run('DELETE FROM tokens WHERE expires_at < ?', [agora()]);
  if ($kind !== 'sessao') run("DELETE FROM tokens WHERE user_id = ? AND kind <> 'sessao'", [$user]);
  run('INSERT INTO tokens (hash, user_id, kind, expires_at) VALUES (?, ?, ?, ?)', [hash('sha256', $t), $user, $kind, agora($seg)]);
  return $t;
}
function https(): bool { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'; }
function bolacha(string $v, int $exp): void {
  setcookie('arco_sessao', $v, ['expires' => $exp, 'path' => '/', 'secure' => https(), 'httponly' => true, 'samesite' => 'Lax']);
}
function abrir_sessao(string $user): void {
  bolacha(novo_token($user, 'sessao', SESSAO_DIAS * 86400), time() + SESSAO_DIAS * 86400);
  run('UPDATE users SET last_sign_in_at = ? WHERE id = ?', [agora(), $user]);
}
function definir_password(string $user, string $p): void {
  if (mb_strlen($p) < 10) throw new Erro('A password tem de ter pelo menos 10 caracteres.');
  if (strlen($p) > 72) throw new Erro('A password é demasiado longa (máximo 72 caracteres).');
  run('UPDATE users SET pass = ? WHERE id = ?', [password_hash($p, PASSWORD_DEFAULT), $user]);
  run('DELETE FROM tokens WHERE user_id = ?', [$user]); // fecha sessões e links antigos
}

function enviar_email(string $para, string $assunto, string $texto): bool {
  $de = cfg('mail_from');
  if (!email_ok($de) || !email_ok($para) || !function_exists('mail')) return false;
  $h = ['From' => 'ARCO <' . $de . '>', 'MIME-Version' => '1.0', 'Content-Type' => 'text/plain; charset=UTF-8', 'Content-Transfer-Encoding' => 'base64'];
  return @mail($para, '=?UTF-8?B?' . base64_encode($assunto) . '?=', chunk_split(base64_encode($texto)), $h);
}
// Cria o link de password e tenta enviá-lo. Devolve [link, enviado].
function enviar_link(array $u): array {
  $novo = $u['pass'] === '';
  $t = novo_token($u['id'], $novo ? 'convite' : 'recuperar', $novo ? 7 * 86400 : 3600);
  $link = rtrim(cfg('site'), '/') . '/admin/#' . ($novo ? 'convite=' : 'recuperar=') . $t;
  $ok = $novo
    ? enviar_email($u['email'], 'Convite para a admin do ARCO', "Olá,\n\nFoi convidado para a admin do site ARCO. Abra este link para escolher a sua password (válido 7 dias):\n\n$link\n")
    : enviar_email($u['email'], 'ARCO · nova password', "Olá,\n\nAbra este link para escolher uma password nova (válido 1 hora):\n\n$link\n\nSe não pediu isto, ignore este email.\n");
  return [$link, $ok];
}
function tamanho_ini(string $v): int { $n = (int)$v; $u = strtoupper(substr(trim($v), -1)); return $u === 'G' ? $n << 30 : ($u === 'M' ? $n << 20 : ($u === 'K' ? $n << 10 : $n)); }
function limite_envio(): int {
  $l = MAX_FICHEIRO;
  $u = tamanho_ini((string)ini_get('upload_max_filesize')); $p = tamanho_ini((string)ini_get('post_max_size'));
  if ($u > 0) $l = min($l, $u);
  if ($p > 0) $l = min($l, $p - 65536);
  return $l;
}
