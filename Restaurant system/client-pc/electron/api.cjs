const APP_VERSION = require('../package.json').version;

class ApiError extends Error {
  constructor(status, message, body) {
    super(message);
    this.status = status;
    this.body = body;
  }

  get retryable() {
    return this.status === 408 || this.status === 429 || this.status >= 500;
  }
}

class Offline extends Error {}

const backoff = (attempt) => Math.min(30000, 500 * 2 ** (attempt - 1)) * (0.5 + Math.random() / 2);

/** JSON client for /api/v1 with exponential retry; a 401 signs the PC out. */
function createApi({ baseUrl, token, onUnauthorized = () => {}, fetchImpl = fetch, sleep = (ms) => new Promise((r) => setTimeout(r, ms)) }) {
  async function send(method, path, { body, query, attempts = 3 } = {}) {
    const url = new URL(path, baseUrl());
    for (const [k, v] of Object.entries(query ?? {})) if (v !== undefined && v !== null) url.searchParams.set(k, v);
    for (let i = 1; ; i++) {
      let res;
      try {
        res = await fetchImpl(url, {
          method,
          headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-App-Version': `client-pc/${APP_VERSION}`, ...(token() ? { Authorization: `Bearer ${token()}` } : {}) },
          body: body === undefined ? undefined : JSON.stringify(body),
          signal: AbortSignal.timeout(15000),
        });
      } catch (e) {
        if (i >= attempts) throw new Offline(e.message);
        await sleep(backoff(i));
        continue;
      }
      const text = await res.text();
      let json = {};
      try { json = text ? JSON.parse(text) : {}; } catch { json = { message: text.slice(0, 200) }; }
      if (res.ok) return json;
      if (res.status === 401) {
        onUnauthorized();
        throw new ApiError(401, 'Your session ended. Sign in again.', json);
      }
      const err = new ApiError(res.status, json.message || `Server error ${res.status}`, json);
      if (!err.retryable || i >= attempts) throw err;
      const wait = Number(res.headers.get('retry-after'));
      await sleep(wait > 0 ? wait * 1000 : backoff(i));
    }
  }
  return { send, get: (p, query) => send('GET', p, { query }), post: (p, body) => send('POST', p, { body }) };
}

module.exports = { createApi, ApiError, Offline, backoff };
