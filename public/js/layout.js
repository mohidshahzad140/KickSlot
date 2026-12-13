/* Shared nav + footer. Loaded first in <body>; mounts into #ks-nav / #ks-footer as soon as the DOM is parsed. */
(function () {
  var KSx = window.KS = window.KS || {};
  var LINKS = [
    ['index.html', 'Home', 'home'], ['arenas.html', 'Arenas', 'arenas'], ['areas.html', 'Areas', 'areas'],
    ['how-it-works.html', 'How it works', 'how-it-works'], ['owners.html', 'For owners', 'owners']
  ];
  var ALIAS = { arena: 'arenas' };
  var mountedResolve, mounted = new Promise(function (r) { mountedResolve = r; });
  var seq = 0;
  /* v2 pages (sporty redesign) opt in with <body class="v2"> and get the new nav and footer. */
  var V2 = !!(document.body && document.body.classList.contains('v2'));
  var LOGO = '<svg viewBox="-2 0 68 64" aria-hidden="true"><g fill="#fff"><path d="M9 6h13l-8.4 52H.6z"/><path d="M17.5 31.5 39 6h15L27.8 36.5z"/><path d="M24.6 33.5h12.6L43 58H29.4z"/></g><circle cx="54" cy="38" r="8.5" fill="#ff6a1f"/></svg>';
  KSx.logo = LOGO;

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function $(id) { return document.getElementById(id); }

  function navHtml(page) {
    var active = ALIAS[page] || page;
    var links = LINKS.map(function (l) {
      return '<a href="' + l[0] + '"' + (l[2] === 'home' ? ' data-home' : '') + (l[2] === active ? ' aria-current="page"' : '') + '>' + esc(l[1]) + '</a>';
    }).join('');
    if (V2) {
      return '<a class="skip" href="#main">Skip to content</a><header class="ks-nav" id="ks-bar">' +
        '<a class="mark" href="index.html" data-home aria-label="KickSlot home">' + LOGO + '<span>KickSlot</span></a>' +
        '<nav class="ks-links" id="ks-links" aria-label="Main">' + links + '<span id="ks-menu-extra"></span></nav>' +
        '<div class="ks-right"><a class="np go" id="ks-book" href="arenas.html">Book now</a><span class="ks-user" id="ks-user" aria-live="polite"></span>' +
        '<button class="ks-menu" id="ks-menu" type="button" aria-expanded="false" aria-controls="ks-links" aria-label="Menu"><i></i><i></i><i></i></button></div></header>';
    }
    return '<a class="skip" href="#main">Skip to content</a><header class="ks-nav" id="ks-bar">' +
      '<a class="ks-logo" href="index.html" aria-label="KickSlot home"><b>K</b><span>KickSlot</span></a>' +
      '<nav class="ks-links" id="ks-links" aria-label="Main">' + links + '<span id="ks-menu-extra"></span></nav>' +
      '<div class="ks-right"><span class="ks-status nav"><i class="ks-dot"></i>Faisalabad · live</span>' +
      '<span class="ks-user" id="ks-user" aria-live="polite"></span>' +
      '<button class="ks-menu" id="ks-menu" type="button" aria-expanded="false" aria-controls="ks-links" aria-label="Menu"><i></i><i></i><i></i></button></div>' +
      '</header>';
  }

  function footHtml() {
    if (V2) {
      var sp = [['futsal', 'Futsal'], ['padel', 'Padel'], ['cricket', 'Indoor cricket'], ['badminton', 'Badminton'], ['table-tennis', 'Table tennis'], ['snooker', 'Snooker']];
      return '<footer class="ks-foot"><div class="ks-foot-cta"><p class="x">Your next game<br>starts here</p><a class="ks-btn" href="arenas.html">Find a free hour</a></div>' +
        '<div class="ks-foot-top"><div class="ks-foot-about"><a class="mark" href="index.html">' + LOGO + '<span>KickSlot</span></a>' +
        '<p>Live free hours at Faisalabad sports venues. Real venue names, sample prices. Not affiliated with the venues.</p></div>' +
        '<div class="ks-foot-cols"><div><h4>Sports</h4><ul>' + sp.map(function (s) { return '<li><a href="arenas.html?sport=' + s[0] + '">' + s[1] + '</a></li>'; }).join('') + '</ul></div>' +
        '<div><h4>Explore</h4><ul><li><a href="arenas.html">Venues</a></li><li><a href="areas.html">Areas</a></li><li><a href="how-it-works.html">How it works</a></li><li><a href="owners.html">For owners</a></li></ul></div>' +
        '<div><h4>Help</h4><ul><li><a href="faq.html">FAQ</a></li><li><a href="about.html">About &amp; contact</a></li><li><a href="privacy.html">Privacy</a></li><li><a href="login.html">Log in</a></li></ul></div></div></div>' +
        '<div class="ks-foot-bot"><span>A student project for Web Technologies by Mohid Shahzad. © ' + new Date().getFullYear() + ' KickSlot</span>' +
        '<span class="ks-foot-set"><button class="ks-motion" type="button" data-cookies>Cookie settings</button><button class="ks-motion" id="ks-motion" type="button" aria-pressed="' + (calm ? 'false' : 'true') + '">Motion: ' + (calm ? 'off' : 'on') + '</button></span></div></footer>';
    }
    return '<footer class="ks-foot"><div class="ks-water" aria-hidden="true">KICKSLOT</div>' +
      '<a class="ks-cta" href="arenas.html"><span>Book a slot <svg width="0.8em" height="0.8em" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span></a>' +
      '<div class="ks-foot-cols">' +
      '<div><h4>Explore</h4><ul><li><a href="arenas.html">Arenas</a></li><li><a href="areas.html">Areas</a></li><li><a href="how-it-works.html">How it works</a></li><li><a href="owners.html">For owners</a></li></ul></div>' +
      '<div><h4>Help</h4><ul><li><a href="faq.html">FAQ</a></li><li><a href="about.html">About &amp; contact</a></li><li><a href="privacy.html">Privacy</a></li></ul></div>' +
      '<div><h4>Demo</h4><p class="disc">Demo: real Faisalabad venues, sample prices. Not affiliated.</p>' +
      '<p><button class="ks-motion" id="ks-motion" type="button" aria-pressed="' + (calm ? 'false' : 'true') + '">Motion: ' + (calm ? 'off' : 'on') + '</button></p>' +
      '<p class="copy">A student project for Web Technologies by Mohid Shahzad. © ' + new Date().getFullYear() + ' KickSlot</p></div>' +
      '</div></footer>';
  }

  function nextUrl() {
    return KSx.currentNext ? KSx.currentNext() : location.pathname.split('/').pop() + location.search;
  }

  function logout() {
    KSx.api('auth.php?action=logout', { method: 'POST' })
      .then(function (r) { KSx.setSession(r); location.href = 'index.html'; })
      .catch(function (e) { KSx.toast(e.message); });
  }


  /** "just now", "5 min ago", "2 h ago", "3 Dec" (year added when not this year). Takes a server "Y-m-d H:i:s" string. */
  function relTime(s) {
    var d = new Date(String(s || '').replace(' ', 'T'));
    if (isNaN(d.getTime())) { return ''; }
    var mins = Math.floor((Date.now() - d.getTime()) / 60000);
    if (mins < 1) { return 'just now'; }
    if (mins < 60) { return mins + ' min ago'; }
    if (mins < 1440) { return Math.floor(mins / 60) + ' h ago'; }
    var o = { day: 'numeric', month: 'short' };
    if (d.getFullYear() !== new Date().getFullYear()) { o.year = 'numeric'; }
    return d.toLocaleDateString('en-GB', o);
  }
  KSx.relTime = relTime;

  /** Read-only star row. Safe HTML (numbers only). */
  KSx.stars = function (n) {
    n = Math.max(0, Math.min(5, Math.round(Number(n) || 0)));
    return '<span class="ks-stars" role="img" aria-label="' + n + ' out of 5 stars"><span aria-hidden="true">' +
      '★★★★★'.slice(0, n) + '<i>' + '★★★★★'.slice(0, 5 - n) + '</i></span></span>';
  };

  /* ---------- notification bell ---------- */
  var bell = { on: false, open: false, items: [], unread: 0, timer: null, seq: 0 };
  var BELL_ICON = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9a6 6 0 0 1 12 0c0 5 2 6 2 7H4c0-1 2-2 2-7z"/><path d="M10 20a2 2 0 0 0 4 0"/></svg>';

  function safeLink(l) {
    return typeof l === 'string' && /^[a-z0-9-]+\.html(\?[A-Za-z0-9=&%_.-]*)?$/i.test(l) ? l : '';
  }
  function bellLabel() {
    return bell.unread ? 'Notifications, ' + bell.unread + ' unread' : 'Notifications';
  }
  function bellHtml() {
    return '<span class="ks-bell-w"><button class="ks-bell" id="ks-bell" type="button" aria-expanded="false" aria-controls="ks-bell-pn" aria-label="' + esc(bellLabel()) + '">' +
      BELL_ICON + '<span class="ks-bell-n" id="ks-bell-n" hidden></span></button>' +
      '<div class="ks-bell-pn" id="ks-bell-pn" role="region" aria-label="Notifications" hidden></div></span>';
  }
  function bellList() {
    var pn = $('ks-bell-pn');
    if (!pn) { return; }
    if (!bell.items.length) { pn.innerHTML = '<p class="ks-bell-e">Nothing new yet.</p>'; return; }
    pn.innerHTML = '<ul>' + bell.items.map(function (it) {
      var inner = '<span class="ks-bell-b">' + esc(it.body) + '</span><span class="ks-bell-t">' + esc(relTime(it.created_at)) + '</span>';
      var l = safeLink(it.link), cls = it.read ? '' : ' class="new"';
      return '<li' + cls + '>' + (l ? '<a href="' + esc(l) + '">' + inner + '</a>' : '<div>' + inner + '</div>') + '</li>';
    }).join('') + '</ul>';
  }
  function bellPaint() {
    var b = $('ks-bell'), n = $('ks-bell-n');
    if (!b) { return; }
    b.setAttribute('aria-label', bellLabel());
    n.hidden = !bell.unread;
    n.textContent = bell.unread > 99 ? '99+' : String(bell.unread);
    b.setAttribute('aria-expanded', bell.open ? 'true' : 'false');
    $('ks-bell-pn').hidden = !bell.open;
    bellList();
  }
  function bellFetch() {
    var mine = ++bell.seq;
    return KSx.api('me.php?action=notifications').then(function (r) {
      if (mine !== bell.seq || !bell.on) { return; }
      bell.items = r.items || [];
      bell.unread = Number(r.unread) || 0;
      bellPaint();
    }).catch(function () {});
  }
  function bellClose(focus) {
    if (!bell.open) { return; }
    bell.open = false;
    bellPaint();
    if (focus && $('ks-bell')) { $('ks-bell').focus(); }
  }
  function bellToggle() {
    bell.open = !bell.open;
    bellPaint();
    if (bell.open && bell.unread > 0) {
      bell.unread = 0;
      KSx.api('me.php?action=read_all', { method: 'POST' }).catch(function () {});
      bellPaint();
    }
  }
  function bellMount(u) {
    bell.on = !!u;
    if (!u) { bell.open = false; bell.items = []; bell.unread = 0; return; }
    var btn = $('ks-bell');
    btn.onclick = bellToggle;
    bellPaint();
    bellFetch();
    if (!bell.timer) {
      bell.timer = setInterval(function () { if (bell.on && document.visibilityState === 'visible') { bellFetch(); } }, 60000);
      document.addEventListener('visibilitychange', function () { if (bell.on && document.visibilityState === 'visible') { bellFetch(); } });
      document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { bellClose(true); } });
      document.addEventListener('click', function (e) {
        if (bell.open && !e.target.closest('.ks-bell-w')) { bellClose(false); }
      });
    }
  }

  function paint(d) {
    var u = d && d.user, box = $('ks-user'), extra = $('ks-menu-extra');
    if (!box) { return; }
    var html;
    if (!u) {
      html = '<a class="ks-pill" href="login.html?next=' + encodeURIComponent(nextUrl()) + '">Log in</a>';
    } else if (u.role === 'player') {
      html = '<a class="ks-pill" id="ks-mb" href="bookings.html">My bookings</a>';
    } else if (u.role === 'admin') {
      html = '<a class="ks-pill" href="admin.html">Admin</a>';
    } else {
      html = '<a class="ks-pill" href="owner.html">Dashboard</a>';
    }
    if (u) { html += '<button class="ks-link ks-out" id="ks-out" type="button">Log out</button>'; html = bellHtml() + html; }
    box.innerHTML = html;
    // Owners and the admin don't book courts, so "home" is their own dashboard and Book now is hidden.
    var home = u && u.role === 'owner' ? 'owner.html' : u && u.role === 'admin' ? 'admin.html' : 'index.html';
    document.querySelectorAll('#ks-bar [data-home]').forEach(function (a) { a.setAttribute('href', home); });
    var book = $('ks-book');
    if (book) { book.hidden = !!(u && u.role !== 'player'); }
    bellMount(u);
    extra.innerHTML = u ? '<button class="ks-link ks-out-m" id="ks-out-m" type="button">Log out</button>' : '';
    var a = $('ks-out'), b = $('ks-out-m');
    if (a) { a.onclick = logout; }
    if (b) { b.onclick = logout; }
  }

  function paintCount(mine) {
    return KSx.api('bookings.php').then(function (r) {
      var n = r.bookings.filter(function (b) { return b.status === 'pending_payment' || (b.status === 'confirmed' && b.can_cancel); }).length;
      if (mine !== seq) { return; }
      var mb = $('ks-mb');
      if (mb && n) { mb.textContent = 'My bookings (' + n + ')'; }
    });
  }

  /** Re-reads the session and repaints the right side of the nav. Never rejects. */
  function refreshUser() {
    var mine = ++seq;
    return mounted.then(function () {
      if (!KSx.me) { return paint(null); }
      return KSx.me().then(function (d) {
        if (mine !== seq) { return; }
        paint(d);
        if (d.user && d.user.role === 'player') { return paintCount(mine).catch(function () {}); }
      });
    }).catch(function () { paint(null); });
  }

  /* Motion: the footer switch (localStorage ks-motion = on|off) overrides the OS reduced-motion setting; unset follows the OS. */
  /* Cookie settings (footer button). ks-cookies = {choices, maps}; both are on until someone turns them off.
     choices: may we remember the motion switch after the browser closes. maps: may we load the map from outside sites. */
  var prefs = { choices: true, maps: true };
  try {
    var savedPrefs = JSON.parse(localStorage.getItem('ks-cookies')) || {};
    prefs.choices = savedPrefs.choices !== false;
    prefs.maps = savedPrefs.maps !== false;
  } catch (e) {}
  KSx.prefs = prefs;
  var motionPref = null;
  try { motionPref = sessionStorage.getItem('ks-motion') || (prefs.choices ? localStorage.getItem('ks-motion') : null); } catch (e) {}
  var osCalm = !!(window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches);
  var calm = V2 ? motionPref === 'off' : (motionPref === 'off' || (motionPref !== 'on' && osCalm));
  document.documentElement.setAttribute('data-motion', calm ? 'off' : 'on');
  KSx.calm = function () { return calm; };
  // Sport cursors: on pages for players only, never on the owner and admin work pages. Motion off brings the normal pointer back.
  document.addEventListener('DOMContentLoaded', function () {
    if (!calm && V2 && !/^(owner|admin)/.test(document.body.dataset.page || '')) { document.documentElement.classList.add('ks-cur'); }
  });

  /** Charts start empty and grow when scrolled into view (instantly when motion is off). */
  var growIo = null;
  KSx.grow = function (el) {
    if (!el || el.classList.contains('go')) { return; }
    el.classList.add('ks-chart');
    if (calm || !('IntersectionObserver' in window)) { el.classList.add('go'); return; }
    growIo = growIo || new IntersectionObserver(function (entries) {
      entries.forEach(function (en) { if (en.isIntersecting) { en.target.classList.add('go'); growIo.unobserve(en.target); } });
    }, { threshold: 0.25 });
    growIo.observe(el);
  };

  /** A press is always seen: .down stays on for at least 120 ms, even on a quick tap or the Enter key. */
  var KEYS = '.ks-btn,.btn,.np,.lg-prov,.ks-chip,.sports button,.ks-atabs button,.ks-slot,.ks-pill,.ks-menu,.ks-bell,.lg-pause,.vc,.ks-area,.ks-lcard';
  function pressable(e) { var b = e.target.closest && e.target.closest(KEYS); return b && !b.disabled ? b : null; }
  function letGo(b, since) { setTimeout(function () { b.classList.remove('down'); }, Math.max(0, 120 - (Date.now() - since))); }
  document.addEventListener('pointerdown', function (e) {
    var b = pressable(e), since = Date.now();
    if (!b || e.button) { return; }
    b.classList.add('down');
    var up = function () { letGo(b, since); removeEventListener('pointerup', up); removeEventListener('pointercancel', up); };
    addEventListener('pointerup', up); addEventListener('pointercancel', up);
  });
  document.addEventListener('click', function (e) {
    var b = e.detail === 0 && pressable(e); // keyboard
    if (b) { b.classList.add('down'); letGo(b, Date.now()); }
  });
  addEventListener('pageshow', function () { document.querySelectorAll('.down').forEach(function (b) { b.classList.remove('down'); }); });

  function motionSwitch() {
    var b = document.getElementById('ks-motion');
    if (!b) { return; }
    b.onclick = function () {
      var v = calm ? 'on' : 'off';
      // Not allowed to remember: keep it for this tab only.
      try {
        if (prefs.choices) { localStorage.setItem('ks-motion', v); sessionStorage.removeItem('ks-motion'); }
        else { sessionStorage.setItem('ks-motion', v); }
      } catch (e) {}
      location.reload();
    };
  }

  function cookieRow(name, title, text, on, locked) {
    return '<label class="ck-row"><span><b>' + title + '</b><small>' + text + '</small></span>' +
      '<input type="checkbox" role="switch" name="' + name + '"' + (on ? ' checked' : '') + (locked ? ' disabled' : '') + '></label>';
  }
  function openCookies() {
    var d = $('ks-cookies');
    if (!d) {
      d = document.createElement('dialog');
      d.id = 'ks-cookies'; d.className = 'ck'; d.setAttribute('aria-labelledby', 'ck-h');
      document.body.appendChild(d);
      d.addEventListener('click', function (e) { if (e.target === d || e.target.closest('[data-close]')) { d.close(); } });
      d.addEventListener('submit', function (e) {
        e.preventDefault();
        var f = e.target, next = { choices: f.choices.checked, maps: f.maps.checked };
        try {
          localStorage.setItem('ks-cookies', JSON.stringify(next));
          if (!next.choices) { localStorage.removeItem('ks-motion'); }
        } catch (err) {
          $('ck-err').textContent = 'Your browser is blocking storage, so this can’t be saved.';
          return;
        }
        d.close();
        location.reload(); // maps and motion are set up when the page loads
      });
    }
    d.innerHTML = '<form><h2 class="x" id="ck-h">Cookie settings</h2><p>KickSlot has no ads and no tracking cookies.</p>' +
      cookieRow('login', 'Login cookie', 'Keeps you logged in and your booking safe. The site needs it.', true, true) +
      cookieRow('choices', 'Remember my choices', 'Keeps your motion setting after you close the browser.', prefs.choices) +
      cookieRow('maps', 'Maps', 'Loads maps from OpenStreetMap and unpkg, which can see your IP address.', prefs.maps) +
      '<p class="ck-err" id="ck-err" role="alert"></p><div class="ck-b"><button class="ks-btn" type="submit">Save</button>' +
      '<button class="ks-btn ghost" type="button" data-close>Cancel</button><a href="privacy.html">Privacy policy</a></div></form>';
    d.showModal();
  }
  document.addEventListener('click', function (e) {
    if (e.target.closest && e.target.closest('[data-cookies]')) { openCookies(); }
  });

  /** Moving grid, roaming glows and a pointer spotlight behind the shell content. */
  function background() {
    var shell = document.querySelector('.ks-shell');
    if (!shell || shell.querySelector('.ks-bg')) { return; }
    var bg = document.createElement('div');
    bg.className = 'ks-bg';
    bg.setAttribute('aria-hidden', 'true');
    bg.innerHTML = '<div class="ks-bg-in"><i class="ks-grid"></i><i class="ks-orb a"></i><i class="ks-orb b"></i><i class="ks-spot"></i></div>';
    shell.insertBefore(bg, shell.firstChild);
    if (calm || !matchMedia('(pointer: fine)').matches) { return; }
    var spot = bg.querySelector('.ks-spot'), x = 0, y = 0, queued = false;
    document.addEventListener('pointermove', function (e) {
      var r = shell.getBoundingClientRect();
      x = e.clientX - r.left; y = e.clientY;
      var g = e.target.closest && e.target.closest('.ks-card,.ks-b,.ks-btn,.ks-bk,.ks-area');
      if (g) { var gr = g.getBoundingClientRect(); g.style.setProperty('--gx', (e.clientX - gr.left) + 'px'); g.style.setProperty('--gy', (e.clientY - gr.top) + 'px'); }
      if (queued) { return; }
      queued = true;
      requestAnimationFrame(function () {
        queued = false;
        spot.style.setProperty('--mx', x + 'px');
        spot.style.setProperty('--my', y + 'px');
        spot.classList.add('on');
      });
    }, { passive: true });
  }

  /** Sections and cards below the fold fade up once when scrolled into view. Content in view at load is never hidden. */
  function reveal() {
    if (calm || !('IntersectionObserver' in window)) { return; }
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (en.isIntersecting) { en.target.classList.add('in'); io.unobserve(en.target); }
      });
    }, { rootMargin: '0px 0px -8% 0px' });
    KSx.reveal = function (root) {
      (root || document).querySelectorAll('main > section:not(:first-child), main .ks-b, main .ks-card').forEach(function (el) {
        if (el.classList.contains('ks-rv') || el.closest('.ks-rv')) { return; }
        if (el.getBoundingClientRect().top < innerHeight) { return; }
        el.classList.add('ks-rv');
        io.observe(el);
      });
    };
    KSx.reveal();
  }

  function mount() {
    var nav = $('ks-nav'), foot = $('ks-footer'), page = document.body.dataset.page || '';
    if (!V2) { background(); reveal(); }
    else {
      var onScroll = function () { var b = $('ks-bar'); if (b) { b.classList.toggle('scrolled', scrollY > 40); } };
      addEventListener('scroll', onScroll, { passive: true });
      setTimeout(onScroll, 0);
    }
    if (nav) {
      nav.innerHTML = navHtml(page);
      var bar = $('ks-bar'), btn = $('ks-menu');
      btn.onclick = function () {
        var open = bar.classList.toggle('open');
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      };
      document.addEventListener('click', function (e) {
        if (bar.classList.contains('open') && !e.target.closest('#ks-links, #ks-menu')) { btn.click(); }
      });
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && bar.classList.contains('open')) { btn.click(); btn.focus(); }
      });
    }
    if (foot) { foot.innerHTML = footHtml(); motionSwitch(); }
    mountedResolve();
    if (nav) { refreshUser(); }
  }

  KSx.layout = { refreshUser: refreshUser };
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', mount); } else { mount(); }
})();
