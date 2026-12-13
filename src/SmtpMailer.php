<?php
use PHPMailer\PHPMailer\PHPMailer;

class SmtpMailer implements Mailer {
    public function __construct(private array $cfg) {
        $dir = __DIR__ . '/../lib/PHPMailer';
        if (!is_file("$dir/PHPMailer.php")) {
            throw new RuntimeException('PHPMailer is not installed in lib/PHPMailer');
        }
        require_once "$dir/Exception.php";
        require_once "$dir/PHPMailer.php";
        require_once "$dir/SMTP.php";
    }

    public function send(string $to, string $subject, string $body): void {
        $m = new PHPMailer(true);
        try {
            $m->isSMTP();
            $m->Host = (string)($this->cfg['host'] ?? 'smtp.gmail.com');
            $m->Port = (int)($this->cfg['port'] ?? 587);
            $m->SMTPAuth = true;
            $m->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $m->Username = (string)($this->cfg['user'] ?? '');
            $m->Password = (string)($this->cfg['pass'] ?? '');
            $m->Timeout = 15;
            $m->CharSet = 'UTF-8';
            $m->setFrom($m->Username, (string)($this->cfg['from_name'] ?? 'KickSlot'));
            $m->addAddress($to);
            $m->isHTML(false);
            $m->Subject = $subject;
            $m->Body = $body;
            $m->send();
        } catch (\Throwable $e) {
            throw new RuntimeException($e->getMessage(), 0, $e);
        }
    }
}
