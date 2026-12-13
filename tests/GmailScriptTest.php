<?php
/** Runs $fn and returns the RuntimeException message, or '' when nothing was thrown. */
function gmailError(callable $fn): string {
    try {
        $fn();
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
    return '';
}

function test_gmail_script_driver_and_payload() {
    $m = Mail::fromConfig(['mail' => ['driver' => 'gmail_script', 'secret' => 's3', 'from_name' => 'KickSlot']]);
    assertTrue($m instanceof GmailScriptMailer);
    assertEq(
        ['secret' => 's3', 'name' => 'KickSlot', 'to' => 'a@b.com', 'subject' => 'Hi', 'body' => "👋 Body"],
        $m->payload('a@b.com', 'Hi', "👋 Body")
    );
}

function test_gmail_script_accepts_only_its_own_web_address() {
    assertTrue(GmailScriptMailer::isScriptUrl('https://script.google.com/macros/s/AKfy-cb_1/exec'));
    assertTrue(!GmailScriptMailer::isScriptUrl('https://script.google.com/macros/s/AKfy-cb_1/dev'));
    assertTrue(!GmailScriptMailer::isScriptUrl('http://script.google.com/macros/s/AKfy-cb_1/exec'));
    assertTrue(!GmailScriptMailer::isScriptUrl('https://evil.com/macros/s/AKfy-cb_1/exec'));
    assertTrue(!GmailScriptMailer::isScriptUrl("https://script.google.com/macros/s/A/exec\n"));
    assertTrue(!GmailScriptMailer::isScriptUrl(''));
}

function test_gmail_script_refuses_to_send_the_secret_to_a_bad_address() {
    $m = new GmailScriptMailer(['url' => 'https://evil.com/exec', 'secret' => 's3']);
    assertTrue(str_contains(gmailError(fn() => $m->send('a@b.com', 'Hi', 'B')), 'web app address'));
}

function test_gmail_script_counts_as_sent_only_when_google_says_ok() {
    assertEq('', gmailError(fn() => GmailScriptMailer::check(['status' => 200, 'body' => ['ok' => true]])));
    assertEq('Gmail script: Wrong secret', gmailError(fn() => GmailScriptMailer::check(['status' => 200, 'body' => ['ok' => false, 'error' => 'Wrong secret']])));
    // A Google login or error page is HTML with status 200, so the body is empty.
    assertTrue(str_contains(gmailError(fn() => GmailScriptMailer::check(['status' => 200, 'body' => []])), 'Anyone'));
    assertTrue(str_contains(gmailError(fn() => GmailScriptMailer::check(['status' => 404, 'body' => []])), '404'));
}
