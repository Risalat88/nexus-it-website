import { useState } from 'react';
import { Badge, Btn, Card, Empty, Field, Page, money, useRun, useView } from '../ui.jsx';

const ROTATE_AT = 0.8; // TrxIdGateway::ROTATE_AT: checkout moves to the next SIM at 80% of its monthly cap

/** Personal bKash/Nagad SIMs used in TrxID mode: how close each is to its monthly receive cap. */
export default function Sims() {
  const [sims] = useView('sims');
  return (
    <Page title="SIM cap gauges">
      {!(sims ?? []).length && <Empty>No SIMs set up.</Empty>}
      <div className="grid grid-cols-[repeat(auto-fill,minmax(20rem,1fr))] gap-4">{(sims ?? []).map((s) => <Gauge key={s.id} s={s} />)}</div>
    </Page>
  );
}

function Gauge({ s }) {
  const [cap, setCap] = useState(s.monthly_cap);
  const [busy, run] = useRun();
  const used = Number(s.month_used);
  const pct = Number(s.monthly_cap) > 0 ? used / Number(s.monthly_cap) : 1;
  const tone = pct >= 1 ? 'bg-red-600' : pct >= ROTATE_AT ? 'bg-amber-500' : 'bg-emerald-600';
  return (
    <Card className="flex flex-col gap-3">
      <div className="flex items-center justify-between">
        <div><div className="font-semibold capitalize">{s.provider}</div><div className="font-mono text-sm">{s.number}</div></div>
        {s._pending ? <Badge tone="blue">Syncing</Badge> : s.is_active ? <Badge tone="green">Active</Badge> : <Badge>Off</Badge>}
      </div>
      <div className="relative h-4 rounded-full bg-slate-200" role="meter" aria-valuemin={0} aria-valuemax={Number(s.monthly_cap)} aria-valuenow={used} aria-label={`${s.number} used this month`}>
        <div className={`h-4 rounded-full ${tone}`} style={{ width: `${Math.min(100, pct * 100)}%` }} />
        <div className="absolute top-0 h-4 w-0.5 bg-slate-900" style={{ left: `${ROTATE_AT * 100}%` }} title="Rotation point" />
      </div>
      <div className="text-sm">{money(used)} of {money(s.monthly_cap)} this month ({Math.round(pct * 100)}%){pct >= ROTATE_AT && <span className="text-amber-800"> · new checkouts use the next SIM</span>}</div>
      <div className="flex items-end gap-2">
        <Field label="Monthly cap ৳" className="flex-1"><input type="number" min="0" step="1000" value={cap} onChange={(e) => setCap(e.target.value)} /></Field>
        <Btn tone="ghost" disabled={busy || Number(cap) === Number(s.monthly_cap)} onClick={() => run(() => window.desk.edit('mfs_personal_sims', s.id, { monthly_cap: Number(cap) }))}>Save</Btn>
        <Btn tone="ghost" disabled={busy} onClick={() => run(() => window.desk.edit('mfs_personal_sims', s.id, { is_active: !s.is_active }))}>{s.is_active ? 'Turn off' : 'Turn on'}</Btn>
      </div>
    </Card>
  );
}
