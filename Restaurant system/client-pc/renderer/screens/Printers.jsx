import { useEffect, useState } from 'react';
import { Badge, Btn, Card, Field, Page, Table, useRun, useView } from '../ui.jsx';

/** Which thermal printer gets KOTs and bills on this PC. */
export default function Printers() {
  const [cfg, setCfg] = useState(null);
  const [jobs] = useView('printJobs');
  const [busy, run] = useRun();
  useEffect(() => { window.desk.printers.get().then(setCfg); }, []);
  if (!cfg) return null;

  return (
    <Page title="Printers">
      <Card>
        <form className="flex flex-col gap-3" onSubmit={(e) => { e.preventDefault(); run(() => window.desk.printers.set(cfg), 'Printers saved').then((r) => r && setCfg(r)); }}>
          <div className="grid grid-cols-3 gap-3">
            <Field label="Kitchen (KOT) printer"><input placeholder="lan:192.168.1.50" value={cfg.kot ?? ''} onChange={(e) => setCfg({ ...cfg, kot: e.target.value })} /></Field>
            <Field label="Bill printer (blank = kitchen printer)"><input placeholder="com:COM5" value={cfg.bill ?? ''} onChange={(e) => setCfg({ ...cfg, bill: e.target.value })} /></Field>
            <Field label="Paper">
              <select value={cfg.paper} onChange={(e) => setCfg({ ...cfg, paper: e.target.value })}><option value="mm80">80 mm</option><option value="mm58">58 mm</option></select>
            </Field>
          </div>
          <label className="flex items-center gap-2 text-sm">
            <input type="checkbox" checked={cfg.autoKot} onChange={(e) => setCfg({ ...cfg, autoKot: e.target.checked })} />
            This PC prints KOTs for accepted app orders (turn on for one PC only)
          </label>
          <p className="text-xs text-slate-500">
            Wi-Fi/LAN: <code>lan:IP</code> (port 9100). Bluetooth or USB-serial: pair it in Windows, then <code>com:COM5</code>. USB printer: share it in Windows, then <code>spool:ShareName</code>.
          </p>
          <div className="flex gap-2">
            <Btn type="submit" disabled={busy}>Save</Btn>
            <Btn tone="ghost" disabled={busy || !cfg.kot} onClick={() => run(() => window.desk.printers.test('kot'), 'Test page sent')}>Test kitchen printer</Btn>
            <Btn tone="ghost" disabled={busy || !(cfg.bill || cfg.kot)} onClick={() => run(() => window.desk.printers.test('bill'), 'Test page sent')}>Test bill printer</Btn>
          </div>
        </form>
      </Card>
      <h2 className="font-semibold">Recent slips</h2>
      <Table head={['Slip', 'Printer', 'State', '']}>
        {(jobs ?? []).map((j) => (
          <tr key={j.id}>
            <td className="px-3 py-2">{j.kind.toUpperCase()} {j.ref}</td><td className="px-3 py-2 font-mono">{j.printer}</td>
            <td className="px-3 py-2">{j.kot_printed ? <Badge tone="green">Printed</Badge> : <Badge tone="amber">{j.last_error ?? 'Waiting'}</Badge>}</td>
            <td className="px-3 py-2"><Btn tone="ghost" onClick={() => run(() => window.desk.printers.reprint({ kind: j.kind, ref: j.ref }))}>Reprint</Btn></td>
          </tr>
        ))}
      </Table>
    </Page>
  );
}
