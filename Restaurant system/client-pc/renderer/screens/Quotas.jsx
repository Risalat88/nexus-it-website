import { useEffect, useState } from 'react';
import { Btn, Card, Page, Table, today, useRemote, useRun, useView } from '../ui.jsx';

/** One-tap publish of today's or tomorrow's walk-in/app portions, starting from the BOM estimate. */
export default function Quotas() {
  const [date, setDate] = useState(today());
  const [cap, reload] = useRemote('capacity', { date });
  const [quotas] = useView('quotas');
  const [qty, setQty] = useState({});
  const [busy, run] = useRun();
  const current = new Map((quotas ?? []).map((q) => [q.menu_item_id, q]));
  const items = cap.data?.items ?? [];
  useEffect(() => { setQty({}); }, [date]);
  const value = (i) => qty[i.menu_item_id] ?? (date === today() && current.has(i.menu_item_id) ? current.get(i.menu_item_id).on_demand_qty : i.suggested_on_demand_qty ?? 0);

  const publish = () => run(() => window.desk.action('publishQuotas', { date, items: items.map((i) => ({ menu_item_id: i.menu_item_id, on_demand_qty: Number(value(i)) })) }), `Menu published for ${date}`);

  return (
    <Page title="Daily quotas" actions={
      <>
        <select aria-label="Day" value={date} onChange={(e) => setDate(e.target.value)}><option value={today()}>Today</option><option value={today(1)}>Tomorrow</option></select>
        <Btn tone="ghost" onClick={() => setQty(Object.fromEntries(items.map((i) => [i.menu_item_id, i.suggested_on_demand_qty ?? 0])))}>Use all suggestions</Btn>
        <Btn disabled={busy || !items.length} onClick={publish}>Publish</Btn>
      </>
    }>
      {cap.error && <Card className="text-sm text-red-700">{cap.error}. Quotas need the server to publish. <Btn tone="ghost" onClick={reload}>Retry</Btn></Card>}
      <Table head={['Dish', 'Meal plans reserved', date === today() ? 'Left now (walk-in/app)' : '', 'Suggested', 'Walk-in/app portions']}>
        {items.map((i) => {
          const q = current.get(i.menu_item_id);
          return (
            <tr key={i.menu_item_id}>
              <td className="px-3 py-2">{i.name}{i.bottleneck && <div className="text-xs text-slate-500">limited by {i.bottleneck.name}</div>}</td>
              <td className="px-3 py-2">{i.subscription_reserved_qty}</td>
              <td className="px-3 py-2">{date === today() ? (q ? q.on_demand_qty : 'not on menu') : ''}</td>
              <td className="px-3 py-2">{i.suggested_on_demand_qty ?? '–'}</td>
              <td className="px-3 py-2">
                <input aria-label={`Portions of ${i.name}`} type="number" min="0" value={value(i)} onChange={(e) => setQty({ ...qty, [i.menu_item_id]: e.target.value })}
                  className={`w-24 ${Number(value(i)) > (i.max_portions ?? Infinity) ? 'border-red-600' : ''}`} />
                {Number(value(i)) > (i.max_portions ?? Infinity) && <span className="ml-2 text-xs text-red-700">over stock ({i.max_portions})</span>}
              </td>
            </tr>
          );
        })}
      </Table>
    </Page>
  );
}
