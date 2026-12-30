<?php
/* Sends approved referrals to Leads, server to server. Each waits in lead_queue until Leads has it.
   The key is in portal-data/leads-key.txt, the same as PORTAL_KEY in Leads. Without it, they wait. */
declare(strict_types=1);

function leads_url(): string { return live() ? 'https://leads.twelfthspace.com/api/referral' : (string)getenv('PORTAL_LEADS'); }
function leads_key(): string { $f = data_dir() . '/leads-key.txt'; return is_file($f) ? trim((string)file_get_contents($f)) : ''; }
/* Called while approving, so the approval and the wait are saved together or not at all. */
function queue_lead(string $referral): void {
  if (stage() !== 'practice') run('INSERT INTO lead_queue (referral_id) VALUES (?) ON CONFLICT DO NOTHING', [$referral]);
}
function lead_due(): bool { return row('SELECT 1 FROM lead_queue WHERE next_at <= ? LIMIT 1', [time()]) !== null && leads_key() !== ''; }

function send_leads(): void {
  $key = leads_key(); if ($key === '') return;
  foreach (rows('SELECT * FROM lead_queue WHERE next_at <= ? ORDER BY next_at LIMIT 5', [time()]) as $q) {
    /* Take it before sending, so two visitors never send the same one, and set when to try again. */
    $wait = [60, 300, 900, 3600][$q['tries']] ?? 21600;
    if (!run('UPDATE lead_queue SET tries = tries + 1, next_at = ? WHERE referral_id = ? AND next_at = ?', [time() + $wait, $q['referral_id'], $q['next_at']])->rowCount()) continue;
    $r = row('SELECT r.*, p.full_name, p.email AS partner_email, p.phone AS partner_phone FROM referrals r JOIN profiles p ON p.id = r.partner_id WHERE r.id = ?', [$q['referral_id']]);
    $c = curl_init(leads_url());
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_HTTPHEADER => ["Authorization: Bearer $key", 'Content-Type: application/json'],
      CURLOPT_POSTFIELDS => json_encode(['referral_id' => $r['id'], 'business' => $r['business'], 'contact' => $r['contact'], 'email' => $r['email'], 'phone' => $r['phone'], 'budget' => $r['budget'] ? 'GHS ' . number_format($r['budget'] / 100, 2) : null,
        'partner' => ['id' => $r['partner_id'], 'name' => $r['full_name'] ?: $r['partner_email'], 'email' => $r['partner_email'], 'phone' => $r['partner_phone']]], JSON_UNESCAPED_UNICODE)]);
    curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    $look = ['art' => 'referral', 'label' => 'Referrals', 'button' => 'See the referrals'];
    if ($code === 200) { run('DELETE FROM lead_queue WHERE referral_id = ?', [$r['id']]); continue; }
    error_log("portal: Leads answered $code for referral {$r['id']}");
    /* 409: Leads already has this business from another referral. 400: it cannot take these details. Trying again would not help. */
    if ($code === 409 || $code === 400) {
      run('DELETE FROM lead_queue WHERE referral_id = ?', [$r['id']]);
      notify_admins($r['business'] . ($code === 409 ? ' is already in Leads from another referral, so it was not added again' : ' could not be added to Leads. Please add it there by hand'), 'admin-referrals', ['title' => $r['business'], 'em' => $code === 409 ? 'is already in Leads' : 'is not in Leads',
        'text' => $code === 409 ? 'It came from another referral before, so it was not added again.' : 'It could not be added. Please add it there by hand.'] + $look);
    } elseif ((int)$q['tries'] === 3) notify_admins($r['business'] . ' has not reached Leads yet. The portal keeps trying', 'admin-referrals', ['title' => $r['business'], 'em' => 'has not reached Leads', 'text' => 'The portal keeps trying. You do not need to do anything yet.'] + $look);
  }
}
