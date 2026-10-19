import test from 'node:test';
import assert from 'node:assert/strict';
import { ReviewerSession, PENDING_KEY, challenge, validateConfig, loadConfiguration } from '../../resources/staff/core.mjs';
const config = { origin: 'https://review.furaia.co.za', cognitoOrigin: 'https://furaia-staging.auth.af-south-1.amazoncognito.com', issuer: 'https://cognito-idp.af-south-1.amazonaws.com/af-south-1_Pool', clientId: 'staffclient123' };
const staff = '11111111-1111-4111-8111-111111111111';
const error = /Reviewer session unavailable/;
const tokens = n => ({ token_type: 'Bearer', expires_in: 900, access_token: `access${n}.payload.signature`, id_token: `id${n}.${btoa(JSON.stringify({ sub: staff, auth_time: 1699999900 })) .replaceAll('=', '').replaceAll('+', '-').replaceAll('/', '_')}.signature`, refresh_token: `refresh-${n}` });
const json = (body, status = 200) => new Response(JSON.stringify(body), { status });
function harness() {
  const items = new Map();
  const writes = [];
  const calls = [];
  let now = 1700000000000;
  let counter = 0;
  let handler = async (url, options) => {
    if (url.endsWith('/oauth2/token')) return json(tokens(++counter));
    if (url.endsWith('/identity')) return json({ staff_user_id: staff, expires_at: Math.floor(now / 1000) + 890 });
    if (url.endsWith('/oauth2/revoke')) return new Response('', { status: 200 });
    throw new Error('Unexpected endpoint');
  };
  const storage = { getItem: k => items.get(k) ?? null, setItem: (k, v) => { writes.push([k, v]); items.set(k, v); }, removeItem: k => items.delete(k) };
  const session = new ReviewerSession(config, { storage, origin: config.origin, now: () => now, fetcher: async (url, options) => { calls.push({ url, options }); return handler(url, options); } });
  return { session, storage, items, writes, calls, setNow: v => { now = v; }, advance: v => { now += v; }, handle: fn => { handler = fn; } };
}
async function pending(h) {
  const authorize = new URL(await h.session.login());
  const data = JSON.parse(h.storage.getItem(PENDING_KEY));
  return { authorize, data, url: config.origin + '/staff/callback?code=code-123&state=' + data.state };
}
async function authenticated(h) { const { url } = await pending(h); return h.session.callback(url); }
function deferred() { let resolve; const promise = new Promise(r => { resolve = r; }); return { promise, resolve }; }

test('RFC 7636 S256 vector uses actual WebCrypto', async () => {
  assert.equal(await challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'), 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM');
});
test('configuration permits only exact HTTPS origin and fixed Cognito region/domain', () => {
  assert.deepEqual(validateConfig(config, config.origin), config);
  for (const patch of [{ origin: 'http://review.furaia.co.za' }, { origin: config.origin + ':443' }, { origin: config.origin + '/' }, { cognitoOrigin: 'https://evil.co.za' }, { issuer: config.issuer.replace('af-south-1', 'us-east-1') }, { clientId: '' }, { origin: 'https://127.0.0.1' }]) {
    assert.throws(() => validateConfig({ ...config, ...patch }, config.origin), error);
  }
  assert.throws(() => validateConfig(config, 'https://other.furaia.co.za'), error);
});
test('login uses random independent state/nonce/verifier, exact redirects/scopes and no secrets', async () => {
  const h = harness(); const { authorize, data } = await pending(h);
  assert.equal(authorize.origin, config.cognitoOrigin);
  assert.equal(authorize.pathname, '/oauth2/authorize');
  assert.equal(authorize.searchParams.get('redirect_uri'), config.origin + '/staff/callback');
  assert.equal(authorize.searchParams.get('response_type'), 'code');
  assert.equal(authorize.searchParams.get('code_challenge_method'), 'S256');
  assert.equal(authorize.searchParams.get('code_challenge'), await challenge(data.verifier));
  assert.equal(authorize.searchParams.get('nonce'), data.nonce);
  assert.equal(authorize.searchParams.get('scope'), 'openid furaia-staff/access aws.cognito.signin.user.admin');
  assert.equal(authorize.searchParams.get('prompt'), 'login');
  assert.equal(new Set([data.nonce, data.state, data.verifier]).size, 3);
  for (const key of ['nonce', 'state', 'verifier']) assert.match(data[key], /^[A-Za-z0-9_-]{43}$/);
  const second = await pending(h); assert.notEqual(second.data.state, data.state);
  assert.equal(h.calls.length, 0);
});
for (const scenario of ['expired', 'future', 'state', 'duplicate-state', 'duplicate-code', 'error', 'fragment', 'origin', 'path', 'missing', 'malformed', 'client', 'nonce', 'extra']) {
  test(`callback rejects ${scenario} and consumes pending state before network`, async () => {
    const h = harness(); let { url, data } = await pending(h);
    if (scenario === 'expired') h.advance(300001);
    if (scenario === 'future') h.advance(-1);
    if (scenario === 'state') url = url.replace(data.state, 'different');
    if (scenario === 'duplicate-state') url += '&state=' + data.state;
    if (scenario === 'duplicate-code') url += '&code=another';
    if (scenario === 'error') url += '&error=access_denied';
    if (scenario === 'fragment') url += '#secret';
    if (scenario === 'origin') url = url.replace(config.origin, 'https://evil.co.za');
    if (scenario === 'path') url = url.replace('/staff/callback', '/staff/reviewer');
    if (scenario === 'missing') h.storage.removeItem(PENDING_KEY);
    if (scenario === 'malformed') h.storage.setItem(PENDING_KEY, '{');
    if (scenario === 'client') h.storage.setItem(PENDING_KEY, JSON.stringify({ ...data, clientId: 'other' }));
    if (scenario === 'nonce') h.storage.setItem(PENDING_KEY, JSON.stringify({ ...data, nonce: 'short' }));
    if (scenario === 'extra') h.storage.setItem(PENDING_KEY, JSON.stringify({ ...data, enabled: true }));
    await assert.rejects(h.session.callback(url));
    assert.equal(h.storage.getItem(PENDING_KEY), null); assert.equal(h.calls.length, 0);
    await assert.rejects(h.session.identity(), error);
  });
}
test('code exchange and trusted API correlation occur before tokens are adopted; storage has no tokens', async () => {
  const h = harness(); const { url, data } = await pending(h);
  const identity = await h.session.callback(url);
  assert.equal(identity.staff_user_id, staff);
  const form = new URLSearchParams(h.calls[0].options.body);
  assert.equal(form.get('code_verifier'), data.verifier);
  assert.equal(form.get('client_id'), config.clientId);
  assert.equal(form.get('grant_type'), 'authorization_code');
  assert.equal(form.get('client_secret'), null);
  assert.deepEqual(JSON.parse(h.calls[1].options.body), { id_token: tokens(1).id_token, nonce: data.nonce, refreshed: false });
  assert.equal(h.calls[1].options.headers.Authorization, 'Bearer ' + tokens(1).access_token);
  for (const call of h.calls) {
    assert.equal(call.options.credentials, 'omit'); assert.equal(call.options.redirect, 'error');
    assert.equal(call.options.cache, 'no-store'); assert.equal(call.options.referrerPolicy, 'no-referrer');
    assert.ok(call.options.signal instanceof AbortSignal);
  }
  assert.equal(h.items.size, 0);
  assert.equal(JSON.stringify(h.writes).includes('access1'), false);
  await assert.rejects(h.session.callback(url), error);
  await h.session.identity(); assert.equal(h.calls.at(-1).url, config.origin + '/staff/reviewer/identity');
});
for (const scenario of ['signature-denied', 'token-type', 'refresh-missing', 'overlong-token', 'bad-json', 'oversize-body', 'redirect', 'expired-api', 'extra-api', 'bad-uuid', 'network']) {
  test(`adoption rejects ${scenario}, clears session and returns a generic error`, async () => {
    const h = harness(); const { url } = await pending(h);
    h.handle(async target => {
      if (scenario === 'network') throw new Error('SECRET SDK payload');
      if (target.endsWith('/identity')) {
        if (scenario === 'signature-denied') return json({ SECRET: 'token' }, 401);
        return json({ staff_user_id: scenario === 'bad-uuid' ? 'admin' : staff, expires_at: scenario === 'expired-api' ? 1 : 1700000890, ...(scenario === 'extra-api' ? { permissions: ['ADMIN'] } : {}) });
      }
      if (scenario === 'bad-json') return new Response('{');
      if (scenario === 'oversize-body') return new Response('x'.repeat(65537));
      if (scenario === 'redirect') return { ok: true, redirected: true };
      return json({ ...tokens(1), ...(scenario === 'token-type' ? { token_type: 'MAC' } : {}), ...(scenario === 'refresh-missing' ? { refresh_token: undefined } : {}), ...(scenario === 'overlong-token' ? { access_token: 'a'.repeat(8193) } : {}) });
    });
    await assert.rejects(h.session.callback(url), error);
    await assert.rejects(h.session.identity(), error);
    assert.equal(h.items.size, 0);
  });
}
test('near expiry refreshes once for concurrent readers and adopts rotated token only after verification', async () => {
  const h = harness(); await authenticated(h); h.advance(831000);
  const gate = deferred(); let refreshCalls = 0;
  h.handle(async (url, options) => {
    if (url.endsWith('/oauth2/token')) {
      refreshCalls++; assert.equal(new URLSearchParams(options.body).get('refresh_token'), 'refresh-1');
      await gate.promise; return json(tokens(2));
    }
    assert.equal(JSON.parse(options.body).refreshed, true);
    return json({ staff_user_id: staff, expires_at: 1700001721 });
  });
  const reads = [h.session.identity(), h.session.identity(), h.session.identity()];
  assert.equal(refreshCalls, 1); gate.resolve(); await Promise.all(reads);
  h.handle(async (url, options) => { assert.equal(new URLSearchParams(options.body).get('token'), 'refresh-2'); return new Response(''); });
  assert.equal((await h.session.logout()).revoked, true);
});
test('failed refresh is never retried and cannot retain old credentials', async () => {
  const h = harness(); await authenticated(h); h.advance(831000);
  h.handle(async () => json({ error: 'SECRET' }, 400));
  await assert.rejects(h.session.identity(), error);
  const count = h.calls.length; await assert.rejects(h.session.identity(), error); assert.equal(h.calls.length, count);
});
test('refresh cannot switch local staff actor', async () => {
  const h = harness(); await authenticated(h); h.advance(831000);
  h.handle(async url => url.endsWith('/oauth2/token') ? json(tokens(2)) : json({ staff_user_id: '22222222-2222-4222-8222-222222222222', expires_at: 1700001721 }));
  await assert.rejects(h.session.identity(), error); await assert.rejects(h.session.identity(), error);
});
test('logout clears immediately even when remote revoke fails, and supplies only reviewed logout URL', async () => {
  const h = harness(); await authenticated(h); const gate = deferred();
  h.handle(async () => { await gate.promise; throw new Error('SECRET'); });
  const logout = h.session.logout(); await assert.rejects(h.session.identity(), error); gate.resolve();
  const result = await logout; assert.equal(result.revoked, false);
  const url = new URL(result.url); assert.equal(url.origin, config.cognitoOrigin); assert.equal(url.pathname, '/logout');
  assert.equal(url.searchParams.get('logout_uri'), config.origin + '/staff/signed-out'); assert.equal(h.items.size, 0);
});
test('logout defeats in-flight adoption without resurrecting credentials', async () => {
  const h = harness(); const { url } = await pending(h); const gate = deferred();
  h.handle(async () => { await gate.promise; return json(tokens(1)); });
  const adoption = h.session.callback(url); await h.session.logout(); gate.resolve();
  await assert.rejects(adoption, error); await assert.rejects(h.session.identity(), error);
});
test('failure from old refresh cannot clear a newer pending login', async () => {
  const h = harness(); await authenticated(h); h.advance(831000); const gate = deferred();
  h.handle(async () => { await gate.promise; throw new Error('Old failure'); });
  const refresh = h.session.identity(); const next = await pending(h); gate.resolve();
  await assert.rejects(refresh, error); assert.equal(JSON.parse(h.storage.getItem(PENDING_KEY)).state, next.data.state);
});
test('real 12-second request deadline aborts a stalled exchange with no retry', { timeout: 15000 }, async () => {
  const h = harness(); const { url } = await pending(h);
  h.handle((_url, options) => new Promise((_resolve, reject) => options.signal.addEventListener('abort', () => reject(new Error('Aborted')), { once: true })));
  await assert.rejects(h.session.callback(url), error); assert.equal(h.calls.length, 1);
});

test('configuration loader is credential-free, bounded and rejects redirected or invalid responses', async () => {
  const loaded = await loadConfiguration(async (url, options) => {
    assert.equal(url, '/staff/reviewer/config'); assert.equal(options.credentials, 'omit');
    assert.equal(options.referrerPolicy, 'no-referrer'); assert.equal(options.redirect, 'error');
    assert.equal(options.cache, 'no-store'); assert.ok(options.signal instanceof AbortSignal);
    return json(config);
  });
  assert.deepEqual(loaded, config);
  for (const response of [new Response('x'.repeat(4097)), new Response('{'), json({}, 404), { ok: true, redirected: true }]) {
    await assert.rejects(loadConfiguration(async () => response), error);
  }
});

test('refresh cannot change the verified original subject or authentication time', async () => {
  for (const claim of [{ sub: 'different-subject', auth_time: 1699999900 }, { sub: staff, auth_time: 1700000000 }]) {
    const h = harness(); await authenticated(h); h.advance(831000);
    const changed = { ...tokens(2), id_token: 'id2.' + btoa(JSON.stringify(claim)).replaceAll('=', '') + '.signature' };
    h.handle(async url => url.endsWith('/oauth2/token') ? json(changed) : json({ staff_user_id: staff, expires_at: 1700001721 }));
    await assert.rejects(h.session.identity(), error); await assert.rejects(h.session.identity(), error);
  }
});

test('authorization codes stay opaque and form encoding preserves printable provider bytes', async () => {
  const h = harness(); const { data } = await pending(h);
  const code = 'provider/+opaque=code.with%punctuation';
  const callback = new URL('/staff/callback', config.origin);
  callback.search = new URLSearchParams({ code, state: data.state });
  await h.session.callback(callback.href);
  assert.equal(new URLSearchParams(h.calls[0].options.body).get('code'), code);
});

test('injected fetch is called without the session as its receiver, like native browser fetch requires', async () => {
  const items = new Map(); const storage = { getItem: k => items.get(k) ?? null, setItem: (k, v) => items.set(k, v), removeItem: k => items.delete(k) };
  let calls = 0;
  const session = new ReviewerSession(config, { storage, origin: config.origin, fetcher: function () {
    assert.equal(this, undefined); calls++; return Promise.resolve(json({}, 400));
  } });
  const authorize = new URL(await session.login());
  await assert.rejects(session.callback(config.origin + '/staff/callback?code=code&state=' + authorize.searchParams.get('state')), error);
  assert.equal(calls, 1);
});
