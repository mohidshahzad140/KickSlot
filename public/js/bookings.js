(function () {
  var api = KS.api, esc = KS.esc, rs = KS.rs, toast = KS.toast, $ = function (s) { return document.querySelector(s); };
  var list = [];

  var BANNERS = {
    confirmed: ['Booked. Your confirmation email is on its way.', false],
    expired: ['Your hold ran out. Nothing was charged.', true],
    payment_failed: ['Payment failed. Nothing was charged and the slot was released.', true],
    expired_refunded: ['Payment came in after your hold ran out. It has been refunded.', true],
    refund_pending: ['Payment came in late and the refund didn’t go through. Contact the arena.', true],
    cancelled: ['Booking cancelled.', false]
  };
  var STATUS = { pending_payment: ['Awaiting payment', 'wait'], confirmed: ['Confirmed', 'ok'], cancelled: ['Cancelled', 'off'],
    expired: ['Expired', 'off'], completed: ['Played', 'done'], no_show: ['No-show', 'bad'], payment_failed: ['Payment failed', 'off'],
    refund_pending: ['Refund pending', 'wait'], expired_refunded: ['Refunded', 'off'] };

  function banner() {
    var s = new URLSearchParams(location.search).get('s');
    var b = BANNERS[s];
    if (b) { $('#banner').innerHTML = '<div class="ks-glass ks-ban' + (b[1] ? ' bad' : '') + (s === 'confirmed' ? ' win' : '') + '">' +
      (s === 'confirmed' ? '<span class="t-success-check" data-state="in" aria-hidden="true"><svg viewBox="0 0 24 24" width="26" height="26" fill="none"><path d="M5 12.5 10 17.5 19 7"/></svg></span>' : '') + esc(b[0]) + '</div>'; }
    if (s !== null) {
      var q = new URLSearchParams(location.search); q.delete('s'); q.delete('b');
      var qs = q.toString();
      try { history.replaceState(null, '', location.pathname + (qs ? '?' + qs : '') + location.hash); } catch (e) {}
    }
  }

  function card(b) {
    var st = STATUS[b.status] || [b.status, ''];
    var money;
    if (b.status === 'pending_payment') {
      money = 'To pay now ' + rs(b.pay_now_rs);
    } else if (b.status === 'confirmed' || b.status === 'completed' || b.status === 'no_show') {
      money = 'Paid ' + rs(b.pay_now_rs) + (b.due_at_ground_rs ? ', Due at ground ' + rs(b.due_at_ground_rs) : '');
      if (b.payment_mode === 'online' && b.total_rs > b.pay_now_rs) { money += ', Saved ' + rs(b.total_rs - b.pay_now_rs) + ' online'; }
    } else {
      money = 'Total ' + rs(b.total_rs);
    }
    var action = '';
    if (b.status === 'pending_payment') {
      action = '<button class="ks-btn" type="button" data-pay="' + b.id + '">Pay now</button>';
    } else if (b.status === 'confirmed') {
      action = b.can_cancel ? '<button class="ks-btn ghost" type="button" data-cancel="' + b.id + '">Cancel</button>'
        : '<button class="ks-btn ghost" type="button" disabled title="Too late to cancel">Closed</button>';
    }
    var rated = '';
    if (b.review) {
      rated = '<p class="ks-bk-rated">' + KS.stars(b.review.stars) + '<span class="ks-tag">Your review</span></p>' +
        (b.review.body ? '<p class="ks-bk-rbody">' + esc(b.review.body) + '</p>' : '');
    } else if (b.can_review) {
      action = '<button class="ks-btn ghost" type="button" data-rate="' + b.id + '" aria-expanded="false" aria-controls="rf' + b.id + '">Rate this game</button>';
    }
    return '<article class="ks-glass ks-bk"><div class="ks-bk-i"><span class="ks-st ' + st[1] + '">' + esc(st[0]) + '</span>' +
      '<h3>' + esc(b.arena_name) + ', ' + esc(b.court_name) + '</h3>' +
      '<p>' + esc(KS.longDate(b.slot_date)) + ', ' + esc(b.labels.join(', ')) + '</p>' +
      '<p class="ks-note">Ref ' + esc(b.ref) + '</p>' +
      '<p class="ks-bk-money">' + esc(money) + '</p>' + rated + '</div>' +
      (action ? '<div class="ks-bk-s">' + action + '</div>' : '') +
      (b.can_review && !b.review ? reviewForm(b.id) : '') + '</article>';
  }

  function reviewForm(id) {
    var stars = [1, 2, 3, 4, 5].map(function (n) {
      return '<label class="ks-star"><input class="ks-vh" type="radio" name="stars' + id + '" value="' + n + '"><span aria-hidden="true">★</span><span class="ks-vh">' + n + (n === 1 ? ' star' : ' stars') + '</span></label>';
    }).join('');
    return '<form class="ks-rvf" id="rf' + id + '" data-rvform="' + id + '" hidden novalidate>' +
      '<fieldset class="ks-rvf-st"><legend>Your rating</legend><div class="ks-stars-in">' + stars + '</div></fieldset>' +
      '<label class="ks-field"><span>Comment (optional)</span><textarea rows="3" maxlength="1000" aria-describedby="rc' + id + '"></textarea></label>' +
      '<p class="ks-note" id="rc' + id + '" aria-live="off">0 / 1000</p><p class="ks-err" data-rverr role="alert"></p>' +
      '<div class="ks-adm-act"><button class="ks-btn" type="submit">Submit review</button><button class="ks-btn ghost" type="button" data-rvcancel="' + id + '">Cancel</button></div></form>';
  }

  function paintStars(f) {
    var v = Number((f.querySelector('input:checked') || {}).value) || 0;
    f.querySelectorAll('.ks-star').forEach(function (l) { l.classList.toggle('on', Number(l.querySelector('input').value) <= v); });
  }

  function render() {
    var up = list.filter(function (b) { return b.status === 'pending_payment' || (b.status === 'confirmed' && b.can_cancel); });
    var past = list.filter(function (b) { return up.indexOf(b) < 0; });
    $('#up').innerHTML = up.length ? up.map(card).join('') : '<p class="ks-note">Nothing booked yet. <a href="arenas.html" class="ks-link">Find a slot and book it.</a></p>';
    $('#past').innerHTML = past.length ? past.map(card).join('') : '<p class="ks-note">No past bookings.</p>';
  }

  function load() {
    return api('bookings.php').then(function (r) { list = r.bookings; render(); });
  }

  var busy = false;
  function cancel(id) {
    if (busy) { return; }
    var b = list.filter(function (x) { return x.id === id; })[0];
    if (!b) { return; }
    var msg = b.refund_if_cancelled > 0 ? 'Cancel this booking? You will be refunded ' + rs(b.refund_if_cancelled) + '.'
      : 'Cancel this booking? It is less than 3 hours before the slot, so no refund (Rs 0).';
    if (!confirm(msg)) { return; }
    busy = true; lock(true);
    api('bookings.php?action=cancel', { method: 'POST', body: { booking_id: id } }).then(function (r) {
      if (r.refund_status === 'failed') { toast('Cancelled. Refund failed — contact the arena.'); }
      else if (r.refund_rs > 0) { toast('Booking cancelled. ' + rs(r.refund_rs) + ' refunded.'); }
      else { toast('Booking cancelled. No refund (' + rs(0) + ').'); }
      KS.layout.refreshUser();
      return load();
    }).catch(function (e) { toast(e.message); load().catch(function () {}); }).then(function () { busy = false; lock(false); });
  }

  function lock(on) {
    document.querySelectorAll('[data-cancel],[data-pay]').forEach(function (b) { b.disabled = on; });
  }

  function pay(id) {
    if (busy) { return; }
    busy = true; lock(true);
    api('payments.php?action=begin', { method: 'POST', body: { booking_id: id } })
      .then(function (p) { location.href = p.redirect; })
      .catch(function (e) { toast(e.message); busy = false; load().catch(function () {}).then(function () { lock(false); }); });
  }

  document.addEventListener('click', function (ev) {
    var c = ev.target.closest('[data-cancel]'), p = ev.target.closest('[data-pay]');
    var r = ev.target.closest('[data-rate]'), rc = ev.target.closest('[data-rvcancel]');
    if (r) {
      var f = document.getElementById('rf' + r.dataset.rate);
      f.hidden = false; r.setAttribute('aria-expanded', 'true');
      f.querySelector('input').focus();
    }
    if (rc) {
      var g = document.getElementById('rf' + rc.dataset.rvcancel);
      g.hidden = true;
      var o = document.querySelector('[data-rate="' + rc.dataset.rvcancel + '"]');
      o.setAttribute('aria-expanded', 'false'); o.focus();
    }
    if (c) { cancel(Number(c.dataset.cancel)); }
    if (p) { pay(Number(p.dataset.pay)); }
  });

  document.addEventListener('change', function (ev) {
    var f = ev.target.closest && ev.target.closest('[data-rvform]');
    if (f && ev.target.type === 'radio') { paintStars(f); }
  });
  document.addEventListener('input', function (ev) {
    var t = ev.target, f = t.closest && t.closest('[data-rvform]');
    if (f && t.tagName === 'TEXTAREA') { f.querySelector('[id^=rc]').textContent = t.value.length + ' / 1000'; }
  });
  document.addEventListener('submit', function (ev) {
    var f = ev.target.closest('[data-rvform]');
    if (!f) { return; }
    ev.preventDefault();
    var err = f.querySelector('[data-rverr]'), pick = f.querySelector('input:checked'), btn = f.querySelector('[type=submit]');
    err.textContent = '';
    if (!pick) { err.textContent = 'Pick a star rating.'; f.querySelector('input').focus(); return; }
    btn.disabled = true;
    api('reviews.php?action=create', { method: 'POST', body: { booking_id: Number(f.dataset.rvform), stars: Number(pick.value), body: f.querySelector('textarea').value.trim() || null } })
      .then(function () { toast('Thanks for your review.'); return load(); })
      .catch(function (e) {
        err.textContent = e.message; btn.disabled = false;
        if (e.code === 'bad_state') { load().catch(function () {}); }
      });
  });

  KS.me().then(function (d) {
    if (!d.user) { location.replace('login.html?next=' + encodeURIComponent(KS.currentNext())); return; }
    if (d.user.role !== 'player') { $('#up').innerHTML = '<p class="ks-note">Bookings are for player accounts.</p>'; return; }
    banner();
    return load();
  }).catch(function (e) { $('#up').innerHTML = '<p class="ks-note">' + esc(e.message) + '</p>'; });
})();
