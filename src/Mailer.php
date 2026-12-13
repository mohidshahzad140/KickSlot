<?php
interface Mailer {
    /** Sends one plain-text email. Throws RuntimeException on failure. */
    public function send(string $to, string $subject, string $body): void;
}
