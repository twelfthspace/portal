<?php
/* Who may read and change what. These are the same rules the old database enforced
   (supabase/migrations), written out here because SQLite has no row level security. */
declare(strict_types=1);
const BOOLS = ['reversed', 'voided', 'pinned', 'admin_only', 'archived', 'notify_email', 'notify_alerts'];
const LISTS = ['attachments', 'mentions', 'old_row', 'new_row'];
const HIDDEN = ['n', 'emailed_at', 'fresh_at'];
const CHAT = ['community_messages', 'messages', 'message_reactions'];

function is_active(): bool { return (me()['status'] ?? '') === 'active'; }
function is_admin(): bool { return is_active() && in_array(me()['role'], ['admin', 'accounts'], true); }
function is_owner(): bool { return is_active() && me()['role'] === 'admin'; }
function uid(): string { return me()['id']; }
function need(bool $ok, string $why = 'You are not allowed to do this.'): void { if (!$ok) throw new No($why, 403); }
function need_admin(): void { need(is_admin(), 'Only an active admin can do this.'); }
function need_owner(): void { need(is_owner(), 'Only the owner can do this.'); }
function reason(mixed $r): string { if (!is_string($r) || mb_strlen(trim($r)) < 3) throw new No('Enter a reason of at least a few words.'); return trim($r); }

/* Turns a stored row into what the page expects: true and false, and lists. */
function shown(array $r): array {
  foreach ($r as $k => $v) {
    if (in_array($k, HIDDEN, true)) unset($r[$k]);
    elseif (in_array($k, BOOLS, true)) $r[$k] = (bool)$v;
    elseif (in_array($k, LISTS, true)) $r[$k] = $v === null ? null : json_decode((string)$v);
  }
  return $r;
}

/* ---------- reading ---------- */
/* The rows of each table this person may see, as a condition. Null means none at all. */
function may_read(string $table): ?array {
  $me = uid(); $a = is_admin(); $u = is_active();
  $own = fn(string $col): ?array => $a ? ['1', []] : ($u ? ["$col = ?", [$me]] : null);
  return match ($table) {
    'profiles' => $a ? ['1', []] : ['id = ?', [$me]],
    'settings', 'announcements', 'channels', 'community_messages' => $u ? ['1', []] : null,
    'clients', 'payments', 'payouts', 'adjustments', 'referrals', 'messages', 'payout_accounts' => $own('partner_id'),
    'projects' => $a ? ['1', []] : ($u ? ['(client_id IN (SELECT id FROM clients WHERE partner_id = ?) OR id IN (SELECT project_id FROM payments WHERE partner_id = ?))', [$me, $me]] : null),
    'referral_flags', 'audit_log' => $a ? ['1', []] : null,
    'announcement_reads', 'channel_reads', 'notifications' => ['user_id = ?', [$me]],
    'message_reactions' => $a ? ['1', []] : ($u ? ["(message_type = 'community' OR message_id IN (SELECT id FROM messages WHERE partner_id = ?))", [$me]] : null),
    default => throw new No('Not found.', 404),
  };
}
function cols(string $table): array {
  static $c = [];
  return $c[$table] ??= array_column(rows("SELECT name FROM pragma_table_xinfo('$table') WHERE hidden <> 1"), 'name');
}
/* Only equals and one-of, on columns that exist. */
function where(string $table, mixed $f): array {
  $sql = []; $args = [];
  foreach (is_array($f) ? $f : [] as $x) {
    [$col, $op, $v] = array_pad(is_array($x) ? $x : [], 3, null);
    if (!in_array($col, cols($table), true) || in_array($col, HIDDEN, true)) throw new No('Bad request.');
    $vals = $op === 'in' ? $v : [$v];
    if (!is_array($vals) || !array_is_list($vals) || count($vals) > 500) throw new No('Bad request.');
    foreach ($vals as $k => $y) { if (!is_scalar($y)) throw new No('Bad request.'); if (is_bool($y)) $vals[$k] = (int)$y; }
    $sql[] = $vals ? "$col IN (" . implode(',', array_fill(0, count($vals), '?')) . ')' : '0';
    array_push($args, ...$vals);
  }
  return [$sql ? implode(' AND ', $sql) : '1', $args];
}
function read_rows(string $table, array $o): array {
  if ($table === 'partner_balances') return balances();
  $may = may_read($table);
  if (!$may) return [];
  [$w, $args] = where($table, $o['where'] ?? []);
  $order = [];
  foreach ($o['order'] ?? [] as $x) { if (!in_array($x[0] ?? '', cols($table), true)) throw new No('Bad request.'); $order[] = $x[0] . (($x[1] ?? true) ? '' : ' DESC'); }
  $order[] = 'rowid';
  $limit = max(1, min(20000, (int)($o['limit'] ?? 20000)));
  return array_map('shown', rows("SELECT * FROM $table WHERE $may[0] AND $w ORDER BY " . implode(', ', $order) . " LIMIT $limit", [...$may[1], ...$args]));
}

/* ---------- money ---------- */
/* Money received up to this day has finished its hold of so many working days. */
function add_work_days(string $d, int $n): string {
  $t = new DateTimeImmutable($d, new DateTimeZone('UTC'));
  while ($n > 0) { $t = $t->modify('+1 day'); if ((int)$t->format('N') < 6) $n--; }
  return $t->format('Y-m-d');
}
function balance(array $p): array {
  $hold = (int)(row('SELECT hold_days FROM settings WHERE id = 1')['hold_days'] ?? 5);
  $com = $held = 0;
  foreach (rows('SELECT received_on, sum(commission) AS c FROM payments WHERE partner_id = ? GROUP BY received_on', [$p['id']]) as $x) { $com += $x['c']; if (add_work_days($x['received_on'], $hold) > today()) $held += $x['c']; }
  $adj = (int)row('SELECT coalesce(sum(amount), 0) AS n FROM adjustments WHERE partner_id = ?', [$p['id']])['n'];
  $paid = (int)row('SELECT coalesce(sum(amount), 0) AS n FROM payouts WHERE partner_id = ? AND NOT voided', [$p['id']])['n'];
  $bal = $com + $adj - $paid;
  return ['partner_id' => $p['id'], 'full_name' => $p['full_name'], 'earned' => $com + $adj, 'paid' => $paid, 'held' => $held, 'balance' => $bal, 'available' => max(0, $bal - $held)];
}
function balances(): array {
  if (!is_active()) return [];
  return array_map('balance', is_admin() ? rows("SELECT id, full_name FROM profiles WHERE role = 'partner' ORDER BY rowid") : rows("SELECT id, full_name FROM profiles WHERE role = 'partner' AND id = ?", [uid()]));
}

/* ---------- history and notifications ---------- */
function audit(string $action, string $entity, ?array $old, ?array $new, ?string $reason = null, ?string $id = null): void {
  $j = fn(?array $r): ?string => $r === null ? null : json_encode(shown($r), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  run('INSERT INTO audit_log (at, actor_id, action, entity, entity_id, reason, old_row, new_row) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
    [now(), me()['id'] ?? null, $action, $entity, $id ?? (string)(($new ?? $old)['id'] ?? '') ?: null, $reason, $j($old), $j($new)]);
}
/* $mail says how the email looks, see email.php. Its link and the way to turn emails off are added here. */
function notify(string $user, string $text, string $link, array $mail): void {
  $p = row("SELECT email, full_name, role, notify_email, status FROM profiles WHERE id = ?", [$user]);
  if (!$p) return;
  $id = uuid();
  run('INSERT INTO notifications (id, user_id, text, link, created_at) VALUES (?, ?, ?, ?, ?)', [$id, $user, $text, $link, now()]);
  if (!$p['notify_email'] || $p['status'] !== 'active' || stage() === 'practice') return;
  later_mail($p['email'], mb_strlen($text) > 90 ? mb_substr($text, 0, 87) . '…' : $text, $p['full_name'],
    $mail + ['link' => portal_url() . '#' . $link, 'off' => portal_url() . ($p['role'] === 'partner' ? '#partner-profile' : '#admin-settings')],
    fn() => run('UPDATE notifications SET emailed_at = ? WHERE id = ?', [now(), $id]));
}
function notify_admins(string $text, string $link, array $mail): void { foreach (rows("SELECT id FROM profiles WHERE role IN ('admin','accounts') AND status = 'active'") as $p) notify($p['id'], $text, $link, $mail); }
function name_of(string $id): string { return row('SELECT full_name FROM profiles WHERE id = ?', [$id])['full_name'] ?? ''; }
function touch_chat(string $table): void { if (in_array($table, CHAT, true)) meta("rev:$table", (string)((int)meta_get("rev:$table", '0') + 1)); }

/* ---------- changing ---------- */
/* Which columns can be sent for each table. Anything else is refused. */
const CAN_ADD = [
  'clients' => ['name', 'contact', 'email', 'partner_id'], 'projects' => ['client_id', 'name', 'budget', 'rate_bp', 'status'],
  'payments' => ['project_id', 'received_on', 'amount', 'tax', 'method', 'reference'], 'adjustments' => ['partner_id', 'amount', 'reason'],
  'referrals' => ['business', 'contact', 'email', 'phone', 'budget'], 'announcements' => ['title', 'body', 'pinned'], 'announcement_reads' => ['announcement_id'],
  'channels' => ['slug', 'name', 'description', 'admin_only', 'position'], 'channel_reads' => ['channel_id', 'last_read_at'],
  'community_messages' => ['channel_id', 'parent_id', 'body', 'attachments', 'mentions'], 'messages' => ['partner_id', 'body', 'attachments'],
  'message_reactions' => ['message_type', 'message_id', 'emoji'], 'payout_accounts' => ['partner_id', 'kind', 'provider', 'account_number', 'account_name', 'branch'],
];
const CAN_EDIT = [
  'profiles' => ['full_name', 'phone', 'city', 'account_mask', 'avatar_path', 'notify_email', 'notify_alerts'], 'settings' => ['hold_days', 'invite_expiry_days'],
  'clients' => ['name', 'contact', 'email'], 'projects' => ['name', 'budget', 'status'], 'announcements' => ['title', 'body', 'pinned'],
  'channels' => ['name', 'description', 'admin_only', 'archived', 'position'], 'community_messages' => ['body'], 'messages' => ['body', 'read_at'],
  'notifications' => ['read_at'], 'payout_accounts' => ['kind', 'provider', 'account_number', 'account_name', 'branch'],
];
const NUMBERS = ['budget', 'rate_bp', 'amount', 'tax', 'position', 'hold_days', 'invite_expiry_days'];
const AUDITED = ['profiles', 'settings', 'clients', 'projects', 'payments', 'payouts', 'adjustments', 'referrals', 'announcements', 'channels'];

/* Checks the shape of what was sent and nothing more. */
function clean(array $row, array $allowed): array {
  $out = [];
  foreach ($row as $k => $v) {
    if (!in_array($k, $allowed, true)) throw new No('You are not allowed to set ' . preg_replace('/\W/', '', (string)$k) . '.', 403);
    if (in_array($k, BOOLS, true)) { if (!is_bool($v)) throw new No('Some of these details are not valid.'); $v = (int)$v; }
    elseif (in_array($k, NUMBERS, true)) { if (!is_int($v)) throw new No('Enter a whole number.'); }
    elseif (in_array($k, LISTS, true)) { if (!is_array($v) || !array_is_list($v)) throw new No('Some of these details are not valid.'); }
    elseif ($v !== null && !is_string($v)) throw new No('Some of these details are not valid.');
    if (is_string($v) && mb_strlen($v) > 10000) throw new No('That is too long.');
    if (in_array($k, ['read_at', 'last_read_at'], true) && $v !== null) $v = now();
    $out[$k] = $v;
  }
  return $out;
}
function a_day(mixed $d): bool { return is_string($d) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]); }
function mask_ok(?string $m): void { if ($m !== null && preg_match('/\d{5,}/', $m)) throw new No('account_mask: enter only a masked account such as ****1234.'); }
function is_partner(mixed $id): bool { return is_string($id) && row("SELECT 1 FROM profiles WHERE id = ? AND role = 'partner'", [$id]) !== null; }
function put(string $table, array $r): array {
  foreach ($r as $k => $v) if (is_array($v)) $r[$k] = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  run("INSERT INTO $table (" . implode(', ', array_keys($r)) . ') VALUES (' . implode(', ', array_fill(0, count($r), '?')) . ')', array_values($r));
  $new = row("SELECT * FROM $table WHERE rowid = last_insert_rowid()");
  if (in_array($table, AUDITED, true)) audit('insert', $table, null, $new);
  touch_chat($table);
  return $new;
}
function change(string $table, string $key, array $old, array $set, ?string $reason = null): array {
  foreach ($set as $k => $v) if (is_array($v)) $set[$k] = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  run("UPDATE $table SET " . implode(', ', array_map(fn($k) => "$k = ?", array_keys($set))) . " WHERE $key = ?", [...array_values($set), $old[$key]]);
  $new = row("SELECT * FROM $table WHERE $key = ?", [$old[$key]]);
  if (in_array($table, AUDITED, true)) audit('update', $table, $old, $new, $reason);
  touch_chat($table);
  return $new;
}
function message_ok(string $body, array $atts, string $folder): void {
  if (mb_strlen($body) > 4000) throw new No('That message is too long.');
  if (trim($body) === '' && !$atts) throw new No('Write a message first.');
  if (count($atts) > 6) throw new No('Attach up to 6 files.');
  foreach ($atts as $a) if (!is_array($a) || !str_starts_with((string)($a['path'] ?? ''), $folder) || !in_array(mb_strlen((string)($a['name'] ?? '')), range(1, 200), true) || !is_int($a['size'] ?? null) || $a['size'] < 1 || $a['size'] > 26214400)
    throw new No('Attachment is not valid.');
}
function can_see(string $type, string $id): bool {
  if (!is_active()) return false;
  if ($type === 'community') return row('SELECT 1 FROM community_messages WHERE id = ?', [$id]) !== null;
  return $type === 'dm' && row('SELECT 1 FROM messages WHERE id = ?' . (is_admin() ? '' : ' AND partner_id = ?'), is_admin() ? [$id] : [$id, uid()]) !== null;
}
function add_row(string $table, array $in): array {
  $r = clean($in, CAN_ADD[$table] ?? throw new No('You are not allowed to do this.', 403));
  $base = ['id' => uuid()]; $at = ['created_at' => now()]; $me = uid();
  switch ($table) {
    case 'clients': need_admin(); if (!row('SELECT 1 FROM profiles WHERE id = ?', [$r['partner_id'] ?? ''])) throw new No('Partner not found.'); return put($table, $base + $r + $at);
    case 'projects': need_admin(); return put($table, $base + $r + $at);
    case 'adjustments': need_admin(); if (!is_partner($r['partner_id'] ?? null)) throw new No('Partner not found.'); return put($table, $base + $r + ['created_on' => today(), 'created_by' => $me] + $at);
    case 'announcements':
      need_admin(); $new = put($table, $base + $r + ['created_by' => $me] + $at);
      foreach (rows("SELECT id FROM profiles WHERE role = 'partner' AND status = 'active'") as $p) notify($p['id'], 'New announcement: ' . $new['title'], 'partner-announcements',
        ['label' => 'News from the studio', 'title' => $new['title'], 'text' => mail_cut((string)$new['body'], 600), 'button' => 'Read it in the portal']);
      return $new;
    case 'payments':
      need_admin();
      $p = row('SELECT c.partner_id, c.name AS client, p.rate_bp, p.status FROM projects p JOIN clients c ON c.id = p.client_id WHERE p.id = ?', [$r['project_id'] ?? '']) ?? throw new No('Project not found');
      if ($p['status'] === 'cancelled') throw new No('This project is cancelled.');
      if (!a_day($r['received_on'] ?? null)) throw new No('Choose a valid date.');
      if ($r['received_on'] > today()) throw new No('The date received cannot be in the future.');
      $new = put($table, $base + $r + ['partner_id' => $p['partner_id'], 'rate_bp' => $p['rate_bp'], 'recorded_by' => $me] + $at);
      $earn = (int)row('SELECT commission FROM payments WHERE id = ?', [$new['id']])['commission'];
      notify($p['partner_id'], 'Payment received from ' . $p['client'], 'partner-commissions', ['dark' => true, 'label' => 'Commissions', 'title' => 'Payment received from', 'em' => $p['client'],
        'text' => 'A client you introduced has paid the studio.', 'facts' => ['You earn' => mail_money($earn), 'Received on' => mail_day($new['received_on'])], 'button' => 'See your commissions']);
      return $new;
    case 'referrals': return add_referral($r + $base + $at);
    case 'channels':
      need_owner();
      if (!preg_match('/^[a-z0-9][a-z0-9-]{1,30}$/', (string)($r['slug'] ?? ''))) throw new No('Enter a name of at least 2 letters or numbers.');
      return put($table, $base + $r + ['created_by' => $me] + $at);
    case 'community_messages':
      need(is_active());
      $r += ['parent_id' => null, 'attachments' => [], 'mentions' => [], 'body' => ''];
      $c = row('SELECT * FROM channels WHERE id = ? AND NOT archived', [$r['channel_id'] ?? '']);
      need($c && (!$c['admin_only'] || $r['parent_id'] !== null || is_admin()));
      if ($r['parent_id'] !== null && !row('SELECT 1 FROM community_messages WHERE id = ? AND channel_id = ? AND parent_id IS NULL', [$r['parent_id'], $c['id']])) throw new No('Replies must belong to a post in the same channel.');
      foreach ($r['mentions'] as $m) if (!is_string($m)) throw new No('Some of these details are not valid.');
      message_ok((string)$r['body'], $r['attachments'], "community/$me/");
      $new = put($table, $base + $r + ['sender_id' => $me] + $at);
      $who = name_of($me) ?: 'Someone'; $side = fn(array $p): string => $p['role'] === 'partner' ? 'partner' : 'admin'; $tail = $r['parent_id'] ? '~t-' . $r['parent_id'] : '';
      $said = ['from' => $who, 'quote' => mail_words((string)$r['body'], $r['attachments']), 'button' => 'Open the conversation'];
      foreach (array_unique($r['mentions']) as $m) if ($m !== $me && ($p = row("SELECT id, role FROM profiles WHERE id = ? AND status = 'active'", [$m]))) notify($p['id'], "$who mentioned you in #{$c['slug']}", $side($p) . "-messages~{$c['slug']}$tail",
        ['label' => 'Community', 'title' => "$who mentioned you in", 'em' => "#{$c['slug']}"] + $said);
      if ($r['parent_id']) {
        $p = row("SELECT p.id, p.role FROM community_messages m JOIN profiles p ON p.id = m.sender_id WHERE m.id = ? AND p.status = 'active'", [$r['parent_id']]);
        if ($p && $p['id'] !== $me && !in_array($p['id'], $r['mentions'], true)) notify($p['id'], "$who replied to your post in #{$c['slug']}", $side($p) . "-messages~{$c['slug']}$tail",
          ['label' => 'Community', 'title' => "$who replied to you in", 'em' => "#{$c['slug']}"] + $said);
      }
      return $new;
    case 'messages':
      $to = (string)($r['partner_id'] ?? ''); need(is_admin() || (is_active() && $to === $me));
      if (!row('SELECT 1 FROM profiles WHERE id = ?', [$to])) throw new No('Partner not found.');
      $r += ['attachments' => [], 'body' => ''];
      message_ok((string)$r['body'], $r['attachments'], "dm/$to/$me/");
      $new = put($table, $base + $r + ['sender_id' => $me] + $at);
      $said = ['label' => 'Messages', 'from' => $me === $to ? name_of($me) : 'Twelfthspace', 'quote' => mail_words((string)$r['body'], $r['attachments']), 'button' => 'Open the chat'];
      if ($me === $to) notify_admins(name_of($me) . ' sent you a message', "admin-messages~dm-$to", ['title' => name_of($me) . ' sent you', 'em' => 'a message'] + $said);
      else notify($to, 'New message from the studio', 'partner-messages~dm', ['title' => 'New message from', 'em' => 'the studio'] + $said);
      return $new;
    case 'message_reactions': need(can_see((string)($r['message_type'] ?? ''), (string)($r['message_id'] ?? '')));
      // A reaction is an emoji and nothing else: no letters, digits, punctuation or spaces.
      if (!is_string($r['emoji'] ?? null) || preg_match('/^[^\x00-\x7F\p{L}\p{N}\p{P}\p{Z}\p{Cc}]{1,16}$/Du', $r['emoji']) !== 1) throw new No('Choose an emoji.');
      return put($table, $base + $r + ['user_id' => $me] + $at);
    case 'payout_accounts': return payout_account($r, null);
    case 'announcement_reads': need(is_active()); run('INSERT INTO announcement_reads (announcement_id, user_id, read_at) VALUES (?, ?, ?) ON CONFLICT DO NOTHING', [$r['announcement_id'] ?? '', $me, now()]); return [];
    case 'channel_reads': run('INSERT INTO channel_reads (user_id, channel_id, last_read_at) VALUES (?, ?, ?) ON CONFLICT (user_id, channel_id) DO UPDATE SET last_read_at = excluded.last_read_at', [$me, $r['channel_id'] ?? '', now()]); return [];
  }
  throw new No('You are not allowed to do this.', 403);
}
function add_referral(array $r): array {
  need(is_active());
  $r['business'] = trim((string)($r['business'] ?? '')); $r['email'] = trim(mb_strtolower((string)($r['email'] ?? ''))) ?: null;
  foreach (['contact' => 120, 'phone' => 40] as $k => $max) $r[$k] = mb_substr(trim((string)($r[$k] ?? '')), 0, $max) ?: null;
  $new = put('referrals', $r + ['partner_id' => uid()]);
  /* The reason names the other partner, so it goes to referral_flags, which only the studio can read. */
  $same = fn(array $x): bool => mb_strtolower($x['name']) === mb_strtolower($new['business']) || ($new['email'] !== null && mb_strtolower((string)$x['email']) === $new['email']);
  $ref = $cli = $note = null;
  foreach (rows("SELECT r.id, r.business AS name, r.email, p.full_name FROM referrals r JOIN profiles p ON p.id = r.partner_id WHERE r.id <> ? AND r.status <> 'rejected' ORDER BY r.created_at", [$new['id']]) as $x)
    if ($same($x)) { $ref = $x['id']; $note = 'Possible duplicate of referral "' . $x['name'] . '" from ' . $x['full_name'] . '.'; break; }
  if (!$ref) foreach (rows('SELECT c.id, c.name, c.email, p.full_name FROM clients c JOIN profiles p ON p.id = c.partner_id') as $x)
    if ($same($x)) { $cli = $x['id']; $note = 'Same as existing client "' . $x['name'] . '", attributed to ' . $x['full_name'] . '.'; break; }
  if ($note) {
    $new = change('referrals', 'id', $new, ['status' => 'flagged']);
    run('INSERT INTO referral_flags (referral_id, matched_referral_id, matched_client_id, note, created_at) VALUES (?, ?, ?, ?, ?)', [$new['id'], $ref, $cli, $note, now()]);
  }
  notify_admins(name_of(uid()) . ' submitted ' . $new['business'], 'admin-referrals', ['label' => 'Referrals', 'title' => name_of(uid()) . ' referred', 'em' => $new['business'],
    'text' => 'A new referral is waiting for you.', 'facts' => array_filter(['Contact' => (string)$new['contact'], 'Phone' => (string)$new['phone'], 'Email' => (string)$new['email'], 'Budget' => $new['budget'] ? mail_money((int)$new['budget']) : '']), 'button' => 'Review the referral']);
  return $new;
}
function payout_account(array $r, ?array $old): array {
  $id = (string)($old['partner_id'] ?? $r['partner_id'] ?? ''); $me = uid();
  need(is_owner() || (is_active() && $id === $me));
  if (isset($r['account_number']) && !preg_match('/^[0-9]{6,20}$/', $r['account_number'])) throw new No('Enter the full account number (6 to 20 digits).');
  foreach (['provider', 'account_name'] as $k) if (isset($r[$k])) $r[$k] = trim($r[$k]);
  if (array_key_exists('branch', $r)) $r['branch'] = trim((string)$r['branch']) ?: null;
  $r += ['updated_at' => now(), 'updated_by' => $me];
  $new = $old ? change('payout_accounts', 'partner_id', $old, $r) : put('payout_accounts', $r);
  $mask = fn(array $x): array => ['kind' => $x['kind'], 'provider' => $x['provider'], 'account_number' => '•••• ' . substr($x['account_number'], -4), 'account_name' => $x['account_name']];
  audit($old ? 'update' : 'insert', 'payout_accounts', $old ? $mask($old) : null, $mask($new), null, $id);
  $to = $new['provider'] . ' •••• ' . substr($new['account_number'], -4);
  $card = ['label' => 'Payout details', 'facts' => ['New account' => $to, 'Name on it' => (string)$new['account_name']]]; $who = name_of($id) ?: 'A partner';
  if ($me === $id) notify_admins("$who changed their payout details to $to", "admin-partner-$id", $card + ['title' => "$who changed their", 'em' => 'payout details', 'text' => 'Check with them before the next payout if you did not expect this.', 'button' => 'Open their page']);
  else notify($id, "The studio updated your payout details to $to", 'partner-profile', $card + ['title' => 'The studio updated your', 'em' => 'payout details', 'text' => 'Your next payout goes to this account. If it is not right, tell the studio.', 'button' => 'Check your details']);
  return $new;
}
function referral_no(string $business): array { return ['label' => 'Referrals', 'title' => "Your referral $business was", 'em' => 'not accepted', 'text' => 'The reason is in the portal, next to this referral.', 'button' => 'See your referrals']; }
/* Like the old database: rows you may not change are left out without a message. */
function edit_rows(string $table, array $set, mixed $f): int {
  $set = clean($set, CAN_EDIT[$table] ?? throw new No('You are not allowed to do this.', 403));
  if (!$set || !is_array($f) || !$f) throw new No('Bad request.');
  $may = may_read($table); if (!$may) return 0;
  [$w, $args] = where($table, $f); $me = uid(); $n = 0;
  foreach (rows("SELECT * FROM $table WHERE $may[0] AND $w", [...$may[1], ...$args]) as $old) {
    $s = $set;
    switch ($table) {
      case 'profiles':
        if (!is_owner() && !(is_active() && $old['id'] === $me)) continue 2;
        if (isset($s['avatar_path']) && !preg_match('#^' . preg_quote($old['id'], '#') . '/[A-Za-z0-9._-]{1,80}$#', $s['avatar_path'])) throw new No('That photo is not valid.');
        mask_ok($s['account_mask'] ?? null); break;
      case 'settings': case 'channels': if (!is_owner()) continue 2; break;
      case 'clients': case 'projects': case 'announcements': if (!is_admin()) continue 2; break;
      case 'payout_accounts': if (!is_owner() && !(is_active() && $old['partner_id'] === $me)) continue 2; payout_account($s, $old); $n++; continue 2;
      case 'community_messages': case 'messages':
        $mine = $old['sender_id'] === $me;
        if (isset($s['body'])) { need(is_active() && $mine, 'You can only edit your own messages.'); message_ok($s['body'], json_decode($old['attachments'], true), ''); if ($s['body'] !== $old['body']) $s['edited_at'] = now(); }
        /* only the person it was sent to can mark it read */
        if ($mine) unset($s['read_at']);
        if (!$s) continue 2;
        break;
    }
    change($table, isset($old['id']) ? 'id' : 'partner_id', $old, $s); $n++;
  }
  return $n;
}
function remove_rows(string $table, mixed $f): int {
  if (!in_array($table, ['announcements', 'community_messages', 'messages', 'message_reactions'], true)) throw new No('You are not allowed to do this.', 403);
  if (!is_array($f) || !$f) throw new No('Bad request.');
  $may = may_read($table); if (!$may) return 0;
  [$w, $args] = where($table, $f); $me = uid(); $n = 0;
  foreach (rows("SELECT * FROM $table WHERE $may[0] AND $w", [...$may[1], ...$args]) as $old) {
    $ok = match ($table) { 'announcements' => is_admin(), 'message_reactions' => $old['user_id'] === $me, default => is_admin() || (is_active() && $old['sender_id'] === $me) };
    if (!$ok) continue;
    $gone = $table === 'community_messages' ? [$old, ...rows('SELECT * FROM community_messages WHERE parent_id = ?', [$old['id']])] : [$old];
    foreach (array_reverse($gone) as $g) {
      run("DELETE FROM $table WHERE id = ?", [$g['id']]);
      if ($table !== 'message_reactions') audit('delete', $table, $g, null);
      if ($table === 'messages' || $table === 'community_messages') run('DELETE FROM message_reactions WHERE message_type = ? AND message_id = ?', [$table === 'messages' ? 'dm' : 'community', $g['id']]);
    }
    touch_chat($table); $n++;
  }
  return $n;
}

/* ---------- actions with rules of their own ---------- */
function action(string $fn, array $a): mixed {
  $find = fn(string $t, string $k, string $none): array => row("SELECT * FROM $t WHERE id = ?", [is_string($a[$k] ?? null) ? $a[$k] : '']) ?? throw new No($none);
  switch ($fn) {
    case 'community_directory': return is_active() ? rows("SELECT id, full_name, role, avatar_path FROM profiles WHERE status = 'active' ORDER BY rowid") : [];
    case 'pending_invitations': need_admin(); return rows('SELECT p.id, p.email, p.full_name, l.invited_at, p.role FROM logins l JOIN profiles p ON p.id = l.id WHERE l.invited_at IS NOT NULL AND l.last_sign_in_at IS NULL ORDER BY l.invited_at DESC');
    case 'record_payout':
      need_admin();
      if (!is_partner($a['p_partner'] ?? null)) throw new No('Partner not found.');
      if (!a_day($a['p_paid_on'] ?? null) || $a['p_paid_on'] > today()) throw new No('Choose a valid date. It cannot be in the future.');
      $n = $a['p_amount'] ?? null; if (!is_int($n) || $n <= 0) throw new No('Enter the amount paid.');
      $can = balance(row('SELECT id, full_name FROM profiles WHERE id = ?', [$a['p_partner']]))['available'];
      if ($n > $can) throw new No("That is more than this partner can be paid now ($can pesewas available).");
      $mask = trim((string)($a['p_account_mask'] ?? '')) ?: null; mask_ok($mask);
      $seq = (int)meta_get('payout_seq', '0') + 1; meta('payout_seq', (string)$seq);
      $new = put('payouts', ['id' => uuid(), 'code' => 'PO-' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT), 'partner_id' => $a['p_partner'], 'paid_on' => $a['p_paid_on'], 'amount' => $n, 'method' => $a['p_method'] ?? '', 'reference' => trim((string)($a['p_reference'] ?? '')), 'account_mask' => $mask, 'recorded_by' => uid(), 'created_at' => now()]);
      notify($new['partner_id'], 'A payout of GHS ' . number_format($n / 100, 2) . ' was recorded for you', 'partner-payments', ['dark' => true, 'label' => 'Payouts', 'title' => 'You have been paid', 'em' => mail_money($n),
        'text' => 'The studio has recorded this payout for you.', 'facts' => array_filter(['Paid on' => mail_day($new['paid_on']), 'Sent to' => (string)$new['account_mask'], 'Reference' => $new['reference'], 'Payout' => $new['code']]), 'button' => 'See your payouts']);
      return shown($new);
    case 'void_payout': need_admin(); $r = reason($a['p_reason'] ?? null); $x = $find('payouts', 'p_payout', $m = 'Payout not found or already voided.'); if ($x['voided']) throw new No($m); change('payouts', 'id', $x, ['voided' => 1], $r); return null;
    case 'refund_payment':
      need_admin(); $r = reason($a['p_reason'] ?? null); $x = $find('payments', 'p_payment', 'Payment not found.');
      if ($x['reversed']) throw new No('This payment was reversed.');
      $n = $a['p_amount'] ?? null; if (!is_int($n) || $n <= 0) throw new No('Enter the refund amount.');
      $left = $x['amount'] - $x['tax'] - $x['refunded']; if ($n > $left) throw new No("That is more than the $left pesewas left on this payment.");
      change('payments', 'id', $x, ['refunded' => $x['refunded'] + $n], $r); return null;
    case 'reverse_payment': need_admin(); $r = reason($a['p_reason'] ?? null); $x = $find('payments', 'p_payment', $m = 'Payment not found or already reversed.'); if ($x['reversed']) throw new No($m); change('payments', 'id', $x, ['reversed' => 1], $r); return null;
    case 'change_project_rate':
      need_owner(); $r = reason($a['p_reason'] ?? null); $n = $a['p_rate_bp'] ?? null; if (!is_int($n) || $n < 1 || $n > 10000) throw new No('Enter a rate between 0.01 and 100.');
      change('projects', 'id', $find('projects', 'p_project', 'Project not found.'), ['rate_bp' => $n], $r); return null;
    case 'reassign_client':
      need_owner(); $r = reason($a['p_reason'] ?? null); if (!is_partner($a['p_partner'] ?? null)) throw new No('Partner not found.');
      $x = $find('clients', 'p_client', $m = 'Client not found, or already with that partner.'); if ($x['partner_id'] === $a['p_partner']) throw new No($m);
      change('clients', 'id', $x, ['partner_id' => $a['p_partner']], $r); return null;
    case 'approve_referral':
      need_admin(); $x = $find('referrals', 'p_referral', 'Referral not found.'); if ($x['status'] !== 'pending') throw new No('Only referrals waiting for review can be approved.');
      $c = put('clients', ['id' => uuid(), 'name' => $x['business'], 'contact' => $x['contact'], 'email' => $x['email'], 'partner_id' => $x['partner_id'], 'created_at' => now()]);
      change('referrals', 'id', $x, ['status' => 'approved', 'client_id' => $c['id']]);
      queue_lead($x['id']);
      notify($x['partner_id'], "Your referral {$x['business']} was approved", 'partner-referrals', ['label' => 'Referrals', 'title' => "Your referral {$x['business']} was", 'em' => 'approved',
        'text' => "{$x['business']} is now your client. When they pay the studio, you earn your share.", 'button' => 'See your referrals']); return $c['id'];
    case 'reject_referral':
      need_admin(); $r = reason($a['p_reason'] ?? null); $x = $find('referrals', 'p_referral', $m = 'Referral not found or already decided.'); if (!in_array($x['status'], ['pending', 'flagged'], true)) throw new No($m);
      change('referrals', 'id', $x, ['status' => 'rejected', 'decision_note' => $r], $r);
      notify($x['partner_id'], "Your referral {$x['business']} was not accepted", 'partner-referrals', referral_no($x['business'])); return null;
    case 'resolve_referral_flag':
      need_admin(); $r = reason($a['p_reason'] ?? null); $x = $find('referrals', 'p_referral', $m = 'Referral not found or not flagged.'); if ($x['status'] !== 'flagged') throw new No($m);
      $dup = ($a['p_is_duplicate'] ?? null) === true;
      change('referrals', 'id', $x, $dup ? ['status' => 'rejected', 'decision_note' => 'Duplicate'] : ['status' => 'pending'], $r);
      if ($dup) notify($x['partner_id'], "Your referral {$x['business']} was not accepted", 'partner-referrals', referral_no($x['business']));
      run('DELETE FROM referral_flags WHERE referral_id = ?', [$x['id']]); return null;
  }
  throw new No('Not found.', 404);
}

/* ---------- people: invitations, suspending, removing (owner only) ---------- */
function person(string $email, string $name, string $role, bool $audit = true): string {
  $id = uuid();
  run('INSERT INTO profiles (id, email, full_name, created_at) VALUES (?, ?, ?, ?)', [$id, $email, $name, now()]);
  $p = row('SELECT * FROM profiles WHERE id = ?', [$id]);
  if ($audit) audit('insert', 'profiles', null, $p);
  if ($role === 'accounts') change('profiles', 'id', $p, ['role' => 'accounts'], 'Invited as Accounts staff');
  run('INSERT INTO logins (id, invited_at) VALUES (?, ?)', [$id, now()]);
  return $id;
}
function invite_link(string $id, bool $send): array {
  $p = row('SELECT * FROM profiles WHERE id = ?', [$id]); $days = (int)(row('SELECT invite_expiry_days FROM settings WHERE id = 1')['invite_expiry_days'] ?? 1);
  $link = portal_url() . '#join=' . new_link($id, 'invite', $days * 86400);
  if (!$send) return ['link' => $link];
  if (stage() === 'practice') throw new No('This is a practice copy, so it does not send invitations by email. Choose the link instead.');
  later_mail($p['email'], 'Your invitation to Twelfthspace', $p['full_name'], ['label' => 'Your invitation', 'title' => 'Welcome to the', 'em' => 'partner portal',
    'text' => 'Twelfthspace has invited you. Press the button, then choose a password to finish setting up your account.', 'button' => 'Accept invitation', 'link' => $link,
    'foot' => "This link works once and expires after $days " . ($days === 1 ? 'day' : 'days') . ". If it has expired, ask the studio for a new one. If you weren't expecting this, you can ignore this email."]);
  return ['sent' => true];
}
function people(array $in): array {
  need_owner();
  $id = is_string($in['user_id'] ?? null) ? $in['user_id'] : ''; $do = $in['action'] ?? '';
  $l = $id === '' ? null : row('SELECT * FROM logins WHERE id = ?', [$id]); $p = $id === '' ? null : row('SELECT * FROM profiles WHERE id = ?', [$id]);
  switch ($do) {
    case 'invite':
      $email = strtolower(trim((string)($in['email'] ?? ''))); $name = trim((string)($in['full_name'] ?? '')); $role = ($in['role'] ?? '') === 'accounts' ? 'accounts' : 'partner';
      if ($name === '' || mb_strlen($name) > 120) throw new No("Enter the person's name.");
      if (!preg_match(EMAIL_RE, $email) || strlen($email) > 200) throw new No('Enter a valid email address.');
      if (row('SELECT 1 FROM profiles WHERE email = ?', [$email])) throw new No('This email already has an account or a pending invitation.', 409);
      $id = person($email, $name, $role);
      return ['user_id' => $id, 'role' => $role] + invite_link($id, ($in['send_email'] ?? true) !== false);
    case 'invite_link':
      if (!$l) throw new No('Invitation not found.', 404);
      if (!$l['invited_at'] || $l['last_sign_in_at']) throw new No('This person has already accepted. They can sign in, or use Forgot password.', 409);
      if ($p['status'] !== 'active') throw new No('Reactivate this person before sending a new link.', 409);
      return invite_link($id, ($in['send_email'] ?? false) === true);
    case 'password_link':
      /* For someone who cannot get in. It is emailed to them, or the owner passes it on; the history keeps who made it. */
      if (!$p || $p['role'] === 'admin') throw new No('Person not found.', 404);
      if ($p['status'] !== 'active') throw new No('Reactivate this person before sending a link.', 409);
      if (!$l['last_sign_in_at']) throw new No('This person has not accepted their invitation yet. Send a new invitation link instead.', 409);
      $send = ($in['send_email'] ?? false) === true;
      audit('update', 'profiles', $p, $p, $send ? 'New password link emailed to them' : 'New password link made for them');
      $link = portal_url() . '#recover=' . new_link($id, 'reset', 3 * 86400) . '&type=recovery';
      if (!$send) return ['link' => $link];
      later_mail($p['email'], 'Choose your new password', $p['full_name'], ['label' => 'Your account', 'title' => 'Choose your new', 'em' => 'password', 'text' => 'The partner portal has a new home. Press the button and choose a new password to get back in.', 'button' => 'Choose a new password', 'link' => $link,
        'foot' => 'This link works once, for 3 days. Please do not share it: whoever opens it can sign in as you.']);
      return ['sent' => true];
    case 'revoke_invite':
      if (!$l) throw new No('Invitation not found.', 404);
      if (!$l['invited_at'] || $l['last_sign_in_at']) throw new No('This person has already accepted. Suspend them instead.', 409);
      run('DELETE FROM profiles WHERE id = ?', [$id]); audit('delete', 'profiles', $p, null); return ['revoked' => true];
    case 'suspend': case 'reactivate':
      if ($id === uid()) throw new No('You cannot suspend yourself.');
      $r = reason($in['reason'] ?? null); $to = $do === 'suspend' ? 'suspended' : 'active';
      if (!$p || $p['role'] === 'admin' || $p['status'] === 'removed' || $p['status'] === $to) throw new No("Person not found, removed, or already $to.");
      change('profiles', 'id', $p, ['status' => $to], $r); if ($to === 'suspended') { run('DELETE FROM sessions WHERE user_id = ?', [$id]); run('DELETE FROM links WHERE user_id = ?', [$id]); } return ['ok' => true];
    case 'remove':
      /* For someone who has left. The money history stays; the login and personal details go. */
      if ($id === uid()) throw new No('You cannot remove yourself.');
      $r = reason($in['reason'] ?? null);
      if (!$p || $p['role'] === 'admin' || $p['status'] === 'removed') throw new No('Person not found, or already removed.');
      run('DELETE FROM payout_accounts WHERE partner_id = ?', [$id]);
      change('profiles', 'id', $p, ['status' => 'removed', 'phone' => null, 'city' => null, 'avatar_path' => null, 'account_mask' => null, 'email' => "removed-$id@removed.twelfthspace.invalid"], $r);
      foreach (['sessions', 'links'] as $t) run("DELETE FROM $t WHERE user_id = ?", [$id]);
      run('UPDATE logins SET pass = NULL, old = 0 WHERE id = ?', [$id]);
      if ($p['avatar_path']) drop_file('avatars', $p['avatar_path']);
      return ['removed' => true, 'email_freed' => true];
  }
  throw new No('Unknown action.');
}

/* ---------- photos and files ---------- */
const TYPES = ['avatars' => ['image/jpeg', 'image/png', 'image/webp'],
  'chat-files' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf', 'text/plain', 'text/csv', 'audio/webm', 'audio/ogg', 'audio/mp4', 'audio/mpeg', 'audio/wav', 'audio/x-m4a', 'video/mp4', 'application/zip', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.ms-powerpoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation']];
const MAX = ['avatars' => 2097152, 'chat-files' => 26214400];
function file_may(string $bucket, string $path, string $what): bool {
  $s = explode('/', $path); $me = uid();
  foreach ($s as $x) if (!preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,199}$/', $x)) return false;
  if ($bucket === 'avatars') return count($s) === 2 && match ($what) { 'read' => is_active(), 'add' => is_active() && $s[0] === $me, 'drop' => $s[0] === $me || is_admin() };
  if ($bucket !== 'chat-files' || count($s) !== ($s[0] === 'dm' ? 4 : 3)) return false;
  $mine = $s[0] === 'community' ? $s[1] === $me : ($s[0] === 'dm' && $s[2] === $me); $thread = $s[0] === 'community' || ($s[0] === 'dm' && (is_admin() || $s[1] === $me));
  return is_active() && match ($what) { 'read' => $thread, 'add' => $mine && $thread, 'drop' => $mine || is_admin() };
}
function store_file(string $bucket, string $path, string $type, string $from): void {
  $type = strtolower(trim(explode(';', $type)[0])); $size = filesize($from);
  if (!in_array($type, TYPES[$bucket], true)) throw new No('This kind of file cannot be uploaded.', 415);
  if ($size < 1 || $size > MAX[$bucket]) throw new No('That file is too large.', 413);
  if (str_starts_with($type, 'image/') && (new finfo(FILEINFO_MIME_TYPE))->file($from) !== $type) throw new No('That picture could not be read.', 415);
  if (row('SELECT 1 FROM files WHERE bucket = ? AND path = ?', [$bucket, $path])) throw new No('The resource already exists', 409);
  $dir = data_dir() . '/files'; if (!is_dir($dir)) mkdir($dir, 0700, true);
  $disk = bin2hex(random_bytes(16));
  if (!rename($from, "$dir/$disk")) throw new Exception('could not keep a file');
  run('INSERT INTO files (bucket, path, type, size, disk, created_at) VALUES (?, ?, ?, ?, ?, ?)', [$bucket, $path, $type, $size, $disk, now()]);
}
function drop_file(string $bucket, string $path): void {
  $f = row('SELECT disk FROM files WHERE bucket = ? AND path = ?', [$bucket, $path]); if (!$f) return;
  run('DELETE FROM files WHERE bucket = ? AND path = ?', [$bucket, $path]);
  @unlink(data_dir() . '/files/' . $f['disk']);
}
