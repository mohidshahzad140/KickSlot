/* Login page sound. Off on every visit: browsers block sound until someone presses something, and nobody likes a surprise.
   The file's address goes in data-src on #lgSound (login.html). While it is empty there is no button and nothing is downloaded.
   The file only downloads on the first press. The sound stops while the tab is hidden. */
(function () {
  var btn = document.getElementById('lgSound'), src = btn && btn.dataset.src;
  if (!src) { return; }
  var a = null, on = false;
  btn.hidden = false;

  function show(text) {
    btn.querySelector('span').textContent = text || (on ? 'Sound off' : 'Sound on');
  }
  function failed() { on = false; show('Sound not available'); btn.disabled = true; }
  function play() {
    a.play().catch(function (e) {
      if (e.name === 'AbortError') { return; } // switched off before it had started
      if (e.name === 'NotAllowedError') { on = false; show(); return; }
      failed();
    });
  }

  btn.onclick = function () {
    if (!a) { a = new Audio(src); a.loop = true; a.volume = 0.5; }
    on = !on;
    show();
    if (on) { play(); } else { a.pause(); }
  };
  document.addEventListener('visibilitychange', function () {
    if (!on) { return; }
    if (document.hidden) { a.pause(); } else { play(); }
  });
})();
