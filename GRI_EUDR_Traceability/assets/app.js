/* EUDR traceability dashboard: runs api.php, matches GRNs against the EUDR register, renders KPIs / tables /
   compound genealogy and writes Excel, CSV, JSON and the printable reports (each one registered + audited). */
(() => {
  'use strict';
  const { $, esc, api, boot, state: S, download, logoUrl } = window.EUDR;
  const kg = (v, d = 3) => (v == null || v === '' ? '' : Number(v).toLocaleString('en-US', { minimumFractionDigits: d, maximumFractionDigits: d }));
  const num = (v) => (v == null || v === '' || isNaN(Number(v)) ? null : Number(v));
  const PAGE = 100;

  // Report columns – TVS layout: raw material code, description, consumption quantity with batch (+ compound batch, tyre weight)
  const COLS = [
    ['Shipment ID', (r) => r.SHIP], ['SKU', (r) => r.SKU], ['SKU Description', (r) => r.SKUDESC],
    ['Tyre Net Weight (KG)', (r) => r.SKUWT, 'n3'], ['Tire Serial number', (r) => r.SERIAL],
    ['Production Year', (r) => r.PYEAR], ['Production Complete Date', (r) => r.PDATE],
    ['Production Plant', (r) => r.PLANT], ['Production Material / Lot batch', (r) => r.PLOT],
    ['Production Qty', (r) => r.PQTY, 'n'], ['Raw Material Code', (r) => r.RM], ['Raw Material Description', (r) => r.RMDESC],
    ['Consumption Quantity (KG)', (r) => (r.KG == null ? null : Math.round(r.KG * 1000) / 1000), 'n3'],
    ['RM Batch (ERP)', (r) => r.RMLOT], ['Compound Code', (r) => r.CMP], ['Compound Description', (r) => r.CMPDESC],
    ['Compound Batch No', (r) => r.CMPBATCH],
    ['GRN No (Production)', (r) => r.GRN], ['HSN Code', (r) => r.HSN], ['Vendor Batch (Production)', (r) => r.VBATCH],
    ['EUDR GRN Match', (r) => r.match], ['GRN Posting Date (Verified)', (r) => r.reg?.date],
    ['GRN Qty KG (Verified)', (r) => r.reg?.qty, 'n3'], ['PO No (Verified)', (r) => r.reg?.po],
    ['Supplier ID (Verified)', (r) => r.reg?.supp], ['Supplier Name (Verified)', (r) => r.reg?.name],
  ];
  const EXTRA = [['RM Lot (ERP batch)', (r) => r.RMLOT], ['IFS PO', (r) => r.PO], ['IFS Supplier', (r) => r.SUPP],
    ['IFS Supplier Name', (r) => r.SUPPNAME], ['IFS GRN Date', (r) => r.GRNDATE], ['Tyre Shop Order', (r) => r.TORDER],
    ['RM EUDR Flag', (r) => r.EUDRFLAG], ['Mixing Order (consumed the RM lot)', (r) => r.MORDER], ['Compound Code', (r) => r.CMP],
    ['Compound Batch No', (r) => r.CMPBATCH], ['Genealogy Level', (r) => r.LVL, 'n']];

  const MATCH = {
    ok: 'Matched', over: 'Matched – over GRN qty', miss: 'Not in supplied GRN', nogrn: 'No GRN in IFS', none: 'No rubber trace',
  };
  const MATCH_CLASS = { [MATCH.ok]: 'ok', [MATCH.over]: 'warn', [MATCH.miss]: 'bad', [MATCH.nogrn]: 'bad', [MATCH.none]: 'na' };
  const MATCH_COLOR = { ok: 'var(--ok)', warn: 'var(--warn)', bad: 'var(--bad)', na: 'var(--na)' };

  const st = { data: null, rows: [], register: new Map(), regSource: '', regCsv: null, page: 0, view: [], cmp: [], tree: null };

  // ------------------------------------------------------------------ GRN register
  function parseCsv(text) {
    const rows = []; let row = [], cell = '', q = false;
    for (let i = 0; i < text.length; i++) {
      const ch = text[i];
      if (q) {
        if (ch === '"' && text[i + 1] === '"') { cell += '"'; i++; } else if (ch === '"') q = false; else cell += ch;
      } else if (ch === '"') q = true;
      else if (ch === ',' || ch === ';' || ch === '\t') { row.push(cell); cell = ''; }
      else if (ch === '\n') { row.push(cell); rows.push(row); row = []; cell = ''; }
      else if (ch !== '\r') cell += ch;
    }
    if (cell || row.length) { row.push(cell); rows.push(row); }
    return rows.filter((r) => r.some((c) => c.trim() !== ''));
  }

  function loadRegister(csv, source) {
    const rows = parseCsv(csv.replace(/^﻿/, ''));
    st.register = new Map();
    if (!rows.length) { st.regSource = source || 'none loaded'; return 0; }
    const h = rows[0].map((x) => x.trim().toLowerCase());
    const find = (re) => h.findIndex((x) => re.test(x));
    const ix = {
      grn: h.findIndex((x) => /grn|goods receipt/.test(x) && !/date|qty|quantity/.test(x)),
      date: find(/date/), qty: find(/qty|quantity/), po: find(/^po\b|purchase order/),
      supp: h.findIndex((x) => x.includes('supplier') && (x.includes('id') || x.includes('code') || x.includes('no'))),
      name: h.findIndex((x) => x.includes('name')),
    };
    if (ix.grn < 0) throw new Error('GRN register needs a "GRN No" column');
    for (const r of rows.slice(1)) {
      const g = (r[ix.grn] || '').trim();
      if (!g) continue;
      const qty = ix.qty >= 0 ? parseFloat(String(r[ix.qty]).replace(/,/g, '')) : NaN;
      const prev = st.register.get(g);
      st.register.set(g, {
        date: ix.date >= 0 ? (r[ix.date] || '').trim() : '', qty: (prev?.qty || 0) + (isNaN(qty) ? 0 : qty),
        po: ix.po >= 0 ? (r[ix.po] || '').trim() : '', supp: ix.supp >= 0 ? (r[ix.supp] || '').trim() : '', name: ix.name >= 0 ? (r[ix.name] || '').trim() : '',
      });
    }
    st.regSource = source;
    return st.register.size;
  }

  // ------------------------------------------------------------------ enrich + aggregate
  function enrich() {
    const rows = (st.data?.rows || []).map((r) => ({ ...r, KG: r.KG == null ? null : Number(r.KG), SKUWT: num(r.SKUWT) }));
    const byGrn = new Map();
    for (const r of rows) if (r.GRN) byGrn.set(r.GRN, (byGrn.get(r.GRN) || 0) + (r.KG || 0));
    for (const r of rows) {
      r.reg = r.GRN ? st.register.get(String(r.GRN)) || null : null;
      if (!r.RM) r.match = MATCH.none;
      else if (!r.GRN) r.match = MATCH.nogrn;
      else if (!r.reg) r.match = MATCH.miss;
      else r.match = r.reg.qty && byGrn.get(r.GRN) > r.reg.qty + 1e-6 ? MATCH.over : MATCH.ok;
    }
    st.rows = rows;
    st.byGrn = byGrn;
  }

  const sumBy = (rows, key, val = (r) => r.KG || 0) => {
    const m = new Map();
    for (const r of rows) { const k = key(r); m.set(k, (m.get(k) || 0) + val(r)); }
    return [...m.entries()].sort((a, b) => b[1] - a[1]);
  };

  function summary() {
    const R = st.rows;
    const rub = R.filter((r) => r.RM);
    const total = rub.reduce((s, r) => s + r.KG, 0);
    const okKg = rub.filter((r) => r.match === MATCH.ok || r.match === MATCH.over).reduce((s, r) => s + r.KG, 0);
    return {
      tyres: new Set(R.map((r) => r.SKU + '|' + r.SERIAL)).size, rows: R.length, rub, total, okKg,
      pct: total ? (okKg / total) * 100 : 0,
    };
  }

  const bars = (list, d = 1) => {
    const max = list[0]?.[1] || 1;
    return list.map(([n, v]) => `<div class="row"><span class="name" title="${esc(n)}">${esc(n)}</span>
      <span class="track"><span class="fill" style="display:block;width:${(v / max) * 100}%"></span></span><span class="num">${kg(v, d)}</span></div>`).join('');
  };

  // ------------------------------------------------------------------ render
  function render() {
    enrich();
    const R = st.rows, d = st.data, sm = summary();
    const { rub, total, pct } = sm;
    const noTrace = new Set(R.filter((r) => r.match === MATCH.none).map((r) => r.SERIAL)).size;
    const lots = new Set(rub.map((r) => r.RM + '|' + r.RMLOT)).size;
    const grns = new Set(rub.filter((r) => r.GRN).map((r) => r.GRN));
    const missGrn = [...grns].filter((g) => !st.register.has(g)).length;
    const cmpBatches = new Set(rub.filter((r) => r.CMPBATCH).map((r) => r.CMP + '|' + r.CMPBATCH)).size;

    $('#meta').innerHTML = `<span class="badge ${d.demo ? 'demo' : 'live'}">${d.demo ? 'DEMO DATA' : 'IFS LIVE'}</span>
      ${esc({ shipment: 'Shipment', order: 'Shop order', serial: 'Serial', po: 'Raw material PO' }[d.mode])} <b>${esc(d.ids.join(', '))}</b>
      · ${esc(d.generated.replace('T', ' ').slice(0, 19))}${d.cached ? ' (cached)' : ` · ${d.seconds}s`}`;

    const po = d.mode === 'po';
    const shipped = new Set(R.filter((r) => r.SHIP).map((r) => r.SKU + '|' + r.SERIAL)).size;
    $('#poNote').hidden = !po;
    if (po) {
      $('#poNote').innerHTML = `<b>Tyres built with rubber from PO ${esc(d.ids.join(', '))}.</b> Only the rubber received on ${d.ids.length > 1 ? 'these POs' : 'this PO'} is listed:
        quantities, rubber % and confirmations here are that PO's share, not the tyre's full rubber content. Trace a tyre serial or shipment for the complete picture.`;
    }
    $('#kpis').innerHTML = [
      [po ? 'Tyres using this PO' : 'Tyres', sm.tyres.toLocaleString()], ...(po ? [['Already shipped', shipped.toLocaleString()], ['Tyre SKUs', new Set(R.map((r) => r.SKU)).size]] : []),
      [po ? 'Rubber from this PO (kg)' : 'Natural rubber (kg)', kg(total, 2)],
      ['Compound batches', cmpBatches], ['RM lots', lots], ['GRNs', grns.size],
      ['EUDR GRN matched', pct.toFixed(1) + '%', pct >= 99.95 ? 'ok' : 'bad'],
      ['GRNs not in register', missGrn, missGrn ? 'bad' : 'ok'],
      ['Tyres without rubber trace', noTrace, noTrace ? 'bad' : 'ok'],
    ].map(([l, v, c]) => `<div class="kpi ${c || ''}"><div class="v">${v}</div><div class="l">${l}</div></div>`).join('');

    $('#byMat').innerHTML = bars(sumBy(rub, (r) => `${r.RMDESC || r.RM} · ${r.RM}`)) || '<div class="meta">No raw rubber found.</div>';
    $('#byCmp').innerHTML = bars(sumBy(rub, (r) => (r.CMP ? `${r.CMP} · ${r.CMPDESC || ''}` : '(compound not identified)'))) || '<div class="meta">No compound found.</div>';

    const ms = sumBy(R.filter((r) => r.RM), (r) => r.match);
    $('#matchBar').innerHTML = `<div class="stack">${ms.map(([m, v]) => `<span title="${esc(m)}" style="width:${(v / (total || 1)) * 100}%;background:${MATCH_COLOR[MATCH_CLASS[m]]}"></span>`).join('')}</div>
      <div class="legend">${ms.map(([m, v]) => `<div><i style="background:${MATCH_COLOR[MATCH_CLASS[m]]}"></i>${esc(m)}<span class="num">${kg(v, 1)} kg · ${((v / (total || 1)) * 100).toFixed(1)}%</span></div>`).join('')}
      ${noTrace ? `<div><i style="background:var(--na)"></i>${MATCH.none}<span class="num">${noTrace} tyres</span></div>` : ''}</div>`;

    const skuRows = [...new Set(R.map((r) => r.SKU))].sort().map((s) => {
      const x = R.filter((r) => r.SKU === s);
      const t = new Set(x.map((r) => r.SERIAL)).size;
      const k = x.reduce((a, r) => a + (r.KG || 0), 0);
      const w = x[0].SKUWT, per = t ? k / t : 0;
      return `<tr><td>${esc(s)}</td><td>${esc(x[0].SKUDESC || '—')}</td><td class="n">${w == null ? '—' : kg(w, 2)}</td><td class="n">${t}</td>
        <td class="n">${kg(k, 2)}</td><td class="n">${kg(per, 3)}</td><td class="n">${w ? ((per / w) * 100).toFixed(1) + '%' : '—'}</td></tr>`;
    }).join('');
    $('#bySku').innerHTML = `<div class="scroll" style="max-height:240px"><table class="t"><thead><tr><th>SKU</th><th>SKU description</th>
      <th class="n">Tyre net weight kg</th><th class="n">Tyres</th><th class="n">Rubber kg</th><th class="n">Rubber kg / tyre</th><th class="n">Rubber % of weight</th></tr></thead><tbody>${skuRows}</tbody></table></div>`;

    buildCompounds();
    renderCompounds();
    renderGrn();
    const sel = $('#fStatus'), cur = sel.value;
    sel.innerHTML = '<option value="">All match status</option>' + Object.values(MATCH).filter((m) => R.some((r) => r.match === m))
      .map((m) => `<option ${m === cur ? 'selected' : ''}>${esc(m)}</option>`).join('');
    st.page = 0;
    renderDetail();
    $('#result').hidden = false;
  }

  // ------------------------------------------------------------------ compound batches
  function buildCompounds() {
    const g = new Map();
    for (const r of st.rows) {
      if (!r.RM) continue;
      const k = `${r.CMP || ''}|${r.CMPBATCH || ''}|${r.MORDER || ''}`;
      const x = g.get(k) || { cmp: r.CMP, desc: r.CMPDESC, batch: r.CMPBATCH, order: r.MORDER, kg: 0, tyres: new Set(), lots: new Set(),
        mats: new Set(), grns: new Set(), pos: new Set(), match: new Set(), r };
      x.kg += r.KG; x.tyres.add(r.SKU + '|' + r.SERIAL); x.lots.add(r.RMLOT); x.mats.add(`${r.RM} ${r.RMDESC || ''}`.trim());
      if (r.GRN) x.grns.add(r.GRN);
      if (r.reg?.po || r.PO) x.pos.add(r.reg?.po || r.PO);
      x.match.add(r.match);
      g.set(k, x);
    }
    st.cmp = [...g.values()].sort((a, b) => b.kg - a.kg);
  }

  const pills = (set) => [...set].map((m) => `<span class="pill ${MATCH_CLASS[m]}">${esc(m)}</span>`).join(' ');

  function renderCompounds() {
    const q = $('#cmpQ').value.trim().toLowerCase();
    const list = st.cmp.filter((x) => !q || [x.cmp, x.desc, x.batch, x.order, ...x.lots, ...x.grns, ...x.pos, ...x.mats].some((v) => String(v ?? '').toLowerCase().includes(q)));
    $('#cmpCount').textContent = `${list.length.toLocaleString()} batch${list.length === 1 ? '' : 'es'}`;
    $('#cmpTable').innerHTML = `<thead><tr><th>Compound code</th><th>Compound description</th><th>Compound batch no</th><th>Mixing order</th>
      <th>Raw material</th><th>RM batch (ERP)</th><th>GRN</th><th>PO</th><th class="n">Tyres</th><th class="n">Rubber kg</th><th>EUDR GRN match</th></tr></thead><tbody>
      ${list.slice(0, 500).map((x) => `<tr><td>${esc(x.cmp || '—')}</td><td>${esc(x.desc || '')}</td>
        <td><a data-tree="${st.cmp.indexOf(x)}" title="Show genealogy">${esc(x.batch || '(no batch)')}</a></td><td>${esc(x.order || '')}</td>
        <td>${esc([...x.mats].join(', '))}</td><td>${esc([...x.lots].join(', '))}</td><td>${esc([...x.grns].join(', ') || '—')}</td>
        <td>${esc([...x.pos].join(', '))}</td><td class="n">${x.tyres.size}</td><td class="n">${kg(x.kg)}</td><td>${pills(x.match)}</td></tr>`).join('')}
      ${list.length > 500 ? `<tr><td colspan="11">Showing the 500 largest of ${list.length} – use the search or the Excel export.</td></tr>` : ''}</tbody>`;
  }

  function renderGrn() {
    $('#regSrc').textContent = st.regSource ? `register: ${st.regSource} (${st.register.size} GRNs)` : 'no EUDR GRN register loaded';
    const g = new Map();
    for (const r of st.rows) {
      if (!r.RM) continue;
      const k = r.GRN || '(none)';
      const x = g.get(k) || { grn: r.GRN, kg: 0, lots: new Set(), mats: new Set(), tyres: new Set(), cmps: new Set(), r };
      x.kg += r.KG; x.lots.add(r.RMLOT); x.mats.add(r.RMDESC || r.RM); x.tyres.add(r.SERIAL);
      if (r.CMPBATCH) x.cmps.add(r.CMPBATCH);
      g.set(k, x);
    }
    const list = [...g.values()].sort((a, b) => b.kg - a.kg);
    const few = (s) => { const a = [...s]; return a.length > 4 ? `${a.slice(0, 4).join(', ')} (+${a.length - 4})` : a.join(', '); };
    $('#grnTable').innerHTML = `<thead><tr><th>GRN No (Production)</th><th>Raw material</th><th>RM batch(es)</th><th>Compound batch(es)</th><th class="n">Tyres</th>
      <th class="n">Consumed kg</th><th>EUDR GRN Match</th><th>Posting date</th><th class="n">GRN qty kg</th><th>PO</th><th>Supplier</th></tr></thead><tbody>
      ${list.map((x) => {
        const reg = x.r.reg;
        return `<tr><td>${esc(x.grn || '—')}</td><td>${esc([...x.mats].join(', '))}</td><td>${esc([...x.lots].join(', '))}</td>
          <td title="${esc([...x.cmps].join(', '))}">${esc(few(x.cmps))}</td>
          <td class="n">${x.tyres.size}</td><td class="n">${kg(x.kg)}</td><td><span class="pill ${MATCH_CLASS[x.r.match]}">${esc(x.r.match)}</span></td>
          <td>${esc(reg?.date || '')}</td><td class="n">${reg ? kg(reg.qty) : ''}</td><td>${esc(reg?.po || x.r.PO || '')}</td>
          <td>${esc(reg ? `${reg.supp} ${reg.name}` : x.r.SUPPNAME ? `${x.r.SUPP} ${x.r.SUPPNAME} (IFS)` : '')}</td></tr>`;
      }).join('')}</tbody>`;
  }

  function renderDetail() {
    const q = $('#q').value.trim().toLowerCase(), f = $('#fStatus').value;
    st.view = st.rows.filter((r) => (!f || r.match === f) &&
      (!q || [r.SHIP, r.SKU, r.SKUDESC, r.SERIAL, r.PLOT, r.RM, r.RMDESC, r.RMLOT, r.CMP, r.CMPBATCH, r.GRN, r.PO].some((v) => String(v ?? '').toLowerCase().includes(q))));
    const pages = Math.max(1, Math.ceil(st.view.length / PAGE));
    st.page = Math.min(st.page, pages - 1);
    const part = st.view.slice(st.page * PAGE, (st.page + 1) * PAGE);
    $('#rowCount').textContent = `${st.view.length.toLocaleString()} rows`;
    $('#detail').innerHTML = `<thead><tr>${COLS.map(([h, , t]) => `<th class="${t ? 'n' : ''}">${esc(h)}</th>`).join('')}</tr></thead><tbody>
      ${part.map((r, i) => `<tr>${COLS.map(([h, fn, t]) => {
        const v = fn(r);
        if (h === 'Tire Serial number') return `<td><a data-serial="${esc(r.SERIAL)}" data-sku="${esc(r.SKU)}" data-ship="${esc(r.SHIP ?? '')}">${esc(v)}</a></td>`;
        if (h === 'Compound Batch No' && r.RM) return `<td><a data-row="${st.page * PAGE + i}" title="Show genealogy">${esc(v || '(no batch)')}</a></td>`;
        if (h === 'EUDR GRN Match') return `<td><span class="pill ${MATCH_CLASS[v]}">${esc(v)}</span></td>`;
        if (t === 'n3') return `<td class="n">${v == null ? '—' : kg(v)}</td>`;
        return `<td class="${t ? 'n' : ''}">${v == null || v === '' ? '—' : esc(v)}</td>`;
      }).join('')}</tr>`).join('')}</tbody>`;
    $('#pager').innerHTML = pages > 1 ? `<button type="button" data-p="-1" ${st.page ? '' : 'disabled'}>‹ Prev</button>
      <span>Page ${st.page + 1} / ${pages}</span><button type="button" data-p="1" ${st.page < pages - 1 ? '' : 'disabled'}>Next ›</button>` : '';
  }

  // ------------------------------------------------------------------ report header / register
  /** Registers the report on the server (report number + audit entry). Throws when the user may not export. */
  async function registerReport(type, extra = {}) {
    const sm = summary();
    return api('report', { body: {
      type, mode: st.data.mode, ids: st.data.ids, tyres: sm.tyres, rows: sm.rows, rubberKg: sm.total, matchedPct: sm.pct,
      register: st.regSource || '', dataGenerated: st.data.generated, demo: st.data.demo, ...extra,
    } });
  }

  const repLine = (rep) => (rep ? `Report No <b>${esc(rep.reportNo)}</b> · generated by ${esc(rep.generatedBy)} · ${esc(rep.generatedAt)}` : 'Preview – not yet issued');

  function reportHead(title, right, rep) {
    return `<div class="pc-head"><img class="pc-logo" src="${esc(logoUrl())}" alt="GRI">
      <div class="pc-title"><h2>${esc(title)}</h2><div class="pc-co">${esc(st.data.header?.companyName || S.company || '')}</div></div>
      <div class="pc-right">${right}<div class="pc-rep">${repLine(rep)}</div></div></div>`;
  }

  // ------------------------------------------------------------------ production confirmation (TVS layout)
  function confirmations() {
    const m = new Map();
    for (const r of st.rows) {
      const k = `${r.SHIP ?? ''}|${r.SKU}|${r.SERIAL}`;
      if (!m.has(k)) m.set(k, { head: r, lines: [] });
      if (r.RM) m.get(k).lines.push(r);
    }
    return [...m.values()];
  }

  const prodMaterial = (r) => (r.PLOT && r.PLOT !== '*' ? r.PLOT : r.SKU);

  function confJson(c) {
    const h = st.data.header, r = c.head;
    return {
      shipmentId: r.SHIP, sku: r.SKU, skuDescription: r.SKUDESC || '', tireWeightKg: r.SKUWT, tireSerialNo: r.SERIAL,
      productionDetails: {
        companyCode: h.companyCode, plant: h.plantCode, postingDate: r.PDATE,
        productionConfirmationNo: String(r.SERIAL), productionConfirmationYear: Number(r.PYEAR),
        productionMaterial: prodMaterial(r), productionMaterialDescription: r.SKUDESC || '', productionMaterialNetWeightKg: r.SKUWT,
        productionConfirmationQty: Number(r.PQTY || 1),
        rawMaterialConsumption: c.lines.map((l) => ({
          skuCode: l.RM, skuDescription: l.RMDESC || '', quantity: -Math.round(l.KG * 1000) / 1000,
          unitOfMeasurement: 'KG', sapBatch: l.RMLOT || '', compoundCode: l.CMP || '', compoundBatchNo: l.CMPBATCH || '',
          grnNumber: l.GRN || '', hsnCode: l.HSN || '', vendorBatchNo: l.VBATCH || '',
        })),
      },
    };
  }

  function confHtml(c, rep) {
    const h = st.data.header, r = c.head;
    const tot = c.lines.reduce((s, l) => s + Math.round(l.KG * 1000) / 1000, 0);
    const det = [
      ['Company Code', `${h.companyCode} <span class="note">(${esc(h.companyLabel)})</span>`],
      ['Plant', `${h.plantCode} <span class="note">(${esc(h.plantLabel)})</span>`],
      ['Posting Date', `${esc(r.PDATE)} <span class="note">(YYYY-MM-DD)</span>`],
      ['Confirmation No.', esc(r.SERIAL)], ['Confirmation Year', esc(r.PYEAR)],
      ['Production Material (Tyre SKU)', `${esc(r.SKU)}${r.PLOT && r.PLOT !== '*' ? ` <span class="note">(lot ${esc(r.PLOT)})</span>` : ''}`],
      ['Tyre Description', esc(r.SKUDESC || '—')],
      ['Tyre Net Weight (KG)', r.SKUWT == null ? '—' : `${kg(r.SKUWT)}${tot ? ` <span class="note">(natural rubber ${((tot / r.SKUWT) * 100).toFixed(1)}% of weight)</span>` : ''}`],
      ['Confirmation Qty (Finished)', Number(r.PQTY || 1).toFixed(3)],
      ['Shipment ID', esc(r.SHIP ?? '—')],
    ];
    return `<div class="pc">
      ${reportHead('PRODUCTION CONFIRMATION', `<div>Conf. No. <b>${esc(r.SERIAL)}</b></div>`, rep)}
      <h4>PRODUCTION DETAILS</h4>
      <table>${det.map(([a, b]) => `<tr><td class="lbl">${a}</td><td>${b}</td></tr>`).join('')}</table>
      <h4>RAW MATERIAL CONSUMPTION</h4>
      <table><thead><tr><th>#</th><th>Raw Material Code</th><th>Raw Material Description</th><th class="n">Consumption Quantity (KG)</th><th>UoM</th>
        <th>ERP Batch</th><th>Compound Code</th><th>Compound Batch No.</th><th>GRN Document Number</th><th>HSN Code</th><th>Vendor Batch No.</th><th>EUDR GRN</th></tr></thead>
      <tbody>${c.lines.map((l, i) => `<tr><td>${i + 1}</td><td>${esc(l.RM)}</td><td>${esc(l.RMDESC)}</td><td class="n">${kg(-l.KG)}</td><td>KG</td>
        <td>${esc(l.RMLOT)}</td><td>${esc(l.CMP || '')}</td><td>${esc(l.CMPBATCH || '')}</td><td>${esc(l.GRN || '')}</td><td>${esc(l.HSN || '')}</td>
        <td>${esc(l.VBATCH || '')}</td><td>${esc(l.match)}</td></tr>`).join('')
        || '<tr><td colspan="12">No raw-rubber consumption traced for this tyre.</td></tr>'}</tbody>
      <tfoot><tr><td colspan="3">TOTAL CONSUMPTION</td><td class="n">${kg(-tot)}</td><td>KG</td><td colspan="7"></td></tr></tfoot></table>
      <div class="tr-info">Tyre shop order ${esc(r.TORDER || '')} · data from ${st.data.demo ? 'DEMO DATA' : 'IFS'} at ${esc(st.data.generated.slice(0, 19).replace('T', ' '))}
        · GRN register: ${esc(st.regSource || 'none')}${st.data.mode === 'po' ? ` · <b>PO trace: only rubber received on PO ${esc(st.data.ids.join(', '))} is listed</b>` : ''}</div>
    </div>`;
  }

  function openConf(ship, sku, serial) {
    const c = confirmations().find((x) => String(x.head.SHIP ?? '') === ship && x.head.SKU === sku && String(x.head.SERIAL) === serial);
    if (!c) return;
    st.conf = c;
    $('#confTitle').textContent = `Production confirmation · ${serial}`;
    $('#confBody').innerHTML = confHtml(c, null);
    $('#conf').showModal();
    api('log', { body: { event: 'CONFIRMATION_VIEWED', target: serial, detail: { sku, shipment: ship } } }).catch(() => {});
  }

  function printDoc(title, body) {
    const w = window.open('', '_blank');
    if (!w) { alert('Allow pop-ups to print the report.'); return; }
    const css = [...document.styleSheets].map((s) => { try { return [...s.cssRules].map((r) => r.cssText).join('\n'); } catch { return ''; } }).join('\n');
    w.document.write(`<!doctype html><html><head><meta charset="utf-8"><title>${esc(title)}</title><style>${css}
      body{background:#fff;margin:0;padding:12px} .pc{page-break-after:always;padding:0;margin-bottom:24px} .pc:last-child{page-break-after:auto}
      @page{size:A4 landscape;margin:10mm} .sum td,.sum th{border:1px solid #b9c6bf;padding:4px 8px;font:12px Arial}</style></head>
      <body>${body}<script>window.onload=()=>setTimeout(()=>window.print(),300)<\/script></body></html>`);
    w.document.close();
  }

  // ------------------------------------------------------------------ compound genealogy tree
  async function openTree(r, focus) {
    if (!r || !r.TORDER) return;
    $('#treeTitle').textContent = `Compound genealogy · tyre order ${r.TORDER}`;
    $('#treeBody').innerHTML = '<div class="status">Reading the genealogy from IFS…</div>';
    if (!$('#tree').open) $('#tree').showModal();
    const p = { order: r.TORDER, rel: r.TREL || '*', seq: r.TSEQ || '*' };
    if (st.data.demo) p.demo = '1';
    try {
      const t = await api('tree', { params: p });
      st.tree = { data: t, row: r, focus: focus || null };
      renderTree(false);
    } catch (err) {
      $('#treeBody').innerHTML = `<div class="status err">Genealogy failed: ${esc(err.message)}</div>`;
    }
  }

  /** edges -> nested nodes; a node is one consumed part+lot, its children are what the order that made that lot consumed. */
  function buildTree(edges, rootOrd) {
    const byOrd = new Map();
    for (const e of edges) { if (!byOrd.has(e.ORD)) byOrd.set(e.ORD, []); byOrd.get(e.ORD).push(e); }
    let count = 0;
    const node = (e, path) => {
      count++;
      const kids = e.SRCORD && byOrd.has(e.SRCORD) && !path.includes(e.SRCORD) && count < 6000
        ? byOrd.get(e.SRCORD).map((c) => node(c, [...path, e.SRCORD])) : [];
      const n = { e, kids, rubber: e.ISRUBBER === 'Y' || kids.some((k) => k.rubber) };
      n.kids.sort((a, b) => Number(b.rubber) - Number(a.rubber) || Number(b.e.QTY) - Number(a.e.QTY));
      return n;
    };
    const roots = (byOrd.get(rootOrd) || []).map((e) => node(e, [rootOrd]));
    roots.sort((a, b) => Number(b.rubber) - Number(a.rubber) || Number(b.e.QTY) - Number(a.e.QTY));
    return { roots, truncated: count >= 6000 };
  }

  function renderTree(forPrint, rep) {
    const { data: t, row: r, focus } = st.tree;
    const all = $('#treeAll').checked, { roots, truncated } = buildTree(t.edges, t.order);
    const rmInfo = new Map();
    for (const x of st.rows) if (x.RM && !rmInfo.has(x.RM + '|' + x.RMLOT)) rmInfo.set(x.RM + '|' + x.RMLOT, x);
    const hit = (e) => focus && ((focus.cmp && e.PART === focus.cmp && String(focus.batch || '').split(', ').includes(e.LOT)) || (focus.rm && e.PART === focus.rm && e.LOT === focus.lot));
    const line = (n) => {
      const e = n.e, isNr = e.ISRUBBER === 'Y', info = isNr ? rmInfo.get(e.PART + '|' + e.LOT) : null;
      return `<span class="tag ${isNr ? 't-nr' : n.kids.length ? 't-cmp' : 't-oth'}">${isNr ? 'Raw rubber' : esc(e.FAMILY || 'Material')}</span>
        <b>${esc(e.PART)}</b> ${esc(e.PARTDESC || '')} <span class="tl">batch</span> <code>${esc(e.LOT)}</code>
        <span class="tq">${kg(e.QTY, 4)} ${esc(e.UOM || '')}</span>${e.SRCORD && n.kids.length ? ` <span class="tl">made by order ${esc(e.SRCORD)}</span>` : ''}
        ${info ? ` <span class="tl">GRN ${esc(info.GRN || '—')} · PO ${esc(info.reg?.po || info.PO || '—')} · ${esc(info.reg?.name || info.SUPPNAME || '')}</span> <span class="pill ${MATCH_CLASS[info.match]}">${esc(info.match)}</span>` : ''}`;
    };
    const draw = (n) => {
      if (!all && !n.rubber) return '';
      const cls = `tn${n.rubber ? ' rub' : ''}${hit(n.e) ? ' hit' : ''}`;
      const kids = n.kids.map(draw).join('');
      return kids ? `<li><details ${n.rubber || forPrint ? 'open' : ''}><summary class="${cls}">${line(n)}</summary><ul>${kids}</ul></details></li>`
        : `<li><div class="${cls}">${line(n)}</div></li>`;
    };
    const nr = t.edges.filter((e) => e.ISRUBBER === 'Y');
    const nrKg = nr.reduce((s, e) => s + Number(e.QTY), 0);
    const hidden = all ? 0 : roots.filter((n) => !n.rubber).length;
    const body = roots.map(draw).join('');
    const html = `<div class="pc gene">
      ${reportHead('COMPOUND GENEALOGY', `<div>Tyre shop order <b>${esc(t.order)}</b></div>`, rep)}
      <table><tr><td class="lbl">Tyre SKU</td><td>${esc(r.SKU)} <span class="note">${esc(r.SKUDESC || '')}</span></td>
        <td class="lbl">Tyre net weight (KG)</td><td>${r.SKUWT == null ? '—' : kg(r.SKUWT)}</td></tr>
      <tr><td class="lbl">Natural rubber in one tyre (KG)</td><td>${kg(nrKg)}${r.SKUWT ? ` <span class="note">(${((nrKg / r.SKUWT) * 100).toFixed(1)}% of weight)</span>` : ''}</td>
        <td class="lbl">Raw rubber batches / shop orders in tree</td><td>${new Set(nr.map((e) => e.PART + '|' + e.LOT)).size} / ${new Set(t.edges.map((e) => e.ORD)).size}</td></tr></table>
      <h4>GENEALOGY – quantities are per ONE tyre${all ? '' : ' · rubber path only'}</h4>
      <ul class="tree"><li><div class="tn rub root"><span class="tag t-tyre">Tyre</span> <b>${esc(r.SKU)}</b> ${esc(r.SKUDESC || '')}
        <span class="tl">shop order ${esc(t.order)}</span></div><ul>${body || '<li><div class="tn">No raw rubber found below this order.</div></li>'}</ul></li></ul>
      ${hidden ? `<div class="tr-info">${hidden} non-rubber material branch${hidden === 1 ? '' : 'es'} hidden – tick "Show all materials".</div>` : ''}
      ${truncated ? '<div class="tr-info">Tree truncated at 6,000 nodes.</div>' : ''}
      <div class="tr-info">Data from ${t.demo ? 'DEMO DATA' : 'IFS'} at ${esc(t.generated.slice(0, 19).replace('T', ' '))}${t.cached ? ' (cached)' : ''}</div></div>`;
    if (forPrint) return html;
    $('#treeBody').innerHTML = html;
    $('#treeBody .hit')?.scrollIntoView({ block: 'center' });
    return html;
  }

  // ------------------------------------------------------------------ exports
  const fileBase = () => `EUDR_Trace_${st.data.mode}_${st.data.ids.join('-').slice(0, 60)}_${st.data.generated.slice(0, 10)}`;
  const table = (cols, rows) => [cols.map((c) => c[0]), ...rows.map((r) => cols.map(([, fn]) => fn(r) ?? ''))];
  const fail = (err) => { if (!err.auth) alert('Report not generated: ' + err.message); };

  async function exportCsv() {
    try {
      const name = fileBase() + '.csv';
      await registerReport('CSV', { fileName: name });
      const q = (v) => (/[",\n;]/.test(String(v)) ? `"${String(v).replace(/"/g, '""')}"` : String(v));
      // long numeric IDs as text so Excel keeps all digits
      const txt = (v) => (/^\d{11,}$/.test(String(v)) ? `="${v}"` : q(v));
      const csv = table(COLS, st.rows).map((r) => r.map((v, i) => (i === 0 ? q(v) : txt(v))).join(',')).join('\r\n');
      download(name, '﻿' + csv, 'text/csv;charset=utf-8');
    } catch (err) { fail(err); }
  }

  async function exportJson() {
    try {
      const name = fileBase() + '.json';
      const rep = await registerReport('JSON', { fileName: name });
      const confs = confirmations();
      const sm = summary(), rub = sm.rub;
      const out = {
        reportType: 'EUDR Material Traceability', reportNo: rep.reportNo, generatedBy: rep.generatedBy,
        mode: st.data.mode, ids: st.data.ids, generatedAt: st.data.generated,
        dataSource: st.data.demo ? 'DEMO' : 'IFS', grnRegister: st.regSource || null,
        summary: {
          tyres: confs.length, naturalRubberKg: Math.round(sm.total * 1000) / 1000,
          rmLots: new Set(rub.map((r) => r.RM + '|' + r.RMLOT)).size, grns: new Set(rub.filter((r) => r.GRN).map((r) => r.GRN)).size,
          compoundBatches: new Set(rub.filter((r) => r.CMPBATCH).map((r) => r.CMP + '|' + r.CMPBATCH)).size,
          grnMatchedKg: Math.round(sm.okKg * 1000) / 1000,
        },
        productionConfirmations: confs.map(confJson),
      };
      download(name, JSON.stringify(out, null, 2), 'application/json');
    } catch (err) { fail(err); }
  }

  let xlsxLoading = null;
  function loadXlsx() {
    if (window.XLSX) return Promise.resolve();
    xlsxLoading ||= new Promise((ok, no) => {
      const s = document.createElement('script');
      s.src = 'https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js';
      s.onload = ok; s.onerror = () => { xlsxLoading = null; no(new Error('Excel library could not load (offline?)')); };
      document.head.appendChild(s);
    });
    return xlsxLoading;
  }

  async function exportXlsx() {
    const btn = $('#dlXlsx'); btn.disabled = true;
    try {
      try { await loadXlsx(); } catch (e) { alert(e.message + '\nDownloading CSV instead.'); await exportCsv(); return; }
      const name = fileBase() + '.xlsx';
      const rep = await registerReport('XLSX', { fileName: name });
      const X = window.XLSX, wb = X.utils.book_new();
      const sheet = (aoa, widths) => { const ws = X.utils.aoa_to_sheet(aoa); ws['!cols'] = widths.map((w) => ({ wch: w })); ws['!autofilter'] = { ref: ws['!ref'] }; return ws; };
      // IDs stay text, quantities numbers
      const asText = (aoa, numericCols) => aoa.map((r, i) => (i ? r.map((v, j) => (numericCols.includes(j) || v === '' ? v : String(v))) : r));
      const nIdx = COLS.map((c, i) => (c[2] ? i : -1)).filter((i) => i >= 0);
      X.utils.book_append_sheet(wb, sheet(asText(table(COLS, st.rows), nIdx), COLS.map(([h]) => Math.max(12, h.length + 2))), 'EUDR Traceability');
      const g = new Map();
      for (const r of st.rows) if (r.RM) {
        const k = r.GRN || '(none)';
        const x = g.get(k) || [k, r.RM, r.RMDESC, new Set(), new Set(), 0, r.match, r.reg?.date || '', r.reg ? r.reg.qty : '', r.reg?.po || r.PO || '', r.reg?.supp || r.SUPP || '', r.reg?.name || r.SUPPNAME || ''];
        x[3].add(r.RMLOT); if (r.CMPBATCH) x[4].add(r.CMPBATCH); x[5] += r.KG; g.set(k, x);
      }
      const grn = [['GRN No', 'Raw Material Code', 'Raw Material Description', 'RM Batches (ERP)', 'Compound Batches', 'Consumed KG', 'EUDR GRN Match', 'GRN Posting Date', 'GRN Qty KG', 'PO No', 'Supplier ID', 'Supplier Name'],
        ...[...g.values()].map((x) => { x[3] = [...x[3]].join(', '); x[4] = [...x[4]].join(', '); x[5] = Math.round(x[5] * 1000) / 1000; return x; })];
      X.utils.book_append_sheet(wb, sheet(grn, [14, 18, 26, 28, 34, 12, 22, 14, 12, 12, 12, 28]), 'GRN Summary');
      const cmp = [['Compound Code', 'Compound Description', 'Compound Batch No', 'Mixing Order', 'Raw Materials', 'RM Batches (ERP)', 'GRNs', 'POs', 'Tyres', 'Rubber KG', 'EUDR GRN Match'],
        ...st.cmp.map((x) => [x.cmp || '', x.desc || '', x.batch || '', x.order || '', [...x.mats].join(', '), [...x.lots].join(', '), [...x.grns].join(', '),
          [...x.pos].join(', '), x.tyres.size, Math.round(x.kg * 1000) / 1000, [...x.match].join(' / ')])];
      X.utils.book_append_sheet(wb, sheet(cmp, [16, 28, 26, 16, 30, 28, 24, 16, 8, 12, 24]), 'Compound Batches');
      const skus = [['SKU', 'SKU Description', 'Tyre Net Weight KG', 'Tyres', 'Rubber KG', 'Rubber KG per Tyre', 'Rubber % of Weight'],
        ...[...new Set(st.rows.map((r) => r.SKU))].sort().map((s) => {
          const x = st.rows.filter((r) => r.SKU === s), t = new Set(x.map((r) => r.SERIAL)).size, k = x.reduce((a, r) => a + (r.KG || 0), 0), w = x[0].SKUWT;
          return [s, x[0].SKUDESC || '', w ?? '', t, Math.round(k * 1000) / 1000, t ? Math.round((k / t) * 1000) / 1000 : '', w && t ? Math.round((k / t / w) * 1000) / 10 : ''];
        })];
      X.utils.book_append_sheet(wb, sheet(skus, [14, 40, 18, 8, 12, 18, 18]), 'SKU Summary');
      const det = [['Shipment ID', 'SKU', 'Tire Serial number', ...EXTRA.map((e) => e[0])], ...st.rows.map((r) => [r.SHIP ?? '', r.SKU, String(r.SERIAL), ...EXTRA.map(([, fn]) => fn(r) ?? '')])];
      X.utils.book_append_sheet(wb, sheet(det, [12, 12, 16, 18, 10, 12, 26, 12, 14, 16, 22, 16, 26, 10]), 'Genealogy Detail');
      X.utils.book_append_sheet(wb, X.utils.aoa_to_sheet([[st.data.header?.companyName || 'GRI'], ['EUDR Material Traceability'], ['Report No', rep.reportNo],
        ['Generated by', rep.generatedBy], ['Generated at', rep.generatedAt], ['Mode', st.data.mode], ['IDs', st.data.ids.join(', ')],
        ['IFS data read at', st.data.generated], ['Data source', st.data.demo ? 'DEMO' : 'IFS'], ['GRN register', st.regSource || 'none']]), 'Run Info');
      X.writeFile(wb, name);
    } catch (err) { fail(err); } finally { btn.disabled = false; }
  }

  async function printAll() {
    try {
      const rep = await registerReport('PDF_ALL', { fileName: fileBase() + '.pdf' });
      const confs = confirmations();
      const sm = summary();
      const sum = sumBy(sm.rub, (r) => `${r.GRN || '—'}|${r.RMDESC || r.RM}|${r.match}`);
      const cmpRows = st.cmp.slice(0, 400).map((x) => `<tr><td>${esc(x.cmp || '—')}</td><td>${esc(x.desc || '')}</td><td>${esc(x.batch || '')}</td>
        <td>${esc([...x.mats].join(', '))}</td><td>${esc([...x.lots].join(', '))}</td><td>${esc([...x.grns].join(', '))}</td><td class="n">${kg(x.kg)}</td></tr>`).join('');
      const head = `<div class="pc">
        ${reportHead(`EUDR TRACEABILITY – ${st.data.mode.toUpperCase()} ${st.data.ids.join(', ')}`,
          `<div>${confs.length} tyres · ${kg(sm.total, 2)} kg NR · ${sm.pct.toFixed(1)}% GRN matched${st.data.demo ? ' · DEMO' : ''}</div>`, rep)}
        <h4>GRN SUMMARY</h4><table><thead><tr><th>GRN</th><th>Raw Material</th><th class="n">Consumed KG</th><th>EUDR GRN Match</th></tr></thead>
        <tbody>${sum.map(([k, v]) => { const [g, m, s] = k.split('|'); return `<tr><td>${esc(g)}</td><td>${esc(m)}</td><td class="n">${kg(v)}</td><td>${esc(s)}</td></tr>`; }).join('')}</tbody></table>
        <h4>COMPOUND BATCHES</h4><table><thead><tr><th>Compound Code</th><th>Compound Description</th><th>Compound Batch No.</th><th>Raw Material</th>
          <th>RM Batch (ERP)</th><th>GRN</th><th class="n">Rubber KG</th></tr></thead><tbody>${cmpRows}</tbody></table></div>`;
      printDoc(`${fileBase()}_${rep.reportNo}`, head + confs.map((c) => confHtml(c, rep)).join(''));
    } catch (err) { fail(err); }
  }

  // ------------------------------------------------------------------ run
  async function run(e) {
    e?.preventDefault();
    const mode = document.querySelector('input[name=mode]:checked').value, ids = $('#ids').value.trim();
    if (!ids) return;
    const btn = $('#runBtn'); btn.disabled = true;
    $('#status').className = 'status';
    $('#status').textContent = 'Tracing genealogy in IFS… (large shipments take a few minutes)';
    const p = { mode, ids };
    if ($('#fresh').checked) p.fresh = '1';
    const demo = new URLSearchParams(location.search).get('demo');
    if (demo) p.demo = '1';
    try {
      const body = await api('trace', { params: p });
      st.data = body;
      history.replaceState(null, '', `?mode=${mode}&ids=${encodeURIComponent(ids)}${demo ? '&demo=1' : ''}`);
      $('#status').textContent = body.rows.length ? '' : mode === 'po' ? `No tyres found that used rubber from PO ${ids} (check the PO number, or the rubber is not consumed yet).` : `No tyre serials found for ${mode} ${ids}.`;
      if (body.rows.length) render(); else $('#result').hidden = true;
    } catch (err) {
      $('#status').className = 'status err';
      $('#status').textContent = err.auth ? 'Sign in, then run the trace again.' : 'Trace failed: ' + err.message;
    } finally { btn.disabled = false; }
  }

  // ------------------------------------------------------------------ wiring
  const PH = { shipment: 'Shipment ID, e.g. 15623 (comma for several)', order: 'Tyre shop order, e.g. 122591', serial: 'Tyre serial no(s), comma separated',
    po: 'Raw material PO, e.g. R7402' };
  document.querySelectorAll('input[name=mode]').forEach((r) => r.addEventListener('change', () => { $('#ids').placeholder = PH[r.value]; }));
  $('#runForm').addEventListener('submit', run);
  $('#q').addEventListener('input', () => { st.page = 0; renderDetail(); });
  $('#cmpQ').addEventListener('input', renderCompounds);
  $('#fStatus').addEventListener('change', () => { st.page = 0; renderDetail(); });
  $('#pager').addEventListener('click', (e) => { const b = e.target.closest('button[data-p]'); if (b) { st.page += Number(b.dataset.p); renderDetail(); } });
  $('#detail').addEventListener('click', (e) => {
    const a = e.target.closest('a[data-serial]'); if (a) { openConf(a.dataset.ship, a.dataset.sku, a.dataset.serial); return; }
    const b = e.target.closest('a[data-row]');
    if (b) { const r = st.view[Number(b.dataset.row)]; openTree(r, { cmp: r.CMP, batch: r.CMPBATCH, rm: r.RM, lot: r.RMLOT }); }
  });
  $('#cmpTable').addEventListener('click', (e) => {
    const a = e.target.closest('a[data-tree]'); if (!a) return;
    const x = st.cmp[Number(a.dataset.tree)]; openTree(x.r, { cmp: x.cmp, batch: x.batch });
  });
  $('#dlCsv').addEventListener('click', exportCsv);
  $('#dlJson').addEventListener('click', exportJson);
  $('#dlXlsx').addEventListener('click', exportXlsx);
  $('#printAll').addEventListener('click', printAll);
  $('#confClose').addEventListener('click', () => $('#conf').close());
  $('#confTree').addEventListener('click', () => openTree(st.conf.head, null));
  $('#confPrint').addEventListener('click', async () => {
    try {
      const rep = await registerReport('PDF_CONFIRMATION', { fileName: `PROD_CONF_${st.conf.head.SERIAL}.pdf`, serial: st.conf.head.SERIAL });
      printDoc(`PROD_CONF_${st.conf.head.SERIAL}_${rep.reportNo}`, confHtml(st.conf, rep));
    } catch (err) { fail(err); }
  });
  $('#confJson').addEventListener('click', async () => {
    try {
      const name = `PROD_CONF_${st.conf.head.SERIAL}.json`;
      await registerReport('JSON_CONFIRMATION', { fileName: name, serial: st.conf.head.SERIAL });
      download(name, JSON.stringify({ productionDetails: confJson(st.conf).productionDetails }, null, 2), 'application/json');
    } catch (err) { fail(err); }
  });
  $('#treeClose').addEventListener('click', () => $('#tree').close());
  $('#treeAll').addEventListener('change', () => st.tree && renderTree(false));
  $('#treeExpand').addEventListener('click', () => document.querySelectorAll('#treeBody details').forEach((d) => { d.open = true; }));
  $('#treePrint').addEventListener('click', async () => {
    if (!st.tree) return;
    try {
      const o = st.tree.data.order;
      const rep = await registerReport('PDF_COMPOUND', { fileName: `EUDR_Compound_Genealogy_${o}.pdf`, serial: o });
      printDoc(`EUDR_Compound_Genealogy_${o}_${rep.reportNo}`, renderTree(true, rep));
    } catch (err) { fail(err); }
  });
  $('#regTpl').addEventListener('click', () => download('EUDR_GRN_register_template.csv', '﻿GRN No,Posting Date,Qty KG,PO No,Supplier ID,Supplier Name\r\n', 'text/csv'));
  $('#regFile').addEventListener('change', async (e) => {
    const f = e.target.files[0]; if (!f) return;
    try {
      const text = await f.text();
      const n = loadRegister(text, f.name);
      st.regCsv = { text, name: f.name };
      $('#regSave').hidden = S.user?.role !== 'admin';
      api('log', { body: { event: 'REGISTER_LOADED_LOCAL', target: f.name, detail: { grns: n, bytes: f.size } } }).catch(() => {});
      if (st.data) render();
    } catch (err) { alert(err.message); }
    e.target.value = '';
  });
  $('#regSave').addEventListener('click', async () => {
    if (!st.regCsv || !confirm(`Save "${st.regCsv.name}" as the GRN register for all users? The current server file is kept as a backup.`)) return;
    try {
      const r = await api('admin.register', { body: { csv: st.regCsv.text, source: st.regCsv.name } });
      $('#regSave').hidden = true;
      alert(`Saved – ${r.rows} register rows.`);
    } catch (err) { if (!err.auth) alert('Not saved: ' + err.message); }
  });

  boot(async (first) => {
    if (!first) return;                       // signed in again after a time-out: keep what is on screen
    const qs = new URLSearchParams(location.search);
    try {
      const g = await api('grn', { params: qs.get('demo') ? { demo: '1' } : {} });
      if (g.csv) loadRegister(g.csv, g.source);
    } catch { /* register optional */ }
    if (qs.get('mode')) { const r = document.querySelector(`input[name=mode][value="${qs.get('mode')}"]`); if (r) { r.checked = true; $('#ids').placeholder = PH[r.value]; } }
    if (qs.get('ids')) { $('#ids').value = qs.get('ids'); run(); }
  });
})();
