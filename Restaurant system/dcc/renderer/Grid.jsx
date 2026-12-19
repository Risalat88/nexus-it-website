import { BADGE, Btn, Card, Dot, LEVEL, Stat, ago, toast, useTick } from './ui.jsx';

const hours = (h) => (h == null ? 'none' : `${h} h`);
const secs = (s) => (s == null ? 'never' : s < 120 ? `${s} s` : `${Math.round(s / 60)} min`);

export default function Grid({ profiles, onOpen, onAdd }) {
  useTick(5000);
  if (!profiles) return <p className="p-6 text-sm text-zinc-500">Loading…</p>;
  if (!profiles.length) {
    return (
      <div className="mx-auto mt-24 max-w-md text-center">
        <h1 className="text-xl font-semibold">No clients yet</h1>
        <p className="mt-2 text-sm text-zinc-400">Pair a client hosting to start watching its health.</p>
        <Btn className="mt-4" onClick={onAdd}>Add client</Btn>
      </div>
    );
  }
  const counts = profiles.reduce((c, p) => ({ ...c, [p.assessment.level]: (c[p.assessment.level] ?? 0) + 1 }), {});
  return (
    <section className="p-5">
      <div className="mb-4 flex items-center gap-4 text-sm text-zinc-400">
        {['red', 'amber', 'green'].map((l) => <span key={l} className="flex items-center gap-1.5"><Dot level={l} />{counts[l] ?? 0} {LEVEL[l].label.toLowerCase()}</span>)}
        <Btn tone="ghost" className="ml-auto" onClick={() => window.dcc.profiles.refresh().catch((e) => toast(e.message, 'bad'))}>Check all now</Btn>
      </div>
      <div className="stagger grid grid-cols-[repeat(auto-fill,minmax(320px,1fr))] gap-4">
        {profiles.map((p) => {
          const h = p.error ? null : p.health;
          const l = p.assessment.level;
          const c = p.assessment.checks;
          return (
            <button key={p.profile_id} type="button" onClick={() => onOpen(p.profile_id)} className="text-left">
              <Card className={`relative overflow-hidden border-l-4 ${LEVEL[l].ring} hover:bg-zinc-800/60`}>
                <span className={`absolute right-0 top-0 h-full w-1.5 ${BADGE[p.ui_theme_badge]}`} />
                <div className="flex items-start gap-2">
                  <Dot level={l} />
                  <div className="min-w-0 flex-1">
                    <div className="truncate font-semibold">{p.display_name}</div>
                    <div className="truncate text-xs text-zinc-500">{p.host} · {p.setup_type.replace('_', '-')}</div>
                  </div>
                  <span className={`text-xs font-semibold ${LEVEL[l].text}`}>{p.checking ? 'checking…' : LEVEL[l].label}</span>
                </div>
                <div className="mt-3 grid grid-cols-3 gap-3">
                  <Stat label="Heartbeat" level={p.error ? 'red' : 'green'}>{p.error ? 'no answer' : ago(p.okAt)}</Stat>
                  <Stat label="Cron lag" level={c.cron?.level}>{h ? secs(h.cron.lag_s) : '—'}</Stat>
                  <Stat label="Backup age" level={c.backup?.level}>{h ? hours(h.backup.age_h) : '—'}</Stat>
                  <Stat label="TrxID queue" level={c.trxid?.level}>{h ? (h.trxid_queue ?? 'n/a') : '—'}</Stat>
                  <Stat label="MFS mode">{h ? <span className="rounded bg-zinc-800 px-1.5 text-xs" title="Read-only: set by MFS_MODE in the hosting's .env">{h.mfs_mode}</span> : '—'}</Stat>
                  <Stat label="Ledger" level={c.ledger?.level}>{h ? (h.ledger.chain_ok ? 'intact' : 'BROKEN') : '—'}</Stat>
                </div>
                {p.error && <p className="mt-3 line-clamp-2 text-xs text-red-400">{p.error}</p>}
                {!p.error && l !== 'green' && (
                  <p className="mt-3 line-clamp-2 text-xs text-zinc-400">{Object.values(c).filter((x) => x.level !== 'green').map((x) => x.text).join(' · ')}</p>
                )}
              </Card>
            </button>
          );
        })}
      </div>
    </section>
  );
}
