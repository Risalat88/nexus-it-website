import { useState } from 'react';
import { Btn, Card, Page, toast } from '../ui.jsx';

const DATASETS = [
  ['orders', 'Orders', 'Every order with items, payment and status'],
  ['customers', 'Customers', 'Customer list with order counts'],
  ['menu_bom', 'Menu & recipes', 'Dishes, prices and their bill of materials'],
  ['ledger', 'Ledger', 'Double-entry journal lines, hash chain included'],
];

/** Your data, always: CSV/PDF exports keep working when the licence is in grace or read-only lockout. */
export default function Exports() {
  const [busy, setBusy] = useState(null);
  const save = async (dataset, format) => {
    setBusy(`${dataset}.${format}`);
    try {
      const name = await window.desk.exportData(dataset, format);
      if (name) toast(`Saved ${name}`);
    } catch (e) {
      toast(e.message, 'bad');
    } finally {
      setBusy(null);
    }
  };
  return (
    <Page title="Data export">
      <p className="text-sm text-slate-500">Always available, even while online ordering is paused.</p>
      <div className="grid grid-cols-2 gap-4">
        {DATASETS.map(([id, name, hint]) => (
          <Card key={id} className="flex items-center gap-4">
            <div className="flex-1"><div className="font-semibold">{name}</div><div className="text-sm text-slate-500">{hint}</div></div>
            {['csv', 'pdf'].map((f) => (
              <Btn key={f} disabled={busy !== null} onClick={() => save(id, f)}>{busy === `${id}.${f}` ? 'Saving…' : f.toUpperCase()}</Btn>
            ))}
          </Card>
        ))}
      </div>
    </Page>
  );
}
