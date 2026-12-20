import { LEVEL } from './ui.jsx';

const W = 150;
const H = 48;
const older = (a, b) => {
  const p = (v) => String(v).split(/[.+]/).map((n) => Number(n) || 0);
  const [x, y] = [p(a), p(b)];
  for (let i = 0; i < 3; i++) if (x[i] !== y[i]) return x[i] < y[i];
  return false;
};

/** Nodes and links for this client's setup, each coloured by its probe. */
export function graph(profile) {
  const h = profile.error ? null : profile.health;
  const c = profile.assessment.checks;
  const at = (k, fallback = 'No data') => c[k] ?? { level: h ? 'gray' : 'red', text: h ? fallback : profile.error ?? 'Unreachable' };
  const app = (flavor) => {
    const a = h?.apps?.seen?.find((x) => x.flavor === flavor);
    if (!a) return { level: 'gray', text: 'No requests seen from this app yet' };
    return { level: older(a.version, h.apps.min_version) ? 'amber' : 'green', text: `Build ${a.version} (minimum ${h.apps.min_version}), last call ${new Date(a.seen_at).toLocaleString()}` };
  };
  const mfs = h ? (h.mfs_mode === 'trxid' ? (c.sims?.level === 'red' ? c.sims : c.trxid ?? { level: 'green', text: 'TrxID mode' }) : { level: 'green', text: `Mode ${h.mfs_mode} (read-only)` }) : at('trxid');

  const nodes = {
    api: { x: 500, y: 220, name: 'Laravel API', ...(profile.error ? { level: 'red', text: profile.error } : c.setup.level !== 'green' ? c.setup : at('reach')) },
    db: { x: 190, y: 70, name: 'MariaDB · ledger', ...at('ledger') },
    cron: { x: 190, y: 170, name: profile.hosting_type === 'vps_cloudpanel' ? 'CloudPanel cron' : 'cPanel cron', ...at('cron') },
    queue: { x: 190, y: 270, name: 'Queue · SMS / FCM', ...at('queue') },
    backup: { x: 190, y: 370, name: 'Encrypted backups', ...(c.offsite?.level === 'red' ? c.offsite : at('backup')) },
    mfs: { x: 500, y: 70, name: `MFS · ${h?.mfs_mode ?? '?'}`, ...mfs },
    gps: { x: 500, y: 370, name: `GPS relay · ${h?.gps_store ?? '?'}`, ...at('gps') },
    customer: { x: 780, y: 70, name: 'Customer app / PWA', ...app('customer') },
    rider: { x: 780, y: 170, name: 'Rider app', ...app('rider') },
  };
  const links = [['api', 'db'], ['api', 'cron'], ['api', 'queue'], ['api', 'backup'], ['api', 'mfs'], ['api', 'gps'], ['api', 'customer'], ['api', 'rider'], ['gps', 'rider']];

  if (profile.setup_type === 'hybrid') {
    const pcs = h?.desk ?? [];
    const lag = pcs.length ? Math.max(...pcs.map((d) => d.last_sync_s)) : null;
    const printerBad = pcs.find((d) => d.printer_error || d.unprinted);
    nodes.pc = { x: 780, y: 290, name: `Client PC${pcs.length > 1 ? ` ×${pcs.length}` : ''}`, ...at('desk', 'No Client PC seen') };
    nodes.printer = { x: 780, y: 390, name: 'LAN / USB printer', level: !h || !pcs.length ? 'gray' : printerBad ? 'amber' : 'green',
      text: !pcs.length ? 'No PC reporting' : printerBad ? `${printerBad.device}: ${printerBad.printer_error || `${printerBad.unprinted} slip(s) waiting`}` : 'All KOT slips printed' };
    links.push(['api', 'pc', lag == null ? null : `3-way sync lag ${lag} s`], ['pc', 'printer']);
  } else {
    nodes.manager = { x: 780, y: 290, name: 'Manager app', ...app('manager') };
    nodes.printer = { x: 780, y: 390, name: 'Bluetooth KOT printer', ...at('printer', 'No Bluetooth printer heartbeat yet') };
    links.push(['api', 'manager'], ['manager', 'printer']);
  }
  return { nodes, links };
}

export default function Topology({ profile, selected, onSelect }) {
  const { nodes, links } = graph(profile);
  return (
    <svg viewBox="0 0 960 440" className="w-full" role="group" aria-label="Topology map">
      {links.map(([a, b, label]) => {
        const [p, q] = [nodes[a], nodes[b]];
        const l = q.level;
        return (
          <g key={`${a}-${b}`}>
            <line x1={p.x} y1={p.y} x2={q.x} y2={q.y} stroke={LEVEL[l].fill} strokeWidth={l === 'red' ? 2.5 : 1.5} strokeOpacity={l === 'gray' ? 0.4 : 0.8} className={l === 'green' ? 'flow' : ''} />
            {label && <text x={(p.x + q.x) / 2 + 6} y={(p.y + q.y) / 2 - 6} fill="#a1a1aa" fontSize="11">{label}</text>}
          </g>
        );
      })}
      {Object.entries(nodes).map(([k, n]) => (
        <g key={k} transform={`translate(${n.x - W / 2},${n.y - H / 2})`} onClick={() => onSelect(k)} className="cursor-pointer" role="button" tabIndex={0}
          aria-label={`${n.name}: ${LEVEL[n.level].label}`} onKeyDown={(e) => (e.key === 'Enter' || e.key === ' ') && onSelect(k)}>
          <rect width={W} height={H} rx="8" fill="#18181b" stroke={selected === k ? '#e4e4e7' : LEVEL[n.level].fill} strokeWidth={selected === k ? 2.5 : 1.5} />
          <circle cx="14" cy="17" r="5" fill={LEVEL[n.level].fill} />
          <text x="26" y="21" fill="#f4f4f5" fontSize="12" fontWeight="600">{n.name}</text>
          <text x="14" y="38" fill="#a1a1aa" fontSize="10">{LEVEL[n.level].label}</text>
        </g>
      ))}
    </svg>
  );
}
