// A stand-in for the old Supabase project: two people, a few records and files. node old.js <port>
const http = require('http');
const OWNER = '00000000-0000-4000-8000-0000000000a1', AMA = '00000000-0000-4000-8000-0000000000a2', T = '2026-12-01T10:00:00.123456+00:00';
const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64');
const pass = { 'owner@studio.test': ['Owner-pass1', OWNER], 'ama@studio.test': ['Ama-pass-1', AMA] };
const prof = (id, role, full_name, email, avatar_path) => ({ id, role, status: 'active', full_name, email, phone: null, city: null, created_at: T, account_mask: null, avatar_path, notify_email: true, notify_alerts: true });
const C1 = '10000000-0000-4000-8000-000000000001', CH = '30000000-0000-4000-8000-000000000001', J1 = '20000000-0000-4000-8000-000000000001';
const data = {
  settings: [{ id: 1, hold_days: 5, invite_expiry_days: 1 }],
  profiles: [prof(OWNER, 'admin', 'Studio Owner', 'owner@studio.test', OWNER + '/avatar-1.png'), prof(AMA, 'partner', 'Ama Mensah', 'ama@studio.test', null), prof('00000000-0000-4000-8000-0000000000a3', 'partner', 'Nii Waiting', 'nii@studio.test', null)],
  clients: [{ id: C1, name: 'Accra Bakery', contact: 'Nana', email: null, partner_id: AMA, created_at: T }],
  projects: [{ id: J1, client_id: C1, name: 'Brand', budget: 1500000, rate_bp: 1500, status: 'in_progress', created_at: T }],
  payments: [{ id: '40000000-0000-4000-8000-000000000001', project_id: J1, partner_id: AMA, rate_bp: 1500, received_on: '2026-11-02', amount: 200001, tax: 0, refunded: 0, reversed: false, method: 'mobile_money', reference: 'MM-1', commission: 30000, recorded_by: OWNER, created_at: T }],
  payouts: [], adjustments: [], referrals: [], referral_flags: [], announcements: [],
  messages: [{ id: '50000000-0000-4000-8000-000000000001', partner_id: AMA, sender_id: AMA, body: 'Hello', read_at: null, created_at: T, edited_at: null, attachments: [{ path: `dm/${AMA}/${AMA}/x-note.txt`, name: 'note.txt', size: 5, type: 'text/plain' }] }],
  channels: [{ id: CH, slug: 'general', name: 'general', description: 'Everyone', admin_only: false, archived: false, position: 0, created_by: null, created_at: T }],
  community_messages: [], message_reactions: [], payout_accounts: [{ partner_id: AMA, kind: 'momo', provider: 'MTN MoMo', account_number: '0240000001', account_name: 'Ama Mensah', branch: null, updated_at: T, updated_by: AMA }],
  audit_log: [{ id: 7, at: T, actor_id: OWNER, action: 'update', entity: 'projects', entity_id: J1, reason: 'Agreed', old_row: { rate_bp: 1000 }, new_row: { rate_bp: 1500 } }],
};
const own = id => ({ notifications: [{ id: '9' + id.slice(1), user_id: id, text: 'An old one', link: 'admin-messages', read_at: null, created_at: T, emailed_at: null, email_token: 'x' }], channel_reads: [{ user_id: id, channel_id: CH, last_read_at: T }], announcement_reads: [] });
let broken = '';
http.createServer((q, r) => {
  let b = ''; q.on('data', d => b += d).on('end', () => {
    const u = new URL(q.url, 'http://x'), json = (v, s = 200) => { r.writeHead(s, { 'Content-Type': 'application/json' }); r.end(JSON.stringify(v)); }, who = (q.headers.authorization || '').replace('Bearer tok-', '');
    if (u.pathname === '/break') { broken = u.searchParams.get('t'); return json({}); }
    if (u.pathname === '/auth/v1/token') { const x = JSON.parse(b), p = pass[x.email]; return p && p[0] === x.password ? json({ access_token: 'tok-' + p[1], user: { id: p[1], email: x.email } }) : json({ error_code: 'invalid_credentials' }, 400); }
    if (u.pathname === '/auth/v1/logout') { r.writeHead(204); return r.end(); }
    if (u.pathname.endsWith('/rpc/pending_invitations')) return json([{ id: '00000000-0000-4000-8000-0000000000a3', email: 'nii@studio.test', full_name: 'Nii Waiting', invited_at: T, role: 'partner' }]);
    if (u.pathname.startsWith('/storage/v1/object/authenticated/')) return u.pathname.includes('/avatars/') ? r.end(PNG) : r.end('hello');
    const t = u.pathname.split('/').pop(), off = +u.searchParams.get('offset');
    if (t === broken) return json({}, 500);
    json(((own(who)[t]) || (who === OWNER ? data[t] : []) || []).slice(off, off + 500));
  });
}).listen(+process.argv[2], '127.0.0.1');
