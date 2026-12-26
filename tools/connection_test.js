// Headless test of how the portal copes when Supabase cannot be reached. Everything is mocked.
// node connection_test.js <index.html> [screens dir]
const { chromium } = require('playwright');
const fs = require('fs'), path = require('path');
const [page_, outdir] = process.argv.slice(2);
const html = fs.readFileSync(page_, 'utf8');
const b64 = o => Buffer.from(JSON.stringify(o)).toString('base64url');
const exp = Math.floor(Date.now() / 1000) + 3600;
const jwt = b64({ alg: 'HS256', typ: 'JWT' }) + '.' + b64({ sub: 'u1', exp, aud: 'authenticated' }) + '.c2ln';
const me = { id: 'u1', role: 'admin', status: 'active', full_name: 'Studio Admin', email: 'admin@studio.test' };
const user = { id: 'u1', email: me.email, aud: 'authenticated', role: 'authenticated' };
const session = { access_token: jwt, refresh_token: 'r', token_type: 'bearer', expires_in: 3600, expires_at: exp, user };
const KEY = 'sb-bflvfcvltkpyshnedgtf-auth-token';
let failed = 0;
const check = (name, ok, got) => { if (!ok) failed++; console.log((ok ? 'ok   ' : 'FAIL ') + name + (ok ? '' : ' :: ' + JSON.stringify(got))); };

(async () => {
  const wait = ms => new Promise(z => setTimeout(z, ms));
  const browser = await chromium.launch();
  const open = async (hash, net, signedIn) => {
    const ctx = await browser.newContext({ viewport: { width: net.w || 1280, height: 860 } }), page = await ctx.newPage(), hits = [];
    if (signedIn) await ctx.addInitScript(([k, v]) => { if (!localStorage.getItem('seeded')) { localStorage.setItem(k, v); localStorage.setItem('seeded', '1'); } }, [KEY, JSON.stringify(session)]);
    await page.route('**/*', async r => {
      const u = new URL(r.request().url()), m = r.request().method(), json = (b, s = 200) => r.fulfill({ status: s, contentType: 'application/json', body: JSON.stringify(b) });
      if (u.host === 'portal.test') { if (/supabase-[\d.]+\.js$/.test(u.pathname)) return r.fulfill({ contentType: 'application/javascript', body: fs.readFileSync(path.join(path.dirname(page_), path.basename(u.pathname))) }); if (/favicon/.test(u.pathname)) return net.site === false ? r.abort() : r.fulfill({ contentType: 'image/svg+xml', body: '<svg/>' }); return r.fulfill({ contentType: 'text/html', body: html }); }
      if (!/supabase\.co$/.test(u.host)) return r.fulfill({ contentType: 'text/css', body: '' });
      if (m !== 'OPTIONS') hits.push(m + ' ' + u.pathname);
      if (net.hang && net.hang(u.pathname)) return;
      if (net.lag) await wait(net.lag);
      if (net.down && net.down(u.pathname, m, hits)) return r.abort('namenotresolved');
      if (u.pathname === '/auth/v1/token') return r.request().postDataJSON().password === 'wrong' ? json({ error_code: 'invalid_credentials', msg: 'Invalid login credentials' }, 400) : json(session);
      if (u.pathname === '/auth/v1/user') return net.revoked ? json({ code: 403, error_code: 'session_not_found', msg: 'Session not found' }, 403) : json(user);
      const one = (r.request().headers().accept || '').includes('object');
      if (u.pathname.endsWith('/profiles')) return json(one ? me : [me]);
      if (u.pathname.endsWith('/settings')) return json(one ? { id: 1, hold_days: 5 } : [{ id: 1, hold_days: 5 }]);
      if (u.pathname.endsWith('/clients')) return json([{ id: 'c1', name: 'Accra Bakery', partner_id: 'p1', created_at: '2026-12-01T00:00:00Z' }]);
      if (u.pathname.endsWith('/projects')) return json([{ id: 'j1', client_id: 'c1', name: 'Brand', budget: 100, rate_bp: 1000, status: 'in_progress', created_at: '2026-12-01T00:00:00Z' }]);
      return json([]);
    });
    page.on('pageerror', e => check('no script error', false, e.message));
    await page.goto('https://portal.test/' + hash);
    return { page, hits, ctx, state: () => page.evaluate(k => ({ hash: location.hash, auth: document.body.classList.contains('authmode'), h1: (document.querySelector('#auth h1') || {}).textContent, msg: (document.querySelector('#offmsg') || document.querySelector('#aerr') || {}).textContent, session: !!localStorage.getItem(k) }), KEY) };
  };
  const signIn = async (page, pw = 'Passw0rd1') => { await page.waitForSelector('#signinform'); await page.fill('#f-email', me.email); await page.fill('#f-cur', pw); await page.click('#signinform button[type=submit]'); };

  await Promise.all([
    (async () => { const net = { down: () => true }, t = await open('#admin-settings', net, true); await wait(8500);
      let s = await t.state(); check('reload while the server is out: says reconnecting, keeps the session', s.h1 === 'Reconnecting' && s.session && /internet is working/.test(s.msg), s);
      if (outdir) await t.page.screenshot({ path: path.join(outdir, 'reconnecting.png') });
      net.down = null; await t.page.click('[data-act=reconnect]').catch(() => {}); await wait(9000);
      s = await t.state(); check('opens the same page once the server is back', !s.auth && s.hash === '#admin-settings', s); })(),
    (async () => { const net = { down: () => true }, t = await open('#admin-dashboard', net, true); await wait(7000); net.down = null; await wait(9500);
      const s = await t.state(); check('reconnects by itself without a press', !s.auth && s.hash === '#admin-dashboard', s); })(),
    (async () => { let n = 0; const t = await open('#signin', { down: p => p === '/auth/v1/token' && ++n < 3 }, false); await signIn(t.page); await wait(4500);
      const s = await t.state(); check('a short drop while signing in goes unnoticed', !s.auth && s.hash === '#admin-dashboard', s); })(),
    (async () => { const t = await open('#signin', { down: () => true }, false); await signIn(t.page); await wait(7000);
      const s = await t.state(), b = await t.page.textContent('#signinform button[type=submit]'); check('server out at sign-in: blames the server', /internet is working/.test(s.msg) && b === 'Sign in', [s, b]); })(),
    (async () => { const t = await open('#signin', { down: () => true, site: false }, false); await signIn(t.page); await wait(7000);
      const s = await t.state(); check('everything out at sign-in: blames the connection', /seems to have dropped/.test(s.msg), s); })(),
    (async () => { const t = await open('#signin', { down: () => true }, false); await t.page.waitForSelector('#signinform'); await t.page.evaluate(() => Object.defineProperty(navigator, 'onLine', { get: () => false })); await signIn(t.page); await wait(7000);
      const s = await t.state(); check('device offline is named', /device is offline/.test(s.msg), s); })(),
    (async () => { const t = await open('#signin', {}, false); await signIn(t.page, 'wrong'); await wait(900);
      const s = await t.state(); check('wrong password: same message as before, asked once', /do not match/.test(s.msg) && t.hits.filter(h => /token/.test(h)).length === 1, [s, t.hits]); })(),
    (async () => { const t = await open('#admin-dashboard', { revoked: true }, true); await wait(1500);
      const s = await t.state(); check('a session that really ended goes to sign in', s.hash === '#signin' && s.h1 === 'Sign in', s); })(),
    (async () => { const net = {}, t = await open('#signin', net, false); net.down = p => /\/rest\/v1\/(clients|payments)/.test(p); await signIn(t.page); await wait(7000);
      let s = await t.state(); check('signed in but records cannot load: waits, no empty figures', s.h1 === 'Reconnecting', s); net.down = null; await wait(6500); s = await t.state(); check('then opens the dashboard', !s.auth && s.hash === '#admin-dashboard', s); })(),
    (async () => { const net = {}, t = await open('#admin-payments', net, true); await wait(1500); net.down = (p, m) => m === 'POST' && /payments$/.test(p);
      await t.page.click('[data-act=payment]'); await t.page.fill('#f-amt', '50'); await t.page.fill('#f-ref', 'X1'); await t.page.click('#mform button[type=submit]'); await wait(6500);
      const n = t.hits.filter(h => h === 'POST /rest/v1/payments').length, m = await t.page.textContent('#merr'); check('saving a payment is sent once only', n === 1 && /did not answer/.test(m), [n, m]); })(),
    (async () => { const t = await open('#admin-settings', { lag: 600 }, true); await wait(150);
      let s = await t.page.evaluate(() => ({ dark: document.body.classList.contains('authmode'), outline: !!document.querySelector('.sk-r'), old: /Loading the portal/.test(document.body.innerText) }));
      check('opening while signed in: the portal page shows at once, no dark loading screen', !s.dark && s.outline && !s.old, s);
      if (outdir) await t.page.screenshot({ path: path.join(outdir, 'opening.png') });
      await wait(2200); s = await t.state(); check('the records arrive together', !(await t.page.$('.sk-r')) && s.hash === '#admin-settings', s);
      await t.page.reload(); await wait(150); const n = await t.page.$$eval('#nav a', L => L.length); check('second visit: the menu is there from the start', n > 8, n);
      if (outdir) await t.page.screenshot({ path: path.join(outdir, 'opening-again.png') });
      await wait(2200); check('and it opens', !(await t.page.$('.sk-r')), 'outline still there'); })(),
    (async () => { const t = await open('#admin-dashboard', { hang: () => true }, true); await wait(4600);
      const m = await t.page.textContent('#skn'); check('server never answers: says the connection is slow', /connection is slow/.test(m), m); await wait(10500);
      const s = await t.state(); check('and gives up waiting after 12 seconds', s.h1 === 'Reconnecting' && s.session, s); })(),
    (async () => { const t = await open('#signin', {}, false); await t.page.waitForSelector('#signinform'); const s = await t.state(); check('signed out: straight to sign in', s.auth && s.h1 === 'Sign in', s); })(),
    (async () => { const t = await open('#admin-dashboard', {}, true); await wait(1200); await t.page.evaluate(() => document.querySelector('[data-act=signout]').click()); await wait(1200);
      const k = await t.page.evaluate(() => [localStorage.getItem('ts-last'), localStorage.getItem('ts-av')]); check('signing out clears what this device remembered', !k[0] && !k[1], k); })(),
  ]);
  await browser.close(); console.log(failed ? failed + ' failed' : 'all passed'); process.exit(failed ? 1 : 0);
})();
