// ZAS Canteen — shared frontend helpers (vanilla JS, window.* globals)
window.CSRF = null;

window.api = async function (action, data, opts) {
  opts = opts || {};
  var url = 'api.php?a=' + action + (opts.qs ? '&' + opts.qs : '');
  var init;
  if (data instanceof FormData) {
    data.append('csrf', window.CSRF || '');
    init = { method: 'POST', body: data };
  } else if (data) {
    init = { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF': window.CSRF || '' },
             body: JSON.stringify(data) };
  } else {
    init = { method: 'GET' };
  }
  var r = await fetch(url, init);
  if (r.status === 401) { location.href = 'index.php'; throw new Error('logged out'); }
  var j = await r.json();
  if (!j.ok) { window.toast(j.error || 'Error', true); throw new Error(j.error || 'api error'); }
  return j;
};

window.boot = async function () {
  var me = await window.api('whoami');
  window.CSRF = me.csrf;
  window.ME = me;
  return me;
};

// Check in every ten minutes, and when the screen is looked at again, so an open
// page stays signed in. Failures are ignored: being asked is the whole point.
(function () {
  var last = Date.now();
  function hello() { if (window.ME) { last = Date.now(); fetch('api.php?a=whoami', { cache: 'no-store' }).catch(function () {}); } }
  setInterval(hello, 600000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden && Date.now() - last > 300000) hello(); });
})();

window.toast = function (msg, bad) {
  var t = document.createElement('div');
  t.textContent = msg;
  t.style.cssText = 'position:fixed;left:50%;bottom:88px;transform:translateX(-50%);z-index:999;' +
    'padding:12px 22px;border-radius:14px;font-size:15px;font-weight:600;max-width:86vw;text-align:center;' +
    'backdrop-filter:blur(12px);box-shadow:0 8px 30px rgba(0,0,0,.45);transition:opacity .3s;' +
    (bad ? 'background:rgba(255,92,92,.16);border:1px solid rgba(255,92,92,.4);color:#FF8080'
         : 'background:rgba(61,214,140,.14);border:1px solid rgba(61,214,140,.35);color:#3DD68C');
  document.body.appendChild(t);
  setTimeout(function () { t.style.opacity = '0'; setTimeout(function () { t.remove(); }, 350); }, 2400);
};

// An order number with its date, in that weekday's own colour. Numbers start again
// every Saturday, so the date is part of the number: "#12  Sat 27 Dec".
window.ono = function (o, size) {
  var C = ['#3DD68C', '#4FA3FF', '#B79CFF', '#FF8FC4', '#2DD4BF', '#FF9A62', '#FFB020'];   // Sun … Sat
  var d = new Date(String(o.placed_at).replace(' ', 'T')), z = size || 16, ok = !isNaN(d);
  return '<span class="ono" dir="ltr" style="display:inline-flex;align-items:baseline;gap:.45em;white-space:nowrap;' +
    'background:' + (ok ? C[d.getDay()] : C[6]) + ';color:#0B0F1A;font-family:\'Space Grotesk\',sans-serif;font-weight:700;' +
    'border-radius:10px;padding:.12em .55em;line-height:1.35;font-size:' + z + 'px"><b>#' + parseInt(o.token, 10) + '</b>' +
    (ok ? '<b style="font-size:.72em">' + d.toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' }) + '</b>' : '') + '</span>';
};

// Sales Stock, for admin and the manager alike: category buttons, menu-type
// buttons (Standard / Special / Executive), a search box
// and three groups. The choice is kept while the list reloads after a change.
window.SS = (function () {
  var pick = { c: '', t: '' }, q = '';          // c = category, t = menu type
  var T = { standard: 'Standard', special: '⭐ Special', executive: '👑 Executive' };
  var FAST = 20;                                // pieces in four weeks that make a dish fast moving
  var G = [['Finished, fast moving (' + FAST + ' or more sold in 4 weeks)', '#FF8080'], ['In stock, best selling first', '#3DD68C'], ['Finished, slow (less than ' + FAST + ' sold in 4 weeks)', '#8A93A6']];
  function e(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }
  function grp(r) { return +r.qty > 0 ? 1 : +r.sold >= FAST ? 0 : 2; }
  var last;
  function apply() {
    var seen = {}, any = false, n = {}, z = {};
    function add(k, v, f) { [k + '|' + v, k + '|'].forEach(function (x) { n[x] = (n[x] || 0) + 1; if (f) z[x] = (z[x] || 0) + 1; }); }
    document.querySelectorAll('#sstab tr[data-g]').forEach(function (tr) {
      var d = tr.dataset, okC = !pick.c || d.c === pick.c, okT = !pick.t || d.t === pick.t;
      // Each button counts what it would show together with the other row's choice.
      if (okT) add('c', d.c, d.g === '0');
      if (okC) add('t', d.t, d.g === '0');
      tr.hidden = !okC || !okT || (q && d.n.indexOf(q) < 0);
      if (!tr.hidden) seen[d.g] = any = true;
    });
    document.querySelectorAll('#sstab tr[data-h]').forEach(function (tr) { tr.hidden = !seen[tr.dataset.h]; });
    document.querySelectorAll('#sscat button').forEach(function (b) {
      var k = b.dataset.k, on = b.dataset.v === pick[k], x = k + '|' + b.dataset.v, s = b.querySelectorAll('span');
      b.style.background = on ? '#FFB020' : 'rgba(255,255,255,.06)'; b.style.color = on ? '#1A1205' : '#EDF1F8';
      b.style.opacity = n[x] || on ? 1 : .4;
      s[0].textContent = n[x] || 0; s[1].textContent = z[x] || ''; s[1].hidden = !z[x];
    });
    var no = document.getElementById('ssnone'); if (no) no.hidden = any;
  }
  return {
    bar: function (rows) {
      last = null;
      rows.sort(function (a, b) { return grp(a) - grp(b); });      // best seller first inside each group, as they came
      var cs = {}, ts = {};
      rows.forEach(function (r) { cs[r.category || 'Other'] = 1; ts[r.menu_group || 'standard'] = 1; });
      if (!cs[pick.c]) pick.c = '';
      if (!ts[pick.t]) pick.t = '';
      function b(k, v, t) {
        return '<button type="button" data-k="' + k + '" data-v="' + e(v) + '" style="border:1px solid rgba(255,255,255,.12);border-radius:99px;padding:8px 14px;font:inherit;font-size:14px;font-weight:700;cursor:pointer">' +
          e(t) + ' <span style="opacity:.65"></span> <span title="finished and selling" style="background:#FF5C5C;color:#fff;border-radius:99px;padding:0 7px;font-size:12px"></span></button>';
      }
      var line = '<div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:';
      // On a phone: kitchen and sold columns fold away so − and + stay in reach.
      return '<style>#sstab .ssm{display:none}@media(max-width:860px){#sstab{display:table;width:100%;white-space:normal}' +
        '#sstab tr[data-g]>:nth-child(2),#sstab tr[data-g]>:nth-child(3),#sstab tr:first-child>:nth-child(2),#sstab tr:first-child>:nth-child(3){display:none}' +
        '#sstab .ssm{display:inline}#sstab td,#sstab th{padding:10px 6px}#sstab td:last-child .btn{padding:8px 9px;font-size:13px}#sstab .btn.step{min-width:36px;width:36px}}</style>' +
        '<div id="sscat">' + line + '10px">' + b('c', '', 'All') + Object.keys(cs).sort().map(function (c) { return b('c', c, c); }).join('') + '</div>' +
        line + '14px">' + b('t', '', 'All types') + Object.keys(T).filter(function (t) { return ts[t]; }).map(function (t) { return b('t', t, T[t]); }).join('') +
        '<input id="ssq" placeholder="Search dish…" value="' + e(q) + '" style="flex:1 1 180px;max-width:260px"></div></div>';
    },
    // Attributes for a dish row, with its group's heading before the first of each group.
    row: function (r) {
      var g = grp(r), h = g === last ? '' : '<tr data-h="' + g + '"><td colspan="5" style="font-weight:700;color:' + G[g][1] + ';background:rgba(255,255,255,.03)">' + G[g][0] + '</td></tr>';
      last = g;
      return h + '<tr data-g="' + g + '" data-c="' + e(r.category || 'Other') + '" data-t="' + e(r.menu_group || 'standard') + '" data-n="' + e(String(r.name).toLowerCase()) + '">';
    },
    sub: function (r) { return '<div style="font-size:12px;color:#8A93A6">' + e(r.category || 'Other') + (r.menu_group && r.menu_group !== 'standard' ? ' · <b style="color:#FFB020">' + e(T[r.menu_group] || r.menu_group) + '</b>' : '') + '<span class="ssm"> · sold ' + Math.round(+r.sold || 0) + '</span></div>'; },
    sold: function (r) { return '<td style="color:#8A93A6"><b style="color:#EDF1F8">' + Math.round(+r.sold || 0) + '</b></td>'; },
    ready: function () {
      document.getElementById('sscat').onclick = function (ev) { var b = ev.target.closest('button'); if (!b) return; pick[b.dataset.k] = b.dataset.v; if (window.sfx) sfx.tick(); apply(); };
      document.getElementById('ssq').oninput = function () { q = this.value.trim().toLowerCase(); apply(); };
      apply();
    }
  };
})();

window.fmt = function (n) { return 'PKR ' + Number(n).toLocaleString('en-PK', { maximumFractionDigits: 0 }); };

window.logout = async function () { try { await window.api('logout', {}); } catch (e) {} location.href = 'index.php'; };

// ---- Web Audio sound engine (whoosh / tick / 4-note chime) with global mute ----
(function () {
  var ctx = null, muted = localStorage.getItem('zas_muted') === '1';
  function ac() { if (!ctx) ctx = new (window.AudioContext || window.webkitAudioContext)(); return ctx; }
  function env(g, t, a, d) { g.gain.setValueAtTime(0, t); g.gain.linearRampToValueAtTime(a, t + 0.01); g.gain.exponentialRampToValueAtTime(0.0001, t + d); }
  window.sfx = {
    get muted() { return muted; },
    toggle: function () { muted = !muted; localStorage.setItem('zas_muted', muted ? '1' : '0'); return muted; },
    tick: function () {
      if (muted) return; var c = ac(), o = c.createOscillator(), g = c.createGain();
      o.type = 'square'; o.frequency.value = 1800; env(g, c.currentTime, 0.06, 0.05);
      o.connect(g); g.connect(c.destination); o.start(); o.stop(c.currentTime + 0.06);
    },
    whoosh: function () {
      if (muted) return; var c = ac(), b = c.createBuffer(1, c.sampleRate * 0.3, c.sampleRate), d = b.getChannelData(0);
      for (var i = 0; i < d.length; i++) d[i] = (Math.random() * 2 - 1) * (1 - i / d.length);
      var s = c.createBufferSource(), f = c.createBiquadFilter(), g = c.createGain();
      s.buffer = b; f.type = 'bandpass'; f.frequency.setValueAtTime(300, c.currentTime);
      f.frequency.exponentialRampToValueAtTime(2400, c.currentTime + 0.25);
      env(g, c.currentTime, 0.18, 0.3); s.connect(f); f.connect(g); g.connect(c.destination); s.start();
    },
    chime: function () {
      if (muted) return; var c = ac(), notes = [523.25, 659.25, 783.99, 1046.5];
      notes.forEach(function (fq, i) {
        var o = c.createOscillator(), g = c.createGain(), t = c.currentTime + i * 0.12;
        o.type = 'sine'; o.frequency.value = fq; env(g, t, 0.14, 0.5);
        o.connect(g); g.connect(c.destination); o.start(t); o.stop(t + 0.55);
      });
    }
  };
})();

// ---- Flash + confetti burst ----
window.celebrate = function () {
  var f = document.createElement('div');
  f.style.cssText = 'position:fixed;inset:0;background:#fff;z-index:998;opacity:.85;pointer-events:none;transition:opacity .5s';
  document.body.appendChild(f);
  requestAnimationFrame(function () { f.style.opacity = '0'; setTimeout(function () { f.remove(); }, 550); });
  var cv = document.createElement('canvas');
  cv.style.cssText = 'position:fixed;inset:0;z-index:997;pointer-events:none';
  cv.width = innerWidth; cv.height = innerHeight;
  document.body.appendChild(cv);
  var x = cv.getContext('2d'), P = [], cols = ['#FFB020', '#F07818', '#3DD68C', '#4FA3FF', '#FF5C5C', '#EDF1F8'];
  for (var i = 0; i < 120; i++) P.push({ x: innerWidth / 2, y: innerHeight * 0.45,
    vx: (Math.random() - 0.5) * 16, vy: -Math.random() * 14 - 3, r: Math.random() * 5 + 2,
    c: cols[i % cols.length], a: 1, rot: Math.random() * 6.28, vr: (Math.random() - 0.5) * 0.3 });
  (function tick() {
    x.clearRect(0, 0, cv.width, cv.height); var live = 0;
    P.forEach(function (p) {
      p.x += p.vx; p.y += p.vy; p.vy += 0.35; p.a -= 0.011; p.rot += p.vr;
      if (p.a <= 0) return; live++;
      x.save(); x.translate(p.x, p.y); x.rotate(p.rot); x.globalAlpha = p.a;
      x.fillStyle = p.c; x.fillRect(-p.r, -p.r / 2, p.r * 2, p.r); x.restore();
    });
    if (live) requestAnimationFrame(tick); else cv.remove();
  })();
};

// ---- Animated counter ----
window.countUp = function (el, to, prefix) {
  var from = 0, t0 = null, dur = 700;
  function step(ts) {
    if (!t0) t0 = ts;
    var k = Math.min(1, (ts - t0) / dur), v = from + (to - from) * (1 - Math.pow(1 - k, 3));
    el.textContent = (prefix || '') + Math.round(v).toLocaleString('en-PK');
    if (k < 1) requestAnimationFrame(step);
  }
  requestAnimationFrame(step);
};

if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js');

// ---- PWA install prompt: floating "Install App" pill when the browser allows it ----
window.addEventListener('beforeinstallprompt', function (e) {
  e.preventDefault();
  if (document.getElementById('pwa-install')) return;
  var b = document.createElement('button');
  b.id = 'pwa-install';
  b.textContent = '⬇ Install App';
  b.style.cssText = 'position:fixed;bottom:96px;left:50%;transform:translateX(-50%);z-index:996;' +
    'padding:12px 24px;border:none;border-radius:99px;background:linear-gradient(135deg,#FFB020,#F07818);' +
    'color:#1A1205;font-weight:700;font-size:15px;font-family:inherit;cursor:pointer;' +
    'box-shadow:0 8px 28px rgba(240,120,24,.45)';
  b.onclick = function () {
    e.prompt();
    e.userChoice.then(function () { b.remove(); });
  };
  document.body.appendChild(b);
});
