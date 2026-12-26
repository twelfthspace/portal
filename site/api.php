<?php
/* Everything the portal page asks the server. The rules are in private/rules.php. */
declare(strict_types=1);
require __DIR__ . '/private/lib.php';
require __DIR__ . '/private/rules.php';
require __DIR__ . '/private/move.php';
require __DIR__ . '/private/leads.php';
headers_out();
header('Content-Type: application/json; charset=utf-8');
function out(mixed $v, int $code = 200): never {
  http_response_code($code);
  echo json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  /* Answer first, then send any email and approved referrals, so nobody waits for another server. */
  if ($code < 400 && (Post::$out || lead_due())) {
    ignore_user_abort(true);
    foreach (['litespeed_finish_request', 'fastcgi_finish_request'] as $f) if (function_exists($f)) { $f(); break; }
    send_leads(); /* first, because it may have something to tell the studio */
    send_mail();
  }
  exit;
}
/* What went wrong, in words the page knows how to show. */
function said(Throwable $e): array {
  if ($e instanceof No) return [$e->getMessage(), $e->status];
  $m = $e->getMessage();
  if ($e instanceof PDOException) {
    if (preg_match('/(payments|payouts)_method_ref/', $m, $x)) return [$x[0], 409];
    if (str_contains($m, 'UNIQUE constraint')) return ['This is already there.', 409];
    if (preg_match('/CHECK|NOT NULL|FOREIGN KEY|datatype mismatch/', $m)) return ['Some of these details are not valid. Check them and try again.', 400];
  }
  error_log('portal: ' . $m . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
  return ['Something went wrong. Try again.', 500];
}
set_exception_handler(function (Throwable $e) { Post::$out = []; [$m, $c] = said($e); out(['error' => $m], $c); });
/* The hash of a password nobody knows, checked when there is no such account, so the time taken does not show it. */
const NOBODY = '$2y$12$4BqgBYN03XsJRH0SZfGZHORRedq9m.PU9KQHmAAVrsOtqlbFG2h4O';
function text(mixed $v): string { return is_string($v) ? $v : ''; }
/* bcrypt reads only the first 72 bytes, so nothing longer is accepted. */
function good_pass(string $p): string {
  if (mb_strlen($p) < 8) throw new No('Your new password needs at least 8 characters.');
  if (strlen($p) > 72) throw new No('That password is too long. Use 72 characters or fewer.');
  return password_hash($p, PASSWORD_BCRYPT, ['cost' => 12]);
}
function user(array $p): array { return ['id' => $p['id'], 'email' => $p['email']]; }

$do = text($_GET['do'] ?? null);
/* A page on another website cannot send this header, so it cannot act with someone's sign-in. */
$as = text($_SERVER['HTTP_X_PORTAL'] ?? null);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $as === '') throw new No('Not allowed.', 403);
$in = [];
if ($do !== 'upload') {
  $raw = file_get_contents('php://input', false, null, 0, 1_000_001);
  if (strlen($raw) > 1_000_000) throw new No('That is too long.', 413);
  $in = json_decode($raw, true, 16);
  if (!is_array($in)) throw new No('Bad request.');
}

if ($do === 'signin') {
  $email = strtolower(trim(text($in['email'] ?? null))); $pass = text($in['password'] ?? null);
  if ($email === '' || $pass === '' || strlen($pass) > 200) throw new No('Invalid login credentials');
  if (tries('in', 8, 60)) throw new No('Too many tries. Wait 15 minutes, then try again.', 429);
  $wrong = function () { tried('in'); throw new No('Invalid login credentials'); };
  if (!row('SELECT 1 FROM profiles')) {
    try { $id = bring_over($email, $pass); }
    catch (No $e) { tried('in'); throw $e; }
    catch (Exception $e) { error_log('portal: ' . $e->getMessage()); throw new No('Your records could not be reached just now. Try again in a minute.', 502); }
  } else {
    $p = row('SELECT p.id, p.status, l.pass, l.old FROM profiles p JOIN logins l ON l.id = p.id WHERE p.email = ?', [$email]);
    if ($p && $p['old'] && $p['pass'] === null) {
      /* First time here: check the old password where it still is, then keep it here. */
      try { $s = old_sign_in($email, $pass); $own = $s && $s['id'] === $p['id'] ? read_own($s['token']) : null; }
      catch (Exception $e) { error_log('portal: ' . $e->getMessage()); throw new No('Your old password could not be checked just now. Try again in a minute, or press Forgot password to choose a new one.', 502); }
      if ($own === null) $wrong();
      old_sign_out($s['token']);
      together(function () use ($p, $pass, $own) { run('UPDATE logins SET pass = ?, old = 0 WHERE id = ?', [password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]), $p['id']]); bring_own($p['id'], $own); });
    } elseif (!password_verify($pass, $p['pass'] ?? NOBODY) || !$p) $wrong();
    if ($p['status'] !== 'active') throw new No('User is banned', 403);
    $id = $p['id'];
  }
  sign_in($id); out(['user' => user(me())]);
}
if ($do === 'join' || $do === 'recover') {
  if (tries('open', 20, 200)) throw new No('Too many tries. Wait 15 minutes, then try again.', 429);
  $id = use_link(text($in['token'] ?? null), $do === 'join' ? 'invite' : 'reset');
  if (!$id) { tried('open'); throw new No('This link has expired or was already used.', 410); }
  sign_in($id); out(['user' => user(me())]);
}
if ($do === 'forgot') {
  $email = strtolower(trim(text($in['email'] ?? null)));
  if (tries('link', 4, 30)) throw new No('too many requests', 429);
  tried('link');
  $p = row("SELECT id, email, full_name FROM profiles WHERE email = ? AND status = 'active'", [$email]);
  if ($p && mail_allowed($p['id'])) later_mail($p['email'], 'Choose a new password', $p['full_name'], 'Choose a new password', 'Press the button to choose a new password for the partner portal.', 'Choose a new password', portal_url() . '#recover=' . new_link($p['id'], 'reset', 3600) . '&type=recovery', 'This link works once, for one hour. If you did not ask for it, ignore this email and your password stays the same.');
  out(['ok' => true]);
}

$me = me();
if ($me && $me['status'] !== 'active') { run('DELETE FROM sessions WHERE user_id = ?', [$me['id']]); $me = null; }
if (!$me) throw new No('Sign in again.', 401);
/* Someone else has signed in on this browser since the page was opened. */
if (!hash_equals($me['id'], $as)) throw new No('changed', 401);
if ((int)row('SELECT until_at FROM sessions WHERE hash = ?', [cookie_hash()])['until_at'] < time() + STAY - 86400) { run('UPDATE sessions SET until_at = ? WHERE hash = ?', [time() + STAY, cookie_hash()]); cookie_set($_COOKIE[COOKIE], time() + STAY); }

switch ($do) {
  case 'me': out(['user' => user($me)]);
  case 'read':
    $many = $in['many'] ?? null;
    if (!is_array($many) || !array_is_list($many) || count($many) > 40) throw new No('Bad request.');
    db()->exec('BEGIN'); $res = []; /* all from the same moment */
    foreach ($many as $r) {
      try { if (!is_array($r)) throw new No('Bad request.'); $res[] = ['data' => isset($r['rpc']) ? (in_array($r['rpc'], ['community_directory', 'pending_invitations'], true) ? action($r['rpc'], []) : throw new No('Bad request.')) : read_rows(text($r['table'] ?? null), $r)]; }
      catch (Throwable $e) { [$m, $c] = said($e); $res[] = ['error' => $m, 'status' => $c]; }
    }
    db()->exec('COMMIT'); out($res);
  case 'live':
    /* Asked every few seconds: has anything changed, who is here, who is typing. */
    $now = time(); $p = row('SELECT * FROM presence WHERE user_id = ?', [$me['id']]); $c = text($in['typing'] ?? null);
    if ($c !== '' && !str_starts_with($c, 'dm:') && strlen($c) < 80) run('INSERT INTO presence (user_id, seen, typing_in, typing_at) VALUES (?, ?, ?, ?) ON CONFLICT (user_id) DO UPDATE SET seen = excluded.seen, typing_in = excluded.typing_in, typing_at = excluded.typing_at', [$me['id'], $now, $c, $now]);
    elseif (!$p || $p['seen'] < $now - 10) run('INSERT INTO presence (user_id, seen) VALUES (?, ?) ON CONFLICT (user_id) DO UPDATE SET seen = excluded.seen', [$me['id'], $now]);
    $rev = []; foreach (CHAT as $t) $rev[$t] = (int)meta_get("rev:$t", '0');
    $last = $in['last'] ?? null; $top = (int)row('SELECT coalesce(max(n), 0) AS n FROM notifications WHERE user_id = ?', [$me['id']])['n'];
    out(['rev' => $rev, 'last' => $top, 'notes' => is_int($last) && $last < $top ? array_map('shown', rows('SELECT * FROM notifications WHERE user_id = ? AND n > ? ORDER BY n LIMIT 20', [$me['id'], $last])) : [],
      'online' => array_column(rows("SELECT user_id FROM presence JOIN profiles ON id = user_id WHERE seen > ? AND status = 'active'", [$now - 80]), 'user_id'),
      'typing' => array_map(fn($x) => ['c' => $x['typing_in'], 'u' => $x['user_id'], 'n' => explode(' ', $x['full_name'] ?: 'Someone')[0]], rows('SELECT user_id, typing_in, full_name FROM presence JOIN profiles ON id = user_id WHERE typing_at > ? AND user_id <> ?', [$now - 5, $me['id']]))]);
  case 'signout':
    $scope = $in['scope'] ?? 'local'; $h = cookie_hash();
    if ($scope === 'others') run('DELETE FROM sessions WHERE user_id = ? AND hash <> ?', [$me['id'], $h]);
    else { run('DELETE FROM presence WHERE user_id = ?', [$me['id']]); run($scope === 'global' ? 'DELETE FROM sessions WHERE user_id = ?' : 'DELETE FROM sessions WHERE hash = ?', [$scope === 'global' ? $me['id'] : $h]); cookie_set('', 1); }
    out(['ok' => true]);
  case 'password':
    /* Only just after signing in, opening an emailed link, or typing the current password. */
    if ($me['fresh_at'] < time() - FRESH) throw new No('For your safety, sign in again before choosing a new password.', 403);
    $hash = good_pass(text($in['password'] ?? null));
    together(function () use ($me, $hash) { run('UPDATE logins SET pass = ?, old = 0 WHERE id = ?', [$hash, $me['id']]); run('DELETE FROM sessions WHERE user_id = ? AND hash <> ?', [$me['id'], cookie_hash()]); run('DELETE FROM links WHERE user_id = ?', [$me['id']]); });
    out(['user' => user($me)]);
}
keep_day();
switch ($do) {
  case 'write':
    $t = text($in['table'] ?? null); if (!is_array($in['rows'] ?? []) || !is_array($in['set'] ?? [])) throw new No('Bad request.');
    out(['data' => together(function () use ($in, $t) {
      switch ($in['op'] ?? '') {
        case 'insert': if (count($in['rows']) > 200) throw new No('Bad request.'); return array_map(fn($r) => shown(add_row($t, is_array($r) ? $r : [])), array_values($in['rows']));
        case 'update': edit_rows($t, $in['set'], $in['where'] ?? null); return null;
        case 'delete': remove_rows($t, $in['where'] ?? null); return null;
      }
      throw new No('Bad request.');
    })]);
  case 'rpc': out(['data' => together(fn() => action(text($in['fn'] ?? null), is_array($in['args'] ?? null) ? $in['args'] : []))]);
  case 'people': out(together(fn() => people($in)));
  case 'upload':
    $b = text($_GET['bucket'] ?? null); $path = text($_GET['path'] ?? null);
    if (!isset(TYPES[$b]) || !file_may($b, $path, 'add')) throw new No('You are not allowed to do this.', 403);
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > MAX[$b]) throw new No('That file is too large.', 413);
    $tmp = tempnam(data_dir(), 'up'); $n = file_put_contents($tmp, fopen('php://input', 'rb'), 0);
    try { if ($n !== (int)($_SERVER['CONTENT_LENGTH'] ?? -1)) throw new No('The file did not arrive whole. Try again.'); store_file($b, $path, text($_SERVER['CONTENT_TYPE'] ?? null), $tmp); }
    finally { if (is_file($tmp)) unlink($tmp); }
    out(['path' => $path]);
  case 'unfile':
    $b = text($in['bucket'] ?? null);
    foreach (is_array($in['paths'] ?? null) ? array_slice($in['paths'], 0, 100) : [] as $path) if (is_string($path) && isset(TYPES[$b]) && file_may($b, $path, 'drop')) drop_file($b, $path);
    out(['ok' => true]);
}
throw new No('Not found.', 404);
