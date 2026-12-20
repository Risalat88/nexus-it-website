const net = require('node:net');
const fs = require('node:fs/promises');
const { EventEmitter } = require('node:events');

const ESC = 0x1b;
const GS = 0x1d;
const COLUMNS = { mm58: 32, mm80: 48 };

// shortcut: ASCII only (Bangla dish names print as '?'); add a raster/codepage path if kitchens need Bangla slips.
const ascii = (s) => String(s).replace(/৳/g, 'Tk').replace(/[^\x20-\x7e]/g, '?');

class EscPos {
  constructor(paper = 'mm80') {
    this.cols = COLUMNS[paper] ?? 48;
    this.parts = [Buffer.from([ESC, 0x40])];
  }

  raw(bytes) { this.parts.push(Buffer.from(bytes)); return this; }
  align(a) { return this.raw([ESC, 0x61, { left: 0, center: 1, right: 2 }[a]]); }
  bold(on) { return this.raw([ESC, 0x45, on ? 1 : 0]); }
  size(w, h) { return this.raw([GS, 0x21, ((w - 1) << 4) | (h - 1)]); }
  text(s = '') { this.parts.push(Buffer.from(`${ascii(s)}\n`, 'latin1')); return this; }
  row(left, right) {
    const r = ascii(right);
    const l = ascii(left).slice(0, Math.max(1, this.cols - r.length - 1));
    return this.text(l + ' '.repeat(Math.max(1, this.cols - l.length - r.length)) + r);
  }
  divider() { return this.text('-'.repeat(this.cols)); }
  feed(n = 3) { return this.raw([ESC, 0x64, n]); }
  cut() { return this.raw([GS, 0x56, 0x42, 0]); }
  build() { return Buffer.concat(this.parts); }
}

const clock = (iso) => new Date(iso ?? Date.now()).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });

function kotSlip(order, paper) {
  const p = new EscPos(paper).align('center').bold(true).size(2, 2).text('KOT').size(1, 1)
    .text(order.label ?? `Order #${order.id}`).bold(false).text(`#${order.id ?? '-'}  ${clock(order.kot_requested_at)}`).align('left').divider();
  for (const i of order.items) p.bold(true).text(`${i.qty} x ${i.name}`).bold(false);
  return p.divider().feed().cut().build();
}

function billSlip({ table, guest, of, lines, total }, paper) {
  const p = new EscPos(paper).align('center').bold(true).text(`Table ${table}`).bold(false).text(of > 1 ? `Guest ${guest} of ${of}` : 'Bill').align('left').divider();
  for (const l of lines) p.row(`${l.qty} x ${l.name}`, `Tk ${l.amount.toFixed(2)}`);
  return p.divider().bold(true).row('TOTAL', `Tk ${total.toFixed(2)}`).bold(false).align('center').text('Paid in cash. Thank you!').feed().cut().build();
}

class PrinterError extends Error {
  constructor(message, paperOut = false) { super(message); this.paperOut = paperOut; }
}

/** Wi-Fi/LAN printers on raw port 9100: checks the paper sensor (DLE EOT 4) first; printers that never answer are assumed ready. */
function lanTransport(host, port = 9100, timeout = 4000) {
  return (bytes) => new Promise((resolve, reject) => {
    const sock = net.connect({ host, port });
    let done = false;
    const finish = (err) => { if (done) return; done = true; clearTimeout(t); sock.destroy(); err ? reject(err) : resolve(); };
    const t = setTimeout(() => finish(new PrinterError(`${host}:${port} not responding`)), timeout);
    const print = () => sock.write(bytes, (e) => (e ? finish(new PrinterError(e.message)) : sock.end(() => finish())));
    let asked = false;
    const fallback = setTimeout(() => { if (!asked) { asked = true; print(); } }, 800);
    sock.on('connect', () => sock.write(Buffer.from([0x10, 0x04, 0x04])));
    sock.on('data', (d) => {
      if (asked) return;
      asked = true;
      clearTimeout(fallback);
      (d[0] & 0x60) === 0x60 ? finish(new PrinterError('Out of paper', true)) : print();
    });
    sock.on('error', (e) => { clearTimeout(fallback); finish(new PrinterError(e.message)); });
  });
}

/** Bluetooth printers pair as a COM port on Windows (SPP); USB-serial printers show one too. */
function serialTransport(path) {
  return async (bytes) => {
    let SerialPort;
    try { ({ SerialPort } = require('serialport')); } catch { throw new PrinterError('Serial printing is not installed on this PC.'); }
    const port = new SerialPort({ path, baudRate: 9600, autoOpen: false });
    const call = (fn, ...a) => new Promise((res, rej) => port[fn](...a, (e) => (e ? rej(new PrinterError(e.message)) : res())));
    await call('open');
    try { await call('write', bytes); await call('drain'); } finally { port.close(() => {}); }
  };
}

/** USB printers installed as a Windows printer: share it, then raw bytes go to \\localhost\<share>. */
function spoolTransport(share) {
  return async (bytes) => {
    try { await fs.writeFile(`\\\\localhost\\${share}`, bytes); } catch (e) { throw new PrinterError(`Printer share ${share}: ${e.message}`); }
  };
}

/** 'lan:host[:port]' | 'com:COM5' | 'spool:ShareName' */
function transportFor(id) {
  const [kind, ...rest] = String(id).split(':');
  const target = rest.join(':');
  if (kind === 'lan' && /^[\w.-]+(:\d{2,5})?$/.test(target)) {
    const [host, port] = target.split(':');
    return lanTransport(host, Number(port) || 9100);
  }
  if (kind === 'com' && /^(COM\d{1,3}|\/dev\/[\w.-]+)$/i.test(target)) return serialTransport(target);
  if (kind === 'spool' && /^[\w .-]{1,64}$/.test(target)) return spoolTransport(target);
  throw new PrinterError(`Unknown printer "${id}". Use lan:192.168.1.50, com:COM5 or spool:ShareName.`);
}

/** Durable print queue: a job stays until the printer takes it; a failing printer is skipped for the rest of the pass. */
class PrintQueue extends EventEmitter {
  constructor(db, { transport = transportFor, now = Date.now } = {}) {
    super();
    Object.assign(this, { db, transport, now });
  }

  /** Returns false when this slip was already queued (same kind + ref), so a re-sync never double-prints. */
  enqueue(kind, ref, printer, bytes) {
    return this.db.prepare('INSERT OR IGNORE INTO print_jobs (kind, ref, printer, bytes, created_at) VALUES (?, ?, ?, ?, ?)')
      .run(kind, String(ref), printer, bytes, this.now()).changes === 1;
  }

  reprint(kind, ref) {
    this.db.prepare('UPDATE print_jobs SET kot_printed = 0, attempts = 0, next_attempt_at = 0, last_error = NULL WHERE kind = ? AND ref = ?').run(kind, String(ref));
  }

  isPrinted(kind, ref) {
    return this.db.prepare('SELECT kot_printed FROM print_jobs WHERE kind = ? AND ref = ?').get(kind, String(ref))?.kot_printed === 1;
  }

  async drain() {
    const jobs = this.db.prepare('SELECT * FROM print_jobs WHERE kot_printed = 0 AND next_attempt_at <= ? ORDER BY id').all(this.now());
    const blocked = new Set();
    for (const job of jobs) {
      if (blocked.has(job.printer)) continue;
      try {
        await this.transport(job.printer)(job.bytes);
        this.db.prepare('UPDATE print_jobs SET kot_printed = 1, printed_at = ?, last_error = NULL WHERE id = ?').run(this.now(), job.id);
      } catch (e) {
        blocked.add(job.printer);
        const attempts = job.attempts + 1;
        this.db.prepare('UPDATE print_jobs SET attempts = ?, next_attempt_at = ?, last_error = ? WHERE id = ?')
          .run(attempts, this.now() + Math.min(60000, 2000 * 2 ** (attempts - 1)), e.message, job.id);
        this.emit('alert', { printer: job.printer, kind: job.kind, ref: job.ref, error: e.message, paperOut: Boolean(e.paperOut), attempts });
      }
    }
  }
}

module.exports = { EscPos, kotSlip, billSlip, PrintQueue, PrinterError, transportFor, lanTransport };
