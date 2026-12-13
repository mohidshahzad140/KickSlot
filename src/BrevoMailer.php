<?php
/** Sends mail through Brevo's web API (https). Free hosts block SMTP, but normal https requests work. */
class BrevoMailer implements Mailer {
    public function __construct(private array $cfg) {}

    /** @return array<string,mixed> */
    public function payload(string $to, string $subject, string $body): array {
        return [
            'sender' => ['name' => (string)($this->cfg['from_name'] ?? 'KickSlot'), 'email' => (string)($this->cfg['from'] ?? '')],
            'to' => [['email' => $to]],
            'subject' => $subject,
            'textContent' => $body,
        ];
    }

    public function send(string $to, string $subject, string $body): void {
        $r = Http::send('https://api.brevo.com/v3/smtp/email', ['api-key' => (string)($this->cfg['key'] ?? '')], null, $this->payload($to, $subject, $body));
        if ($r['status'] < 200 || $r['status'] >= 300) {
            throw new RuntimeException('Brevo ' . $r['status'] . ': ' . (string)($r['body']['message'] ?? 'no details'));
        }
    }
}
