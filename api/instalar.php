<?php
// ARCO · instalação e recuperação do acesso de gestor.
// Só funciona com a password da base de dados (a do config.php): quem a tem já controla o site.
require __DIR__ . '/lib.php';
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
// Sem config.php mas com o wp-config.php do WordPress anterior ainda na pasta do site: usa a mesma base de dados.
// O ficheiro é só lido, nunca executado.
function aproveitar_wordpress(): void {
  $f = dirname(__DIR__) . '/wp-config.php';
  if (!is_file($f)) return;
  $s = preg_replace('~/\*.*?\*/~s', '', (string)file_get_contents($f));
  $c = [];
  foreach (['db_host' => 'DB_HOST', 'db_name' => 'DB_NAME', 'db_user' => 'DB_USER', 'db_pass' => 'DB_PASSWORD'] as $k => $n) {
    if (!preg_match('/^\s*define\(\s*[\'"]' . $n . '[\'"]\s*,\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\$]|\\\\.)*")\s*\)/m', $s, $m)) throw new Erro("Não consegui ler $n no wp-config.php. Preencha o api/config.php à mão.");
    $c[$k] = preg_replace('/\\\\([\\\\\'"])/', '$1', substr($m[1], 1, -1));
  }
  $c += ['site' => 'https://arcoestudios.pt', 'mail_from' => 'noreply@arcoestudios.pt'];
  if (@file_put_contents(__DIR__ . '/config.php', "<?php\nreturn " . var_export($c, true) . ";\n", LOCK_EX) === false) throw new Erro('O alojamento não deixou criar o api/config.php. Dê permissão de escrita à pasta «api» ou crie-o à mão a partir do config.exemplo.php.');
  if (function_exists('opcache_invalidate')) @opcache_invalidate(__DIR__ . '/config.php', true);
}
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$erro = ''; $ok = ''; $pronto = false; $email = '';
try {
  if (PHP_VERSION_ID < 70400) throw new Erro('O alojamento usa PHP ' . PHP_VERSION . '. É preciso 7.4 ou mais recente: mude a versão no painel.');
  foreach (['pdo_mysql', 'mbstring', 'fileinfo'] as $x) if (!extension_loaded($x)) throw new Erro("Falta a extensão «$x» do PHP. Active-a no painel do alojamento.");
  if (!is_file(__DIR__ . '/config.php')) aproveitar_wordpress();
  if (!is_file(__DIR__ . '/config.php')) throw new Erro('Falta o ficheiro api/config.php (e não há wp-config.php para o preencher sozinho). Copie o config.exemplo.php, preencha os dados da base e grave como config.php.');
  if (cfg('db_pass') === '') throw new Erro('Falta a password da base de dados (db_pass) no api/config.php.');
  db();
  criar_tabelas();
  $pronto = true;
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    travao('instalar|' . ip(), 10, 15);
    if (!hash_equals(cfg('db_pass'), (string)($_POST['db_pass'] ?? ''))) throw new Erro('A password da base de dados não está certa.');
    if (!email_ok($email)) throw new Erro('Email inválido.');
    $p = (string)($_POST['pass'] ?? '');
    if ($p !== (string)($_POST['pass2'] ?? '')) throw new Erro('As duas passwords não são iguais.');
    db()->beginTransaction();
    $u = one('SELECT * FROM users WHERE email = ?', [$email]);
    if ($u) { $id = $u['id']; run("UPDATE users SET role = 'gestor', artist_id = NULL WHERE id = ?", [$id]); }
    else {
      if ((int)run('SELECT COUNT(*) FROM users')->fetchColumn() >= MAX_MEMBROS) throw new Erro('Limite de ' . MAX_MEMBROS . ' utilizadores atingido.');
      $id = uuid(); run("INSERT INTO users (id, email, role, created_at) VALUES (?, ?, 'gestor', ?)", [$id, $email, agora()]);
    }
    definir_password($id, $p);
    db()->commit();
    $ok = 'Acesso de gestor pronto para ' . $email . '.';
  }
} catch (Erro $e) { $erro = $e->getMessage(); }
catch (PDOException $e) {
  error_log('ARCO: ' . $e->getMessage());
  $c = (int)($e->errorInfo[1] ?? $e->getCode());
  $erro = $c === 1045 ? 'A base de dados recusou o utilizador ou a password do config.php.'
    : (in_array($c, [1044, 1049], true) ? 'A base de dados indicada em db_name não existe, ou o utilizador não tem acesso a ela.'
    : ($c === 2002 ? 'Não há resposta do servidor indicado em db_host. Confirme o nome no painel do alojamento.' : "Erro na base de dados (código $c)."));
}
$notas = [];
if ($pronto) {
  if ($ok && is_file(dirname(__DIR__) . '/wp-config.php')) $notas[] = 'Já pode apagar o wp-config.php da pasta do site: não volta a ser preciso.';
  if (!is_writable(dirname(__DIR__) . '/ficheiros')) $notas[] = 'A pasta «ficheiros» não existe ou não tem permissão de escrita: os envios de fotos vão falhar.';
  if (limite_envio() < 25 * 1048576) $notas[] = 'O alojamento só aceita ficheiros até ' . round(limite_envio() / 1048576, 1) . ' MB. Para chegar aos 25 MB, aumente upload_max_filesize e post_max_size no painel do PHP.';
  if (!https()) $notas[] = 'Está a abrir esta página sem HTTPS. Active o certificado no painel antes de escrever passwords.';
}
?><!doctype html>
<html lang="pt-PT"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>ARCO — Instalação</title>
<style>body{margin:0;background:#F3EFE4;color:#1F1E1C;font:17px/1.5 system-ui,sans-serif}main{max-width:520px;margin:0 auto;padding:48px 24px}h1{font-size:36px;line-height:1.1}label{display:block;margin-top:18px;font-weight:600}input{box-sizing:border-box;width:100%;padding:12px;margin-top:6px;font:inherit;border:1px solid #1F1E1C;background:#fff}button{margin-top:24px;padding:14px 22px;font:inherit;font-weight:600;border:0;background:#A33622;color:#fff;cursor:pointer}p.m{padding:12px 16px;background:#fff;border-left:6px solid #E3B23C}p.e{border-color:#A33622}p.k{border-color:#2F5B8C}</style></head><body><main>
<h1>ARCO · acesso de gestor</h1>
<?php if ($erro) echo '<p class="m e" role="alert">' . $h($erro) . '</p>'; ?>
<?php if ($ok) echo '<p class="m k" role="status">' . $h($ok) . ' <a href="../admin/">Entrar na admin</a></p>'; ?>
<?php foreach ($notas as $n) echo '<p class="m">' . $h($n) . '</p>'; ?>
<?php if ($pronto && !$ok) { ?>
<p>A base de dados está ligada. Crie aqui o gestor, ou recupere o acesso se perdeu a password.</p>
<form method="post" autocomplete="off">
<label for="d">Password da base de dados (a DB_PASSWORD do wp-config.php)</label><input id="d" name="db_pass" type="password" required>
<label for="e">Email do gestor</label><input id="e" name="email" type="email" value="<?= $h($email) ?>" required>
<label for="p">Password para a admin (mínimo 10 caracteres)</label><input id="p" name="pass" type="password" minlength="10" autocomplete="new-password" required>
<label for="q">Repetir password</label><input id="q" name="pass2" type="password" minlength="10" autocomplete="new-password" required>
<button>Gravar acesso</button></form>
<?php } ?>
</main></body></html>
