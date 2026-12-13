<?php
return [
    'db' => [
        'host' => '127.0.0.1',
        'name' => 'kickslot',
        'test_name' => 'kickslot_test',
        'user' => 'root',
        'pass' => '',
    ],
    'app_url' => 'http://localhost/kickslot',
    // driver 'log' appends to data/mail.log, 'smtp' sends through PHPMailer (Gmail app password in pass)
    'mail' => ['driver' => 'log', 'host' => 'smtp.gmail.com', 'port' => 587, 'user' => '', 'pass' => '', 'from_name' => 'KickSlot'],
    'mock_secret' => 'change-me-long-random-string',
    // Live site email (free hosts block SMTP). Best: your own Gmail, set up with docs/gmail-setup.md. Otherwise Brevo > SMTP & API > API Keys; 'from' must be a sender you verified there.
    'mail_live' => ['driver' => 'brevo', 'key' => '', 'from' => '', 'from_name' => 'KickSlot'],
    // "Continue with ..." buttons. A button shows only when both its id and secret are filled in.
    'oauth' => [
        'google' => ['id' => '', 'secret' => ''],
        'domailit' => ['id' => '', 'secret' => ''],
    ],
    // WhatsApp booking messages (Meta Cloud API). Off until token and phone_id are filled in. Steps: docs/whatsapp-setup.md
    'whatsapp' => ['token' => '', 'phone_id' => '', 'account_id' => ''],
];
