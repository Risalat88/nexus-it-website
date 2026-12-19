import { useEffect, useState } from 'react';
import { Badge, Btn, Card, Empty, Field, Page, money, toast, useRun, useView } from '../ui.jsx';

/** Dine-in tables, held on this PC: order rounds print KOTs at once and upload when online; bills split equally or by item. */
export default function Pos() {
  const [tabs, reloadTabs] = useView('tabs');
  const [menu] = useView('menu');
  const [quotas] = useView('quotas');
  const [brands] = useView('brands');
  const [current, setCurrent] = useState(null);
  const [newTable, setNewTable] = useState('');
  const [busy, run] = useRun();
  const tab = (tabs ?? []).find((t) => t.id === current) ?? null;

  const left = new Map((quotas ?? []).map((q) => [q.menu_item_id, q.on_demand_qty]));
  // shortcut: combos are left off the counter until it has an option picker (the server needs the picks).
  const dishes = (menu ?? []).filter((m) => m.is_active && !m.is_combo && left.has(m.id));
  const open = async (table) => {
    const t = await run(() => window.desk.pos.open(table));
    if (t) { setCurrent(t.id); setNewTable(''); reloadTabs(); }
  };
  const setLines = (lines) => run(() => window.desk.pos.lines(tab.id, lines)).then(reloadTabs);
  const add = (m) => {
    const inCart = tab.lines.find((l) => l.menu_item_id === m.id);
    if ((inCart?.qty ?? 0) >= left.get(m.id)) return toast(`Only ${left.get(m.id)} ${m.name} left today`, 'warn');
    setLines(inCart ? tab.lines.map((l) => (l === inCart ? { ...l, qty: l.qty + 1 } : l)) : [...tab.lines, { menu_item_id: m.id, name: m.name, price: Number(m.price), qty: 1 }]);
  };

  return (
    <Page title="Tables & POS">
      <div className="grid min-h-0 flex-1 grid-cols-[12rem_1fr_24rem] gap-4">
        <div className="flex flex-col gap-2">
          <form className="flex gap-2" onSubmit={(e) => { e.preventDefault(); open(newTable); }}>
            <input aria-label="Table" placeholder="Table no." value={newTable} onChange={(e) => setNewTable(e.target.value)} className="w-full" />
            <Btn type="submit" disabled={!newTable.trim()}>Open</Btn>
          </form>
          {(tabs ?? []).map((t) => (
            <button key={t.id} type="button" onClick={() => setCurrent(t.id)}
              className={`rounded-md border-2 px-3 py-3 text-left font-semibold ${t.id === current ? 'border-emerald-700 bg-emerald-50' : 'border-slate-200 bg-white'}`}>
              Table {t.table_label}
              <div className="text-xs font-normal text-slate-500">{t.fired.length} round(s){t.lines.length ? ' · unsent items' : ''}</div>
            </button>
          ))}
        </div>

        <div className="overflow-auto">
          {!tab ? <Empty>Open or pick a table to take an order.</Empty> : (brands ?? []).map((b) => {
            const list = dishes.filter((d) => d.virtual_brand_id === b.id);
            return list.length > 0 && (
              <div key={b.id} className="mb-4">
                <h2 className="mb-2 text-sm font-semibold uppercase text-slate-500">{b.name}</h2>
                <div className="grid grid-cols-[repeat(auto-fill,minmax(10rem,1fr))] gap-2">
                  {list.map((m) => {
                    const n = left.get(m.id);
                    const out = m.is_sold_out || n <= 0;
                    return (
                      <button key={m.id} type="button" disabled={out || busy} onClick={() => add(m)}
                        className="flex h-24 flex-col justify-between rounded-md border border-slate-200 bg-white p-3 text-left hover:border-emerald-600 disabled:cursor-not-allowed disabled:bg-slate-100 disabled:text-slate-400">
                        <span className="font-medium leading-tight">{m.name}</span>
                        <span className="flex items-center justify-between text-sm">{money(m.price)}{out ? <Badge tone="red">Sold out</Badge> : n <= 5 && <Badge tone="amber">{n} left</Badge>}</span>
                      </button>
                    );
                  })}
                </div>
              </div>
            );
          })}
        </div>

        {tab ? <TabPanel key={tab.id} tab={tab} busy={busy} run={run} setLines={setLines} onClosed={() => { setCurrent(null); reloadTabs(); }} /> : <div />}
      </div>
    </Page>
  );
}

function TabPanel({ tab, busy, run, setLines, onClosed }) {
  const [bill, reloadBill] = useView('bill', { tabId: tab.id });
  const [mode, setMode] = useState('equal');
  const [guests, setGuests] = useState(1);
  const [assign, setAssign] = useState([]);
  useEffect(() => { reloadBill(); }, [tab.fired.length]); // eslint-disable-line react-hooks/exhaustive-deps
  const qty = (line, d) => setLines(tab.lines.flatMap((l) => (l !== line ? [l] : l.qty + d > 0 ? [{ ...l, qty: l.qty + d }] : [])));
  const unsent = tab.lines.reduce((s, l) => s + l.price * l.qty, 0);
  const lines = bill?.lines ?? [];

  return (
    <Card className="flex min-h-0 flex-col gap-3 overflow-auto">
      <h2 className="text-lg font-semibold">Table {tab.table_label}</h2>
      {tab.lines.length > 0 && (
        <div className="rounded-md bg-amber-50 p-3">
          <div className="mb-1 text-xs font-semibold uppercase text-amber-900">Not sent yet</div>
          {tab.lines.map((l) => (
            <div key={l.menu_item_id} className="flex items-center gap-2 py-1 text-sm">
              <Btn tone="ghost" className="!px-2 !py-0.5" aria-label={`One less ${l.name}`} onClick={() => qty(l, -1)}>−</Btn>
              <span className="w-6 text-center">{l.qty}</span>
              <Btn tone="ghost" className="!px-2 !py-0.5" aria-label={`One more ${l.name}`} onClick={() => qty(l, 1)}>+</Btn>
              <span className="flex-1">{l.name}</span><span>{money(l.price * l.qty)}</span>
            </div>
          ))}
          <Btn className="mt-2 w-full" disabled={busy} onClick={() => run(() => window.desk.pos.fire(tab.id), 'Sent to the kitchen')}>Send to kitchen · {money(unsent)}</Btn>
        </div>
      )}

      {lines.length > 0 && (
        <>
          <div className="text-xs font-semibold uppercase text-slate-500">Served</div>
          {lines.map((l, i) => (
            <div key={i} className="flex items-center gap-2 text-sm">
              {mode === 'items' && (
                <select aria-label={`Guest for ${l.name}`} value={assign[i] ?? 1} onChange={(e) => setAssign(Object.assign([...assign], { [i]: Number(e.target.value) }))} className="!py-0.5">
                  {Array.from({ length: Math.max(2, ...assign.map(Number)) + 1 }, (_, g) => <option key={g} value={g + 1}>G{g + 1}</option>)}
                </select>
              )}
              <span className="flex-1">{l.qty} × {l.name}</span><span>{money(l.amount)}</span>
            </div>
          ))}
          <div className="flex justify-between border-t pt-2 text-lg font-semibold"><span>Total (with VAT)</span><span>{money(bill.total)}</span></div>
          <div className="flex items-end gap-2">
            <Field label="Split">
              <select value={mode} onChange={(e) => setMode(e.target.value)}><option value="equal">Equally</option><option value="items">By item</option></select>
            </Field>
            {mode === 'equal' && <Field label="Guests"><input type="number" min="1" max="20" value={guests} onChange={(e) => setGuests(Number(e.target.value) || 1)} className="w-20" /></Field>}
          </div>
          <Btn disabled={busy || tab.lines.length > 0} onClick={() => run(() => window.desk.pos.settle(tab.id, { mode, guests, assign: lines.map((_, i) => assign[i] ?? 1) }), 'Bills printed; cash recorded').then((r) => r && onClosed())}>
            Print bill{mode === 'equal' && guests > 1 ? 's' : ''} & take cash
          </Btn>
          {tab.lines.length > 0 && <p className="text-xs text-slate-500">Send or remove unsent items before billing.</p>}
        </>
      )}
      {!lines.length && !tab.lines.length && <Empty>Tap dishes to add them.</Empty>}
    </Card>
  );
}
