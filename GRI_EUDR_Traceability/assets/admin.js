/* EUDR admin panel: user access, audit log, report register, system health. Admin role only (enforced by api.php). */
(() => {
  'use strict';
  const { $, esc, api, boot, state: S, localTime } = window.EUDR;
  const st = { users: [], aPage: 0, rPage: 0, tab: 'users', loaded: {} };
  const fmt = (n, d = 0) => (n == null || n === '' ? '' : Number(n).toLocaleString('en-US', { minimumFractionDigits: d, maximumFractionDigits: d }));
  const say = (msg, err) => { const s = $('#status'); s.hidden = !msg; s.className = 'status' + (err ? ' err' : ''); s.textContent = msg || ''; };
  const guard = (fn) => async (...a) => { try { await fn(...a); } catch (e) { if (!e.auth) say(e.message, true); } };
  const formParams = (form) => Object.fromEntries([...new FormData(form).entries()].filter(([, v]) => String(v).trim() !== '').map(([k, v]) => [k, String(v).trim()]));
  const pager = (el, page, size, total) => {
    const pages = Math.max(1, Math.ceil(total / size));
    el.innerHTML = `<button type="button" data-p="-1" ${page ? '' : 'disabled'}>‹ Newer</button><span>Page ${page + 1} / ${pages}</span>
      <button type="button" data-p="1" ${page < pages - 1 ? '' : 'disabled'}>Older ›</button>`;
  };

  // ------------------------------------------------------------------ users & access
  const loadUsers = guard(async () => {
    const d = await api('admin.users', { params: { q: $('#uQ').value.trim() } });
    st.users = d.rows;
    $('#usersInfo').textContent = d.openAccess
      ? `open access is ON: every active master user may sign in as ${d.defaultRole}`
      : 'only the users granted below can sign in';
    drawUsers();
  });

  function drawUsers() {
    const only = $('#uOnly').checked;
    const list = st.users.filter((u) => !only || u.role);
    $('#usersTable').innerHTML = `<thead><tr><th>User ID</th><th>Name</th><th>E-mail</th><th>User master</th><th>Platform role</th><th>Access</th>
      <th>Note</th><th>Last sign-in</th><th>Granted / changed by</th><th></th></tr></thead><tbody>
      ${list.map((u) => {
        const i = st.users.indexOf(u);
        const master = u.inMaster === null ? '<span class="pill warn">not in master</span>'
          : u.masterActive ? '<span class="pill ok">active</span>' : '<span class="pill bad">inactive</span>';
        if (u.fixed) {
          return `<tr><td>${esc(u.key)}</td><td>${esc(u.name)}</td><td>${esc(u.email)}</td><td>${master}</td><td>Admin</td>
            <td><span class="pill ok">always (config)</span></td><td></td><td>${esc(localTime(u.lastLogin))}</td><td></td><td></td></tr>`;
        }
        return `<tr data-i="${i}"><td>${esc(u.key)}</td><td>${esc(u.name)}</td><td>${esc(u.email)}</td><td>${master}</td>
          <td><select class="role" aria-label="Role for ${esc(u.key)}">${['', 'viewer', 'user', 'admin'].map((r) => `<option value="${r}" ${r === (u.role || '') ? 'selected' : ''}>${r ? window.EUDR.ROLE[r] : '— no access —'}</option>`).join('')}</select></td>
          <td><label class="chk"><input type="checkbox" class="act" ${u.accessActive ? 'checked' : ''}> allowed</label></td>
          <td><input type="text" class="note" value="${esc(u.note)}" placeholder="reason / department" size="18" maxlength="400"></td>
          <td>${esc(localTime(u.lastLogin))}</td>
          <td>${esc(u.updatedBy || u.grantedBy || '')}${u.updatedAt || u.grantedAt ? ` <span class="muted small">${esc(localTime(u.updatedAt || u.grantedAt).slice(0, 16))}</span>` : ''}</td>
          <td><button type="button" class="save primary">Save</button></td></tr>`;
      }).join('') || '<tr><td colspan="10">No users found.</td></tr>'}</tbody>`;
  }

  $('#usersTable').addEventListener('change', (e) => {
    // choosing a role for a user without access ticks "allowed"
    if (!e.target.classList.contains('role')) return;
    const tr = e.target.closest('tr'), u = st.users[Number(tr.dataset.i)];
    if (!u.role && e.target.value) tr.querySelector('.act').checked = true;
  });
  $('#usersTable').addEventListener('click', guard(async (e) => {
    const b = e.target.closest('button.save'); if (!b) return;
    const tr = b.closest('tr'), u = st.users[Number(tr.dataset.i)];
    const role = tr.querySelector('.role').value, active = tr.querySelector('.act').checked;
    if (!role) {
      if (!u.role) { say('Choose a role first.', true); return; }
      await api('admin.access', { body: { key: u.key, name: u.name, email: u.email, role: u.role, active: false, note: tr.querySelector('.note').value } });
    } else {
      await api('admin.access', { body: { key: u.key, name: u.name, email: u.email, role, active, note: tr.querySelector('.note').value } });
    }
    say(`Access saved for ${u.key}.`);
    await loadUsers();
  }));
  let uTimer = null;
  $('#uQ').addEventListener('input', () => { clearTimeout(uTimer); uTimer = setTimeout(loadUsers, 300); });
  $('#uOnly').addEventListener('change', drawUsers);

  // ------------------------------------------------------------------ audit log
  const RES = { OK: 'ok', FAIL: 'bad', DENIED: 'warn' };
  const detail = (s) => {
    if (!s) return '';
    try { return Object.entries(JSON.parse(s)).map(([k, v]) => `${k}: ${v !== null && typeof v === 'object' ? JSON.stringify(v) : v}`).join(' · '); } catch { return s; }
  };

  const loadAudit = guard(async () => {
    const d = await api('admin.audit', { params: { ...formParams($('#aForm')), page: st.aPage } });
    const sel = $('#aForm').elements.act, cur = sel.value;
    sel.innerHTML = '<option value="">All</option>' + d.actions.map((a) => `<option ${a === cur ? 'selected' : ''}>${esc(a)}</option>`).join('');
    $('#auditInfo').textContent = `${fmt(d.total)} entries`;
    $('#auditTable').innerHTML = `<thead><tr><th>#</th><th>Time</th><th>User</th><th>Role</th><th>Action</th><th>Target</th><th>Detail</th><th>Result</th><th>IP</th><th>Session</th></tr></thead><tbody>
      ${d.rows.map((r) => `<tr><td class="n">${r.id}</td><td>${esc(localTime(r.ts_utc))}</td><td title="${esc(r.user_agent)}">${esc(r.user_name || r.user_key)}${r.user_name ? ` <span class="muted small">${esc(r.user_key)}</span>` : ''}</td>
        <td>${esc(r.role)}</td><td>${esc(r.action)}</td><td class="wrap">${esc(r.target)}</td><td class="wrap">${esc(detail(r.detail))}</td>
        <td><span class="pill ${RES[r.result] || 'na'}">${esc(r.result)}</span></td><td>${esc(r.ip)}</td><td>${esc(r.session_ref)}</td></tr>`).join('')
        || '<tr><td colspan="10">No entries for this filter.</td></tr>'}</tbody>`;
    pager($('#auditPager'), d.page, d.pageSize, d.total);
  });
  $('#aForm').addEventListener('submit', (e) => { e.preventDefault(); st.aPage = 0; loadAudit(); });
  $('#auditPager').addEventListener('click', (e) => { const b = e.target.closest('button[data-p]'); if (b) { st.aPage += Number(b.dataset.p); loadAudit(); } });
  $('#aCsv').addEventListener('click', () => { location.href = 'api.php?' + new URLSearchParams({ action: 'admin.audit', format: 'csv', ...formParams($('#aForm')) }); });
  $('#aVerify').addEventListener('click', guard(async () => {
    const r = await api('admin.verify');
    say(r.ok ? `Audit log integrity verified: ${fmt(r.rows)} entries, hash chain intact.`
      : `Audit log integrity FAILED at entry #${r.brokenAt}: an entry was changed or removed.`, !r.ok);
    loadAudit();
  }));

  // ------------------------------------------------------------------ reports generated
  const TYPE = { XLSX: 'Excel', CSV: 'CSV', JSON: 'JSON file', PDF_ALL: 'Confirmation report (PDF)', PDF_CONFIRMATION: 'Production confirmation (PDF)',
    JSON_CONFIRMATION: 'Production confirmation (JSON)', PDF_COMPOUND: 'Compound genealogy (PDF)' };
  const loadReports = guard(async () => {
    const d = await api('admin.reports', { params: { ...formParams($('#rForm')), page: st.rPage } });
    $('#repInfo').textContent = `${fmt(d.total)} reports`;
    $('#repTable').innerHTML = `<thead><tr><th>Report No</th><th>Generated</th><th>By</th><th>Report</th><th>Traced by</th><th>IDs</th><th class="n">Tyres</th>
      <th class="n">Rows</th><th class="n">Rubber kg</th><th class="n">GRN matched</th><th>GRN register</th><th>File</th><th>Data</th></tr></thead><tbody>
      ${d.rows.map((r) => `<tr><td><b>${esc(r.report_no)}</b></td><td>${esc(localTime(r.ts_utc))}</td><td>${esc(r.user_name || r.user_key)}</td>
        <td>${esc(TYPE[r.report_type] || r.report_type)}</td><td>${esc(r.trace_mode)}</td><td class="wrap">${esc(r.trace_ids)}</td><td class="n">${fmt(r.tyres)}</td>
        <td class="n">${fmt(r.row_count)}</td><td class="n">${fmt(r.rubber_kg, 3)}</td><td class="n">${r.matched_pct == null ? '' : fmt(r.matched_pct, 1) + '%'}</td>
        <td>${esc(r.register_source)}</td><td class="wrap">${esc(r.file_name)}</td><td>${esc(r.data_source)}</td></tr>`).join('')
        || '<tr><td colspan="13">No reports for this filter.</td></tr>'}</tbody>`;
    pager($('#repPager'), d.page, d.pageSize, d.total);
  });
  $('#rForm').addEventListener('submit', (e) => { e.preventDefault(); st.rPage = 0; loadReports(); });
  $('#repPager').addEventListener('click', (e) => { const b = e.target.closest('button[data-p]'); if (b) { st.rPage += Number(b.dataset.p); loadReports(); } });
  $('#rCsv').addEventListener('click', () => { location.href = 'api.php?' + new URLSearchParams({ action: 'admin.reports', format: 'csv', ...formParams($('#rForm')) }); });

  // ------------------------------------------------------------------ system
  const yes = (v, good = 'yes', bad = 'NO') => `<span class="${v ? 'okc' : 'badc'}">${v ? good : bad}</span>`;
  const loadSystem = guard(async () => {
    const s = await api('admin.system');
    const rows = (a) => `<table>${a.map(([k, v]) => `<tr><td>${k}</td><td>${v}</td></tr>`).join('')}</table>`;
    const c = s.userMasterColumns;
    $('#sys').innerHTML = `
      <div class="card"><h3>IFS connection</h3>${rows([
        ['PHP', esc(s.php)], ['oci8 extension', yes(s.oci8, 'loaded', 'NOT LOADED')], ['IFS credentials file', yes(s.ifsCredentials, 'found', 'NOT FOUND')],
        ['Demo data', s.forceDemo ? '<span class="badc">FORCED ON</span>' : s.allowDemo ? '<span class="badc">allowed (set allow_demo false on the server)</span>' : '<span class="okc">off</span>'],
        ['Site for tyre weight', esc(s.site)], ['Time zone', esc(s.timezone)],
        ['Trace SQL', '<a href="api.php?action=sql&mode=shipment&n=1" target="_blank" rel="noopener">shipment query</a> · <a href="api.php?action=sql&what=tree" target="_blank" rel="noopener">compound tree query</a>'],
      ])}</div>
      <div class="card"><h3>Login &amp; user master</h3>${rows([
        ['Platform database', `${esc(s.storeDriver)}${s.storeDemo ? ' <span class="badc">(local preview store, not SQL Server)</span>' : ''}`],
        ['User master table', esc(s.userMaster)],
        ['Login column(s)', c ? esc(c.login.join(', ')) : `<span class="badc">${esc(s.userMasterError)}</span>`],
        ['PIN column', c ? esc(c.pin) : ''], ['Name / e-mail / active', c ? esc([c.name, c.email, c.active].map((x) => x || '—').join(' / ')) : ''],
        ['Always-admin users (config)', esc(s.fixedAdmins.join(', '))],
        ['Open access', s.openAccess ? 'ON' : 'off – access is granted per user'],
        ['Idle sign-out', `${s.idleMinutes} min`], ['Lock-out', `${s.maxFails} wrong PINs → ${s.lockMinutes} min`],
      ])}</div>
      <div class="card"><h3>Cache &amp; GRN register</h3>${rows([
        ['Cache folder', yes(s.cacheWritable, 'writable', 'NOT WRITABLE')],
        ['Cached results', `${fmt(s.cacheFiles)} files · ${fmt(s.cacheBytes / 1024)} KB · reused for ${Math.round(s.cacheTtl / 60)} min`],
        ['GRN register on server', s.register ? `${esc(s.register.file)} · ${fmt(s.register.rows)} rows · ${esc(s.register.modified)}` : '<span class="badc">none saved</span>'],
      ])}<div class="actions" style="margin-top:10px"><button type="button" id="cacheClear">Clear cached results</button></div></div>
      <div class="card"><h3>Activity – last 30 days</h3>${rows([
        ['Users who signed in', fmt(s.stats30.activeUsers)],
        ...s.stats30.actions.map((a) => [esc(a.action) + (a.result !== 'OK' ? ` <span class="pill ${RES[a.result] || 'na'}">${esc(a.result)}</span>` : ''), fmt(a.n)]),
      ])}</div>
      <div class="card"><h3>Reports – last 30 days</h3>${rows(s.stats30.reports.length ? s.stats30.reports.map((r) => [esc(TYPE[r.report_type] || r.report_type), fmt(r.n)]) : [['No reports yet', '']])}</div>`;
    $('#cacheClear').addEventListener('click', guard(async () => {
      if (!confirm('Delete all cached trace results? The next run of each shipment reads IFS again.')) return;
      const r = await api('admin.cache', { body: {} });
      say(`${r.files} cached results deleted.`);
      loadSystem();
    }));
  });

  // ------------------------------------------------------------------ tabs
  const LOAD = { users: loadUsers, audit: loadAudit, reports: loadReports, system: loadSystem };
  function show(tab) {
    st.tab = tab;
    document.querySelectorAll('.tabs button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.tab === tab)));
    for (const t of Object.keys(LOAD)) $('#tab-' + t).hidden = t !== tab;
    say('');
    LOAD[tab]();
  }
  document.querySelector('.tabs').addEventListener('click', (e) => { const b = e.target.closest('button[data-tab]'); if (b) show(b.dataset.tab); });

  boot(async () => {
    if (S.user.role !== 'admin') {
      $('#admin').hidden = true;
      say('This page is for platform admins only. Your role: ' + (window.EUDR.ROLE[S.user.role] || S.user.role) + '.', true);
      return;
    }
    $('#admin').hidden = false;
    show(st.tab);
  });
})();
