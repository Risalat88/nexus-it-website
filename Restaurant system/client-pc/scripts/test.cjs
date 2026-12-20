// Runs node:test inside Electron's own Node so better-sqlite3 is built for one ABI only.
const { spawnSync } = require('node:child_process');
const r = spawnSync(require('electron'), ['--test', 'test/*.test.cjs'], { stdio: 'inherit', env: { ...process.env, ELECTRON_RUN_AS_NODE: '1' } });
process.exit(r.status ?? 1);
