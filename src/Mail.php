<?php
class Mail {
    /** Adds an email to the outbox; scripts/tick.php sends it. Strips CR/LF from the subject. */
    public static function queue(PDO $pdo, string $to, string $subject, string $body, string $kind, ?int $refId = null): void {
        if (preg_match('/[\r\n]/', $to)) {
            throw new InvalidArgumentException('Email address must not contain line breaks');
        }
        $pdo->prepare('INSERT INTO email_outbox (to_email, subject, body, kind, ref_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([$to, preg_replace('/[\r\n]+/', ' ', $subject), $body, $kind, $refId]);
    }

    /** Seed and demo addresses (.test, .example, example.com/org/net) are never really mailed. */
    public static function isTestAddress(string $email): bool {
        $domain = rtrim(strtolower(trim(substr(strrchr($email, '@') ?: '@', 1))), '.');
        return (bool)preg_match('/(^|\.)(test|example|invalid|localhost)$|(^|\.)example\.(com|org|net)$/D', $domain);
    }

    public static function fromConfig(array $cfg): Mailer {
        $m = $cfg['mail'] ?? [];
        return match ($m['driver'] ?? 'log') {
            'smtp' => new SmtpMailer($m),
            'brevo' => new BrevoMailer($m),
            'gmail_script' => new GmailScriptMailer($m),
            default => new LogMailer(),
        };
    }
}
