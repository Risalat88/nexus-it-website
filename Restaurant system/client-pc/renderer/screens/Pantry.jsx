import { useState } from 'react';
import { Badge, Btn, Card, Field, Page, Table, money, useRemote, useRun, useView } from '../ui.jsx';

const blank = { raw_ingredient_id: '', qty: '', unit_cost: '' };

/** Log a supplier delivery (posts stock and the ledger entry), then see how many portions the pantry now covers. */
export default function Pantry() {
  const [ingredients] = useView('ingredients');
  const [sims] = useView('sims');
  const [cap, reloadCap] = useRemote('capacity', {});
  const [f, setF] = useState({ paid_via: 'supplier_payable', mfs_personal_sim_id: '', supplier_name: '', invoice_no: '' });
  const [lines, setLines] = useState([blank]);
  const [busy, run] = useRun();
  const total = lines.reduce((s, l) => s + Number(l.qty || 0) * Number(l.unit_cost || 0), 0);
  const setLine = (i, k, v) => setLines(lines.map((l, j) => (j === i ? { ...l, [k]: v } : l)));

  const submit = async (e) => {
    e.preventDefault();
    const body = { ...f, mfs_personal_sim_id: f.paid_via === 'mfs_sim' ? Number(f.mfs_personal_sim_id) : null,
      lines: lines.filter((l) => l.raw_ingredient_id).map((l) => ({ raw_ingredient_id: Number(l.raw_ingredient_id), qty: Number(l.qty), unit_cost: Number(l.unit_cost) })) };
    if (await run(() => window.desk.action('restock', body), `Restock of ${money(total)} posted`)) {
      setLines([blank]);
      setF({ ...f, supplier_name: '', invoice_no: '' });
      reloadCap();
    }
  };

  return (
    <Page title="Pantry restock & BOM estimator">
      <div className="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)] gap-4">
        <Card>
          <form onSubmit={submit} className="flex flex-col gap-3">
            <h2 className="font-semibold">Supplier delivery</h2>
            <div className="grid grid-cols-2 gap-3">
              <Field label="Supplier"><input value={f.supplier_name} onChange={(e) => setF({ ...f, supplier_name: e.target.value })} /></Field>
              <Field label="Invoice no."><input value={f.invoice_no} onChange={(e) => setF({ ...f, invoice_no: e.target.value })} /></Field>
              <Field label="Paid with">
                <select value={f.paid_via} onChange={(e) => setF({ ...f, paid_via: e.target.value })}>
                  <option value="supplier_payable">On credit (pay supplier later)</option><option value="cash">Cash</option>
                  {(sims ?? []).length > 0 && <option value="mfs_sim">bKash/Nagad SIM</option>}
                </select>
              </Field>
              {f.paid_via === 'mfs_sim' && (
                <Field label="SIM">
                  <select required value={f.mfs_personal_sim_id} onChange={(e) => setF({ ...f, mfs_personal_sim_id: e.target.value })}>
                    <option value="">Choose…</option>{sims.map((s) => <option key={s.id} value={s.id}>{s.provider} {s.number}</option>)}
                  </select>
                </Field>
              )}
            </div>
            {lines.map((l, i) => (
              <div key={i} className="grid grid-cols-[1fr_6rem_7rem_auto] items-end gap-2">
                <Field label={i === 0 ? 'Ingredient' : ''}>
                  <select required={i === 0} value={l.raw_ingredient_id} onChange={(e) => setLine(i, 'raw_ingredient_id', e.target.value)}>
                    <option value="">Choose…</option>{(ingredients ?? []).map((g) => <option key={g.id} value={g.id}>{g.name} ({g.unit})</option>)}
                  </select>
                </Field>
                <Field label={i === 0 ? 'Qty' : ''}><input type="number" step="0.001" min="0.001" required={!!l.raw_ingredient_id} value={l.qty} onChange={(e) => setLine(i, 'qty', e.target.value)} /></Field>
                <Field label={i === 0 ? 'Unit cost ৳' : ''}><input type="number" step="0.01" min="0" required={!!l.raw_ingredient_id} value={l.unit_cost} onChange={(e) => setLine(i, 'unit_cost', e.target.value)} /></Field>
                <Btn tone="ghost" aria-label="Remove line" disabled={lines.length === 1} onClick={() => setLines(lines.filter((_, j) => j !== i))}>×</Btn>
              </div>
            ))}
            <div className="flex items-center justify-between">
              <Btn tone="ghost" onClick={() => setLines([...lines, blank])}>Add line</Btn>
              <span className="font-semibold">Total {money(total)}</span>
            </div>
            <Btn type="submit" disabled={busy || total <= 0}>Post restock</Btn>
          </form>
        </Card>

        <Card className="flex flex-col gap-3">
          <div className="flex items-center justify-between"><h2 className="font-semibold">Stock on hand</h2><span className="text-xs text-slate-500">Low-stock levels edit offline and merge</span></div>
          <Table head={['Ingredient', 'On hand', 'Alarm at', '']}>
            {(ingredients ?? []).map((g) => <StockRow key={g.id} g={g} />)}
          </Table>
        </Card>
      </div>

      <Card className="flex flex-col gap-3">
        <div className="flex items-center justify-between">
          <h2 className="font-semibold">BOM auto-estimator: portions the pantry covers today</h2>
          <Btn tone="ghost" onClick={reloadCap}>Recalculate</Btn>
        </div>
        {cap.error && <p className="text-sm text-red-700">{cap.error} (needs the server)</p>}
        <Table head={['Dish', 'Max portions', 'Bottleneck', 'Meal plans reserved', 'Suggested for walk-in/app']}>
          {(cap.data?.items ?? []).map((i) => (
            <tr key={i.menu_item_id}>
              <td className="px-3 py-2">{i.name}</td><td className="px-3 py-2">{i.max_portions ?? '–'}</td>
              <td className="px-3 py-2">{i.bottleneck?.name ?? '–'}</td><td className="px-3 py-2">{i.subscription_reserved_qty}</td>
              <td className="px-3 py-2 font-semibold">{i.suggested_on_demand_qty ?? '–'}</td>
            </tr>
          ))}
        </Table>
      </Card>
    </Page>
  );
}

function StockRow({ g }) {
  const [v, setV] = useState(g.low_stock_threshold);
  const [busy, run] = useRun();
  const low = Number(g.current_qty) <= Number(g.low_stock_threshold);
  return (
    <tr>
      <td className="px-3 py-2">{g.name}</td>
      <td className="px-3 py-2">{Number(g.current_qty)} {g.unit} {Number(g.current_qty) <= 0 ? <Badge tone="red">Out</Badge> : low && <Badge tone="amber">Low</Badge>}</td>
      <td className="px-3 py-2"><input aria-label={`Alarm level for ${g.name}`} type="number" step="0.001" min="0" value={v} onChange={(e) => setV(e.target.value)} className="w-24" /></td>
      <td className="px-3 py-2">
        {g._pending ? <Badge tone="blue">Syncing</Badge> : Number(v) !== Number(g.low_stock_threshold) && (
          <Btn tone="ghost" disabled={busy} onClick={() => run(() => window.desk.edit('raw_ingredients', g.id, { low_stock_threshold: Number(v) }))}>Save</Btn>
        )}
      </td>
    </tr>
  );
}
