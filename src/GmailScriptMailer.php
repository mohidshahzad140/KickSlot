<?php
/**
 * Sends mail from the owner's own Gmail through a small Google Apps Script (scripts/gmail-script.js).
 * The free host blocks SMTP but allows https. Google sends the email itself, so it matches the gmail.com sender.
 */
class GmailScriptMailer implements Mailer {
    public function __construct(private array $cfg) {}

    /** The secret only ever goes to a published Apps Script address. */
    public static function isScriptUrl(string $url): bool {
        return (bool)preg_match('~^https://script\.google\.com/macros/s/[\w-]+/exec$~D', $url);
    }

    /** @return array<string,string> */
    public function payload(string $to, string $subject, string $body): array {
        return [
            'secret' => (string)($this->cfg['secret'] ?? ''),
            'name' => (string)($this->cfg['from_name'] ?? 'KickSlot'),
            'to' => $to,
            'subject' => $subject,
            'body' => $body,
        ];
    }

    /** Throws unless the script itself said ok. Google's own error pages also come back with status 200. */
    public static function check(array $r): void {
        if (($r['body']['ok'] ?? false) === true) {
            return;
        }
        throw new RuntimeException('Gmail script: ' . (string)($r['body']['error']
            ?? 'no answer from the script (status ' . $r['status'] . '). Check that it is deployed with access set to Anyone'));
    }

    public function send(string $to, string $subject, string $body): void {
        $url = (string)($this->cfg['url'] ?? '');
        if (!self::isScriptUrl($url)) {
            throw new RuntimeException('Gmail script: the web app address is missing or wrong');
        }
        self::check(Http::send($url, [], null, $this->payload($to, $subject, $body), true));
    }
}
