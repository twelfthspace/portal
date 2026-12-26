<?php
/* Records already on the server must come through an upgrade whole. php tools/server/upgrade.php
   Makes a version 1 database, fills it, then lets the portal's own code upgrade it. */
declare(strict_types=1);
$dir = sys_get_temp_dir() . '/portal-up-' . bin2hex(random_bytes(4)); mkdir($dir); putenv("PORTAL_DATA=$dir");
require __DIR__ . '/../../site/private/lib.php';
$open = fn(string $f): PDO => new PDO("sqlite:$f", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$v1 = $open("$dir/portal.sqlite"); $v1->exec('PRAGMA journal_mode = WAL');
foreach (SCHEMA as $t) $v1->exec("CREATE TABLE $t");
$v1->exec("INSERT INTO profiles (id, email, full_name, created_at) VALUES ('p1', 'a@x.test', 'Ama', 'c');
  INSERT INTO clients (id, name, partner_id, created_at) VALUES ('c1', 'Bakery', 'p1', 'c');
  INSERT INTO referrals (id, partner_id, business, email, budget, status, client_id, created_at) VALUES ('r1', 'p1', 'Bakery', 'b@x.test', 5, 'approved', 'c1', 'c'), ('r2', 'p1', 'Gym', NULL, 0, 'pending', NULL, 'c');
  INSERT INTO referral_flags (referral_id, note, created_at) VALUES ('r2', 'n', 'c');
  PRAGMA user_version = 1");
$old = 'id, partner_id, business, email, budget, status, decision_note, client_id, created_at';
$all = fn(PDO $p): string => json_encode(array_map(fn($q) => $p->query($q)->fetchAll(), ["SELECT $old FROM referrals ORDER BY id", 'SELECT * FROM referral_flags', 'SELECT * FROM clients', 'SELECT * FROM profiles']));
$before = $all($v1); unset($v1);
$ok = function (string $n, bool $y): void { if (!$y) { fwrite(STDERR, "FAIL $n\n"); exit(1); } };
$ok('records unchanged', $all(db()) === $before);
$ok('version 2', (int)db()->query('PRAGMA user_version')->fetchColumn() === 2);
$ok('new columns are empty', row("SELECT contact, phone FROM referrals WHERE id = 'r1'") === ['contact' => null, 'phone' => null]);
$ok('old approvals are not sent', rows('SELECT * FROM lead_queue') === []);
$copies = glob("$dir/before-version-2-*.sqlite"); $ok('one copy kept', count($copies) === 1 && $all($open($copies[0])) === $before);
array_map('unlink', glob("$dir/*")); rmdir($dir);
echo "the upgrade keeps every record\n";
