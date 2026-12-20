const { contextBridge, ipcRenderer } = require('electron');

const call = (channel) => (...args) => ipcRenderer.invoke(channel, ...args).then((r) => {
  if (r.ok) return r.data;
  throw new Error(r.error);
});

// The renderer's whole reach: profile metadata, health snapshots and the fixed list of remote fixes. No secrets, no SQL.
contextBridge.exposeInMainWorld('dcc', {
  info: call('app:info'),
  profiles: {
    list: call('profiles:list'),
    verify: call('profiles:verify'),
    update: call('profiles:update'),
    remove: call('profiles:remove'),
    refresh: call('profiles:refresh'),
  },
  fixes: { run: call('fixes:run'), log: call('fixes:log') },
  license: { set: call('license:set') },
  onUpdate: (cb) => {
    const h = (_e, p) => cb(p);
    ipcRenderer.on('profile:update', h);
    return () => ipcRenderer.removeListener('profile:update', h);
  },
});
