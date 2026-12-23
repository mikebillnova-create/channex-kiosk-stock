<?php
/**
 * Channex_kiosk: the part of a Cloudbeds -> Channex swap that can go wrong.
 *
 * Written in the style of a CodeIgniter 3 library (application/libraries), but it only needs PDO and cURL.
 * Rules taken from docs.channex.io, 23 December 2026:
 *  - POST /availability takes an absolute count, not "minus one", and is processed in a queue:
 *    "the new values are readable a moment later rather than at once".
 *  - The Booking CRS API that would lower the count for you is marked "Staging app only".
 *  - GET /booking_revisions/feed returns unacknowledged revisions; each one needs POST .../ack.
 * So the kiosk keeps its own count per room type and night, and Channex receives that count.
 */
class Channex_kiosk
{
    private $db, $url, $key, $property, $log;

    public function __construct(PDO $db, array $c)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db = $db;
        $this->url = rtrim($c['url'], '/');
        $this->key = $c['key'];
        $this->property = $c['property_id'];
        $this->log = $c['log'] ?? function ($m) { error_log($m); };
    }

    /** Sell one room for every night in the stay, or nothing at all. */
    public function book(string $ref, string $room, string $in, string $out): bool
    {
        return $this->change($ref, 'kiosk', $room, $in, $out);
    }

    /** Give the nights back. Safe to call twice. */
    public function cancel(string $ref): bool
    {
        return $this->tx(function () use ($ref) {
            $s = $this->db->prepare("UPDATE kiosk_booking SET status='cancelled' WHERE ref=? AND status='new'");
            $s->execute([$ref]);
            if ($s->rowCount() !== 1) return false;
            $b = $this->db->prepare('SELECT * FROM kiosk_booking WHERE ref=?');
            $b->execute([$ref]);
            $b = $b->fetch(PDO::FETCH_ASSOC);
            foreach (self::nights($b['arrival'], $b['departure']) as $n) {
                $this->db->prepare('UPDATE room_stock SET free=free+1, dirty=1 WHERE room_type_id=? AND night=?')->execute([$b['room_type_id'], $n]);
            }
            return true;
        });
    }

    /** Send every changed night to Channex in one call. Returns false when Channex is unreachable: the nights stay marked. */
    public function push(): bool
    {
        $rows = $this->db->query('SELECT room_type_id, night, free FROM room_stock WHERE dirty=1')->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return true;
        $v = array_map(fn($r) => ['property_id' => $this->property, 'room_type_id' => $r['room_type_id'], 'date' => $r['night'], 'availability' => max(0, (int)$r['free'])], $rows);
        $a = $this->http('POST', '/availability', ['values' => $v]);
        if ($a === null) return false;
        if (!empty($a['meta']['warnings'])) { ($this->log)('channex warnings: ' . json_encode($a['meta']['warnings'])); return false; }
        // Only clear the mark if the count did not change while we were sending.
        $s = $this->db->prepare('UPDATE room_stock SET dirty=0 WHERE room_type_id=? AND night=? AND free=?');
        foreach ($rows as $r) $s->execute([$r['room_type_id'], $r['night'], $r['free']]);
        return true;
    }

    /** Take in bookings sold elsewhere. Acknowledge only after they are stored. */
    public function pull(): int
    {
        $a = $this->http('GET', '/booking_revisions/feed');
        $n = 0;
        foreach ($a['data'] ?? [] as $rev) {
            $x = $rev['attributes'];
            if ($x['property_id'] !== $this->property) continue;
            $stored = true;
            foreach ($x['rooms'] as $i => $r) {
                $ref = $x['booking_id'] . '#' . $i;
                if ($x['status'] !== 'new') $this->cancel($ref);
                if ($x['status'] !== 'cancelled') $this->change($ref, 'ota', $r['room_type_id'], $r['checkin_date'], $r['checkout_date']);
                $s = $this->db->prepare("SELECT COUNT(*) FROM kiosk_booking WHERE ref=? AND status='new'");
                $s->execute([$ref]);
                $stored = $stored && ((int)$s->fetchColumn() === ($x['status'] === 'cancelled' ? 0 : 1));
            }
            if (!$stored) { ($this->log)('not acknowledged, could not store booking ' . $x['booking_id']); continue; } // Channex offers it again
            if ($this->http('POST', '/booking_revisions/' . $rev['id'] . '/ack') !== null) $n++;
        }
        return $n;
    }

    private function change($ref, $source, $room, $in, $out): bool
    {
        $nights = self::nights($in, $out);
        if (!$nights) return false;
        return $this->tx(function () use ($ref, $source, $room, $in, $out, $nights) {
            $old = $this->db->prepare('SELECT status FROM kiosk_booking WHERE ref=?');
            $old->execute([$ref]);
            $old = $old->fetchColumn();
            if ($old === 'new') return false; // the same revision delivered twice
            // An OTA sale already happened, so it always counts, even below zero. A kiosk sale needs a free room.
            $sql = 'UPDATE room_stock SET free=free-1, dirty=1 WHERE room_type_id=? AND night=?' . ($source === 'kiosk' ? ' AND free>0' : '');
            foreach ($nights as $n) {
                $s = $this->db->prepare($sql);
                $s->execute([$room, $n]);
                if ($s->rowCount() !== 1) {
                    ($this->log)("refused $ref: $room $n not free");
                    return null; // roll back every night
                }
            }
            if ($old === false) $this->db->prepare("INSERT INTO kiosk_booking (ref,source,room_type_id,arrival,departure,status) VALUES (?,?,?,?,?,'new')")->execute([$ref, $source, $room, $in, $out]);
            else $this->db->prepare("UPDATE kiosk_booking SET room_type_id=?, arrival=?, departure=?, status='new' WHERE ref=?")->execute([$room, $in, $out, $ref]);
            return true;
        });
    }

    private function tx(callable $f): bool
    {
        // MySQL: the UPDATE itself takes the row lock. SQLite (tests) needs the write lock up front.
        $lite = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $lite ? $this->db->exec('BEGIN IMMEDIATE') : $this->db->beginTransaction();
        try {
            $ok = $f();
            $lite ? $this->db->exec($ok === null ? 'ROLLBACK' : 'COMMIT') : ($ok === null ? $this->db->rollBack() : $this->db->commit());
            return (bool)$ok;
        } catch (Throwable $e) {
            $lite ? $this->db->exec('ROLLBACK') : $this->db->rollBack();
            throw $e;
        }
    }

    /** JSON call with a timeout; retries 429 and 5xx, never 4xx. Null means "not delivered". */
    private function http(string $method, string $path, ?array $body = null): ?array
    {
        for ($try = 0; $try < 3; $try++) {
            if ($try) usleep(200000 * 2 ** $try);
            $c = curl_init($this->url . $path);
            curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'user-api-key: ' . $this->key]]);
            if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body));
            $raw = curl_exec($c);
            $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            if ($raw !== false && $code >= 200 && $code < 300) return json_decode($raw, true) ?: [];
            ($this->log)("channex $method $path: HTTP $code " . curl_error($c));
            if ($code >= 400 && $code < 500 && $code !== 429) return null;
        }
        return null;
    }

    private static function nights(string $in, string $out): array
    {
        $r = [];
        for ($d = new DateTime($in), $e = new DateTime($out); $d < $e; $d->modify('+1 day')) $r[] = $d->format('Y-m-d');
        return $r;
    }
}
