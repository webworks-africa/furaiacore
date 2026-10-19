import { ReviewerSession, PENDING_KEY, loadConfiguration } from './core.mjs';
const status = document.querySelector('#status');
const login = document.querySelector('#login');
const check = document.querySelector('#check');
const logout = document.querySelector('#logout');
const initialUrl = location.href;
// Remove code/state/error query before async requests by this module. Response referrer policy also excludes it.
history.replaceState(null, '', location.pathname);
let session;
const discardPending = () => { try { sessionStorage.removeItem(PENDING_KEY); } catch { /* Storage policy can deny access; no HTTP fallback. */ } };
const clearSession = () => { try { session?.clear(); } catch { /* Memory clears before a storage-removal failure. */ } };
const denied = () => { login.disabled = !session; status.textContent = 'Session unavailable. Sign in again.'; check.disabled = true; logout.disabled = true; };
try {
  if (location.protocol !== 'https:' || location.port !== '') throw new Error('Secure origin required');
  const config = await loadConfiguration();
  session = new ReviewerSession(config, { storage: sessionStorage, origin: location.origin });
  if (location.pathname === '/staff/callback') {
    const identity = await session.callback(initialUrl);
    status.textContent = 'Signed in. Staff ID: ' + identity.staff_user_id;
    check.disabled = false; logout.disabled = false;
    history.replaceState(null, '', '/staff/reviewer');
  } else {
    sessionStorage.removeItem(PENDING_KEY);
    status.textContent = location.pathname === '/staff/signed-out' ? 'Signed out locally. Remote sign-out must be verified separately.' : 'Sign in to verify your staff identity.';
  }
  login.disabled = false;
} catch { discardPending(); denied(); }
login.addEventListener('click', async () => {
  login.disabled = true;
  try { location.assign(await session.login()); } catch { denied(); login.disabled = false; }
});
check.addEventListener('click', async () => {
  check.disabled = true;
  try { const identity = await session.identity(); status.textContent = 'Identity rechecked. Staff ID: ' + identity.staff_user_id; check.disabled = false; }
  catch { denied(); }
});
logout.addEventListener('click', async () => {
  login.disabled = true; check.disabled = true; logout.disabled = true;
  const result = await session.logout();
  status.textContent = result.revoked ? 'Local session cleared; revocation request accepted.' : 'Local session cleared; remote revocation unconfirmed.';
  location.assign(result.url);
});
window.addEventListener('pagehide', () => {
  // Preserve only an active pending login across the intentional managed-login navigation.
  try { if (session && !sessionStorage.getItem(PENDING_KEY)) session.clear(); } catch { clearSession(); }
});
window.addEventListener('pageshow', event => {
  if (event.persisted) { clearSession(); denied(); }
});
