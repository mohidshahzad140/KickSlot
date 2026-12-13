(function () {
  var esc = KS.esc, $ = function (s) { return document.querySelector(s); };
  var aid = null, arena = null, sports = [], adding = false, busy = false;

  function hourOpts(from, to, sel, blank) {
    var h = blank ? '<option value=""' + (sel === null ? ' selected' : '') + '>' + esc(blank) + '</option>' : '';
    for (var i = from; i <= to; i++) {
      h += '<option value="' + i + '"' + (i === sel ? ' selected' : '') + '>' + esc(KS.owner.hourLabel(i)) + '</option>';
    }
    return h;
  }
  function field(label, inner) {
    return '<label class="ks-field"><span>' + esc(label) + '</span>' + inner + '</label>';
  }

  function sportById(id) { return sports.filter(function (s) { return String(s.id) === String(id); })[0] || null; }
  function unitName(s) { var u = s ? s.unit : 'court'; return u.charAt(0).toUpperCase() + u.slice(1); }
  function sportSel(sel) {
    return '<select data-k="sport_id" required><option value=""' + (sel ? '' : ' selected') + '>Pick a sport</option>' + sports.map(function (s) {
      return '<option value="' + esc(s.id) + '"' + (String(s.id) === String(sel) ? ' selected' : '') + '>' + esc(s.name) + '</option>';
    }).join('') + '</select>';
  }

  function card(c) {
    var o = Number(arena.open_hour), cl = Number(arena.close_hour), isNew = !c;
    c = c || { id: '', sport_id: '', name: '', base_price: '', peak_price: null, peak_start: null, peak_end: null };
    var ps = c.peak_start === null ? null : Number(c.peak_start), pe = c.peak_end === null ? null : Number(c.peak_end);
    return '<form class="ks-glass ks-ow-card ks-ow-court" data-id="' + esc(c.id) + '" novalidate>' +
      '<h2 class="ks-ow-h">' + (isNew ? 'New court' : esc(c.name)) + '</h2>' +
      '<p class="ks-note" role="alert" data-msg hidden></p>' +
      '<div class="ks-ow-two">' + field('Sport', sportSel(c.sport_id)) +
      field('Name', '<input type="text" data-k="name" maxlength="80" value="' + esc(c.name) + '" placeholder="' + esc(isNew ? 'Leave blank for ' + unitName(sportById(c.sport_id) || sports[0]) + ' N' : '') + '" autocomplete="off">') + '</div>' +
      '<div class="ks-ow-two">' +
      field('Base price (Rs per hour)', '<input type="number" data-k="base_price" min="100" max="50000" step="50" inputmode="numeric" value="' + esc(c.base_price) + '" required>') + '</div>' +
      '<div class="ks-ow-three">' + field('Peak price (Rs, optional)', '<input type="number" data-k="peak_price" min="100" max="50000" step="50" inputmode="numeric" value="' + esc(c.peak_price === null ? '' : c.peak_price) + '">') +
      field('Peak starts', '<select data-k="peak_start">' + hourOpts(o, cl - 1, ps, 'No peak') + '</select>') +
      field('Peak ends', '<select data-k="peak_end">' + hourOpts(o + 1, cl, pe, 'No peak') + '</select>') + '</div>' +
      '<div class="ks-adm-act"><button class="ks-btn" type="submit">' + (isNew ? 'Add court' : 'Save court') + '</button>' +
      (isNew ? '<button class="ks-btn ghost" type="button" data-cancel>Cancel</button>' : '<button class="ks-btn ghost" type="button" data-del>Delete court</button>') + '</div></form>';
  }

  function render() {
    var list = (arena.courts || []).map(function (c) { return card(c); });
    if (adding) { list.push(card(null)); }
    $('#courts').innerHTML = list.join('');
    $('#addBtn').hidden = adding;
  }
  function load() {
    return KS.api('owner.php?action=arena&arena=' + encodeURIComponent(aid)).then(function (r) { arena = r.arena; sports = r.sports || []; render(); });
  }
  function msg(f, t) { var m = f.querySelector('[data-msg]'); m.textContent = t || ''; m.hidden = !t; }

  function body(f) {
    var b = { arena_id: aid };
    f.querySelectorAll('[data-k]').forEach(function (el) {
      var v = el.value.trim();
      b[el.dataset.k] = el.dataset.k === 'name' ? v : (v === '' ? null : Number(v));
    });
    if (f.dataset.id) { b.court_id = Number(f.dataset.id); }
    return b;
  }
  function run(f, p, done) {
    if (busy) { return; }
    busy = true; msg(f, '');
    f.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
    p.then(function () { KS.toast(done); return load(); })
      .catch(function (e) { msg(f, e.message); f.querySelectorAll('button').forEach(function (b) { b.disabled = false; }); })
      .then(function () { busy = false; });
  }

  $('#courts').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = ev.target;
    var wasNew = !f.dataset.id, b = body(f);
    if (b.sport_id === null) { msg(f, 'Pick a sport'); return; }
    var set = [b.peak_price, b.peak_start, b.peak_end].filter(function (v) { return v !== null; }).length;
    if (set > 0 && set < 3) { msg(f, 'Fill the peak price, start and end, or leave all three empty'); return; }
    run(f, KS.api('owner.php?action=save_court', { method: 'POST', body: b }).then(function () { adding = false; }), wasNew ? 'Court added' : 'Court saved');
  });
  $('#courts').addEventListener('click', function (ev) {
    var t = ev.target.closest('button'), f = ev.target.closest('form');
    if (!t || !f) { return; }
    if (t.hasAttribute('data-cancel')) { adding = false; render(); $('#addBtn').focus(); }
    if (t.hasAttribute('data-del')) {
      var name = f.querySelector('[data-k=name]').defaultValue;
      if (!confirm('Delete ' + name + '? Players will no longer see it.')) { return; }
      run(f, KS.api('owner.php?action=delete_court', { method: 'POST', body: { court_id: Number(f.dataset.id) } }), 'Court deleted');
    }
  });
  $('#courts').addEventListener('change', function (ev) {
    var t = ev.target, f = t.closest('form');
    if (!f || t.dataset.k !== 'sport_id' || f.dataset.id) { return; }
    f.querySelector('[data-k=name]').placeholder = 'Leave blank for ' + unitName(sportById(t.value) || sports[0]) + ' N';
  });
  $('#addBtn').addEventListener('click', function () {
    adding = true; render();
    var n = document.querySelector('.ks-ow-court:last-child [data-k=name]');
    if (n) { n.focus(); }
  });

  $('#addBtn').hidden = true;
  KS.owner.ready().then(function (ctx) {
    if (!ctx.arena) { return; }
    aid = ctx.arena.id;
    return load();
  }).catch(function (e) { $('#courts').innerHTML = '<p class="ks-note">' + esc(e.message) + '</p>'; });
})();
