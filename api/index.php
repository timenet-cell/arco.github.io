<?php
// ARCO · API do site e da admin. Quem pode o quê decide-se AQUI, nunca na página.
// Visitante: lê o que está visível e envia mensagens. Artista: o seu presskit e as suas datas. Gestor: tudo.
require __DIR__ . '/lib.php';

const TABELAS = [
  'artists' => ['slug' => 80, 'name' => 80, 'discipline' => 200, 'photo' => 1000, 'bio_short' => 5000, 'bio_lead' => 5000, 'bio_long' => 50000,
    'agent_name' => 200, 'agent_email' => 200, 'territory' => 200, 'presskit_zip' => 1000, 'audio_url' => 1000, 'video_url' => 1000,
    'photos' => ['web', 'hi', 'credit'], 'docs' => ['label', 'meta', 'url'], 'links' => ['label', 'url'], 'sort' => 'int', 'visible' => 'bool'],
  'events' => ['artist_id' => 36, 'date' => 'date', 'event_name' => 200, 'venue' => 200, 'city' => 200, 'tickets_url' => 1000, 'visible' => 'bool'],
  'instagram_posts' => ['url' => 1000, 'image' => 1000, 'caption' => 5000, 'posted_at' => 'time', 'visible' => 'bool'],
  'messages' => ['handled' => 'bool'],
  'site_texts' => ['value' => 5000],
  'settings' => ['value' => 1000],
];

function utilizador(): ?array {
  $c = $_COOKIE['arco_sessao'] ?? '';
  if (!is_string($c) || $c === '') return null;
  $u = one("SELECT u.* FROM tokens t JOIN users u ON u.id = t.user_id WHERE t.hash = ? AND t.kind = 'sessao' AND t.expires_at > ?", [hash('sha256', $c), agora()]);
  return $u && ($u['role'] === 'gestor' || $u['artist_id']) ? $u : null;
}
function eu(bool $gestor = false): array {
  $u = utilizador();
  if (!$u) throw new Erro('A sessão terminou. Entre de novo.', 401);
  if ($gestor && $u['role'] !== 'gestor') throw new Erro('Só o gestor pode fazer isto.', 403);
  return $u;
}
function perfil(array $u): array { return ['email' => $u['email'], 'role' => $u['role'], 'artist_id' => $u['artist_id']]; }

function sair_linha(string $t, array $r): array {
  foreach ($r as $k => $v) {
    $tipo = TABELAS[$t][$k] ?? null;
    if ($tipo === 'bool') $r[$k] = (bool)$v;
    elseif ($tipo === 'int') $r[$k] = (int)$v;
    elseif (is_array($tipo)) $r[$k] = json_decode((string)$v, true) ?: [];
    elseif ($v !== null && in_array($k, ['posted_at', 'created_at', 'updated_at'], true)) $r[$k] = str_replace(' ', 'T', $v) . 'Z';
  }
  return $r;
}
function linhas(string $t, string $resto = '', array $p = []): array {
  return array_map(function ($r) use ($t) { return sair_linha($t, $r); }, run("SELECT * FROM $t $resto", $p)->fetchAll());
}
function data_ok(string $v): bool { $d = DateTime::createFromFormat('!Y-m-d', $v); return $d && $d->format('Y-m-d') === $v; }
function texto($v): string { return is_scalar($v) ? trim((string)$v) : ''; }

function valor(string $t, string $k, $v) {
  $tipo = TABELAS[$t][$k];
  if ($tipo === 'bool') return $v ? 1 : 0;
  if ($tipo === 'int') return max(-100000, min(100000, (int)$v));
  if ($tipo === 'date') { $v = texto($v); if (!data_ok($v)) throw new Erro('Data inválida.'); return $v; }
  if ($tipo === 'time') { $s = strtotime(texto($v)); if (!$s) throw new Erro('Data inválida.'); return gmdate('Y-m-d H:i:s', $s); }
  if (is_array($tipo)) {
    $out = [];
    foreach (array_slice(is_array($v) ? $v : [], 0, 100) as $x) {
      $y = [];
      foreach ($tipo as $c) $y[$c] = mb_substr(texto(is_array($x) ? ($x[$c] ?? '') : ''), 0, 1000);
      $out[] = $y;
    }
    return json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
  }
  $v = texto($v);
  if (mb_strlen($v) > $tipo) throw new Erro('Texto demasiado longo (máximo ' . $tipo . ' caracteres).');
  if ($t === 'artists' && $k === 'name' && $v === '') throw new Erro('Falta o nome do artista.');
  if ($t === 'artists' && $k === 'slug' && !preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $v)) throw new Erro('Endereço da página inválido.');
  return $v;
}
function tabela($t): string { if (!is_string($t) || !isset(TABELAS[$t])) throw new Erro('Pedido inválido.'); return $t; }

function gravar(array $u, string $t, array $row): array {
  $gestor = $u['role'] === 'gestor';
  if (!$gestor && !in_array($t, ['artists', 'events'], true)) throw new Erro('Só o gestor pode fazer isto.', 403);
  $pk = in_array($t, ['site_texts', 'settings'], true) ? 'key' : 'id';
  $id = texto($row[$pk] ?? '');
  $old = $id === '' ? null : one("SELECT * FROM $t WHERE `$pk` = ?", [$id]);

  $campos = [];
  foreach (TABELAS[$t] as $k => $_) if (array_key_exists($k, $row)) $campos[$k] = $row[$k];
  if (!$gestor) {
    if ($t === 'artists') {
      if (!$old || $id !== $u['artist_id']) throw new Erro('Só pode editar o seu presskit.', 403);
      unset($campos['slug'], $campos['sort'], $campos['visible']); // só o gestor muda isto
    } else {
      if ($old && $old['artist_id'] !== $u['artist_id']) throw new Erro('Só pode editar as suas datas.', 403);
      $campos['artist_id'] = $u['artist_id'];
    }
  }
  foreach ($campos as $k => $v) $campos[$k] = valor($t, $k, $v);
  if ($t === 'events' && isset($campos['artist_id']) && !one('SELECT id FROM artists WHERE id = ?', [$campos['artist_id']])) throw new Erro('Escolha o artista.');
  $campos['updated_at'] = agora();

  if ($old) {
    $set = implode(', ', array_map(function ($k) { return "`$k` = ?"; }, array_keys($campos)));
    run("UPDATE $t SET $set WHERE `$pk` = ?", array_merge(array_values($campos), [$id]));
  } else {
    if ($t === 'messages') throw new Erro('Mensagem não encontrada.', 404);
    if ($pk === 'key') { if (!preg_match('/^[a-z_]{1,60}$/D', $id)) throw new Erro('Pedido inválido.'); }
    elseif ($t === 'instagram_posts') { if (!preg_match('/^[\w-]{1,64}$/D', $id)) $id = uuid(); }
    elseif ($id !== '') throw new Erro('Já não existe. Recarregue a página.', 404);
    else $id = uuid();
    $minimo = ['artists' => ['slug', 'name'], 'events' => ['artist_id', 'date'], 'instagram_posts' => ['url', 'image']][$t] ?? [];
    foreach ($minimo as $k) if (($campos[$k] ?? '') === '') throw new Erro('Faltam dados obrigatórios.');
    // colunas de texto longo não têm valor por omissão no MySQL
    foreach (['artists' => ['bio_short' => '', 'bio_lead' => '', 'bio_long' => '', 'photos' => '[]', 'docs' => '[]', 'links' => '[]'],
      'instagram_posts' => ['caption' => '', 'posted_at' => agora()], 'site_texts' => ['value' => ''], 'settings' => ['value' => '']][$t] ?? [] as $k => $v) $campos += [$k => $v];
    $campos = [$pk => $id] + $campos;
    run("INSERT INTO $t (`" . implode('`, `', array_keys($campos)) . '`) VALUES (' . implode(', ', array_fill(0, count($campos), '?')) . ')', array_values($campos));
  }
  return linhas($t, "WHERE `$pk` = ?", [$id])[0];
}

function enviar_ficheiro(array $u): array {
  $f = $_FILES['ficheiro'] ?? null;
  $mb = round(limite_envio() / 1048576, 1);
  if (!$f || in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (is_int($f['size']) && $f['size'] > MAX_FICHEIRO)) throw new Erro("Ficheiro demasiado grande para o alojamento (máximo $mb MB).");
  if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new Erro('O envio falhou. Tente de novo.');
  $tipos = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'avif' => 'image/avif',
    'pdf' => 'application/pdf', 'zip' => 'application/zip', 'txt' => 'text/plain'];
  $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
  if (!isset($tipos[$ext])) throw new Erro('Tipo de ficheiro não aceite. Use JPG, PNG, WEBP, GIF, AVIF, PDF, ZIP ou TXT.');
  $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
  if ($ext === 'avif' ? !in_array($mime, ['image/avif', 'application/octet-stream', 'image/heif'], true) : ($ext === 'zip' ? !in_array($mime, ['application/zip', 'application/x-zip-compressed'], true) : $mime !== $tipos[$ext]))
    throw new Erro('O conteúdo do ficheiro não corresponde à extensão .' . $ext . '.');

  $pasta = texto($_POST['pasta'] ?? '');
  if (!preg_match('~^(instagram|artists/[a-z0-9-]{1,80}(/(fotos|fotos-hd|docs|presskit))?)$~D', $pasta)) throw new Erro('Pasta inválida.');
  if ($u['role'] !== 'gestor') {
    $slug = one('SELECT slug FROM artists WHERE id = ?', [$u['artist_id']])['slug'];
    if ($pasta !== "artists/$slug" && strpos($pasta, "artists/$slug/") !== 0) throw new Erro('Só pode enviar ficheiros para o seu presskit.', 403);
  }
  $dir = dirname(__DIR__) . '/ficheiros/' . $pasta;
  if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) throw new Erro('A pasta «ficheiros» não tem permissão de escrita no alojamento.', 500);
  $base = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(pathinfo((string)$f['name'], PATHINFO_FILENAME))), '-');
  $nome = date('Ymd') . '-' . bin2hex(random_bytes(6)) . ($base !== '' ? '-' . substr($base, 0, 60) : '') . '.' . $ext;
  if (!move_uploaded_file($f['tmp_name'], "$dir/$nome")) throw new Erro('A pasta «ficheiros» não tem permissão de escrita no alojamento.', 500);
  @chmod("$dir/$nome", 0644);
  return ['url' => rtrim(cfg('site'), '/') . "/ficheiros/$pasta/$nome"];
}

function equipa(array $u, array $p): array {
  $a = texto($p['action'] ?? '');
  $papel = function () use ($p) {
    if (($p['role'] ?? '') === 'gestor') return ['gestor', null];
    $x = texto($p['artist_id'] ?? '');
    if ($x === '' || !one('SELECT id FROM artists WHERE id = ?', [$x])) throw new Erro('Escolha o artista.');
    return ['artista', $x];
  };
  $livre = function ($artist, $menos) { if ($artist && one('SELECT id FROM users WHERE artist_id = ? AND id <> ?', [$artist, $menos])) throw new Erro('Esse artista já tem utilizador.'); };

  if ($a === 'list') {
    $m = array_map(function ($r) {
      return ['user_id' => $r['id'], 'email' => $r['email'], 'role' => $r['role'], 'artist_id' => $r['artist_id'], 'confirmed' => $r['pass'] !== '',
        'last_sign_in_at' => $r['last_sign_in_at'] ? str_replace(' ', 'T', $r['last_sign_in_at']) . 'Z' : null];
    }, run('SELECT * FROM users ORDER BY created_at')->fetchAll());
    return ['members' => $m, 'max' => MAX_MEMBROS];
  }
  if ($a === 'invite') {
    $email = strtolower(texto($p['email'] ?? ''));
    if (!email_ok($email)) throw new Erro('Email inválido.');
    [$role, $artist] = $papel();
    if ((int)run('SELECT COUNT(*) FROM users')->fetchColumn() >= MAX_MEMBROS) throw new Erro('Limite de ' . MAX_MEMBROS . ' utilizadores atingido.');
    if (one('SELECT id FROM users WHERE email = ?', [$email])) throw new Erro('Esse email já tem conta.');
    $livre($artist, '');
    $n = ['id' => uuid(), 'email' => $email, 'pass' => ''];
    run('INSERT INTO users (id, email, role, artist_id, created_at) VALUES (?, ?, ?, ?, ?)', [$n['id'], $email, $role, $artist, agora()]);
    [$link, $ok] = enviar_link($n);
    return ['ok' => true, 'link' => $link, 'enviado' => $ok];
  }
  $alvo = one('SELECT * FROM users WHERE id = ?', [texto($p['user_id'] ?? '')]);
  if (!$alvo) throw new Erro('Utilizador não encontrado.', 404);
  if ($a === 'update') {
    [$role, $artist] = $papel();
    if ($alvo['id'] === $u['id'] && $role !== 'gestor') throw new Erro('Não pode tirar a si próprio o papel de gestor.');
    $livre($artist, $alvo['id']);
    run('UPDATE users SET role = ?, artist_id = ? WHERE id = ?', [$role, $artist, $alvo['id']]);
    return ['ok' => true];
  }
  if ($a === 'remove') {
    if ($alvo['id'] === $u['id']) throw new Erro('Não pode remover-se a si próprio.');
    run('DELETE FROM users WHERE id = ?', [$alvo['id']]);
    return ['ok' => true];
  }
  if ($a === 'resend') { [$link, $ok] = enviar_link($alvo); return ['ok' => true, 'link' => $link, 'enviado' => $ok]; }
  throw new Erro('Acção desconhecida.');
}

function tratar(string $a, array $p) {
  switch ($a) {
    case 'publico':
      return [
        'site_texts' => run('SELECT `key`, value FROM site_texts')->fetchAll(),
        'settings' => run('SELECT `key`, value FROM settings')->fetchAll(),
        'artists' => linhas('artists', 'WHERE visible = 1 ORDER BY sort, name'),
        'events' => linhas('events', 'WHERE visible = 1 AND date >= ? AND artist_id IN (SELECT id FROM artists WHERE visible = 1) ORDER BY date', [date('Y-m-d')]),
        'instagram_posts' => linhas('instagram_posts', 'WHERE visible = 1 ORDER BY posted_at DESC LIMIT 24'),
      ];
    case 'contacto':
      $m = []; foreach (['kind', 'artist', 'name', 'email', 'event_date', 'place', 'body'] as $k) $m[$k] = texto($p[$k] ?? '');
      if (!in_array($m['kind'], ['Booking', 'Press', 'Outro'], true)) $m['kind'] = 'Outro';
      if ($m['name'] === '' || $m['body'] === '' || !email_ok($m['email'])) throw new Erro('Preencha o nome, um email válido e a mensagem.');
      foreach (['artist' => 120, 'name' => 120, 'place' => 200, 'body' => 5000] as $k => $n) if (mb_strlen($m[$k]) > $n) throw new Erro('Texto demasiado longo.');
      if ($m['event_date'] !== '' && !data_ok($m['event_date'])) throw new Erro('Data inválida.');
      travao('contacto|' . ip(), 6, 15);
      run('INSERT INTO messages (id, kind, artist, name, email, event_date, place, body, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
        [uuid(), $m['kind'], $m['artist'], $m['name'], $m['email'], $m['event_date'] ?: null, $m['place'], $m['body'], agora(), agora()]);
      return ['ok' => true];

    case 'sessao':
      db(); // sem base ligada, a admin avisa logo
      $u = utilizador();
      return ['user' => $u ? perfil($u) : null, 'max_file' => limite_envio()];
    case 'entrar':
      $email = strtolower(texto($p['email'] ?? '')); $pass = is_string($p['password'] ?? null) ? $p['password'] : '';
      travao('entrar|' . ip(), 30, 15); travao('entrar|' . ip() . '|' . $email, 8, 15); travao('entrar|' . $email, 60, 15);
      $u = one('SELECT * FROM users WHERE email = ?', [$email]);
      // verifica sempre um hash, para o tempo de resposta não revelar que emails existem
      $certo = password_verify($pass, $u && $u['pass'] !== '' ? $u['pass'] : '$2y$10$abcdefghijklmnopqrstuuGZzDPcZkWUmEhVgyDL0cGqdZk9e6Kqy');
      if (!$u || $u['pass'] === '' || !$certo) throw new Erro('Email ou password errados.', 401);
      if ($u['role'] !== 'gestor' && !$u['artist_id']) throw new Erro('Esta conta não tem acesso à administração.', 403);
      abrir_sessao($u['id']);
      return ['user' => perfil($u)];
    case 'sair':
      run('DELETE FROM tokens WHERE hash = ?', [hash('sha256', texto($_COOKIE['arco_sessao'] ?? ''))]);
      bolacha('', 1);
      return ['ok' => true];
    case 'esqueci':
      $email = strtolower(texto($p['email'] ?? ''));
      travao('esqueci|' . ip(), 6, 15); travao('esqueci|' . $email, 4, 60);
      $u = one('SELECT * FROM users WHERE email = ?', [$email]);
      if ($u) enviar_link($u);
      return ['ok' => true];
    case 'password':
      travao('password|' . ip(), 20, 15);
      $t = one("SELECT * FROM tokens WHERE hash = ? AND kind <> 'sessao' AND expires_at > ?", [hash('sha256', texto($p['token'] ?? '')), agora()]);
      if (!$t) throw new Erro('O link já não é válido. Peça um novo em «Esqueci-me da password».');
      definir_password($t['user_id'], is_string($p['password'] ?? null) ? $p['password'] : '');
      abrir_sessao($t['user_id']);
      return ['ok' => true];

    case 'listar':
      $t = tabela($p['table'] ?? ''); $u = eu();
      if ($u['role'] === 'gestor') return linhas($t);
      if ($t === 'artists') return linhas($t, 'WHERE id = ?', [$u['artist_id']]);
      if ($t === 'events') return linhas($t, 'WHERE artist_id = ?', [$u['artist_id']]);
      throw new Erro('Só o gestor pode fazer isto.', 403);
    case 'gravar':
      $t = tabela($p['table'] ?? ''); $rows = $p['rows'] ?? null; $u = eu();
      if (!is_array($rows) || !$rows || count($rows) > 200) throw new Erro('Pedido inválido.');
      db()->beginTransaction();
      $out = [];
      foreach ($rows as $r) { if (!is_array($r)) throw new Erro('Pedido inválido.'); $out[] = gravar($u, $t, $r); }
      db()->commit();
      return $out;
    case 'apagar':
      $t = tabela($p['table'] ?? ''); $id = texto($p['id'] ?? ''); $u = eu();
      if (!in_array($t, ['artists', 'events', 'instagram_posts', 'messages'], true)) throw new Erro('Pedido inválido.');
      if ($u['role'] !== 'gestor') {
        if ($t !== 'events') throw new Erro('Só o gestor pode fazer isto.', 403);
        if (!run('DELETE FROM events WHERE id = ? AND artist_id = ?', [$id, $u['artist_id']])->rowCount()) throw new Erro('Só pode apagar as suas datas.', 403);
      } else run("DELETE FROM $t WHERE id = ?", [$id]);
      return ['ok' => true];
    case 'enviar': return enviar_ficheiro(eu());
    case 'equipa': return equipa(eu(true), $p);
  }
  throw new Erro('Pedido desconhecido.', 404);
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
try {
  $a = texto($_GET['a'] ?? '');
  $p = [];
  if ($a !== 'publico') {
    // Outro site não consegue juntar este cabeçalho a um pedido: protege contra pedidos forjados (CSRF).
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_ARCO'] ?? '') !== '1') throw new Erro('Pedido inválido.', 405);
    if ($a !== 'enviar') { $p = json_decode((string)file_get_contents('php://input'), true); if (!is_array($p)) $p = []; }
  }
  $r = ['data' => tratar($a, $p)];
} catch (Erro $e) {
  http_response_code($e->http);
  $r = ['error' => $e->getMessage(), 'tipo' => $e->tipo];
} catch (Throwable $e) {
  error_log('ARCO: ' . $e->getMessage());
  $dup = $e instanceof PDOException && ($e->errorInfo[1] ?? 0) == 1062;
  http_response_code($dup ? 400 : 500);
  $r = ['error' => $dup ? 'Já existe um registo com esse endereço ou utilizador.' : 'Erro no servidor. Tente de novo.', 'tipo' => $dup ? '' : 'servidor'];
}
echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
