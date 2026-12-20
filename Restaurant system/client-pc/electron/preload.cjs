const { contextBridge, ipcRenderer } = require('electron');

const call = (channel) => (...args) => ipcRenderer.invoke(channel, ...args).then((r) => {
  if (r.ok) return r.data;
  const err = new Error(r.error);
  err.status = r.status;
  throw err;
});

const listen = (channel) => (cb) => {
  const h = (_e, data) => cb(data);
  ipcRenderer.on(channel, h);
  return () => ipcRenderer.removeListener(channel, h);
};

// The renderer's whole reach: named views, named actions and a few POS/printer calls. No SQL, no paths, no Node.
contextBridge.exposeInMainWorld('desk', {
  session: call('session:get'),
  login: call('session:login'),
  logout: call('session:logout'),
  view: call('data:view'),
  edit: call('data:edit'),
  action: call('api:action'),
  outbox: { retry: call('outbox:retry'), discard: call('outbox:discard') },
  pos: { open: call('pos:open'), lines: call('pos:lines'), fire: call('pos:fire'), settle: call('pos:settle') },
  exportData: call('export:save'),
  printers: { get: call('print:get'), set: call('print:set'), test: call('print:test'), kot: call('print:kot'), reprint: call('print:reprint') },
  onChange: listen('desk:changed'),
  onAlert: listen('desk:alert'),
});
