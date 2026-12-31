// The real page in a real browser on the server version. sh run.sh page.js [screens folder]
const { chromium } = require('playwright'); const fs = require('fs'), path = require('path');
const [URL_, DATA, shots] = process.argv.slice(2);
let bad = 0; const ok = (n, y, g) => { if (!y) bad++; console.log((y ? 'ok   ' : 'FAIL ') + n + (y ? '' : ' :: ' + JSON.stringify(g))); };
const mail = to => fs.readFileSync(path.join(DATA, 'outbox.txt'), 'utf8').trim().split('\n').map(JSON.parse).filter(m => m.to === to).pop().text;
(async () => {
  const b = await chromium.launch(), errs = [];
  const open = async (hash = '', w = 1280) => { const c = await b.newContext({ viewport: { width: w, height: 860 } }), p = await c.newPage();
    await p.route(/fonts\.g|er-api/, r => r.fulfill({ contentType: 'text/css', body: '' }));
    p.on('pageerror', e => errs.push(e.message)); p.on('console', m => { if (m.type() === 'error' && !/status of (4\d\d)|ERR_FAILED/.test(m.text())) errs.push(m.text()); }); p.on('dialog', d => { errs.push('dialog'); d.dismiss(); });
    await p.goto(URL_ + '/' + hash); return p; };
  const signIn = async (p, e, w) => { await p.waitForSelector('#signinform'); await p.fill('#f-email', e); await p.fill('#f-cur', w); await p.click('#signinform button[type=submit]'); };
  const at = (p, re) => p.waitForFunction(x => new RegExp(x).test(location.hash) && !document.body.classList.contains('authmode'), re, { timeout: 9000 }).then(() => true, () => false);
  const shot = async (p, n) => { if (shots) { await p.waitForTimeout(400); await p.screenshot({ path: path.join(shots, n + '.png') }); } };
  const go = async (p, h) => { await p.evaluate(x => location.hash = x, h); await p.waitForTimeout(250); };
  const own = await open(); await signIn(own, 'owner@studio.test', 'nope'); await own.waitForTimeout(900); ok('wrong password is explained', /do not match/.test(await own.textContent('#auth')));
  await signIn(own, 'owner@studio.test', 'Owner-pass1'); ok('owner signs in', await at(own, 'admin-dashboard')); await shot(own, 'owner');
  const t0 = Date.now(); await own.reload(); ok('opens again without signing in', await at(own, 'admin-dashboard')); await own.waitForFunction(() => /Accra Bakery|Ama/.test(document.body.innerText)); console.log('     reload to records: ' + (Date.now() - t0) + ' ms');
  const n = []; own.on('request', r => { if (/api\.php/.test(r.url())) n.push(r.url().split('do=')[1]); }); await own.reload(); await at(own, 'admin-dashboard'); await own.waitForTimeout(500); ok('few requests to open', n.filter(x => x !== 'live').length <= 6, n);
  for (const r of ['partners', 'clients', 'projects', 'payments', 'payouts', 'referrals', 'messages', 'announcements', 'reports', 'settings']) { await go(own, 'admin-' + r); }
  const ama = await open('', 390); await signIn(ama, 'ama@studio.test', 'Ama-pass-1'); await ama.waitForTimeout(900); ok('told to choose a new password', /choose a new password once/.test(await ama.textContent('#auth')));
  await go(own, 'admin-partner-00000000-0000-4000-8000-0000000000a2'); await own.click('[data-act=pmenu]'); await own.click('[data-act=pwlink]'); await own.waitForTimeout(200); await shot(own, 'pwlink1'); await own.locator('#mbg button[type=submit]').click(); await own.waitForTimeout(900); ok('the password link is emailed', /for 3 days/.test(mail('ama@studio.test')) && /Emailed to ama@studio.test/.test(await own.textContent('#toast'))); await shot(own, 'pwlink-sent');
  await own.setViewportSize({ width: 390, height: 800 }); await own.click('[data-act=pmenu]'); await own.waitForTimeout(300); await own.click('[data-act=pwlink]'); await own.waitForTimeout(300); await shot(own, 'pwlink-phone'); await own.setViewportSize({ width: 1280, height: 860 }); await own.selectOption('#mbg [name=how]', 'link'); await own.locator('#mbg button[type=submit]').click(); await own.waitForSelector('#linkbox'); await shot(own, 'pwlink'); const way = await own.inputValue('#linkbox'); await own.keyboard.press('Escape');
  await ama.goto('about:blank'); await ama.goto(URL_ + '/' + way.split('/').pop()); await ama.waitForSelector('#resetform'); for (const i of await ama.locator('#resetform input').all()) await i.fill('Ama-pass-1'); await ama.click('#resetform button[type=submit]'); await ama.waitForTimeout(1200); await shot(ama, 'pwdone'); await ama.goto('about:blank'); await ama.goto(URL_ + '/'); ok('partner gets in with the link, on a phone', await at(ama, 'partner-dashboard')); await shot(ama, 'partner');
  for (const r of ['clients', 'projects', 'commissions', 'payments', 'referrals', 'messages', 'announcements', 'profile']) { await go(ama, 'partner-' + r); }
  // export: the file is not compressed, so its words can be read as they are
  const file_ = async p => { const [d] = await Promise.all([p.waitForEvent('download'), p.click('#xp .xp-go')]); return [d.suggestedFilename(), fs.readFileSync(await d.path(), 'utf8')]; };
  await go(own, 'admin-reports'); await own.evaluate(() => document.querySelector('.dls').scrollIntoView({ block: 'end' })); await shot(own, 'reports'); await own.click('.dls [data-act=export]'); await own.click('#xp .xp-g button:nth-child(12)'); const [on, of] = await file_(own); await shot(own, 'export');
  ok('the owner exports a month', on === 'Twelfthspace partners November 2026.xlsx' && /<v>2000.01<\/v>/.test(of) && /<v>300<\/v>/.test(of) && /MM-1/.test(of) && /Nii Waiting/.test(of), on);
  await own.click('#xp .xp-g button:nth-child(2)'); ok('an empty month cannot be downloaded', await own.isDisabled('#xp .xp-go')); await own.keyboard.press('Escape'); ok('Escape closes the export', !(await own.isVisible('#xp')));
  await go(ama, 'partner-commissions'); await ama.click('.ptop [data-act=export]'); await shot(ama, 'export-phone'); const [an, af] = await file_(ama);
  ok('a partner exports only their own records', an === 'Twelfthspace partner Ama Mensah 2026.xlsx' && /Accra Bakery/.test(af) && /<v>300<\/v>/.test(af) && !/Nii Waiting|Commission earned by partners|name="Partners"/.test(af), an); await ama.keyboard.press('Escape');
  await go(own, 'admin-partner-00000000-0000-4000-8000-0000000000a3'); await own.click('[data-act=viewas]'); await own.waitForTimeout(250); await own.click('#head [data-act=export]'); ok("viewing as a partner never offers another partner's records", /, 0$/.test(await own.getAttribute('#xp .xp-g .all', 'aria-label'))); await own.keyboard.press('Escape'); await own.click('[data-act=exitview]'); await own.waitForTimeout(250);
  // live chat, both ways
  await go(own, 'admin-messages~general'); await go(ama, 'partner-messages~general'); await ama.waitForTimeout(3500);
  const wrote = async (p, t) => { const i = p.locator('.hin').first(); await i.fill(t); await i.press('Enter'); };
  await wrote(own, 'Hello from the studio'); ok('a message arrives by itself', await ama.waitForFunction(() => /Hello from the studio/.test(document.body.innerText), null, { timeout: 6000 }).then(() => true, () => false));
  await wrote(ama, 'Hello back'); ok('and back', await own.waitForFunction(() => /Hello back/.test(document.body.innerText), null, { timeout: 6000 }).then(() => true, () => false)); await shot(own, 'chat'); await shot(ama, 'chat-phone');
  // a file in the chat
  const file = own.locator('input[type=file]').first(); if (await file.count()) { await file.setInputFiles({ name: 'plan.txt', mimeType: 'text/plain', buffer: Buffer.from('the plan') }); await own.waitForTimeout(300); await own.locator('.hsend').first().click(); await own.waitForSelector('.hfile', { timeout: 5000 }).catch(() => {}); const h = await own.getAttribute('.hfile', 'href').catch(() => null); const txt = h && await own.evaluate(async u => (await fetch(u)).text(), h); ok('send and open a file', txt === 'the plan', [h, txt]); } else ok('file button found', false);
  // photo
  ok("the owner's photo shows", await own.evaluate(() => [...document.images].some(i => /file\.php\?b=avatars/.test(i.src) && i.naturalWidth > 0)));
  // change password from the page
  await go(own, 'admin-settings'); await own.evaluate(() => document.querySelector('[data-act=password]').click()); await own.fill('#mbg [name=cur]', 'Owner-pass1'); await own.fill('#mbg [name=new]', 'Owner-pass2!'); await own.fill('#mbg [name=new2]', 'Owner-pass2!'); await own.locator('#mbg button[type=submit], #mbg .btn.pink').last().click(); await own.waitForTimeout(2500); ok('change password', !(await own.evaluate(() => document.querySelector('#mbg').classList.contains('open'))) && /admin-settings/.test(own.url()), await own.textContent('#mbg'));
  // forgotten password by email
  const f = await open('#forgot'); await f.waitForSelector('#forgotform'); await f.fill('#forgotform input[type=email]', 'owner@studio.test'); await f.click('#forgotform button[type=submit]'); await f.waitForTimeout(1200); const link = /(http\S+#recover=\S+)/.exec(mail('owner@studio.test'))[1];
  const r = await open(link.split('/').pop()); await r.waitForSelector('#resetform', { timeout: 6000 }).catch(() => {}); ok('the emailed link opens New password', await r.locator('#resetform').count() === 1, r.url()); await shot(r, 'reset');
  for (const i of await r.locator('#resetform input').all()) await i.fill('Owner-pass3!'); await r.click('#resetform button[type=submit]'); await r.waitForTimeout(1500); await own.waitForTimeout(2500); ok('the other device is signed out by itself', await own.evaluate(() => document.body.classList.contains('authmode')));
  const again = await open(link.split('/').pop()); await again.waitForTimeout(1500); ok('a used link leads to Forgot password', /#forgot/.test(again.url()), again.url());
  // invitation
  const o2 = await open(); await signIn(o2, 'owner@studio.test', 'Owner-pass3!'); await at(o2, 'admin-dashboard'); const join = await o2.evaluate(() => fetch('api.php?do=people', { method: 'POST', headers: { 'X-Portal': PORTAL.me ? PORTAL.me.id : '00000000-0000-4000-8000-0000000000a1' }, body: JSON.stringify({ action: 'invite', full_name: 'Kojo New', email: 'kojo@studio.test', send_email: false }) }).then(x => x.json()));
  const k = await open(join.link.split('/').pop()); await k.waitForSelector('[data-act=joinnow]'); await k.click('[data-act=joinnow]'); await k.waitForSelector('#acceptform', { timeout: 6000 }).catch(() => {}); ok('invitation opens the welcome form', await k.locator('#acceptform').count() === 1, k.url()); await shot(k, 'invite');
  // sign out
  await o2.evaluate(() => document.querySelector('[data-act=signout]').click()); await o2.waitForTimeout(900); ok('sign out', await o2.evaluate(() => document.body.classList.contains('authmode'))); await o2.reload(); await o2.waitForTimeout(900); ok('stays signed out', /signin|^$/.test(new URL(o2.url()).hash.slice(1)), o2.url());
  // server out for a moment
  let cut = 2; await ama.route(/api\.php\?do=read/, x => cut-- > 0 ? x.abort() : x.continue()); await ama.reload(); ok('a short drop while opening goes unnoticed', await at(ama, 'partner-'));
  ok('no script errors', !errs.length, errs); await b.close(); process.exit(bad ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
