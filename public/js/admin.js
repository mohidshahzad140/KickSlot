(function () {
  var api = KS.api, esc = KS.esc, rs = KS.rs, toast = KS.toast, $ = function (s) { return document.querySelector(s); };
  var pending = [], recent = [], busy = false;
  var PHOTO = /^img\/arenas\/\d+\/[0-9a-f]{32}\.(png|jpg)$/;

  function hr(h) {
    var d = h % 24, ap = d < 12 ? 'AM' : 'PM', n = d % 12 === 0 ? 12 : d % 12;
    return n + ' ' + ap;
  }
  function courtLine(c) {
    var s = (c.sport_name ? esc(c.sport_name) + ', ' : '') + esc(c.name) + ', ' + esc(rs(c.base_price));
    if (c.peak_price !== null) { s += ' (peak ' + esc(rs(c.peak_price)) + ', ' + esc(hr(c.peak_start)) + ' to ' + esc(hr(c.peak_end)) + ')'; }
    return '<li>' + s + '</li>';
  }
  function photos(a) {
    var ok = a.photos.filter(function (p) { return PHOTO.test(String(p.path)); });
    if (!ok.length) { return '<div class="ks-adm-ph none">' + KS.pitch('', { hue: KS.pitchHue(a.id), label: a.name, decorative: true }) + '</div>'; }
    return '<div class="ks-adm-ph">' + ok.map(function (p) { return '<img src="' + esc(p.path) + '" alt="" loading="lazy">'; }).join('') + '</div>';
  }
  function details(a) {
    var rows = [['Area', a.area], ['Address', a.address], ['Phone', a.phone], ['WhatsApp', a.whatsapp],
      ['Open', hr(a.open_hour) + ' to ' + hr(a.close_hour)], ['Facilities', a.facilities ? a.facilities.split(',').join(', ') : ''],
      ['Owner', a.owner_name + ', ' + a.owner_email + ', ' + a.owner_phone]];
    var h = '<dl class="ks-adm-dl">' + rows.filter(function (r) { return r[1]; }).map(function (r) {
      return '<div><dt>' + esc(r[0]) + '</dt><dd>' + esc(r[1]) + '</dd></div>';
    }).join('') + '</dl>';
    if (a.map_url && /^https?:\/\//i.test(a.map_url)) { h += '<p><a class="ks-link" href="' + esc(a.map_url) + '" target="_blank" rel="noopener noreferrer">Open map link</a></p>'; }
    if (a.description) { h += '<p class="ks-adm-desc">' + esc(a.description) + '</p>'; }
    return h;
  }

  function gv(v) { return esc(v === null || v === undefined ? '' : v); }
  function googleForm(a) {
    return '<form class="ks-adm-g" data-google="' + esc(a.id) + '" novalidate><p class="ks-note">Google listing</p><div class="ks-ow-three">' +
      '<label class="ks-field"><span>Rating (0 to 5)</span><input type="number" data-g="google_rating" min="0" max="5" step="0.1" inputmode="decimal" value="' + gv(a.google_rating) + '"></label>' +
      '<label class="ks-field"><span>Reviews</span><input type="number" data-g="google_count" min="0" step="1" inputmode="numeric" value="' + gv(a.google_count) + '"></label>' +
      '<label class="ks-field"><span>Listing link</span><input type="text" data-g="link_url" maxlength="500" inputmode="url" autocomplete="off" value="' + gv(a.link_url) + '"></label></div>' +
      '<div class="ks-adm-act"><button class="ks-btn ghost" type="submit">Save Google details</button></div></form>';
  }
  function pendingCard(a) {
    return '<article class="ks-glass ks-adm" data-id="' + a.id + '"><div class="ks-adm-top"><h3>' + esc(a.name) + '</h3>' +
      '<span class="ks-st wait">Pending</span></div>' + photos(a) + details(a) +
      '<ul class="ks-adm-courts">' + a.courts.map(courtLine).join('') + '</ul>' + googleForm(a) +
      '<div class="ks-adm-act"><button class="ks-btn" type="button" data-approve="' + a.id + '">Approve</button>' +
      '<button class="ks-btn ghost" type="button" data-rejopen="' + a.id + '" aria-expanded="false">Reject</button></div>' +
      '<form class="ks-adm-rej" data-rejform="' + a.id + '" hidden><label class="ks-field"><span>Reason for the owner</span>' +
      '<textarea rows="3" maxlength="500" required data-reason="' + a.id + '" aria-describedby="cnt' + a.id + '"></textarea></label>' +
      '<p class="ks-note" id="cnt' + a.id + '">0 / 500 (at least 5)</p>' +
      '<div class="ks-adm-act"><button class="ks-btn" type="submit" disabled>Send rejection</button>' +
      '<button class="ks-btn ghost" type="button" data-rejcancel="' + a.id + '">Cancel</button></div></form></article>';
  }
  function recentCard(a) {
    var ok = a.status === 'approved';
    return '<article class="ks-glass ks-adm compact"><div class="ks-adm-top"><h3>' + esc(a.name) + '</h3>' +
      '<span class="ks-st ' + (ok ? 'ok' : 'bad') + '">' + (ok ? 'Approved' : 'Rejected') + '</span></div>' +
      '<p class="ks-note">' + esc(a.area) + ', ' + esc(a.owner_name) + '</p>' +
      (!ok && a.reject_reason ? '<p class="ks-adm-desc">Reason: ' + esc(a.reject_reason) + '</p>' : '') + (ok ? googleForm(a) : '') + '</article>';
  }

  function render() {
    $('#pending').innerHTML = pending.length ? pending.map(pendingCard).join('') : '<p class="ks-note">No arenas waiting.</p>';
    $('#recent').innerHTML = recent.length ? recent.map(recentCard).join('') : '<p class="ks-note">Nothing decided yet.</p>';
  }
  function load() {
    return Promise.all([api('admin.php?action=pending'), api('admin.php?action=recent')]).then(function (r) {
      pending = r[0].arenas; recent = r[1].arenas; render();
    });
  }
  function valid(f) {
    var t = f && f.querySelector('textarea');
    var n = t ? t.value.trim().length : 0;
    return n >= 5 && n <= 500;
  }
  function lock(on) {
    busy = on;
    document.querySelectorAll('.ks-adm button').forEach(function (b) { b.disabled = on || (b.type === 'submit' && !valid(b.form)); });
  }
  function decide(action, body, msg) {
    if (busy) { return; }
    lock(true);
    api('admin.php?action=' + action, { method: 'POST', body: body })
      .then(function () { toast(msg); return load(); })
      .catch(function (e) { toast(e.message); return load().catch(function () {}); })
      .then(function () { lock(false); });
  }


  /* ---------- tabs ---------- */
  var NAMES = [['approvals', 'Approvals'], ['users', 'Users'], ['bookings', 'Bookings'], ['emails', 'Emails'], ['reviews', 'Reviews'], ['venues', 'Venues'], ['sports', 'Sports']];
  var DATE_RE = /^\d{4}-\d{2}-\d{2}$/;
  var BSTATUS = { pending_payment: ['Awaiting payment', 'wait'], confirmed: ['Confirmed', 'ok'], cancelled: ['Cancelled', 'off'],
    expired: ['Expired', 'off'], completed: ['Played', 'done'], no_show: ['No-show', 'bad'] };
  var ESTATE = { sent: ['Sent', 'ok'], pending: ['Pending', 'wait'], failed: ['Failed', 'bad'], skipped: ['Skipped: test address', 'off'] };
  var q0 = new URLSearchParams(location.search);
  var cur = NAMES.some(function (n) { return n[0] === q0.get('tab'); }) ? q0.get('tab') : 'approvals';
  var done = {}, S = {}, seqs = {}, rows = {};

  function chip(m) { return '<span class="ks-st ' + m[1] + '">' + esc(m[0]) + '</span>'; }
  function cell(label, html, cls) { return '<td' + (cls ? ' class="' + cls + '"' : '') + (label ? ' data-label="' + esc(label) + '"' : '') + '>' + html + '</td>'; }
  function opts(list, all) {
    return '<option value="">' + all + '</option>' + list.map(function (o) { return '<option value="' + o[0] + '">' + esc(o[1]) + '</option>'; }).join('');
  }
  function table(heads, body) {
    return '<table class="ks-bt"><thead><tr>' + heads.map(function (h) {
      return h ? '<th scope="col">' + esc(h) + '</th>' : '<th scope="col"><span class="ks-vh">Actions</span></th>';
    }).join('') + '</tr></thead><tbody>' + body + '</tbody></table>';
  }

  /* Each tab: keys (URL filters), ok(key, value), form html, heads, row(). */
  var UNITS = [['turf', 'Turf'], ['net', 'Net'], ['court', 'Court'], ['table', 'Table']];
  var DEF = {
    sports: { keys: [], ok: function () { return false; }, form: '' },
    venues: {
      keys: ['q'], list: 'venues', empty: 'No venues match.', noun: 'venue',
      ok: function (k, v) { return v.length <= 100; },
      form: '<label class="ks-field"><span>Search venue name</span><input type="text" id="f-venues-q" maxlength="100" autocomplete="off"></label>',
      heads: ['Venue', 'Status', 'Google listing'],
      row: function (a) {
        var m = a.status === 'approved' ? ['Approved', 'ok'] : a.status === 'pending' ? ['Pending', 'wait'] : ['Rejected', 'bad'];
        return '<tr>' + cell('Venue', '<b>' + esc(a.name) + '</b><br><span class="ks-tag">' + esc(a.area) + '</span>') +
          cell('Status', chip(m)) + cell('Google listing', googleForm(a)) + '</tr>';
      }
    },
    users: {
      keys: ['q'], list: 'users', empty: 'No users match.', noun: 'user',
      ok: function (k, v) { return v.length <= 100; },
      form: '<label class="ks-field"><span>Search name or email</span><input type="text" id="f-users-q" maxlength="100" autocomplete="off"></label>',
      heads: ['User', 'Role', 'No-shows', 'Status', ''],
      row: function (u) {
        rows['u' + u.id] = u;
        var acts = '';
        if (u.role !== 'admin') {
          acts += '<button class="ks-btn ghost" type="button" data-act="' + (u.banned ? 'unban' : 'ban') + '" data-id="' + u.id + '">' + (u.banned ? 'Unban' : 'Ban') + '</button>';
        }
        if (u.role === 'player') { acts += '<button class="ks-btn ghost" type="button" data-act="reset_no_shows" data-id="' + u.id + '">Reset no-shows</button>'; }
        return '<tr>' + cell('User', '<b>' + esc(u.name) + '</b><br>' + esc(u.email) + (u.phone ? '<br><span class="ks-tag">' + esc(u.phone) + '</span>' : '')) +
          cell('Role', esc(u.role)) + cell('No-shows', esc(u.no_show_count)) +
          cell('Status', u.banned ? chip(['Banned', 'bad']) : chip(['Active', 'ok'])) + cell('', acts, 'ks-bt-a') + '</tr>';
      }
    },
    bookings: {
      keys: ['status', 'from', 'to', 'arena_id'], list: 'bookings', empty: 'No bookings match these filters.', noun: 'booking',
      ok: function (k, v) {
        if (k === 'status') { return !!BSTATUS[v]; }
        if (k === 'arena_id') { return /^\d{1,9}$/.test(v); }
        return DATE_RE.test(v);
      },
      form: '<label class="ks-field"><span>Status</span><select id="f-bookings-status">' + opts(Object.keys(BSTATUS).map(function (k) { return [k, BSTATUS[k][0]]; }), 'All') + '</select></label>' +
        '<label class="ks-field"><span>From</span><input type="date" id="f-bookings-from"></label>' +
        '<label class="ks-field"><span>To</span><input type="date" id="f-bookings-to"></label>' +
        '<label class="ks-field"><span>Arena ID</span><input type="number" min="1" id="f-bookings-arena_id"></label>',
      heads: ['When', 'Arena', 'Player', 'Status', 'Payment'],
      row: function (b) {
        return '<tr>' + cell('When', '<b>' + esc(KS.longDate(b.slot_date)) + '</b><br><span class="ks-tag">' + esc((b.labels || []).join(', ')) + '</span>') +
          cell('Arena', '<b>' + esc(b.arena) + '</b><br>' + esc(b.court)) +
          cell('Player', '<b>' + esc(b.player_name) + '</b><br>' + esc(b.player_email)) +
          cell('Status', chip(BSTATUS[b.status] || [b.status, ''])) +
          cell('Payment', '<span class="ks-bk-money">' + esc(b.payment_mode) + ', ' + esc(rs(b.total_rs)) + '</span>') + '</tr>';
      }
    },
    emails: {
      keys: ['state'], list: 'emails', empty: 'No emails match.', noun: 'email', action: 'outbox',
      ok: function (k, v) { return ['sent', 'pending', 'failed', 'skipped'].indexOf(v) >= 0; },
      form: '<label class="ks-field"><span>State</span><select id="f-emails-state">' + opts([['sent', 'Sent'], ['pending', 'Pending'], ['failed', 'Failed'], ['skipped', 'Skipped']], 'All') + '</select></label>',
      heads: ['Email', 'Kind', 'Status', ''],
      row: function (m) {
        var st = ESTATE[m.state] || [m.state, ''];
        var err = m.state === 'failed' && m.last_error ? '<p class="ks-err ks-em-err">' + esc(m.last_error) + '</p>' : '';
        return '<tr>' + cell('Email', '<b>' + esc(m.subject) + '</b><br>' + esc(m.to_email) + '<br><span class="ks-tag">' + esc(KS.relTime(m.created_at)) + '</span>') +
          cell('Kind', '<span class="ks-tag">' + esc(m.kind) + '</span>') +
          cell('Status', '<div class="ks-em-st">' + chip(st) + err + '</div>') +
          cell('', m.state === 'failed' ? '<button class="ks-btn ghost" type="button" data-act="retry" data-id="' + m.id + '">Retry</button>' : '', 'ks-bt-a') + '</tr>';
      }
    },
    reviews: {
      keys: [], list: 'reviews', empty: 'No reviews yet.', noun: 'review',
      ok: function () { return false; }, form: '',
      heads: ['Review', 'Arena', 'Status', ''],
      row: function (r) {
        return '<tr>' + cell('Review', KS.stars(r.stars) + '<br><b>' + esc(r.player_name) + '</b> <span class="ks-tag">' + esc(KS.relTime(r.created_at)) + '</span>' +
          (r.body ? '<p class="ks-em-body">' + esc(r.body) + '</p>' : '')) +
          cell('Arena', '<a class="ks-link" href="arena.html?id=' + encodeURIComponent(r.arena_id) + '">' + esc(r.arena) + '</a>') +
          cell('Status', r.hidden ? chip(['Hidden', 'off']) : chip(['Visible', 'ok'])) +
          cell('', '<button class="ks-btn ghost" type="button" data-act="' + (r.hidden ? 'show_review' : 'hide_review') + '" data-id="' + r.id + '">' + (r.hidden ? 'Show' : 'Hide') + '</button>', 'ks-bt-a') + '</tr>';
      }
    }
  };

  function buildPanel(name) {
    var d = DEF[name];
    var el = document.createElement('div');
    el.setAttribute('role', 'tabpanel'); el.id = 'pn-' + name; el.setAttribute('aria-labelledby', 'tab-' + name); el.tabIndex = 0; el.hidden = true;
    el.innerHTML = (d.form ? '<form class="ks-glass ks-bkf ks-af" data-form="' + name + '" novalidate>' + d.form +
      '<div class="ks-bkf-b"><button class="ks-btn" type="submit">Apply</button><button class="ks-btn ghost" type="button" data-clear="' + name + '">Clear</button></div></form>' : '') +
      '<p class="ks-note" id="cnt-' + name + '" aria-live="polite"></p><div id="list-' + name + '"><p class="ks-note">Loading...</p></div>' +
      '<nav class="ks-pgn" id="pgn-' + name + '" aria-label="' + esc(name) + ' pages" hidden><button class="ks-btn ghost" type="button" data-pg="-1">Prev</button><span></span><button class="ks-btn ghost" type="button" data-pg="1">Next</button></nav>';
    if (name === 'sports') { el.insertAdjacentHTML('afterbegin', sportForm()); }
    $('#apanels').appendChild(el);
    S[name] = { page: 1, f: {} };
  }

  function stateFromUrl(name) {
    var d = DEF[name], q = new URLSearchParams(location.search), st = { page: 1, f: {} }, p = Number(q.get('page'));
    d.keys.forEach(function (k) { var v = q.get(k) || ''; if (v && d.ok(k, v)) { st.f[k] = v; } });
    if (p >= 1 && p <= 100000) { st.page = Math.floor(p); }
    S[name] = st;
  }
  function setForm(name) {
    DEF[name].keys.forEach(function (k) { var e = document.getElementById('f-' + name + '-' + k); if (e) { e.value = S[name].f[k] || ''; } });
  }
  function readForm(name) {
    var f = {};
    DEF[name].keys.forEach(function (k) {
      var e = document.getElementById('f-' + name + '-' + k), v = e ? e.value.trim() : '';
      if (v && DEF[name].ok(k, v)) { f[k] = v; }
    });
    return f;
  }
  function syncUrl() {
    var q = new URLSearchParams();
    q.set('tab', cur);
    if (cur !== 'approvals') {
      var st = S[cur];
      Object.keys(st.f).forEach(function (k) { q.set(k, st.f[k]); });
      if (st.page > 1) { q.set('page', st.page); }
    }
    try { history.replaceState(null, '', location.pathname + '?' + q.toString() + location.hash); } catch (e) {}
  }

  function sportRow(s) {
    return '<tr>' + cell('Sport', '<label class="ks-field"><span class="ks-vh">Name for ' + esc(s.name) + '</span><input type="text" maxlength="40" data-sname="' + esc(s.id) + '" value="' + esc(s.name) + '"></label>') +
      cell('Slug', '<span class="ks-tag">' + esc(s.slug) + '</span>') + cell('Unit', esc(s.unit)) +
      cell('', '<button class="ks-btn ghost" type="button" data-rename="' + esc(s.id) + '">Rename</button>', 'ks-bt-a') + '</tr>';
  }
  function loadSports() {
    var mine = seqs.sports = (seqs.sports || 0) + 1;
    return api('admin.php?action=sports').then(function (r) {
      if (mine !== seqs.sports) { return; }
      $('#list-sports').innerHTML = r.sports.length ? table(['Sport', 'Slug', 'Unit', ''], r.sports.map(sportRow).join('')) : '<p class="ks-note">No sports yet.</p>';
      $('#cnt-sports').textContent = r.sports.length + ' sport' + (r.sports.length === 1 ? '' : 's') + '. A sport shows on the home page once a live venue has a court for it.';
    }).catch(function (e) {
      if (mine !== seqs.sports) { return; }
      var n = document.createElement('p'); n.className = 'ks-note'; n.textContent = e.message;
      $('#list-sports').replaceChildren(n);
    });
  }
  function sportForm() {
    return '<form class="ks-glass ks-bkf ks-af" data-sportadd novalidate>' +
      '<label class="ks-field"><span>Name</span><input type="text" id="sp-name" maxlength="40" autocomplete="off" required></label>' +
      '<label class="ks-field"><span>Slug (a-z and dashes)</span><input type="text" id="sp-slug" maxlength="30" autocomplete="off" required></label>' +
      '<label class="ks-field"><span>Unit</span><select id="sp-unit">' + UNITS.map(function (u) { return '<option value="' + u[0] + '">' + esc(u[1]) + '</option>'; }).join('') + '</select></label>' +
      '<div class="ks-bkf-b"><button class="ks-btn" type="submit">Add sport</button></div></form>';
  }

  function loadTab(name) {
    var d = DEF[name], st = S[name], mine = seqs[name] = (seqs[name] || 0) + 1;
    syncUrl();
    if (name === 'sports') { return loadSports(); }
    var qs = 'admin.php?action=' + (d.action || name) + '&page=' + st.page;
    Object.keys(st.f).forEach(function (k) { qs += '&' + k + '=' + encodeURIComponent(st.f[k]); });
    return api(qs).then(function (r) {
      if (mine !== seqs[name]) { return; }
      var last = Math.max(1, Math.ceil(r.total / r.per_page));
      if (st.page > last) { st.page = last; return loadTab(name); }
      $('#list-' + name).innerHTML = r[d.list].length ? table(d.heads, r[d.list].map(d.row).join('')) : '<p class="ks-note">' + esc(d.empty) + '</p>';
      $('#cnt-' + name).textContent = r.total + ' ' + d.noun + (r.total === 1 ? '' : 's');
      var pg = $('#pgn-' + name);
      pg.hidden = last < 2;
      pg.querySelector('span').textContent = 'Page ' + st.page + ' of ' + last;
      pg.querySelector('[data-pg="-1"]').disabled = st.page <= 1;
      pg.querySelector('[data-pg="1"]').disabled = st.page >= last;
    }).catch(function (e) {
      if (mine !== seqs[name]) { return; }
      var n = document.createElement('p'); n.className = 'ks-note'; n.textContent = e.message;
      $('#list-' + name).replaceChildren(n);
      $('#cnt-' + name).textContent = '';
      $('#pgn-' + name).hidden = true;
    });
  }

  function activate(name, focus, initial) {
    cur = name;
    NAMES.forEach(function (n) {
      var t = document.getElementById('tab-' + n[0]), on = n[0] === name;
      t.setAttribute('aria-selected', on ? 'true' : 'false'); t.tabIndex = on ? 0 : -1;
      document.getElementById('pn-' + n[0]).hidden = !on;
    });
    if (focus) { document.getElementById('tab-' + name).focus(); }
    if (name === 'approvals') {
      syncUrl();
      if (!done.approvals) { done.approvals = true; load().catch(function (e) { $('#pending').textContent = e.message; }); }
      return;
    }
    if (!initial) { S[name] = { page: 1, f: {} }; }
    setForm(name);
    loadTab(name);
  }

  function initTabs() {
    $('#atabs').innerHTML = NAMES.map(function (n) {
      return '<button type="button" role="tab" id="tab-' + n[0] + '" aria-controls="pn-' + n[0] + '" aria-selected="false" tabindex="-1">' + esc(n[1]) + '</button>';
    }).join('');
    NAMES.forEach(function (n) { if (n[0] !== 'approvals') { buildPanel(n[0]); } });
    if (cur !== 'approvals') { stateFromUrl(cur); }
    $('#atabs').addEventListener('click', function (ev) {
      var t = ev.target.closest('[role=tab]');
      if (t && t.id.slice(4) !== cur) { activate(t.id.slice(4), false, false); }
    });
    $('#atabs').addEventListener('keydown', function (ev) {
      var i = NAMES.map(function (n) { return n[0]; }).indexOf(cur), j = -1;
      if (ev.key === 'ArrowRight') { j = (i + 1) % NAMES.length; }
      else if (ev.key === 'ArrowLeft') { j = (i + NAMES.length - 1) % NAMES.length; }
      else if (ev.key === 'Home') { j = 0; }
      else if (ev.key === 'End') { j = NAMES.length - 1; }
      if (j < 0) { return; }
      ev.preventDefault();
      activate(NAMES[j][0], true, false);
    });
    var ap = $('#apanels');
    ap.addEventListener('submit', function (ev) {
      if (ev.target.closest('[data-sportadd]')) { ev.preventDefault(); addSport(ev.target.closest('form')); return; }
      var f = ev.target.closest('[data-form]');
      if (!f) { return; }
      ev.preventDefault();
      var name = f.dataset.form, fl = readForm(name);
      if (fl.from && fl.to && fl.from > fl.to) { toast('The From date is after the To date'); return; }
      S[name] = { page: 1, f: fl };
      loadTab(name);
    });
    ap.addEventListener('click', function (ev) {
      var rn = ev.target.closest('[data-rename]');
      if (rn) { renameSport(rn); return; }
      var c = ev.target.closest('[data-clear]'), pg = ev.target.closest('[data-pg]'), a = ev.target.closest('button[data-act]');
      if (c) { S[c.dataset.clear] = { page: 1, f: {} }; setForm(c.dataset.clear); loadTab(c.dataset.clear); }
      if (pg) { S[cur].page = Math.max(1, S[cur].page + Number(pg.dataset.pg)); loadTab(cur); window.scrollTo({ top: 0 }); }
      if (a) { act(a); }
    });
    activate(cur, false, true);
  }

  function addSport(f) {
    if (acting) { return; }
    var body = { name: $('#sp-name').value.trim(), slug: $('#sp-slug').value.trim(), unit: $('#sp-unit').value };
    acting = true; f.querySelector('button').disabled = true;
    api('admin.php?action=add_sport', { method: 'POST', body: body })
      .then(function () { toast('Sport added.'); f.reset(); })
      .catch(function (e) { toast(e.message); })
      .then(function () { acting = false; f.querySelector('button').disabled = false; return loadSports(); });
  }
  function renameSport(btn) {
    if (acting) { return; }
    var id = Number(btn.dataset.rename), inp = document.querySelector('[data-sname="' + id + '"]');
    acting = true; btn.disabled = true;
    api('admin.php?action=rename_sport', { method: 'POST', body: { id: id, name: inp.value.trim() } })
      .then(function () { toast('Sport renamed.'); })
      .catch(function (e) { toast(e.message); })
      .then(function () { acting = false; return loadSports(); });
  }

  var acting = false;
  var DONE_MSG = { ban: 'User banned.', unban: 'User unbanned.', reset_no_shows: 'No-shows reset.', retry: 'Email queued to retry.', hide_review: 'Review hidden.', show_review: 'Review shown.' };
  function act(btn) {
    if (acting) { return; }
    var id = Number(btn.dataset.id), a = btn.dataset.act, u = rows['u' + id], body = { user_id: id };
    if (a === 'ban' && !confirm('Ban ' + (u ? u.name : 'this user') + '? You can unban them later.')) { return; }
    if (a === 'reset_no_shows' && !confirm('Reset no-shows for ' + (u ? u.name : 'this player') + '? They can pay at the ground again.')) { return; }
    if (a === 'retry' || a === 'hide_review' || a === 'show_review') { body = { id: id }; }
    acting = true; btn.disabled = true;
    api('admin.php?action=' + a, { method: 'POST', body: body })
      .then(function () { toast(DONE_MSG[a]); })
      .catch(function (e) { toast(e.message); })
      .then(function () { acting = false; return loadTab(cur); });
  }

  document.addEventListener('click', function (ev) {
    var t = ev.target.closest('#pn-approvals button');
    if (!t) { return; }
    if (t.dataset.approve) { decide('approve', { arena_id: Number(t.dataset.approve) }, 'Arena approved. The owner will get an email.'); }
    if (t.dataset.rejopen) {
      var f = document.querySelector('[data-rejform="' + t.dataset.rejopen + '"]');
      f.hidden = false; t.setAttribute('aria-expanded', 'true'); f.querySelector('textarea').focus();
    }
    if (t.dataset.rejcancel) {
      var g = document.querySelector('[data-rejform="' + t.dataset.rejcancel + '"]');
      g.hidden = true;
      var o = document.querySelector('[data-rejopen="' + t.dataset.rejcancel + '"]');
      o.setAttribute('aria-expanded', 'false'); o.focus();
    }
  });
  document.addEventListener('input', function (ev) {
    var t = ev.target;
    if (!t.dataset || !t.dataset.reason) { return; }
    $('#cnt' + t.dataset.reason).textContent = t.value.trim().length + ' / 500 (at least 5)';
    t.form.querySelector('[type=submit]').disabled = busy || !valid(t.form);
  });
  document.addEventListener('submit', function (ev) {
    var f = ev.target;
    if (f.dataset && f.dataset.google) {
      ev.preventDefault();
      if (busy) { return; }
      var g = { arena_id: Number(f.dataset.google) };
      f.querySelectorAll('[data-g]').forEach(function (el) {
        var v = el.value.trim();
        g[el.dataset.g] = el.dataset.g === 'link_url' ? v : (v === '' ? null : Number(v));
      });
      if (cur === 'venues') {
        busy = true;
        api('admin.php?action=set_google', { method: 'POST', body: g })
          .then(function () { toast('Google details saved.'); })
          .catch(function (e) { toast(e.message); })
          .then(function () { busy = false; return loadTab('venues'); });
        return;
      }
      decide('set_google', g, 'Google details saved.');
      return;
    }
    if (!f.dataset || !f.dataset.rejform) { return; }
    ev.preventDefault();
    if (!valid(f)) { return; }
    decide('reject', { arena_id: Number(f.dataset.rejform), reason: f.querySelector('textarea').value.trim() }, 'Arena sent back to the owner (demo email).');
  });

  KS.me().then(function (d) {
    if (!d.user || d.user.role !== 'admin') { location.replace('login.html?next=' + encodeURIComponent(KS.currentNext())); return; }
    initTabs();
  }).catch(function (e) { $('#pending').innerHTML = '<p class="ks-note">' + esc(e.message) + '</p>'; });
})();
