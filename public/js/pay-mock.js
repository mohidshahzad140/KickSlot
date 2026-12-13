(function () {
  var ref = new URLSearchParams(location.search).get('ref') || '';
  var csrf = '';
  var payment = null;
  var $ = function (id) { return document.getElementById(id); };

  function api(url, body) {
    var opts = { credentials: 'same-origin' };
    if (body) {
      opts.method = 'POST';
      opts.headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf };
      opts.body = JSON.stringify(body);
    }
    return fetch(url, opts).then(function (r) { return r.json(); }).then(function (j) {
      if (!j.ok) { throw new Error(j.message || 'Request failed'); }
      return j.data;
    });
  }

  function show(msg) { $(payment ? 'err' : 'stop').textContent = msg; }
  function rs(n) { return 'Rs ' + Number(n).toLocaleString('en-US'); }

  /* The three ways to pay are for show: whichever is picked, the same mock payment runs. Nothing about the choice is sent or saved. */
  var WAYS = {
    card: { name: 'card', html: '<div class="pm-card" role="img" aria-label="Sample card, not a real one"><span>Sample card</span><i></i><b>0000 0000 0000 0000</b><small>KickSlot player</small><small>12/30</small></div>' },
    easypaisa: { name: 'Easypaisa', html: '<ol class="pm-steps"><li>We send a request to your Easypaisa number</li><li>You open the app and approve it with your PIN</li><li>Your slot is booked</li></ol>' },
    jazzcash: { name: 'JazzCash', html: '<ol class="pm-steps"><li>We send a request to your JazzCash number</li><li>You open the app and approve it with your MPIN</li><li>Your slot is booked</li></ol>' }
  };
  function pick() {
    var w = WAYS[document.querySelector('input[name=way]:checked').value];
    $('show').innerHTML = w.html;
    $('pay').textContent = 'Pay ' + rs(payment.amount_rs) + ' by ' + w.name;
  }
  document.querySelectorAll('input[name=way]').forEach(function (i) { i.addEventListener('change', pick); });

  function finish(result) {
    $('actions').hidden = true;
    // Mock stand-in for the gateway: ask the server to sign the result, then post it back like a gateway callback.
    api('../api/payments.php?action=sign', { ref: ref, result: result })
      .then(function (s) {
        return api('../api/payments.php?action=complete', { ref: ref, result: result, sig: s.sig });
      })
      .then(function (r) {
        if (navigator.sendBeacon) { navigator.sendBeacon('../api/tick.php'); } // send the confirmation email now
        location.href = 'bookings.html?b=' + encodeURIComponent(r.booking_id) + '&s=' + encodeURIComponent(r.status);
      })
      .catch(function (e) { show(e.message); $('actions').hidden = false; });
  }

  if (!ref) { $('info').textContent = ''; show('Missing payment reference.'); return; }

  api('../api/auth.php?action=me')
    .then(function (me) {
      csrf = me.csrf;
      if (!me.user) { throw new Error('Please log in first.'); }
      return api('../api/payments.php?action=info&ref=' + encodeURIComponent(ref));
    })
    .then(function (p) {
      payment = p;
      var info = $('info'), box = document.createElement('div'), amt = document.createElement('div'),
        h = document.createElement('h2'), d = document.createElement('p');
      info.textContent = '';
      amt.className = 'ks-term-amt'; amt.textContent = rs(p.amount_rs);
      box.className = 'ks-term-box';
      h.textContent = p.arena_name + ', ' + p.court_name;
      d.textContent = new Date(p.slot_date + 'T00:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' }) + ', ' + p.labels.join(', ');
      box.appendChild(h); box.appendChild(d);
      info.appendChild(amt); info.appendChild(box);
      pick();
      $('actions').hidden = false;
    })
    .catch(function (e) { $('info').textContent = ''; show(e.message); });

  $('pay').addEventListener('click', function () { finish('success'); });
  $('fail').addEventListener('click', function () { finish('fail'); });
})();
