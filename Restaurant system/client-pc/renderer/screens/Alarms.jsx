import { Badge, Btn, Card, Empty, Page, Table, label, useRun, useView } from '../ui.jsx';

/** Stock alarms (amber low, red out), plus this PC's own trouble: uploads the server refused, setting clashes, stuck slips. */
export default function Alarms({ s }) {
  const [alarms] = useView('alarms');
  const [outbox] = useView('outbox');
  const [conflicts] = useView('conflicts');
  const [jobs] = useView('printJobs');
  const [busy, run] = useRun();
  const open = (alarms ?? []).filter((a) => a.status !== 'resolved').sort((a, b) => (a.tier === b.tier ? 0 : a.tier === 'red' ? -1 : 1));
  const failed = (outbox ?? []).filter((o) => o.status === 'failed');
  const stuck = (jobs ?? []).filter((j) => !j.kot_printed && j.last_error);
  const canAck = s.user.role !== 'cashier';

  return (
    <Page title="Alarms">
      {!open.length && !failed.length && !stuck.length && <Empty>All clear.</Empty>}
      {open.map((a) => (
        <Card key={a.id} className={`flex items-center gap-4 border-l-8 ${a.tier === 'red' ? 'border-l-red-600' : 'border-l-amber-500'}`}>
          <Badge tone={a.tier === 'red' ? 'red' : 'amber'}>{a.tier === 'red' ? 'RED' : 'AMBER'}</Badge>
          <div className="flex-1">
            <div className="font-semibold">{a.ingredient ? `${a.ingredient}: ${Number(a.current_qty)} ${a.unit} left` : `${a.dish}: today's quota is sold out`}</div>
            <div className="text-xs text-slate-500">Since {new Date(a.triggered_at).toLocaleString()} · {a.status}</div>
          </div>
          {canAck && a.status === 'open' && <Btn tone="ghost" disabled={busy} onClick={() => run(() => window.desk.action('ackAlarm', { alarmId: a.id }), 'Acknowledged')}>Acknowledge</Btn>}
        </Card>
      ))}

      {failed.length > 0 && (
        <>
          <h2 className="font-semibold text-red-800">Uploads the server refused</h2>
          <Table head={['What', 'Why', '']}>
            {failed.map((f) => (
              <tr key={f.id}>
                <td className="px-3 py-2">{label(f.action)} · {new Date(f.created_at).toLocaleTimeString()}</td>
                <td className="px-3 py-2 text-red-700">{f.last_error}</td>
                <td className="flex gap-2 px-3 py-2">
                  <Btn tone="ghost" onClick={() => run(() => window.desk.outbox.retry(f.id))}>Retry</Btn>
                  <Btn tone="ghost" onClick={() => run(() => window.desk.outbox.discard(f.id), 'Discarded')}>Discard</Btn>
                </td>
              </tr>
            ))}
          </Table>
        </>
      )}

      {stuck.length > 0 && (
        <>
          <h2 className="font-semibold text-red-800">Slips waiting for a printer (retrying)</h2>
          <Table head={['Slip', 'Printer', 'Problem', 'Tries', '']}>
            {stuck.map((j) => (
              <tr key={j.id}>
                <td className="px-3 py-2">{j.kind.toUpperCase()} {j.ref}</td><td className="px-3 py-2 font-mono">{j.printer}</td>
                <td className="px-3 py-2 text-red-700">{j.last_error}</td><td className="px-3 py-2">{j.attempts}</td>
                <td className="px-3 py-2"><Btn tone="ghost" onClick={() => run(() => window.desk.printers.reprint({ kind: j.kind, ref: j.ref }))}>Retry now</Btn></td>
              </tr>
            ))}
          </Table>
        </>
      )}

      {(conflicts ?? []).length > 0 && (
        <>
          <h2 className="font-semibold">Setting clashes (the server's value was kept)</h2>
          <Table head={['When', 'Setting', 'This PC', 'Kept']}>
            {conflicts.map((c) => (
              <tr key={c.id}>
                <td className="px-3 py-2">{new Date(c.at).toLocaleString()}</td><td className="px-3 py-2">{label(c.tbl)} #{c.row_id} · {label(c.field)}</td>
                <td className="px-3 py-2">{c.mine}</td><td className="px-3 py-2">{c.theirs}</td>
              </tr>
            ))}
          </Table>
        </>
      )}
    </Page>
  );
}
