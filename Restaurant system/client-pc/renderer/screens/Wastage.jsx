import { useState } from 'react';
import { Btn, Card, Field, Page, Table, money, toast, useRun, useView } from '../ui.jsx';

const REASONS = ['Spoiled', 'Burnt / cooking error', 'Dropped', 'Expired', 'Returned by customer'];

/** Stock thrown away; each entry posts a wastage expense to the ledger at average cost. */
export default function Wastage() {
  const [ingredients] = useView('ingredients');
  const [logs] = useView('wastage');
  const [f, setF] = useState({ raw_ingredient_id: '', qty: '', reason: REASONS[0], note: '' });
  const [busy, run] = useRun();
  const unit = (ingredients ?? []).find((g) => g.id === Number(f.raw_ingredient_id))?.unit;

  const submit = async (e) => {
    e.preventDefault();
    const reason = f.note.trim() ? `${f.reason}: ${f.note.trim()}` : f.reason;
    const r = await run(() => window.desk.action('wastage', { raw_ingredient_id: f.raw_ingredient_id, qty: f.qty, reason }));
    if (r) {
      setF({ ...f, qty: '', note: '' });
      toast(`Wastage logged: ${money(r.cost)} at cost`);
    }
  };

  return (
    <Page title="Wastage log">
      <Card>
        <form onSubmit={submit} className="grid grid-cols-[1fr_8rem_1fr_1fr_auto] items-end gap-3">
          <Field label="Ingredient">
            <select required value={f.raw_ingredient_id} onChange={(e) => setF({ ...f, raw_ingredient_id: e.target.value })}>
              <option value="">Choose…</option>{(ingredients ?? []).map((g) => <option key={g.id} value={g.id}>{g.name}</option>)}
            </select>
          </Field>
          <Field label={`Qty${unit ? ` (${unit})` : ''}`}><input type="number" step="0.001" min="0.001" required value={f.qty} onChange={(e) => setF({ ...f, qty: e.target.value })} /></Field>
          <Field label="Reason"><select value={f.reason} onChange={(e) => setF({ ...f, reason: e.target.value })}>{REASONS.map((r) => <option key={r}>{r}</option>)}</select></Field>
          <Field label="Note"><input maxLength={150} value={f.note} onChange={(e) => setF({ ...f, note: e.target.value })} /></Field>
          <Btn type="submit" disabled={busy}>Log</Btn>
        </form>
      </Card>
      <Table head={['When', 'Ingredient', 'Qty', 'Cost', 'Reason']}>
        {(logs ?? []).map((l) => (
          <tr key={l.id}>
            <td className="px-3 py-2">{new Date(l.logged_at).toLocaleString()}</td><td className="px-3 py-2">{l.ingredient}</td>
            <td className="px-3 py-2">{Number(l.qty)} {l.unit}</td><td className="px-3 py-2">{money(l.cost)}</td><td className="px-3 py-2">{l.reason}</td>
          </tr>
        ))}
      </Table>
    </Page>
  );
}
