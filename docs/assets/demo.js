/* ADYPU Payroll – static live demo layer (GitHub Pages).
 * Pages are real snapshots of the PHP module running on demo data. Calculations in the Review window run here in the
 * browser with the same ADYPU formulas; saving actions are simulated. On the ERP server everything is live. */
(function () {
  'use strict';
  var F = window.DEMO_FILES || {};
  function toast(msg) {
    var t = document.createElement('div'); t.className = 'demo-toast'; t.innerHTML = msg; document.body.appendChild(t);
    setTimeout(function () { t.classList.add('on'); }, 10); setTimeout(function () { t.classList.remove('on'); setTimeout(function () { t.remove(); }, 400); }, 4200);
  }
  var css = document.createElement('style');
  css.textContent = '.demo-bar{background:linear-gradient(90deg,#F89621,#f6b04f);color:#3a1a00;font:600 13px/1.4 "Source Sans Pro",Arial,sans-serif;padding:7px 14px;text-align:center;position:relative;z-index:1040}' +
    '.demo-bar b{background:#7F1F5D;color:#fff;border-radius:10px;padding:1px 8px;margin-right:6px;font-size:11px;letter-spacing:.05em}.demo-bar a{color:#5e1545;text-decoration:underline}' +
    '.demo-toast{position:fixed;left:50%;bottom:24px;transform:translate(-50%,30px);opacity:0;background:#2b0f22;color:#fff;padding:12px 20px;border-radius:12px;font:14px "Source Sans Pro",Arial,sans-serif;z-index:3000;box-shadow:0 10px 30px rgba(0,0,0,.3);transition:.35s;max-width:90vw}' +
    '.demo-toast.on{opacity:1;transform:translate(-50%,0)}';
  document.head.appendChild(css);
  document.addEventListener('DOMContentLoaded', function () {
    var bar = document.createElement('div'); bar.className = 'demo-bar';
    bar.innerHTML = '<b>LIVE DEMO</b> Sample data for 48 fictional staff · November 2026 is open for processing, October 2026 is closed &amp; paid. Try the <a href="process.html">Review window</a> and the <a href="attendance_erp.html">Attendance Desk</a>. Saving is simulated here – everything runs for real on the ERP server.';
    document.body.insertBefore(bar, document.body.firstChild);
  });
  var SIM = 'Demo: this action is simulated here. On the ERP server it is saved and recorded in the audit trail.';
  document.addEventListener('submit', function (e) {
    var f = e.target; e.preventDefault(); e.stopImmediatePropagation();
    toast(f.method && f.method.toLowerCase() === 'get' ? 'Demo: each page shows one sample month (November 2026 open, October 2026 closed).' : SIM);
  }, true);
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href="#demo"]');
    if (a) { e.preventDefault(); e.stopImmediatePropagation(); toast('Demo: this download / page is available on the live ERP server.'); }
  }, true);

  /* ---------- Review window engine (browser copy of the ADYPU formulas for the edited rows) */
  var BASE = null;
  function loadBase() { return BASE ? Promise.resolve(BASE) : _fetch(F.review_json).then(function (r) { return r.json(); }).then(function (d) { BASE = d; return d; }); }
  function clone(o) { return JSON.parse(JSON.stringify(o)); }
  function earned(full, paid, days) { return Math.round(full * paid / days); }
  function recompute(edits) {
    var d = clone(BASE), T = d.totals;
    d.rows.forEach(function (r) {
      var e = edits[r.id]; if (!e) return;
      var b = clone(r);
      Object.keys(e).forEach(function (f) {
        if (f === '_why') return;
        if (f === 'pay_hold') r.hold = +e[f] ? 1 : 0;
        else if (f === 'tds_override') r.tds_override = e[f] === '' ? null : Math.max(0, +e[f]);
        else if (f === 'lop_days') { var v = Math.min(Math.max(0, +e[f] || 0), r.days); r.present = Math.max(0, r.present - (v - r.lop_days)); r.lop_days = v; }
        else r[f] = Math.max(0, +e[f] || 0);
      });
      r.paid_days = r.days - r.lop_days;
      var M0 = earned(b.full_gross, b.paid_days, b.days), M1 = earned(r.full_gross, r.paid_days, r.days);
      r.gross = b.gross - (b.arrears + b.other_earnings) + (M1 - M0) + r.arrears + r.other_earnings;
      r.lop_amt = r.full_gross - M1;
      if (b.pf > 0 && b.pf < 3000 || M1 !== M0) { var pf = Math.min(Math.round(Math.round(M1 * 0.5) * 0.12), 3000); if (b.pf > 0) r.pf = pf; }
      r.tds = r.tds_override != null ? r.tds_override : b.tds;
      r.ded = r.tds + r.pt + r.pf + r.salary_adv + r.short_ded + r.other_deductions + r.accs;
      r.net = Math.round(r.gross - r.ded);
      r.delta = r.prev_net != null ? r.net - r.prev_net : null; r.delta_pct = r.prev_net ? Math.round((r.net - r.prev_net) / r.prev_net * 1000) / 10 : null;
      r.edited = true; r.why = ['Edited in review'].concat(b.why.filter(function (w) { return w !== 'No change in inputs'; }));
      r.flags = r.flags.filter(function (f) { return f[1] !== 'ON_HOLD'; }); if (r.hold) r.flags.push(['warning', 'ON_HOLD', 'Payment on hold – excluded from the bank file until released']);
      T.gross += r.gross - b.gross; T.ded += r.ded - b.ded; T.net += r.net - b.net; T.pf += r.pf - b.pf; T.erpf += r.pf - b.pf; T.tds += r.tds - b.tds;
      T.lop += r.lop_days - b.lop_days; T.lop_amt += r.lop_amt - b.lop_amt;
      T.one_time += (r.arrears + r.other_earnings) - (b.arrears + b.other_earnings);
      T.recover += (r.salary_adv + r.short_ded + r.other_deductions) - (b.salary_adv + b.short_ded + b.other_deductions);
      T.hold_n += r.hold - b.hold; T.hold_amt += (r.hold ? r.net : 0) - (b.hold ? b.net : 0);
    });
    return d;
  }
  function json(o) { return Promise.resolve(new Response(JSON.stringify(o), { status: 200, headers: { 'Content-Type': 'application/json' } })); }
  var _fetch = window.fetch.bind(window);
  window.fetch = function (url, opt) {
    var u = String(url), body = opt && opt.body;
    if (u.indexOf('review.php') >= 0) {
      if (!body) return loadBase().then(function (d) { return json(d); });
      var act = body.get('act'), edits = JSON.parse(body.get('edits') || '{}');
      if (act === 'preview') return loadBase().then(function () { return json(recompute(edits)); });
      if (act === 'confirm') return loadBase().then(function () {
        var d = recompute(edits), n = Object.keys(edits).length, h = 0, s = JSON.stringify(edits) + d.totals.net;
        for (var i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) >>> 0;
        var fp = ('00000000' + h.toString(16)).slice(-8).toUpperCase() + 'DE0';
        return json({ ok: 1, result: { employees: d.totals.n, net: d.totals.net, changes: n, flags_red: d.totals.red, fingerprint: fp.slice(0, 4) + '-' + fp.slice(4, 8) + '-' + fp.slice(8, 12) },
          links: { sheet: F.nov_sheet, process: 'process.html', payment: 'payment.html', slips: 'payslip_nov.html' } });
      });
    }
    if (/^https?:/.test(u) || u.indexOf('.php') >= 0) { toast(SIM); return json({ ok: 1, demo: 1 }); }
    return _fetch(url, opt);
  };
})();
