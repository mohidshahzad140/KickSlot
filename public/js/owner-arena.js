(function () {
  var esc = KS.esc, $ = function (s) { return document.querySelector(s); };
  var FAC = ['Floodlights', 'Parking', 'Changing room', 'Cafe'];
  var aid = null, isNew = false, sports = [], arena = null, busy = false, map = null, marker = null;

  // The message sits right above Save, where the owner is already looking; scrolling it to the top hid it under the fixed menu bar.
  function msg(t) { var m = $('#afMsg'); m.textContent = t || ''; m.hidden = !t; if (t) { m.scrollIntoView({ block: 'center' }); } }
  function opts(from, to, sel) {
    var h = '';
    for (var i = from; i <= to; i++) { h += '<option value="' + i + '"' + (i === sel ? ' selected' : '') + '>' + esc(KS.owner.hourLabel(i)) + '</option>'; }
    return h;
  }
  /* ---------- field checks: the same rules as Owner::validateArena / validateCourt, shown under each field ---------- */
  var URL_RE = /^https?:\/\/[^\s/]+\.[^\s]+$/i;
  function digitsOnly(v, label) { return /\D/.test(v) ? label + ' can only have numbers, like 03001234567' : ''; }
  function price(v, label, required) {
    if (v === '') { return required ? label + ' is required' : ''; }
    if (!/^\d+$/.test(v)) { return label + ' must be a whole number of rupees'; }
    return Number(v) < 100 || Number(v) > 50000 ? label + ' must be Rs 100 to 50,000' : '';
  }
  var CHECKS = {
    'f-name': function (v) { return v === '' ? 'Arena name is required' : v.length < 3 ? 'Arena name must be at least 3 characters' : ''; },
    'f-area': function (v) { return v === '' ? 'Choose an area' : ''; },
    'f-phone': function (v) {
      if (v === '') { return 'Phone is required'; }
      return digitsOnly(v, 'Phone') || (/^(03\d{9}|041\d{7})$/.test(v) ? '' : 'Phone must be a mobile number like 03001234567 or a Faisalabad landline like 0412696670');
    },
    'f-wa': function (v) { return v === '' ? '' : digitsOnly(v, 'WhatsApp') || (/^03\d{9}$/.test(v) ? '' : 'WhatsApp must be a mobile number like 03001234567'); },
    'f-map': function (v) { return v === '' || URL_RE.test(v) ? '' : 'Map link must be a full web address starting with https://'; },
    'f-link': function (v) { return v === '' || URL_RE.test(v) ? '' : 'Link must be a full web address starting with https://'; },
    'f-lat': function (v) { return latLng(v, $('#f-lng').value.trim(), 'Latitude', 23, 37); },
    'f-lng': function (v) { return latLng(v, $('#f-lat').value.trim(), 'Longitude', 60, 78); }
  };
  function latLng(v, other, label, lo, hi) {
    if (v === '' && other === '') { return ''; }
    if (v === '') { return 'Fill in both latitude and longitude, or clear the location'; }
    if (!isFinite(v)) { return label + ' must be a number, like ' + (lo === 23 ? '31.4187' : '73.0791'); }
    return Number(v) < lo || Number(v) > hi ? 'This location is outside Pakistan' : '';
  }
  function setErr(el, text) {
    var box = el.closest('.ks-field') || el.parentNode, s = box.querySelector('.ks-ferr');
    if (!text) { if (s) { s.remove(); } el.removeAttribute('aria-invalid'); el.removeAttribute('aria-describedby'); return; }
    if (!s) { s = document.createElement('small'); s.className = 'ks-ferr'; s.id = 'ferr' + (++setErr.n); box.appendChild(s); }
    s.textContent = text; el.setAttribute('aria-invalid', 'true'); el.setAttribute('aria-describedby', s.id);
  }
  setErr.n = 0;
  function checkField(el) {
    var f = CHECKS[el.id];
    if (f) { setErr(el, f(el.value.trim())); return !el.hasAttribute('aria-invalid'); }
    var row = el.closest('.ks-ow-crow');
    if (row) { return checkCourt(row, el.dataset.k); }
    return true;
  }
  /** Checks one court row; with only = a data-k, just that field (used while typing). */
  function checkCourt(row, only) {
    var g = function (k) { return row.querySelector('[data-k=' + k + ']'); };
    var pp = g('peak_price').value.trim(), ps = g('peak_start').value, pe = g('peak_end').value;
    var any = pp !== '' || ps !== '' || pe !== '';
    var errs = {
      sport_id: g('sport_id').value === '' ? 'Pick a sport' : '',
      base_price: price(g('base_price').value.trim(), 'Base price', true),
      peak_price: any && pp === '' ? 'Add a peak price, or set both peak hours to No peak' : price(pp, 'Peak price', false),
      peak_start: any && ps === '' ? 'Pick when peak hours start' : '',
      peak_end: any && pe === '' ? 'Pick when peak hours end' : (ps !== '' && pe !== '' && Number(ps) >= Number(pe) ? 'Peak hours must end after they start' : '')
    };
    var ok = true;
    Object.keys(errs).forEach(function (k) {
      if (only && only !== k && !(only.indexOf('peak') === 0 && k.indexOf('peak') === 0)) { return; }
      setErr(g(k), errs[k]); if (errs[k]) { ok = false; }
    });
    return ok;
  }
  /** Checks every field; marks each problem and returns the first bad field (or null). */
  function checkAll() {
    var first = null;
    Object.keys(CHECKS).forEach(function (id) { var el = $('#' + id); if (!checkField(el) && !first) { first = el; } });
    if (isNew) {
      document.querySelectorAll('.ks-ow-crow').forEach(function (r) {
        if (!checkCourt(r) && !first) { first = r.querySelector('[aria-invalid]'); }
      });
    }
    return first;
  }
  /** Puts a server message under the field it is about, when we can tell which one. */
  function serverErr(text) {
    var map = [[/^phone/i, 'f-phone'], [/^whatsapp/i, 'f-wa'], [/^map link/i, 'f-map'], [/^link/i, 'f-link'], [/latitude|longitude|location/i, 'f-lat'],
      [/area/i, 'f-area'], [/^name/i, 'f-name'], [/closing hour|opening hour/i, 'f-close'], [/description/i, 'f-desc'], [/address/i, 'f-address']];
    for (var i = 0; i < map.length; i++) {
      if (map[i][0].test(text)) { var el = $('#' + map[i][1]); setErr(el, text); el.focus(); return; }
    }
  }

  function openV() { return Number($('#f-open').value); }
  function closeV() { return Number($('#f-close').value); }

  function fillClose(sel) {
    var o = openV(), max = Math.min(o + 24, 30);
    if (sel == null || sel <= o || sel > max) { sel = Math.min(o + 12, max); }
    $('#f-close').innerHTML = opts(o + 1, max, sel);
  }
  function peakOpts(sel, from, to, blank) {
    return '<option value="">' + blank + '</option>' + opts(from, to, sel);
  }
  function courtRow(c) {
    c = c || {};
    var o = openV(), cl = closeV();
    var d = document.createElement('div');
    d.className = 'ks-ow-crow';
    d.innerHTML = '<div class="ks-ow-two"><label class="ks-field"><span>Sport</span><select data-k="sport_id" required><option value="">Pick a sport</option>' +
      sports.map(function (s) { return '<option value="' + esc(s.id) + '">' + esc(s.name) + '</option>'; }).join('') + '</select></label>' +
      '<label class="ks-field"><span>Court name (optional)</span><input type="text" data-k="name" maxlength="80" placeholder="Leave blank for a default name" autocomplete="off"></label></div>' +
      '<div class="ks-ow-two">' +
      '<label class="ks-field"><span>Base price (Rs per hour)</span><input type="number" data-k="base_price" min="100" max="50000" step="50" inputmode="numeric"></label></div>' +
      '<div class="ks-ow-three"><label class="ks-field"><span>Peak price (optional)</span><input type="number" data-k="peak_price" min="100" max="50000" step="50" inputmode="numeric"></label>' +
      '<label class="ks-field"><span>Peak starts</span><select data-k="peak_start">' + peakOpts(null, o, cl - 1, 'No peak') + '</select></label>' +
      '<label class="ks-field"><span>Peak ends</span><select data-k="peak_end">' + peakOpts(null, o + 1, cl, 'No peak') + '</select></label></div>' +
      '<button class="ks-link" type="button" data-rm>Remove court</button>';
    return d;
  }
  function refreshPeaks() {
    var o = openV(), cl = closeV();
    document.querySelectorAll('.ks-ow-crow').forEach(function (r) {
      var s = r.querySelector('[data-k=peak_start]'), e = r.querySelector('[data-k=peak_end]');
      var sv = s.value === '' ? null : Number(s.value), ev = e.value === '' ? null : Number(e.value);
      s.innerHTML = peakOpts(sv !== null && sv >= o && sv < cl ? sv : null, o, cl - 1, 'No peak');
      e.innerHTML = peakOpts(ev !== null && ev > o && ev <= cl ? ev : null, o + 1, cl, 'No peak');
    });
  }
  function rmState() {
    var rows = document.querySelectorAll('.ks-ow-crow');
    rows.forEach(function (r) { r.querySelector('[data-rm]').hidden = rows.length < 2; });
  }

  /* ---------- map picker ---------- */
  function setPin(lat, lng, pan) {
    $('#f-lat').value = lat.toFixed(6); $('#f-lng').value = lng.toFixed(6);
    if (!map) { return; }
    if (!marker) { marker = L.marker([lat, lng], { icon: KS.maps.pinIcon(true), keyboard: false }).addTo(map); } else { marker.setLatLng([lat, lng]); }
    if (pan) { map.setView([lat, lng], Math.max(map.getZoom(), 14)); }
  }
  function clearPin() {
    $('#f-lat').value = ''; $('#f-lng').value = '';
    if (marker) { marker.remove(); marker = null; }
  }
  function syncFromInputs() {
    var la = $('#f-lat').value.trim(), ln = $('#f-lng').value.trim();
    if (la !== '' && ln !== '' && isFinite(la) && isFinite(ln) && map) { setPin(Number(la), Number(ln), true); }
  }
  function initMap() {
    return KS.maps.loadLeaflet().then(function (L) {
      if (!L) { $('#pick').hidden = true; $('#mapHint').textContent = (KS.prefs && !KS.prefs.maps ? 'Maps are off in your cookie settings, at the bottom of the page.' : 'The map could not load.') + ' Type the coordinates if you know them, or leave them empty.'; return; }
      map = L.map('pick', KS.maps.mapOptions({}));
      KS.maps.tiles(map);
      map.on('click', function (e) { setPin(e.latlng.lat, e.latlng.lng, false); });
      var la = $('#f-lat').value, ln = $('#f-lng').value;
      if (la !== '' && ln !== '') { setPin(Number(la), Number(ln), true); }
    });
  }

  /* ---------- form ---------- */
  function build() {
    return KS.api('arenas.php?areas=1').then(function (r) {
      $('#f-area').innerHTML = '<option value="">Choose an area</option>' + r.areas.map(function (a) {
        return '<option value="' + esc(a.id) + '">' + esc(a.name) + '</option>';
      }).join('');
    }).then(function () {
      $('#f-fac').innerHTML = FAC.map(function (f, i) {
        return '<label class="ks-ow-chk"><input type="checkbox" value="' + esc(f) + '" id="fac' + i + '"><span>' + esc(f) + '</span></label>';
      }).join('');
      var o = arena ? Number(arena.open_hour) : 10;
      $('#f-open').innerHTML = opts(0, 23, o);
      fillClose(arena ? Number(arena.close_hour) : 24);
    });
  }
  function fill(a) {
    $('#f-name').value = a.name || ''; $('#f-area').value = a.area_id; $('#f-address').value = a.address || '';
    $('#f-phone').value = a.phone || ''; $('#f-wa').value = a.whatsapp || ''; $('#f-map').value = a.map_url || ''; $('#f-link').value = a.link_url || '';
    $('#f-desc').value = a.description || '';
    var have = a.facilities ? a.facilities.split(',') : [];
    document.querySelectorAll('#f-fac input').forEach(function (c) { c.checked = have.indexOf(c.value) >= 0; });
    if (a.lat !== null && a.lng !== null) { $('#f-lat').value = a.lat; $('#f-lng').value = a.lng; }
  }
  function num(v) { v = v.trim(); if (v === '') { return null; } var n = Number(v); return isNaN(n) ? null : n; }
  function payload() {
    var b = {
      name: $('#f-name').value.trim(), area_id: num($('#f-area').value), address: $('#f-address').value.trim(),
      phone: $('#f-phone').value.trim(), whatsapp: $('#f-wa').value.trim(), map_url: $('#f-map').value.trim(), link_url: $('#f-link').value.trim(),
      description: $('#f-desc').value.trim(), open_hour: openV(), close_hour: closeV(),
      lat: num($('#f-lat').value), lng: num($('#f-lng').value),
      facilities: Array.prototype.map.call(document.querySelectorAll('#f-fac input:checked'), function (c) { return c.value; })
    };
    if (isNew) {
      b.courts = Array.prototype.map.call(document.querySelectorAll('.ks-ow-crow'), function (r) {
        var c = {};
        r.querySelectorAll('[data-k]').forEach(function (el) { c[el.dataset.k] = el.dataset.k === 'name' ? el.value.trim() : num(el.value); });
        return c;
      });
    } else { b.arena_id = aid; }
    return b;
  }

  /* ---------- photos ---------- */
  function thumbs() {
    var list = (arena.photos || []).filter(function (p) { return KS.owner.PHOTO.test(String(p.path)); });
    $('#thumbs').innerHTML = list.length ? list.map(function (p, i) {
      return '<figure class="ks-ow-th"><img src="' + esc(p.path) + '" alt="Photo ' + (i + 1) + '" loading="lazy">' +
        '<button class="ks-btn ghost" type="button" data-ph="' + esc(p.id) + '" aria-label="Delete photo ' + (i + 1) + '">Delete</button></figure>';
    }).join('') : '<p class="ks-note">No photos yet.</p>';
    $('#upl').disabled = (arena.photos || []).length >= 6;
  }
  function reload() {
    return KS.api('owner.php?action=arena&arena=' + encodeURIComponent(aid)).then(function (r) { arena = r.arena; thumbs(); });
  }
  function uploadOne(file, li) {
    var fd = new FormData();
    fd.append('arena_id', String(aid)); fd.append('photo', file);
    li.textContent = file.name + ': uploading...';
    return KS.csrf().then(function (t) {
      return fetch('../api/owner.php?action=upload_photo', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': t }, body: fd });
    }).then(function (r) { return r.json().catch(function () { throw new Error('Unexpected server response'); }); })
      .then(function (j) { li.textContent = file.name + (j.ok ? ': uploaded' : ': ' + (j.message || 'failed')); })
      .catch(function (e) { li.textContent = file.name + ': ' + e.message; });
  }
  $('#upl').addEventListener('change', function () {
    var files = Array.prototype.slice.call(this.files), input = this, ups = $('#ups');
    ups.textContent = '';
    var lis = files.map(function (f) { var li = document.createElement('li'); li.textContent = f.name + ': waiting'; ups.appendChild(li); return li; });
    input.disabled = true;
    files.reduce(function (p, f, i) { return p.then(function () { return uploadOne(f, lis[i]); }); }, Promise.resolve())
      .then(reload).catch(function (e) { KS.toast(e.message); })
      .then(function () { input.value = ''; input.disabled = (arena.photos || []).length >= 6; });
  });
  $('#thumbs').addEventListener('click', function (ev) {
    var b = ev.target.closest('button[data-ph]');
    if (!b || !confirm('Delete this photo?')) { return; }
    b.disabled = true;
    KS.api('owner.php?action=delete_photo', { method: 'POST', body: { photo_id: Number(b.dataset.ph) } })
      .then(function () { KS.toast('Photo deleted'); return reload(); })
      .catch(function (e) { KS.toast(e.message); b.disabled = false; });
  });

  /* ---------- events ---------- */
  $('#f-open').addEventListener('change', function () { fillClose(closeV()); refreshPeaks(); });
  $('#f-close').addEventListener('change', refreshPeaks);
  $('#clearLoc').addEventListener('click', clearPin);
  $('#f-lat').addEventListener('change', syncFromInputs);
  $('#f-lng').addEventListener('change', syncFromInputs);
  $('#addCourt').addEventListener('click', function () {
    var r = courtRow(); $('#courtRows').appendChild(r); rmState(); r.querySelector('input').focus();
  });
  $('#courtRows').addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-rm]');
    if (b) { b.closest('.ks-ow-crow').remove(); rmState(); $('#addCourt').focus(); }
  });
  // Check a field when the owner leaves it, and clear its message as soon as it is fixed.
  $('#af').addEventListener('focusout', function (ev) {
    var el = ev.target;
    if (!el.matches('input,select,textarea') || (el.value.trim() === '' && !el.hasAttribute('aria-invalid') && !el.required && !el.matches('[data-k=base_price],[data-k=sport_id]'))) { return; }
    checkField(el);
  });
  $('#af').addEventListener('input', function (ev) { if (ev.target.hasAttribute('aria-invalid')) { checkField(ev.target); } });
  $('#af').addEventListener('change', function (ev) { if (ev.target.hasAttribute('aria-invalid') || ev.target.matches('select')) { checkField(ev.target); } });
  $('#af').addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (busy) { return; }
    var bad = checkAll();
    if (bad) {
      var n = document.querySelectorAll('#af [aria-invalid]').length;
      msg(n === 1 ? 'One field needs fixing. It is marked in red.' : n + ' fields need fixing. They are marked in red.');
      bad.focus(); bad.scrollIntoView({ block: 'center' });
      return;
    }
    var body = payload();
    busy = true; msg(''); $('#afSave').disabled = true;
    KS.api('owner.php?action=save_arena', { method: 'POST', body: body }).then(function (r) {
      location.href = 'owner.html?arena=' + encodeURIComponent(r.arena_id);
    }).catch(function (e) { msg(e.message); serverErr(e.message); busy = false; $('#afSave').disabled = false; });
  });

  KS.owner.ready().then(function (ctx) {
    isNew = ctx.isNew;
    if (ctx.empty) { return; }
    arena = ctx.arena; aid = arena ? arena.id : null; sports = ctx.sports || [];
    var get = isNew ? Promise.resolve(null) : KS.api('owner.php?action=arena&arena=' + encodeURIComponent(aid)).then(function (r) { arena = r.arena; });
    return get.then(build).then(function () {
      if (isNew) {
        $('#courtsFs').hidden = false;
        $('#courtRows').appendChild(courtRow()); rmState();
      } else {
        fill(arena); $('#photos').hidden = false; thumbs();
      }
      return initMap();
    });
  }).catch(function (e) { msg(e.message); });
})();
