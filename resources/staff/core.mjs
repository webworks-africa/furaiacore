// Production public-client PKCE transport. No external scripts or persistent tokens.
const encoder = new TextEncoder();
export const PENDING_KEY = 'furaia.reviewer.pending.v1';
const fail = () => { throw new Error('Reviewer session unavailable. Sign in again.'); };
const random = () => {
  const bytes = new Uint8Array(32);
  crypto.getRandomValues(bytes);
  return btoa(String.fromCharCode(...bytes)).replaceAll('+', '-').replaceAll('/', '_').replaceAll('=', '');
};
export async function challenge(verifier) {
  const digest = new Uint8Array(await crypto.subtle.digest('SHA-256', encoder.encode(verifier)));
  return btoa(String.fromCharCode(...digest)).replaceAll('+', '-').replaceAll('/', '_').replaceAll('=', '');
}
export function validateConfig(config, currentOrigin) {
  if (!config || config.origin !== currentOrigin || !/^https:\/\/(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(config.origin)
      || !/^https:\/\/[a-z0-9](?:[a-z0-9-]{1,61}[a-z0-9])\.auth\.af-south-1\.amazoncognito\.com$/.test(config.cognitoOrigin)
      || !/^https:\/\/cognito-idp\.af-south-1\.amazonaws\.com\/af-south-1_[A-Za-z0-9]+$/.test(config.issuer)
      || !/^[a-z0-9]{1,128}$/.test(config.clientId)) fail();
  return Object.freeze({ origin: config.origin, cognitoOrigin: config.cognitoOrigin, issuer: config.issuer, clientId: config.clientId });
}
export async function loadConfiguration(fetcher = fetch) {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 12000);
  try {
    const response = await fetcher('/staff/reviewer/config', { credentials: 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer', signal: controller.signal });
    if (!response.ok || response.redirected) fail();
    return await readJson(response, 4096);
  } catch { fail(); }
  finally { clearTimeout(timer); }
}
async function readJson(response, maximum) {
  const reader = response.body?.getReader();
  if (!reader) fail();
  const chunks = []; let length = 0;
  try {
    while (true) {
      const { value, done } = await reader.read();
      if (done) break;
      length += value.length;
      if (length > maximum) fail();
      chunks.push(value);
    }
  } finally { await reader.cancel(); reader.releaseLock(); }
  const bytes = new Uint8Array(length); let offset = 0;
  for (const chunk of chunks) { bytes.set(chunk, offset); offset += chunk.length; }
  return JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(bytes));
}
export class ReviewerSession {
  #tokens = null;
  #nonce = null;
  #refresh = null;
  #staffId = null;
  #sessionClaims = null;
  #generation = 0;
  constructor(config, { storage, fetcher = fetch, now = () => Date.now(), origin } = {}) {
    this.config = validateConfig(config, origin);
    this.storage = storage;
    // Call as a standalone function: native Window.fetch rejects a ReviewerSession receiver.
    this.fetcher = (url, options) => fetcher(url, options);
    this.now = now;
  }
  clear() {
    this.#generation++;
    this.#tokens = null;
    this.#nonce = null;
    this.#staffId = null;
    this.#sessionClaims = null;
    this.#refresh = null;
    this.storage.removeItem(PENDING_KEY);
  }
  async login() {
    this.clear();
    const generation = this.#generation;
    const pending = { state: random(), nonce: random(), verifier: random(), created: this.now(), origin: this.config.origin, clientId: this.config.clientId };
    const codeChallenge = await challenge(pending.verifier);
    if (generation !== this.#generation) fail();
    this.storage.setItem(PENDING_KEY, JSON.stringify(pending));
    const url = new URL('/oauth2/authorize', this.config.cognitoOrigin);
    url.search = new URLSearchParams({ response_type: 'code', client_id: this.config.clientId,
      redirect_uri: this.config.origin + '/staff/callback', scope: 'openid furaia-staff/access aws.cognito.signin.user.admin',
      state: pending.state, nonce: pending.nonce, code_challenge: codeChallenge, code_challenge_method: 'S256', prompt: 'login' });
    return url.href;
  }
  async callback(rawUrl) {
    const generation = this.#generation;
    let pending;
    try { pending = JSON.parse(this.storage.getItem(PENDING_KEY)); } catch { fail(); }
    finally { this.storage.removeItem(PENDING_KEY); }
    // Consumed before validation or any HTTP call; reload/replay starts a new login.
    const url = new URL(rawUrl);
    if (!pending || Object.keys(pending).sort().join() !== 'clientId,created,nonce,origin,state,verifier'
        || pending.origin !== this.config.origin || pending.clientId !== this.config.clientId
        || !Number.isSafeInteger(pending.created) || this.now() < pending.created || this.now() - pending.created > 300000
        || ['state', 'nonce', 'verifier'].some(k => typeof pending[k] !== 'string' || !/^[A-Za-z0-9_-]{43}$/.test(pending[k]))
        || url.origin !== this.config.origin || url.pathname !== '/staff/callback' || url.hash !== ''
        || [...url.searchParams.keys()].some(k => !['code', 'state'].includes(k))
        || url.searchParams.getAll('state').length !== 1 || url.searchParams.getAll('code').length !== 1
        || url.searchParams.get('state') !== pending.state || !/^[\x21-\x7e]{1,2048}$/.test(url.searchParams.get('code'))) fail();
    this.#nonce = pending.nonce;
    try {
      const tokens = await this.#request(this.config.cognitoOrigin + '/oauth2/token', {
        grant_type: 'authorization_code', client_id: this.config.clientId, redirect_uri: this.config.origin + '/staff/callback',
        code: url.searchParams.get('code'), code_verifier: pending.verifier,
      });
      return await this.#adopt(tokens, generation);
    } catch { if (generation === this.#generation) this.clear(); fail(); }
  }
  async identity() {
    if (!this.#tokens || !this.#nonce) fail();
    if (this.#tokens.expires_at * 1000 <= this.now() + 60000) {
      if (!this.#refresh) {
        const generation = this.#generation;
        const refreshToken = this.#tokens.refresh_token;
        const refresh = (async () => {
          try {
            const tokens = await this.#request(this.config.cognitoOrigin + '/oauth2/token', {
              grant_type: 'refresh_token', client_id: this.config.clientId, refresh_token: refreshToken,
            });
            return await this.#adopt(tokens, generation, true);
          } catch { if (generation === this.#generation) this.clear(); fail(); }
        })().finally(() => { if (this.#refresh === refresh) this.#refresh = null; });
        this.#refresh = refresh;
      }
      return this.#refresh;
    }
    const generation = this.#generation;
    try {
      const identity = await this.#verify(this.#tokens, this.#tokens.refreshed);
      if (generation !== this.#generation || identity.staff_user_id !== this.#staffId) fail();
      return identity;
    } catch { if (generation === this.#generation) this.clear(); fail(); }
  }
  async #adopt(tokens, generation, refreshed = false) {
    if (!tokens || tokens.token_type !== 'Bearer' || !Number.isSafeInteger(tokens.expires_in) || tokens.expires_in < 1 || tokens.expires_in > 900
        || ['access_token', 'id_token'].some(k => typeof tokens[k] !== 'string' || tokens[k].length > 8192 || !/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/.test(tokens[k]))
        || typeof tokens.refresh_token !== 'string' || tokens.refresh_token.length < 1 || tokens.refresh_token.length > 16384 || /[^\x21-\x7e]/.test(tokens.refresh_token)) fail();
    if (generation !== this.#generation || !this.#nonce) fail();
    const identity = await this.#verify(tokens, refreshed);
    if (generation !== this.#generation || (this.#staffId && identity.staff_user_id !== this.#staffId)) fail();
    // Decode only after the private API verified the exact signed ID token. No permissions come from it.
    const encoded = tokens.id_token.split('.')[1].replaceAll('-', '+').replaceAll('_', '/');
    const claims = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(Uint8Array.from(atob(encoded), c => c.charCodeAt(0))));
    if (typeof claims.sub !== 'string' || !Number.isSafeInteger(claims.auth_time)
        || (this.#sessionClaims && (claims.sub !== this.#sessionClaims.sub || claims.auth_time !== this.#sessionClaims.auth_time))) fail();
    this.#sessionClaims = { sub: claims.sub, auth_time: claims.auth_time };
    this.#staffId = identity.staff_user_id;
    this.#tokens = { access_token: tokens.access_token, id_token: tokens.id_token, refresh_token: tokens.refresh_token, expires_at: identity.expires_at, refreshed };
    return identity;
  }
  async #verify(tokens, refreshed = false) {
    const response = await this.#request(this.config.origin + '/staff/reviewer/identity', { id_token: tokens.id_token, nonce: this.#nonce, refreshed }, tokens.access_token);
    if (!response || Object.keys(response).sort().join() !== 'expires_at,staff_user_id'
        || !/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/.test(response.staff_user_id)
        || !Number.isSafeInteger(response.expires_at) || response.expires_at * 1000 <= this.now()
        || response.expires_at * 1000 > this.now() + 900000) fail();
    return response;
  }
  async #request(url, body, access) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 12000);
    try {
      const response = await this.fetcher(url, { method: 'POST', credentials: 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer', signal: controller.signal,
        headers: access ? { 'Content-Type': 'application/json', Authorization: 'Bearer ' + access } : { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: access ? JSON.stringify(body) : new URLSearchParams(body).toString() });
      if (!response.ok || response.redirected) fail();
      return await readJson(response, 65536);
    } catch { fail(); }
    finally { clearTimeout(timer); }
  }
  async logout() {
    const token = this.#tokens?.refresh_token;
    this.clear();
    // Revoke is best effort: local sign-out is immediate, actual remote revocation must be evidenced.
    let revoked = false;
    if (token) {
      const controller = new AbortController();
      const timer = setTimeout(() => controller.abort(), 12000);
      try {
        const response = await this.fetcher(this.config.cognitoOrigin + '/oauth2/revoke', { method: 'POST', credentials: 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer', signal: controller.signal,
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ token, client_id: this.config.clientId }).toString() });
        revoked = response.ok && !response.redirected;
      } catch { /* never expose external error payload */ }
      finally { clearTimeout(timer); }
    }
    const url = new URL('/logout', this.config.cognitoOrigin);
    url.search = new URLSearchParams({ client_id: this.config.clientId, logout_uri: this.config.origin + '/staff/signed-out' });
    return { url: url.href, revoked };
  }
}
