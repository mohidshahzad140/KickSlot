<?php
class Tick {
    public static function acquire(PDO $pdo): bool {
        return (int)$pdo->query("SELECT GET_LOCK(CONCAT('ks_tick_', DATABASE()), 0)")->fetchColumn() === 1;
    }

    public static function release(PDO $pdo): void {
        $pdo->query("SELECT RELEASE_LOCK(CONCAT('ks_tick_', DATABASE()))")->closeCursor();
    }

    /** Reminds players of confirmed games that start within the next 2 hours. Returns how many reminders were created. */
    public static function reminders(PDO $pdo, DateTimeImmutable $now): int {
        // Operating-day dates: hours 24-29 sit on the previous date, so look a day either side of (now - 6h).
        $base = $now->modify('-6 hours')->setTime(0, 0);
        $st = $pdo->prepare("SELECT id, slot_date, hours, created_at FROM bookings
            WHERE status = 'confirmed' AND reminded_at IS NULL AND slot_date BETWEEN ? AND ? ORDER BY id");
        $st->execute([$base->modify('-1 day')->format('Y-m-d'), $base->modify('+1 day')->format('Y-m-d')]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $start = Bookings::startAt((string)$b['slot_date'], (int)explode(',', (string)$b['hours'])[0], $now);
            $secs = $start->getTimestamp() - $now->getTimestamp();
            if ($secs <= 0 || $secs > 2 * 3600) {
                continue;
            }
            // Booked less than 2 hours ahead: the confirmation email is the reminder.
            if (strtotime((string)$b['created_at']) > $start->getTimestamp() - 2 * 3600) {
                continue;
            }
            $pdo->beginTransaction();
            try {
                $u = $pdo->prepare("UPDATE bookings SET reminded_at = ? WHERE id = ? AND reminded_at IS NULL AND status = 'confirmed'");
                $u->execute([$now->format('Y-m-d H:i:s'), $b['id']]);
                if ($u->rowCount() !== 1) {
                    $pdo->rollBack();
                    continue;
                }
                Notify::bookingEvent($pdo, (int)$b['id'], 'reminder',
                    ['day_word' => $start->format('Y-m-d') === $now->format('Y-m-d') ? 'today' : 'tomorrow']);
                $pdo->commit();
                $n++;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                // One bad booking must not stop the other reminders or the mail queue.
                error_log('KickSlot reminder failed for booking ' . $b['id'] . ': ' . $e->getMessage());
            }
        }
        return $n;
    }

    /**
     * $backoff: space the attempts out (about 2, 6, 12, 20 minutes after the email was queued). Page visits can call this many times a minute,
     * so without it one short outage would use up all 5 attempts.
     * @return array{sent:int, failed:int, skipped:int}
     */
    public static function sendOutbox(PDO $pdo, Mailer $m, DateTimeImmutable $now, int $limit = 20, bool $backoff = false): array {
        $limit = max(1, $limit);
        $wait = $backoff ? 'AND (attempts = 0 OR created_at < ' . $pdo->quote($now->format('Y-m-d H:i:s')) . ' - INTERVAL attempts * (attempts + 1) MINUTE)' : '';
        $rows = $pdo->query("SELECT id, to_email, subject, body FROM email_outbox
            WHERE sent_at IS NULL AND skipped_at IS NULL AND attempts < 5 $wait ORDER BY id LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
        $out = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $ts = $now->format('Y-m-d H:i:s');
        foreach ($rows as $r) {
            if (Mail::isTestAddress($r['to_email'])) {
                $pdo->prepare('UPDATE email_outbox SET skipped_at = ? WHERE id = ?')->execute([$ts, $r['id']]);
                $out['skipped']++;
                continue;
            }
            // Count the attempt first: a crash mid-send then risks a repeat (at-least-once), never an endless loop.
            $pdo->prepare('UPDATE email_outbox SET attempts = attempts + 1 WHERE id = ?')->execute([$r['id']]);
            try {
                $m->send($r['to_email'], $r['subject'], $r['body']);
                $pdo->prepare('UPDATE email_outbox SET sent_at = ?, last_error = NULL WHERE id = ?')->execute([$ts, $r['id']]);
                $out['sent']++;
            } catch (Throwable $e) {
                $pdo->prepare('UPDATE email_outbox SET last_error = ? WHERE id = ?')->execute([mb_substr($e->getMessage(), 0, 500), $r['id']]);
                $out['failed']++;
            }
        }
        return $out;
    }
}
