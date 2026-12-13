(function () {
  KS.api('stats.php').then(function (r) {
    var busy = r.busiest || [], total = 0;
    busy.forEach(function (b) { total += b.booked; });
    document.getElementById('pvBook').textContent = total;
    KS.bars(document.getElementById('pvBars'), busy, { peak: true });
  }).catch(function () {});
})();
