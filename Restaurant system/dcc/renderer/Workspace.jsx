import { useCallback, useEffect, useState } from 'react';
import Topology, { graph } from './Topology.jsx';
import { BADGE, Btn, Card, Dot, Field, LEVEL, ago, toast, useTick } from './ui.jsx';

const LIVE_MS = 15_000;
const HEADER = { green: 'bg-emerald-700', amber: 'bg-amber-500 text-zinc-950', red: 'bg-red-700' };

/** Colour-coded confirmation naming the client and domain. Red actions and every licence change need both typed back. */
function ConfirmModal({ profile, title, tone, detail, mustType, onRun, onClose }) {
  const [typed, setTyped] = useState({ name: '', host: '' });
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState(null);
  const ok = !mustType || (typed.name === profile.display_name && typed.host.trim() === profile.host);
  const run = async () => {
    setBusy(true);
    try {
      setResult(await onRun({ name: profile.display_name, host: profile.host }));
    } catch (e) {
      setResult({ ok: false, output: e.message });
    } finally {
      setBusy(false);
    }
  };
  useEffect(() => {
    const esc = (e) => e.key === 'Escape' && !busy && onClose();
    window.addEventListener('keydown', esc);
    return () => window.removeEventListener('keydown', esc);
  }, [busy, onClose]);
  return (
    <div className="fixed inset-0 z-40 flex items-center justify-center bg-black/70 p-6" role="dialog" aria-modal="true" aria-labelledby="confirm-title">
      <div className="w-full max-w-lg overflow-hidden rounded-lg border border-zinc-700 bg-zinc-900">
        <div className={`px-5 py-3 ${HEADER[tone]}`}><h2 id="confirm-title" className="font-semibold">{title}</h2></div>
        <div className="space-y-3 p-5 text-sm">
          <p>This runs on the live hosting of:</p>
          <div className="rounded-md border border-zinc-700 bg-zinc-950 p-3">
            <div className="text-base font-semibold">{profile.display_name}</div>
            <div className="font-mono text-zinc-300">{profile.host}</div>
          </div>
          <p className="text-zinc-400">{detail}</p>
          {mustType && !result && (
            <div className="grid grid-cols-2 gap-3">
              <Field label="Type the client name"><input value={typed.name} onChange={(e) => setTyped({ ...typed, name: e.target.value })} autoFocus /></Field>
              <Field label="Type the domain"><input value={typed.host} onChange={(e) => setTyped({ ...typed, host: e.target.value })} className="font-mono" /></Field>
            </div>
          )}
          {result && (
            <div>
              <p className={result.ok === false ? 'text-red-400' : 'text-emerald-400'}>{result.ok === false ? 'Failed.' : 'Done.'}</p>
              <pre className="mt-2 max-h-64 overflow-auto whitespace-pre-wrap rounded bg-zinc-950 p-3 text-xs">{result.output ?? `Now ${result.plan_tier}, ${result.status}, paid until ${result.paid_until ?? 'n/a'}`}</pre>
            </div>
          )}
        </div>
        <div className="flex justify-end gap-2 border-t border-zinc-800 px-5 py-3">
          <Btn tone="ghost" onClick={onClose} disabled={busy}>{result ? 'Close' : 'Cancel'}</Btn>
          {!result && <Btn tone={tone} onClick={run} disabled={busy || !ok}>{busy ? 'Running…' : `Run on ${profile.display_name}`}</Btn>}
        </div>
      </div>
    </div>
  );
}

const LICENSE_TONE = { Active: 'text-emerald-400', 'Due Soon': 'text-amber-300', Grace: 'text-amber-300', 'Read-Only Locked': 'text-red-400', Unknown: 'text-zinc-500' };

/** Plan tier, paid-until and grace / read-only lock. Locking pauses new online orders only; exports and accounting stay open. */
function LicensePanel({ profile, info, stale, onAsk }) {
  const l = profile.health?.license;
  const badge = profile.license;
  const [tier, setTier] = useState(l?.plan_tier ?? profile.plan_tier);
  const months = profile.billing_cycle === 'annual' ? 12 : 1;
  const ask = (title, tone, detail, change) => onAsk({ title, tone, detail, mustType: true, run: (c) => window.dcc.license.set(profile.profile_id, change, c) });
  return (
    <Card className="space-y-3">
      <div className="flex items-center gap-2">
        <h2 className="font-semibold">License & renewal</h2>
        <span className={`ml-auto text-sm font-semibold ${LICENSE_TONE[badge.label]}`}>{badge.label}</span>
      </div>
      <p className="text-sm text-zinc-400">{l ? `${l.plan_tier.replaceAll('_', ' ')} · ${l.status.replaceAll('_', ' ')} · paid until ${l.paid_until ?? 'not set'}` : 'Waiting for the hosting.'} · billed {profile.billing_cycle}</p>
      <div className="flex flex-wrap items-end gap-2">
        <Field label="Plan tier">
          <select value={tier} onChange={(e) => setTier(e.target.value)}>{info.tiers.map((t) => <option key={t} value={t}>{t.replaceAll('_', ' ')}</option>)}</select>
        </Field>
        <Btn tone="amber" disabled={stale || !l || tier === l.plan_tier} onClick={() => ask(`Switch plan to ${tier.replaceAll('_', ' ')}`, 'amber', 'Changes the plan tier the hosting reports. Setup type and data are not touched.', { plan_tier: tier })}>Switch plan</Btn>
        <Btn tone="green" disabled={stale || !l} onClick={() => ask(`Extend paid-until by ${months} month${months > 1 ? 's' : ''}`, 'green',
          months === 12 ? 'Annual renewal (10-for-12): adds 12 months from the later of today or the current paid-until date.' : 'Monthly renewal: adds 1 month from the later of today or the current paid-until date.', { extend_months: months })}>+{months} month{months > 1 ? 's' : ''}</Btn>
      </div>
      <div className="flex flex-wrap gap-2">
        {l?.status !== 'active' && <Btn tone="green" disabled={stale || !l} onClick={() => ask('Set licence to Active', 'green', 'Online ordering opens again at once.', { status: 'active' })}>Set active</Btn>}
        {l?.status !== 'grace' && <Btn tone="amber" disabled={stale || !l} onClick={() => ask('Put licence in Grace', 'amber', 'Ordering keeps working; staff see an amber renewal banner.', { status: 'grace' })}>Grace</Btn>}
        {l?.status !== 'read_only_locked' && <Btn tone="red" disabled={stale || !l} onClick={() => ask('Lock to Read-Only', 'red',
          'Pauses NEW online orders only. Deliveries already running finish; accounting, history and CSV/PDF exports stay fully open.', { status: 'read_only_locked' })}>Read-only lock</Btn>}
      </div>
    </Card>
  );
}

/** RAM/swap, disk, DB version and when to resize: 4 GB -> 8 GB -> a second VPS. */
function VpsPanel({ h, check }) {
  const v = h.vps ?? {};
  const bar = (label, pct, warnAt, redAt) => (
    <div>
      <div className="flex justify-between text-xs"><span>{label}</span><span>{pct == null ? 'hidden' : `${pct}%`}</span></div>
      <div className="h-2 rounded bg-zinc-800" role="meter" aria-label={label} aria-valuenow={pct ?? 0} aria-valuemin={0} aria-valuemax={100}>
        <div className={`h-2 rounded ${pct >= redAt ? 'bg-red-500' : pct >= warnAt ? 'bg-amber-400' : 'bg-emerald-500'}`} style={{ width: `${pct ?? 0}%` }} />
      </div>
    </div>
  );
  return (
    <Card className="space-y-2">
      <h2 className="font-semibold">VPS capacity</h2>
      {bar(`RAM used${v.ram_total_mb ? ` of ${(v.ram_total_mb / 1024).toFixed(1)} GB` : ''}`, v.ram_available_pct == null ? null : 100 - v.ram_available_pct, 80, 90)}
      {bar('Swap used', v.swap_used_pct, 20, 50)}
      {bar('Disk used', v.disk_used_pct, 70, 85)}
      <p className="text-xs text-zinc-400">{v.db ?? 'DB version unknown'} · PHP {h.versions.php}{v.load_1m != null && ` · load ${v.load_1m}${v.cpus ? ` / ${v.cpus} CPU` : ''}`}</p>
      {check && <p className={`text-sm ${LEVEL[check.level].text}`}>{check.text}</p>}
    </Card>
  );
}

function Settings({ profile, info, onSaved, onRemoved }) {
  const [form, setForm] = useState({ display_name: profile.display_name, expected_vertical: profile.expected_vertical ?? '', ui_theme_badge: profile.ui_theme_badge, active_probes: profile.active_probes,
    hosting_type: profile.hosting_type, billing_cycle: profile.billing_cycle, sms_pass_through_note: profile.sms_pass_through_note ?? '' });
  const toggle = (k) => setForm({ ...form, active_probes: form.active_probes.includes(k) ? form.active_probes.filter((x) => x !== k) : [...form.active_probes, k] });
  const save = () => window.dcc.profiles.update(profile.profile_id, form).then(() => { toast('Saved'); onSaved(); }, (e) => toast(e.message, 'bad'));
  const remove = () => {
    if (!window.confirm(`Remove ${profile.display_name} (${profile.host}) from this PC? The hosting keeps working; re-pairing needs a new key.`)) return;
    window.dcc.profiles.remove(profile.profile_id).then(onRemoved, (e) => toast(e.message, 'bad'));
  };
  return (
    <Card className="space-y-3">
      <h2 className="font-semibold">Profile</h2>
      <div className="stagger grid grid-cols-2 gap-3">
        <Field label="Name"><input value={form.display_name} onChange={(e) => setForm({ ...form, display_name: e.target.value })} /></Field>
        <Field label="Expected vertical"><input value={form.expected_vertical} onChange={(e) => setForm({ ...form, expected_vertical: e.target.value })} /></Field>
        <Field label="Hosting"><select value={form.hosting_type} onChange={(e) => setForm({ ...form, hosting_type: e.target.value })}>{info.hosting.map((x) => <option key={x} value={x}>{x.replaceAll('_', ' ')}</option>)}</select></Field>
        <Field label="Billing cycle"><select value={form.billing_cycle} onChange={(e) => setForm({ ...form, billing_cycle: e.target.value })}>{info.cycles.map((x) => <option key={x} value={x}>{x}</option>)}</select></Field>
        <Field label="SMS pass-through note" className="col-span-2"><input value={form.sms_pass_through_note} onChange={(e) => setForm({ ...form, sms_pass_through_note: e.target.value })} placeholder="Client's own SMS gateway account and credit arrangement" /></Field>
      </div>
      <div className="flex gap-2">
        {info.badges.map((b) => <button key={b} type="button" aria-label={b} aria-pressed={form.ui_theme_badge === b} onClick={() => setForm({ ...form, ui_theme_badge: b })} className={`h-5 w-5 rounded-full ${BADGE[b]} ${form.ui_theme_badge === b ? 'ring-2 ring-white' : ''}`} />)}
      </div>
      <fieldset>
        <legend className="text-xs font-medium text-zinc-400">Active probes</legend>
        <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1">
          {info.probes.map((k) => <label key={k} className="flex items-center gap-1.5 text-sm"><input type="checkbox" checked={form.active_probes.includes(k)} onChange={() => toggle(k)} />{k}</label>)}
        </div>
      </fieldset>
      <div className="flex gap-2">
        <Btn onClick={save}>Save</Btn>
        <Btn tone="ghost" className="ml-auto text-red-400" onClick={remove}>Remove client</Btn>
      </div>
    </Card>
  );
}

export default function Workspace({ profile, info, onSaved, onRemoved }) {
  const [node, setNode] = useState('api');
  const [ask, setAsk] = useState(null);
  const askFix = (fix, orderId) => {
    const meta = info.fixes[fix];
    setAsk({ title: `${meta.label}${orderId ? ` #${orderId}` : ''}`, tone: meta.tone, detail: meta.detail, mustType: meta.tone === 'red', run: (c) => window.dcc.fixes.run(id, fix, c, orderId) });
  };
  const [log, setLog] = useState([]);
  useTick(5000);
  const id = profile.profile_id;
  const loadLog = useCallback(() => window.dcc.fixes.log(id).then(setLog), [id]);

  useEffect(() => {
    window.dcc.profiles.refresh(id);
    loadLog();
    const t = setInterval(() => window.dcc.profiles.refresh(id), LIVE_MS);
    return () => clearInterval(t);
  }, [id, loadLog]);

  const h = profile.health;
  const stale = Boolean(profile.error);
  const n = graph(profile).nodes[node];
  const checks = Object.entries(profile.assessment.checks);

  return (
    <section className="space-y-4 p-5">
      <header className="flex flex-wrap items-center gap-3">
        <span className={`h-8 w-2 rounded ${BADGE[profile.ui_theme_badge]}`} />
        <div>
          <h1 className="text-xl font-semibold">{profile.display_name}</h1>
          <div className="text-sm text-zinc-400">{profile.host} · {profile.setup_type.replace('_', '-')} · MFS <span className="rounded bg-zinc-800 px-1.5" title="Read-only">{h?.mfs_mode ?? '?'}</span>{h && ` · PHP ${h.versions.php}, Laravel ${h.versions.laravel}`}</div>
        </div>
        <div className="ml-auto flex items-center gap-3 text-sm">
          <span className={`flex items-center gap-1.5 ${LEVEL[profile.assessment.level].text}`}><Dot level={profile.assessment.level} />{LEVEL[profile.assessment.level].label}</span>
          <span className="text-zinc-500">{profile.checking ? 'checking…' : `checked ${ago(profile.checkedAt)}`}</span>
          <Btn tone="ghost" onClick={() => window.dcc.profiles.refresh(id)}>Refresh</Btn>
        </div>
      </header>
      {stale && <p className="rounded-md bg-red-950 px-3 py-2 text-sm text-red-300" role="alert">{profile.error}{h && ` Showing the last good answer from ${ago(profile.okAt)}.`}</p>}

      <div className="grid grid-cols-[1fr_300px] gap-4">
        <Card><Topology profile={profile} selected={node} onSelect={setNode} /></Card>
        <Card className="space-y-2">
          <div className="text-xs text-zinc-500">Selected</div>
          <div className="flex items-center gap-2 font-semibold"><Dot level={n.level} />{n.name}</div>
          <p className="text-sm text-zinc-300">{n.text}</p>
          <hr className="border-zinc-800" />
          <ul className="space-y-1.5 text-sm">
            {checks.map(([k, x]) => <li key={k} className="flex gap-2"><Dot level={x.level} /><span><span className="text-zinc-500">{k}:</span> {x.text}</span></li>)}
          </ul>
        </Card>
      </div>

      <div className="grid grid-cols-2 gap-4">
        <LicensePanel key={`${id}:${h?.license?.plan_tier}`} profile={profile} info={info} stale={stale} onAsk={setAsk} />
        {h && <VpsPanel h={h} check={profile.assessment.checks.vps} />}
      </div>

      {h && (
        <div className="stagger grid grid-cols-3 gap-4">
          <Card>
            <h2 className="flex items-center gap-2 font-semibold">GPS relay{h.gps_store && <span className="rounded bg-zinc-800 px-1.5 text-xs font-normal" title="Where the live rider pin is kept">{h.gps_store}</span>}</h2>
            <p className="mt-2 text-sm">{h.gps.on_road} rider(s) on the road · {h.gps.stale} silent over 2 min · {h.gps.orphans} orphaned pin(s)</p>
            <p className="text-xs text-zinc-500">Last ping {h.gps.last_ping_age_s == null ? 'never' : `${h.gps.last_ping_age_s} s ago`}</p>
          </Card>
          <Card>
            <h2 className="font-semibold">Audit hash chain</h2>
            <p className={`mt-2 text-sm ${h.ledger.chain_ok ? 'text-emerald-400' : 'text-red-400'}`}>{h.ledger.chain_ok ? 'Intact' : 'BROKEN: possible tampering. Escalate; do not edit.'}</p>
            <p className="text-xs text-zinc-500">{h.ledger.entries} journal entries · verified {new Date(h.ledger.checked_at).toLocaleTimeString()}</p>
            <p className={`mt-1 text-xs ${h.ledger.dcc_audit_ok ? 'text-zinc-500' : 'text-red-400'}`}>Diagnostics audit log {h.ledger.dcc_audit_ok ? 'intact' : 'BROKEN'}</p>
          </Card>
          <Card>
            <h2 className="font-semibold">SIM cap usage</h2>
            {h.mfs_mode !== 'trxid' ? <p className="mt-2 text-sm text-zinc-500">Not used in {h.mfs_mode} mode.</p> : !h.sims.length ? <p className="mt-2 text-sm text-zinc-500">No SIMs set up.</p> : (
              <ul className="mt-2 space-y-2">
                {h.sims.map((s) => {
                  const pct = s.cap ? Math.min(100, Math.round((s.used / s.cap) * 100)) : 0;
                  return (
                    <li key={`${s.provider}${s.number}`} className={s.is_active ? '' : 'opacity-50'}>
                      <div className="flex justify-between text-xs"><span>{s.provider} {s.number}</span><span>{pct}%</span></div>
                      <div className="h-2 rounded bg-zinc-800" role="meter" aria-valuenow={pct} aria-valuemin={0} aria-valuemax={100} aria-label={`${s.provider} ${s.number}`}>
                        <div className={`h-2 rounded ${pct >= 100 ? 'bg-red-500' : pct >= 90 ? 'bg-amber-400' : 'bg-emerald-500'}`} style={{ width: `${pct}%` }} />
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}
          </Card>
          <Card>
            <h2 className="font-semibold">App versions</h2>
            <p className="text-xs text-zinc-500">Minimum supported {h.apps.min_version}</p>
            <table className="mt-2 w-full text-sm"><tbody>
              {h.apps.seen.length ? h.apps.seen.map((a) => <tr key={a.flavor}><td>{a.flavor}</td><td className="font-mono">{a.version}</td><td className="text-right text-xs text-zinc-500">{ago(Date.parse(a.seen_at))}</td></tr>)
                : <tr><td className="text-zinc-500">No app has called the API yet.</td></tr>}
            </tbody></table>
          </Card>
          {profile.setup_type === 'hybrid' && (
            <Card>
              <h2 className="font-semibold">Client PCs</h2>
              <table className="mt-2 w-full text-sm"><tbody>
                {h.desk.length ? h.desk.map((d) => <tr key={d.device}><td>{d.device}</td><td>sync {d.last_sync_s} s</td><td className={d.unprinted || d.printer_error ? 'text-amber-300' : ''}>{d.printer_error || `${d.unprinted ?? 0} unprinted`}</td></tr>)
                  : <tr><td className="text-zinc-500">No PC synced in 24 h.</td></tr>}
              </tbody></table>
            </Card>
          )}
          <Card>
            <h2 className="font-semibold">Backups</h2>
            <p className="mt-2 text-sm">{h.backup.age_h == null ? 'No verified backup yet' : `Verified ${h.backup.age_h} h ago`}{h.backup.last_run && h.backup.last_run.status !== 'verified' && ` · last run ${h.backup.last_run.status}`}</p>
            {h.backup.sha256 && <p className="truncate font-mono text-xs text-zinc-500" title={h.backup.sha256}>sha256 {h.backup.sha256}</p>}
            {h.backup.last_run?.error && <p className="text-xs text-red-400">{h.backup.last_run.error}</p>}
          </Card>
          <Card>
            <h2 className="font-semibold">Stock alarms</h2>
            {h.alarms.length ? (
              <ul className="mt-2 space-y-1 text-sm">{h.alarms.map((a) => <li key={a.id} className="flex gap-2"><Dot level={a.tier} />{a.item ?? `alarm #${a.id}`}</li>)}</ul>
            ) : <p className="mt-2 text-sm text-zinc-500">None open.</p>}
          </Card>
          <Card>
            <h2 className="font-semibold">Stuck rider orders</h2>
            {h.stuck_orders.length ? (
              <ul className="mt-2 space-y-1.5 text-sm">
                {h.stuck_orders.map((o) => (
                  <li key={o.id} className="flex items-center gap-2">
                    <span>#{o.id} · {o.status.replaceAll('_', ' ')} · rider {o.rider_online ? 'online' : 'offline'}</span>
                    <Btn tone="amber" className="ml-auto px-2 py-1 text-xs" disabled={stale} onClick={() => askFix('redispatch_order', o.id)}>Re-dispatch</Btn>
                  </li>
                ))}
              </ul>
            ) : <p className="mt-2 text-sm text-zinc-500">None: every assigned rider is online.</p>}
          </Card>
          <Card>
            <h2 className="font-semibold">Queue and schema</h2>
            <p className="mt-2 text-sm">{h.queue.pending} queued · {h.queue.failed} failed · oldest {h.queue.oldest_wait_s} s</p>
            <p className="text-sm">{h.migrations.pending} pending migration(s)</p>
            <p className="text-xs text-zinc-500">Off-site backup: {h.backup.offsite ? `${h.backup.offsite.status}${h.backup.offsite.age_h != null ? `, ${h.backup.offsite.age_h} h old` : ''}` : 'unknown'}</p>
          </Card>
        </div>
      )}

      <Card>
        <h2 className="font-semibold">Remote fixes</h2>
        <p className="text-xs text-zinc-500">Maintenance only. Nothing here can change orders, payments or the ledger.</p>
        <div className="mt-3 flex flex-wrap gap-2">
          {Object.entries(info.fixes).filter(([, f]) => !f.perOrder).map(([k, f]) => <Btn key={k} tone={f.tone} onClick={() => askFix(k)} disabled={stale}>{f.label}</Btn>)}
        </div>
        {log.length > 0 && (
          <ul className="mt-4 space-y-1 text-xs">
            {log.map((l) => <li key={l.at} className="flex gap-2"><Dot level={l.ok ? 'green' : 'red'} /><span className="text-zinc-500">{new Date(l.at).toLocaleString()}</span><span>{info.fixes[l.fix.split(' ')[0]]?.label ?? l.fix}{l.fix.includes(' ') && ` ${l.fix.split(' ')[1]}`}</span><span className="truncate text-zinc-500">{l.output}</span></li>)}
          </ul>
        )}
      </Card>

      <Settings key={id} profile={profile} info={info} onSaved={onSaved} onRemoved={onRemoved} />
      {ask && <ConfirmModal profile={profile} {...ask} onRun={ask.run} onClose={() => { setAsk(null); loadLog(); }} />}
    </section>
  );
}
