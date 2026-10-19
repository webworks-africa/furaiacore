// Automated test doubles only. Every browser request is fulfilled or aborted; never continue/fetch.
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { createHash } from 'node:crypto';
export const ORIGIN = 'https://review.furaia.invalid';
export const LOGIN = 'https://furaia-reviewer-test.auth.af-south-1.amazoncognito.com';
export const STAFF = '11111111-1111-4111-8111-111111111111';
export const PENDING = 'furaia.reviewer.pending.v1';
const root = fileURLToPath(new URL('../../', import.meta.url));
export const production = JSON.parse(execFileSync(process.env.FURAIA_TEST_PHP || 'php', ['tests/Support/reviewer-browser-response.php'], { cwd: root, timeout: 15000, maxBuffer: 1048576, encoding: 'utf8' }));
export async function fixture(context, options = {}) {
  const seen = { authorize: [], token: [], identity: [], revoke: [], logout: [], unexpected: [], pageErrors: [] };
  const state = { deny: false, rotate: 0, heldRefresh: null, nonce: '', authTime: Math.floor(Date.now() / 1000) - 20, offset: 0, pendingCallback: null };
  const authHeaders = { 'access-control-allow-origin': ORIGIN, 'access-control-allow-methods': 'POST, OPTIONS', 'access-control-allow-headers': 'content-type', 'cache-control': 'no-store' };
  const answer = (route, body, status = 200) => route.fulfill({ status, headers: { ...authHeaders, 'content-type': 'application/json' }, body: JSON.stringify(body) });
  const tokenPair = () => {
    const payload = Buffer.from(JSON.stringify({ sub: STAFF, auth_time: state.authTime, ...(state.rotate === 1 ? { nonce: state.nonce } : {}) })).toString('base64url');
    return { token_type: 'Bearer', expires_in: 900, access_token: `fixture${state.rotate}.access.signature`, id_token: `fixture.${payload}.signature`, refresh_token: `fixture-refresh-${state.rotate}` };
  };
  const observe = page => page.on('pageerror', error => seen.pageErrors.push(error.message));
  for (const page of context.pages()) observe(page);
  context.on('page', observe);
  await context.route('**/*', async route => {
    const request = route.request(); const url = new URL(request.url());
    if (url.origin === ORIGIN && production[url.pathname] && request.method() === 'GET') {
      const response = production[url.pathname];
      if (url.pathname === '/staff/reviewer/config' && options.configFailure) return answer(route, {}, 503);
      return route.fulfill({ status: response.status, headers: response.headers, body: Buffer.from(response.body, 'base64') });
    }
    if (url.origin === LOGIN && request.method() === 'OPTIONS' && ['/oauth2/token', '/oauth2/revoke'].includes(url.pathname)) return route.fulfill({ status: 204, headers: authHeaders });
    if (url.origin === LOGIN && url.pathname === '/oauth2/authorize') {
      seen.authorize.push(Object.fromEntries(url.searchParams)); state.nonce = url.searchParams.get('nonce');
      const callback = new URL('/staff/callback', ORIGIN);
      callback.search = new URLSearchParams(options.deniedLogin ? { error: 'access_denied', state: url.searchParams.get('state') } : { code: 'fixture-code', state: options.badState ? 'wrong' : url.searchParams.get('state') });
      state.pendingCallback = callback.href;
      if (options.pauseLogin) return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Fake managed login</title><p>Automated test only</p>' });
      return route.fulfill({ contentType: 'text/html', headers: { 'referrer-policy': 'no-referrer' }, body: '<!doctype html><title>Fake managed login</title><script>location.replace(' + JSON.stringify(callback.href) + ')</script>' });
    }
    if (url.origin === LOGIN && url.pathname === '/oauth2/token' && request.method() === 'POST') {
      const form = Object.fromEntries(new URLSearchParams(request.postData())); seen.token.push(form);
      if (options.tokenFailure) return answer(route, { error: 'fixture-denial' }, 400);
      if (form.grant_type === 'authorization_code') {
        const authorize = seen.authorize.at(-1);
        if (!authorize || createHash('sha256').update(form.code_verifier || '').digest('base64url') !== authorize.code_challenge || form.redirect_uri !== ORIGIN + '/staff/callback') return answer(route, {}, 400);
      }
      state.rotate++;
      if (state.heldRefresh && form.grant_type === 'refresh_token') await state.heldRefresh;
      return answer(route, tokenPair());
    }
    if (url.origin === ORIGIN && url.pathname === '/staff/reviewer/identity' && request.method() === 'POST') {
      const body = request.postDataJSON();
      seen.identity.push({ body, authorization: request.headers().authorization, referer: request.headers().referer });
      if (state.deny || options.identityFailure || body.nonce !== state.nonce) return answer(route, { error: { code: 'UNAUTHENTICATED' } }, 401);
      return answer(route, { staff_user_id: STAFF, expires_at: Math.floor((Date.now() + state.offset) / 1000) + 890 });
    }
    if (url.origin === LOGIN && url.pathname === '/oauth2/revoke' && request.method() === 'POST') {
      seen.revoke.push(Object.fromEntries(new URLSearchParams(request.postData())));
      return options.revokeFailure ? route.abort('failed') : route.fulfill({ status: 200, headers: authHeaders, body: '' });
    }
    if (url.origin === LOGIN && url.pathname === '/logout') {
      seen.logout.push(Object.fromEntries(url.searchParams));
      return route.fulfill({ contentType: 'text/html', body: '<!doctype html><title>Fake managed logout</title><script>location.replace(' + JSON.stringify(ORIGIN + '/staff/signed-out') + ')</script>' });
    }
    // A blocked request is also a test failure, not silent success.
    seen.unexpected.push(url.origin + url.pathname);
    return route.abort('blockedbyclient');
  });
  return { seen, state };
}
