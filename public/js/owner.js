(function () {
  var esc = KS.esc, rs = KS.rs, $ = function (s) { return document.querySelector(s); };
  var period = 'today', seq = 0, aid = null;

  function kpi(label, value) {
    return '<div class="ks-glass ks-ow-kpi"><span class="ks-tag">' + esc(label) + '</span><strong>' + esc(value) + '</strong></div>';
  }
  function upcoming(list) {
    if (!list.length) { return '<p class="ks-note">No upcoming bookings.</p>'; }
    return '<ul class="ks-ow-up">' + list.slice(0, 5).map(function (u) {
      var href = 'owner-schedule.html?arena=' + encodeURIComponent(aid) + '&date=' + encodeURIComponent(u.slot_date);
      return '<li><a href="' + esc(href) + '"><span><b>' + esc(KS.longDate(u.slot_date)) + ', ' + esc(u.label) + '</b>' +
        '<small>' + esc(u.court_name) + ', ' + esc(u.player_name) + '</small></span>' +
        '<span class="ks-st ' + (u.status === 'confirmed' ? 'ok' : 'wait') + '">' + (u.status === 'confirmed' ? 'Confirmed' : 'Awaiting payment') + '</span></a></li>';
    }).join('') + '</ul>';
  }

  function load() {
    var mine = ++seq;
    return KS.api('owner.php?action=dashboard&arena=' + encodeURIComponent(aid) + '&period=' + encodeURIComponent(period)).then(function (d) {
      if (mine !== seq) { return; }
      $('#kpis').innerHTML = kpi('Bookings', d.bookings) + kpi('Booked hours', d.hours) + kpi('Revenue', rs(d.revenue_rs)) + kpi('Occupancy', d.occupancy_pct + '%');
      KS.bars($('#busy'), d.busiest, { peak: true });
      var max = 0, peak = null;
      d.busiest.forEach(function (b) { if (b.booked > max) { max = b.booked; peak = b; } });
      $('#busyNote').textContent = peak ? 'Busiest: ' + peak.label + ' with ' + max + ' booked hour' + (max === 1 ? '' : 's') + '.' : 'No bookings in this period yet.';
      $('#upcoming').innerHTML = upcoming(d.upcoming || []);
    }).catch(function (e) {
      if (mine === seq) { $('#kpis').innerHTML = ''; $('#upcoming').innerHTML = '<p class="ks-note">' + esc(e.message) + '</p>'; }
    });
  }

  KS.owner.ready().then(function (ctx) {
    if (!ctx.arena) { return; }
    aid = ctx.arena.id;
    document.querySelectorAll('[data-p]').forEach(function (b) {
      b.addEventListener('click', function () {
        period = b.dataset.p;
        document.querySelectorAll('[data-p]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        load();
      });
    });
    return load();
  });
})();
