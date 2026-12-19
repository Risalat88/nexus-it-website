import { useCallback, useEffect, useState } from 'react';
import Topology, { graph } from './Topology.jsx';
import { BADGE, Btn, Card, Dot, Field, LEVEL, ago, toast, useTick } from './ui.jsx';

const LIVE_MS = 15_000;
const HEADER = { green: 'bg-emerald-700', amber: 'bg-amber-500 text-zinc-950', red: 'bg-red-700' };

function FixModal({ profile, fix, orderId, meta, onClose }) {
  const [typed, setTyped] = useState('');
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState(null);
  const mustType = meta.tone === 'red';
  const run = async () => {
    setBusy(true);
    try {
      setResult(await window.dcc.fixes.run(profile.profile_id, fix, profile.host, orderId));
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
    <div className="fixed inset-0 z-40 flex items-center justify-center bg-black/70 p-6" role="dialog" aria-modal="true" aria-labelledby="fix-title">
      <div className="w-full max-w-lg overflow-hidden rounded-lg border border-zinc-700 bg-zinc-900">
        <div className={`px-5 py-3 ${HEADER[meta.tone]}`}>
          <h2 id="fix-title" className="font-semibold">{meta.label}{orderId ? ` #${orderId}` : ''}</h2>
        </div>
        <div className="space-y-3 p-5 text-sm">
          <p>This runs on the live hosting of:</p>
          <div className="rounded-md border border-zinc-700 bg-zinc-950 p-3">
            <div className="text-base font-semibold">{profile.display_name}</div>
            <div className="font-mono text-zinc-300">{profile.host}</div>
          </div>
          <p className="text-zinc-400">{meta.detail}</p>
          {mustType && !result && (
            <Field label={`Type ${profile.host} to confirm`}><input value={typed} onChange={(e) => setTyped(e.target.value)} className="font-mono" autoFocus /></Field>
          )}
          {result && (
            <div>
              <p className={result.ok ? 'text-emerald-400' : 'text-red-400'}>{result.ok ? 'Done.' : 'Failed.'}</p>
              <pre className="mt-2 max-h-64 overflow-auto whitespace-pre-wrap rounded bg-zinc-950 p-3 text-xs">{result.output}</pre>
            </div>
          )}
        </div>
        <div className="flex justify-end gap-2 border-t border-zinc-800 px-5 py-3">
          <Btn tone="ghost" onClick={onClose} disabled={busy}>{result ? 'Close' : 'Cancel'}</Btn>
          {!result && <Btn tone={meta.tone} onClick={run} disabled={busy || (mustType && typed.trim() !== profile.host)}>{busy ? 'Running…' : `Run on ${profile.display_name}`}</Btn>}
        </div>
      </div>
    </div>
  );
}

function Settings({ profile, info, onSaved, onRemoved }) {
  const [form, setForm] = useState({ display_name: profile.display_name, expected_vertical: profile.expected_vertical ?? '', ui_theme_badge: profile.ui_theme_badge, active_probes: profile.active_probes });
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
  const [fix, setFix] = useState(null);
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

      {h && (
        <div className="stagger grid grid-cols-3 gap-4">
          <Card>
            <h2 className="font-semibold">GPS relay</h2>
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
                    <Btn tone="amber" className="ml-auto px-2 py-1 text-xs" disabled={stale} onClick={() => setFix({ fix: 'redispatch_order', orderId: o.id })}>Re-dispatch</Btn>
                  </li>
                ))}
              </ul>
            ) : <p className="mt-2 text-sm text-zinc-500">None: every assigned rider is online.</p>}
          </Card>
          <Card>
            <h2 className="font-semibold">Queue and schema</h2>
            <p className="mt-2 text-sm">{h.queue.pending} queued · {h.queue.failed} failed · oldest {h.queue.oldest_wait_s} s</p>
            <p className="text-sm">{h.migrations.pending} pending migration(s)</p>
          </Card>
        </div>
      )}

      <Card>
        <h2 className="font-semibold">Remote fixes</h2>
        <p className="text-xs text-zinc-500">Maintenance only. Nothing here can change orders, payments or the ledger.</p>
        <div className="mt-3 flex flex-wrap gap-2">
          {Object.entries(info.fixes).filter(([, f]) => !f.perOrder).map(([k, f]) => <Btn key={k} tone={f.tone} onClick={() => setFix({ fix: k })} disabled={stale}>{f.label}</Btn>)}
        </div>
        {log.length > 0 && (
          <ul className="mt-4 space-y-1 text-xs">
            {log.map((l) => <li key={l.at} className="flex gap-2"><Dot level={l.ok ? 'green' : 'red'} /><span className="text-zinc-500">{new Date(l.at).toLocaleString()}</span><span>{info.fixes[l.fix.split(' ')[0]]?.label ?? l.fix}{l.fix.includes(' ') && ` ${l.fix.split(' ')[1]}`}</span><span className="truncate text-zinc-500">{l.output}</span></li>)}
          </ul>
        )}
      </Card>

      <Settings key={id} profile={profile} info={info} onSaved={onSaved} onRemoved={onRemoved} />
      {fix && <FixModal profile={profile} fix={fix.fix} orderId={fix.orderId} meta={info.fixes[fix.fix]} onClose={() => { setFix(null); loadLog(); }} />}
    </section>
  );
}
