(function () {
  var KSx = window.KS = window.KS || {};
  var base = 'https://unpkg.com/leaflet@1.9.4/dist/';
  var CSS_SRI = 'sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=';
  var JS_SRI = 'sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=';
  var CENTER = [31.4180, 73.0790];
  var p = null;

  /** Loads Leaflet (css + js, SRI-pinned) once. Resolves L, or null on error or after 8s. */
  function loadLeaflet() {
    if (KSx.prefs && !KSx.prefs.maps) { return Promise.resolve(null); } // turned off in cookie settings
    if (p) { return p; }
    p = new Promise(function (resolve) {
      if (window.L && window.L.map) { resolve(window.L); return; }
      var done = false, t;
      function fin(v) { if (!done) { done = true; clearTimeout(t); resolve(v); } }
      t = setTimeout(function () { fin(null); }, 8000);
      var css = document.createElement('link');
      css.rel = 'stylesheet'; css.href = base + 'leaflet.css'; css.integrity = CSS_SRI; css.crossOrigin = '';
      css.onerror = function () { fin(null); };
      document.head.appendChild(css);
      var s = document.createElement('script');
      s.src = base + 'leaflet.js'; s.integrity = JS_SRI; s.crossOrigin = ''; s.async = true;
      s.onload = function () { fin(window.L && window.L.map ? window.L : null); };
      s.onerror = function () { fin(null); };
      document.head.appendChild(s);
    });
    return p;
  }

  function reduced() {
    return document.documentElement.getAttribute('data-motion') === 'off';
  }

  /** Map options honouring prefers-reduced-motion; extra overrides merged in. */
  function mapOptions(extra) {
    var o = { center: CENTER, zoom: 12, attributionControl: true };
    if (reduced()) { o.zoomAnimation = false; o.fadeAnimation = false; o.markerZoomAnimation = false; }
    for (var k in extra) { if (Object.prototype.hasOwnProperty.call(extra, k)) { o[k] = extra[k]; } }
    return o;
  }

  function tiles(map) {
    return window.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19,
      attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
    }).addTo(map);
  }

  function pinIcon(active) {
    var s = active ? 28 : 22;
    return window.L.divIcon({
      className: 'ks-pin' + (active ? ' on' : ''),
      html: '<span></span>', iconSize: [s, s], iconAnchor: [s / 2, s / 2]
    });
  }

  KSx.maps = { CENTER: CENTER, loadLeaflet: loadLeaflet, tiles: tiles, pinIcon: pinIcon, mapOptions: mapOptions };
})();
