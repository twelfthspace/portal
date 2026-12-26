/* Stands in for the Supabase library the page was written for, and talks to our own server instead (api.php).
   Same calls, same answers, so the pages themselves do not change. */
(() => {
const KEY = 'sb-bflvfcvltkpyshnedgtf-auth-token';
let me = window.PORTAL && window.PORTAL.me, opening = null;
const heard = new Set();
const say = ev => heard.forEach(f => { try { f(ev, session()); } catch (e) { console.error(e); } });
const session = () => me ? { access_token: 'here', token_type: 'cookie', user: me } : null;
const known = u => { me = u; try { u ? localStorage.setItem(KEY, 'here') : localStorage.removeItem(KEY); } catch (_) {} };
const gone = () => { if (me) { known(null); say('SIGNED_OUT'); } };
const lost = () => Object.assign(new Error('Failed to fetch'), { name: 'AuthRetryableFetchError', status: 0 });
const nap = ms => new Promise(z => setTimeout(z, ms));

/* Reading, and signing in, is tried again after a short connection drop. Anything that saves is sent once only,
   so a payment can never be recorded twice. */
async function call(what, body, o = {}) {
  const waits = o.again ? [500, 1500, 3000] : [];
  for (let k = 0; ; k++) {
    const c = new AbortController(), t = o.again ? setTimeout(() => c.abort(), o.limit || 12000) : 0;
    let r, d;
    try {
      r = await fetch('api.php?do=' + what, { method: 'POST', cache: 'no-store', signal: c.signal, headers: { 'Content-Type': o.type || 'application/json', 'X-Portal': me ? me.id : '-' }, body: o.raw || JSON.stringify(body || {}) });
      d = await r.json();
    } catch (_) {
      if (k >= waits.length || c.signal.aborted) throw lost();
      await nap(waits[k]); continue;
    } finally { clearTimeout(t); }
    if (r.ok) return d;
    /* another person signed in on this browser: open the page again as them */
    if (r.status === 401 && d.error === 'changed') { location.reload(); await new Promise(() => {}); }
    if (r.status === 401) gone();
    throw Object.assign(new Error(d.error || 'Something went wrong. Try again.'), { status: r.status });
  }
}
const answer = p => p.then(data => ({ data, error: null }), error => ({ data: null, error }));

/* Everything the page asks for in the same moment goes in one request. */
let queue = [];
function read(r) {
  return new Promise((ok, no) => {
    queue.push({ r, ok, no });
    if (queue.length === 1) setTimeout(() => {
      const all = queue; queue = [];
      for (let i = 0; i < all.length; i += 40) { const some = all.slice(i, i + 40);
        call('read', { many: some.map(x => x.r) }, { again: true }).then(list => some.forEach((x, k) => list[k].error ? x.no(Object.assign(new Error(list[k].error), { status: list[k].status })) : x.ok(list[k].data)), e => some.forEach(x => x.no(e))); }
    }, 0);
  });
}
function from(table) {
  const s = { op: 'select', where: [], order: [] };
  const send = async () => {
    if (s.op === 'select') return read({ table, where: s.where, order: s.order, limit: s.limit });
    return (await call('write', s.op === 'insert' ? { op: 'insert', table, rows: s.rows } : { op: s.op, table, set: s.set, where: s.where })).data;
  };
  const b = {
    select: () => b,
    insert: rows => { s.op = 'insert'; s.rows = [].concat(rows); return b; },
    upsert: rows => b.insert(rows),
    update: set => { s.op = 'update'; s.set = set; return b; },
    delete: () => { s.op = 'delete'; return b; },
    eq: (c, v) => { s.where.push([c, 'eq', v]); return b; },
    in: (c, v) => { s.where.push([c, 'in', v]); return b; },
    match: o => { for (const c in o) b.eq(c, o[c]); return b; },
    order: (c, o) => { s.order.push([c, !(o && o.ascending === false)]); return b; },
    limit: n => { s.limit = n; return b; },
    single: () => { s.one = 1; return b; },
    maybeSingle: () => { s.one = 2; return b; },
    then: (ok, no) => answer(send().then(d => {
      if (!s.one) return d;
      if (d && d.length === 1) return d[0];
      if (s.one === 2 && d && !d.length) return null;
      throw new Error('That could not be found.');
    })).then(ok, no),
  };
  return b;
}
const READS = ['community_directory', 'pending_invitations'];
const rpc = (fn, args) => answer(READS.includes(fn) ? read({ rpc: fn }) : call('rpc', { fn, args: args || {} }).then(d => d.data));

const auth = {
  async getSession() { if (opening) { try { await opening; } catch (error) { return { data: { session: null }, error }; } } return { data: { session: session() }, error: null }; },
  getUser: async () => { const r = await answer(call('me', {}, { again: true })); return { data: { user: r.data && r.data.user }, error: r.error }; },
  async signInWithPassword({ email, password }) {
    /* the very first sign-in also copies every record and file, so it may take a while */
    const r = await answer(call('signin', { email, password }, { again: true, limit: 280000 }));
    if (r.error) return { data: { user: null, session: null }, error: r.error };
    known(r.data.user); return { data: { user: me, session: session() }, error: null };
  },
  async verifyOtp({ token_hash }) { const r = await answer(call('join', { token: token_hash })); if (r.error) return { data: {}, error: r.error }; known(r.data.user); return { data: { user: me, session: session() }, error: null }; },
  async updateUser({ password }) { const r = await answer(password ? call('password', { password }) : Promise.resolve({ user: me })); return { data: { user: r.data && r.data.user }, error: r.error }; },
  resetPasswordForEmail: email => answer(call('forgot', { email })),
  async signOut(o) {
    const scope = (o && o.scope) || 'global';
    if (!me) return { error: null };
    const r = await answer(call('signout', { scope }));
    if (scope !== 'others' && (!r.error || r.error.status === 401)) gone();
    return { error: r.error && r.error.status !== 401 ? r.error : null };
  },
  onAuthStateChange: f => { heard.add(f); return { data: { subscription: { unsubscribe: () => heard.delete(f) } } }; },
};

const storage = { from: bucket => ({
  upload: (path, file, o) => answer(call('upload&bucket=' + bucket + '&path=' + encodeURIComponent(path), null, { raw: file, type: (o && o.contentType) || file.type || 'application/octet-stream' })),
  remove: paths => answer(call('unfile', { bucket, paths })),
  /* no signing needed: the server checks who is asking each time */
  createSignedUrls: async paths => ({ data: paths.map(path => ({ path, signedUrl: 'file.php?b=' + bucket + '&p=' + encodeURIComponent(path), error: null })), error: null }),
}) };
const functions = { invoke: async (_, { body }) => { const r = await answer(call('people', body)); if (r.error && r.error.status) r.error.context = { json: async () => ({ error: r.error.message }) }; return r; } };

/* Live updates: ask what changed every few seconds, less often while the page is in the background. */
const chans = new Set();
let timer = 0, asking = false, seen = null, last = null, typed = '';
async function tick() {
  clearTimeout(timer); if (!chans.size || asking) return;
  asking = true;
  try {
    const typing = typed; typed = '';
    const d = await call('live', { last, typing }, { again: false });
    const fire = (type, match, x) => chans.forEach(c => c.on_.forEach(h => { if (h.type === type && match(h.f)) h.cb(x); }));
    for (const n of last === null ? [] : d.notes) fire('postgres_changes', f => f.table === 'notifications', { eventType: 'INSERT', new: n });
    last = d.last;
    if (seen) for (const t in d.rev) if (d.rev[t] !== seen[t]) fire('postgres_changes', f => f.table === t, { eventType: '*', table: t });
    seen = d.rev;
    const who = d.online.slice().sort().join();
    chans.forEach(c => { if (c.who !== who && c.on_.some(h => h.type === 'presence')) { c.who = who; c.state = Object.fromEntries(d.online.map(i => [i, [{}]])); fire('presence', () => true, {}); } });
    d.typing.forEach(p => fire('broadcast', f => f.event === 't', { payload: p }));
  } catch (_) {} finally { asking = false; if (chans.size) timer = setTimeout(tick, document.hidden ? 15000 : 3000); }
}
document.addEventListener('visibilitychange', () => { if (!document.hidden) tick(); });
const channel = () => { const c = { on_: [], state: {}, who: null,
  on: (type, f, cb) => { c.on_.push({ type, f, cb }); return c; },
  subscribe: cb => { chans.add(c); clearTimeout(timer); timer = setTimeout(tick, 50); if (cb) setTimeout(() => cb('SUBSCRIBED'), 0); return c; },
  presenceState: () => c.state, track: async () => 'ok',
  send: async ({ payload }) => { typed = payload.c; tick(); return 'ok'; } }; return c; };
const removeChannel = c => { chans.delete(c); if (!chans.size) { clearTimeout(timer); seen = last = null; } };

window.supabase = { createClient: () => {
  /* a new-password link from an email */
  const m = /^#recover=([a-f0-9]{64})/.exec(location.hash);
  if (m) opening = call('recover', { token: m[1] }).then(d => { known(d.user); opening = null; }, e => {
    if (e.status) { location.replace('#error=expired&type=recovery'); location.reload(); return new Promise(() => {}); }
    throw e; });
  return { from, rpc, auth, storage, functions, channel, removeChannel };
} };
})();
