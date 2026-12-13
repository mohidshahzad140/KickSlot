<?php
/** Writes mail to data/mail.log instead of sending it. For dev and tests. */
class LogMailer implements Mailer {
    public function __construct(private ?string $file = null) {
        $this->file ??= __DIR__ . '/../data/mail.log';
    }

    public function send(string $to, string $subject, string $body): void {
        $entry = '[' . date('Y-m-d H:i:s') . "] To: $to\nSubject: $subject\n$body\n----\n";
        if (@file_put_contents($this->file, $entry, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Cannot write ' . $this->file);
        }
    }
}
