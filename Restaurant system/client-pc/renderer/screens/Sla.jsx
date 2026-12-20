import { useState } from 'react';
import { Badge, Btn, Page, Table, useRun, useView } from '../ui.jsx';

const FIELDS = [
  ['sla_minutes', 'Road SLA (min)', 1],
  ['peak_buffer_min', 'Peak buffer (min)', 1],
  ['base_fee', 'Rider base ৳', 0.01],
  ['on_time_bonus', 'On-time bonus ৳', 0.01],
  ['late_base_fee', 'Late fee ৳', 0.01],
];

/** Delivery-zone timings and rider fees. Saved on this PC first; each field merges with edits made elsewhere. */
export default function Sla() {
  const [zones] = useView('zones');
  return (
    <Page title="SLA config">
      <Table head={['Zone', ...FIELDS.map((f) => f[1]), 'Active', '']}>
        {(zones ?? []).map((z) => <ZoneRow key={`${z.id}:${z.updated_at}:${z._pending}`} z={z} />)}
      </Table>
      <p className="text-sm text-slate-500">If another device changed the same setting first, its value is kept and the clash is listed under Alarms.</p>
    </Page>
  );
}

function ZoneRow({ z }) {
  const [v, setV] = useState(z);
  const [busy, run] = useRun();
  const changed = Object.fromEntries([...FIELDS.map((f) => f[0]), 'is_active'].filter((k) => String(Number(v[k])) !== String(Number(z[k]))).map((k) => [k, k === 'is_active' ? Boolean(v[k]) : Number(v[k])]));
  return (
    <tr>
      <td className="px-3 py-2 font-medium">{z.name}<div className="text-xs text-slate-500">{Number(z.radius_km)} km</div></td>
      {FIELDS.map(([k, name, step]) => (
        <td key={k} className="px-3 py-2"><input aria-label={`${name} for ${z.name}`} type="number" min="0" step={step} value={v[k]} onChange={(e) => setV({ ...v, [k]: e.target.value })} className="w-24" /></td>
      ))}
      <td className="px-3 py-2"><input type="checkbox" aria-label={`${z.name} active`} checked={Boolean(Number(v.is_active))} onChange={(e) => setV({ ...v, is_active: e.target.checked ? 1 : 0 })} /></td>
      <td className="px-3 py-2">
        {z._pending ? <Badge tone="blue">Syncing</Badge> : Object.keys(changed).length > 0 && <Btn disabled={busy} onClick={() => run(() => window.desk.edit('delivery_zones', z.id, changed))}>Save</Btn>}
      </td>
    </tr>
  );
}
