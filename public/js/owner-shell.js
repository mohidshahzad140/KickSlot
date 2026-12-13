/* Owner pages shell: role gate, sub-menu, arena switcher, status banner, hour labels. */
(function () {
  var esc = KS.esc;
  var PAGES = [['owner.html', 'Dashboard', 'owner'], ['owner-schedule.html', 'Schedule', 'owner-schedule'],
    ['owner-bookings.html', 'Bookings', 'owner-bookings'], ['owner-arena.html', 'Arena', 'owner-arena'],
    ['owner-courts.html', 'Courts', 'owner-courts'], ['owner-settings.html', 'Settings', 'owner-settings']];
  var state = { id: null, arenas: [] };

  function $(id) { return document.getElementById(id); }

  function href(page) {
    return page + (state.id ? '?arena=' + encodeURIComponent(state.id) : '');
  }

  /** "10 AM"; 24 is "12 AM (midnight)", 25-30 "1 AM (next day)" ... "6 AM (next day)". */
  function hourLabel(h) {
    h = Number(h);
    var d = h % 24, label = (d % 12 || 12) + ' ' + (d < 12 ? 'AM' : 'PM');
    if (h === 24) { return label + ' (midnight)'; }
    return h > 24 ? label + ' (next day)' : label;
  }

  function menu(page) {
    var el = $('own-menu');
    if (!el) { return; }
    el.innerHTML = PAGES.map(function (p) {
      return '<a class="ks-chip" href="' + esc(href(p[0])) + '"' + (p[2] === page ? ' aria-current="page"' : '') + '>' + esc(p[1]) + '</a>';
    }).join('');
  }

  function switcher() {
    var el = $('own-switch');
    if (!el) { return; }
    var h = '';
    if (state.arenas.length > 1) {
      h += '<label class="ks-field"><span>Arena</span><select id="own-sel">' + state.arenas.map(function (a) {
        return '<option value="' + esc(a.id) + '"' + (a.id === state.id ? ' selected' : '') + '>' + esc(a.name) + '</option>';
      }).join('') + '</select></label>';
    }
    if (state.arenas.length) { h += '<a class="ks-link" href="owner-arena.html?new=1">Add another arena</a>'; }
    el.innerHTML = h;
    var sel = $('own-sel');
    if (sel) {
      sel.onchange = function () {
        location.href = location.pathname.split('/').pop() + '?arena=' + encodeURIComponent(sel.value);
      };
    }
  }

  function status(a) {
    var el = $('own-status');
    if (!el || !a) { return; }
    el.textContent = '';
    if (a.status === 'pending') {
      el.innerHTML = '<div class="ks-glass ks-ban" role="status"><span>Waiting for approval. Players cannot see this arena until an admin approves it.</span></div>';
    } else if (a.status === 'rejected') {
      var d = document.createElement('div');
      d.className = 'ks-glass ks-ban bad';
      d.setAttribute('role', 'status');
      var s = document.createElement('span');
      s.textContent = 'Sent back by the admin' + (a.reject_reason ? ': ' + a.reject_reason : '') + ' ';
      var l = document.createElement('a');
      l.className = 'ks-link';
      l.href = href('owner-arena.html');
      l.textContent = 'Edit and resubmit';
      s.appendChild(l);
      d.appendChild(s);
      el.appendChild(d);
    }
  }

  function empty() {
    var b = $('own-body');
    if (b) {
      b.innerHTML = '<div class="ks-glass ks-ow-empty"><h2>Submit your first arena</h2>' +
        '<p>Add your arena, its courts and prices. An admin approves it, then players can book.</p>' +
        '<a class="ks-btn" href="owner-arena.html?new=1">Submit your first arena</a></div>';
    }
  }

  /** Resolves {user, arenas, arena}; never resolves when it redirects. */
  function ready() {
    var page = document.body.dataset.page || '';
    return KS.me().then(function (d) {
      if (!d.user || d.user.role !== 'owner') {
        location.replace('login.html?next=' + encodeURIComponent(KS.currentNext()));
        return new Promise(function () {});
      }
      return KS.api('owner.php?action=arenas').then(function (r) {
        state.arenas = r.arenas; state.sports = r.sports || [];
        var want = Number(new URLSearchParams(location.search).get('arena'));
        var cur = r.arenas.filter(function (a) { return a.id === want; })[0] || r.arenas[0] || null;
        state.id = cur ? cur.id : null;
        var qp = new URLSearchParams(location.search);
        if (qp.has('arena') && (!cur || cur.id !== want)) {
          qp.delete('arena');
          var qs = qp.toString();
          try { history.replaceState(null, '', location.pathname + (qs ? '?' + qs : '') + location.hash); } catch (e) {}
        }
        var isNew = page === 'owner-arena' && new URLSearchParams(location.search).get('new') === '1';
        menu(page);
        switcher();
        if (!cur) {
          if (!isNew) { empty(); }
        } else if (!isNew) {
          status(cur);
        }
        return { user: d.user, arenas: r.arenas, sports: r.sports || [], arena: isNew ? null : cur, isNew: isNew, empty: !cur && !isNew };
      });
    }).catch(function (e) {
      var b = $('own-body');
      if (b) { b.innerHTML = '<p class="ks-note"></p>'; b.firstChild.textContent = e.message; }
      return new Promise(function () {});
    });
  }

  /* ---------- booking rendering and actions, shared by schedule and bookings pages ---------- */
  var STATUS = { pending_payment: ['Awaiting payment', 'wait'], confirmed: ['Confirmed', 'ok'], cancelled: ['Cancelled', 'off'],
    expired: ['Expired', 'off'], completed: ['Played', 'done'], no_show: ['No-show', 'bad'] };
  var ACT_LABEL = { cancel: 'Cancel booking', completed: 'Mark played', no_show: 'Mark no-show' };

  function chip(status) {
    var st = STATUS[status] || [status, ''];
    return '<span class="ks-st ' + esc(st[1]) + '">' + esc(st[0]) + '</span>';
  }

  function money(b) {
    var rs = KS.rs, m;
    if (b.status === 'pending_payment') {
      m = 'To pay now ' + rs(b.pay_now_rs);
    } else if (b.status === 'confirmed' || b.status === 'completed' || b.status === 'no_show') {
      m = 'Paid ' + rs(b.pay_now_rs) + (b.due_at_ground_rs ? ', Due at ground ' + rs(b.due_at_ground_rs) : '');
    } else {
      m = 'Total ' + rs(b.total_rs);
    }
    return m;
  }

  function cashBadge(b) {
    return b.payment_mode === 'ground' && b.cash_received ? '<span class="ks-st ok">Cash received</span>' : '';
  }

  function phoneLink(b) {
    var p = String(b.player_phone || '');
    return p ? '<a class="ks-link ks-ph" href="tel:' + esc(p.replace(/[^0-9+]/g, '')) + '">' + esc(p) + '</a>' : '';
  }

  function actionBtns(b) {
    return (b.actions || []).map(function (a) {
      var label = a === 'cash' ? (b.cash_received ? 'Undo cash received' : 'Cash received') : ACT_LABEL[a];
      if (!label) { return ''; }
      return '<button class="ks-btn ghost" type="button" data-act="' + esc(a) + '" data-bid="' + esc(b.id) + '" aria-label="' +
        esc(label + ' for ' + b.player_name) + '">' + esc(label) + '</button>';
    }).join('');
  }

  /** Confirms if needed, calls the API and toasts. Resolves true if the owner went ahead (caller refetches), false if they backed out. */
  function act(b, a) {
    var call;
    if (a === 'cancel') {
      var msg = b.pay_now_rs > 0 ? 'Cancel this booking? The player gets ' + KS.rs(b.pay_now_rs) + ' back in full.' : 'Cancel this booking? The player had paid nothing online.';
      if (b.cash_received) { msg += ' Cash was marked received. Return it to the player in person.'; }
      if (!confirm(msg)) { return Promise.resolve(false); }
      call = KS.api('owner.php?action=cancel', { method: 'POST', body: { booking_id: b.id } }).then(function (r) {
        if (r.refund === 'failed') {
          KS.toast('Booking cancelled, but the refund of ' + KS.rs(r.owed_rs) + ' failed. You still owe the player ' + KS.rs(r.owed_rs) + '.');
        } else if (r.refunded_rs > 0) {
          KS.toast('Booking cancelled. ' + KS.rs(r.refunded_rs) + ' refunded to the player.');
        } else {
          KS.toast('Booking cancelled. Nothing was paid online, so no refund.');
        }
      });
    } else if (a === 'completed' || a === 'no_show') {
      if (a === 'no_show' && !confirm('Mark this booking as a no-show? It counts against the player.')) { return Promise.resolve(false); }
      call = KS.api('owner.php?action=mark', { method: 'POST', body: { booking_id: b.id, to: a } }).then(function () {
        KS.toast(a === 'completed' ? 'Marked as played' : 'Marked as no-show');
      });
    } else if (a === 'cash') {
      call = KS.api('owner.php?action=cash', { method: 'POST', body: { booking_id: b.id, received: !b.cash_received } }).then(function () {
        KS.toast(b.cash_received ? 'Cash marked as not received' : 'Cash marked as received');
      });
    } else {
      return Promise.resolve(false);
    }
    return call.then(function () { return true; }, function (e) { KS.toast(e.message); return true; });
  }

  KS.owner = {
    ready: ready, hourLabel: hourLabel, href: href,
    chip: chip, money: money, cashBadge: cashBadge, phoneLink: phoneLink, actionBtns: actionBtns, act: act,
    arenaId: function () { return state.id; },
    PHOTO: /^img\/arenas\/\d+\/[0-9a-f]{32}\.(png|jpg)$/
  };
})();
