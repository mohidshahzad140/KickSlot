(function () {
  var API = '../api/';
  var csrf = '';
  var mePromise = null;

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  /** http(s) URLs only (a venue's own site). Returns '' for anything else, including javascript: and data:. */
  function safeLink(u) {
    u = String(u == null ? '' : u).trim();
    return /^https?:\/\/[^\s"'<>]+$/i.test(u) ? u : '';
  }
  function rs(n) { return 'Rs ' + Math.round(Number(n) || 0).toLocaleString('en-US'); }

  function toast(msg) {
    var e = document.getElementById('ts');
    if (!e) { e = document.createElement('div'); e.id = 'ts'; e.setAttribute('role', 'status'); document.body.appendChild(e); }
    e.textContent = msg;
    e.classList.add('s');
    clearTimeout(e._t);
    e._t = setTimeout(function () { e.classList.remove('s'); }, 3600);
  }

  /** Current user + csrf. Cached; pass true to refetch. */
  function me(force) {
    if (!mePromise || force) {
      mePromise = fetch(API + 'auth.php?action=me', { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (!j.ok) { throw new Error(j.message || 'Request failed'); }
          csrf = j.data.csrf;
          return j.data;
        });
      mePromise.catch(function () { mePromise = null; });
    }
    return mePromise;
  }

  /** CSRF token for hand-built requests (e.g. multipart uploads). */
  function getCsrf() { return me().then(function () { return csrf; }); }

  /** After login/register/logout the API hands back a fresh csrf (and user). */
  function setSession(d) { csrf = d.csrf; mePromise = Promise.resolve(d); }

  /* ---------- button feedback ----------
     A .ks-btn that starts a save shows a spinner (only if it takes a moment), then a tick and one pulse, or a short shake.
     Works for every page: we remember the button being pressed, and the first POST sent by its handler claims it. */
  var ICONS = '<svg class="spin" viewBox="0 0 24 24"><path d="M12 3a9 9 0 1 1-9 9"/></svg><svg class="tick" viewBox="0 0 24 24"><path d="M5 12.5 10 17.5 19 7"/></svg>';
  var DONE_MS = 420, pressed = null;

  function remember(b) {
    pressed = b;
    // Runs after the click and submit handlers (including any confirm() box), so a later, unrelated POST can't claim it.
    setTimeout(function () { pressed = null; }, 0);
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('button.ks-btn');
    if (b) { remember(b); }
  }, true);
  document.addEventListener('submit', function (e) {
    var b = e.submitter || e.target.querySelector('button[type=submit]');
    if (b && b.matches('.ks-btn')) { remember(b); }
  }, true);

  function btnState(b, state) {
    if (state && !(b._lb && b.contains(b._lb))) {
      var lb = document.createElement('span'), ic = document.createElement('span');
      lb.className = 'ks-bl'; ic.className = 'ks-bi'; ic.setAttribute('aria-hidden', 'true'); ic.innerHTML = ICONS;
      while (b.firstChild) { lb.appendChild(b.firstChild); }
      b.appendChild(lb); b.appendChild(ic);
      b._lb = lb; b._ic = ic;
      void b.offsetWidth; // let the icons start hidden so they can fade in
    }
    if (state) { b.setAttribute('data-state', state); b.setAttribute('aria-busy', state === 'busy' ? 'true' : 'false'); return; }
    b.removeAttribute('data-state'); b.removeAttribute('aria-busy');
    if (b._lb && b.contains(b._lb)) {
      while (b._lb.firstChild) { b.insertBefore(b._lb.firstChild, b._lb); }
      b._lb.remove(); b._ic.remove();
    }
    b._lb = b._ic = null;
  }
  function settle(b, state, ms) {
    btnState(b, state);
    clearTimeout(b._st);
    b._st = setTimeout(function () { btnState(b, ''); }, ms);
  }

  /** Asks the server to send waiting emails and reminders. Fire and forget: nobody waits for it. */
  function tick() {
    try { sessionStorage.setItem('ks-tick', String(Date.now())); } catch (e) {}
    if (navigator.sendBeacon) { navigator.sendBeacon(API + 'tick.php'); }
  }
  (function () {
    var last = 0;
    try { last = Number(sessionStorage.getItem('ks-tick')) || 0; } catch (e) {}
    if (Date.now() - last > 60000) { setTimeout(tick, 1500); }
  })();

  function api(path, opts) {
    opts = opts || {};
    var method = opts.method || (opts.body ? 'POST' : 'GET');
    if (method !== 'POST') { return send(path, opts, method); }
    var b = pressed;
    pressed = null;
    if (b) { clearTimeout(b._st); btnState(b, 'busy'); }
    return send(path, opts, method).then(function (d) {
      tick();
      if (!b) { return d; }
      settle(b, 'done', 1300);
      // Hold the result for a moment so the tick is seen before the page moves on or redraws.
      return new Promise(function (ok) { setTimeout(function () { ok(d); }, DONE_MS); });
    }, function (e) {
      if (b) { settle(b, 'fail', 450); }
      throw e;
    });
  }

  function send(path, opts, method, again) {
    var go = method === 'POST' && !csrf ? me() : Promise.resolve();
    return go.then(function () {
      var init = { method: method, credentials: 'same-origin', headers: {} };
      if (method === 'POST') {
        init.headers['Content-Type'] = 'application/json';
        init.headers['X-CSRF-Token'] = csrf;
        init.body = JSON.stringify(opts.body || {});
      }
      return fetch(API + path, init);
    }).then(function (r) {
      return r.json().catch(function () { throw new Error('Unexpected server response'); });
    }).then(function (j) {
      if (!j.ok) {
        var err = new Error(j.message || 'Request failed');
        err.code = j.error;
        throw err;
      }
      return j.data;
    }).catch(function (e) {
      // A first visit sends several requests at once, and each one can start its own session. The token may then belong
      // to the wrong one. The server did nothing with a refused token, so get a fresh one and try once more.
      if (e.code !== 'bad_csrf' || again) { throw e; }
      return me(true).then(function () { return send(path, opts, method, true); });
    });
  }

  /** dates[0] is the API's operating day: until 6 AM it is the previous calendar date, still labelled Today. */
  function dayLabel(date, i) {
    if (i === 0) { return 'Today'; }
    if (i === 1) { return 'Tomorrow'; }
    return new Date(date + 'T00:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric' });
  }

  function longDate(date) {
    return new Date(date + 'T00:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' });
  }

  function currentNext() {
    return location.pathname.split('/').pop() + location.search;
  }

  /** Compat: repaints the shared nav (#ks-nav) via layout.js and resolves with the me() payload. */
  function navUser() {
    var l = window.KS.layout;
    return (l ? l.refreshUser() : Promise.resolve()).then(function () { return me(); });
  }

  window.KS = window.KS || {};
  var core = { api: api, me: me, csrf: getCsrf, tick: tick, setSession: setSession, esc: esc, safeLink: safeLink, rs: rs, toast: toast, navUser: navUser,
    dayLabel: dayLabel, longDate: longDate, currentNext: currentNext };
  for (var k in core) { window.KS[k] = core[k]; }
})();
