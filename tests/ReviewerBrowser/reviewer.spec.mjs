import { test, expect } from '@playwright/test';
import { fixture, production, ORIGIN, LOGIN, STAFF, PENDING } from './harness.mjs';
const start = async page => { await page.goto(ORIGIN + '/staff/reviewer'); await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeEnabled(); };
const signIn = async page => { await start(page); await page.getByRole('button', { name: 'Sign in', exact: true }).click(); await expect(page.getByRole('status')).toContainText('Signed in. Staff ID: ' + STAFF); };
const storage = page => page.evaluate(() => ({ local: Object.keys(localStorage), session: Object.keys(sessionStorage) }));
function clean(seen) { expect(seen.unexpected).toEqual([]); expect(seen.pageErrors).toEqual([]); }

test('real page/modules and response policies support code exchange without persisted tokens or callback history', async ({ page, context }) => {
  await context.addInitScript(key => { window.reviewerPendingAtStart = sessionStorage.getItem(key); }, PENDING);
  const { seen } = await fixture(context); await signIn(page);
  const pending = await page.evaluate(() => JSON.parse(window.reviewerPendingAtStart));
  expect(Object.keys(pending).sort()).toEqual(['clientId', 'created', 'nonce', 'origin', 'state', 'verifier']);
  expect(pending.state).toBe(seen.authorize[0].state);
  expect(seen.authorize).toHaveLength(1); expect(seen.token).toHaveLength(1); expect(seen.identity).toHaveLength(1);
  expect(seen.authorize[0].code_challenge_method).toBe('S256');
  expect(seen.authorize[0].redirect_uri).toBe(ORIGIN + '/staff/callback');
  expect(seen.identity[0].body.refreshed).toBe(false);
  expect(seen.identity[0].referer).toBeUndefined();
  await expect(page).toHaveURL(ORIGIN + '/staff/reviewer');
  expect(await storage(page)).toEqual({ local: [], session: [] }); expect(await context.cookies()).toEqual([]);
  const policy = production['/staff/reviewer'].headers['content-security-policy'];
  expect(policy).toContain("default-src 'none'"); expect(policy).not.toContain('unsafe-inline');
  expect(production['/staff/callback'].headers['referrer-policy']).toBe('no-referrer');
  await page.getByRole('button', { name: 'Recheck identity' }).click();
  await expect(page.getByRole('status')).toContainText('Identity rechecked.');
  expect(seen.identity).toHaveLength(2); clean(seen);
});
for (const option of ['badState', 'deniedLogin', 'tokenFailure', 'identityFailure']) {
  test(`${option} denies callback and leaves a usable sign-in retry`, async ({ page, context }) => {
    const { seen } = await fixture(context, { [option]: true }); await start(page);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await expect(page.getByRole('status')).toHaveText('Session unavailable. Sign in again.');
    await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeEnabled();
    await expect(page.getByRole('button', { name: 'Recheck identity' })).toBeDisabled();
    await expect(page.getByRole('button', { name: 'Sign out', exact: true })).toBeDisabled();
    expect(await storage(page)).toEqual({ local: [], session: [] });
    expect(new URL(page.url()).search).toBe('');
    if (['badState', 'deniedLogin'].includes(option)) expect(seen.token).toHaveLength(0);
    clean(seen);
  });
}
test('only pending correlation survives intentional managed-login navigation; orphan callback denies', async ({ page, context }) => {
  const { seen, state } = await fixture(context, { pauseLogin: true }); await start(page);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click(); await expect(page).toHaveURL(new RegExp(LOGIN.replaceAll('.', '\\.') + '/oauth2/authorize'));
  await page.goto(ORIGIN + '/staff/callback');
  await expect(page.getByRole('status')).toHaveText('Session unavailable. Sign in again.');
  expect(await storage(page)).toEqual({ local: [], session: [] }); expect(seen.token).toHaveLength(0);
  // Start a separate fresh login and complete the actual stored state through navigation.
  await page.getByRole('button', { name: 'Sign in', exact: true }).click(); await expect.poll(() => seen.authorize.length).toBe(2);
  await page.goto(state.pendingCallback); await expect(page.getByRole('status')).toContainText('Signed in.');
  expect(seen.token).toHaveLength(1); clean(seen);
});
test('reload loses memory credentials and requires a fresh login', async ({ page, context }) => {
  const { seen } = await fixture(context); await signIn(page); await page.reload();
  await expect(page.getByRole('status')).toHaveText('Sign in to verify your staff identity.');
  await expect(page.getByRole('button', { name: 'Recheck identity' })).toBeDisabled();
  expect(await storage(page)).toEqual({ local: [], session: [] }); expect(seen.identity).toHaveLength(1); clean(seen);
});
test('local denial during a live identity recheck removes access and permits new login', async ({ page, context }) => {
  const { seen, state } = await fixture(context); await signIn(page); state.deny = true;
  await page.getByRole('button', { name: 'Recheck identity' }).click();
  await expect(page.getByRole('status')).toHaveText('Session unavailable. Sign in again.');
  await expect(page.getByRole('button', { name: 'Recheck identity' })).toBeDisabled();
  await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeEnabled();
  expect(await storage(page)).toEqual({ local: [], session: [] }); expect(seen.identity).toHaveLength(2); clean(seen);
});
for (const revokeFailure of [false, true]) {
  test(`logout clears credentials when remote revoke ${revokeFailure ? 'fails' : 'succeeds'}`, async ({ page, context }) => {
    const { seen } = await fixture(context, { revokeFailure }); await signIn(page);
    await page.getByRole('button', { name: 'Sign out', exact: true }).click(); await expect(page).toHaveURL(ORIGIN + '/staff/signed-out');
    await expect(page.getByRole('status')).toContainText('Signed out locally.');
    expect(seen.revoke).toHaveLength(1); expect(seen.logout).toEqual([{ client_id: 'browserfixture123', logout_uri: ORIGIN + '/staff/signed-out' }]);
    expect(await storage(page)).toEqual({ local: [], session: [] });
    await expect(page.getByRole('button', { name: 'Recheck identity' })).toBeDisabled(); clean(seen);
  });
}
test('unavailable configuration cannot start login or call token endpoints', async ({ page, context }) => {
  const { seen } = await fixture(context, { configFailure: true }); await page.goto(ORIGIN + '/staff/reviewer');
  await expect(page.getByRole('status')).toHaveText('Session unavailable. Sign in again.');
  await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeDisabled();
  expect(seen.authorize).toHaveLength(0); expect(seen.token).toHaveLength(0); clean(seen);
});
test('unavailable browser storage fails closed with no uncaught exception', async ({ page, context }) => {
  await context.addInitScript(() => {
    for (const name of ['getItem', 'setItem', 'removeItem']) Storage.prototype[name] = () => { throw new DOMException('Blocked', 'SecurityError'); };
  });
  const { seen } = await fixture(context); await page.goto(ORIGIN + '/staff/reviewer');
  await expect(page.getByRole('status')).toHaveText('Session unavailable. Sign in again.');
  expect(seen.authorize).toHaveLength(0); expect(seen.token).toHaveLength(0); clean(seen);
});
test('actual CSP blocks inline script and unapproved fetch destinations', async ({ page, context }) => {
  const { seen } = await fixture(context); await start(page);
  const result = await page.evaluate(async () => {
    const script = document.createElement('script'); script.textContent = 'window.reviewerInlineExecuted = true'; document.head.append(script);
    let blocked = false; try { await fetch('https://unapproved.furaia.invalid/collect'); } catch { blocked = true; }
    return { inline: window.reviewerInlineExecuted === true, blocked };
  });
  expect(result).toEqual({ inline: false, blocked: true }); clean(seen);
});
test('second tab has no shared tokens or pending login', async ({ page, context }) => {
  const { seen } = await fixture(context); await signIn(page); const other = await context.newPage(); await start(other);
  await expect(other.getByRole('button', { name: 'Recheck identity' })).toBeDisabled();
  expect(await storage(other)).toEqual({ local: [], session: [] }); expect(seen.token).toHaveLength(1); clean(seen);
});

test('early refresh is bounded to one UI request and verifies rotated credentials in the browser', async ({ page, context }) => {
  const { seen, state } = await fixture(context); await page.clock.install(); await signIn(page);
  state.offset = 831000; await page.clock.fastForward(831000);
  let release; state.heldRefresh = new Promise(resolve => { release = resolve; });
  await page.evaluate(() => { const check = document.querySelector('#check'); check.click(); check.click(); });
  await expect.poll(() => seen.token.length).toBe(2);
  expect(seen.token[1].grant_type).toBe('refresh_token');
  expect(seen.token[1].refresh_token).toBe('fixture-refresh-1');
  release(); await expect(page.getByRole('status')).toContainText('Identity rechecked.');
  expect(seen.token).toHaveLength(2); expect(seen.identity.at(-1).body.refreshed).toBe(true);
  expect(seen.identity.at(-1).authorization).toBe('Bearer fixture2.access.signature');
  await page.getByRole('button', { name: 'Sign out', exact: true }).click(); await expect(page).toHaveURL(ORIGIN + '/staff/signed-out');
  expect(seen.revoke[0].token).toBe('fixture-refresh-2'); clean(seen);
});

test('a failed exchange can be retried with fresh correlation and completes sign-in', async ({ page, context }) => {
  const options = { tokenFailure: true }; const { seen } = await fixture(context, options); await start(page);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page.getByRole('status')).toHaveText('Session unavailable. Sign in again.');
  options.tokenFailure = false; await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page.getByRole('status')).toContainText('Signed in. Staff ID: ' + STAFF);
  expect(seen.authorize).toHaveLength(2); expect(seen.token).toHaveLength(2);
  expect(seen.authorize[0].state).not.toBe(seen.authorize[1].state);
  expect(seen.authorize[0].nonce).not.toBe(seen.authorize[1].nonce);
  expect(await storage(page)).toEqual({ local: [], session: [] }); clean(seen);
});
test('actual back navigation does not restore a signed-in UI or memory credentials', async ({ page, context }) => {
  const { seen } = await fixture(context); await signIn(page); await page.goBack();
  await expect(page).toHaveURL(ORIGIN + '/staff/reviewer');
  await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeEnabled();
  await expect(page.getByRole('button', { name: 'Recheck identity' })).toBeDisabled();
  await expect(page.getByRole('status')).not.toContainText('Signed in.');
  expect(seen.token).toHaveLength(1); expect(seen.identity).toHaveLength(1); clean(seen);
});
test('persisted pageshow handler explicitly clears memory and resets the signed-in UI', async ({ page, context }) => {
  const { seen } = await fixture(context); await signIn(page);
  // Handler test only; this event does not establish that Chromium admitted a page to BFCache.
  await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
  await expect(page.getByRole('status')).toHaveText('Session unavailable. Sign in again.');
  await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeEnabled();
  await expect(page.getByRole('button', { name: 'Recheck identity' })).toBeDisabled();
  expect(await storage(page)).toEqual({ local: [], session: [] }); clean(seen);
});
