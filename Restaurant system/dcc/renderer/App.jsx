import { useEffect, useState } from 'react';
import Grid from './Grid.jsx';
import Onboarding from './Onboarding.jsx';
import Workspace from './Workspace.jsx';
import { Btn, Toasts, toast } from './ui.jsx';

export default function App() {
  const [info, setInfo] = useState(null);
  const [profiles, setProfiles] = useState(null);
  const [route, setRoute] = useState({ page: 'grid' });

  useEffect(() => {
    window.dcc.info().then(setInfo);
    window.dcc.profiles.list().then(setProfiles, (e) => toast(e.message, 'bad'));
    return window.dcc.onUpdate((p) => setProfiles((list) => (list ?? []).map((x) => (x.profile_id === p.profile_id ? p : x))));
  }, []);

  const reload = () => window.dcc.profiles.list().then(setProfiles);
  const open = (id) => setRoute({ page: 'workspace', id });
  const current = profiles?.find((p) => p.profile_id === route.id);

  return (
    <div className="flex h-screen flex-col">
      <header className="flex items-center gap-4 border-b border-zinc-800 bg-zinc-950/80 px-5 py-3 backdrop-blur">
        <button type="button" className="display text-2xl font-extrabold" onClick={() => setRoute({ page: 'grid' })}>
          Nexis<span className="text-turmeric">.</span> <span className="font-sans text-sm font-medium text-zinc-500">Diagnostics</span>
        </button>
        {route.page === 'workspace' && current && <span className="text-sm text-zinc-500">/ {current.display_name}</span>}
        <span className="rounded-full bg-zinc-800 px-2.5 py-0.5 text-xs font-medium text-zinc-400 ring-1 ring-zinc-700">Developer PC only · read-only on money</span>
        <div className="ml-auto flex gap-2">
          {route.page !== 'grid' && <Btn tone="ghost" onClick={() => setRoute({ page: 'grid' })}>All clients</Btn>}
          {route.page !== 'onboard' && <Btn onClick={() => setRoute({ page: 'onboard' })}>+ Add client</Btn>}
        </div>
      </header>
      {info && !info.encryption && (
        <div className="bg-red-800 px-5 py-2 text-sm">OS encryption is unavailable, so no client secret can be saved on this PC.</div>
      )}
      <main key={route.page + (route.id ?? '')} className="min-h-0 flex-1 animate-rise overflow-auto">
        {route.page === 'grid' && <Grid profiles={profiles} onOpen={open} onAdd={() => setRoute({ page: 'onboard' })} />}
        {route.page === 'onboard' && <Onboarding info={info} onDone={(p) => reload().then(() => open(p.profile_id))} />}
        {route.page === 'workspace' && current && info && (
          <Workspace profile={current} info={info} onRemoved={() => reload().then(() => setRoute({ page: 'grid' }))} onSaved={reload} />
        )}
      </main>
      <Toasts />
    </div>
  );
}
