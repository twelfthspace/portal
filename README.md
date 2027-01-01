# Twelfth Space Growth Partner portal

Private portal for the studio and its invited Growth Partners, on our own server at Hostinger. Merging to `main` publishes `site/` there within about a minute.

The portal does not use Supabase any more. It ran there until 26 December 2026; `supabase/` and the parts below that mention it describe that old version, whose project (`bflvfcvltkpyshnedgtf`) is paused.

## What is where

| Path | What it does |
| --- | --- |
| `supabase/migrations/` | Tables, access rules (RLS), money functions, audit log, notifications. Already applied to the project. |
| `supabase/functions/partner-admin/` | Edge Function for invite, revoke invite, suspend, reactivate, remove. Already deployed. |
| `supabase/functions/send-notification-email/` | Emails each portal notification through Resend. Called by the database when a notification is created. Needs the `RESEND_API_KEY` and `EMAIL_FROM` secrets. |
| `supabase/tests/rls_smoke_test.sql` | Access-rule test. Run it in the SQL editor; it always rolls back and prints results as an error. |
| `site/index.html` | The live portal page. Published to Hostinger through the `hostinger` branch on every push to `main`. |
| `tools/make_live.py` | One-time conversion of the design preview into the first live page. `site/index.html` is now edited directly. |
| `site/supabase-2.49.4.js` | Our own copy of supabase-js (npm `@supabase/supabase-js@2.49.4`, `dist/umd/supabase.js`), so opening the portal does not depend on a third site. To update it, add the new file under its new version number and change the script line in `index.html`. |
| `tools/connection_test.js` | Headless test of reconnecting: what the page does when Supabase cannot be reached, with everything mocked. |
| `tools/smoke.js` | Headless browser test with Supabase mocked: signs in as admin and partner and opens every page. |

## The version on our own server

Used by `partners.twelfthspace.com` since 26 December 2026.

| Path | What it does |
| --- | --- |
| `site/index.php` | Serves `index.html` with `cloud.js` in place of the Supabase library. The page itself is the same file for both versions. |
| `site/cloud.js` | Offers the page the same calls (`from`, `rpc`, `auth`, `storage`, `channel`) and sends them to `api.php`. |
| `site/api.php`, `site/file.php` | Everything the page asks for; photos and chat files. |
| `site/private/rules.php` | Who may read and change what, the money rules, notifications. A new table, column or function must be added here too. |
| `site/private/lib.php` | Storage (SQLite), sessions, email, daily backups. |
| `site/private/email.php` | How every email looks. Its pictures (`site/email-*.png`) are drawn by `tools/email/art.js`; the moving one on the dark panels (money) by `node tools/email/motion.js site/email-moving.gif '#443968' '#d2b8ff'`. `MAIL_WORDS` decides if chat emails show what was written. See them all: `sh tools/server/run.sh emails.js <folder>`. |
| `tools/server/run.sh` | Tests all of it on your machine: `sh tools/server/run.sh`, and `sh tools/server/run.sh page.js` in a browser. |

People join by invitation from the owner. Someone who cannot sign in uses Forgot password, or the owner makes them a link with **New password link** on their page.

### Export

The download button in the header, Reports and a partner's Commissions page open one panel: a month or a whole year as one Excel file, made in the page. `XP` is the panel (the same code is in every Twelfthspace app), `xRows` and `xSheets` say what goes in the file. A partner's file holds only their own records.

### Approved referrals go to Leads

Approving a referral also adds it to Leads (leads.twelfthspace.com) with the partner's name, email and phone. `site/private/leads.php` sends it after the page has its answer, and tries again later if Leads does not answer. The key is in `portal-data/leads-key.txt`, the same as `PORTAL_KEY` in Leads; until it is there, approved referrals wait.

Records are kept in `portal-data` beside `public_html`, never in this repository.

## Rules the database enforces

- Money is whole pesewas; rates are basis points (1250 = 12.5%).
- Each payment keeps the partner and rate it had when recorded. Changing a project's rate or reassigning a client only affects payments recorded afterwards.
- Payments, payouts and adjustments cannot be edited or deleted. Refund, reverse, void, rate change, reassign and suspend go through functions that require a reason and write it to `audit_log`.
- `record_payout` locks the partner and refuses more than the available balance (earned − paid − commission still in its hold period).
- Partners only see their own clients, projects they earned on, payments, payouts, referrals, messages and notifications. Suspended partners see nothing.
- Duplicate referrals are flagged automatically; the reason (which names the other partner) is visible to admins only, in `referral_flags`.

## Calling it from the page

```js
const sb = supabase.createClient('https://bflvfcvltkpyshnedgtf.supabase.co', 'sb_publishable_...');
await sb.auth.signInWithPassword({ email, password });
const { data: bal } = await sb.from('partner_balances').select('*');          // own row for partners, all for admin
await sb.rpc('record_payout', { p_partner, p_amount: 50000, p_paid_on: '2026-11-03',
  p_method: 'mobile_money', p_reference: 'MTN-123', p_account_mask: '****1234' });
await sb.functions.invoke('partner-admin', { body: { action: 'invite', email, full_name, send_email: false } });
```

## One-time setup in the Supabase dashboard

1. **Authentication → Sign In / Providers**: turn **off** "Allow new users to sign up". Invites still work.
2. **Authentication → URL Configuration**: set Site URL to the portal's address (for example `https://partners.twelfthspace.com/`) and add the same address to Redirect URLs. Invite and reset links land there and the page takes it from the link.
3. **Edge Functions → Secrets**: add `PORTAL_URL` (e.g. `https://partners.twelfthspace.com`) and `PORTAL_ORIGIN` (same value, so only your site can call the function).
4. **Authentication → Emails → SMTP**: connect your own email provider. The built-in sender is heavily rate limited and is not meant for real invites.
5. **First admin**: Authentication → Users → Invite user with your own email, accept the invite, then run:
   ```sql
   update public.profiles set role = 'admin' where email = 'you@example.com';
   ```
6. Optional on paid plans: turn on leaked password protection.

Invite and reset links expire according to Auth's email link expiry setting (24 hours at most). The page says 24 hours for invites and 1 hour for resets.
