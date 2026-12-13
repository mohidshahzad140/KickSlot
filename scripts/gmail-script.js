// KickSlot mail sender. Runs inside your Google account (script.google.com), not on our server.
// The site posts an email here with a secret, and Gmail sends it. Setup steps: docs/gmail-setup.md
var SECRET = 'PASTE_SECRET_HERE';

function doPost(e) {
  try {
    var m = JSON.parse(e.postData.contents);
    if (m.secret !== SECRET) { return reply({ ok: false, error: 'Wrong secret' }); }

    // If the site did not hear our answer it tries again. Remember each email for 30 minutes so nobody gets it twice.
    var hash = Utilities.computeDigest(Utilities.DigestAlgorithm.SHA_256, m.to + '\n' + m.subject + '\n' + m.body, Utilities.Charset.UTF_8);
    var key = Utilities.base64Encode(hash);
    var cache = CacheService.getScriptCache();
    if (cache.get(key)) { return reply({ ok: true }); }

    if (MailApp.getRemainingDailyQuota() < 1) { return reply({ ok: false, error: 'Daily Gmail limit reached' }); }
    MailApp.sendEmail({ to: m.to, subject: m.subject, body: m.body, name: m.name });
    cache.put(key, '1', 1800);
    return reply({ ok: true });
  } catch (err) {
    return reply({ ok: false, error: String(err) });
  }
}

function reply(o) {
  return ContentService.createTextOutput(JSON.stringify(o)).setMimeType(ContentService.MimeType.JSON);
}
