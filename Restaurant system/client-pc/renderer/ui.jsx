import { useCallback, useEffect, useState } from 'react';

export const money = (v) => `৳${Number(v ?? 0).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`;
export const today = (offset = 0) => new Date(Date.now() + offset * 864e5).toLocaleDateString('en-CA');
export const label = (s) => String(s ?? '').replaceAll('_', ' ');
export const toast = (msg, tone = 'ok') => window.dispatchEvent(new CustomEvent('desk-toast', { detail: { msg, tone, at: Date.now() } }));

/** A cached local view; reloads whenever the sync engine reports a change. */
export function useView(name, args) {
  const key = JSON.stringify(args ?? {});
  const [data, setData] = useState(null);
  const load = useCallback(() => window.desk.view(name, args).then(setData, (e) => toast(e.message, 'bad')), [name, key]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { load(); return window.desk.onChange(load); }, [load]);
  return [data, load];
}

/** An online-only server read (reports, journal, capacity). */
export function useRemote(action, args) {
  const key = JSON.stringify(args ?? {});
  const [state, setState] = useState({ data: null, error: null, loading: true });
  const load = useCallback(() => {
    setState((s) => ({ ...s, loading: true }));
    return window.desk.action(action, args).then((data) => setState({ data, error: null, loading: false }), (e) => setState({ data: null, error: e.message, loading: false }));
  }, [action, key]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => { load(); }, [load]);
  return [state, load];
}

/** Runs a call with a busy flag and a toast; returns the result or undefined on error. */
export function useRun() {
  const [busy, setBusy] = useState(false);
  const run = async (fn, ok) => {
    setBusy(true);
    try {
      const r = await fn();
      if (r?.queued) toast('Saved on this PC. It will upload when the server is reachable.', 'warn');
      else if (ok) toast(ok);
      return r ?? true;
    } catch (e) {
      toast(e.message, 'bad');
      return undefined;
    } finally {
      setBusy(false);
    }
  };
  return [busy, run];
}

export function useNow(ms = 1000) {
  const [now, setNow] = useState(Date.now());
  useEffect(() => { const t = setInterval(() => setNow(Date.now()), ms); return () => clearInterval(t); }, [ms]);
  return now;
}

const TONES = {
  primary: 'bg-brand-600 text-white hover:bg-brand-700',
  ghost: 'border border-slate-300 bg-white text-slate-800 hover:border-slate-500',
  danger: 'bg-red-600 text-white hover:bg-red-700',
  amber: 'bg-turmeric text-slate-950 hover:brightness-105',
};

/** `confirm` asks first, for actions that cancel or reverse something. */
export const Btn = ({ tone = 'primary', className = '', confirm, onClick, ...p }) => (
  <button type="button" onClick={confirm ? (e) => window.confirm(confirm) && onClick?.(e) : onClick}
    className={`inline-flex items-center justify-center gap-1.5 rounded-xl px-4 py-2 text-sm font-semibold transition duration-200 ease-[var(--ease-spring)] hover:-translate-y-px active:translate-y-0 active:scale-95 disabled:cursor-not-allowed disabled:opacity-50 disabled:active:scale-100 ${TONES[tone]} ${className}`} {...p} />
);

export const Badge = ({ tone = 'slate', children }) => {
  const c = { slate: 'bg-slate-100 text-slate-700 ring-slate-200', green: 'bg-emerald-50 text-emerald-800 ring-emerald-200', amber: 'bg-amber-50 text-amber-900 ring-amber-200', red: 'bg-red-50 text-red-800 ring-red-200', blue: 'bg-sky-50 text-sky-800 ring-sky-200' }[tone];
  return <span className={`inline-flex items-center rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset ${c}`}>{children}</span>;
};

export const Field = ({ label: l, children, className = '' }) => (
  <label className={`flex flex-col gap-1 text-xs font-semibold text-slate-600 ${className}`}>{l}{children}</label>
);

export const Page = ({ title, actions, children }) => (
  <section className="screen flex h-full flex-col gap-5 overflow-auto p-7">
    <header className="flex flex-wrap items-center justify-between gap-3">
      <h1 className="text-3xl font-extrabold text-slate-900">{title}</h1>
      <div className="flex flex-wrap items-center gap-2">{actions}</div>
    </header>
    {children}
  </section>
);

export const Card = ({ className = '', ...p }) => <div className={`rounded-2xl border border-slate-200 bg-white p-4 transition hover:border-slate-300 ${className}`} {...p} />;

export const Empty = ({ children }) => (
  <div className="flex flex-col items-center gap-2 rounded-2xl border border-dashed border-slate-300 p-10 text-center text-sm text-slate-500">
    <svg className="h-8 w-8 text-slate-300" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.5" aria-hidden><path d="M4 13h4l2 3h4l2-3h4M4 13l2-7h12l2 7v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1z" /></svg>
    {children}
  </div>
);

export const Loading = ({ rows = 3 }) => (
  <div className="flex flex-col gap-3" aria-busy="true" aria-label="Loading">
    {Array.from({ length: rows }, (_, i) => <div key={i} className="shimmer h-16 rounded-2xl" />)}
  </div>
);

export const Table = ({ head, children }) => (
  <div className="overflow-auto rounded-2xl border border-slate-200 bg-white">
    <table className="w-full text-left text-sm">
      <thead className="sticky top-0 bg-slate-50 text-xs text-slate-500"><tr>{head.map((h) => <th key={h} className="px-3 py-2.5 font-semibold">{h}</th>)}</tr></thead>
      <tbody className="divide-y divide-slate-100 [&>tr]:transition-colors [&>tr:hover]:bg-brand-50/60">{children}</tbody>
    </table>
  </div>
);
