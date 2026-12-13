(function () {
  var api = KS.api, esc = KS.esc, rs = KS.rs;
  function $(s) { return document.querySelector(s); }

  var MAX_ANY = 6000;
  var dates = [], date = '', seq = 0, current = [];
  var L = null, map = null, markers = {}, activeId = null, mapReady = false;
  var detailCache = {}, photoOf = {};
  // The map column keeps its place from the start, so the list doesn't jump when the map arrives.
  var wantMap = !KS.prefs || KS.prefs.maps;
  function mapSpace(on) { $('#mapbox').hidden = !on; $('#cols').classList.toggle('has-map', on); $('#mapbtn').hidden = !on; }
  mapSpace(wantMap);
  function mark(box, key, picked) {
    var bs = box.querySelectorAll('[data-' + key + ']');
    bs.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-' + key) === picked ? 'true' : 'false'); });
    return bs.length > 0;
  }
  var sports = [], sport = '';

  /* ---------- URL <-> controls ---------- */
  function readUrl() {
    var p = new URLSearchParams(location.search);
    return {
      area_id: p.get('area_id') || '', date: p.get('date') || '', facility: p.get('facility') || '',
      max_price: p.get('max_price') || '', sort: p.get('sort') || '', sport: p.get('sport') || ''
    };
  }

  function priceLabel() {
    var v = Number($('#fp').value);
    $('#fpv').textContent = v >= MAX_ANY ? 'Any' : rs(v);
  }

  function state() {
    var v = Number($('#fp').value);
    return {
      area_id: $('#fa').value, facility: $('#ffac').value, sort: $('#fs').value,
      max_price: v >= MAX_ANY ? '' : String(v), date: date, sport: sport
    };
  }

  function query(s, forUrl) {
    var q = [];
    if (s.sport) { q.push('sport=' + encodeURIComponent(s.sport)); }
    if (s.area_id) { q.push('area_id=' + encodeURIComponent(s.area_id)); }
    if (s.max_price) { q.push('max_price=' + encodeURIComponent(s.max_price)); }
    if (s.facility) { q.push('facility=' + encodeURIComponent(s.facility)); }
    if (s.sort && (s.sort !== 'popular' || !forUrl)) { q.push('sort=' + encodeURIComponent(s.sort)); }
    if (s.date && (!forUrl || s.date !== dates[0])) { q.push('date=' + encodeURIComponent(s.date)); }
    return q.join('&');
  }

  function dateTabs() {
    if (mark($('#fd'), 'd', date)) { return; }
    $('#fd').innerHTML = dates.map(function (d, i) {
      return '<button type="button" class="ks-slot" data-d="' + esc(d) + '" aria-pressed="' + (d === date ? 'true' : 'false') + '">' + esc(KS.dayLabel(d, i)) + '</button>';
    }).join('');
  }

  /* ---------- sport chips ---------- */
  function sportName(slug) {
    var s = sports.filter(function (x) { return x.slug === slug; })[0];
    return s ? s.name : '';
  }
  function sportChips() {
    if (mark($('#sportChips'), 'sport', sport)) { return; }
    $('#sportChips').innerHTML = [{ slug: '', name: 'All' }].concat(sports).map(function (s) {
      return '<button type="button" class="ks-chip" data-cur="' + esc(s.slug) + '" data-sport="' + esc(s.slug) + '" aria-pressed="' + (s.slug === sport ? 'true' : 'false') + '">' + esc(s.name) + '</button>';
    }).join('');
  }

  /* ---------- list ---------- */
  /** Google rating when known, else KickSlot reviews, else nothing. */
  function rating(a) {
    if (a.google_rating) { return ', ★ ' + esc(Number(a.google_rating).toFixed(1)) + ' Google (' + esc(a.google_count) + ')'; }
    if (Number(a.rating_count) > 0) { return ', ★ ' + esc(Number(a.rating_avg).toFixed(1)) + ' (' + esc(a.rating_count) + ')'; }
    return '';
  }
  function lcard(a) {
    var g = KS.pitch(sport || (a.sports || [])[0], { hue: KS.pitchHue(a.id), decorative: true });
    var badges = (a.sports || []).map(sportName).filter(Boolean).map(function (n) { return '<span class="ks-badge">' + esc(n) + '</span>'; }).join('');
    var href = 'arena.html?id=' + encodeURIComponent(a.id) + '&amp;date=' + encodeURIComponent(date) + (sport ? '&amp;sport=' + encodeURIComponent(sport) : '');
    var fac = (a.facilities || []).map(function (f) { return '<li>' + esc(f) + '</li>'; }).join('');
    return '<article class="ks-lcard" data-cur="' + esc(sport || (a.sports || [])[0] || 'futsal') + '" data-id="' + esc(a.id) + '">' +
      '<div class="ks-card-im" id="im' + esc(a.id) + '">' + g + (photoOf[a.id] ? '<img src="' + esc(photoOf[a.id]) + '" alt="">' : '') + '</div>' +
      '<div class="ks-card-bd"><h2><a href="' + href + '">' + esc(a.name) + '</a></h2>' +
      (badges ? '<div class="ks-badges">' + badges + '</div>' : '') +
      '<div class="ks-card-meta">' + esc(a.area) + rating(a) + '</div>' +
      (fac ? '<ul class="ks-facs" aria-label="Facilities">' + fac + '</ul>' : '') +
      '<div class="ks-card-ft"><span class="ks-tag lime">From ' + esc(rs(a.min_price)) + '</span>' +
      '<span class="ks-tag">' + esc(a.free_slots) + ' free ' + (date === dates[0] ? 'today' : 'that day') + '</span>' +
      '<a class="ks-btn" href="' + href + '">View slots</a></div></div></article>';
  }

  function empty() {
    var sn = sportName(sport);
    $('#list').innerHTML = '<div class="ks-empty ks-glass"><h2>' + (sn ? 'No ' + esc(sn) + ' venues match these filters.' : 'No arenas match these filters.') + '</h2>' +
      '<p>Try a higher price, another area or any facility.</p>' +
      '<button class="ks-btn" id="clr" type="button">Clear filters</button></div>';
    $('#clr').onclick = clearFilters;
  }

  function clearFilters() {
    sport = ''; sportChips();
    $('#fa').value = ''; $('#ffac').value = ''; $('#fp').value = MAX_ANY;
    priceLabel();
    refresh();
  }

  /* One detail request per arena (cached per id, fine at this size). The proper fix is to return the first photo in the search API. */
  function upgradePhotos(list, mine) {
    list.forEach(function (a) {
      if (!detailCache[a.id]) {
        detailCache[a.id] = api('arenas.php?id=' + encodeURIComponent(a.id)).then(function (r) { return r.arena; }).catch(function () { return null; });
      }
      detailCache[a.id].then(function (d) {
        var box = document.getElementById('im' + a.id);
        if (mine !== seq || !box || !d || !d.photos || !d.photos[0]) { return; }
        if (photoOf[a.id]) { return; } // already in the card
        // The photo fades in over the court drawing once it has loaded.
        var img = document.createElement('img');
        img.alt = ''; img.loading = 'lazy'; img.className = 'wait';
        img.onload = function () { photoOf[a.id] = d.photos[0]; img.classList.remove('wait'); };
        img.onerror = function () { img.remove(); };
        img.src = d.photos[0];
        box.appendChild(img);
      });
    });
  }

  function render(list, mine) {
    current = list;
    $('#count').textContent = list.length ? list.length + (list.length === 1 ? ' arena' : ' arenas') : '';
    if (!list.length) { empty(); } else {
      $('#list').innerHTML = list.map(lcard).join('');
      setTimeout(function () { $('#list').classList.add('seen'); }, 900); // the entrance plays once, not on every filter
      upgradePhotos(list, mine);
    }
    syncMarkers();
  }

  /* ---------- map ---------- */
  function hideInfo() { $('#info').hidden = true; setActive(null); }

  function setActive(id) {
    activeId = id;
    Object.keys(markers).forEach(function (k) { styleMarker(k); });
    Array.prototype.forEach.call(document.querySelectorAll('.ks-lcard'), function (c) {
      c.classList.toggle('hl', id != null && c.getAttribute('data-id') === String(id));
    });
  }

  function styleMarker(id) {
    var m = markers[id]; if (!m) { return; }
    var on = String(activeId) === String(id);
    m.setIcon(KS.maps.pinIcon(on));
    m.setZIndexOffset(on ? 1000 : 0);
  }

  function showInfo(a) {
    var href = 'arena.html?id=' + encodeURIComponent(a.id) + '&amp;date=' + encodeURIComponent(date) + (sport ? '&amp;sport=' + encodeURIComponent(sport) : '');
    var el = $('#info');
    el.innerHTML = '<button class="ks-x" type="button" id="infox" aria-label="Close">×</button>' +
      '<h3>' + esc(a.name) + '</h3><p>' + esc(a.area) + '</p>' +
      '<div class="ks-card-ft"><span class="ks-tag lime">From ' + esc(rs(a.min_price)) + '</span>' +
      '<span class="ks-tag">' + esc(a.free_slots) + ' free ' + (date === dates[0] ? 'today' : 'that day') + '</span></div>' +
      '<a class="ks-btn" href="' + href + '">View slots</a>';
    el.hidden = false;
    $('#infox').onclick = hideInfo;
    setActive(a.id);
  }

  function syncMarkers() {
    if (!mapReady) { return; }
    Object.keys(markers).forEach(function (k) { map.removeLayer(markers[k]); });
    markers = {};
    hideInfo();
    var pts = [];
    current.forEach(function (a) {
      if (a.lat == null || a.lng == null) { return; }
      var m = L.marker([a.lat, a.lng], { icon: KS.maps.pinIcon(false), title: a.name, keyboard: true, alt: a.name });
      m.on('click', function () { showInfo(a); });
      m.addTo(map);
      markers[a.id] = m;
      pts.push([a.lat, a.lng]);
    });
    if (pts.length > 1) { map.fitBounds(L.latLngBounds(pts), { padding: [48, 48], maxZoom: 16 }); }
    else if (pts.length === 1) { map.setView(pts[0], 14); }
    else { map.setView(KS.maps.CENTER, 12); }
  }

  function initMap() {
    return KS.maps.loadLeaflet().then(function (lf) {
      if (!lf) {
        console.warn('KickSlot: map could not load (offline?); showing list only.');
        if (KS.prefs && !KS.prefs.maps) { $('#mapnote').textContent = 'Maps are off in your cookie settings, at the bottom of the page.'; }
        mapSpace(false);
        $('#mapnote').hidden = false;
        return;
      }
      L = lf;
      map = L.map($('#map'), KS.maps.mapOptions({ zoomControl: true }));
      KS.maps.tiles(map);
      map.on('click', hideInfo);
      mapReady = true;
      // Starts hidden/collapsed on phones, so size must be recomputed once visible.
      map.invalidateSize();
      syncMarkers();
    }).catch(function () { mapSpace(false); $('#mapnote').hidden = false; });
  }

  /* list <-> marker sync */
  var listEl = $('#list');
  function cardId(t) { var c = t.closest && t.closest('.ks-lcard'); return c ? c.getAttribute('data-id') : null; }
  function hover(e) {
    var id = cardId(e.target);
    if (!id || !$('#info').hidden) { return; }
    setActive(markers[id] ? id : null);
  }
  function unhover() { if ($('#info').hidden) { setActive(null); } }
  listEl.addEventListener('mouseover', hover);
  listEl.addEventListener('focusin', hover);
  listEl.addEventListener('mouseleave', unhover);
  listEl.addEventListener('focusout', unhover);

  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('#info').hidden) { hideInfo(); } });

  /* ---------- fetch + refresh ---------- */
  function refresh() {
    var s = state(), mine = ++seq;
    var qs = query(s, true);
    history.replaceState(null, '', location.pathname + (qs ? '?' + qs : ''));
    dateTabs();
    return api('arenas.php?' + query(s, false)).then(function (r) {
      if (mine !== seq) { return; }
      render(r.arenas, mine);
    }).catch(function (e) {
      if (mine !== seq) { return; }
      current = [];
      $('#count').textContent = '';
      $('#list').innerHTML = '<div class="ks-empty ks-glass"><h2>Could not load arenas.</h2><p>' + esc(e.message) + '</p>' +
        '<button class="ks-btn" id="retry" type="button">Try again</button></div>';
      $('#retry').onclick = refresh;
      syncMarkers();
    });
  }

  /* ---------- boot ---------- */
  $('#ff').addEventListener('change', function (e) { if (e.target.id !== 'fp') { refresh(); } });
  $('#sportChips').addEventListener('click', function (e) {
    var b = e.target.closest('button[data-sport]');
    if (!b || b.getAttribute('data-sport') === sport) { return; }
    sport = b.getAttribute('data-sport');
    sportChips();
    var again = $('#sportChips [data-sport="' + sport + '"]'); if (again) { again.focus(); }
    refresh();
  });
  $('#fp').addEventListener('input', priceLabel);
  $('#fp').addEventListener('change', refresh);
  $('#fd').addEventListener('click', function (e) {
    var b = e.target.closest('button[data-d]');
    if (!b) { return; }
    date = b.getAttribute('data-d');
    refresh();
  });

  $('#mapbtn').addEventListener('click', function () {
    var open = $('#mapbox').classList.toggle('closed') === false;
    this.setAttribute('aria-expanded', open ? 'true' : 'false');
    this.textContent = open ? 'Hide map' : 'Show map';
    if (open && map) { map.invalidateSize(); syncMarkers(); }
  });
  // On phones the map starts collapsed so the list is first on screen.
  if (window.matchMedia('(max-width:900px)').matches) {
    $('#mapbox').classList.add('closed');
    $('#mapbtn').setAttribute('aria-expanded', 'false');
    $('#mapbtn').textContent = 'Show map';
  }

  Promise.all([api('arenas.php?areas=1'), api('arenas.php?sports=1').catch(function () { return { sports: [] }; })]).then(function (rr) {
    var r = rr[0];
    dates = r.dates;
    sports = rr[1].sports || [];
    var u = readUrl();
    sport = sports.some(function (s) { return s.slug === u.sport; }) ? u.sport : '';
    sportChips();
    $('#sportRow').hidden = !sports.length;
    $('#fa').innerHTML = '<option value="">All areas</option>' + r.areas.map(function (a) {
      return '<option value="' + esc(a.id) + '">' + esc(a.name) + '</option>';
    }).join('');
    $('#fa').value = u.area_id;
    if ($('#fa').value !== u.area_id) { $('#fa').value = ''; }
    if (u.facility) {
      $('#ffac').value = u.facility;
      if ($('#ffac').value !== u.facility) {
        var o = document.createElement('option'); o.textContent = u.facility; $('#ffac').appendChild(o); $('#ffac').value = u.facility;
      }
    }
    if (u.sort === 'cheapest' || u.sort === 'free') { $('#fs').value = u.sort; }
    var mp = Number(u.max_price);
    if (u.max_price && isFinite(mp) && mp < MAX_ANY) { $('#fp').value = mp; }
    priceLabel();
    date = dates.indexOf(u.date) >= 0 ? u.date : dates[0];
    return Promise.all([refresh(), initMap()]);
  }).catch(function (e) {
    $('#list').innerHTML = '<div class="ks-empty ks-glass"><h2>Could not load arenas.</h2><p>' + esc(e.message) + '</p></div>';
  });
})();
