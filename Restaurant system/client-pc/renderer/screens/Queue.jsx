import { useState } from 'react';
import { Badge, Btn, Card, Empty, Field, Loading, Page, label, money, useNow, useRun, useView } from '../ui.jsx';

/** New app orders: accept COD, approve bKash/Nagad TrxIDs (TrxID mode only; this PC and the Manager App are the only approvers). */
export default function Queue({ s }) {
  const [orders] = useView('orders');
  const now = useNow(15000);
  const incoming = (orders ?? []).filter((o) => ['pending_approval', 'pending_payment'].includes(o.status));
  const active = (orders ?? []).filter((o) => ['accepted', 'preparing', 'ready_for_pickup', 'out_for_delivery'].includes(o.status));

  return (
    <Page title="Incoming queue" actions={<span className="text-sm text-slate-500">{active.length} orders in progress</span>}>
      {orders === null && <Loading />}
      {orders && !incoming.length && <Empty>No orders waiting. New app orders appear here within 10 seconds.</Empty>}
      <div className="grid grid-cols-[repeat(auto-fill,minmax(22rem,1fr))] gap-4">
        {incoming.map((o) => <OrderCard key={o.id} o={o} trxid={s.manifest?.mfs_mode === 'trxid'} mins={Math.floor((now - Date.parse(o.created_at)) / 60000)} />)}
      </div>
    </Page>
  );
}

function OrderCard({ o, trxid, mins }) {
  const [busy, run] = useRun();
  const p = o.payment;
  const mfs = ['bkash', 'nagad'].includes(o.payment_method);
  const [received, setReceived] = useState(p?.received_amount ?? o.total);
  const act = (name, args, ok) => run(() => window.desk.action(name, { orderId: o.id, ...args }), ok);

  return (
    <Card className="flex flex-col gap-3">
      <div className="flex items-start justify-between">
        <div>
          <div className="text-lg font-semibold">#{o.id} {o.label && <span className="text-slate-500">· {o.label}</span>}</div>
          <div className="text-xs text-slate-500">{label(o.mode)} · {mins} min ago</div>
        </div>
        <div className="text-right">
          <div className="text-lg font-semibold">{money(o.total)}</div>
          <Badge tone={mfs ? 'blue' : 'slate'}>{o.payment_method?.toUpperCase()}</Badge>
        </div>
      </div>
      <ul className="text-sm">{o.items.map((i, k) => <li key={k}>{i.qty} × {i.name}</li>)}</ul>

      {o.status === 'pending_payment' && <p className="text-sm text-slate-500">Waiting for the customer to pay.</p>}

      {o.status === 'pending_approval' && !mfs && (
        <div className="flex gap-2">
          <Btn disabled={busy} onClick={() => act('acceptCod', {}, `Order #${o.id} accepted; KOT sent`)}>Accept COD</Btn>
          <Btn tone="ghost" disabled={busy} confirm={`Reject order #${o.id}? The customer is told it was cancelled.`} onClick={() => act('cancelOrder', {}, `Order #${o.id} cancelled`)}>Reject</Btn>
        </div>
      )}

      {o.status === 'pending_approval' && mfs && trxid && p?.trx_id && (
        <div className="flex flex-col gap-2 rounded-md bg-sky-50 p-3 text-sm">
          <div className="grid grid-cols-2 gap-1">
            <span className="text-slate-500">TrxID</span><span className="font-mono font-semibold">{p.trx_id}</span>
            <span className="text-slate-500">Sender ends</span><span className="font-mono">…{p.sender_last4}</span>
            <span className="text-slate-500">Sent to SIM</span><span className="font-mono">{p.sim_number}</span>
          </div>
          {p.status === 'auto_matched' && <Badge tone="green">SMS on the SIM matched this TrxID</Badge>}
          <p className="text-xs text-slate-600">Check the SIM's SMS shows this TrxID and the exact amount before approving.</p>
          <div className="flex items-end gap-2">
            <Field label="Amount received" className="flex-1"><input type="number" step="0.01" value={received} onChange={(e) => setReceived(e.target.value)} /></Field>
            <Btn disabled={busy} onClick={() => act('approveTrxId', { receivedAmount: received }, `Payment approved; order #${o.id} sent to the kitchen`)}>Approve</Btn>
            <Btn tone="ghost" disabled={busy} confirm={`Reject order #${o.id}? The customer is told it was cancelled.`} onClick={() => act('cancelOrder', {}, `Order #${o.id} cancelled`)}>Reject</Btn>
          </div>
        </div>
      )}
      {o.status === 'pending_approval' && mfs && !p?.trx_id && <p className="text-sm text-slate-500">Waiting for the customer's TrxID.</p>}
    </Card>
  );
}
