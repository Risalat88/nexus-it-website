import { useState } from 'react';
import { BADGE, Btn, Card, Field } from './ui.jsx';

const TEMPLATES = {
  mobile_only: { title: 'Mobile-only', text: 'No restaurant PC. Customer web/PWA plus the customer, rider and manager Flutter apps; kitchen tickets print over Bluetooth.' },
  hybrid: { title: 'Hybrid', text: 'One Client Restaurant PC (POS, kitchen, manager) with a LAN or USB printer and offline sync, plus the customer and rider apps.' },
};

export default function Onboarding({ info, onDone }) {
  const [form, setForm] = useState({ setup_type: null, hosting_type: 'vps_cloudpanel', billing_cycle: 'monthly', display_name: '', domain: '', pairing_key: '', expected_vertical: '', sms_pass_through_note: '', ui_theme_badge: 'sky' });
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState(null);
  const [done, setDone] = useState(null);
  const set = (k) => (e) => setForm({ ...form, [k]: e.target.value });

  const verify = async (e) => {
    e.preventDefault();
    setBusy(true);
    setError(null);
    try {
      setDone(await window.dcc.profiles.verify(form));
    } catch (err) {
      setError(err.message);
    } finally {
      setBusy(false);
    }
  };

  if (done) {
    const m = done.manifest;
    return (
      <section className="mx-auto max-w-xl p-6">
        <Card>
          <h1 className="text-lg font-semibold text-emerald-400">Handshake verified</h1>
          <p className="mt-1 text-sm text-zinc-400">{done.profile.display_name} ({done.profile.host}) is paired. The secret is encrypted on this PC.</p>
          <dl className="mt-4 grid grid-cols-2 gap-2 text-sm">
            <dt className="text-zinc-500">Setup</dt><dd>{m.setup_type}</dd>
            <dt className="text-zinc-500">MFS mode</dt><dd>{m.mfs_mode}</dd>
            <dt className="text-zinc-500">Verticals</dt><dd>{Object.entries(m.verticals ?? {}).filter(([, on]) => on).map(([v]) => v).join(', ') || 'none'}</dd>
            <dt className="text-zinc-500">VAT</dt><dd>{m.vat_rate}%</dd>
            <dt className="text-zinc-500">Plan</dt><dd>{String(m.plan_tier ?? '?').replaceAll('_', ' ')} · {String(m.license_status ?? '?').replaceAll('_', ' ')}</dd>
          </dl>
          <Btn className="mt-5" onClick={() => onDone(done.profile)}>Open workspace</Btn>
        </Card>
      </section>
    );
  }

  return (
    <section className="mx-auto max-w-3xl p-6">
      <h1 className="text-xl font-semibold">Add a client</h1>
      <h2 className="mt-5 text-sm font-semibold text-zinc-400">1. Pick the template</h2>
      <div className="mt-2 grid grid-cols-2 gap-3">
        {Object.entries(TEMPLATES).map(([k, t]) => (
          <button key={k} type="button" onClick={() => setForm({ ...form, setup_type: k })} aria-pressed={form.setup_type === k}
            className={`rounded-2xl border p-4 text-left transition ${form.setup_type === k ? 'border-turmeric bg-turmeric/10' : 'border-zinc-800 bg-zinc-900 hover:bg-zinc-800'}`}>
            <div className="font-semibold">{t.title}</div>
            <p className="mt-1 text-xs text-zinc-400">{t.text}</p>
          </button>
        ))}
      </div>

      <form onSubmit={verify} className={form.setup_type ? '' : 'pointer-events-none opacity-40'}>
        <h2 className="mt-6 text-sm font-semibold text-zinc-400">2. Connect the hosting</h2>
        <Card className="mt-2 grid grid-cols-2 gap-4">
          <Field label="Client name"><input value={form.display_name} onChange={set('display_name')} placeholder="Biryani Box, Uttara" maxLength={80} /></Field>
          <Field label="Hosting domain"><input value={form.domain} onChange={set('domain')} placeholder="order.example.com" required /></Field>
          <Field label="Hosting type">
            <select value={form.hosting_type} onChange={set('hosting_type')}>
              <option value="vps_cloudpanel">VPS (CloudPanel)</option><option value="whm_reseller">WHM reseller / shared</option><option value="client_byo">Client's own hosting</option>
            </select>
          </Field>
          <Field label="Billing cycle">
            <select value={form.billing_cycle} onChange={set('billing_cycle')}><option value="monthly">Monthly</option><option value="annual">Annual (10-for-12)</option></select>
          </Field>
          <Field label="Pairing key" className="col-span-2">
            <input value={form.pairing_key} onChange={set('pairing_key')} placeholder="dcc_….<64 characters>" className="font-mono" autoComplete="off" spellCheck={false} required />
            <span className="font-normal text-zinc-500">On the hosting (cPanel Terminal): <code className="text-zinc-300">php artisan dcc:rotate-key "This PC's name"</code>. It is shown once; running it again for the same name revokes the old key.</span>
          </Field>
          <Field label="SMS pass-through note (optional)" className="col-span-2"><input value={form.sms_pass_through_note} onChange={set('sms_pass_through_note')} placeholder="Client's own SMS gateway and credit arrangement" maxLength={500} /></Field>
          <Field label="Expected vertical (optional)"><input value={form.expected_vertical} onChange={set('expected_vertical')} placeholder="restaurant" /></Field>
          <Field label="Card colour">
            <div className="flex gap-2 py-1">
              {(info?.badges ?? Object.keys(BADGE)).map((b) => (
                <button key={b} type="button" aria-label={b} aria-pressed={form.ui_theme_badge === b} onClick={() => setForm({ ...form, ui_theme_badge: b })}
                  className={`h-6 w-6 rounded-full ${BADGE[b]} ${form.ui_theme_badge === b ? 'ring-2 ring-white ring-offset-2 ring-offset-zinc-900' : ''}`} />
              ))}
            </div>
          </Field>
        </Card>
        {error && <p className="mt-3 rounded-md bg-red-950 px-3 py-2 text-sm text-red-300" role="alert">{error}</p>}
        <Btn type="submit" className="mt-4" disabled={busy || !info?.encryption}>{busy ? 'Verifying…' : 'Verify handshake'}</Btn>
      </form>
    </section>
  );
}
