<?php
/* Bringing the records over from the old home (Supabase). Used at the owner's first sign-in, and once for each other person. */
declare(strict_types=1);
const OLD_URL = 'https://bflvfcvltkpyshnedgtf.supabase.co';
/* The same publishable key the old page carried: it opens nothing without a person's own sign-in. */
const OLD_KEY = 'sb_publishable_G6saB-vGvsaXFFuP38v1sA_KmD6NzRB';
/* In an order where every row's parents come first. */
const COPY = ['settings', 'profiles', 'clients', 'projects', 'payments', 'payouts', 'adjustments', 'referrals', 'referral_flags', 'messages', 'announcements', 'channels', 'community_messages', 'message_reactions', 'payout_accounts', 'audit_log'];
/* Each person can read only their own of these, so they come over when that person signs in. */
const COPY_OWN = ['notifications', 'channel_reads', 'announcement_reads'];
const ORDER = ['settings' => 'id', 'referral_flags' => 'referral_id', 'payout_accounts' => 'partner_id', 'audit_log' => 'id', 'channel_reads' => 'channel_id', 'announcement_reads' => 'announcement_id'];

function old_url(): string { return live() ? OLD_URL : (string)getenv('PORTAL_OLD'); }
function ask_old(string $path, string $token, ?array $body = null, ?string $save = null): array {
  $c = curl_init(old_url() . $path);
  curl_setopt_array($c, [CURLOPT_TIMEOUT => $save ? 120 : 25, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_HTTPHEADER => ['apikey: ' . OLD_KEY, 'Authorization: Bearer ' . $token, 'Content-Type: application/json']]);
  if ($body !== null) curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body ?: new stdClass)]);
  if ($save) { $f = fopen($save, 'wb'); curl_setopt($c, CURLOPT_FILE, $f); } else curl_setopt($c, CURLOPT_RETURNTRANSFER, true);
  $r = curl_exec($c); if ($save) fclose($f);
  return [(int)curl_getinfo($c, CURLINFO_RESPONSE_CODE), is_string($r) ? json_decode($r, true) : null];
}
/* The person's old session, or null when that email and password are not right there. */
function old_sign_in(string $email, string $pass): ?array {
  [$code, $s] = ask_old('/auth/v1/token?grant_type=password', OLD_KEY, ['email' => $email, 'password' => $pass]);
  if (in_array($code, [400, 401, 422], true)) return null;
  if ($code !== 200 || empty($s['access_token']) || empty($s['user']['id'])) throw new Exception("old sign-in answered $code");
  return ['token' => $s['access_token'], 'id' => $s['user']['id'], 'user' => $s['user']];
}
function old_sign_out(string $token): void { ask_old('/auth/v1/logout?scope=local', $token, []); }
/* Every row, a page at a time. Fails rather than returning part of a table. */
function old_rows(string $table, string $token): array {
  $all = [];
  do {
    [$code, $r] = ask_old("/rest/v1/$table?select=*&order=" . (ORDER[$table] ?? 'created_at,id') . '&limit=500&offset=' . count($all), $token);
    if ($code !== 200 || !is_array($r) || !array_is_list($r)) throw new Exception("old $table answered $code");
    array_push($all, ...$r);
  } while ($r);
  return $all;
}
function bring_row(string $table, array $r): void {
  $keep = array_intersect_key($r, array_flip(array_diff(cols($table), ['commission'])));
  foreach ($keep as $k => $v) $keep[$k] = is_bool($v) ? (int)$v : (is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $v);
  run("INSERT INTO $table (" . implode(', ', array_keys($keep)) . ') VALUES (' . implode(', ', array_fill(0, count($keep), '?')) . ')', array_values($keep));
}
function bring_own(string $id, array $own): void {
  foreach ($own as $t => $list) foreach ($list as $r) if (!row("SELECT 1 FROM $t WHERE user_id = ? AND " . ($t === 'notifications' ? 'id' : ORDER[$t]) . ' = ?', [$id, $r[$t === 'notifications' ? 'id' : ORDER[$t]]])) bring_row($t, $r);
}
function read_own(string $token): array { $o = []; foreach (COPY_OWN as $t) $o[$t] = old_rows($t, $token); return $o; }

/* The owner signs in here for the first time with their old email and password: check them there, then copy everything.
   Nothing is changed in the old portal. It is all or nothing: a failure leaves this server empty. */
function bring_over(string $email, string $pass): string {
  set_time_limit(280); ignore_user_abort(true);
  $s = old_sign_in($email, $pass) ?? throw new No('Invalid login credentials');
  $data = [];
  foreach (COPY as $t) $data[$t] = old_rows($t, $s['token']);
  $me = array_values(array_filter($data['profiles'], fn($p) => $p['id'] === $s['id']))[0] ?? null;
  if (!$me || $me['role'] !== 'admin' || $me['status'] !== 'active') { old_sign_out($s['token']); throw new No('This portal is being set up. The studio needs to sign in here first.', 403); }
  $own = read_own($s['token']);
  [$code, $waiting] = ask_old('/rest/v1/rpc/pending_invitations', $s['token'], []);
  if ($code !== 200 || !is_array($waiting)) throw new Exception("old invitations answered $code");
  $waiting = array_column($waiting, 'invited_at', 'id');
  $want = [];
  foreach ($data['profiles'] as $p) if ($p['avatar_path']) $want[] = ['avatars', $p['avatar_path'], 'image/jpeg'];
  foreach (['messages', 'community_messages'] as $t) foreach ($data[$t] as $m) foreach ($m['attachments'] ?? [] as $a) $want[] = ['chat-files', $a['path'], $a['type'] ?? 'application/octet-stream'];
  $dir = data_dir() . '/files'; if (!is_dir($dir)) mkdir($dir, 0700, true);
  $files = $missing = [];
  foreach ($want as [$bucket, $path, $type]) {
    $disk = bin2hex(random_bytes(16));
    [$code] = ask_old("/storage/v1/object/authenticated/$bucket/" . implode('/', array_map('rawurlencode', explode('/', $path))), $s['token'], null, "$dir/$disk");
    if ($code === 200) { $real = (new finfo(FILEINFO_MIME_TYPE))->file("$dir/$disk"); $files[] = [$bucket, $path, str_starts_with((string)$real, 'image/') ? $real : $type, filesize("$dir/$disk"), $disk, now()]; continue; }
    unlink("$dir/$disk");
    /* 400 or 404: the file was already gone there. Anything else means we could not get it, so stop. */
    if (!in_array($code, [400, 404], true)) throw new Exception("old file answered $code");
    $missing[] = $bucket;
  }
  old_sign_out($s['token']);
  together(function () use ($data, $own, $waiting, $files, $s, $pass) {
    if (row('SELECT 1 FROM profiles')) throw new No('The records are already here. Sign in again.', 409);
    foreach (COPY as $t) foreach ($data[$t] as $r) bring_row($t, $r);
    foreach ($data['profiles'] as $p) {
      $in = isset($waiting[$p['id']]);
      run('INSERT INTO logins (id, pass, invited_at, last_sign_in_at, old) VALUES (?, ?, ?, ?, ?)', [$p['id'], null, $waiting[$p['id']] ?? null, $in ? null : $p['created_at'], (int)(!$in && $p['status'] !== 'removed')]);
    }
    run('UPDATE logins SET pass = ?, old = 0 WHERE id = ?', [password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12]), $s['id']]);
    bring_own($s['id'], $own);
    foreach ($files as $f) run('INSERT INTO files (bucket, path, type, size, disk, created_at) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING', $f);
    /* PO-0001 was already used up in the old portal by a payout that no longer exists. */
    meta('payout_seq', (string)max(1, ...array_map(fn($p) => (int)substr($p['code'], 3), $data['payouts'] ?: [['code' => 'PO-0']])));
    if (real()) meta('stage', 'live');
  });
  prove(count($missing));
  return $s['id'];
}
/* What is needed to compare the copy with the old records, without any records in it. */
function prove(int $missing): void {
  $out = ['stage' => stage(), 'copied_at' => gmdate('c'), 'files_already_gone' => $missing, 'tables' => []];
  foreach ([...COPY, 'notifications', 'channel_reads'] as $t) {
    $key = ORDER[$t] ?? 'id'; $c = array_values(array_diff(cols($t), LISTS, ['n', 'emailed_at', 'email_token'])); sort($c);
    $lines = array_map(function ($r) use ($c) { return implode('|', array_map(fn($k) => in_array($k, BOOLS, true) ? ($r[$k] ? 'true' : 'false') : (string)$r[$k], $c)); }, rows("SELECT * FROM $t ORDER BY $key"));
    $out['tables'][$t] = ['rows' => count($lines), 'md5' => md5(implode("\n", $lines))];
  }
  $out['files'] = array_map(fn($f) => ['bucket' => $f['bucket'], 'size' => $f['size'], 'md5' => md5_file(data_dir() . '/files/' . $f['disk'])], rows('SELECT * FROM files ORDER BY bucket, path'));
  file_put_contents(data_dir() . '/copied.json', json_encode($out, JSON_PRETTY_PRINT));
}
