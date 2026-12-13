/* Top-down court diagrams per sport (v2 design). KS.court(slug) gives { bg, svg }.
   On v2 pages it also replaces KS.pitch / KS.pitchHue from pitch.js, so older page scripts draw the new diagrams. */
(function () {
  var COURT = {
    futsal: ['#16a34a', '<rect x="4" y="4" width="152" height="92" rx="2"/><line x1="80" y1="4" x2="80" y2="96"/><circle cx="80" cy="50" r="13"/><path d="M4 30h14a20 20 0 0 1 0 40H4M156 30h-14a20 20 0 0 0 0 40h14"/>'],
    padel: ['#2563eb', '<rect x="4" y="4" width="152" height="92" rx="2"/><line x1="80" y1="0" x2="80" y2="100" stroke-width="2.4"/><line x1="36" y1="4" x2="36" y2="96"/><line x1="124" y1="4" x2="124" y2="96"/><line x1="36" y1="50" x2="124" y2="50"/>'],
    cricket: ['#0f766e', '<rect x="4" y="4" width="152" height="92" rx="2"/><rect x="30" y="38" width="100" height="24" fill="rgba(255,255,255,.12)"/><line x1="42" y1="34" x2="42" y2="66"/><line x1="118" y1="34" x2="118" y2="66"/><path d="M36 46v8M124 46v8" stroke-width="2"/><path d="M4 4l20 20M156 4l-20 20M4 96l20-20M156 96l-20-20" stroke-dasharray="2 2"/>'],
    badminton: ['#7c3aed', '<rect x="4" y="4" width="152" height="92" rx="2"/><line x1="4" y1="14" x2="156" y2="14"/><line x1="4" y1="86" x2="156" y2="86"/><line x1="80" y1="0" x2="80" y2="100" stroke-width="2.4"/><line x1="58" y1="4" x2="58" y2="96"/><line x1="102" y1="4" x2="102" y2="96"/><line x1="14" y1="50" x2="58" y2="50"/><line x1="102" y1="50" x2="146" y2="50"/>'],
    'table-tennis': ['#1d4ed8', '<rect x="24" y="18" width="112" height="64" rx="2" fill="rgba(0,0,0,.12)"/><line x1="24" y1="50" x2="136" y2="50" stroke-width=".6"/><line x1="80" y1="12" x2="80" y2="88" stroke-width="2.4"/>'],
    snooker: ['#166534', '<rect x="10" y="14" width="140" height="72" rx="4" stroke-width="4" stroke="#5b3a1e"/><line x1="38" y1="16" x2="38" y2="84"/><path d="M38 38a12 12 0 0 0 0 24"/><g fill="#fff" stroke="none"><circle cx="12" cy="16" r="3" fill="#000"/><circle cx="148" cy="16" r="3" fill="#000"/><circle cx="12" cy="84" r="3" fill="#000"/><circle cx="148" cy="84" r="3" fill="#000"/><circle cx="80" cy="14" r="3" fill="#000"/><circle cx="80" cy="86" r="3" fill="#000"/><circle cx="104" cy="50" r="2.2" fill="#e11d48"/><circle cx="108" cy="47.5" r="2.2" fill="#e11d48"/><circle cx="108" cy="52.5" r="2.2" fill="#e11d48"/><circle cx="112" cy="45" r="2.2" fill="#e11d48"/><circle cx="112" cy="50" r="2.2" fill="#e11d48"/><circle cx="112" cy="55" r="2.2" fill="#e11d48"/><circle cx="30" cy="54" r="2.2"/><circle cx="128" cy="50" r="2.2" fill="#111"/></g>']
  };
  function court(slug) {
    var c = COURT[slug] || COURT.futsal;
    return { bg: c[0], svg: '<svg viewBox="0 0 160 100" fill="none" stroke="rgba(255,255,255,.9)" stroke-width="1.1" aria-hidden="true">' + c[1] + '</svg>' };
  }
  var KSx = window.KS = window.KS || {};
  KSx.court = court;
  if (document.body && document.body.classList.contains('v2')) {
    /* Same signature as pitch.js: (sport, { label, decorative }). */
    KSx.pitch = function (slug, o) {
      var c = court(slug), label = o && o.label && !o.decorative ? ' role="img" aria-label="' + KSx.esc(o.label) + '"' : ' aria-hidden="true"';
      return '<div class="ks-pitch v2c" style="background:' + c.bg + '"' + label + '>' + c.svg + '</div>';
    };
    KSx.pitchHue = function () { return 0; };
  }
})();
