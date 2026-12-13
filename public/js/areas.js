(function () {
  var esc = KS.esc, rs = KS.rs, box = document.getElementById('areas');
  KS.api('arenas.php?areas=1').then(function (r) {
    if (!r.areas.length) { box.innerHTML = '<p class="ks-note">No areas yet.</p>'; return; }
    box.innerHTML = r.areas.map(function (a) {
      var has = a.arena_count > 0;
      return '<a class="ks-area ks-glass" href="arenas.html?area_id=' + encodeURIComponent(a.id) + '">' +
        '<h2>' + esc(a.name) + '</h2>' +
        '<div class="ks-area-ft"><span class="ks-tag">' + esc(a.arena_count) + (a.arena_count === 1 ? ' arena' : ' arenas') + '</span>' +
        '<span class="ks-tag' + (has && a.min_price != null ? ' lime' : '') + '">' + (!has ? 'No arenas yet' : a.min_price != null ? 'From ' + esc(rs(a.min_price)) : 'No pricing yet') + '</span></div></a>';
    }).join('');
  }).catch(function (e) {
    box.innerHTML = '<p class="ks-note">Could not load areas. ' + esc(e.message) + '</p>';
  });
})();
