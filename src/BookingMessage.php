<?php
/** The "your booking details" message a player gets after booking. Email and WhatsApp both use this one text. */
class BookingMessage {
    /** {{name}} marks a value that text() fills in. Meta approves this exact text as our WhatsApp template. */
    public const TEMPLATE = <<<'T'
👋 Assalam-o-Alaikum {{player}}
Your booking details are as follows:

🆔 Ref: {{ref}}
🏟️ Club: {{club}}
📍 Club Address: {{address}}
📅 Date: {{date}}
⏰ Time: {{time}}
🎯 Sport: {{sport}}
🏟️ Court: {{court}}
💰 Court Charges: {{charges}}
🏷️ Discount: {{discount}}
💰 Total: {{total}}
📥 Total Received: {{received}}
📤 Remaining: {{remaining}}
💳 Payment Status: {{payment}}
👤 Created By: {{created_by}}
🗺️ Map: {{map}}

⚡ Powered By KickSlot!
T;

    /** Short code the player can quote, e.g. KS261129-76: the game date, then the booking number. */
    public static function ref(int $bookingId, string $slotDate): string {
        return 'KS' . date('ymd', strtotime($slotDate)) . '-' . $bookingId;
    }

    /** "09:00 PM - 11:00 PM". Hours in a row are joined; a gap starts a new range. Hours from 24 up are after midnight. */
    public static function timeRange(array $hours): string {
        sort($hours);
        $ranges = [];
        foreach ($hours as $h) {
            $last = count($ranges) - 1;
            if ($last >= 0 && $ranges[$last][1] === $h) {
                $ranges[$last][1] = $h + 1;
            } else {
                $ranges[] = [$h, $h + 1];
            }
        }
        $clock = fn(int $h) => date('h:i A', mktime($h % 24, 0, 0, 1, 1, 2026));
        return implode(', ', array_map(
            fn($r) => $clock($r[0]) . ' - ' . $clock($r[1]) . ($r[0] >= 24 ? ' (after midnight)' : ''),
            $ranges
        ));
    }

    /**
     * The values for TEMPLATE. 'map' is '' when the venue has no location.
     * $b: a bookings row plus player_name, arena_name, address, area_name, lat, lng, map_url, sport_name, court_only.
     * @return array<string,string>
     */
    public static function values(array $b): array {
        $rs = fn(int $n) => 'Rs. ' . number_format($n);
        $one = fn($s) => trim((string)preg_replace('/\s+/u', ' ', (string)$s));
        $price = (int)$b['total_rs'];
        $received = (int)$b['pay_now_rs'];
        $remaining = (int)$b['due_at_ground_rs'];
        $total = $received + $remaining; // what the player pays in all, after the online discount
        $address = $one($b['address']);
        return [
            'player' => $one($b['player_name']),
            'ref' => self::ref((int)$b['id'], (string)$b['slot_date']),
            'club' => $one($b['arena_name']),
            'address' => $address !== '' ? $address : $one($b['area_name']) . ', Faisalabad',
            'date' => date('l, j M Y', strtotime((string)$b['slot_date'])),
            'time' => self::timeRange(array_map('intval', explode(',', (string)$b['hours']))),
            'sport' => $one($b['sport_name']),
            'court' => $one($b['court_only']),
            'charges' => $rs($price),
            'discount' => $rs($price - $total),
            'total' => $rs($total),
            'received' => $rs($received),
            'remaining' => $rs($remaining),
            'payment' => $remaining === 0 ? 'Paid' : ($received > 0 ? 'Partly Paid' : 'Un Paid'),
            'created_by' => $one($b['player_name']),
            'map' => $b['lat'] !== null && $b['lng'] !== null
                ? 'https://www.google.com/maps?q=' . (float)$b['lat'] . '%2C' . (float)$b['lng']
                : $one($b['map_url']),
        ];
    }

    /** The finished message as plain text, for email. */
    public static function text(array $b): string {
        $v = self::values($b);
        $t = str_replace("\r", '', self::TEMPLATE);
        if ($v['map'] === '') {
            $t = str_replace("🗺️ Map: {{map}}\n", '', $t);
        }
        $swap = [];
        foreach ($v as $k => $x) {
            $swap['{{' . $k . '}}'] = $x;
        }
        return strtr($t, $swap) . "\n";
    }
}
