(function () {
  var n = 0;
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  /** Stable green-to-lime hue for an arena id. */
  function pitchHue(id) { return 80 + ((Number(id) || 0) * 37) % 90; }

  /** Line art per sport, drawn on a 300x200 canvas. Strokes come from the wrapping <g>. */
  var ART = {
    futsal:
      '<rect x="14" y="14" width="272" height="172" rx="4"/><line x1="150" y1="14" x2="150" y2="186"/><circle cx="150" cy="100" r="26"/>' +
      '<rect x="14" y="62" width="34" height="76"/><rect x="252" y="62" width="34" height="76"/>' +
      '<path d="M48 80 A22 22 0 0 1 48 120"/><path d="M252 80 A22 22 0 0 0 252 120"/>' +
      '<rect x="8" y="84" width="6" height="32"/><rect x="286" y="84" width="6" height="32"/>',
    padel:
      '<rect x="40" y="20" width="220" height="160" rx="3"/><line x1="150" y1="14" x2="150" y2="186" stroke-dasharray="5 4"/>' +
      '<line x1="92" y1="20" x2="92" y2="180"/><line x1="208" y1="20" x2="208" y2="180"/><line x1="92" y1="100" x2="208" y2="100"/>' +
      '<rect x="32" y="14" width="236" height="172" rx="8" stroke-opacity=".45"/>',
    cricket:
      '<ellipse cx="150" cy="100" rx="130" ry="82"/><ellipse cx="150" cy="100" rx="86" ry="52" stroke-opacity=".45" stroke-dasharray="4 4"/>' +
      '<rect x="104" y="88" width="92" height="24"/><line x1="116" y1="88" x2="116" y2="112"/><line x1="184" y1="88" x2="184" y2="112"/>' +
      '<line x1="108" y1="95" x2="108" y2="105"/><line x1="192" y1="95" x2="192" y2="105"/>',
    badminton:
      '<rect x="40" y="20" width="220" height="160" rx="2"/><rect x="40" y="34" width="220" height="132" stroke-opacity=".7"/>' +
      '<line x1="150" y1="14" x2="150" y2="186" stroke-dasharray="5 4"/><line x1="112" y1="20" x2="112" y2="180"/><line x1="188" y1="20" x2="188" y2="180"/>' +
      '<line x1="40" y1="100" x2="112" y2="100"/><line x1="188" y1="100" x2="260" y2="100"/>',
    'table-tennis':
      '<rect x="46" y="42" width="208" height="116" rx="3"/><line x1="150" y1="34" x2="150" y2="166" stroke-dasharray="5 4"/>' +
      '<line x1="46" y1="100" x2="254" y2="100" stroke-opacity=".5"/><rect x="52" y="48" width="196" height="104" stroke-opacity=".4"/>' +
      '<path d="M60 176h16M224 176h16" stroke-opacity=".5"/>',
    snooker:
      '<rect x="24" y="30" width="252" height="140" rx="6"/><rect x="34" y="40" width="232" height="120" rx="2" stroke-opacity=".5"/>' +
      '<line x1="88" y1="40" x2="88" y2="160" stroke-opacity=".7"/><path d="M88 74 A26 26 0 0 0 88 126"/>' +
      '<circle cx="28" cy="34" r="6"/><circle cx="272" cy="34" r="6"/><circle cx="28" cy="166" r="6"/><circle cx="272" cy="166" r="6"/>' +
      '<circle cx="150" cy="32" r="5"/><circle cx="150" cy="168" r="5"/>',
    plain:
      '<rect x="14" y="14" width="272" height="172" rx="8"/><line x1="150" y1="14" x2="150" y2="186"/><circle cx="150" cy="100" r="22"/>'
  };

  /**
   * Top-down court as an inline SVG string, one drawing per sport slug (plain court for unknown slugs).
   * o: {hue (number, tint), label (text), decorative (bool)}. Sized by CSS (fills its box).
   */
  function pitch(slug, o) {
    o = o || {};
    var key = Object.prototype.hasOwnProperty.call(ART, slug) ? slug : 'plain';
    var h = Math.round(Number(o.hue)); if (isNaN(h)) { h = 100; }
    var g = 'kp' + (++n), label = o.label;
    var name = key === 'plain' ? 'Court' : key.replace('-', ' ');
    var s = '<svg class="ks-pitch" viewBox="0 0 300 200" preserveAspectRatio="xMidYMid slice" ' + (o.decorative ? 'aria-hidden="true"' : 'role="img" aria-label="' + esc(label ? 'Court graphic for ' + label : name + ' court graphic') + '"') + ' xmlns="http://www.w3.org/2000/svg">' +
      '<defs><linearGradient id="' + g + '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="hsl(' + h + ',58%,24%)"/><stop offset="1" stop-color="hsl(' + ((h + 28) % 360) + ',62%,9%)"/></linearGradient></defs>' +
      '<rect width="300" height="200" fill="url(#' + g + ')"/>' +
      '<g stroke="rgba(255,255,255,.38)" stroke-width="1.4" fill="none">' + ART[key] + '</g>';
    if (label) {
      s += '<text x="24" y="176" fill="rgba(255,255,255,.6)" font-family="JetBrains Mono,monospace" font-size="9" letter-spacing="1.8">' + esc(String(label).toUpperCase()) + '</text>';
    }
    return s + '</svg>';
  }
  function hourTag(h) { var x = h % 24; return (x % 12 || 12) + (x < 12 ? 'a' : 'p'); }

  /** Bar chart of bookings per hour. rows: [{hour, label, booked}]. opts.peak highlights the first busiest bar. */
  function bars(el, rows, opts) {
    var peak = !!(opts && opts.peak), max = 0, topDone = false;
    rows.forEach(function (b) { if (b.booked > max) { max = b.booked; } });
    var calc = rows.map(function (b) {
      var top = peak && max > 0 && b.booked === max && !topDone;
      if (top) { topDone = true; }
      return { top: top, h: max ? Math.max(2, Math.round(b.booked / max * 100)) : 0, title: b.label + ': ' + b.booked + ' booked', tag: hourTag(b.hour) };
    });
    if (el.dataset.ready && el.children.length === calc.length) {
      calc.forEach(function (c, i) { // live update: bars slide to their new heights
        var bar = el.children[i];
        bar.className = 'ks-bar' + (c.top ? ' top' : '');
        bar.title = c.title;
        bar.querySelector('i').style.setProperty('--h', c.h + '%');
      });
    } else {
      el.innerHTML = calc.map(function (c, i) {
        return '<div class="ks-bar' + (c.top ? ' top' : '') + '" title="' + esc(c.title) + '"><div class="trk"><i style="--h:' + c.h + '%;--d:' + (i * 30) + 'ms"></i></div><span class="ks-tag">' + esc(c.tag) + '</span></div>';
      }).join('');
      el.dataset.ready = '1';
    }
    if (window.KS.grow) { window.KS.grow(el); }
  }

  window.KS = window.KS || {};
  window.KS.bars = bars;
  window.KS.pitch = pitch;
  window.KS.pitchHue = pitchHue;
})();
