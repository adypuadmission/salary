/* ADYPU Payroll – Pre-Run Review pop-up: review → edit → confirm → final salary sheet */
(function ($) {
  'use strict';
  var C = window.RV_CFG; if (!C) return;
  var S = { base: null, d: null, edits: {}, why: {}, tab: 'overview', flt: 'all', q: '', step: 1, limit: 150, open: {}, busy: false, ticks: {} };
  var $m = $('#rvModal'), $b = $('#rvBody'), $f = $('#rvFoot');
  var NF = new Intl.NumberFormat('en-IN', { maximumFractionDigits: 0 });
  function inr(n) { return '₹' + NF.format(Math.round(+n || 0)); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function nEdits() { return Object.keys(S.edits).length; }
  function byId(d) { var o = {}; (d ? d.rows : []).forEach(function (r) { o[r.id] = r; }); return o; }
  var BASE = {};

  function api(data) {
    var fd = new FormData(); fd.append('_csrf', C.csrf); fd.append('month', C.month);
    for (var k in data) fd.append(k, data[k]);
    return fetch('review.php?month=' + C.month, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) {
      return r.json().catch(function () { throw new Error('Server error (' + r.status + ')'); }).then(function (j) { if (j.error) throw new Error(j.error); return j; });
    });
  }
  function payloadEdits() { var o = {}; Object.keys(S.edits).forEach(function (id) { o[id] = $.extend({}, S.edits[id]); if (S.why[id]) o[id]._why = S.why[id]; }); return JSON.stringify(o); }

  function openReview() {
    S.step = 1; S.tab = 'overview'; S.edits = {}; S.why = {}; S.ticks = {}; S.flt = 'all'; S.q = '';
    $('.rv-mon').text('· ' + C.label); $m.modal('show'); steps();
    $b.html('<div class="rv-loading"><div class="rv-spin"></div>Calculating every salary for a dry run… nothing is saved yet.</div>'); $f.html('');
    fetch('review.php?json=1&month=' + C.month, { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      if (d.error) throw new Error(d.error); S.base = d; S.d = d; BASE = byId(d); render();
    }).catch(function (e) { $b.html('<div class="rv-alert fail m-4">' + esc(e.message) + '</div>'); });
  }
  function steps() {
    var cur = S.step === 1 && nEdits() ? 2 : S.step;
    $('.rv-steps li').each(function () { var s = +$(this).data('s'); $(this).toggleClass('on', s === cur).toggleClass('done', s < cur); });
  }

  /* ---------------------------------------------------------------- render */
  function render() { steps(); if (S.step === 3) return renderConfirm(); if (S.step === 4) return; $b.html(kpis() + tabs() + '<div id="rvPane"></div>'); pane(); foot(); }
  function ring(score) {
    var col = score >= 85 ? '#28a745' : score >= 60 ? '#F89621' : '#dc3545', c = 2 * Math.PI * 26;
    return '<svg viewBox="0 0 62 62"><circle cx="31" cy="31" r="26" fill="none" stroke="#eee" stroke-width="7"/><circle cx="31" cy="31" r="26" fill="none" stroke="' + col + '" stroke-width="7" stroke-linecap="round" stroke-dasharray="' + (c * score / 100) + ' ' + c + '"/>' +
      '<text x="31" y="36" text-anchor="middle" transform="rotate(90 31 31)" font-size="15" font-weight="800" fill="' + col + '">' + score + '</text></svg>';
  }
  function delta(now, prev) {
    if (!prev) return '<span class="s">no data for last month</span>';
    var p = (now - prev) / prev * 100; return '<span class="' + (p >= 0 ? 'rv-up' : 'rv-down') + '">' + (p >= 0 ? '▲' : '▼') + ' ' + Math.abs(p).toFixed(1) + '%</span> <span class="s">vs ' + inr(prev) + '</span>';
  }
  function kpis() {
    var t = S.d.totals, p = S.d.prev, ck = S.d.checks, b = S.base.totals, dn = t.net - b.net;
    return '<div class="rv-kpis">' +
      '<div class="rv-k rv-ring" style="--c:' + (ck.score >= 85 ? '#28a745' : ck.score >= 60 ? '#F89621' : '#dc3545') + '">' + ring(ck.score) + '<div class="t"><b>Readiness</b>' + ck.fail + ' blocking · ' + ck.warn + ' to check</div></div>' +
      k('Staff to be paid', NF.format(t.n), (p ? (t.n - p.n >= 0 ? '+' : '') + (t.n - p.n) + ' vs last month' : ''), '#3c8dbc', 'n') +
      k('Gross earned', inr(t.gross), 'LOP saved ' + inr(t.lop_amt), '#7F1F5D', 'gross') +
      k('Deductions', inr(t.ded), 'TDS ' + inr(t.tds) + ' · PF ' + inr(t.pf), '#6f42c1', 'ded') +
      k('Net payout', inr(t.net), delta(t.net, p && p.net) + (nEdits() ? '<br><b style="color:#b26200">' + (dn >= 0 ? '+' : '−') + inr(Math.abs(dn)) + ' from your edits</b>' : ''), '#28a745', 'net') +
      k('Cost to university', inr(t.gross + t.erpf), 'incl. employer PF ' + inr(t.erpf), '#F89621', 'ctc') +
      k('On hold', t.hold_n, t.hold_n ? inr(t.hold_amt) + ' kept back' : 'none', t.hold_n ? '#dc3545' : '#999', 'hold') + '</div>';
  }
  function k(l, v, s, c, key) { return '<div class="rv-k" data-k="' + key + '" style="--c:' + c + '"><div class="l">' + l + '</div><div class="v">' + v + '</div><div class="s">' + s + '</div></div>'; }
  function tabs() {
    var ck = S.d.checks, n = S.d.rows.length;
    var T = [['overview', '<i class="fas fa-th-large"></i> Overview', ''], ['staff', '<i class="fas fa-users"></i> All staff (editable)', n],
      ['checks', '<i class="fas fa-clipboard-check"></i> Pre-flight checks', ck.fail ? '<span class="bd red">' + ck.fail + '</span>' : ck.warn || ''],
      ['changes', '<i class="fas fa-pen"></i> My changes', nEdits() || ''], ['rules', '<i class="fas fa-sliders-h"></i> Rules & data sources', '']];
    return '<div class="rv-tabs">' + T.map(function (x) { return '<button class="rv-tab' + (S.tab === x[0] ? ' on' : '') + '" data-tab="' + x[0] + '">' + x[1] + (x[2] !== '' && String(x[2]).indexOf('<span') === 0 ? x[2] : x[2] ? '<span class="bd">' + x[2] + '</span>' : '') + '</button>'; }).join('') + '</div>';
  }
  function pane() { var h = { overview: pOverview, staff: pStaff, checks: pChecks, changes: pChanges, rules: pRules }[S.tab](); $('#rvPane').html(h); if (S.tab === 'staff') bodyRows(); }

  function chkRow(c) {
    var ic = { ok: 'fa-check-circle', warn: 'fa-exclamation-triangle', fail: 'fa-times-circle', info: 'fa-info-circle' }[c.s];
    return '<div class="rv-chk s-' + c.s + '"><i class="fas ' + ic + '"></i><div><b>' + esc(c.t) + '</b><div class="d">' + esc(c.d) + '</div></div>' + (c.link && c.s !== 'ok' ? '<a href="' + esc(c.link) + '" target="_blank">Open <i class="fas fa-external-link-alt"></i></a>' : '') + '</div>';
  }
  function pOverview() {
    var d = S.d, items = d.checks.items.slice().sort(function (a, b) { var o = { fail: 0, warn: 1, info: 2, ok: 3 }; return o[a.s] - o[b.s]; });
    var top = items.filter(function (c) { return c.s !== 'ok'; }).slice(0, 7);
    var max = 0; $.each(d.schools, function (_, s) { max = Math.max(max, s.net); });
    var bars = ''; $.each(d.schools, function (nm, s) {
      var ch = s.prev ? (s.net - s.prev) / s.prev * 100 : null;
      bars += '<div class="rv-bar"><div class="text-truncate" title="' + esc(nm) + '">' + esc(nm.replace('School Of ', '')) + ' <small class="text-muted">· ' + s.n + '</small></div><div class="tr"><span style="width:' + (max ? s.net / max * 100 : 0) + '%"></span></div><div class="n">' + inr(s.net) +
        '<small>' + (ch == null ? 'new' : '<span class="' + (ch >= 0 ? 'rv-up' : 'rv-down') + '">' + (ch >= 0 ? '+' : '') + ch.toFixed(1) + '%</span>') + '</small></div></div>';
    });
    var movers = d.rows.filter(function (r) { return r.delta != null && Math.abs(r.delta) >= 1; }).sort(function (a, b) { return Math.abs(b.delta) - Math.abs(a.delta); }).slice(0, 6);
    var ch = d.changes, people = '';
    if (ch.joiners.length) people += '<div class="mb-2"><b class="text-success"><i class="fas fa-user-plus"></i> Joined (' + ch.joiners.length + ')</b><br>' + ch.joiners.slice(0, 12).map(function (x) { return '<span class="rv-pill">' + esc(x) + '</span>'; }).join('') + '</div>';
    if (ch.leavers.length) people += '<div class="mb-2"><b class="text-danger"><i class="fas fa-user-minus"></i> Not in payroll now (' + ch.leavers.length + ')</b><br>' + ch.leavers.slice(0, 12).map(function (x) { return '<span class="rv-pill">' + esc(x) + '</span>'; }).join('') + '</div>';
    if (ch.structure.length) people += '<div><b style="color:#7F1F5D"><i class="fas fa-exchange-alt"></i> Salary structure changed (' + ch.structure.length + ')</b><br>' + ch.structure.slice(0, 10).map(function (x) { return '<span class="rv-pill">' + esc(x) + '</span>'; }).join('') + '</div>';
    var st = d.status, banner = '';
    if (st.drift) banner = '<div class="rv-alert warn"><i class="fas fa-exclamation-triangle"></i> Data changed after the last confirmation (' + esc(st.last.by) + ', ' + esc(st.last.at) + '). Please confirm again.</div>';
    else if (st.last) banner = '<div class="rv-alert ok"><i class="fas fa-check-circle"></i> Last confirmed by <b>' + esc(st.last.by) + '</b> on ' + esc(st.last.at) + ' · fingerprint <code>' + esc(st.last.fp) + '</code>. Confirming again creates version ' + (st.versions + 1) + '.</div>';
    return banner + '<div class="rv-grid2"><div>' +
      '<div class="rv-card"><h6><i class="fas fa-clipboard-check"></i> What needs a look' + (top.length ? '' : ' – nothing!') + '</h6>' + (top.length ? top.map(chkRow).join('') + '<div class="text-right mt-2"><a href="#" data-tab="checks" class="small">All ' + items.length + ' checks →</a></div>' : '<div class="rv-empty"><i class="fas fa-check-circle"></i>All checks passed. The data is clean.</div>') + '</div>' +
      '<div class="rv-card"><h6><i class="fas fa-random"></i> Biggest changes vs ' + esc(d.prev_label) + ' – and why</h6>' + (movers.length ? movers.map(function (r) {
        return '<div class="rv-mover"><div><b>' + esc(r.name) + '</b> <small class="text-muted">' + esc(r.id) + '</small><div class="w">' + esc(r.why.join(' · ')) + '</div></div><div class="text-right"><span class="rv-dl ' + (r.delta > 0 ? 'up' : 'down') + '">' + (r.delta > 0 ? '+' : '−') + inr(Math.abs(r.delta)) + '</span><div class="w">' + inr(r.prev_net) + ' → ' + inr(r.net) + '</div></div></div>';
      }).join('') : '<div class="text-muted small">No change from last month for anyone.</div>') + '</div></div><div>' +
      '<div class="rv-card"><h6><i class="fas fa-university"></i> Net pay by school</h6>' + bars + '</div>' +
      '<div class="rv-card"><h6><i class="fas fa-users-cog"></i> People & structure changes</h6>' + (people || '<div class="text-muted small">No joiners, exits or salary-structure changes since last month.</div>') + '</div>' +
      '<div class="rv-card"><h6><i class="fas fa-coins"></i> One-time items this month</h6><div class="rv-kv"><dt>Arrears & other earnings</dt><dd>' + inr(d.totals.one_time) + '</dd><dt>Recoveries (advance, short, other, ACCS)</dt><dd>' + inr(d.totals.recover) + '</dd><dt>Loss-of-pay</dt><dd>' + (+d.totals.lop).toFixed(1).replace('.0', '') + ' days · ' + inr(d.totals.lop_amt) + '</dd><dt>Professional tax</dt><dd>' + inr(d.totals.pt) + '</dd></div></div>' +
      '</div></div>';
  }

  /* ---------------------------------------------------------------- staff grid */
  var FLT = [['all', 'All'], ['red', 'Errors'], ['warn', 'Warnings'], ['var', 'Big change'], ['lop', 'With LOP'], ['one', 'Arrears / recoveries'], ['new', 'New joiners'], ['hold', 'On hold'], ['edit', 'Edited by me']];
  function match(r, f) {
    var fl = r.flags.map(function (x) { return x[1]; });
    switch (f) {
      case 'red': return r.flags.some(function (x) { return x[0] === 'danger'; });
      case 'warn': return r.flags.some(function (x) { return x[0] === 'warning' && x[1] !== 'ON_HOLD'; });
      case 'var': return fl.indexOf('VARIANCE') >= 0; case 'lop': return r.lop_days > 0; case 'new': return r.new; case 'hold': return !!r.hold;
      case 'one': return r.arrears + r.other_earnings + r.salary_adv + r.short_ded + r.other_deductions + r.accs > 0;
      case 'edit': return !!S.edits[r.id]; default: return true;
    }
  }
  function list() { var q = S.q.toLowerCase(); return S.d.rows.filter(function (r) { return match(r, S.flt) && (!q || (r.id + ' ' + r.name + ' ' + r.school + ' ' + r.dept + ' ' + r.desig).toLowerCase().indexOf(q) >= 0); }); }
  function pStaff() {
    return '<div class="rv-tool"><input type="search" id="rvQ" placeholder="Search name, ID, school…" value="' + esc(S.q) + '"><span id="rvChips" class="d-flex flex-wrap" style="gap:6px">' + chips() + '</span>' +
      '<a class="btn btn-sm btn-outline-success ml-auto" href="review.php?xlsx=1&month=' + C.month + '"><i class="fas fa-file-excel"></i> Review sheet</a></div>' +
      '<div class="small text-muted mb-1"><i class="fas fa-info-circle"></i> Orange columns are editable. Press Tab / Enter after typing – net pay recalculates instantly with the real formulas. Leave TDS blank for auto.</div>' +
      '<div class="rv-tw"><table class="rv-t"><thead><tr><th>Employee</th><th class="m">Days</th><th class="m ed">LOP</th><th class="m">Paid days</th><th class="m">Gross earned</th>' +
      '<th class="m ed">Arrears</th><th class="m ed">Other earn.</th><th class="m">PF</th><th class="m">PT</th><th class="m ed">TDS</th><th class="m ed">Advance</th><th class="m ed">Other ded.</th>' +
      '<th class="m">Net pay</th><th>vs last month</th><th>Checks</th><th class="ed">Hold</th></tr></thead><tbody id="rvRows"></tbody></table></div>';
  }
  function chips() { return FLT.map(function (x) { var n = S.d.rows.filter(function (r) { return match(r, x[0]); }).length; return '<span class="rv-chip' + (S.flt === x[0] ? ' on' : '') + '" data-flt="' + x[0] + '">' + x[1] + '<span>' + n + '</span></span>'; }).join(''); }
  function inp(r, f, sm) {
    var b = BASE[r.id] || r, v = r[f], chg = S.edits[r.id] && f in S.edits[r.id];
    var ph = f === 'tds_override' ? NF.format(r.tds) : '';
    var val = f === 'tds_override' ? (v == null ? '' : v) : (+v ? +v : '');
    return '<input class="rv-in' + (sm ? ' sm' : '') + (f === 'tds_override' ? ' tds' : '') + (chg ? ' chg' : '') + '" data-id="' + esc(r.id) + '" data-f="' + f + '" value="' + val + '" placeholder="' + (ph || '0') + '" inputmode="decimal" title="' + (chg ? 'Was: ' + (f === 'tds_override' ? (b[f] == null ? 'auto' : b[f]) : (+b[f] || 0)) : f === 'tds_override' ? 'Blank = automatic TDS (' + NF.format(r.tds) + '). Type an amount to override.' : '') + '">';
  }
  function rowHtml(r) {
    var red = r.flags.some(function (x) { return x[0] === 'danger'; });
    var dl = r.delta == null ? '<span class="rv-dl eq">' + (r.new ? 'new' : '—') + '</span>' : Math.abs(r.delta) < 1 ? '<span class="rv-dl eq" data-det="' + esc(r.id) + '">same</span>' :
      '<span class="rv-dl ' + (r.delta > 0 ? 'up' : 'down') + '" data-det="' + esc(r.id) + '" title="' + esc(r.why.join(' · ')) + '">' + (r.delta > 0 ? '▲ +' : '▼ −') + inr(Math.abs(r.delta)).slice(1) + (r.delta_pct != null ? ' (' + Math.abs(r.delta_pct) + '%)' : '') + '</span>';
    var h = '<tr class="' + (S.edits[r.id] ? 'edited ' : '') + (red ? 'red ' : '') + (r.hold ? 'held' : '') + '" data-row="' + esc(r.id) + '">' +
      '<td class="nm"><b>' + esc(r.name) + '</b><small>' + esc(r.id) + ' · ' + esc(r.desig) + ' · ' + esc(r.school.replace('School Of ', '')) + '</small></td>' +
      '<td class="m">' + r.days + '</td><td class="m">' + inp(r, 'lop_days', true) + '</td><td class="m"><b>' + (+r.paid_days) + '</b></td><td class="m">' + NF.format(r.gross) + '</td>' +
      '<td class="m">' + inp(r, 'arrears') + '</td><td class="m">' + inp(r, 'other_earnings') + '</td><td class="m">' + NF.format(r.pf) + '</td><td class="m">' + NF.format(r.pt) + '</td>' +
      '<td class="m">' + inp(r, 'tds_override') + '</td><td class="m">' + inp(r, 'salary_adv') + '</td><td class="m">' + inp(r, 'other_deductions') + '</td>' +
      '<td class="m"><span class="rv-net">' + inr(r.net) + '</span></td><td>' + dl + '</td><td>' + r.flags.filter(function (x) { return x[1] !== 'ON_HOLD'; }).map(function (x) { return '<span class="rv-fl ' + x[0] + '" title="' + esc(x[2]) + '">' + esc(x[1]) + '</span>'; }).join('') + '</td>' +
      '<td><label class="rv-sw" title="Hold this salary (kept out of bank file)"><input type="checkbox" data-id="' + esc(r.id) + '" data-f="pay_hold"' + (r.hold ? ' checked' : '') + '><span></span></label></td></tr>';
    if (S.open[r.id]) h += '<tr class="rv-det"><td colspan="16"><b>Why net pay changed:</b> ' + esc(r.why.join(' · ')) + '<br><b>Attendance:</b> present ' + r.present + ' · paid leave ' + r.leave + ' · weekly off / holiday ' + r.off + ' · LOP ' + r.lop_days +
      ' &nbsp; <b>Full gross:</b> ' + inr(r.full_gross) + ' &nbsp; <b>TDS basis:</b> ' + esc(r.tds_src || '—') + (r.remarks ? '<br><b>Remark:</b> ' + esc(r.remarks) : '') +
      (r.flags.length ? '<br><b>Checks:</b> ' + r.flags.map(function (x) { return esc(x[2]); }).join(' · ') : '') + '</td></tr>';
    return h;
  }
  function bodyRows() {
    var L = list(), h = L.slice(0, S.limit).map(rowHtml).join('');
    if (!L.length) h = '<tr><td colspan="16" class="rv-empty"><i class="fas fa-check-circle"></i>Nobody in this view.</td></tr>';
    if (L.length > S.limit) h += '<tr><td colspan="16" class="rv-more"><button class="btn btn-sm btn-outline-secondary" id="rvMore">Show ' + Math.min(150, L.length - S.limit) + ' more of ' + (L.length - S.limit) + '</button></td></tr>';
    $('#rvRows').html(h);
  }

  /* ---------------------------------------------------------------- other panes */
  function pChecks() { var it = S.d.checks.items.slice().sort(function (a, b) { var o = { fail: 0, warn: 1, info: 2, ok: 3 }; return o[a.s] - o[b.s]; }); return '<div class="rv-card"><h6>Pre-flight checks · readiness ' + S.d.checks.score + '/100</h6>' + it.map(chkRow).join('') + '</div>'; }
  function label(f) { return S.d.fields[f] || f; }
  function pChanges() {
    var ids = Object.keys(S.edits);
    if (!ids.length) return '<div class="rv-card"><div class="rv-empty"><i class="fas fa-check-circle"></i><b>No changes made.</b><br>Everything is exactly as calculated from ERP attendance, leaves and the salary structure.<br>If it all looks right, click <b>Continue to confirm</b>.</div></div>';
    var now = byId(S.d);
    return '<div class="rv-card"><h6>' + ids.length + ' staff changed – these will be saved with your name and reason</h6>' + ids.map(function (id) {
      var b = BASE[id] || {}, n = now[id] || {}, e = S.edits[id];
      return '<div class="rv-chg"><div><b>' + esc(n.name || b.name) + '</b><br><small class="text-muted">' + esc(id) + '</small></div><div>' + Object.keys(e).map(function (f) {
        var was = f === 'tds_override' ? (b[f] == null ? 'auto' : b[f]) : f === 'pay_hold' ? (b.hold ? 'on' : 'off') : (+b[f] || 0), to = f === 'pay_hold' ? (e[f] ? 'on' : 'off') : (e[f] === '' ? 'auto' : e[f]);
        return '<span class="f">' + esc(label(f)) + ': ' + esc(was) + ' → <b>' + esc(to) + '</b></span>';
      }).join('') + '</div><div>' + inr(b.net) + ' → <b>' + inr(n.net) + '</b></div><div><input data-why="' + esc(id) + '" placeholder="Reason (e.g. CL approved late, arrears for Sept)" value="' + esc(S.why[id] || '') + '" maxlength="120"></div>' +
        '<div><button class="btn btn-sm btn-link text-danger" data-undo="' + esc(id) + '" title="Undo"><i class="fas fa-undo"></i></button></div></div>';
    }).join('') + '</div>';
  }
  function pRules() {
    var kv = function (o) { return '<dl class="rv-kv">' + Object.keys(o).map(function (k) { return '<dt>' + esc(k) + '</dt><dd>' + esc(o[k]) + '</dd>'; }).join('') + '</dl>'; };
    return '<div class="rv-grid2"><div class="rv-card"><h6><i class="fas fa-sliders-h"></i> Rules used for ' + esc(S.d.label) + '</h6>' + kv(S.d.rules) + '<a href="rules.php" target="_blank" class="small">Open rules →</a></div>' +
      '<div class="rv-card"><h6><i class="fas fa-database"></i> Where the data came from</h6>' + kv(S.d.sources) + '<div class="small text-muted mt-2">The fingerprint is a seal of every input (staff, structure, attendance, rules). If anything changes after you confirm, the system notices and asks for a fresh review before HR verification.</div></div></div>';
  }

  /* ---------------------------------------------------------------- footer */
  function foot() {
    var n = nEdits();
    $f.html('<div class="rv-note">' + (n ? '<i class="fas fa-pen" style="color:#F89621"></i> <b>' + n + ' staff changed</b> – not saved until you confirm.' : '<i class="fas fa-eye" style="color:#7F1F5D"></i> Dry run – nothing is saved yet. Check, edit if needed, then confirm.') + '</div>' +
      '<button class="btn btn-light btn-rv2" id="rvCancel">Cancel</button>' +
      '<button class="btn-rv" id="rvNext">' + (n ? 'Review ' + n + ' change' + (n > 1 ? 's' : '') + ' &amp; confirm <i class="fas fa-arrow-right"></i>' : 'No changes – continue to confirm <i class="fas fa-arrow-right"></i>') + '</button>');
  }

  /* ---------------------------------------------------------------- confirm */
  function renderConfirm() {
    var d = S.d, t = d.totals, n = nEdits(), ck = d.checks, all = Object.keys(d.checklist).every(function (k) { return S.ticks[k]; });
    var warn = ck.fail ? '<div class="rv-alert fail"><i class="fas fa-times-circle"></i> <b>' + ck.fail + ' blocking check(s)</b> are still open (see Pre-flight checks). You can generate the sheet, but each flagged employee needs a fix or an HR note before HR verification.</div>' :
      ck.warn ? '<div class="rv-alert warn"><i class="fas fa-exclamation-triangle"></i> ' + ck.warn + ' item(s) to keep an eye on – nothing blocking.</div>' : '<div class="rv-alert ok"><i class="fas fa-check-circle"></i> All pre-flight checks passed.</div>';
    $b.html('<div class="rv-confirm"><h4 style="color:#7F1F5D;font-weight:800" class="mb-1">Confirm & generate the final salary sheet</h4><p class="text-muted mb-3">This saves ' + (n ? 'your ' + n + ' change' + (n > 1 ? 's' : '') + ' (with reasons) and ' : '') + 'calculates the final sheet for ' + esc(d.label) + '. It then goes to HR verification → Accounts approval → lock → bank payment.</p>' +
      '<div class="rv-sum">' + k('Staff', NF.format(t.n), t.hold_n ? t.hold_n + ' on hold' : 'all to be paid', '#3c8dbc', '') + k('Gross', inr(t.gross), '', '#7F1F5D', '') + k('Net payout', inr(t.net), delta(t.net, d.prev && d.prev.net), '#28a745', '') + k('Your changes', n, n ? 'net ' + (t.net - S.base.totals.net >= 0 ? '+' : '−') + inr(Math.abs(t.net - S.base.totals.net)) : 'none – as calculated', '#F89621', '') + '</div>' + warn +
      '<div class="mb-2 d-flex align-items-center"><b>Please confirm you have checked:</b><a href="#" id="rvTickAll" class="ml-auto small">Tick all</a></div>' +
      Object.keys(d.checklist).map(function (k) { return '<label class="rv-tick' + (S.ticks[k] ? ' on' : '') + '"><input type="checkbox" data-tick="' + k + '"' + (S.ticks[k] ? ' checked' : '') + '><span>' + esc(d.checklist[k]) + '</span></label>'; }).join('') +
      '<textarea id="rvNoteTxt" class="form-control mt-2" rows="2" maxlength="250" placeholder="Note for HR / Accounts (optional)">' + esc(S.note || '') + '</textarea>' +
      '<div class="small text-muted mt-2"><i class="fas fa-user-check"></i> Confirming as <b>' + esc(C.user) + '</b>. Time, changes and a fingerprint of the data are recorded in the audit trail.</div></div>');
    $f.html('<div class="rv-note"></div><button class="btn btn-light btn-rv2" id="rvBack"><i class="fas fa-arrow-left"></i> Back to review</button><button class="btn-rv go" id="rvGo"' + (all ? '' : ' disabled') + '><i class="fas fa-check-double"></i> ' + (n ? 'Confirm changes' : 'No changes – confirm') + ' &amp; generate final salary sheet</button>');
  }
  function renderDone(j) {
    var r = j.result, L = j.links; S.step = 4; steps();
    $b.html('<div class="rv-done"><div class="rv-badge"><i class="fas fa-check"></i></div><h3 style="font-weight:800;color:#1e6b33">Final salary sheet generated</h3>' +
      '<p class="text-muted mb-2">' + NF.format(r.employees) + ' salaries · net <b>' + inr(r.net) + '</b> · ' + (r.changes ? r.changes + ' change(s) saved' : 'no changes') + ' · ' + (r.flags_red ? '<span class="text-danger">' + r.flags_red + ' error(s) need HR notes</span>' : 'no errors') + '</p>' +
      '<div>Data fingerprint <span class="rv-fp">' + esc(r.fingerprint) + '</span></div>' +
      '<div class="rv-flow"><div class="ok">✓ Reviewed & confirmed</div><div class="nx">HR verify</div><div>Accounts approve</div><div>Lock</div><div>Bank payment</div></div>' +
      '<div class="rv-acts"><a class="rv-act" href="' + L.sheet + '"><i class="fas fa-file-excel" style="color:#1d6f42"></i><b>Final salary sheet</b><small>ADYPU format, live formulas</small></a>' +
      '<a class="rv-act" href="' + L.slips + '" target="_blank"><i class="fas fa-file-invoice"></i><b>Preview salary slips</b><small>all staff, print-ready</small></a>' +
      '<a class="rv-act" href="' + L.process + '"><i class="fas fa-user-check" style="color:#F89621"></i><b>Send to HR verification</b><small>next step in the approval chain</small></a>' +
      '<a class="rv-act" href="' + L.payment + '"><i class="fas fa-university" style="color:#28a745"></i><b>Payment processing</b><small>bank file opens after lock</small></a></div></div>');
    $f.html('<div class="rv-note"><i class="fas fa-shield-alt" style="color:#28a745"></i> Saved. If any input changes now, the system will ask for a fresh review before HR verification.</div><a class="btn-rv" href="' + L.process + '" style="text-decoration:none">Done <i class="fas fa-arrow-right"></i></a>');
    confetti();
  }
  function confetti() { var cols = ['#7F1F5D', '#F89621', '#28a745', '#3c8dbc', '#ffd7a1']; for (var i = 0; i < 70; i++) { var e = document.createElement('i'); e.className = 'rv-conf'; e.style.left = Math.random() * 100 + 'vw'; e.style.background = cols[i % 5]; e.style.animationDuration = 1.8 + Math.random() * 1.8 + 's'; e.style.animationDelay = Math.random() * .4 + 's'; document.body.appendChild(e); setTimeout(e.remove.bind(e), 4200); } }

  /* ---------------------------------------------------------------- live recalculation */
  var timer = null;
  function setEdit(id, f, v) {
    var b = BASE[id]; if (!b) return;
    var orig = f === 'tds_override' ? (b[f] == null ? '' : String(+b[f])) : f === 'pay_hold' ? (b.hold ? 1 : 0) : String(+b[f] || 0);
    var nv = f === 'tds_override' ? (String(v).trim() === '' ? '' : String(Math.max(0, +v || 0))) : f === 'pay_hold' ? (v ? 1 : 0) : String(Math.max(0, +v || 0));
    if (String(nv) === String(orig)) { if (S.edits[id]) { delete S.edits[id][f]; if (!Object.keys(S.edits[id]).length) delete S.edits[id]; } }
    else { S.edits[id] = S.edits[id] || {}; S.edits[id][f] = nv; }
    clearTimeout(timer); timer = setTimeout(recalc, 120);
  }
  function recalc() {
    var keep = document.activeElement && $(document.activeElement).data('f') ? [$(document.activeElement).data('id'), $(document.activeElement).data('f')] : null;
    var oldNet = S.d.totals.net;
    api({ act: 'preview', edits: payloadEdits() }).then(function (d) {
      S.d = d; if (S.step !== 1) return;
      var tw = $('.rv-tw'), top = tw.scrollTop(), left = tw.scrollLeft(); $b.find('.rv-kpis').replaceWith(kpis()); $b.find('.rv-tabs').replaceWith(tabs());
      if (S.tab === 'staff') { bodyRows(); $('#rvChips').html(chips()); $('.rv-tw').scrollTop(top).scrollLeft(left); } else pane();
      if (oldNet !== d.totals.net) $b.find('.rv-k[data-k=net]').addClass('flash');
      Object.keys(S.edits).forEach(function (id) { $('tr[data-row="' + id + '"] .rv-net').addClass('bump'); });
      if (keep) $('.rv-in[data-id="' + keep[0] + '"][data-f="' + keep[1] + '"]').trigger('focus');
      foot(); steps();
    }).catch(function (e) { alertBox(e.message); });
  }
  function alertBox(m) { $b.prepend('<div class="rv-alert fail">' + esc(m) + '</div>'); }

  /* ---------------------------------------------------------------- events */
  $(document).on('click', '[data-review-open]', function (e) { e.preventDefault(); openReview(); });
  $m.on('click', '[data-tab]', function (e) { e.preventDefault(); S.tab = $(this).data('tab'); $b.find('.rv-tabs').replaceWith(tabs()); pane(); });
  $m.on('click', '.rv-chip', function () { S.flt = $(this).data('flt'); S.limit = 150; pane(); });
  $m.on('input', '#rvQ', function () { S.q = this.value; S.limit = 150; bodyRows(); });
  $m.on('click', '#rvMore', function () { S.limit += 150; bodyRows(); });
  $m.on('click', '[data-det]', function () { var id = $(this).data('det'); S.open[id] = !S.open[id]; bodyRows(); });
  $m.on('change', '.rv-in', function () { setEdit($(this).data('id'), $(this).data('f'), this.value); });
  $m.on('keydown', '.rv-in', function (e) { if (e.key === 'Enter') { e.preventDefault(); var all = $('.rv-in'), i = all.index(this); $(this).trigger('change'); var nx = all.eq(i + 6); if (nx.length) nx.trigger('focus'); } });
  $m.on('change', '.rv-sw input', function () { setEdit($(this).data('id'), 'pay_hold', this.checked); });
  $m.on('input', '[data-why]', function () { S.why[$(this).data('why')] = this.value; });
  $m.on('click', '[data-undo]', function () { var id = $(this).data('undo'); delete S.edits[id]; delete S.why[id]; recalc(); });
  $m.on('click', '#rvNext', function () { S.step = 3; render(); });
  $m.on('click', '#rvBack', function () { S.note = $('#rvNoteTxt').val(); S.step = 1; render(); });
  $m.on('change', '[data-tick]', function () { S.ticks[$(this).data('tick')] = this.checked; S.note = $('#rvNoteTxt').val(); renderConfirm(); });
  $m.on('click', '#rvTickAll', function (e) { e.preventDefault(); Object.keys(S.d.checklist).forEach(function (k) { S.ticks[k] = true; }); S.note = $('#rvNoteTxt').val(); renderConfirm(); });
  $m.on('click', '#rvGo', function () {
    var b = $(this).prop('disabled', true).html('<i class="fas fa-spinner fa-spin"></i> Generating final salary sheet…');
    api({ act: 'confirm', edits: payloadEdits(), ticks: JSON.stringify(S.ticks), note: $('#rvNoteTxt').val() || '' }).then(renderDone)
      .catch(function (e) { b.prop('disabled', false).html('Try again'); $b.prepend('<div class="rv-alert fail"><i class="fas fa-times-circle"></i> ' + esc(e.message) + '</div>'); });
  });
  function closeReview() {
    if (S.step === 4) { location.href = 'process.php?month=' + C.month; return; }
    if (nEdits() && !window.confirm('Discard your ' + nEdits() + ' unsaved change(s)?')) return;
    $m.modal('hide');
  }
  $m.on('click', '#rvClose, #rvCancel', closeReview);
  if (C.auto) $(openReview);
})(jQuery);
