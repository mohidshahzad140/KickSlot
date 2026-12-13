<?php
class Notify {
    public const LIST_LIMIT = 20;

    public static function add(PDO $pdo, int $userId, string $body, string $kind, ?string $link = null): void {
        $pdo->prepare('INSERT INTO notifications (user_id, body, kind, link) VALUES (?, ?, ?, ?)')
            ->execute([$userId, mb_substr($body, 0, 500), $kind, $link]);
    }

    /** @return array{items: list<array{id:int,body:string,kind:string,link:?string,read:bool,created_at:string}>, unread:int} */
    public static function list(PDO $pdo, int $userId): array {
        $st = $pdo->prepare('SELECT id, body, kind, link, read_at, created_at FROM notifications
            WHERE user_id = ? ORDER BY id DESC LIMIT ' . self::LIST_LIMIT);
        $st->execute([$userId]);
        $items = array_map(fn($r) => [
            'id' => (int)$r['id'], 'body' => $r['body'], 'kind' => $r['kind'], 'link' => $r['link'],
            'read' => $r['read_at'] !== null, 'created_at' => $r['created_at'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));
        $st = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL');
        $st->execute([$userId]);
        return ['items' => $items, 'unread' => (int)$st->fetchColumn()];
    }

    public static function readAll(PDO $pdo, int $userId): void {
        $pdo->prepare('UPDATE notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL')->execute([$userId]);
    }

    /**
     * Writes the emails and notifications for a booking event. Call it inside the transaction that changed the state.
     * $extra: refund_rs (int), refund_status ('success'|'failed'), day_word ('today'|'tomorrow', reminders).
     */
    public static function bookingEvent(PDO $pdo, int $bookingId, string $event, array $extra = []): void {
        $st = $pdo->prepare("SELECT b.*, u.email AS player_email, u.name AS player_name, CONCAT(s.name, ', ', c.name) AS court_name,
                s.name AS sport_name, c.name AS court_only, c.arena_id, a.name AS arena_name, a.owner_id, a.address, a.map_url, a.lat, a.lng, ar.name AS area_name
            FROM bookings b JOIN users u ON u.id = b.player_id JOIN courts c ON c.id = b.court_id JOIN sports s ON s.id = c.sport_id
                JOIN arenas a ON a.id = c.arena_id JOIN areas ar ON ar.id = a.area_id
            WHERE b.id = ?");
        $st->execute([$bookingId]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) {
            throw new LogicException("No booking $bookingId");
        }
        $hours = array_map('intval', explode(',', (string)$b['hours']));
        $when = $b['slot_date'] . ', ' . implode(', ', array_map([Slots::class, 'hourLabel'], $hours));
        $what = "{$b['arena_name']}, {$b['court_name']}";
        $money = fn(int $n) => 'Rs ' . number_format($n);
        $refund = (int)($extra['refund_rs'] ?? 0);
        $refundLine = '';
        if ($refund > 0) {
            $refundLine = ($extra['refund_status'] ?? 'success') === 'failed'
                ? $money($refund) . ' will be refunded to you soon.'
                : $money($refund) . ' refunded.';
        }
        $player = (int)$b['player_id'];
        $email = $b['player_email'];
        $bookingsLink = 'bookings.html';

        switch ($event) {
            case 'booking_confirmed':
                Mail::queue($pdo, $email, "Booking confirmed: {$b['arena_name']}, " . date('D j M', strtotime($b['slot_date'])),
                    BookingMessage::text($b), $event, $bookingId);
                WhatsApp::queueBooking($pdo, $b);
                self::add($pdo, $player, "Booking confirmed: $what, $when", $event, $bookingsLink);
                self::add($pdo, (int)$b['owner_id'], "New booking: $what, $when", $event, self::scheduleLink($b));
                break;
            case 'cancelled_by_player':
                $body = "Your booking at $what on $when was cancelled.\n" . ($refundLine !== '' ? "$refundLine\n" : "No refund applies.\n");
                Mail::queue($pdo, $email, 'Booking cancelled', $body, $event, $bookingId);
                self::add($pdo, (int)$b['owner_id'], "Booking cancelled by player: $what, $when", $event, self::scheduleLink($b));
                break;
            case 'cancelled_by_owner':
                $line = $refundLine !== '' ? " $refundLine" : '';
                Mail::queue($pdo, $email, 'Booking cancelled by the arena',
                    "The arena cancelled your booking at $what on $when.$line\n", $event, $bookingId);
                self::add($pdo, $player, "Booking at $what on $when was cancelled by the arena.$line", $event, $bookingsLink);
                break;
            case 'no_show':
                Mail::queue($pdo, $email, 'Marked as no-show',
                    "The arena marked your booking at $what on $when as a no-show. Repeated no-shows turn off pay-at-ground.\n", $event, $bookingId);
                self::add($pdo, $player, "You were marked as a no-show for $what on $when.", $event, $bookingsLink);
                break;
            case 'reminder':
                $label = Slots::hourLabel($hours[0]);
                $day = (string)($extra['day_word'] ?? 'today');
                Mail::queue($pdo, $email, 'Your game starts soon',
                    "Your game at {$b['arena_name']} starts at $label $day.\nCourt: {$b['court_name']}\n", $event, $bookingId);
                self::add($pdo, $player, "Your game at {$b['arena_name']} starts at $label $day", $event, $bookingsLink);
                break;
            default:
                throw new InvalidArgumentException("Unknown booking event $event");
        }
    }

    private static function scheduleLink(array $b): string {
        return 'owner-schedule.html?arena=' . (int)$b['arena_id'] . '&court=' . (int)$b['court_id'] . '&date=' . $b['slot_date'];
    }
}
