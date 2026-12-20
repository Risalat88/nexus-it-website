import { useEffect, useState } from 'react';
import { Btn, Field, label, useNow, useView } from './ui.jsx';
import Queue from './screens/Queue.jsx';
import Kitchen from './screens/Kitchen.jsx';
import Pos from './screens/Pos.jsx';
import Alarms from './screens/Alarms.jsx';
import Pantry from './screens/Pantry.jsx';
import Quotas from './screens/Quotas.jsx';
import Wastage from './screens/Wastage.jsx';
import Voids from './screens/Voids.jsx';
import Sims from './screens/Sims.jsx';
import Sla from './screens/Sla.jsx';
import Reports from './screens/Reports.jsx';
import Printers from './screens/Printers.jsx';
import Exports from './screens/Exports.jsx';

const MGR = ['manager', 'owner'];
const ALL = ['cashier', 'kitchen', 'manager', 'owner'];

/** Who sees what mirrors the server's route roles; the server still checks every call. */
const SCREENS = [
  { id: 'queue', name: 'Incoming queue', group: 'Service', icon: 'M4 6h16M4 12h16M4 18h10', C: Queue, roles: MGR },
  { id: 'kitchen', name: 'Kitchen board', group: 'Service', icon: 'M6 3v8a3 3 0 0 0 6 0V3M9 11v10M17 3c-2 2-2 6 0 8v10', C: Kitchen, roles: ['kitchen', ...MGR] },
  { id: 'pos', name: 'Tables & POS', group: 'Service', icon: 'M3 10h18M5 10v10M19 10v10M8 6h8l2 4H6z', C: Pos, roles: ['cashier', ...MGR] },
  { id: 'alarms', name: 'Alarms', group: 'Service', icon: 'M12 3a6 6 0 0 0-6 6v4l-2 3h16l-2-3V9a6 6 0 0 0-6-6zM10 19a2 2 0 0 0 4 0', C: Alarms, roles: ALL },
  { id: 'pantry', name: 'Pantry & BOM', group: 'Stock', icon: 'M4 7l8-4 8 4v10l-8 4-8-4zM4 7l8 4 8-4M12 11v10', C: Pantry, roles: MGR },
  { id: 'quotas', name: 'Daily quotas', group: 'Stock', icon: 'M4 20V10M10 20V4M16 20v-7M22 20H2', C: Quotas, roles: MGR },
  { id: 'wastage', name: 'Wastage log', group: 'Stock', icon: 'M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13', C: Wastage, roles: MGR },
  { id: 'voids', name: 'Void reversals', group: 'Money', icon: 'M3 12a9 9 0 1 0 3-6.7L3 8M3 3v5h5', C: Voids, roles: MGR },
  { id: 'sims', name: 'SIM caps', group: 'Money', icon: 'M7 2h7l4 4v16H7zM10 12h5v5h-5z', C: Sims, roles: MGR, when: (m) => m?.mfs_mode === 'trxid' },
  { id: 'reports', name: 'P&L & brands', group: 'Money', icon: 'M3 3v18h18M7 15l4-4 3 3 6-6', C: Reports, roles: ['owner'] },
  { id: 'exports', name: 'Data export', group: 'Money', icon: 'M12 3v12M7 10l5 5 5-5M4 21h16', C: Exports, roles: MGR },
  { id: 'sla', name: 'SLA config', group: 'Setup', icon: 'M12 7v5l3 2M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z', C: Sla, roles: MGR },
  { id: 'printers', name: 'Printers', group: 'Setup', icon: 'M6 9V3h12v6M6 18H4v-7h16v7h-2M8 14h8v7H8z', C: Printers, roles: ALL },
];

const Icon = ({ d, className = 'h-4 w-4' }) => (
  <svg className={className} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round" aria-hidden><path d={d} /></svg>
);

export default function App() {
  const [s, setS] = useState(null);
  useEffect(() => {
    window.desk.session().then(setS);
    return window.desk.onChange(setS);
  }, []);
  if (!s) return null;
  return s.user ? <Shell s={s} /> : <Login s={s} onIn={setS} />;
}

function Login({ s, onIn }) {
  const [f, setF] = useState({ apiBase: s.apiBase, login: '', password: '' });
  const [err, setErr] = useState(null);
  const [busy, setBusy] = useState(false);
  const [show, setShow] = useState(false);
  const submit = async (e) => {
    e.preventDefault();
    setBusy(true);
    setErr(null);
    try { onIn(await window.desk.login(f)); } catch (x) { setErr(x.message); } finally { setBusy(false); }
  };
  const set = (k) => (e) => setF({ ...f, [k]: e.target.value });
  return (
    <main className="grid h-screen grid-cols-[1fr_1.1fr]">
      <div className="relative flex flex-col justify-between overflow-hidden bg-slate-950 p-12 text-slate-100">
        <div className="display text-2xl font-extrabold">Nexis<span className="text-brand-500">.</span> <span className="font-sans text-base font-medium text-slate-400">Restaurant PC</span></div>
        <div className="animate-rise">
          <h2 className="text-6xl font-extrabold leading-[.95]">Orders, kitchen<br />and counter.<br /><span className="text-brand-500">One screen.</span></h2>
          <p className="mt-5 max-w-sm text-slate-400">Keeps working when the internet drops. Everything you do offline uploads as soon as the server is reachable.</p>
        </div>
        <p className="text-xs text-slate-500">Ctrl+1–9 jumps between screens once you are signed in.</p>
      </div>
      <div className="grid place-items-center bg-slate-50">
        <form onSubmit={submit} className="flex w-96 animate-rise flex-col gap-4 [animation-delay:120ms]">
          <div><h1 className="text-4xl font-extrabold">Sign in</h1><p className="mt-1 text-sm text-slate-500">Manager, kitchen and counter staff sign in with their own account.</p></div>
          <Field label="Email or phone"><input className="!py-2.5" value={f.login} onChange={set('login')} autoFocus required /></Field>
          <Field label="Password">
            <span className="relative flex">
              <input className="!py-2.5 flex-1 pr-16" type={show ? 'text' : 'password'} value={f.password} onChange={set('password')} required />
              <button type="button" onClick={() => setShow(!show)} className="absolute inset-y-0 right-2 text-xs font-semibold text-slate-500 hover:text-slate-800" aria-pressed={show}>{show ? 'Hide' : 'Show'}</button>
            </span>
          </Field>
          <details className="text-xs text-slate-500">
            <summary className="cursor-pointer select-none">Server: {f.apiBase || 'not set'}</summary>
            <Field label="Server address" className="mt-2"><input value={f.apiBase} onChange={set('apiBase')} required /></Field>
          </details>
          {err && <p role="alert" className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">{err}</p>}
          <Btn type="submit" disabled={busy} className="!py-2.5 text-base">{busy ? 'Signing in…' : 'Sign in'}</Btn>
        </form>
      </div>
    </main>
  );
}

const LICENSE_TONE = { active: 'green', grace: 'amber', read_only_locked: 'red' };

function Pill({ tone = 'slate', children, onClick }) {
  const c = { slate: 'bg-slate-100 text-slate-700', green: 'bg-emerald-50 text-emerald-800', amber: 'bg-amber-50 text-amber-900', red: 'bg-red-50 text-red-800' }[tone];
  const Tag = onClick ? 'button' : 'span';
  return <Tag type={onClick ? 'button' : undefined} onClick={onClick} className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ${c} ${onClick ? 'underline-offset-2 hover:underline' : ''}`}>{children}</Tag>;
}

function Shell({ s }) {
  const screens = SCREENS.filter((x) => x.roles.includes(s.user.role) && (!x.when || x.when(s.manifest)));
  const [tab, setTab] = useState(screens[0].id);
  const Screen = (screens.find((x) => x.id === tab) ?? screens[0]).C;
  const [alarms] = useView('alarms');
  const open = (alarms ?? []).filter((a) => a.status !== 'resolved');
  const red = open.filter((a) => a.tier === 'red').length;
  const amber = open.length - red;
  const now = useNow(30000);

  useEffect(() => {
    const onKey = (e) => {
      const n = Number(e.key);
      if (e.ctrlKey && n >= 1 && n <= screens.length) { e.preventDefault(); setTab(screens[n - 1].id); }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [screens.length]); // eslint-disable-line react-hooks/exhaustive-deps

  const groups = [...new Set(screens.map((x) => x.group))];
  return (
    <div className="grid h-screen grid-cols-[14rem_1fr] grid-rows-[auto_1fr]">
      <aside className="row-span-2 flex flex-col bg-slate-950 text-slate-300">
        <div className="display px-5 pb-3 pt-5 text-2xl font-extrabold text-white">Nexis<span className="text-brand-500">.</span></div>
        <nav className="flex flex-1 flex-col gap-4 overflow-auto px-2 pb-3" aria-label="Screens">
          {groups.map((g) => (
            <div key={g} className="flex flex-col gap-0.5">
              <div className="px-3 pb-1 text-xs font-medium text-slate-500">{g}</div>
              {screens.filter((x) => x.group === g).map((x) => {
                const n = screens.indexOf(x) + 1;
                return (
                  <button key={x.id} type="button" onClick={() => setTab(x.id)} aria-current={tab === x.id ? 'page' : undefined} title={n <= 9 ? `Ctrl+${n}` : undefined}
                    className={`group relative flex items-center gap-2.5 rounded-xl px-3 py-2 text-left text-sm transition duration-200 ${tab === x.id ? 'bg-white/10 font-semibold text-white' : 'hover:translate-x-0.5 hover:bg-white/5 hover:text-white'}`}>
                    {tab === x.id && <span className="absolute inset-y-2 -left-2 w-1 animate-pop rounded-full bg-brand-500" aria-hidden />}
                    <Icon d={x.icon} className={`h-4 w-4 ${tab === x.id ? 'text-brand-500' : ''}`} />
                    <span className="flex-1">{x.name}</span>
                    {x.id === 'alarms' && open.length > 0
                      ? <span className={`rounded-full px-1.5 text-xs font-bold ${red ? 'breathe bg-red-600 text-white' : 'bg-turmeric text-slate-950'}`}>{open.length}</span>
                      : n <= 9 && <kbd className="hidden text-[10px] text-slate-500 group-hover:inline">^{n}</kbd>}
                  </button>
                );
              })}
            </div>
          ))}
        </nav>
        <div className="flex items-center gap-3 border-t border-slate-800 p-3">
          <span className="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-slate-800 text-xs font-bold uppercase text-white">{s.user.name?.slice(0, 2)}</span>
          <div className="min-w-0 flex-1 text-xs"><div className="truncate font-semibold text-slate-100">{s.user.name}</div><div className="capitalize text-slate-500">{s.user.role}</div></div>
          <button type="button" className="rounded-md p-1.5 text-slate-400 hover:bg-slate-800 hover:text-white" title="Sign out" aria-label="Sign out" onClick={() => window.desk.logout()}>
            <Icon d="M15 17l5-5-5-5M20 12H9M12 21H5a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h7" />
          </button>
        </div>
      </aside>
      <header className="flex flex-wrap items-center gap-2 border-b border-slate-200 bg-white px-6 py-2.5 text-sm">
        <Pill tone={s.online ? 'green' : 'red'}>
          <span className={`h-2 w-2 rounded-full ${s.online ? 'breathe bg-emerald-500' : 'animate-pulse bg-red-600'}`} aria-hidden />
          {s.online ? 'Online' : 'Offline: working from this PC'}
        </Pill>
        {s.lastSyncAt && <Pill>Synced {new Date(s.lastSyncAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</Pill>}
        {s.online && s.lastError && <Pill tone="red">Sync problem: {s.lastError}</Pill>}
        {s.pending > 0 && <Pill tone="amber">{s.pending} waiting to upload</Pill>}
        {s.failed > 0 && <Pill tone="red" onClick={() => setTab('alarms')}>{s.failed} failed uploads →</Pill>}
        {s.unprinted > 0 && <Pill tone="amber">{s.unprinted} slips waiting for a printer</Pill>}
        <span className="ml-auto flex items-center gap-3 text-slate-500">
          {s.manifest && <Pill tone={LICENSE_TONE[s.manifest.license_status] ?? 'slate'}>
            {label(s.manifest.plan_tier)} · {label(s.manifest.license_status)}{s.manifest.paid_until && ` · paid until ${s.manifest.paid_until}`}
          </Pill>}
          <span>{s.manifest?.mfs_mode === 'trxid' ? 'bKash/Nagad: TrxID' : 'bKash/Nagad: official API'}</span>
          <span className="display text-base font-bold tabular-nums text-slate-900">{new Date(now).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}</span>
        </span>
      </header>
      <main className="relative min-h-0 overflow-hidden bg-slate-50">
        {s.manifest?.license_status === 'read_only_locked' && (
          <div role="alert" className="bg-red-600 px-6 py-2 text-sm font-semibold text-white">
            New online orders are paused: the licence is locked. Deliveries already running finish normally; history, reports and exports stay open.
          </div>
        )}
        {s.manifest?.license_status === 'grace' && (
          <div role="status" className="bg-turmeric px-6 py-2 text-sm font-semibold text-slate-950">Licence in grace period. Renew to keep online ordering open.</div>
        )}
        {(red > 0 || amber > 0) && tab !== 'alarms' && (
          <button type="button" onClick={() => setTab('alarms')}
            className={`flex w-full items-center gap-2 px-6 py-2 text-left text-sm font-semibold ${red ? 'bg-red-600 text-white' : 'bg-turmeric text-slate-950'}`}>
            <Icon d={SCREENS.find((x) => x.id === 'alarms').icon} />
            {red > 0 && `${red} red alarm${red > 1 ? 's' : ''} (out of stock). `}{amber > 0 && `${amber} amber (running low). `}<span className="ml-auto">Open alarms →</span>
          </button>
        )}
        <div key={tab} className="h-full animate-rise"><Screen s={s} /></div>
        <Toasts />
      </main>
    </div>
  );
}

function Toasts() {
  const [items, setItems] = useState([]);
  useEffect(() => {
    const add = (t) => {
      setItems((xs) => [...xs.slice(-3), t]);
      setTimeout(() => setItems((xs) => xs.filter((x) => x !== t)), t.tone === 'bad' ? 8000 : 4000);
    };
    const onToast = (e) => add(e.detail);
    window.addEventListener('desk-toast', onToast);
    const off = window.desk.onAlert((a) => add(a.type === 'printer'
      ? { msg: `${a.printer}: ${a.paperOut ? 'out of paper' : a.error}. Will retry.`, tone: 'bad' }
      : { msg: `${a.count} setting change(s) clashed with another device; the server's value was kept. See Alarms.`, tone: 'warn' }));
    return () => { window.removeEventListener('desk-toast', onToast); off(); };
  }, []);
  return (
    <div className="pointer-events-none absolute bottom-4 right-4 z-50 flex w-96 flex-col gap-2" role="status" aria-live="polite">
      {items.map((t, i) => (
        <div key={i} className={`pointer-events-auto flex animate-toast items-start gap-3 rounded-2xl px-4 py-3 text-sm shadow-2xl shadow-slate-950/20 ${t.tone === 'bad' ? 'bg-red-600 text-white' : t.tone === 'warn' ? 'bg-turmeric text-slate-950' : 'bg-slate-950 text-white'}`}>
          <span className="flex-1">{t.msg}</span>
          <button type="button" aria-label="Dismiss" className="-m-1 rounded p-1 opacity-70 hover:opacity-100" onClick={() => setItems((xs) => xs.filter((x) => x !== t))}>✕</button>
        </div>
      ))}
    </div>
  );
}
