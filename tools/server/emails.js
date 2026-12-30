// Every kind of email, made by the real server from made-up records, checked and kept as pictures.
// sh tools/server/run.sh emails.js <folder for the pictures> [folder with Gelasio, a font as wide as Georgia]
const fs = require('fs'), path = require('path'), { chromium } = require('playwright');
const [URL_, DATA, OUT, FONTS] = process.argv.slice(2);
const AMA = '00000000-0000-4000-8000-0000000000a2', J1 = '20000000-0000-4000-8000-000000000001', CH = '30000000-0000-4000-8000-000000000001';
let bad = 0, n = 0; const ok = (name, yes, got) => { n++; if (!yes) { bad++; console.log('FAIL ' + name + ' :: ' + JSON.stringify(got)); } };
class Who {
  constructor() { this.id = '-'; this.cookie = ''; }
  async raw(what, body) {
    const r = await fetch(URL_ + '/api.php?do=' + what, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Portal': this.id, cookie: this.cookie }, body: JSON.stringify(body || {}) });
    const c = r.headers.getSetCookie().map(x => x.split(';')[0]).pop(); if (c) this.cookie = c;
    const d = await r.json(); if (r.status !== 200) throw new Error(what + ': ' + d.error); if (d.user && what === 'signin') this.id = d.user.id; return d;
  }
  async add(table, row) { return (await this.raw('write', { op: 'insert', table, rows: [row] })).data[0]; }
  rpc(fn, args) { return this.raw('rpc', { fn, args }); }
}
const box = () => fs.existsSync(path.join(DATA, 'outbox.txt')) ? fs.readFileSync(path.join(DATA, 'outbox.txt'), 'utf8').trim().split('\n').map(JSON.parse) : [];
(async () => {
  const own = new Who, ama = new Who, got = {}; const today = new Date().toISOString().slice(0, 10);
  await own.raw('signin', { email: 'owner@studio.test', password: 'Owner-pass1' }); 
  const way = await own.raw('people', { action: 'password_link', user_id: AMA }); ama.id = (await ama.raw('recover', { token: /=([a-f0-9]{64})/.exec(way.link)[1] })).user.id;
  const take = async (name, to, f) => { const before = box().length; const r = await f(); for (let i = 0; i < 20 && box().length === before; i++) await new Promise(z => setTimeout(z, 50)); got[name] = box().slice(before).filter(m => m.to === to).pop(); ok(name + ' is sent', !!got[name]); return r; };
  const A = 'ama@studio.test', O = 'owner@studio.test';
  await take('chat-to-partner', A, () => own.add('messages', { partner_id: AMA, body: 'Good morning Ama. The first sketches for **Accra Bakery** are ready.\nCan you ask them if Thursday at 10 works for a call?' }));
  await take('chat-to-studio', O, () => ama.add('messages', { partner_id: AMA, body: 'Thursday at 10 works. They would also like to see the shop sign.' }));
  await take('mention', A, () => own.add('community_messages', { channel_id: CH, body: 'Welcome @Ama to the team. Say hello, everyone.', mentions: [AMA] }));
  const mine = await ama.add('community_messages', { channel_id: CH, body: 'Hello all' });
  await take('reply', A, () => own.add('community_messages', { channel_id: CH, parent_id: mine.id, body: 'Great to have you here.' }));
  await take('announcement', A, () => own.add('announcements', { title: 'New price list for websites', body: 'From January, every website starts with a short planning week.\nThe new list is in the portal. Please use it with new clients.', pinned: false }));
  await take('payment', A, () => own.add('payments', { project_id: J1, received_on: today, amount: 500000, tax: 0, method: 'mobile_money', reference: 'MM-2' }));
  await take('payout', A, () => own.rpc('record_payout', { p_partner: AMA, p_amount: 30000, p_paid_on: today, p_method: 'mobile_money', p_reference: 'MTN-48213', p_account_mask: '****0001' }));
  const ref = await take('referral-to-studio', O, () => ama.add('referrals', { business: 'Labadi Gym', contact: 'Yaa Owusu', phone: '020 000 0000', email: null, budget: 800000 }));
  await take('referral-approved', A, () => own.rpc('approve_referral', { p_referral: ref.id }));
  const no = await ama.add('referrals', { business: 'Osu Books', email: null, budget: 0 });
  await take('referral-not-accepted', A, () => own.rpc('reject_referral', { p_referral: no.id, p_reason: 'Already a client of ours' }));
  await take('payout-details', O, () => ama.raw('write', { op: 'update', table: 'payout_accounts', set: { account_number: '0240004821' }, where: [['partner_id', 'eq', AMA]] }));
  await take('invitation', 'kojo@studio.test', () => own.raw('people', { action: 'invite', full_name: 'Kojo Boateng', email: 'kojo@studio.test' }));
  await take('forgotten-password', A, () => new Who().raw('forgot', { email: A }));
  await take('password-from-owner', A, () => own.raw('people', { action: 'password_link', user_id: AMA, send_email: true }));
  await take('long-words', O, () => ama.add('referrals', { business: 'The Volta Regional Hospitality and Catering Association', email: null, budget: 0 }));

  await take('typed-code', O, () => ama.add('messages', { partner_id: AMA, body: 'Look <b>here</b>' }));
  ok('what people type is never code', !got['typed-code'].html.includes('<b>here') && got['typed-code'].text.includes('<b>here</b>'));
  ok('private messages show the words', !!got['chat-to-partner'].text.includes('first sketches for Accra Bakery'), got['chat-to-partner'].text);
  const b = await chromium.launch();
  // Drawn with the fonts Gmail shows on most devices: Arial and Georgia, not the portal's own.
  const font = () => FONTS ? `@font-face{font-family:Georgia;font-style:italic;font-weight:400;src:url(data:font/woff2;base64,${fs.readFileSync(path.join(FONTS, 'gelasio-latin-400-italic.woff2')).toString('base64')})}` : '';
  for (const [name, m] of Object.entries(got)) for (const [size, w] of [['computer', 760], ['phone', 390], ['small', 320]]) {
    const p = await b.newPage({ viewport: { width: w, height: 400 }, deviceScaleFactor: 2 });
    await p.setContent(m.html.replaceAll('&#039;Inter Tight&#039;,Inter,&#039;Helvetica Neue&#039;,Helvetica,', '').replaceAll('&#039;Libre Caslon Condensed&#039;,', '').replace('</head>', `<style>${font()}</style></head>`), { waitUntil: 'networkidle' });
    ok(`${name} fits on ${size}`, await p.evaluate(() => document.documentElement.scrollWidth <= innerWidth), w);
    ok(`${name} is not cut by Gmail`, m.html.length < 90000, m.html.length);
    if (OUT && size !== 'small') await p.screenshot({ path: path.join(OUT, `${name}-${size}.png`), fullPage: true }); await p.close();
  }
  await b.close(); console.log(`${n - bad} of ${n} checks passed`); process.exit(bad ? 1 : 0);
})().catch(e => { console.log(e); process.exit(1); });
