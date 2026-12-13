<?php
/**
 * Sends the booking details on WhatsApp through Meta's official Cloud API.
 * It stays off until config 'whatsapp' has a token and a phone_id, and it only messages players who ticked the box.
 * A WhatsApp problem must never stop a booking, so queueBooking() and prefs() log errors instead of throwing.
 */
class WhatsApp {
    private const API = 'https://graph.facebook.com/v27.0/';
    public const TEMPLATE = 'booking_details';
    public const LANG = 'en';
    /** @var array<string,string>|null null = read config.php on first use (tests set it directly) */
    public static ?array $cfg = null;

    private static function cfg(string $key): string {
        self::$cfg ??= (require __DIR__ . '/../config/config.php')['whatsapp'] ?? [];
        return trim((string)(self::$cfg[$key] ?? ''));
    }

    public static function on(): bool {
        return self::cfg('token') !== '' && self::cfg('phone_id') !== '';
    }

    /** 03001234567 becomes +923001234567. Null when it is not a Pakistani mobile. */
    public static function number(?string $phone): ?string {
        return preg_match('/^03\d{9}$/D', (string)$phone) ? '+92' . substr((string)$phone, 1) : null;
    }

    /** What the booking panel needs: the number we would message and whether the player agreed last time. Null hides the box. */
    public static function prefs(PDO $pdo, int $userId): ?array {
        if (!self::on()) {
            return null;
        }
        try {
            $u = self::player($pdo, $userId);
            return $u && self::number($u['phone']) ? ['phone' => $u['phone'], 'on' => (int)$u['whatsapp_ok'] === 1] : null;
        } catch (PDOException $e) {
            error_log('KickSlot WhatsApp: ' . $e->getMessage());
            return null;
        }
    }

    /** Saves the player's yes or no. Meta only allows messages to people who said yes. */
    public static function setOk(PDO $pdo, int $userId, bool $ok): void {
        if (!self::on()) {
            return;
        }
        try {
            $pdo->prepare('UPDATE users SET whatsapp_ok = ? WHERE id = ?')->execute([$ok ? 1 : 0, $userId]);
        } catch (PDOException $e) {
            error_log('KickSlot WhatsApp: ' . $e->getMessage());
        }
    }

    /** Puts the booking details in the queue. $b is the row BookingMessage::values() uses. */
    public static function queueBooking(PDO $pdo, array $b): void {
        if (!self::on()) {
            return;
        }
        try {
            $u = self::player($pdo, (int)$b['player_id']);
            $to = self::number($u['phone'] ?? null);
            // Demo accounts have made-up numbers that may belong to a real person, so they are never messaged.
            if (!$u || $to === null || (int)$u['whatsapp_ok'] !== 1 || Mail::isTestAddress($u['email'])) {
                return;
            }
            $pdo->prepare('INSERT INTO whatsapp_outbox (booking_id, to_phone, params) VALUES (?, ?, ?)')
                ->execute([(int)$b['id'], $to, json_encode(self::params(BookingMessage::values($b)), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        } catch (Throwable $e) {
            error_log('KickSlot WhatsApp: ' . $e->getMessage());
        }
    }

    private static function player(PDO $pdo, int $id): ?array {
        $st = $pdo->prepare('SELECT email, phone, whatsapp_ok FROM users WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Meta refuses empty values, so a venue with no location gets words instead. Long names are cut to keep the message short. */
    private static function params(array $values): array {
        return array_map(fn($v) => $v === '' ? 'Not added yet' : mb_substr($v, 0, 200), $values);
    }

    /** The JSON Meta expects for one message. */
    public static function payload(string $to, array $params): array {
        $list = [];
        foreach ($params as $name => $text) {
            $list[] = ['type' => 'text', 'parameter_name' => $name, 'text' => $text];
        }
        return [
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'template',
            'template' => ['name' => self::TEMPLATE, 'language' => ['code' => self::LANG], 'components' => [['type' => 'body', 'parameters' => $list]]],
        ];
    }

    /** Sends one message and returns Meta's message id. Throws with Meta's reason when it is refused. */
    public static function send(string $to, array $params): string {
        $body = self::call(self::cfg('phone_id') . '/messages', self::payload($to, $params));
        return (string)($body['messages'][0]['id'] ?? '');
    }

    /** The JSON that asks Meta to approve our message text. */
    public static function templatePayload(array $example): array {
        $named = [];
        foreach (self::params($example) as $name => $text) {
            $named[] = ['param_name' => $name, 'example' => $text];
        }
        return [
            'name' => self::TEMPLATE, 'language' => self::LANG, 'category' => 'UTILITY', 'parameter_format' => 'named',
            'components' => [['type' => 'BODY', 'text' => str_replace("\r", '', BookingMessage::TEMPLATE), 'example' => ['body_text_named_params' => $named]]],
        ];
    }

    public static function createTemplate(array $example): array {
        return self::call(self::cfg('account_id') . '/message_templates', self::templatePayload($example));
    }

    public static function templateStatus(): array {
        return self::call(self::cfg('account_id') . '/message_templates?name=' . self::TEMPLATE . '&fields=name,status,category,rejected_reason', null);
    }

    private static function call(string $path, ?array $json): array {
        $r = Http::send(self::API . $path, ['Authorization' => 'Bearer ' . self::cfg('token')], null, $json);
        if ($r['status'] < 200 || $r['status'] >= 300) {
            $e = $r['body']['error'] ?? [];
            $why = $e['error_data']['details'] ?? $e['error_user_msg'] ?? $e['message'] ?? 'no details';
            throw new RuntimeException('WhatsApp ' . $r['status'] . ' (' . ($e['code'] ?? '?') . '): ' . $why);
        }
        return $r['body'];
    }

    /**
     * Sends waiting messages. Up to 5 tries each, spaced out like the emails.
     * @param callable|null $send fn(string $to, array $params): string, replaced in tests
     * @return array{sent:int, failed:int}
     */
    public static function sendOutbox(PDO $pdo, DateTimeImmutable $now, int $limit = 5, ?callable $send = null): array {
        $out = ['sent' => 0, 'failed' => 0];
        if (!self::on()) {
            return $out;
        }
        $send ??= [self::class, 'send'];
        $ts = $now->format('Y-m-d H:i:s');
        $rows = $pdo->query('SELECT id, to_phone, params FROM whatsapp_outbox WHERE sent_at IS NULL AND attempts < 5
            AND (attempts = 0 OR created_at < ' . $pdo->quote($ts) . ' - INTERVAL attempts * (attempts + 1) MINUTE)
            ORDER BY id LIMIT ' . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $pdo->prepare('UPDATE whatsapp_outbox SET attempts = attempts + 1 WHERE id = ?')->execute([$r['id']]);
            try {
                $id = $send($r['to_phone'], json_decode($r['params'], true));
                $pdo->prepare('UPDATE whatsapp_outbox SET sent_at = ?, wa_id = ?, last_error = NULL WHERE id = ?')->execute([$ts, mb_substr($id, 0, 190), $r['id']]);
                $out['sent']++;
            } catch (Throwable $e) {
                $pdo->prepare('UPDATE whatsapp_outbox SET last_error = ? WHERE id = ?')->execute([mb_substr($e->getMessage(), 0, 500), $r['id']]);
                $out['failed']++;
            }
        }
        return $out;
    }
}
