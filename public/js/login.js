(function () {
  var api = KS.api, $ = function (s) { return document.querySelector(s); };

  /** Only same-folder page names (e.g. arena.html?id=1); anything else falls back to the home page. */
  function safeNext() {
    var n = new URLSearchParams(location.search).get('next') || '';
    return /^[a-z-]+\.html(\?[A-Za-z0-9=&%._-]*)?$/.test(n) && !/^login\.html/.test(n) ? n : '';
  }

  function show(which) {
    var login = which === 'login';
    $('#fLogin').hidden = !login;
    $('#fSign').hidden = login;
    $('#fDone').hidden = true;
    $('#lgTitle').textContent = login ? 'Log in' : 'Create your account';
    $('#lgSub').textContent = 'Book courts in Faisalabad by the hour';
    $('#tLogin').setAttribute('aria-selected', login ? 'true' : 'false');
    $('#tSign').setAttribute('aria-selected', login ? 'false' : 'true');
    document.title = (login ? 'Log in' : 'Sign up') + ' - KickSlot';
  }

  /** The two sign-up passwords must match. While typing, stay quiet until the second one is filled in. */
  function checkMatch(force) {
    var a = $('#sPass').value, box = $('#sPass2'), b = box.value;
    var bad = a !== b && (force || b !== '');
    $('#sPass2Err').textContent = bad ? (b ? 'Passwords don’t match.' : 'Type your password again.') : '';
    if (bad) { box.setAttribute('aria-invalid', 'true'); } else { box.removeAttribute('aria-invalid'); }
    return !bad;
  }

  document.querySelectorAll('.ks-eye').forEach(function (btn) {
    btn.onclick = function () {
      var input = btn.parentNode.querySelector('input'), on = input.type === 'password';
      input.type = on ? 'text' : 'password';
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    };
  });
  $('#sPass2').addEventListener('blur', function () { checkMatch(false); });
  ['#sPass', '#sPass2'].forEach(function (s) {
    $(s).addEventListener('input', function () { if ($('#sPass2').hasAttribute('aria-invalid')) { checkMatch(false); } });
  });

  /** Short left-right shake on something that needs another try. */
  function shake(el) {
    el.classList.remove('is-shaking');
    void el.offsetWidth; // restart it when it is already running
    el.classList.add('is-shaking');
    setTimeout(function () { el.classList.remove('is-shaking'); }, 300);
  }

  function submit(form, action) {
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var err = form.querySelector('[role=alert]'), btn = form.querySelector('button[type=submit]');
      err.textContent = '';
      if (action === 'register' && !checkMatch(true)) { $('#sPass2').focus(); shake($('#sPass2').parentNode); return; }
      var body = {};
      new FormData(form).forEach(function (v, k) { body[k] = v; });
      delete body.confirm;
      btn.disabled = true;
      api('auth.php?action=' + action, { method: 'POST', body: body }).then(function (r) {
        KS.setSession(r);
        if (r.user.role === 'owner') { location.href = 'owner.html'; return; }
        location.href = safeNext() || 'index.html';
      }).catch(function (e) { err.textContent = e.message; btn.disabled = false; shake(form); });
    });
  }

  /* ---------- Continue with Google / DoMailit ---------- */
  var SIGNIN_MSG = {
    cancelled: 'Sign-in was cancelled. You can use your email instead.',
    bad_state: 'That sign-in took too long. Try again.',
    no_email: 'That account has no verified email. Use another one.',
    banned: 'This account is banned.',
    off: 'That sign-in option isn’t set up yet. Use your email instead.',
    failed: 'We couldn’t reach that service. Try again, or use your email.'
  };
  function signinSetup() {
    var result = new URLSearchParams(location.search).get('signin') || '';
    if (SIGNIN_MSG[result]) { $('#fLogin [role=alert]').textContent = SIGNIN_MSG[result]; }
    api('auth.php?action=signin').then(function (r) {
      var next = safeNext();
      document.querySelectorAll('.lg-prov').forEach(function (a) {
        a.hidden = r.providers.indexOf(a.dataset.provider) < 0;
        if (next) { a.href += '?next=' + encodeURIComponent(next); }
      });
      $('#lgWith').hidden = !r.providers.length;
      var p = r.pending;
      if (p && result === 'new') {
        $('#lgTitle').textContent = 'One last step';
        $('#lgSub').textContent = 'Signed in with ' + p.provider + ' as ' + p.email;
        ['#fLogin', '#fSign', '#lgWith', '.ks-tabs'].forEach(function (s) { $(s).hidden = true; });
        $('#fDone').hidden = false;
      } else if (p && result === 'link') {
        show('login');
        $('#lgSub').textContent = p.email + ' already has a KickSlot account. Log in with your password once to connect ' + p.provider + '.';
        $('#fLogin [name=email]').value = p.email;
        $('#lgWith').hidden = true;
      }
    }).catch(function () {});
  }
  $('#lgBack').onclick = function () { location.href = 'login.html'; };
  signinSetup();

  KS.me().then(function (d) {
    if (!d.user) { return; }
    if (location.hash === "#owner" && d.user.role !== "owner") {
      var note = $("#ownerNote");
      note.textContent = "You’re logged in as a " + d.user.role + ". Log out to create an owner account.";
      note.hidden = false;
      return;
    }
    location.replace(d.user.role === "owner" ? "owner.html" : safeNext() || "index.html");
  }).catch(function () {});
  $('#tLogin').onclick = function () { show('login'); };
  $('#tSign').onclick = function () { show('sign'); };
  submit($('#fLogin'), 'login');
  submit($('#fSign'), 'register');
  submit($('#fDone'), 'finish');
  if (location.hash === "#signup" || location.hash === "#owner") {
    show("sign");
    if (location.hash === "#owner") {
      var ownerRole = document.querySelector("#fSign input[name=role][value=owner]");
      if (ownerRole) { ownerRole.checked = true; }
    }
  }
})();
