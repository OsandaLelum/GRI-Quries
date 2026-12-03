/* Shared by index.html and admin.html: API calls (CSRF token, sign-in on 401), sign-in overlay, small helpers. */
window.EUDR = (() => {
  'use strict';
  const $ = (s) => document.querySelector(s);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const S = { user: null, csrf: null, authEnabled: true, company: '', onLogin: null, ready: false };
  const ROLE = { viewer: 'Viewer', user: 'User', admin: 'Admin' };

  /** Call api.php. `body` makes it a POST with the CSRF token. A 401 opens the sign-in overlay. */
  async function api(action, { params, body } = {}) {
    const p = new URLSearchParams({ action, ...(params || {}) });
    const opt = { credentials: 'same-origin' };
    if (body !== undefined) {
      opt.method = 'POST';
      opt.headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': S.csrf || '' };
      opt.body = JSON.stringify(body);
    }
    const res = await fetch('api.php?' + p, opt);
    const data = await res.json().catch(() => ({ error: `HTTP ${res.status}` }));
    if (res.status === 401) {
      S.user = null;
      showLogin(S.ready ? 'Your session has ended. Sign in again to continue.' : '');
      const e = new Error(data.error || 'Please sign in.'); e.auth = true; throw e;
    }
    if (!res.ok || data.error) throw new Error(data.error || `HTTP ${res.status}`);
    return data;
  }

  function showLogin(msg) {
    const box = $('#login'); if (!box) return;
    box.hidden = false;
    const err = $('#loginErr'); err.hidden = !msg; err.textContent = msg || '';
    const id = $('#loginId'); if (id && !id.value) id.focus(); else $('#loginPin')?.focus();
  }

  function paintUser() {
    const box = $('#userbox'); if (!box) return;
    box.hidden = !S.user;
    if (!S.user) return;
    $('#userName').textContent = S.user.name || S.user.key;
    $('#userRole').textContent = ROLE[S.user.role] || S.user.role;
    const a = $('#adminLink'); if (a) a.hidden = S.user.role !== 'admin';
    $('#logoutBtn').hidden = !S.authEnabled;
    document.documentElement.dataset.role = S.user.role;
  }

  async function signedIn(first) {
    $('#login').hidden = true;
    paintUser();
    S.ready = true;
    if (S.onLogin) await S.onLogin(first);
  }

  /** Read the session, wire the sign-in form, then call onLogin(firstTime) once a user is present. */
  async function boot(onLogin) {
    S.onLogin = onLogin;
    $('#loginForm')?.addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = $('#loginBtn'); btn.disabled = true;
      try {
        const res = await fetch('api.php?action=login', {
          method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ id: $('#loginId').value.trim(), pin: $('#loginPin').value }),
        });
        const d = await res.json().catch(() => ({ error: `HTTP ${res.status}` }));
        if (!res.ok || d.error) throw new Error(d.error || `HTTP ${res.status}`);
        const first = !S.ready;
        S.user = d.user; S.csrf = d.csrf;
        $('#loginPin').value = '';
        await signedIn(first);
      } catch (err) {
        showLogin(err.message);
        $('#loginPin').value = '';
      } finally { btn.disabled = false; }
    });
    $('#logoutBtn')?.addEventListener('click', async () => {
      try { await api('logout', { body: {} }); } catch { /* session already gone */ }
      location.href = location.pathname;
    });
    try {
      const res = await fetch('api.php?action=me', { credentials: 'same-origin' });
      const me = await res.json().catch(() => ({ error: `HTTP ${res.status}` }));
      if (!res.ok || me.error) throw new Error(me.error || `HTTP ${res.status}`);
      S.authEnabled = me.authEnabled; S.company = me.company || '';
      if ($('#loginDemo')) $('#loginDemo').hidden = !me.demoLogin;
      if (me.user) { S.user = me.user; S.csrf = me.csrf; await signedIn(true); } else showLogin('');
    } catch (err) {
      showLogin('The platform is not available: ' + err.message);
    }
  }

  /** '2026-12-03 04:33:24' (UTC) -> local 'YYYY-MM-DD HH:MM:SS' */
  function localTime(utc) {
    if (!utc) return '';
    const d = new Date(String(utc).replace(' ', 'T') + 'Z');
    if (isNaN(d)) return String(utc);
    const p = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`;
  }

  function download(name, data, type) {
    const a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob([data], { type }));
    a.download = name;
    document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(a.href), 2000);
  }

  return { $, esc, api, boot, state: S, localTime, download, ROLE, logoUrl: () => new URL('assets/gri-logo.png', location.href).href };
})();
