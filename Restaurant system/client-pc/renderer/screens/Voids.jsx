import { useState } from 'react';
import { Badge, Btn, Card, Field, Page, Table, label, money, today, useRemote, useRun } from '../ui.jsx';

/** Ledger entries can't be edited or deleted: a void posts a mirror entry, approved by a second manager's PIN. */
export default function Voids() {
  const [range, setRange] = useState({ from: today(-6), to: today() });
  const [journal, reload] = useRemote('journal', range);
  const [pick, setPick] = useState(null);

  return (
    <Page title="Void reversals" actions={
      <>
        <input type="date" aria-label="From" value={range.from} onChange={(e) => setRange({ ...range, from: e.target.value })} />
        <input type="date" aria-label="To" value={range.to} onChange={(e) => setRange({ ...range, to: e.target.value })} />
      </>
    }>
      {journal.error && <Card className="text-sm text-red-700">{journal.error}</Card>}
      {pick && <VoidForm entry={pick} onDone={() => { setPick(null); reload(); }} />}
      <Table head={['#', 'Posted', 'Event', 'Amount', 'State', '']}>
        {(journal.data?.entries ?? []).map((e) => {
          const amount = e.lines.reduce((s, l) => s + Number(l.debit), 0);
          return (
            <tr key={e.id} className={pick?.id === e.id ? 'bg-amber-50' : ''}>
              <td className="px-3 py-2 font-mono">{e.id}</td><td className="px-3 py-2">{new Date(e.posted_at).toLocaleString()}</td>
              <td className="px-3 py-2">{label(e.event)}{e.void_reason && <div className="text-xs text-slate-500">“{e.void_reason}”</div>}</td>
              <td className="px-3 py-2">{money(amount)}</td>
              <td className="px-3 py-2">{e.reverses_entry_id ? <Badge tone="blue">Reverses #{e.reverses_entry_id}</Badge> : e.reversed ? <Badge tone="red">Voided</Badge> : <Badge tone="green">Posted</Badge>}</td>
              <td className="px-3 py-2">{!e.reverses_entry_id && !e.reversed && <Btn tone="ghost" onClick={() => setPick(e)}>Void…</Btn>}</td>
            </tr>
          );
        })}
      </Table>
    </Page>
  );
}

function VoidForm({ entry, onDone }) {
  const [reason, setReason] = useState('');
  const [pin, setPin] = useState('');
  const [busy, run] = useRun();
  const submit = async (e) => {
    e.preventDefault();
    if (await run(() => window.desk.action('reverse', { entryId: entry.id, pin, reason }), `Entry #${entry.id} reversed`)) onDone();
    setPin('');
  };
  return (
    <Card className="border-amber-400">
      <form onSubmit={submit} className="flex flex-col gap-3">
        <h2 className="font-semibold">Void entry #{entry.id}: {label(entry.event)}</h2>
        <table className="text-sm">
          <tbody>{entry.lines.map((l, i) => <tr key={i}><td className="pr-4">{label(l.account)}</td><td className="pr-4">{Number(l.debit) ? `Dr ${money(l.debit)}` : ''}</td><td>{Number(l.credit) ? `Cr ${money(l.credit)}` : ''}</td></tr>)}</tbody>
        </table>
        <p className="text-sm text-slate-600">A reversing entry with debits and credits swapped will be posted. A paid order is marked voided and its payment refunded.</p>
        <div className="grid grid-cols-[1fr_12rem_auto_auto] items-end gap-3">
          <Field label="Reason"><input required maxLength={255} value={reason} onChange={(e) => setReason(e.target.value)} /></Field>
          <Field label="Approving manager's PIN"><input type="password" inputMode="numeric" autoComplete="off" required minLength={4} maxLength={8} value={pin} onChange={(e) => setPin(e.target.value)} /></Field>
          <Btn type="submit" tone="danger" disabled={busy}>Post reversal</Btn>
          <Btn tone="ghost" onClick={onDone}>Cancel</Btn>
        </div>
        <p className="text-xs text-slate-500">The PIN must belong to a different manager than you.</p>
      </form>
    </Card>
  );
}
