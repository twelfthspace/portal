<?php
/* Fills an empty test portal: the owner has a password, Ama is from before the move and has none yet, Nii is invited. node records.js | php seed.php */
declare(strict_types=1);
if (!getenv('PORTAL_DATA')) exit("Only for tests.\n");
require __DIR__ . '/../../site/private/lib.php';
require __DIR__ . '/../../site/private/rules.php';
['data' => $data, 'png' => $png] = json_decode(stream_get_contents(STDIN), true);
together(function () use ($data) {
  foreach (['settings', 'profiles', 'clients', 'projects', 'payments', 'messages', 'channels', 'payout_accounts', 'audit_log', 'notifications', 'channel_reads'] as $t) foreach ($data[$t] as $r) {
    $r = array_map(fn($v) => is_bool($v) ? (int)$v : (is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES) : $v), $r); unset($r['commission']);
    run("INSERT INTO $t (" . implode(', ', array_keys($r)) . ') VALUES (' . implode(', ', array_fill(0, count($r), '?')) . ')', array_values($r));
  }
  [$own, $ama, $nii] = array_column($data['profiles'], 'id');
  run('INSERT INTO logins (id, pass, last_sign_in_at) VALUES (?, ?, ?)', [$own, password_hash('Owner-pass1', PASSWORD_BCRYPT), now()]);
  run('INSERT INTO logins (id, last_sign_in_at, old) VALUES (?, ?, 1)', [$ama, now()]);
  run('INSERT INTO logins (id, invited_at) VALUES (?, ?)', [$nii, now()]);
  meta('payout_seq', '1');
});
$put = function (string $b, string $p, string $type, string $body) { $f = tempnam(data_dir(), 't'); file_put_contents($f, $body); store_file($b, $p, $type, $f); };
$put('avatars', $data['profiles'][0]['avatar_path'], 'image/png', base64_decode($png));
$put('chat-files', $data['messages'][0]['attachments'][0]['path'], 'text/plain', 'hello');
