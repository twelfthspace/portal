// The rules, tried directly against the server as the owner, accounts staff, two partners and nobody.
// node rules.js <portal url> <data folder>
const fs = require('fs'), path = require('path');
const [URL_, DATA] = process.argv.slice(2);
let bad = 0, n = 0;
const ok = (name, yes, got) => { n++; if (!yes) { bad++; console.log('FAIL ' + name + ' :: ' + JSON.stringify(got)); } };
class Who {
  constructor() { this.id = '-'; this.cookie = ''; }
  async raw(what, body, o = {}) {
    const r = await fetch(URL_ + '/api.php?do=' + what, { method: 'POST', headers: { 'Content-Type': o.type || 'application/json', 'X-Portal': o.as || this.id, cookie: this.cookie, ...o.h }, body: o.raw || JSON.stringify(body || {}) });
    const c = r.headers.getSetCookie().map(x => x.split(';')[0]).pop(); if (c) this.cookie = c;
    const d = await r.json(); return { s: r.status, d, e: d && d.error };
  }
  async in(email, password) { const r = await this.raw('signin', { email, password }); if (r.d.user) this.id = r.d.user.id; return r; }
  async get(table, where = [], more = {}) { const r = await this.raw('read', { many: [{ table, where, ...more }] }); return r.d[0] ? (r.d[0].error ? r.d[0] : r.d[0].data) : r; }
  add(table, row) { return this.raw('write', { op: 'insert', table, rows: [row] }).then(r => ({ ...r, row: r.d.data && r.d.data[0] })); }
  set(table, id, set, key = 'id') { return this.raw('write', { op: 'update', table, set, where: [[key, 'eq', id]] }); }
  del(table, id) { return this.raw('write', { op: 'delete', table, where: [['id', 'eq', id]] }); }
  rpc(fn, args) { return this.raw('rpc', { fn, args }); }
  people(b) { return this.raw('people', b); }
  file(p, b = 'avatars', h = {}) { return fetch(URL_ + `/file.php?b=${b}&p=${encodeURIComponent(p)}`, { headers: { cookie: this.cookie, ...h } }); }
}
const day = k => new Date(Date.now() - k * 864e5).toISOString().slice(0, 10);
const box = () => fs.existsSync(path.join(DATA, 'outbox.txt')) ? fs.readFileSync(path.join(DATA, 'outbox.txt'), 'utf8').trim().split('\n').map(JSON.parse) : [];
(async () => {
  const own = new Who, ama = new Who, kojo = new Who, esi = new Who, no = new Who; let r;
  // ---- signing in
  r = await own.in('owner@studio.test', 'wrong'); ok('wrong old password', r.s === 400 && /Invalid login/.test(r.e), r);
  r = await own.in('owner@studio.test', 'Owner-pass1'); ok('owner signs in', r.s === 200, r);
  const AMA = '00000000-0000-4000-8000-0000000000a2', J1 = '20000000-0000-4000-8000-000000000001', C1 = '10000000-0000-4000-8000-000000000001';
  ok('commission rounds down', (await own.get('payments'))[0].commission === 30000);
  r = await ama.in('ama@studio.test', 'Ama-pass-1'); ok('someone from before the move is told what to do', r.s === 403 && /choose a new password once/.test(r.e), r);
  r = await own.people({ action: 'password_link', user_id: AMA }); ok('the owner makes a password link', /#recover=[a-f0-9]{64}&type=recovery$/.test(r.d.link), r); const way = r.d.link.match(/recover=([a-f0-9]{64})/)[1];
  r = await ama.raw('recover', { token: way }); ama.id = r.d.user && r.d.user.id; ok('the link lets them in', r.s === 200 && ama.id === AMA, r); r = await ama.raw('password', { password: 'Ama-pass-1' }); ok('they choose a password', r.s === 200, r);
  r = await new Who().raw('recover', { token: way }); ok('that link works once', r.s === 410, r); r = await ama.in('ama@studio.test', 'nope'); ok('partner wrong password', r.s === 400, r); r = await ama.in('ama@studio.test', 'Ama-pass-1'); ok('partner signs in', r.s === 200, r);
  r = await ama.people({ action: 'password_link', user_id: own.id }); ok('only the owner makes password links', r.s === 403, r); r = await own.people({ action: 'password_link', user_id: own.id }); ok('and none for the owner', r.s === 404, r);
  r = await own.people({ action: 'password_link', user_id: '00000000-0000-4000-8000-0000000000a3' }); ok('nor for someone still invited', r.s === 409, r); ok('the link is in the history, not its secret', (x => /New password link/.test(x) && !x.includes(way))(JSON.stringify(await own.get('audit_log'))));
  const raw = JSON.stringify(await own.raw('read', { many: ['profiles', 'notifications', 'audit_log', 'payout_accounts'].map(table => ({ table })) })); ok('no secrets in answers', !/email_token|\$2y\$|"hash"|"n":/.test(raw), raw.slice(0, 300));
  // ---- people
  r = await own.people({ action: 'invite', full_name: 'Kojo Boateng', email: 'Kojo@studio.test', send_email: false }); ok('invite by link', /#join=[a-f0-9]{64}$/.test(r.d.link), r); const link = r.d.link.split('=')[1], KOJO = r.d.user_id;
  r = await own.people({ action: 'invite', full_name: 'X', email: 'kojo@studio.test' }); ok('same email refused', r.s === 409, r);
  r = await own.people({ action: 'invite', full_name: 'Esi Staff', email: 'esi@studio.test', role: 'accounts' }); ok('invite by email', r.d.sent && box().some(m => m.to === 'esi@studio.test'), r); const mail = /join=([a-f0-9]{64})/.exec(box().find(m => m.to === 'esi@studio.test').text)[1];
  ok('invited people are listed', (await own.raw('read', { many: [{ rpc: 'pending_invitations' }] })).d[0].data.length === 3);
  for (const [w, t] of [[kojo, link], [esi, mail]]) { r = await w.raw('join', { token: t }); w.id = r.d.user && r.d.user.id; ok('join', r.s === 200, r); r = await w.raw('password', { password: 'Fresh-pass-1' }); ok('choose a password', r.s === 200, r); }
  r = await no.raw('join', { token: link }); ok('an invitation works once', r.s === 410, r);
  r = await own.people({ action: 'invite_link', user_id: KOJO }); ok('no new link once accepted', r.s === 409, r);
  for (const w of [ama, esi]) { r = await w.people({ action: 'invite', full_name: 'Z', email: 'z@z.test' }); ok('only the owner invites', r.s === 403, r); }
  // ---- nobody
  r = await no.raw('read', { many: [{ table: 'profiles' }] }); ok('signed out reads nothing', r.s === 401, r);
  ok('signed out gets no photo', (await no.file(own.id + '/avatar-1.png')).status === 403);
  r = await ama.raw('read', { many: [] }, { as: own.id }); ok('page of another person is refused', r.s === 401 && r.e === 'changed', r);
  r = await fetch(URL_ + '/api.php?do=read', { method: 'POST', headers: { cookie: ama.cookie }, body: '{"many":[]}' }); ok('no header, no answer', r.status === 403);
  // ---- what a partner sees
  await own.add('clients', { name: 'Kojo Client', contact: null, email: null, partner_id: KOJO }); const kc = (await own.get('clients')).find(c => c.partner_id === KOJO);
  r = await own.add('projects', { client_id: kc.id, name: 'K1', budget: 1000, rate_bp: 1000, status: 'not_started' }); const kp = r.row; ok('add project', r.s === 200, r);
  await own.add('payments', { project_id: kp.id, received_on: day(60), amount: 100000, tax: 0, method: 'cash', reference: 'K-1' });
  await own.add('payments', { project_id: J1, received_on: day(0), amount: 50000, tax: 1000, method: 'cash', reference: 'A-2' });
  for (const t of ['profiles', 'clients', 'projects', 'payments', 'payouts', 'adjustments', 'referrals', 'messages', 'payout_accounts', 'partner_balances', 'notifications']) {
    const a = JSON.stringify(await ama.get(t)), k = JSON.stringify(await kojo.get(t));
    ok('partner sees only their own ' + t, !a.includes(KOJO) && !a.includes('Kojo Client') && !k.includes(AMA) && !k.includes('Accra Bakery'), [a, k]);
  }
  for (const t of ['audit_log', 'referral_flags']) ok('partner cannot see ' + t, (await ama.get(t)).length === 0);
  for (const t of ['logins', 'sessions', 'links', 'files', 'meta', 'sqlite_master', 'presence']) { const x = await own.get(t); ok('no way to ' + t, x.error, x); }
  for (const w of [[['1=1 --', 'eq', 1]], [['id', 'eq', ['a']]], [['id', 'like', '%']].map(x => ['x', 'eq', 1])]) ok('odd filter refused', (await ama.get('clients', w)).error);
  ok('odd order refused', (await ama.get('clients', [], { order: [['id; drop', true]] })).error);
  // ---- what a partner cannot change
  for (const [t, row] of [['clients', { name: 'X', partner_id: AMA }], ['projects', { client_id: C1, name: 'x', budget: 1, rate_bp: 1 }], ['payments', { project_id: J1, received_on: day(1), amount: 1, method: 'cash', reference: 'z' }], ['adjustments', { partner_id: AMA, amount: 100, reason: 'gift me' }], ['announcements', { title: 'Hello', body: 'hello hello hello' }], ['channels', { slug: 'mine', name: 'mine' }], ['payouts', { partner_id: AMA }], ['settings', { hold_days: 0 }], ['profiles', { id: 'x' }], ['audit_log', { action: 'x' }], ['notifications', { user_id: AMA, text: 'x' }]]) { r = await ama.add(t, row); ok('partner cannot add ' + t, r.s === 403, r); }
  await ama.set('settings', 1, { hold_days: 0 }); ok('partner cannot change the hold', (await own.get('settings'))[0].hold_days === 5);
  r = await ama.set('profiles', AMA, { role: 'admin' }); ok('partner cannot make themselves admin', r.s === 403, r);
  r = await ama.set('profiles', AMA, { status: 'active' }); ok('nor set status', r.s === 403, r);
  await ama.set('profiles', KOJO, { full_name: 'Hacked' }); await esi.set('profiles', KOJO, { full_name: 'Hacked' }); ok('nor change another person', (await own.get('profiles', [['id', 'eq', KOJO]]))[0].full_name === 'Kojo Boateng');
  r = await ama.set('profiles', AMA, { avatar_path: KOJO + '/a.jpg' }); ok("nor use another person's photo", r.s === 400, r);
  r = await ama.set('profiles', AMA, { account_mask: '0240000001' }); ok('no full number in the mask', /account_mask/.test(r.e), r);
  r = await ama.set('profiles', AMA, { phone: '0240000009', notify_email: false }); var mails = box().filter(x => x.to === 'ama@studio.test').length; ok('own details can change', r.s === 200 && (await ama.get('profiles'))[0].phone === '0240000009', r);
  for (const fn of ['record_payout', 'void_payout', 'refund_payment', 'reverse_payment', 'change_project_rate', 'reassign_client', 'approve_referral', 'reject_referral', 'resolve_referral_flag', 'pending_invitations']) { r = await ama.rpc(fn, {}); ok('partner cannot ' + fn, r.s === 403, r); }
  for (const fn of ['change_project_rate', 'reassign_client']) { r = await esi.rpc(fn, {}); ok('staff cannot ' + fn, r.s === 403, r); }
  await esi.set('settings', 1, { hold_days: 0 }); ok('staff cannot change the hold', (await own.get('settings'))[0].hold_days === 5);
  r = await esi.add('channels', { slug: 'staff', name: 'staff' }); ok('staff cannot add channels', r.s === 403, r);
  r = await own.set('payments', (await own.get('payments'))[0].id, { amount: 1 }); ok('a payment is never edited', r.s === 403, r);
  r = await own.del('payments', (await own.get('payments'))[0].id); ok('or deleted', r.s === 403, r);
  // ---- money
  const bal = async p => (await own.get('partner_balances')).find(b => b.partner_id === p);
  let b = await bal(AMA); ok('balance', b.earned === 37350 && b.held === 7350 && b.available === 30000 && b.balance === 37350, b);
  ok('the partner sees the same balance', JSON.stringify((await ama.get('partner_balances'))[0]) === JSON.stringify(b));
  r = await esi.add('payments', { project_id: J1, received_on: day(1), amount: 100, tax: 0, method: 'cash', reference: ' a-2'.trim() }); ok('same reference refused, any case', r.e === 'payments_method_ref', r);
  r = await esi.add('payments', { project_id: J1, received_on: day(-2), amount: 100, tax: 0, method: 'cash', reference: 'f' }); ok('future date refused', /future/.test(r.e), r);
  for (const x of [{ amount: 0 }, { amount: -5 }, { tax: 500 }, { method: 'cheque' }, { reference: ' ' }, { received_on: '2026-02-31' }, { amount: 10.5 }, { amount: '10' }]) { r = await esi.add('payments', { project_id: J1, received_on: day(1), amount: 100, tax: 0, method: 'cash', reference: 'q' + Math.random(), ...x }); ok('refuses ' + JSON.stringify(x), r.s === 400, r); }
  r = await own.add('payments', { project_id: J1, received_on: day(1), amount: 100, method: 'cash', reference: 'r', rate_bp: 9999 }); ok('the rate cannot be sent', r.s === 403, r);
  const pay = { p_partner: AMA, p_amount: 30001, p_method: 'mobile_money', p_reference: 'T1', p_paid_on: day(0), p_account_mask: '****0001' };
  r = await esi.rpc('record_payout', pay); ok('no more than available', /30000 pesewas available/.test(r.e), r);
  const two = await Promise.all([1, 2].map(k => esi.rpc('record_payout', { ...pay, p_amount: 20000, p_reference: 'same' + k }))); ok('two at once: only one fits', two.filter(x => x.s === 200).length === 1, two);
  const po = (await own.get('payouts'))[0]; ok('payout number', po.code === 'PO-0002' && po.voided === false, po); b = await bal(AMA); ok('balance after', b.available === 10000 && b.paid === 20000, b);
  r = await esi.rpc('record_payout', { ...pay, p_amount: 1, p_reference: 'x', p_method: 'cash' }); ok('no cash payouts', r.s === 400, r);
  r = await esi.rpc('void_payout', { p_payout: po.id, p_reason: 'x' }); ok('a reason is needed', /reason/.test(r.e), r);
  r = await esi.rpc('void_payout', { p_payout: po.id, p_reason: 'sent twice' }); ok('void', r.s === 200, r); r = await esi.rpc('void_payout', { p_payout: po.id, p_reason: 'sent twice' }); ok('void once', r.s === 400, r); ok('money is back', (await bal(AMA)).available === 30000);
  const p1 = (await own.get('payments')).find(p => p.reference === 'MM-1');
  r = await esi.rpc('refund_payment', { p_payment: p1.id, p_amount: 100000, p_reason: 'half back' }); ok('refund', r.s === 200, r); ok('commission after refund', (await own.get('payments', [['id', 'eq', p1.id]]))[0].commission === 15000);
  r = await esi.rpc('refund_payment', { p_payment: p1.id, p_amount: 100002, p_reason: 'too much' }); ok('refund too much', /more than the 100001/.test(r.e), r);
  r = await own.rpc('change_project_rate', { p_project: J1, p_rate_bp: 5000, p_reason: 'agreed' }); ok('rate change', r.s === 200, r); ok('past commission stays', (await own.get('payments', [['id', 'eq', p1.id]]))[0].commission === 15000);
  r = await own.rpc('reassign_client', { p_client: C1, p_partner: KOJO, p_reason: 'moved over' }); ok('reassign', r.s === 200, r); ok('past commission stays with the first partner', (await ama.get('payments')).length === 2 && !(await kojo.get('payments')).some(p => p.partner_id === AMA)); ok('and they still see that project', (await ama.get('projects')).length === 1 && (await ama.get('clients')).length === 0);
  r = await own.rpc('reassign_client', { p_client: C1, p_partner: AMA, p_reason: 'moved back' });
  r = await esi.rpc('reverse_payment', { p_payment: p1.id, p_reason: 'bounced' }); ok('reverse', r.s === 200 && (await own.get('payments', [['id', 'eq', p1.id]]))[0].commission === 0, r);
  r = await esi.add('adjustments', { partner_id: AMA, amount: 500, reason: 'Bonus' }); ok('adjustment', r.s === 200, r);
  await own.set('projects', kp.id, { status: 'cancelled' }); r = await esi.add('payments', { project_id: kp.id, received_on: day(1), amount: 100, tax: 0, method: 'cash', reference: 'zz' }); ok('cancelled project', /cancelled/.test(r.e), r);
  // ---- referrals
  r = await kojo.add('referrals', { business: ' accra bakery ', email: null, budget: 0 }); ok('duplicate is flagged', r.row && r.row.status === 'flagged' && !JSON.stringify(r.d).includes('Ama'), r); ok('partner is not told whose it is', (await kojo.get('referral_flags')).length === 0); ok('the studio is', /Ama Mensah/.test((await esi.get('referral_flags'))[0].note));
  r = await esi.rpc('approve_referral', { p_referral: r.row.id }); ok('flagged cannot be approved', r.s === 400, r);
  r = await ama.add('referrals', { business: 'Labadi Gym', email: 'GYM@x.test', budget: 5 }); ok('referral', r.row.status === 'pending' && r.row.email === 'gym@x.test', r); r = await esi.rpc('approve_referral', { p_referral: r.row.id }); ok('approve makes a client', r.s === 200 && (await ama.get('clients')).some(c => c.name === 'Labadi Gym'), r);
  r = await ama.add('referrals', { business: 'x', partner_id: KOJO }); ok('cannot refer as someone else', r.s === 403, r);
  // ---- messages
  const CH = (await ama.get('channels'))[0].id;
  r = await ama.add('messages', { partner_id: KOJO, body: 'hi' }); ok("cannot write in another partner's chat", r.s === 403, r);
  r = await ama.add('messages', { partner_id: AMA, body: 'hi studio', sender_id: own.id }); ok('cannot write as someone else', r.s === 403, r);
  r = await ama.add('messages', { partner_id: AMA, body: 'hi studio' }); const dm = r.row; ok('message', r.s === 200, r); ok('the studio is told', (await esi.get('notifications')).some(x => /Ama Mensah sent you a message/.test(x.text)));
  await ama.set('messages', dm.id, { read_at: 'x' }); ok('sender cannot mark it read', (await own.get('messages', [['id', 'eq', dm.id]]))[0].read_at === null);
  r = await own.set('messages', dm.id, { body: 'changed' }); ok("nobody edits another's words", r.s === 403, r); await own.set('messages', dm.id, { read_at: 'x' }); ok('reader marks it read', (await ama.get('messages', [['id', 'eq', dm.id]]))[0].read_at);
  await ama.set('messages', dm.id, { body: 'hello studio' }); ok('edit own', (await own.get('messages', [['id', 'eq', dm.id]]))[0].edited_at);
  r = await kojo.add('message_reactions', { message_type: 'dm', message_id: dm.id, emoji: 'x' }); ok("no reacting to what you can't see", r.s === 403, r);
  r = await own.add('message_reactions', { message_type: 'dm', message_id: dm.id, emoji: '👍' }); ok('react', r.s === 200, r); ok('others do not see it', (await kojo.get('message_reactions')).length === 0);
  for (const e of ['<img src=x>', "'onerror='pw=1//", 'ok', '1', ' ', '👍<b>', '']) { r = await own.add('message_reactions', { message_type: 'dm', message_id: dm.id, emoji: e }); ok('a reaction must be an emoji: ' + JSON.stringify(e), r.s === 400, r); }
  for (const e of ['❤️', '✌️', '🫶', '⏰']) { r = await own.add('message_reactions', { message_type: 'dm', message_id: dm.id, emoji: e }); ok('emoji ' + e, r.s === 200, r); }
  await kojo.del('messages', dm.id); ok("cannot delete another's", (await ama.get('messages')).length === 2); await ama.del('messages', dm.id); ok('delete own, with reactions', (await own.get('messages')).length === 1 && (await own.get('message_reactions')).length === 0);
  r = await kojo.add('community_messages', { channel_id: CH, parent_id: null, body: 'Hey @Ama', attachments: [], mentions: [AMA] }); const post = r.row; ok('post', r.s === 200, r); ok('mention', (await ama.get('notifications')).some(x => x.text === 'Kojo Boateng mentioned you in #general' && x.link === 'partner-messages~general'));
  r = await ama.add('community_messages', { channel_id: CH, parent_id: post.id, body: 'Yes' }); const rep = r.row; ok('reply', r.s === 200, r); ok('reply notice', (await kojo.get('notifications')).some(x => x.link === 'partner-messages~general~t-' + post.id)); r = await ama.add('community_messages', { channel_id: CH, parent_id: rep.id, body: 'deeper' }); ok('no reply to a reply', r.s === 400, r);
  r = await own.add('channels', { slug: 'news', name: 'news', admin_only: true, position: 1, description: null }); const news = r.row; r = await ama.add('community_messages', { channel_id: news.id, body: 'x' }); ok('studio-only channel', r.s === 403, r);
  r = await ama.add('community_messages', { channel_id: CH, body: ' ' }); ok('empty message', r.s === 400, r); r = await ama.add('community_messages', { channel_id: CH, body: '', attachments: [{ path: `community/${KOJO}/a.txt`, name: 'a', size: 1 }] }); ok("cannot attach another's file", r.s === 400, r);
  r = await own.add('announcements', { title: 'Payouts', body: 'Now on Fridays.', pinned: false }); ok('announcement', (await kojo.get('notifications')).some(x => /New announcement: Payouts/.test(x.text)), r);
  await ama.raw('write', { op: 'insert', table: 'announcement_reads', rows: [{ announcement_id: r.row.id }] }); await ama.raw('write', { op: 'insert', table: 'announcement_reads', rows: [{ announcement_id: r.row.id }] }); ok('read once', (await ama.get('announcement_reads')).length === 1);
  // ---- approved referrals go to Leads
  { const got = []; let answer = 200;
    const leads = require('http').createServer((q, s) => { let b = ''; q.on('data', d => b += d).on('end', () => { got.push({ key: q.headers.authorization, ...JSON.parse(b) }); s.writeHead(answer, { 'Content-Type': 'application/json' }); s.end('{}'); }); }).listen(8793, '127.0.0.1');
    const refer = async (business, more) => { const x = await ama.add('referrals', { business, ...more }); return own.rpc('approve_referral', { p_referral: x.row.id }).then(a => ({ ...a, id: x.row.id })); };
    const { DatabaseSync } = require('node:sqlite'), file = path.join(DATA, 'portal.sqlite'), sql = (s, ...a) => { const d = new DatabaseSync(file); d.exec('PRAGMA busy_timeout = 5000'); const o = d.prepare(s).all(...a); d.close(); return o; }, again = async () => { sql('UPDATE lead_queue SET next_at = 0 RETURNING 1'); await own.raw('me'); };
    r = await refer('Sun Hotel', { contact: ' Yaa ', phone: '0201', email: 'YAA@sun.test', budget: 500000 }); ok('approving works before Leads is connected', r.s === 200 && got.length === 0, [r, got]);
    ok('the client keeps the contact', (await own.get('clients')).some(c => c.name === 'Sun Hotel' && c.contact === 'Yaa'));
    fs.writeFileSync(path.join(DATA, 'leads-key.txt'), 'the-key\n'); await ama.raw('live', { last: null });
    ok('earlier approvals wait too', got.some(x => x.business === 'Labadi Gym')); got.splice(0, got.findIndex(x => x.business === 'Sun Hotel'));
    ok('what waited is sent, with the partner', got.length === 1 && got[0].key === 'Bearer the-key' && got[0].business === 'Sun Hotel' && got[0].contact === 'Yaa' && got[0].phone === '0201' && got[0].email === 'yaa@sun.test' && got[0].budget === 'GHS 5,000.00' && got[0].partner.id === AMA && got[0].partner.name === 'Ama Mensah', got);
    await own.raw('me'); ok('once', got.length === 1, got.length);
    r = await refer('Moon Cafe'); ok('sent on approval', r.s === 200 && got.length === 2 && got[1].referral_id === r.id && got[1].budget === null, got[1]);
    answer = 500; await refer('Late Shop'); await own.raw('me'); ok('no hammering when Leads is down', got.length === 3, got.length);
    for (let k = 0; k < 3; k++) await again(); ok('the studio is told when it keeps failing', (await own.get('notifications')).filter(x => /Late Shop has not reached Leads/.test(x.text)).length === 1); ok('the partner is not', !(await ama.get('notifications')).some(x => /reached Leads/.test(x.text)));
    answer = 200; await again(); ok('and it arrives later', sql('SELECT * FROM lead_queue').length === 0 && got.at(-1).business === 'Late Shop', got.at(-1));
    answer = 409; await refer('Twice Ltd'); ok('already there: told once, not retried', sql('SELECT * FROM lead_queue').length === 0 && (await own.get('notifications')).some(x => /Twice Ltd is already in Leads/.test(x.text)));
    const c = got.length; r = await ama.add('referrals', { business: 'Not Yet' }); await own.rpc('reject_referral', { p_referral: r.row.id, p_reason: 'too small' }); ok('nothing is sent unless approved', got.length === c); ok('nobody can read the queue', (await own.get('lead_queue')).error);
    leads.close(); leads.closeAllConnections(); fs.unlinkSync(path.join(DATA, 'leads-key.txt')); }
  // ---- payout details
  r = await kojo.add('payout_accounts', { partner_id: KOJO, kind: 'bank', provider: 'GCB', account_number: '1234567890', account_name: 'Kojo B', branch: ' ' }); ok('payout details', r.s === 200, r); ok('history hides the number', !JSON.stringify(await own.get('audit_log')).includes('1234567890'));
  r = await kojo.add('payout_accounts', { partner_id: AMA, kind: 'bank', provider: 'GCB', account_number: '999999', account_name: 'Kojo B' }); ok("not another person's", r.s === 403, r); await kojo.set('payout_accounts', AMA, { account_number: '999999' }, 'partner_id'); await esi.set('payout_accounts', AMA, { account_number: '999999' }, 'partner_id'); ok('nor changed by staff', (await own.get('payout_accounts')).find(x => x.partner_id === AMA).account_number === '0240000001');
  // ---- files
  const up = (w, b, p, type, body) => w.raw(`upload&bucket=${b}&path=${encodeURIComponent(p)}`, null, { type, raw: body });
  const png = Buffer.from(await (await own.file(own.id + '/avatar-1.png')).arrayBuffer()); ok('photo came over', png.length > 50 && png[1] === 80);
  r = await up(ama, 'avatars', AMA + '/a-1.png', 'image/png', png); ok('upload photo', r.s === 200, r); r = await up(ama, 'avatars', KOJO + '/a-1.png', 'image/png', png); ok('not for another person', r.s === 403, r); r = await up(ama, 'avatars', AMA + '/a-2.png', 'image/png', '<script>'); ok('a fake picture', r.s === 415, r);
  for (const p of [AMA + '/../x', '../../x', AMA + '/a/b', AMA + '/.htaccess', AMA + '/a%00']) { r = await up(ama, 'avatars', p, 'image/png', png); ok('odd path ' + p, r.s === 403, r); }
  r = await up(ama, 'chat-files', `community/${AMA}/x.html`, 'text/html', '<b>'); ok('no web pages', r.s === 415, r); r = await up(ama, 'chat-files', `dm/${KOJO}/${AMA}/x.txt`, 'text/plain', 'a'); ok("not into another partner's chat", r.s === 403, r);
  const note = `dm/${AMA}/${AMA}/x-note.txt`; ok('chat file came over', await (await ama.file(note, 'chat-files')).text() === 'hello'); ok('the other partner cannot open it', (await kojo.file(note, 'chat-files')).status === 403); r = await ama.file(note, 'chat-files', { Range: 'bytes=1-2' }); ok('part of a file', r.status === 206 && await r.text() === 'el');
  await kojo.raw('unfile', { bucket: 'chat-files', paths: [note] }); ok('nor delete it', (await ama.file(note, 'chat-files')).status === 200);
  // ---- live
  r = await ama.raw('live', { last: null }); const L = r.d; await kojo.raw('live', { last: null, typing: 'ch:x' }); await own.add('messages', { partner_id: AMA, body: 'ping' }); r = await ama.raw('live', { last: L.last }); ok('live', r.d.rev.messages > L.rev.messages && r.d.notes.length === 1 && r.d.online.includes(KOJO) && r.d.typing[0].n === 'Kojo', r);
  // ---- passwords
  const e2 = new Who; await e2.in('esi@studio.test', 'Fresh-pass-1'); r = await e2.raw('password', { password: 'short' }); ok('short password', r.s === 400, r); r = await e2.raw('password', { password: 'Newer-pass-2' }); ok('change password', r.s === 200, r); r = await esi.raw('me'); ok('other devices are signed out', r.s === 401, r); await esi.in('esi@studio.test', 'Newer-pass-2');
  await no.raw('forgot', { email: 'nobody@x.test' }); await no.raw('forgot', { email: 'esi@studio.test' }); const m = box().filter(x => x.to === 'esi@studio.test').pop().text, tok = /#recover=([a-f0-9]{64})&type=recovery/.exec(m)[1]; ok('no mail to strangers', !box().some(x => x.to === 'nobody@x.test'));
  r = await no.raw('recover', { token: tok }); ok('link opens', r.s === 200, r); no.id = r.d.user.id; r = await no.raw('password', { password: 'Third-pass-3' }); ok('new password', r.s === 200, r); r = await new Who().raw('recover', { token: tok }); ok('link works once', r.s === 410, r); await esi.in('esi@studio.test', 'Third-pass-3');
  ok('people who turned email off get none', box().filter(x => x.to === 'ama@studio.test').length === mails && mails > 0, mails);
  // ---- suspend and remove
  r = await own.people({ action: 'suspend', user_id: own.id, reason: 'oops me' }); ok('not yourself', r.s === 400, r); r = await own.people({ action: 'suspend', user_id: KOJO, reason: 'on a break' }); ok('suspend', r.s === 200, r); r = await kojo.raw('me'); ok('out at once', r.s === 401, r); r = await kojo.in('kojo@studio.test', 'Fresh-pass-1'); ok('cannot sign in', /banned/.test(r.e), r);
  await own.people({ action: 'reactivate', user_id: KOJO, reason: 'back now' }); r = await kojo.in('kojo@studio.test', 'Fresh-pass-1'); ok('back', r.s === 200, r); r = await own.people({ action: 'remove', user_id: KOJO, reason: 'has left' }); ok('remove', r.s === 200, r); r = await kojo.raw('me'); ok('gone', r.s === 401, r);
  ok('their money stays, their details go', (await own.get('payments')).some(p => p.partner_id === KOJO) && !(await own.get('payout_accounts')).some(p => p.partner_id === KOJO)); r = await own.people({ action: 'invite', full_name: 'Kojo Again', email: 'kojo@studio.test', send_email: false }); ok('email is free again', r.s === 200, r); r = await own.people({ action: 'revoke_invite', user_id: r.d.user_id }); ok('revoke', r.s === 200, r);
  ok('a backup was made', fs.readdirSync(path.join(DATA, 'backups')).length === 1);
  const g = new Who; let codes = []; for (let k = 0; k < 10; k++) codes.push((await g.in('owner@studio.test', 'guess' + k)).s); ok('guessing is stopped', codes.includes(429), codes);
  console.log(bad ? `${bad} of ${n} checks FAILED` : `all ${n} checks passed`); process.exit(bad ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
