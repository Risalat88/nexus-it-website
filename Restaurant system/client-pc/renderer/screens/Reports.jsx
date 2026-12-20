import { useState } from 'react';
import { Badge, Card, Page, Table, label, money, today, useRemote } from '../ui.jsx';

/** Owner-only profit and loss from the double-entry ledger, by brand cost center. */
export default function Reports() {
  const [range, setRange] = useState({ from: today().slice(0, 8) + '01', to: today() });
  const [pnl] = useRemote('pnl', range);
  const d = pnl.data;
  const tile = (name, v, tone) => (
    <Card><div className="text-sm text-slate-500">{name}</div><div className={`display num text-3xl font-extrabold ${tone}`}>{money(v)}</div></Card>
  );

  return (
    <Page title="P&L and brand cost centers" actions={
      <>
        {d && (d.chain_ok ? <Badge tone="green">Ledger hash chain verified</Badge> : <Badge tone="red">Ledger chain broken: tell the developer</Badge>)}
        <input type="date" aria-label="From" value={range.from} onChange={(e) => setRange({ ...range, from: e.target.value })} />
        <input type="date" aria-label="To" value={range.to} onChange={(e) => setRange({ ...range, to: e.target.value })} />
      </>
    }>
      {pnl.loading && !d && <p className="text-sm text-slate-500">Loading the ledger…</p>}
      {pnl.error && <Card className="text-sm text-red-700">{pnl.error}</Card>}
      {d && (
        <>
          <div className="grid grid-cols-3 gap-4">
            {tile('Income', d.totals.income)}{tile('Expenses', d.totals.expense)}{tile('Net profit', d.totals.net, d.totals.net < 0 ? 'text-red-700' : 'text-emerald-800')}
          </div>
          <h2 className="font-semibold">By brand</h2>
          <Table head={['Brand', 'Income', 'Expenses', 'Net']}>
            {d.by_brand.map((b) => (
              <tr key={b.brand_id ?? 0}><td className="px-3 py-2">{b.name}</td><td className="px-3 py-2">{money(b.income)}</td><td className="px-3 py-2">{money(b.expense)}</td>
                <td className={`px-3 py-2 font-semibold ${b.net < 0 ? 'text-red-700' : ''}`}>{money(b.net)}</td></tr>
            ))}
          </Table>
          <h2 className="font-semibold">Accounts</h2>
          <Table head={['Account', 'Type', 'Brand', 'Amount']}>
            {d.accounts.map((a, i) => (
              <tr key={i}><td className="px-3 py-2">{a.name}</td><td className="px-3 py-2">{label(a.type)}</td>
                <td className="px-3 py-2">{d.by_brand.find((b) => b.brand_id === a.brand_id)?.name ?? 'Shared'}</td><td className="px-3 py-2">{money(a.amount)}</td></tr>
            ))}
          </Table>
        </>
      )}
    </Page>
  );
}
