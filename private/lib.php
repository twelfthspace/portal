<?php
/* The partner portal on our own server: storage, sessions, sign-in and email.
   Records, photos and files are kept in portal-data, outside the web folder and outside this repository. */
declare(strict_types=1);
const MAIL_FROM = 'us@twelfthspace.com';
const COOKIE = 'tsportal';
const STAY = 60 * 60 * 24 * 60;
const FRESH = 1800; /* a password can be set this long after proving who you are */
const KEEP_DAYS = 60;
const EMAIL_RE = '/^[^@\s]+@[^@\s]+\.[^@\s]+$/';

/* A problem the person can read. */
class No extends Exception { public function __construct(string $m, public int $status = 400) { parent::__construct($m); } }

function live(): bool { return !getenv('PORTAL_DATA'); }
/* The real portal is the one in the partners folder. Anywhere else it is a copy to try out. */
function real(): bool { return live() ? str_contains(__DIR__, '/twelfthspace.com/public_html/partners/') : getenv('PORTAL_REAL') === '1'; }
/* Beside the web folder, never inside it: .../public_html/partners/private -> .../portal-data */
function data_dir(): string {
  if (!live()) return getenv('PORTAL_DATA');
  $i = strpos(__DIR__, '/public_html');
  if ($i === false) throw new Exception('no web folder in ' . __DIR__);
  return substr(__DIR__, 0, $i) . '/portal-data';
}
const SCHEMA = [
  "profiles (id TEXT PRIMARY KEY, role TEXT NOT NULL DEFAULT 'partner' CHECK (role IN ('admin','partner','accounts')), status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended','removed')), full_name TEXT NOT NULL DEFAULT '', email TEXT NOT NULL UNIQUE, phone TEXT, city TEXT, created_at TEXT NOT NULL, account_mask TEXT, avatar_path TEXT, notify_email INT NOT NULL DEFAULT 1, notify_alerts INT NOT NULL DEFAULT 1)",
  "logins (id TEXT PRIMARY KEY REFERENCES profiles (id) ON DELETE CASCADE, pass TEXT, invited_at TEXT, last_sign_in_at TEXT, old INT NOT NULL DEFAULT 0)",
  "sessions (hash TEXT PRIMARY KEY, user_id TEXT NOT NULL REFERENCES profiles (id) ON DELETE CASCADE, until_at INT NOT NULL, fresh_at INT NOT NULL DEFAULT 0)",
  "links (hash TEXT PRIMARY KEY, user_id TEXT NOT NULL REFERENCES profiles (id) ON DELETE CASCADE, type TEXT NOT NULL, until_at INT NOT NULL)",
  "attempts (k TEXT NOT NULL, at INT NOT NULL)",
  "meta (k TEXT PRIMARY KEY, v TEXT NOT NULL)",
  "settings (id INTEGER PRIMARY KEY CHECK (id = 1), hold_days INT NOT NULL DEFAULT 5 CHECK (hold_days BETWEEN 0 AND 60), invite_expiry_days INT NOT NULL DEFAULT 1 CHECK (invite_expiry_days BETWEEN 1 AND 30))",
  "clients (id TEXT PRIMARY KEY, name TEXT NOT NULL CHECK (length(trim(name)) > 0), contact TEXT, email TEXT, partner_id TEXT NOT NULL REFERENCES profiles (id), created_at TEXT NOT NULL)",
  "projects (id TEXT PRIMARY KEY, client_id TEXT NOT NULL REFERENCES clients (id), name TEXT NOT NULL CHECK (length(trim(name)) > 0), budget INT NOT NULL CHECK (budget > 0), rate_bp INT NOT NULL CHECK (rate_bp BETWEEN 1 AND 10000), status TEXT NOT NULL DEFAULT 'not_started' CHECK (status IN ('not_started','in_progress','on_hold','completed','cancelled')), created_at TEXT NOT NULL)",
  /* partner_id and rate_bp are copied from the project when the payment is recorded, so later changes never rewrite past commission */
  "payments (id TEXT PRIMARY KEY, project_id TEXT NOT NULL REFERENCES projects (id), partner_id TEXT NOT NULL REFERENCES profiles (id), rate_bp INT NOT NULL CHECK (rate_bp BETWEEN 1 AND 10000), received_on TEXT NOT NULL, amount INT NOT NULL CHECK (amount > 0), tax INT NOT NULL DEFAULT 0 CHECK (tax >= 0), refunded INT NOT NULL DEFAULT 0 CHECK (refunded >= 0), reversed INT NOT NULL DEFAULT 0, method TEXT NOT NULL CHECK (method IN ('mobile_money','bank_transfer','cash')), reference TEXT NOT NULL CHECK (length(trim(reference)) > 0), commission INT NOT NULL DEFAULT 0, recorded_by TEXT, created_at TEXT NOT NULL, CHECK (tax <= amount), CHECK (refunded <= amount - tax))",
  "payouts (id TEXT PRIMARY KEY, code TEXT NOT NULL UNIQUE, partner_id TEXT NOT NULL REFERENCES profiles (id), paid_on TEXT NOT NULL, amount INT NOT NULL CHECK (amount > 0), method TEXT NOT NULL CHECK (method IN ('mobile_money','bank_transfer')), reference TEXT NOT NULL CHECK (length(trim(reference)) > 0), account_mask TEXT, voided INT NOT NULL DEFAULT 0, recorded_by TEXT, created_at TEXT NOT NULL)",
  "adjustments (id TEXT PRIMARY KEY, partner_id TEXT NOT NULL REFERENCES profiles (id), amount INT NOT NULL CHECK (amount <> 0), reason TEXT NOT NULL CHECK (length(trim(reason)) >= 3), created_on TEXT NOT NULL, created_by TEXT, created_at TEXT NOT NULL)",
  "referrals (id TEXT PRIMARY KEY, partner_id TEXT NOT NULL REFERENCES profiles (id), business TEXT NOT NULL CHECK (length(trim(business)) > 0), email TEXT, budget INT NOT NULL DEFAULT 0 CHECK (budget >= 0), status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','flagged','approved','rejected')), decision_note TEXT, client_id TEXT REFERENCES clients (id), created_at TEXT NOT NULL)",
  "referral_flags (referral_id TEXT PRIMARY KEY REFERENCES referrals (id) ON DELETE CASCADE, matched_referral_id TEXT, matched_client_id TEXT, note TEXT NOT NULL, created_at TEXT NOT NULL)",
  "messages (id TEXT PRIMARY KEY, partner_id TEXT NOT NULL REFERENCES profiles (id), sender_id TEXT NOT NULL REFERENCES profiles (id), body TEXT NOT NULL, read_at TEXT, created_at TEXT NOT NULL, attachments TEXT NOT NULL DEFAULT '[]', edited_at TEXT)",
  "announcements (id TEXT PRIMARY KEY, title TEXT NOT NULL CHECK (length(trim(title)) >= 3), body TEXT NOT NULL CHECK (length(trim(body)) >= 10), pinned INT NOT NULL DEFAULT 0, created_by TEXT, created_at TEXT NOT NULL)",
  "announcement_reads (announcement_id TEXT NOT NULL REFERENCES announcements (id) ON DELETE CASCADE, user_id TEXT NOT NULL REFERENCES profiles (id) ON DELETE CASCADE, read_at TEXT NOT NULL, PRIMARY KEY (announcement_id, user_id))",
  "channels (id TEXT PRIMARY KEY, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL CHECK (length(trim(name)) BETWEEN 2 AND 40), description TEXT CHECK (description IS NULL OR length(description) <= 200), admin_only INT NOT NULL DEFAULT 0, archived INT NOT NULL DEFAULT 0, position INT NOT NULL DEFAULT 0, created_by TEXT, created_at TEXT NOT NULL)",
  "channel_reads (user_id TEXT NOT NULL REFERENCES profiles (id) ON DELETE CASCADE, channel_id TEXT NOT NULL REFERENCES channels (id) ON DELETE CASCADE, last_read_at TEXT NOT NULL, PRIMARY KEY (user_id, channel_id))",
  "community_messages (id TEXT PRIMARY KEY, sender_id TEXT NOT NULL REFERENCES profiles (id), body TEXT NOT NULL, created_at TEXT NOT NULL, channel_id TEXT NOT NULL REFERENCES channels (id), parent_id TEXT REFERENCES community_messages (id) ON DELETE CASCADE, attachments TEXT NOT NULL DEFAULT '[]', mentions TEXT NOT NULL DEFAULT '[]', edited_at TEXT)",
  "message_reactions (id TEXT PRIMARY KEY, message_type TEXT NOT NULL CHECK (message_type IN ('community','dm')), message_id TEXT NOT NULL, user_id TEXT NOT NULL REFERENCES profiles (id) ON DELETE CASCADE, emoji TEXT NOT NULL CHECK (length(emoji) BETWEEN 1 AND 16), created_at TEXT NOT NULL, UNIQUE (message_type, message_id, user_id, emoji))",
  "notifications (n INTEGER PRIMARY KEY AUTOINCREMENT, id TEXT NOT NULL UNIQUE, user_id TEXT NOT NULL REFERENCES profiles (id) ON DELETE CASCADE, text TEXT NOT NULL, link TEXT, read_at TEXT, created_at TEXT NOT NULL, emailed_at TEXT)",
  "payout_accounts (partner_id TEXT PRIMARY KEY REFERENCES profiles (id), kind TEXT NOT NULL CHECK (kind IN ('momo','bank')), provider TEXT NOT NULL CHECK (length(trim(provider)) BETWEEN 2 AND 60), account_number TEXT NOT NULL, account_name TEXT NOT NULL CHECK (length(trim(account_name)) BETWEEN 2 AND 100), branch TEXT CHECK (branch IS NULL OR length(branch) <= 100), updated_at TEXT NOT NULL, updated_by TEXT)",
  "audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT NOT NULL, actor_id TEXT, action TEXT NOT NULL, entity TEXT NOT NULL, entity_id TEXT, reason TEXT, old_row TEXT, new_row TEXT)",
  "files (bucket TEXT NOT NULL, path TEXT NOT NULL, type TEXT NOT NULL, size INT NOT NULL, disk TEXT NOT NULL, created_at TEXT NOT NULL, PRIMARY KEY (bucket, path))",
  "presence (user_id TEXT PRIMARY KEY REFERENCES profiles (id) ON DELETE CASCADE, seen INT NOT NULL, typing_in TEXT, typing_at INT NOT NULL DEFAULT 0)",
];
function db(): PDO {
  static $p;
  if ($p) return $p;
  $dir = data_dir();
  if (!is_dir($dir)) mkdir($dir, 0700, true);
  if (live()) { ini_set('log_errors', '1'); ini_set('error_log', "$dir/errors.txt"); }
  $p = new PDO("sqlite:$dir/portal.sqlite", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
  $p->exec('PRAGMA busy_timeout = 10000');
  $p->exec('PRAGMA foreign_keys = ON');
  if ((int)$p->query('PRAGMA user_version')->fetchColumn() < 1) {
    $p->exec('PRAGMA journal_mode = WAL');
    $p->exec('BEGIN IMMEDIATE');
    foreach (SCHEMA as $t) $p->exec("CREATE TABLE IF NOT EXISTS $t");
    foreach (['payments_method_ref ON payments (method, lower(reference))', 'payouts_method_ref ON payouts (method, lower(reference))'] as $i) $p->exec("CREATE UNIQUE INDEX IF NOT EXISTS $i");
    foreach (['payments (partner_id)', 'messages (partner_id, created_at)', 'community_messages (channel_id, created_at)', 'notifications (user_id, n)', 'message_reactions (message_type, message_id)', 'attempts (k, at)'] as $n => $i) $p->exec("CREATE INDEX IF NOT EXISTS ix$n ON $i");
    /* Commission always follows the payment. Triggers, because the server's SQLite may be too old for generated columns. */
    foreach (['i' => 'INSERT', 'u' => 'UPDATE OF amount, tax, refunded, reversed, rate_bp'] as $n => $on)
      $p->exec("CREATE TRIGGER IF NOT EXISTS commission_$n AFTER $on ON payments BEGIN UPDATE payments SET commission = CASE WHEN reversed THEN 0 ELSE max(0, amount - tax - refunded) * rate_bp / 10000 END WHERE id = new.id; END");
    $p->exec('PRAGMA user_version = 1');
    $p->exec('COMMIT');
  }
  /* Steps for a database that already holds records. Each runs once, in order. */
  if ((int)$p->query('PRAGMA user_version')->fetchColumn() < 2) {
    if ($p->query('SELECT 1 FROM profiles LIMIT 1')->fetch()) copy_db("$dir/before-version-2-" . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sqlite');
    $p->exec('BEGIN IMMEDIATE');
    if ((int)$p->query('PRAGMA user_version')->fetchColumn() < 2) { /* another visitor may have just done it */
      foreach (['contact', 'phone'] as $c) $p->exec("ALTER TABLE referrals ADD COLUMN $c TEXT");
      $p->exec('CREATE TABLE IF NOT EXISTS lead_queue (referral_id TEXT PRIMARY KEY REFERENCES referrals (id) ON DELETE CASCADE, tries INT NOT NULL DEFAULT 0, next_at INT NOT NULL DEFAULT 0)');
      $p->exec('PRAGMA user_version = 2');
    }
    $p->exec('COMMIT');
  }
  return $p;
}
/* practice: a copy to try out. live: the real portal. */
function stage(): string { return real() ? 'live' : 'practice'; }
function run(string $sql, array $a = []): PDOStatement { $s = db()->prepare($sql); $s->execute($a); return $s; }
function row(string $sql, array $a = []): ?array { return run($sql, $a)->fetch() ?: null; }
function rows(string $sql, array $a = []): array { return run($sql, $a)->fetchAll(); }
function meta(string $k, string $v): void { run('INSERT INTO meta (k, v) VALUES (?, ?) ON CONFLICT (k) DO UPDATE SET v = excluded.v', [$k, $v]); }
function meta_get(string $k, string $else = ''): string { return row('SELECT v FROM meta WHERE k = ?', [$k])['v'] ?? $else; }
/* Everything inside happens, or none of it. */
function together(callable $f): mixed {
  db()->exec('BEGIN IMMEDIATE');
  try { $r = $f(); db()->exec('COMMIT'); return $r; }
  catch (Throwable $e) { db()->exec('ROLLBACK'); throw $e; }
}
function hashed(string $t): string { return hash('sha256', $t); }
function uuid(): string { $b = random_bytes(16); $b[6] = chr(ord($b[6]) & 15 | 64); $b[8] = chr(ord($b[8]) & 63 | 128); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)); }
/* Same form as the old records, so the two sort together. */
function now(): string { return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u') . '+00:00'; }
function today(): string { return gmdate('Y-m-d'); }

function headers_out(): void {
  header('X-Content-Type-Options: nosniff');
  header('Referrer-Policy: no-referrer');
  header('X-Robots-Tag: noindex, nofollow, noarchive');
  header('Cache-Control: no-store');
}
/* Written here, never taken from the request, because it goes into emailed links. */
function portal_url(): string { return !live() ? 'http://127.0.0.1:' . $_SERVER['SERVER_PORT'] . '/' : 'https://partners.twelfthspace.com/'; }

/* ---- sessions ---- */
function cookie_set(string $v, int $until): void {
  setcookie(COOKIE, $v, ['expires' => $until, 'path' => '/', 'secure' => live(), 'httponly' => true, 'samesite' => 'Lax']);
  $_COOKIE[COOKIE] = $v;
}
function cookie_hash(): string { $t = $_COOKIE[COOKIE] ?? ''; return is_string($t) && strlen($t) === 64 ? hashed($t) : ''; }
/* Who is asking: their profile, with fresh_at from the session. Null when not signed in. */
function me(bool $again = false): ?array {
  static $me = false;
  if ($me === false || $again) {
    $h = cookie_hash();
    $me = $h === '' ? null : row('SELECT p.*, s.fresh_at FROM sessions s JOIN profiles p ON p.id = s.user_id WHERE s.hash = ? AND s.until_at > ?', [$h, time()]);
  }
  return $me;
}
function sign_in(string $id): void {
  $old = cookie_hash(); $t = bin2hex(random_bytes(32));
  run('DELETE FROM sessions WHERE until_at < ? OR hash = ?', [time(), $old]);
  run('INSERT INTO sessions (hash, user_id, until_at, fresh_at) VALUES (?, ?, ?, ?)', [hashed($t), $id, time() + STAY, time()]);
  run('UPDATE logins SET last_sign_in_at = ? WHERE id = ?', [now(), $id]);
  cookie_set($t, time() + STAY);
  me(true);
}
/* Slow down guessing: per address, and overall. */
function tries(string $k, int $mine, int $all): bool {
  $n = fn(string $k): int => (int)row('SELECT COUNT(*) AS n FROM attempts WHERE k = ? AND at > ?', [$k, time() - 900])['n'];
  return $n(hashed($k . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''))) >= $mine || $n($k) >= $all;
}
function tried(string $k): void {
  run('DELETE FROM attempts WHERE at < ?', [time() - 900]);
  foreach ([hashed($k . '|' . ($_SERVER['REMOTE_ADDR'] ?? '')), $k] as $x) run('INSERT INTO attempts (k, at) VALUES (?, ?)', [$x, time()]);
}
function new_link(string $id, string $type, int $seconds): string {
  $t = bin2hex(random_bytes(32));
  run('DELETE FROM links WHERE until_at < ? OR (user_id = ? AND type = ?)', [time(), $id, $type]);
  run('INSERT INTO links (hash, user_id, type, until_at) VALUES (?, ?, ?, ?)', [hashed($t), $id, $type, time() + $seconds]);
  return $t;
}
/* Works once. */
function use_link(string $t, string $type): ?string {
  $l = strlen($t) === 64 ? row("SELECT l.user_id FROM links l JOIN profiles p ON p.id = l.user_id WHERE l.hash = ? AND l.type = ? AND l.until_at > ? AND p.status = 'active'", [hashed($t), $type, time()]) : null;
  if ($l) run('DELETE FROM links WHERE hash = ?', [hashed($t)]);
  return $l['user_id'] ?? null;
}

/* ---- email, sent after the page has its answer ---- */
require __DIR__ . '/email.php';
final class Post { public static array $out = []; }
function later_mail(string $to, string $subject, string $hi, array $m, ?callable $done = null): void {
  Post::$out[] = [$to, $subject, email_html($hi, $m), email_text($hi, $m), $done];
}
/* While this is a practice copy, partners must not get mail from it. Only the owner's own password link is sent. */
function mail_allowed(string $id): bool { return stage() !== 'practice' || row("SELECT 1 FROM profiles WHERE id = ? AND role = 'admin'", [$id]) !== null; }
/* Resend signs the emails for twelfthspace.com, so inboxes trust the sender and show the pictures. The key is the one Leads
   keeps in leads-data/settings.json on the same hosting account; it is never copied. Tests give their own file and address. */
function by_resend(string $from, string $to, string $subject, string $html, string $text): bool {
  $i = strpos(__DIR__, '/domains/');
  $f = getenv('MAIL_KEYS') ?: (live() && $i !== false ? substr(__DIR__, 0, $i) . '/domains/leads.twelfthspace.com/leads-data/settings.json' : '');
  $key = $f !== '' && is_readable($f) ? (json_decode((string)file_get_contents($f), true)['RESEND_API_KEY'] ?? '') : '';
  if (!is_string($key) || $key === '') return false;
  $c = curl_init((getenv('MAIL_API') ?: 'https://api.resend.com') . '/emails');
  curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode(['from' => $from, 'to' => [$to], 'subject' => $subject, 'html' => $html, 'text' => $text, 'headers' => ['Auto-Submitted' => 'auto-generated']], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]);
  curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
  return $code >= 200 && $code < 300;
}
/* If Resend cannot take it, the hosting's own mail server sends it. */
function send_mail(): void {
  foreach (Post::$out as [$to, $subject, $html, $text, $done]) {
    if (strcasecmp($to, MAIL_FROM) === 0) $to = 'Twelfthspace <' . MAIL_FROM . '>'; // or Gmail's Sent list shows it as "us"
    $subject = preg_replace('/[\r\n]+/', ' ', $subject); $from = 'Twelfthspace Partners <' . MAIL_FROM . '>';
    if (by_resend($from, $to, $subject, $html, $text)) {
      if ($done) $done();
      file_put_contents(data_dir() . '/mail.txt', gmdate('c') . " taken by Resend\n"); continue;
    }
    $b = 'b' . bin2hex(random_bytes(12));
    $part = fn(string $type, string $v): string => "--$b\r\nContent-Type: $type; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($v));
    $body = $part('text/plain', $text) . $part('text/html', $html) . "--$b--\r\n";
    $subject = mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n");
    if (live()) $ok = mail($to, $subject, $body, ['From' => $from, 'MIME-Version' => '1.0', 'Content-Type' => "multipart/alternative; boundary=\"$b\"", 'Auto-Submitted' => 'auto-generated'], '-f' . MAIL_FROM);
    else $ok = (bool)file_put_contents(data_dir() . '/outbox.txt', json_encode(['to' => $to, 'subject' => $subject, 'text' => $text, 'html' => $html], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
    if ($ok && $done) $done();
    file_put_contents(data_dir() . '/mail.txt', gmdate('c') . ($ok ? " taken by the mail server\n" : " refused by the mail server\n"));
  }
  Post::$out = [];
}

/* A whole copy of the records. The name appears only once the copy is complete. */
function copy_db(string $f): void {
  $tmp = $f . '.' . bin2hex(random_bytes(4));
  $from = new SQLite3(data_dir() . '/portal.sqlite', SQLITE3_OPEN_READONLY); $to = new SQLite3($tmp);
  $done = $from->backup($to); $from->close(); $to->close();
  if (!$done) { @unlink($tmp); throw new Exception('the copy of the records failed'); }
  rename($tmp, $f);
}

/* ---- one safe copy a day, taken before the day's first change ---- */
function keep_day(): void {
  $dir = data_dir() . '/backups'; $f = "$dir/portal-" . today() . '.sqlite';
  if (is_file($f)) return;
  if (!is_dir($dir)) mkdir($dir, 0700, true);
  copy_db($f);
  $all = glob("$dir/portal-*.sqlite"); sort($all);
  foreach (array_slice($all, 0, -KEEP_DAYS) as $x) unlink($x);
}
