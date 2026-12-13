/* Home page (v2, sporty redesign): live data from the existing APIs, motion from GSAP + ScrollTrigger + Lenis.
   Everything works without motion: the footer Motion switch (KS.calm) or a failed CDN skips all of it. */
(function () {
  var api = KS.api, esc = KS.esc, rs = KS.rs;
  function $(s) { return document.querySelector(s); }
  function $$(s) { return Array.prototype.slice.call(document.querySelectorAll(s)); }

  var calm = (KS.calm && KS.calm()) || typeof gsap === 'undefined' || typeof ScrollTrigger === 'undefined';
  var dates = [], sports = [], sport = '', homeSeq = 0, introDone = calm;
  var detailCache = {}, dayCache = {};

  var courtSvg = KS.court; // js/courts.js

  /* ---------- helpers ---------- */
  function sportName(slug) {
    var s = sports.filter(function (x) { return x.slug === slug; })[0];
    return s ? s.name : '';
  }
  function withSport(q) { return sport ? q + (q.indexOf('?') > -1 ? '&' : '?') + 'sport=' + encodeURIComponent(sport) : q; }
  function arenaHref(id, date) { return withSport('arena.html?id=' + encodeURIComponent(id) + (date ? '&date=' + encodeURIComponent(date) : '')); }
  function eachSettled(list, fn) { return Promise.all(list.map(function (x) { return fn(x).catch(function () { return null; }); })); }
  function detail(id) {
    if (!detailCache[id]) { detailCache[id] = api('arenas.php?id=' + encodeURIComponent(id)).then(function (r) { return r.arena; }); }
    return detailCache[id];
  }
  /** One venue's courts (for the chosen sport) with their slots on a date. Cached per venue, date and sport. */
  function venueDay(a, date) {
    var key = a.id + '|' + date + '|' + sport, want = sport;
    if (!dayCache[key]) {
      dayCache[key] = detail(a.id).then(function (d) {
        var courts = (d.courts || []).filter(function (c) { return !want || c.sport_slug === want; });
        return eachSettled(courts, function (c) {
          return api('slots.php?court_id=' + encodeURIComponent(c.id) + '&date=' + encodeURIComponent(date)).then(function (r) { return { court: c, slots: r.slots || [] }; });
        }).then(function (list) { return { arena: a, detail: d, courts: list.filter(Boolean), date: date }; });
      });
      dayCache[key].catch(function () { delete dayCache[key]; });
    }
    return dayCache[key];
  }
  function pkNow() {
    try { return new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Karachi', hour: '2-digit', minute: '2-digit', hour12: false }).format(new Date()); }
    catch (e) { var d = new Date(); return String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0'); }
  }

  /* ---------- live numbers (count up once the intro has played) ---------- */
  function setStat(id, n) {
    var el = $(id); if (!el) { return; }
    el.dataset.to = n;
    if (!introDone || calm) { if (calm) { el.textContent = n; } return; }
    var o = { v: +el.textContent || 0 };
    gsap.to(o, { v: n, duration: 1.2, ease: 'power3.out', onUpdate: function () { el.textContent = Math.round(o.v); } });
  }

  /* ---------- search ---------- */
  $('#fs').addEventListener('submit', function (e) {
    e.preventDefault();
    var q = [];
    if ($('#fa').value) { q.push('area_id=' + encodeURIComponent($('#fa').value)); }
    if ($('#fd').value) { q.push('date=' + encodeURIComponent($('#fd').value)); }
    if (sport) { q.push('sport=' + encodeURIComponent(sport)); }
    location.href = 'arenas.html' + (q.length ? '?' + q.join('&') : '');
  });

  /* ---------- sports: chips ---------- */
  function renderSportChips() {
    $('#sportChips').innerHTML = [{ slug: '', name: 'All sports' }].concat(sports).map(function (s) {
      return '<button type="button" data-cur="' + esc(s.slug) + '" data-sport="' + esc(s.slug) + '" aria-pressed="' + (s.slug === sport ? 'true' : 'false') + '">' + esc(s.name) + '</button>';
    }).join('');
    $('#railAll').href = withSport('arenas.html');
  }
  function loadSports() {
    return api('arenas.php?sports=1').then(function (r) {
      sports = r.sports || [];
      var want = new URLSearchParams(location.search).get('sport') || '';
      sport = sports.some(function (s) { return s.slug === want; }) ? want : '';
      renderSportChips();
      setStat('#stS', sports.length);
    });
  }
  $('#sportChips').addEventListener('click', function (e) {
    var b = e.target.closest('button[data-sport]');
    if (!b || b.getAttribute('data-sport') === sport) { return; }
    sport = b.getAttribute('data-sport');
    try { history.replaceState(null, '', location.pathname + (sport ? '?sport=' + encodeURIComponent(sport) : '')); } catch (x) {}
    renderSportChips();
    var again = $('#sportChips [data-sport="' + sport + '"]'); if (again) { again.focus(); }
    loadArenas();
  });

  /* ---------- areas + days ---------- */
  function loadAreas() {
    return api('arenas.php?areas=1').then(function (r) {
      dates = r.dates || [];
      var list = r.areas || [], venues = 0;
      $('#fa').innerHTML = '<option value="">All areas</option>' + list.map(function (a) { return '<option value="' + esc(a.id) + '">' + esc(a.name) + '</option>'; }).join('');
      $('#fd').innerHTML = dates.map(function (d, i) { return '<option value="' + esc(d) + '">' + esc(KS.dayLabel(d, i)) + '</option>'; }).join('');
      list.forEach(function (a) { venues += Number(a.arena_count) || 0; });
      setStat('#stA', list.length);
      setStat('#stV', venues);
    });
  }

  /* ---------- scoreboard: free (and taken) evening hours ---------- */
  var board = [], boardShown = [], boardNext = 0, boardDate = '';
  function boardRows(days) {
    var out = [];
    days.forEach(function (v) {
      if (!v) { return; }
      var free = 0, taken = 0;
      v.courts.forEach(function (c) {
        c.slots.forEach(function (s) {
          if (s.hour < 17 || s.status === 'past') { return; }
          if (s.status === 'free' && free < 2) { free++; out.push({ a: v.arena, c: c.court, s: s, free: true }); }
          else if (s.status === 'booked' && taken < 1) { taken++; out.push({ a: v.arena, c: c.court, s: s, free: false }); }
        });
      });
    });
    return out.sort(function (x, y) { return x.s.hour - y.s.hour || (y.free - x.free); });
  }
  function rowInner(r) {
    var sub = (r.c.sport_name || sportName(r.c.sport_slug)) + ', ' + r.c.name;
    return '<div class="v">' + esc(r.a.name) + '<small>' + esc(sub) + ', ' + esc(r.a.area) + '</small></div><div class="t">' + esc(r.s.label) + '</div>' +
      '<div class="s' + (r.free ? '' : ' bk') + '">' + (r.free ? 'Free' : 'Booked') + '</div>';
  }
  function rowHref(r) { return arenaHref(r.a.id, boardDate); }
  function paintBoard(rows, date, when) {
    board = rows; boardDate = date; boardNext = 0;
    $('#boardT').textContent = when + ' in Faisalabad';
    var el = $('#rows');
    if (!rows.length) {
      el.innerHTML = '<p class="board-empty">No ' + esc((sportName(sport) || 'evening').toLowerCase()) + ' hours left ' + when.toLowerCase() + '. <a href="' + esc(withSport('arenas.html')) + '" style="color:var(--turf)">See other days</a>.</p>';
      chip1(null);
      return;
    }
    var n = Math.min(5, rows.length);
    boardShown = []; for (var i = 0; i < n; i++) { boardShown.push(i); }
    boardNext = n % rows.length;
    el.innerHTML = boardShown.map(function (i) {
      var r = rows[i];
      return '<a class="row" href="' + esc(rowHref(r)) + '" aria-label="' + esc(r.a.name + ', ' + r.c.name + ', ' + r.s.label + ', ' + (r.free ? 'free' : 'booked')) + '">' + rowInner(r) + '</a>';
    }).join('');
    chip1(rows.filter(function (r) { return r.free; })[0]);
    if (!calm) { gsap.from('#rows .row', { rotateX: -90, opacity: 0, stagger: .08, duration: .6, ease: 'back.out(1.6)', clearProps: 'transform,opacity' }); }
  }
  function flipRow() {
    if (calm || document.hidden || board.length <= boardShown.length) { return; }
    var rowsEl = $('#rows'), slot = Math.floor(Math.random() * boardShown.length), row = rowsEl.children[slot];
    while (boardShown.indexOf(boardNext) > -1) { boardNext = (boardNext + 1) % board.length; }
    var r = board[boardNext]; boardShown[slot] = boardNext; boardNext = (boardNext + 1) % board.length;
    if (!row || !r) { return; }
    gsap.timeline()
      .to(row, { rotateX: 90, duration: .22, ease: 'power2.in', onComplete: function () {
        row.innerHTML = rowInner(r); row.href = rowHref(r);
        row.setAttribute('aria-label', r.a.name + ', ' + r.c.name + ', ' + r.s.label + ', ' + (r.free ? 'free' : 'booked'));
      } })
      .to(row, { rotateX: 0, duration: .45, ease: 'back.out(2)' });
  }
  setInterval(flipRow, 2400);
  function tick() { $('#clock').textContent = pkNow(); }
  tick(); setInterval(tick, 15000);

  /* hero chips */
  function chip1(r) {
    var c = $('#chip1');
    c.innerHTML = r ? '<small class="live">Free ' + (boardDate === dates[0] ? 'tonight' : 'tomorrow') + '</small><span>' + esc(r.a.name.split(/[(\-–,]/)[0].trim()) + ', ' + esc(r.s.label) + '</span>'
      : '<small class="live">Tonight</small><span>Pick a day and book</span>';
  }
  function chip2(list) {
    var f = list.filter(function (a) { return (a.sports || []).indexOf('futsal') > -1; })[0] || list[0];
    if (!f || !(f.min_price > 0)) { return; }
    var team = (f.sports || []).indexOf('futsal') > -1 || (f.sports || [])[0] === 'cricket' ? 10 : (f.sports || [])[0] === 'padel' ? 4 : 2;
    $('#chip2').innerHTML = '<small>Split ' + team + ' ways</small><span>' + esc(rs(Math.ceil(f.min_price / team))) + ' each</span>';
  }

  /* ---------- venue rail ---------- */
  function nextFree(v) {
    var best = null;
    (v ? v.courts : []).forEach(function (c) {
      c.slots.forEach(function (s) { if (s.status === 'free' && (!best || s.hour < best.s.hour)) { best = { s: s, c: c.court }; } });
    });
    return best;
  }
  function card(a, d, date) {
    var slug = sport || (a.sports || [])[0] || 'futsal', cs = courtSvg(slug), photo = d && d.photos && d.photos[0];
    var g = a.google_rating, gc = a.google_count, own = a.rating_count > 0;
    var rate = g ? '<span class="vc-rate">★ ' + esc(Number(g).toFixed(1)) + ' on Google (' + esc(gc) + ')</span>'
      : own ? '<span class="vc-rate">★ ' + esc(Number(a.rating_avg).toFixed(1)) + ' (' + esc(a.rating_count) + ')</span>' : '';
    return '<a class="vc" data-cur="' + esc(slug) + '" href="' + esc(arenaHref(a.id, date)) + '" data-id="' + esc(a.id) + '">' +
      '<div class="vc-court" style="background:' + cs.bg + '">' + (photo ? '<img src="' + esc(photo) + '" alt="" loading="lazy">' : cs.svg) +
      '<span class="vc-sport">' + esc(sportName(slug) || slug) + '</span>' + rate + '</div>' +
      '<div class="vc-bd"><h3 class="x">' + esc(a.name) + '</h3><div class="area">' + esc(a.area) + ', ' + esc(a.city) + '</div>' +
      '<div class="vc-ft"><div class="next"><span class="live">Next free</span><b>…</b><span class="nc">Checking today</span></div>' +
      '<div class="pr">From ' + esc(rs(a.min_price)) + '<small>per hour</small></div></div></div></a>';
  }
  function fillNext(v) {
    if (!v) { return; }
    var n = nextFree(v); // the looping rail holds each card twice, so fill every copy
    $$('#rail .vc[data-id="' + v.arena.id + '"] .next').forEach(function (el) {
      el.innerHTML = n ? '<span class="live">Next free</span><b>' + esc(n.s.label) + '</b>' + esc(n.c.name) : '<span>Today</span><b>Full</b>Try tomorrow';
    });
  }
  var railLoop = null;
  function paintRail(list, date, mine) {
    if (railLoop) { railLoop.kill(); railLoop = null; gsap.set('#rail', { x: 0 }); }
    var top = list.slice(0, 8), rail = $('#rail');
    if (!top.length) {
      rail.innerHTML = '<p class="board-empty" style="color:var(--mute-d)">No ' + esc((sportName(sport) || '').toLowerCase()) + ' venues are live yet. <a href="arenas.html" style="border-bottom:2px solid var(--kick)">See all venues</a>.</p>';
      if (!calm) { ScrollTrigger.refresh(); }
      return Promise.resolve();
    }
    return eachSettled(top, function (a) { return detail(a.id); }).then(function (ds) {
      if (mine !== homeSeq) { return; }
      var html = top.map(function (a, i) { return card(a, ds[i], date); }).join('');
      rail.innerHTML = html;
      if (!calm) {
        // second copy for a seamless loop; hidden from screen readers and the tab order
        rail.insertAdjacentHTML('beforeend', html.replace(/<a class="vc"/g, '<a class="vc" aria-hidden="true" tabindex="-1"'));
        loopRail();
        gsap.from('#rail .vc', { y: 90, rotate: function (i) { return i % 2 ? 5 : -5; }, opacity: 0, stagger: .07, duration: 1, ease: 'expo.out', clearProps: 'transform,opacity',
          scrollTrigger: { trigger: '#railWrap', start: 'top 70%', once: true } });
      }
    });
  }

  /* ---------- boot / reload per sport ---------- */
  function loadArenas() {
    var mine = ++homeSeq, date = dates[0] || '';
    $('#rows').innerHTML = '<div class="sk board-sk"></div><div class="sk board-sk"></div><div class="sk board-sk"></div><div class="sk board-sk"></div><div class="sk board-sk"></div>';
    $('#rail').innerHTML = '<div class="vc skel"></div><div class="vc skel"></div><div class="vc skel"></div><div class="vc skel"></div>';
    return api('arenas.php?sort=popular' + (date ? '&date=' + encodeURIComponent(date) : '') + (sport ? '&sport=' + encodeURIComponent(sport) : '')).then(function (r) {
      if (mine !== homeSeq) { return; }
      var list = r.arenas || [];
      chip2(list);
      var railP = paintRail(list, date, mine).catch(function () {});
      var pool = list.slice(0, 12);
      var todayP = eachSettled(pool, function (a) { return venueDay(a, date); });
      railP.then(function () { return todayP; }).then(function (days) {
        if (mine !== homeSeq) { return; }
        days.forEach(fillNext);
      });
      return todayP.then(function (days) {
        if (mine !== homeSeq) { return; }
        var rows = boardRows(days);
        if (rows.some(function (x) { return x.free; }) || !dates[1]) { paintBoard(rows, date, 'Tonight'); return; }
        return eachSettled(pool, function (a) { return venueDay(a, dates[1]); }).then(function (d2) {
          if (mine === homeSeq) { paintBoard(boardRows(d2), dates[1], 'Tomorrow'); }
        });
      });
    }).catch(function (e) {
      if (mine !== homeSeq) { return; }
      $('#rows').innerHTML = '<p class="board-empty">Could not load tonight\'s hours. ' + esc(e.message || '') + '</p>';
      $('#rail').innerHTML = '<p class="board-empty" style="color:var(--mute-d)">Could not load venues. <a href="arenas.html" style="border-bottom:2px solid var(--kick)">Open the venue list</a>.</p>';
    });
  }

  /* ---------- charts ---------- */
  function hourTag(h) { var x = h % 24; return (x % 12 || 12) + (x < 12 ? 'a' : 'p'); }
  var chartsAnimated = false;
  function stats() {
    return api('stats.php').then(function (r) {
      var pr = r.sport_prices || [], busy = r.busiest || [];
      if (pr.length && !$('#prices').dataset.ready) {
        var top = 0; pr.forEach(function (p) { top = Math.max(top, p.max); });
        var axisMax = Math.max(1000, Math.ceil(top / 1000) * 1000);
        $('#prices').innerHTML = pr.map(function (p) {
          return '<a class="prow" href="arenas.html?sport=' + encodeURIComponent(p.slug) + '"><span class="nm">' + esc(p.name) + '</span>' +
            '<span class="trk"><span class="rng" style="--a:' + (p.min / axisMax * 100).toFixed(2) + '%;--w:' + ((p.max - p.min) / axisMax * 100).toFixed(2) + '%"></span></span>' +
            '<span class="rs">' + esc(rs(p.min)) + (p.max > p.min ? ' – ' + esc(rs(p.max).replace('Rs ', '')) : '') + '<small>per hour</small></span></a>';
        }).join('') + '<div class="axis" aria-hidden="true"><span></span><div><span>Rs 0</span><span>' + (axisMax / 2).toLocaleString('en-US') + '</span><span>' + axisMax.toLocaleString('en-US') + '</span></div><span></span></div>';
        $('#prices').dataset.ready = '1';
        $('#priceBox').hidden = false;
      }
      if (busy.length) {
        var max = 0; busy.forEach(function (b) { if (b.booked > max) { max = b.booked; } });
        var peak = busy.filter(function (b) { return b.booked === max; })[0];
        $('#busy').innerHTML = busy.map(function (b, i) {
          var h = max ? Math.round(b.booked / max * 100) : 0, cls = max && b.booked === max ? ' top' : (b.hour >= 17 ? ' eve' : '');
          return '<div class="bar' + cls + '" title="' + esc(b.label + ': ' + b.booked + ' booked') + '"><div class="trk"><i style="--h:' + h + '%"></i></div><span>' + (i % 3 === 0 ? esc(hourTag(b.hour)) : '&nbsp;') + '</span></div>';
        }).join('');
        $('#busy').setAttribute('aria-label', max && peak ? 'Bookings per hour. Busiest is ' + peak.label + ' with ' + max + '.' : 'No bookings yet this week.');
        $('#busyNote').textContent = max > 0 && peak
          ? 'Peak is ' + peak.label + ' with ' + max + ' booked hour' + (max === 1 ? '' : 's') + (peak.hour >= 17 ? '. Evenings go first.' : '.')
          : 'No bookings yet this week, so every hour is open.';
        $('#busyBox').hidden = false;
      }
      if (!calm && !chartsAnimated && (pr.length || busy.length)) {
        chartsAnimated = true;
        ScrollTrigger.refresh();
        gsap.timeline({ scrollTrigger: { trigger: '.chart-col', start: 'top 78%', once: true } })
          .from('.chart', { y: 60, opacity: 0, stagger: .15, duration: 1, ease: 'expo.out', clearProps: 'transform,opacity' })
          .from('#prices .rng', { scaleX: 0, stagger: .09, duration: 1.1, ease: 'expo.out', clearProps: 'transform' }, '<.25')
          .from('#prices .rs', { opacity: 0, x: 12, stagger: .09, duration: .6, ease: 'power3.out', clearProps: 'transform,opacity' }, '<.2')
          .from('#busy i', { scaleY: 0, stagger: .025, duration: .7, ease: 'expo.out', clearProps: 'transform' }, '<.1');
      }
    });
  }
  setInterval(function () { if (!document.hidden) { stats().catch(function () {}); } }, 60000);

  /* ---------- step scenes (static content) ---------- */
  var HOURS = ['5 PM', '6 PM', '7 PM', '8 PM', '9 PM', '10 PM', '11 PM', '12 AM'], OFF = [1, 3, 6];
  $('#sgrid').innerHTML = HOURS.map(function (h, i) { return '<div class="slot' + (OFF.indexOf(i) > -1 ? ' off' : (i === 4 && calm ? ' pick' : '')) + '">' + h + '</div>'; }).join('');
  $('#squad').innerHTML = 'AZ,HM,SB,UK,FR,AL,MN,ZK,BA,OK'.split(',').map(function (n) { return '<i>' + n + '</i>'; }).join('');
  if (calm) { $('#bill').textContent = 'Rs 450'; $('#billSub').textContent = 'each, for 10 players'; }

  var say = $('#say');
  say.innerHTML = say.textContent.split(' ').map(function (w) { return '<span class="w">' + esc(w) + '</span>'; }).join(' ');

  /* ---------- data ---------- */
  loadSports().catch(function () {}).then(loadAreas).catch(function () {}).then(loadArenas);
  stats().catch(function () {});

  if (calm) {
    document.body.classList.remove('loading');
    document.documentElement.classList.add('ks-static');
    $$('#loader,.wipe').forEach(function (el) { el.style.display = 'none'; });
    $$('#say .w').forEach(function (w) { w.style.color = '#fff'; });
    return;
  }

  /* =====================================================================
     MOTION
     ===================================================================== */
  gsap.registerPlugin(ScrollTrigger);
  try { history.scrollRestoration = 'manual'; } catch (e) {}
  window.scrollTo(0, 0);

  var lenis = typeof Lenis !== 'undefined' ? new Lenis({ lerp: 0.085, anchors: true }) : null;
  if (lenis) {
    lenis.on('scroll', ScrollTrigger.update);
    gsap.ticker.add(function (t) { lenis.raf(t * 1000); });
    gsap.ticker.lagSmoothing(0);
    lenis.stop();
  }

  var headA = gsap.utils.toArray('.h-a .line span'), headB = gsap.utils.toArray('.h-b .line span');
  gsap.set(headA.concat(headB), { y: 0, yPercent: 115 }); // y:0 drops the px offset GSAP reads from the CSS translateY(115%)
  gsap.set('#pitch', { rotateX: 75, rotateZ: -60, scale: .6, opacity: 0 });
  gsap.set('.chip', { scale: 0, opacity: 0 });
  var lmark = $('#lmark'); if (KS.logo) { lmark.insertAdjacentHTML('afterbegin', KS.logo); }

  /* intro: ball rolls to 100, two colour wipes, hero kicks in */
  var n = { v: 0 }, barW = function () { return $('.lbar').offsetWidth; };
  gsap.timeline({ onComplete: function () { document.body.classList.remove('loading'); if (lenis) { lenis.start(); } ScrollTrigger.refresh(); } })
    .from('#lmark > *', { opacity: 0, y: 14, stagger: .1, duration: .6, ease: 'power3.out' })
    .to(n, { v: 100, duration: 1.6, ease: 'power2.inOut', onUpdate: function () {
      $('#count').textContent = Math.round(n.v);
      $('#lfill').style.width = n.v + '%';
      gsap.set('#lball', { x: barW() * n.v / 100, rotate: n.v * 7.2 });
    } }, 0)
    .to('.w1', { y: '0%', duration: .7, ease: 'expo.inOut' }, '+=.1')
    .from('.w1 .x', { yPercent: 60, skewY: 8, duration: .7, ease: 'expo.out' }, '<.25')
    .to('.w2', { y: '0%', duration: .7, ease: 'expo.inOut' }, '+=.15')
    .from('.w2 .x', { yPercent: 60, skewY: 8, duration: .7, ease: 'expo.out' }, '<.25')
    .set(['#loader', '.w1'], { display: 'none' })
    .to('.w2', { y: '-100%', duration: .9, ease: 'expo.inOut' }, '+=.2')
    .set('.w2', { display: 'none' })
    .to('#pitch', { rotateX: 58, rotateZ: -28, scale: 1, opacity: 1, duration: 1.5, ease: 'expo.out' }, '-=.55')
    .to(headA, { yPercent: 0, stagger: .08, duration: 1.1, ease: 'expo.out' }, '<.1')
    .to('.chip', { scale: 1, opacity: 1, stagger: .15, duration: .8, ease: 'back.out(2)' }, '<.5')
    .from('.find,.sports,.stats', { opacity: 0, y: 16, duration: .8, stagger: .08, ease: 'power3.out', clearProps: 'transform,opacity' }, '<')
    .from('#ks-nav', { opacity: 0, duration: .8, clearProps: 'opacity' }, '<')
    .add(function () {
      introDone = true;
      heroLoop();
      $$('.stat .n').forEach(function (el) {
        if (el.dataset.to === undefined) { return; }
        var o = { v: 0 }; gsap.to(o, { v: +el.dataset.to, duration: 1.6, ease: 'power3.out', onUpdate: function () { el.textContent = Math.round(o.v); } });
      });
    }, '<');

  /* the pitch is alive: players drift, the ball gets passed */
  gsap.utils.toArray('.pl').forEach(function (p) {
    gsap.to(p, { x: 'random(-14,14)', y: 'random(-10,10)', duration: 'random(1.4,2.6)', ease: 'sine.inOut', repeat: -1, yoyo: true, repeatRefresh: true });
  });
  var pass = [[20, 50], [36, 28], [58, 45], [38, 70], [62, 38], [85, 47], [58, 45], [20, 50]], pi = 0;
  (function passBall() {
    pi = (pi + 1) % pass.length;
    gsap.to('#ball', { left: pass[pi][0] + '%', top: pass[pi][1] + '%', duration: .75, ease: 'power2.inOut', onComplete: function () { gsap.delayedCall(.25, passBall); } });
  })();
  if (matchMedia('(pointer: fine)').matches) {
    window.addEventListener('pointermove', function (e) {
      var x = e.clientX / innerWidth - .5, y = e.clientY / innerHeight - .5;
      gsap.to('.stage', { rotateY: x * 8, rotateX: -y * 6, duration: 1, ease: 'power3.out' });
    });
  }

  /* hero: the pitch turns on its own and the headline swaps every few seconds, no scrolling needed */
  function heroLoop() {
    gsap.to('#pitch', { rotateZ: '+=360', duration: 36, ease: 'none', repeat: -1 });
    gsap.timeline({ repeat: -1, yoyo: true, repeatDelay: 3.2, delay: 4 })
      .to(headA, { yPercent: -115, stagger: .06, duration: .45, ease: 'power3.in' })
      .to(headB, { yPercent: 0, stagger: .07, duration: .7, ease: 'expo.out' }, '+=.02');
  }

  /* words light up; scoreboard rolls in */
  gsap.to('#say .w', { color: '#ffffff', stagger: .1, ease: 'none', scrollTrigger: { trigger: '#say', start: 'top 80%', end: 'bottom 50%', scrub: true } });
  gsap.from('#board', { x: 80, rotateY: -14, opacity: 0, duration: 1.2, ease: 'expo.out', clearProps: 'transform,opacity', scrollTrigger: { trigger: '#board', start: 'top 80%', once: true } });

  /* daylight: the page opens like a curtain */
  gsap.from('.day', { clipPath: 'inset(14% 5% 0 5% round 2.5rem)', ease: 'none', scrollTrigger: { trigger: '.day', start: 'top bottom', end: 'top top', scrub: true } });
  gsap.from('.rail-head h2', { yPercent: 60, skewY: 6, opacity: 0, duration: 1, ease: 'expo.out', scrollTrigger: { trigger: '#railWrap', start: 'top 75%', once: true } });
  gsap.from('.charts .h2', { yPercent: 50, skewY: 6, opacity: 0, duration: 1, ease: 'expo.out', scrollTrigger: { trigger: '.charts', start: 'top 75%', once: true } });

  /* venue rail glides sideways on its own (the cards are there twice, so -50% loops seamlessly); hover, focus or touch pauses it */
  var railHold = function (on) { if (railLoop) { gsap.to(railLoop, { timeScale: on ? 0 : 1, duration: .5, overwrite: true }); } };
  ['pointerenter', 'focusin', 'touchstart'].forEach(function (ev) { $('#rail').addEventListener(ev, function () { railHold(true); }, { passive: true }); });
  ['pointerleave', 'focusout', 'touchend'].forEach(function (ev) { $('#rail').addEventListener(ev, function () { railHold(false); }, { passive: true }); });
  function loopRail() {
    var count = $$('#rail .vc').length / 2;
    railLoop = gsap.to('#rail', { xPercent: -50, duration: count * 4.5, ease: 'none', repeat: -1 });
    ScrollTrigger.refresh();
  }

  /* steps: stack, and each one plays its own little scene */
  var steps = gsap.utils.toArray('.step');
  steps.forEach(function (s, i) {
    if (i < steps.length - 1) {
      gsap.fromTo(s, { scale: 1, filter: 'brightness(1)' }, { scale: .93 - (steps.length - i) * .01, filter: 'brightness(.75)', ease: 'none', scrollTrigger: { trigger: steps[i + 1], start: 'top bottom', end: 'top 25%', scrub: true } });
    }
    gsap.from(s.querySelectorAll('.n,h3'), { yPercent: 50, opacity: 0, skewY: 5, stagger: .1, duration: .9, ease: 'expo.out', scrollTrigger: { trigger: s, start: 'top 70%', once: true } });
  });
  gsap.timeline({ scrollTrigger: { trigger: '.s1', start: 'top 65%', once: true } })
    .from('#sgrid .slot', { scale: 0, opacity: 0, stagger: .05, duration: .5, ease: 'back.out(2)' })
    .to('#sgrid .slot:nth-child(5)', { scale: 1.12, duration: .25, ease: 'power2.out', onStart: function () { $('#sgrid .slot:nth-child(5)').classList.add('pick'); } }, '+=.3')
    .to('#sgrid .slot:nth-child(5)', { scale: 1, duration: .4, ease: 'elastic.out(1,.4)' });
  gsap.set('.opt', { x: 60, opacity: 0 });
  ScrollTrigger.create({ trigger: '.s2', start: 'top 65%', once: true, onEnter: function () {
    gsap.to('.opt', { x: 0, opacity: 1, stagger: .12, duration: .8, ease: 'expo.out', clearProps: 'transform,opacity' });
    var payOn = true;
    setInterval(function () {
      if (document.hidden) { return; }
      payOn = !payOn;
      $('#o1').classList.toggle('on', payOn); $('#o2').classList.toggle('on', !payOn);
    }, 2200);
  } });
  /* The bill: starts when the number itself is on screen, waits a beat on Rs 4,500, then one step down per player.
     Plays again each time you come back to it. */
  var bill = $('#bill'), billTl = null;
  /* Set before anyone sees the card, and again when it leaves, so it never shows the finished total first. */
  function billRest() {
    if (billTl) { billTl.kill(); billTl = null; }
    bill.textContent = rs(4500); $('#billSub').textContent = 'for the hour';
    gsap.set('#squad i', { scale: 0, y: 30 });
    gsap.set(bill, { scale: 1.25 });
  }
  billRest();
  function splitBill() {
    var o = { v: 4500 }, n = $$('#squad i').length;
    billTl = gsap.timeline({ delay: .45 })
      .to('#squad i', { scale: 1, y: 0, stagger: .16, duration: .45, ease: 'back.out(2.4)' })
      .to(o, { v: 450, duration: .16 * n + .3, ease: 'power2.out', onUpdate: function () { bill.textContent = rs(Math.round(o.v / 10) * 10); } }, '<')
      .to(bill, { scale: 1, duration: .16 * n + .3, ease: 'power2.out' }, '<')
      .add(function () { $('#billSub').textContent = 'each, for 10 players'; })
      .fromTo(bill, { scale: 1.18 }, { scale: 1, duration: .6, ease: 'elastic.out(1,.45)' });
  }
  new IntersectionObserver(function (en) {
    var e = en[en.length - 1];
    if (e.intersectionRatio >= .6) { if (!billTl) { splitBill(); } }
    else if (!e.isIntersecting) { billRest(); }
  }, { threshold: [0, .6] }).observe($('.s3 .split'));

  /* end: headline rises */
  gsap.from('.end h2', { yPercent: 40, skewY: 6, opacity: 0, duration: 1.1, ease: 'expo.out', scrollTrigger: { trigger: '.end', start: 'top 70%', once: true } });
  window.addEventListener('load', function () { ScrollTrigger.refresh(); });
})();
