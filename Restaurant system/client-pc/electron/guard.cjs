const { pathToFileURL } = require('node:url');

/** Plain http is allowed only to this PC, the shop's LAN or *.test/*.localhost hosts: anywhere else the staff token would cross the internet in clear. */
function checkServerUrl(input) {
  const url = new URL(String(input));
  if (!['http:', 'https:'].includes(url.protocol)) throw new Error('Server address must start with http:// or https://');
  const h = url.hostname.replace(/^\[|\]$/g, '');
  const local = ['localhost', '127.0.0.1', '::1'].includes(h) || /\.(test|localhost)$/.test(h)
    || /^10\./.test(h) || /^192\.168\./.test(h) || /^172\.(1[6-9]|2\d|3[01])\./.test(h);
  if (url.protocol === 'http:' && !local) throw new Error('Use https:// for a server outside this shop: plain http would expose the staff sign-in.');
  return url.href.endsWith('/') ? url.href : `${url.href}/`;
}

/** True only for the app's own page: the Vite dev origin, or the exact bundled index.html (not any file:// page). */
function pageGuard({ dev, devUrl, indexFile }) {
  const index = pathToFileURL(indexFile).href;
  return (raw = '') => {
    try {
      const u = new URL(raw);
      return dev ? u.origin === devUrl : `${u.protocol}//${u.host}${u.pathname}` === index;
    } catch {
      return false;
    }
  };
}

module.exports = { checkServerUrl, pageGuard };
