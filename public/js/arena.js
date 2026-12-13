(function () {
  var api = KS.api, esc = KS.esc, rs = KS.rs, toast = KS.toast, $ = function (s) { return document.querySelector(s); };
  var qs = new URLSearchParams(location.search);
  var S = { arena: null, user: null, dates: [], date: qs.get('date') || '', court: null, slots: [], sel: [], quote: null,
    players: 0, mode: 'online', busy: false, sport: '' };
  var gridSeq = 0, quoteSeq = 0;

  /* ---------- helpers ---------- */
  function hourText(h) {
    var x = h % 24, n = x % 12 || 12;
    return n + ' ' + (x < 12 ? 'AM' : 'PM');
  }
  /** Relative image paths only: no scheme, no protocol-relative or backslash tricks. */
  function safePhoto(p) {
    p = String(p || '').trim();
    return !!p && !/^[a-z][a-z0-9+.\-]*:/i.test(p) && p.indexOf('//') !== 0 && p.indexOf('\\') < 0;
  }
  function mapLink(a) {
    if (/^https?:\/\//i.test(a.map_url || '')) { return a.map_url; }
    if (a.lat != null && a.lng != null) { return 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(a.lat + ',' + a.lng); }
    return '';
  }
  function validWa(a) { return /^03\d{9}$/.test(a.whatsapp || ''); }
  /** Courts of the active sport tab (all courts when the arena has one sport). */
  function sportCourts() {
    return S.arena.courts.filter(function (c) { return !S.sport || c.sport_slug === S.sport; });
  }
  function googleLine(a) {
    var r = Number(a.google_rating), n = Number(a.google_count);
    if (a.google_rating == null || !isFinite(r) || r <= 0) { return ''; }
    var txt = '★ ' + r.toFixed(1) + ' on Google' + (isFinite(n) && n > 0 ? ' (' + n + ')' : '');
    var link = mapLink(a);
    return link ? '<a class="ks-glink" href="' + esc(link) + '" target="_blank" rel="noopener">' + esc(txt) + '</a>' : '<span class="ks-glink">' + esc(txt) + '</span>';
  }
  function shareUrl() {
    return location.origin + location.pathname + '?id=' + encodeURIComponent(S.arena.id) + '&date=' + encodeURIComponent(S.date) + (S.sport && (S.arena.sports || []).length > 1 ? '&sport=' + encodeURIComponent(S.sport) : '');
  }
  var ICON = {
    wa: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M3 21l1.6-4.8A9 9 0 1 1 8 19.5z"/><path d="M9 8.5c0 3 3 6 6 6l1-1.5-2-1-1 .8c-1-.4-2-1.4-2.4-2.400l.8-1-1-2z"/></svg>',
    call: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2z"/></svg>'
  };

  function pickedLabels() {
    return S.sel.map(function (h) {
      var s = S.slots.filter(function (x) { return x.hour === h; })[0];
      return s ? s.label : String(h);
    });
  }

  /* ---------- gallery ---------- */
  function renderGallery() {
    var a = S.arena, ph = (a.photos || []).filter(safePhoto), g = $('#gal');
    if (!ph.length) {
      g.innerHTML = '<div class="ks-gal-hero ks-glass">' + KS.pitch(S.sport, { hue: KS.pitchHue(a.id), label: a.name }) + '</div>';
      return;
    }
    g.innerHTML = '<div class="ks-gal" id="galr" role="region" aria-label="Photos of ' + esc(a.name) + '. Use the left and right arrow keys to scroll." tabindex="0">' +
      ph.map(function (p, i) {
        return '<figure class="ks-glass"><img src="' + esc(p) + '" alt="' + esc(a.name + ' photo ' + (i + 1) + ' of ' + ph.length) + '"' + (i ? ' loading="lazy"' : '') + '></figure>';
      }).join('') + '</div>';
    $('#galr').addEventListener('keydown', function (ev) {
      var d = ev.key === 'ArrowRight' ? 1 : ev.key === 'ArrowLeft' ? -1 : 0;
      if (!d) { return; }
      ev.preventDefault();
      this.scrollBy({ left: d * this.clientWidth * 0.8, behavior: document.documentElement.getAttribute('data-motion') === 'off' ? 'auto' : 'smooth' });
    });
  }

  /* ---------- title, actions ---------- */
  /** "3 tables", "2 turfs", or "2 turfs and nets" when units are mixed. */
  function courtCount(a) {
    var n = a.courts.length, units = [];
    a.courts.forEach(function (c) { var u = c.unit || 'court'; if (units.indexOf(u) < 0) { units.push(u); } });
    var plural = function (u) { return n === 1 ? u : (/ch$|sh$|s$/.test(u) ? u + 'es' : u + 's'); };
    return n + ' ' + (units.length ? units.map(plural).join(' and ') : plural('court'));
  }

  function renderHead() {
    var a = S.arena;
    document.title = a.name + ' - KickSlot';
    $('#head').innerHTML = '<h1 class="ks-h1 ks-ap-name">' + esc(a.name) + '</h1>' +
      '<p class="ks-card-meta ks-ratings">' + (Number(a.rating_count) > 0 ? '<span>★ ' + esc(Number(a.rating_avg).toFixed(1)) + ' KickSlot (' + esc(a.rating_count) + (Number(a.rating_count) === 1 ? ' review' : ' reviews') + ')</span>' : '<span>No KickSlot reviews yet</span>') +
        (googleLine(a) ? googleLine(a) : '') + '</p>' +
      '<p class="ks-card-meta">' + esc(a.address || (a.area + ', ' + a.city)) + '</p>' +
      ((a.sports || []).length ? '<div class="ks-badges">' + a.sports.map(function (s) { return '<span class="ks-badge">' + esc(s.name) + '</span>'; }).join('') + '</div>' : '') +
      '<div class="ks-ap-tags"><span class="ks-tag lime">' + esc(hourText(Number(a.open_hour)) + ' – ' + hourText(Number(a.close_hour))) + '</span>' +
      '<span class="ks-tag">60 min slots</span><span class="ks-tag">' + courtCount(a) + '</span></div>';
    var d = $('#desc'); d.textContent = a.description || ''; d.hidden = !a.description;
    var f = a.facilities || [];
    $('#facs').innerHTML = f.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('');
    $('#facs').hidden = !f.length;
  }

  function renderActions() {
    var a = S.arena, h = '';
    if (validWa(a)) { h += '<a class="ks-btn" id="a-wa" target="_blank" rel="noopener">' + ICON.wa + 'WhatsApp</a>'; }
    if (/^[0-9+\-\s]{7,20}$/.test(a.phone || '')) { h += '<a class="ks-btn ghost" id="a-call" href="tel:' + esc(String(a.phone).replace(/[^0-9+]/g, '')) + '">' + ICON.call + 'Call ' + esc(a.phone) + '</a>'; }
    var site = KS.safeLink(a.link_url);
    if (site) { h += '<a class="ks-btn ghost" id="a-site" href="' + esc(site) + '" target="_blank" rel="noopener">Website</a>'; }
    h += '<div class="ks-share" role="group" aria-label="Share this arena"><span class="ks-tag">Share</span>' +
      '<a class="ks-chip" id="s-wa" target="_blank" rel="noopener">WhatsApp</a>' +
      '<a class="ks-chip" id="s-fb" target="_blank" rel="noopener">Facebook</a>' +
      '<a class="ks-chip" id="s-x" target="_blank" rel="noopener">X</a>' +
      '<button class="ks-chip" id="s-copy" type="button">Copy link</button></div>';
    $('#acts').innerHTML = h;
    $('#s-copy').onclick = copyLink;
    updateLinks();
  }

  /** Hrefs depend on the chosen date, so refresh them whenever it changes. */
  function updateLinks() {
    var a = S.arena, url = shareUrl(), set = function (id, v) { var e = $(id); if (e) { e.href = v; } };
    if (validWa(a)) {
      var msg = 'Hi, I found ' + a.name + ' on KickSlot. Is ' + KS.longDate(S.date) + ' free?';
      set('#a-wa', 'https://wa.me/92' + a.whatsapp.slice(1) + '?text=' + encodeURIComponent(msg));
    }
    var txt = a.name + ' on KickSlot';
    set('#s-wa', 'https://wa.me/?text=' + encodeURIComponent(txt + ' ' + url));
    set('#s-fb', 'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(url));
    set('#s-x', 'https://twitter.com/intent/tweet?url=' + encodeURIComponent(url) + '&text=' + encodeURIComponent(txt));
  }

  function copyLink() {
    var url = shareUrl();
    function fallback() {
      var t = document.createElement('textarea'), ok = false;
      t.value = url; t.setAttribute('readonly', ''); t.style.cssText = 'position:fixed;left:-9999px;top:0';
      document.body.appendChild(t); t.select();
      try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
      document.body.removeChild(t);
      toast(ok ? 'Link copied' : 'Copy this link: ' + url);
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(url).then(function () { toast('Link copied'); }, fallback);
    } else { fallback(); }
  }

  /* ---------- location + similar ---------- */
  function renderLocation() {
    var a = S.arena, link = mapLink(a), hasPos = a.lat != null && a.lng != null;
    if (!link) { return; }
    $('#loc').innerHTML = (hasPos ? '<div class="ks-loc-map" id="locmap" role="region" aria-label="Map showing the location of ' + esc(a.name) + '"></div>' : '') +
      '<div class="ks-loc-bd"><p>' + esc(a.address || (a.area + ', ' + a.city)) + '</p>' +
      '<a class="ks-btn ghost" href="' + esc(link) + '" target="_blank" rel="noopener">Open in Google Maps</a></div>';
    $('#locw').hidden = false;
    if (!hasPos) { return; }
    KS.maps.loadLeaflet().then(function (L) {
      var box = document.getElementById('locmap');
      if (!box) { return; }
      if (!L) { console.warn('KickSlot: map could not load (offline?); showing link only.'); box.remove(); return; }
      var map = L.map(box, KS.maps.mapOptions({
        center: [a.lat, a.lng], zoom: 15, scrollWheelZoom: false, dragging: !L.Browser.mobile, tap: false
      }));
      KS.maps.tiles(map);
      L.marker([a.lat, a.lng], { icon: KS.maps.pinIcon(true), title: a.name, alt: a.name, keyboard: false }).addTo(map);
      map.invalidateSize();
    }).catch(function () { var b = document.getElementById('locmap'); if (b) { b.remove(); } });
  }

  /** Similar arenas are priced for the chosen sport, so refetch on a tab change. */
  function loadSimilar() {
    return api('arenas.php?id=' + encodeURIComponent(S.arena.id) + (S.sport ? '&sport=' + encodeURIComponent(S.sport) : ''))
      .then(function (r) { S.arena.similar = r.arena.similar; renderSimilar(); })
      .catch(function () {});
  }

  function renderSimilar() {
    var list = (S.arena.similar || []).slice(0, 3);
    if (!list.length) { return; }
    $('#sim').innerHTML = list.map(function (b) {
      return '<a class="ks-card" href="arena.html?id=' + encodeURIComponent(b.id) + '&amp;date=' + encodeURIComponent(S.date) + '">' +
        '<div class="ks-card-im">' + KS.pitch(S.sport, { hue: KS.pitchHue(b.id), decorative: true }) + '</div><div class="ks-card-bd"><h3>' + esc(b.name) + '</h3>' +
        '<div class="ks-card-meta">' + esc(b.area) + '</div>' +
        '<div class="ks-card-ft"><span class="ks-tag lime">From ' + esc(rs(b.min_price)) + '</span><span class="ks-tag">View slots</span></div></div></a>';
    }).join('');
    $('#simw').hidden = false;
  }

  /* ---------- booking: courts, days, slots ---------- */
  function renderSportTabs() {
    var sp = S.arena.sports || [], el = $('#sportTabs');
    $('#ap').setAttribute('data-cur', S.sport || 'futsal'); // the cursor matches the sport you are booking
    el.hidden = sp.length < 2;
    if (sp.length > 1 && markRow(el, 'sport', sp.map(function (x) { return x.slug; }), S.sport)) { return; }
    el.innerHTML = sp.length < 2 ? '' : sp.map(function (x) {
      return '<button type="button" class="ks-slot" data-sport="' + esc(x.slug) + '" aria-pressed="' + (x.slug === S.sport) + '">' + esc(x.name) + '</button>';
    }).join('');
  }

  /** How many people can share the cost: [choices, the one picked first]. Two is enough for a singles game. */
  var PLAYERS = {
    futsal: [[6, 8, 10, 12, 14], 10], cricket: [[6, 8, 10, 12, 14, 16], 10], padel: [[2, 4], 4],
    badminton: [[2, 3, 4], 2], 'table-tennis': [[2, 3, 4], 2], snooker: [[2, 3, 4], 2]
  };
  function playerRule() { return PLAYERS[S.sport] || [[2, 4, 6, 8, 10, 12, 14], 2]; }

  /** Marks the chosen button without rebuilding the row, so nothing flashes. False = not this row, build it. */
  function markRow(box, key, values, picked) {
    var bs = box.querySelectorAll('[data-' + key + ']');
    if (!bs.length || bs.length !== values.length) { return false; }
    for (var i = 0; i < bs.length; i++) { if (bs[i].dataset[key] !== String(values[i])) { return false; } }
    bs.forEach(function (b) { b.setAttribute('aria-pressed', b.dataset[key] === String(picked) ? 'true' : 'false'); });
    return true;
  }

  function renderCourts() {
    var c = sportCourts();
    $('#courts').style.display = c.length > 1 ? '' : 'none';
    if (markRow($('#courts'), 'court', c.map(function (x) { return x.id; }), S.court.id)) { return; }
    $('#courts').innerHTML = c.map(function (x) {
      return '<button type="button" class="ks-slot" data-court="' + esc(x.id) + '" aria-pressed="' + (x.id === S.court.id) + '">' + esc(x.name) + '</button>';
    }).join('');
  }

  function renderDays() {
    if (markRow($('#days'), 'date', S.dates, S.date)) { return; }
    $('#days').innerHTML = S.dates.map(function (d, i) {
      return '<button type="button" class="ks-slot" data-date="' + esc(d) + '" aria-pressed="' + (d === S.date) + '">' + esc(KS.dayLabel(d, i)) + '</button>';
    }).join('');
  }

  var STATUS_TEXT = { booked: 'Booked', held: 'Held', blocked: 'Blocked', past: 'Passed', mine: 'Yours' };

  function renderSlots() {
    var box = $('#slots');
    if (!S.slots.length) { box.innerHTML = '<p class="ks-note">No slots to show.</p>'; return; }
    var had = box.querySelectorAll('[data-hour]');
    var same = had.length === S.slots.length && S.slots.every(function (s, i) { return had[i].dataset.hour === String(s.hour); });
    if (!same) { box.innerHTML = S.slots.map(function (s) { return '<button type="button" data-hour="' + s.hour + '">' + esc(s.label) + '<small></small></button>'; }).join(''); had = box.querySelectorAll('[data-hour]'); }
    // Same hours as before: change the buttons that are there, so a tap never rebuilds the grid.
    S.slots.forEach(function (s, i) {
      var b = had[i], free = s.status === 'free';
      var picked = s.status === 'free' && S.sel.indexOf(s.hour) >= 0;
      var k = picked ? 'sel' : s.status;
      var sub = picked ? 'Picked' : s.status === 'free' ? rs(s.price) : STATUS_TEXT[s.status] || s.status;
      b.className = 'ks-slot st-' + k + (picked ? ' sel' : '') + (b.classList.contains('down') ? ' down' : '');
      b.disabled = !free;
      if (free) { b.setAttribute('aria-pressed', picked ? 'true' : 'false'); } else { b.removeAttribute('aria-pressed'); }
      b.querySelector('small').textContent = sub;
    });
  }

  /** The WhatsApp box: this visit's choice, or else what the player chose last time. */
  function waOn() { return typeof S.wa === 'boolean' ? S.wa : !!(S.quote && S.quote.whatsapp && S.quote.whatsapp.on); }

  function renderPanel() {
    var p = $('#panel');
    p.inert = false; p.removeAttribute('aria-busy');
    if (!S.sel.length) { p.innerHTML = '<p class="ks-note">Tap free slots to pick one or more hours.</p>'; return; }
    var n = S.sel.length;
    var head = '<h3 class="ks-ck-h">' + n + ' hour' + (n > 1 ? 's' : '') + ': ' + esc(pickedLabels().join(', ')) + '</h3>';
    if (!S.user) {
      var tot = S.sel.reduce(function (t, h) { return t + S.slots.filter(function (x) { return x.hour === h; })[0].price; }, 0);
      p.innerHTML = head + '<div class="ks-pr">' + rs(tot) + '</div><p class="ks-note">Total before online discount</p>' +
        (S.nonPlayer ? '<p class="ks-note">Log in as a player to book.</p>'
          : '<p class="ks-note">Log in to see your payment options.</p><button class="ks-btn" id="confirm" type="button">Log in to book</button>');
      return;
    }
    var q = S.quote;
    if (!q) { p.innerHTML = head + '<p class="ks-note">Working out the price...</p>'; return; }
    var pct = S.arena.online_discount_pct;
    var gOk = q.ground_allowed;
    if (!gOk && S.mode === 'ground') { S.mode = 'online'; }
    var total = q[S.mode].total_rs;
    var rule = playerRule();
    if (rule[0].indexOf(S.players) < 0) { S.players = rule[1]; }
    var per = Math.ceil(total / S.players);
    p.innerHTML = head +
      '<div class="ks-ck-row"><span class="ks-pr">' + rs(total) + '</span><label class="ks-field"><span>Players</span><select id="players">' +
      rule[0].map(function (x) { return '<option' + (x === S.players ? ' selected' : '') + '>' + x + '</option>'; }).join('') +
      '</select></label></div>' +
      '<p class="ks-note">Split ' + S.players + ' ways: ' + rs(per) + ' each</p>' +
      '<label class="ks-opt"><input type="radio" name="mode" value="online"' + (S.mode === 'online' ? ' checked' : '') + '><span><b>Pay online, save ' +
      esc(pct) + '%</b><small>' + rs(q.online.pay_now_rs) + ' now</small></span></label>' +
      '<label class="ks-opt' + (gOk ? '' : ' off') + '"><input type="radio" name="mode" value="ground"' + (S.mode === 'ground' ? ' checked' : '') + (gOk ? '' : ' disabled') +
      '><span><b>Pay at ground: ' + rs(q.ground.pay_now_rs) + ' deposit now, ' + rs(q.ground.due_at_ground_rs) + ' at the ground</b>' +
      (gOk ? '' : '<small>Pay online only after 2 missed bookings</small>') + '</span></label>' +
      (q.whatsapp ? '<label class="ks-opt"><input type="checkbox" id="wa"' + (waOn() ? ' checked' : '') + '><span><b>Send my booking details on WhatsApp</b><small>To ' +
        esc(q.whatsapp.phone) + '</small></span></label>' : '') +
      '<button class="ks-btn" id="confirm" type="button"' + (S.busy ? ' disabled' : '') + '>Confirm booking</button>' +
      '<p class="ks-note">Your slot is held for 10 minutes while you pay.</p>';
  }

  function refreshQuote() {
    var mine = ++quoteSeq;
    S.quote = null;
    if (!S.sel.length || !S.user) { renderPanel(); return; }
    // The old price stays up, but can't be used, until the new one arrives. Only a slow answer shows as waiting.
    $('#panel').inert = true;
    setTimeout(function () { if (mine === quoteSeq && !S.quote) { $('#panel').setAttribute('aria-busy', 'true'); } }, 400);
    api('bookings.php?action=quote', { method: 'POST', body: { court_id: S.court.id, date: S.date, hours: S.sel } })
      .then(function (q) { if (mine === quoteSeq) { S.quote = q; renderPanel(); } })
      .catch(function (e) {
        if (mine !== quoteSeq) { return; }
        $('#panel').inert = false; $('#panel').removeAttribute('aria-busy');
        $('#panel').innerHTML = '<p class="ks-err">' + esc(e.message) + '</p>';
      });
  }

  function loadGrid() {
    var mine = ++gridSeq;
    $('#slots').setAttribute('aria-busy', 'true');
    return api('slots.php?court_id=' + encodeURIComponent(S.court.id) + '&date=' + encodeURIComponent(S.date)).then(function (r) {
      if (mine !== gridSeq) { return; }
      S.slots = r.slots;
      var free = {};
      S.slots.forEach(function (s) { if (s.status === 'free') { free[s.hour] = 1; } });
      var before = S.sel.length;
      S.sel = S.sel.filter(function (h) { return free[h]; });
      $('#slots').inert = false;
      renderSlots();
      $('#slots').removeAttribute('aria-busy');
      if (S.sel.length !== before || !S.quote) { refreshQuote(); } else { renderPanel(); }
    }).catch(function (e) {
      if (mine === gridSeq) { $('#slots').inert = false; $('#slots').removeAttribute('aria-busy'); $('#slots').innerHTML = '<p class="ks-note">' + esc(e.message) + '</p>'; }
    });
  }

  /** Court or day changed: drop the picks and lock the old grid so nothing stale can be tapped. It keeps its place until the new hours arrive. */
  function resetGrid() {
    S.slots = []; S.sel = []; S.quote = null; quoteSeq++;
    $('#slots').inert = true;
    renderPanel();
  }

  function setUrl() {
    try { history.replaceState(null, '', 'arena.html?id=' + encodeURIComponent(S.arena.id) + '&date=' + encodeURIComponent(S.date) + (S.sport && (S.arena.sports || []).length > 1 ? '&sport=' + encodeURIComponent(S.sport) : '')); } catch (e) {}
    updateLinks();
  }

  function confirmBooking() {
    if (!S.user) {
      location.href = 'login.html?next=' + encodeURIComponent(KS.currentNext());
      return;
    }
    if (S.busy || !S.quote) { return; }
    S.busy = true;
    $('#confirm').disabled = true;
    var mode = S.mode, held = false;
    var body = { court_id: S.court.id, date: S.date, hours: S.sel, mode: mode };
    if (S.quote.whatsapp) { body.whatsapp = waOn(); }
    api('bookings.php?action=create', { method: 'POST', body: body })
      .then(function (r) {
        held = true;
        return api('payments.php?action=begin', { method: 'POST', body: { booking_id: Number(r.booking.id) } });
      })
      .then(function (p) { location.href = p.redirect; })
      .catch(function (e) {
        S.busy = false;
        if (held) {
          toast('Your slot is held. Finish paying from My bookings.');
          S.sel = [];
          if (KS.layout) { KS.layout.refreshUser(); }
          loadGrid().then(function () {
            $('#panel').innerHTML = '<p class="ks-err">Your slot is held. Finish paying from <a href="bookings.html">My bookings</a>.</p>';
          });
          return;
        }
        if (e.code === 'login_required') {
          location.href = 'login.html?next=' + encodeURIComponent(KS.currentNext());
          return;
        }
        toast(e.message);
        if (e.code === 'slot_taken' || e.code === 'slot_unavailable') { loadGrid(); } else { renderPanel(); }
      });
  }

  function bind() {
    $('#sportTabs').onclick = function (ev) {
      var b = ev.target.closest('[data-sport]');
      if (!b || b.dataset.sport === S.sport) { return; }
      S.sport = b.dataset.sport; S.players = 0;
      S.court = sportCourts()[0];
      resetGrid(); setUrl(); renderSportTabs(); renderCourts();
      if (!(S.arena.photos || []).filter(safePhoto).length) { renderGallery(); }
      loadGrid(); loadSimilar();
      var sb = $('#sportTabs [data-sport="' + S.sport + '"]'); if (sb) { sb.focus(); }
    };
    $('#courts').onclick = function (ev) {
      var b = ev.target.closest('[data-court]');
      if (!b) { return; }
      var c = sportCourts().filter(function (x) { return String(x.id) === b.dataset.court; })[0];
      if (!c || c === S.court) { return; }
      S.court = c; resetGrid(); renderCourts(); loadGrid();
      var cb = $('#courts [data-court="' + c.id + '"]'); if (cb) { cb.focus(); }
    };
    $('#days').onclick = function (ev) {
      var b = ev.target.closest('[data-date]');
      if (!b || b.dataset.date === S.date) { return; }
      S.date = b.dataset.date; resetGrid(); setUrl(); renderDays(); loadGrid();
      var db = $('#days [data-date="' + S.date + '"]'); if (db) { db.focus(); }
    };
    $('#slots').onclick = function (ev) {
      var b = ev.target.closest('[data-hour]');
      if (!b || b.disabled) { return; }
      var h = Number(b.dataset.hour), i = S.sel.indexOf(h);
      if (i >= 0) { S.sel.splice(i, 1); } else { S.sel.push(h); S.sel.sort(function (x, y) { return x - y; }); }
      renderSlots();
      refreshQuote();
      var again = $('#slots [data-hour="' + h + '"]');
      if (again) { again.focus(); }
    };
    $('#panel').onchange = function (ev) {
      if (ev.target.id === 'players') { S.players = Number(ev.target.value); renderPanel(); var pl = $('#players'); if (pl) { pl.focus(); } }
      if (ev.target.id === 'wa') { S.wa = ev.target.checked; }
      if (ev.target.name === 'mode') { S.mode = ev.target.value; renderPanel(); var r = $('input[name="mode"]:checked'); if (r) { r.focus(); } }
    };
    $('#panel').onclick = function (ev) {
      if (ev.target.id === 'confirm') { confirmBooking(); }
    };
  }

  /* ---------- reviews ---------- */
  var rv = { page: 0, shown: 0, total: 0, busy: false };
  function reviewItem(r) {
    return '<li class="ks-glass ks-rv-i"><div class="ks-rv-h">' + KS.stars(r.stars) + '<b>' + esc(r.player_first_name || 'Player') + '</b>' +
      '<span class="ks-tag">' + esc(KS.relTime(r.created_at)) + '</span></div>' +
      (r.body ? '<p>' + esc(r.body) + '</p>' : '') + '</li>';
  }
  function renderReviewSummary() {
    var a = S.arena, n = Number(a.rating_count) || 0;
    $('#rv-sum').innerHTML = n ? '<p class="ks-rv-avg"><b>' + esc(Number(a.rating_avg).toFixed(1)) + '</b> ' + KS.stars(Math.round(Number(a.rating_avg))) +
      ' <span>' + esc(n) + (n === 1 ? ' review' : ' reviews') + '</span></p>' : '';
  }
  function loadReviews() {
    if (rv.busy) { return; }
    rv.busy = true;
    var more = $('#rv-more'), next = rv.page + 1;
    more.disabled = true;
    return api('reviews.php?arena=' + encodeURIComponent(S.arena.id) + '&page=' + next).then(function (d) {
      rv.page = next; rv.total = d.total; rv.shown += d.reviews.length;
      $('#rv-list').insertAdjacentHTML('beforeend', d.reviews.map(reviewItem).join(''));
      $('#rv-msg').textContent = rv.total ? '' : 'No reviews yet. Players can review after they play here.';
      more.hidden = rv.shown >= rv.total || !d.reviews.length;
      if (KS.reveal) { KS.reveal($('#rvw')); }
    }).catch(function (e) { $('#rv-msg').textContent = e.message; })
      .then(function () { rv.busy = false; more.disabled = false; });
  }

  /* ---------- boot ---------- */
  function fail(html) { $('#msg').innerHTML = html; $('#msg').hidden = false; }

  var id = qs.get('id');
  if (!id) { fail('No arena chosen. <a href="arenas.html">Back to arenas</a>'); return; }

  KS.me().then(function (m) { S.user = m.user && m.user.role === 'player' ? m.user : null; S.nonPlayer = !!m.user && !S.user; })
    .catch(function () {}) // the shared nav reports a me() failure itself
    .then(function () { return Promise.all([api('arenas.php?id=' + encodeURIComponent(id)), api('arenas.php?areas=1')]); })
    .then(function (r) {
      S.arena = r[0].arena;
      S.dates = r[1].dates;
      if (S.dates.indexOf(S.date) < 0) { S.date = S.dates[0]; }
      var sp = S.arena.sports || [], want = qs.get('sport') || '';
      S.sport = sp.some(function (x) { return x.slug === want; }) ? want : (sp[0] ? sp[0].slug : '');
      S.court = sportCourts()[0];
      $('#msg').hidden = true;
      $('#ap').hidden = false;
      if ($('#aph')) { $('#aph').hidden = false; }
      renderGallery(); renderHead(); renderActions(); renderLocation(); renderSimilar(); loadSimilar();
      renderReviewSummary(); $('#rv-more').addEventListener('click', loadReviews); loadReviews();
      if (!S.court) { $('#bk-h').hidden = true; document.querySelector('.ks-ap-cols').hidden = true; fail('No courts listed yet.'); return; }
      renderSportTabs(); renderCourts(); renderDays(); bind(); setUrl();
      return loadGrid();
    })
    .catch(function (e) { fail(esc(e.message) + ' <a href="arenas.html">Back to arenas</a>'); });
})();
