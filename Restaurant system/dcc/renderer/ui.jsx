import { useEffect, useState } from 'react';

export const ago = (ms) => {
  if (ms == null) return 'never';
  const s = Math.max(0, Math.round((Date.now() - ms) / 1000));
  return s < 60 ? `${s} s ago` : s < 3600 ? `${Math.round(s / 60)} min ago` : `${Math.round(s / 3600)} h ago`;
};
export const toast = (msg, tone = 'ok') => window.dispatchEvent(new CustomEvent('dcc-toast', { detail: { msg, tone, at: Date.now() } }));

export const LEVEL = {
  green: { dot: 'bg-emerald-500', text: 'text-emerald-400', ring: 'border-emerald-700', fill: '#10b981', label: 'Healthy' },
  amber: { dot: 'bg-amber-400', text: 'text-amber-300', ring: 'border-amber-600', fill: '#f59e0b', label: 'Needs attention' },
  red: { dot: 'bg-red-500', text: 'text-red-400', ring: 'border-red-600', fill: '#ef4444', label: 'Down or failing' },
  gray: { dot: 'bg-zinc-500', text: 'text-zinc-400', ring: 'border-zinc-700', fill: '#71717a', label: 'No data' },
};
export const BADGE = { slate: 'bg-slate-400', emerald: 'bg-emerald-400', sky: 'bg-sky-400', violet: 'bg-violet-400', rose: 'bg-rose-400', amber: 'bg-amber-400' };

const TONES = {
  primary: 'bg-turmeric text-zinc-950 hover:brightness-110',
  ghost: 'border border-zinc-700 bg-zinc-900 text-zinc-100 hover:bg-zinc-800',
  green: 'bg-emerald-600 text-white hover:bg-emerald-500',
  amber: 'bg-amber-500 text-zinc-950 hover:bg-amber-400',
  red: 'bg-red-600 text-white hover:bg-red-500',
};
export const Btn = ({ tone = 'primary', className = '', ...p }) => (
  <button type="button" className={`inline-flex items-center justify-center gap-1.5 rounded-xl px-4 py-2 text-sm font-semibold transition duration-200 ease-[var(--ease-spring)] hover:-translate-y-px active:translate-y-0 active:scale-95 disabled:cursor-not-allowed disabled:opacity-50 disabled:active:scale-100 ${TONES[tone]} ${className}`} {...p} />
);
export const Dot = ({ level }) => <span className={`inline-block h-2.5 w-2.5 shrink-0 rounded-full ${LEVEL[level].dot} ${level === 'red' ? 'breathe' : ''}`} aria-label={LEVEL[level].label} />;
export const Card = ({ className = '', ...p }) => <div className={`rounded-2xl border border-zinc-800 bg-zinc-900 p-4 transition duration-300 hover:border-zinc-700 ${className}`} {...p} />;
export const Field = ({ label, children, className = '' }) => (
  <label className={`flex flex-col gap-1 text-xs font-medium text-zinc-400 ${className}`}>{label}{children}</label>
);
export const Stat = ({ label, children, level }) => (
  <div><div className="text-xs text-zinc-500">{label}</div><div className={`text-sm font-medium ${level ? LEVEL[level].text : ''}`}>{children}</div></div>
);

export function useTick(ms = 5000) {
  const [, set] = useState(0);
  useEffect(() => { const t = setInterval(() => set((n) => n + 1), ms); return () => clearInterval(t); }, [ms]);
}

export function Toasts() {
  const [list, setList] = useState([]);
  useEffect(() => {
    const h = (e) => {
      setList((l) => [...l, e.detail]);
      setTimeout(() => setList((l) => l.filter((t) => t !== e.detail)), 5000);
    };
    window.addEventListener('dcc-toast', h);
    return () => window.removeEventListener('dcc-toast', h);
  }, []);
  return (
    <div className="fixed bottom-4 right-4 z-50 flex w-96 flex-col gap-2" role="status" aria-live="polite">
      {list.map((t) => (
        <div key={t.at} className={`flex animate-toast items-start gap-3 rounded-2xl px-4 py-3 text-sm shadow-2xl ring-1 ring-white/10 ${t.tone === 'bad' ? 'bg-red-700' : 'bg-zinc-800'}`}>
          <span className="flex-1">{t.msg}</span>
          <button type="button" aria-label="Dismiss" className="-m-1 rounded p-1 opacity-70 hover:opacity-100" onClick={() => setList((l) => l.filter((x) => x !== t))}>✕</button>
        </div>
      ))}
    </div>
  );
}
