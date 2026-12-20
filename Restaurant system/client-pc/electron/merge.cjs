/** MariaDB/SQLite send decimals as "30.00" and booleans as 1/0; the UI sends numbers and true/false. */
function same(a, b) {
  if (a === b) return true;
  if (a == null || b == null) return false;
  const x = typeof a === 'boolean' ? Number(a) : a;
  const y = typeof b === 'boolean' ? Number(b) : b;
  if (x !== '' && y !== '' && !Number.isNaN(Number(x)) && !Number.isNaN(Number(y))) return Math.abs(Number(x) - Number(y)) < 0.0005;
  return JSON.stringify(a) === JSON.stringify(b);
}

/**
 * Field-level 3-way merge of this PC's copy (local) with a fresh server row, both descended from base.
 * Edited only here: kept and still to push. Edited only on the server: taken. Edited on both to different values:
 * the server wins (another PC or phone already applied it) and the clash is reported so a person can redo it.
 */
function merge3(base, local, server) {
  const merged = { ...server };
  const pending = {};
  const conflicts = [];
  for (const field of Object.keys(local)) {
    if (same(local[field], base[field])) continue;
    if (same(server[field], base[field])) {
      merged[field] = local[field];
      pending[field] = local[field];
    } else if (!same(server[field], local[field])) {
      conflicts.push({ field, mine: local[field], theirs: server[field] });
    }
  }
  return { merged, pending, conflicts };
}

module.exports = { same, merge3 };
