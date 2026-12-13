(function () {
  var esc = KS.esc, $ = function (s) { return document.querySelector(s); };
  var aid = null, seq = 0, busy = false, byId = {}, courtsDone = false, page = 1, pages = 1;
  var DATE_RE = /^\d{4}-\d{2}-\d{2}$/;
  var STATUSES = ['pending_payment', 'confirmed', 'completed', 'no_show', 'cancelled', 'expired'];

  function filters() {
    return { status: $('#fStatus').value, from: $('#fFrom').value, to: $('#fTo').value, court: $('#fCourt').value };
  }

  function syncUrl(f) {
    var q = new URLSearchParams();
    q.set('arena', aid);
    ['status', 'from', 'to', 'court'].forEach(function (k) { if (f[k]) { q.set(k, f[k]); } });
    if (page > 1) { q.set('page', page); }
    try { history.replaceState(null, '', location.pathname + '?' + q.toString() + location.hash); } catch (e) {}
  }

  function fromUrl() {
    var q = new URLSearchParams(location.search);
    var st = q.get('status'), fr = q.get('from'), to = q.get('to'), c = q.get('court'), p = Number(q.get('page'));
    $('#fStatus').value = STATUSES.indexOf(st) >= 0 ? st : '';
    $('#fFrom').value = DATE_RE.test(fr || '') ? fr : '';
    $('#fTo').value = DATE_RE.test(to || '') ? to : '';
    if (/^\d+$/.test(c || '')) {
      var o = document.createElement('option');
      o.value = c; o.textContent = 'Court ' + c;
      $('#fCourt').appendChild(o); $('#fCourt').value = c;
    }
    page = p >= 1 && p <= 100000 ? Math.floor(p) : 1;
  }

  /** Every court of the arena, hidden ones labelled "(removed)". */
  function fillCourts(list) {
    var sel = $('#fCourt'), cur = sel.value;
    sel.innerHTML = '<option value="">All courts</option>' + list.map(function (c) {
      return '<option value="' + esc(c.id) + '">' + esc((c.sport_name ? c.sport_name + ', ' : '') + c.name + (c.active ? '' : ' (removed)')) + '</option>';
    }).join('');
    sel.value = cur;
    if (sel.value !== cur) { sel.value = ''; }
    courtsDone = true;
  }

  function rowHtml(b) {
    byId[b.id] = b;
    return '<tr><td data-label="When"><b>' + esc(KS.longDate(b.slot_date)) + '</b><br><span class="ks-tag">' + esc(b.label) + '</span></td>' +
      '<td data-label="Court">' + esc(b.court_name) + '</td>' +
      '<td data-label="Player"><b>' + esc(b.player_name) + '</b><br>' + KS.owner.phoneLink(b) + '</td>' +
      '<td data-label="Status"><div class="ks-sr-meta">' + KS.owner.chip(b.status) + KS.owner.cashBadge(b) + '</div></td>' +
      '<td data-label="Payment"><span class="ks-bk-money">' + esc(KS.owner.money(b)) + '</span></td>' +
      '<td class="ks-bt-a">' + KS.owner.actionBtns(b) + '</td></tr>';
  }

  function render(d) {
    byId = {};
    var list = $('#list');
    if (!d.bookings.length) {
      list.innerHTML = '<p class="ks-note">No bookings match these filters.</p>';
    } else {
      list.innerHTML = '<table class="ks-bt"><thead><tr><th scope="col">When</th><th scope="col">Court</th><th scope="col">Player</th><th scope="col">Status</th><th scope="col">Payment</th>' +
        '<th scope="col"><span class="ks-vh">Actions</span></th></tr></thead><tbody>' + d.bookings.map(rowHtml).join('') + '</tbody></table>';
    }
    $('#cnt').textContent = d.total + ' booking' + (d.total === 1 ? '' : 's');
    pages = Math.max(1, Math.ceil(d.total / d.per_page));
    $('#pgn').hidden = pages < 2;
    $('#pgl').textContent = 'Page ' + page + ' of ' + pages;
    $('#prev').disabled = page <= 1;
    $('#next').disabled = page >= pages;
  }

  function load() {
    var mine = ++seq, f = filters();
    syncUrl(f);
    var qs = 'owner.php?action=bookings&arena=' + encodeURIComponent(aid) + '&page=' + page;
    ['status', 'from', 'to', 'court'].forEach(function (k) { if (f[k]) { qs += '&' + k + '=' + encodeURIComponent(f[k]); } });
    return KS.api(qs).then(function (d) {
      if (mine !== seq) { return; }
      if (!courtsDone) { fillCourts(d.courts || []); }
      var last = Math.max(1, Math.ceil(d.total / d.per_page));
      if (page > last) { page = last; return load(); }
      render(d);
    }).catch(function (e) {
      if (mine === seq && f.court && e.code === 'forbidden') {
        $('#fCourt').value = ''; page = 1;
        KS.toast('That court is not part of this arena. Showing all courts.');
        return load();
      }
      if (mine === seq) {
        $('#list').innerHTML = '<p class="ks-note"></p>';
        $('#list').firstChild.textContent = e.message;
        $('#cnt').textContent = '';
        $('#pgn').hidden = true;
      }
    });
  }

  $('#flt').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = filters();
    if (f.from && f.to && f.from > f.to) { KS.toast('The From date is after the To date'); return; }
    page = 1; load();
  });
  $('#fClear').addEventListener('click', function () {
    $('#fStatus').value = ''; $('#fFrom').value = ''; $('#fTo').value = ''; $('#fCourt').value = '';
    page = 1; load();
  });
  $('#prev').addEventListener('click', function () { if (page > 1) { page--; load(); window.scrollTo({ top: 0 }); } });
  $('#next').addEventListener('click', function () { if (page < pages) { page++; load(); window.scrollTo({ top: 0 }); } });

  $('#list').addEventListener('click', function (ev) {
    var t = ev.target.closest('button[data-act]');
    if (!t || busy) { return; }
    var bk = byId[t.dataset.bid], tr = t.closest('tr');
    if (!bk) { return; }
    busy = true;
    tr.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
    KS.owner.act(bk, t.dataset.act).then(function (went) {
      if (went) { return load(); }
      tr.querySelectorAll('button').forEach(function (x) { x.disabled = false; });
    }).then(function () { busy = false; });
  });

  KS.owner.ready().then(function (ctx) {
    if (!ctx.arena) { return; }
    aid = ctx.arena.id;
    fromUrl();
    return load();
  }).catch(function (e) { KS.toast(e.message); });
})();
