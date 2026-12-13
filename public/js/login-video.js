/* Login page background: one short, fast sports edit on a loop (media/login.mp4, silent). Decoration only (aria-hidden).
   It fades in when it can play, slows to half speed while someone types, and stops when the tab is hidden.
   Motion off, "reduce motion" or data saver: no video, the plain dark background stays.
   The cut itself is made in media-src/login/edit. */
(function () {
  var box = document.getElementById('lgFilm'), btn = document.getElementById('lgPause'), form = document.querySelector('.lg .ks-auth');
  if (!box) { return; }
  var still = (window.KS && KS.calm && KS.calm()) || matchMedia('(prefers-reduced-motion: reduce)').matches ||
    (navigator.connection && navigator.connection.saveData);
  if (still) { return; }

  var v = document.createElement('video'), paused = false;
  v.muted = v.loop = v.playsInline = true;
  v.setAttribute('muted', ''); v.setAttribute('playsinline', '');
  v.preload = 'auto'; v.tabIndex = -1;
  v.addEventListener('playing', function () { v.classList.add('on'); btn.hidden = false; }, { once: true });
  // Phones get their own tall cut: two whole clips with the sport's colour between them, so nothing is zoomed in.
  v.src = matchMedia('(max-width:700px) and (orientation:portrait)').matches ? 'media/login-phone.mp4' : 'media/login.mp4';
  box.appendChild(v);

  function play() { var p = v.play(); if (p) { p.catch(function () {}); } }
  play();

  btn.onclick = function () {
    paused = !paused;
    if (paused) { v.pause(); } else { play(); }
    btn.setAttribute('aria-pressed', paused ? 'true' : 'false');
    btn.querySelector('span').textContent = paused ? 'Play video' : 'Pause video';
  };
  function speed() { v.playbackRate = form && form.querySelector('input:focus') ? 0.5 : 1; }
  if (form) { form.addEventListener('focusin', speed); form.addEventListener('focusout', function () { setTimeout(speed, 0); }); }
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { v.pause(); } else if (!paused) { play(); }
  });
})();
