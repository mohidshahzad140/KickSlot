(function () {
  var esc = KS.esc, $ = function (s) { return document.querySelector(s); };
  var aid = null, courts = [], courtId = null, date = null, seq = 0, busy = false, byId = {}, first = true;
  var DATE_RE = /^\d{4}-\d{2}-\d{2}$/;

  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function ymd(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
  function addDays(s, n) { var d = new Date(s + 'T00:00:00'); d.setDate(d.getDate() + n); return ymd(d); }
  /** Operating day: until 6 AM it is still the previous date. */
  var TODAY = ymd(new Date(Date.now() - 6 * 3600 * 1000));
  var LAST = addDays(TODAY, 6), MIN = addDays(TODAY, -30);

  function validDate(s) { return DATE_RE.test(s || '') && s >= MIN && s <= LAST; }

  function syncUrl() {
    var q = new URLSearchParams(location.search);
    q.set('arena', aid); q.set('court', courtId); q.set('date', date);
    try { history.replaceState(null, '', location.pathname + '?' + q.toString() + location.hash); } catch (e) {}
  }

  function renderBar() {
    $('#courtTabs').innerHTML = courts.map(function (c) {
      return '<button class="ks-chip" type="button" data-court="' + esc(c.id) + '" aria-pressed="' + (c.id === courtId ? 'true' : 'false') + '">' + esc(c.label) + '</button>';
    }).join('');
    var h = '';
    for (var i = -1; i <= 6; i++) {
      var d = addDays(TODAY, i);
      h += '<button class="ks-chip" type="button" data-day="' + d + '" aria-pressed="' + (d === date ? 'true' : 'false') + '">' +
        esc(i === -1 ? 'Yesterday' : KS.dayLabel(d, i)) + '</button>';
    }
    $('#dayChips').innerHTML = h;
    var inp = $('#dateIn');
    inp.min = MIN; inp.max = LAST; inp.value = date;
  }

  function startsLater(d, hour) {
    var p = d.split('-');
    return new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2]), hour, 0, 0).getTime() > Date.now();
  }

  function row(r) {
    var body, acts = '';
    if (r.state === 'booked') {
      var b = r.booking;
      byId[b.id] = b;
      body = '<div class="ks-sr-main"><strong>' + esc(b.player_name) + '</strong> ' + KS.owner.phoneLink(b) + '</div>' +
        '<div class="ks-sr-meta">' + KS.owner.chip(b.status) + KS.owner.cashBadge(b) + '<span class="ks-bk-money">' + esc(KS.owner.money(b)) + '</span></div>';
      acts = KS.owner.actionBtns(b);
    } else if (r.state === 'blocked') {
      body = '<div class="ks-sr-meta"><span class="ks-st wait">Blocked</span>' + (r.reason ? '<span class="ks-sr-why">' + esc(r.reason) + '</span>' : '') + '</div>';
      acts = '<button class="ks-btn ghost" type="button" data-unblk="' + esc(r.hour) + '">Unblock</button>';
    } else {
      var open = date >= TODAY && date <= LAST && startsLater(date, r.hour);
      body = '<div class="ks-sr-meta">' + (open || date > LAST ? '<span class="ks-st">Free</span>' : '<span class="ks-st past">Past</span>') + '</div>';
      if (open) {
        acts = '<button class="ks-btn ghost" type="button" data-blk="' + esc(r.hour) + '">Block</button>';
      }
    }
    return '<li class="ks-sr" data-h="' + esc(r.hour) + '"><span class="ks-tag ks-sr-t">' + esc(KS.owner.hourLabel(r.hour)) + '</span>' +
      '<div class="ks-sr-b">' + body + '</div><div class="ks-sr-a">' + acts + '</div></li>';
  }

  function load() {
    var mine = ++seq;
    syncUrl();
    renderBar();
    $('#dayH').textContent = (courts.filter(function (c) { return c.id === courtId; })[0] || {}).label + ', ' + KS.longDate(date);
    if (first) { $('#sch').innerHTML = '<li class="ks-note">Loading...</li>'; }
    return KS.api('owner.php?action=schedule&court=' + encodeURIComponent(courtId) + '&date=' + encodeURIComponent(date)).then(function (d) {
      if (mine !== seq) { return; }
      first = false;
      byId = {};
      $('#sch').innerHTML = d.hours.map(row).join('') || '<li class="ks-note">No hours on this day.</li>';
    }).catch(function (e) {
      if (mine === seq) { $('#sch').innerHTML = '<li class="ks-note"></li>'; $('#sch').firstChild.textContent = e.message; }
    });
  }

  function setDate(d) { if (validDate(d)) { date = d; load(); } }

  function after(p) {
    return p.then(function () { return load(); }, function (e) {
      KS.toast(e.message);
      return load();
    });
  }

  $('#courtTabs').addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-court]');
    if (b) { courtId = Number(b.dataset.court); load(); }
  });
  $('#dayChips').addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-day]');
    if (b) { setDate(b.dataset.day); }
  });
  $('#dateIn').addEventListener('change', function () {
    if (validDate(this.value)) { setDate(this.value); } else { this.value = date; KS.toast('Pick a date from the last 30 days to the next 7'); }
  });

  $('#sch').addEventListener('click', function (ev) {
    var t = ev.target.closest('button');
    if (!t || busy) { return; }
    var li = t.closest('.ks-sr');
    if (t.hasAttribute('data-act')) {
      var bk = byId[t.dataset.bid];
      if (!bk) { return; }
      busy = true;
      li.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
      KS.owner.act(bk, t.dataset.act).then(function (went) { return went ? load() : li.querySelectorAll('button').forEach(function (x) { x.disabled = false; }); })
        .then(function () { busy = false; });
    } else if (t.hasAttribute('data-blk')) {
      var a = li.querySelector('.ks-sr-a');
      a.innerHTML = '<form class="ks-sr-blk" data-hour="' + esc(t.dataset.blk) + '"><label class="ks-field"><span>Reason (optional)</span>' +
        '<input type="text" maxlength="255" autocomplete="off" placeholder="Tournament, maintenance..."></label>' +
        '<button class="ks-btn" type="submit">Block hour</button><button class="ks-btn ghost" type="button" data-no>Back</button></form>';
      a.querySelector('input').focus();
    } else if (t.hasAttribute('data-no')) {
      load();
    } else if (t.hasAttribute('data-unblk')) {
      busy = true; t.disabled = true;
      after(KS.api('owner.php?action=unblock', { method: 'POST', body: { court_id: courtId, date: date, hour: Number(t.dataset.unblk) } })
        .then(function () { KS.toast('Hour unblocked'); })).then(function () { busy = false; });
    }
  });
  $('#sch').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = ev.target;
    if (busy) { return; }
    busy = true;
    f.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
    var reason = f.querySelector('input').value.trim();
    var body = { court_id: courtId, date: date, hour: Number(f.dataset.hour) };
    if (reason) { body.reason = reason; }
    after(KS.api('owner.php?action=block', { method: 'POST', body: body }).then(function () { KS.toast('Hour blocked'); }))
      .then(function () { busy = false; });
  });

  KS.owner.ready().then(function (ctx) {
    if (!ctx.arena) { return; }
    aid = ctx.arena.id;
    return KS.api('owner.php?action=arena&arena=' + encodeURIComponent(aid)).then(function (r) {
      courts = r.arena.courts.map(function (c) { return { id: Number(c.id), name: c.name, label: (c.sport_name ? c.sport_name + ', ' : '') + c.name }; });
      if (!courts.length) {
        $('#own-body').innerHTML = '<p class="ks-note">This arena has no courts yet. <a class="ks-link" href="' + esc(KS.owner.href('owner-courts.html')) + '">Add a court</a> to see its schedule.</p>';
        return;
      }
      var q = new URLSearchParams(location.search), want = Number(q.get('court'));
      courtId = courts.filter(function (c) { return c.id === want; })[0] ? want : courts[0].id;
      date = validDate(q.get('date')) ? q.get('date') : TODAY;
      return load();
    });
  }).catch(function (e) { KS.toast(e.message); });
})();
