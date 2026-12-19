import { useState } from 'react';
import { Badge, Btn, Card, Page, useNow, useRun, useView } from '../ui.jsx';

// shortcut: fixed prep-time colours (amber 15 min, red 25 min); make them a setting if kitchens differ.
const AMBER_MIN = 15;
const RED_MIN = 25;

const COLUMNS = [
  { status: 'accepted', title: 'New', next: 'preparing', verb: 'Start' },
  { status: 'preparing', title: 'Cooking', next: 'ready_for_pickup', verb: 'Ready' },
  { status: 'ready_for_pickup', title: 'Ready' },
];

/** Prep timer board. Riders get their food only by giving the 4-digit PIN from their app; that starts the road SLA. */
export default function Kitchen() {
  const [orders] = useView('orders');
  const now = useNow();
  return (
    <Page title="Kitchen board">
      <div className="grid min-h-0 flex-1 grid-cols-3 gap-4">
        {COLUMNS.map((c) => {
          const list = (orders ?? []).filter((o) => o.status === c.status).sort((a, b) => Date.parse(a.kot_requested_at ?? a.accepted_at) - Date.parse(b.kot_requested_at ?? b.accepted_at));
          return (
            <div key={c.status} className="flex min-h-0 flex-col gap-3 rounded-lg bg-slate-200/60 p-3">
              <h2 className="font-semibold">{c.title} <span className="text-slate-500">({list.length})</span></h2>
              <div className="flex flex-col gap-3 overflow-auto">{list.map((o) => <Ticket key={o.id} o={o} col={c} now={now} />)}</div>
            </div>
          );
        })}
      </div>
    </Page>
  );
}

function Ticket({ o, col, now }) {
  const [busy, run] = useRun();
  const [pin, setPin] = useState('');
  const mins = Math.floor((now - Date.parse(o.kot_requested_at ?? o.accepted_at)) / 60000);
  const secs = Math.floor((now - Date.parse(o.kot_requested_at ?? o.accepted_at)) / 1000) % 60;
  const tone = mins >= RED_MIN ? 'border-red-600 bg-red-50' : mins >= AMBER_MIN ? 'border-amber-500 bg-amber-50' : 'border-transparent';
  const status = (to, ok) => run(() => window.desk.action('kitchenStatus', { orderId: o.id, status: to }), ok);
  const delivery = o.delivery_zone_id != null;

  return (
    <Card className={`flex flex-col gap-2 border-2 ${tone}`}>
      <div className="flex items-center justify-between">
        <span className="text-lg font-bold">{o.label ?? `#${o.id}`}</span>
        <span className={`font-mono text-lg font-semibold ${mins >= RED_MIN ? 'text-red-700' : mins >= AMBER_MIN ? 'text-amber-800' : ''}`} aria-label={`${mins} minutes since order`}>
          {mins}:{String(secs).padStart(2, '0')}
        </span>
      </div>
      <div className="flex gap-1">
        <Badge>{delivery ? 'Delivery' : o.mode === 'dine_in' ? 'Dine-in' : 'Pickup'}</Badge>
        {!o.kot_printed && <Badge tone="amber">KOT not printed</Badge>}
      </div>
      <ul className="text-base font-medium">{o.items.map((i, k) => <li key={k}>{i.qty} × {i.name}</li>)}</ul>
      <div className="flex flex-wrap gap-2">
        {col.next && <Btn disabled={busy} onClick={() => status(col.next)}>{col.verb}</Btn>}
        {col.status === 'ready_for_pickup' && !delivery && <Btn disabled={busy} onClick={() => status('delivered', `${o.label ?? `#${o.id}`} served`)}>Served</Btn>}
        <Btn tone="ghost" onClick={() => run(() => window.desk.printers.kot(o), 'KOT sent to the printer')}>{o.kot_printed ? 'Reprint KOT' : 'Print KOT'}</Btn>
      </div>
      {col.status === 'ready_for_pickup' && delivery && (o.rider_profile_id ? (
        <form className="flex items-end gap-2" onSubmit={(e) => { e.preventDefault(); run(() => window.desk.action('handover', { orderId: o.id, pin }), 'Handed to rider; road time started').then((r) => r && setPin('')); }}>
          <label className="flex flex-1 flex-col text-xs font-medium text-slate-600">Rider PIN
            <input inputMode="numeric" pattern="\d{4}" maxLength={4} value={pin} onChange={(e) => setPin(e.target.value.replace(/\D/g, ''))} className="font-mono text-2xl tracking-[0.5em]" />
          </label>
          <Btn type="submit" disabled={busy || pin.length !== 4}>Hand over</Btn>
        </form>
      ) : <p className="text-sm text-slate-500">Waiting for a rider to accept.</p>)}
    </Card>
  );
}
