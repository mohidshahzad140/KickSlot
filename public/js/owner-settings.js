(function () {
  var rs = KS.rs, $ = function (s) { return document.querySelector(s); };
  var aid = null, busy = false;

  function vals() {
    var p = $('#s-pct').value.trim(), d = $('#s-dep').value.trim();
    return { pct: /^\d+$/.test(p) ? Number(p) : NaN, dep: /^\d+$/.test(d) ? Number(d) : NaN };
  }
  function example() {
    var v = vals(), price = 4000, el = $('#eg');
    if (isNaN(v.pct) || isNaN(v.dep) || v.pct > 50 || v.dep > 5000) { el.textContent = 'Enter a discount from 0 to 50 and a deposit from 0 to 5,000.'; return; }
    var online = price - Math.round(price * v.pct / 100), dep = Math.min(v.dep, price);
    el.textContent = 'A ' + rs(price) + ' hour costs ' + rs(online) + ' online or ' + rs(dep) + ' now + ' + rs(price - dep) + ' at the ground.';
  }
  function msg(t) { var m = $('#sfMsg'); m.textContent = t || ''; m.hidden = !t; }

  KS.owner.ready().then(function (ctx) {
    if (!ctx.arena) { return; }
    aid = ctx.arena.id;
    return KS.api('owner.php?action=arena&arena=' + encodeURIComponent(aid)).then(function (r) {
      $('#s-pct').value = r.arena.online_discount_pct;
      $('#s-dep').value = r.arena.deposit_rs;
      example();
    });
  }).catch(function (e) { msg(e.message); });

  $('#sf').addEventListener('input', example);
  $('#sf').addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (busy || aid === null) { return; }
    var v = vals();
    if (isNaN(v.pct) || v.pct > 50) { msg('Online discount must be 0-50%'); return; }
    if (isNaN(v.dep) || v.dep > 5000) { msg('Deposit must be Rs 0-5,000'); return; }
    busy = true; msg(''); $('#sfSave').disabled = true;
    KS.api('owner.php?action=settings', { method: 'POST', body: { arena_id: aid, online_discount_pct: v.pct, deposit_rs: v.dep } })
      .then(function () { KS.toast('Settings saved'); })
      .catch(function (e) { msg(e.message); })
      .then(function () { busy = false; $('#sfSave').disabled = false; });
  });
})();
