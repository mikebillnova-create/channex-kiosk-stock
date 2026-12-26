<?php // php test.php : starts the mock, then runs the four cases from the brief plus the "check again" comparison.
require __DIR__ . '/Channex_kiosk.php';
$dir = sys_get_temp_dir() . '/channex-' . getmypid(); $base = 'http://127.0.0.1:8931'; $php = PHP_BINARY;
const ROOM = '994d1375-dbbd-4072-8724-b2ab32ce781b', PROP = '716305c4-561a-4561-a187-7f5b8aeb5920';
function api($p, $b = null) { global $base; return json_decode(file_get_contents($base . $p, false, stream_context_create(['http' => ['method' => $b === null ? 'GET' : 'POST', 'content' => $b === null ? '' : json_encode($b), 'header' => "Content-Type: application/json\r\nuser-api-key: test"]])), true); }
function kiosk($db, $url) { $p = getenv("TEST_DSN") ? new PDO(getenv("TEST_DSN"), getenv("TEST_USER"), getenv("TEST_PASS")) : new PDO("sqlite:$db"); if (!getenv("TEST_DSN")) $p->exec("PRAGMA busy_timeout=8000"); return new Channex_kiosk($p, ['url' => $url, 'key' => 'test', 'property_id' => PROP, 'log' => fn($m) => null]); }
if (($argv[1] ?? '') === 'guest') { [$_, $_, $how, $db, $url, $n] = $argv; $base = $url;
    while (microtime(true) < (float)$argv[6]) usleep(200); // all guests press "confirm" together
    if ($how === 'recheck') { $free = api('/availability')['data'][ROOM]['2027-01-10']; if ($free < 1) exit(1); api('/availability', ['values' => [['property_id' => PROP, 'room_type_id' => ROOM, 'date' => '2027-01-10', 'availability' => $free - 1]]]); exit(0); }
    exit(kiosk($db, $url)->book("K$n", ROOM, '2027-01-10', '2027-01-12') ? 0 : 1); }
mkdir($dir); $db = "$dir/k.sqlite"; putenv("MOCK_STATE=$dir/mock.json"); putenv('PHP_CLI_SERVER_WORKERS=4');
$srv = proc_open([$php, '-S', '127.0.0.1:8931', __DIR__ . '/mock_channex.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pp); usleep(600000);
$bad = 0; $ok = function ($c, $t) use (&$bad) { echo ($c ? 'PASS  ' : 'FAIL  ') . $t . "\n"; if (!$c) $bad++; };
$my = getenv("TEST_DSN"); $pdo = $my ? new PDO($my, getenv("TEST_USER"), getenv("TEST_PASS"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) : new PDO("sqlite:$db"); $pdo->exec($my ? "DROP TABLE IF EXISTS room_stock, kiosk_booking" : "PRAGMA journal_mode=WAL"); $pdo->exec(file_get_contents(__DIR__ . '/schema.sql'));
$fill = function ($n) use ($pdo) { $pdo->exec('DELETE FROM room_stock'); $pdo->exec('DELETE FROM kiosk_booking'); foreach (['10', '11', '12'] as $d) $pdo->exec("INSERT INTO room_stock VALUES ('" . ROOM . "','2027-01-$d',$n,0)"); };
$free = fn($d) => (int)$pdo->query("SELECT free FROM room_stock WHERE night='2027-01-$d'")->fetchColumn();
$rush = function ($how, $n) use ($php, $db, $base) { $t = microtime(true) + 1.2; $h = []; for ($i = 0; $i < $n; $i++) $h[] = proc_open([$php, __FILE__, 'guest', $how, $db, $base, "$i", "$t"], [], $x); return count(array_filter(array_map('proc_close', $h), fn($c) => $c === 0)); };

api('/_set', ['live' => [ROOM => ['2027-01-10' => 1]]]);
$n = $rush('recheck', 12); $ok($n === 12, "comparison: 12 guests, 1 room, only re-checking Channex before confirming -> $n bookings sold");
$fill(1); $n = $rush('stock', 12); $ok($n === 1 && $free('10') === 0, "two guests, last room: 12 guests at once with this library -> $n booking sold");
$k = kiosk($db, $base); $fill(2); $pdo->exec("UPDATE room_stock SET free=0 WHERE night='2027-01-11'");
$ok(!$k->book('A', ROOM, '2027-01-10', '2027-01-13') && $free('10') === 2, 'one night full -> whole stay refused, other nights untouched');
$fill(2); $ok($k->book('B', ROOM, '2027-01-10', '2027-01-12') && $free('10') === 1 && $free('12') === 2, 'new booking -> two nights blocked, departure night stays free');
$k->push(); sleep(2); $l = api('/availability')['data'][ROOM]; $ok($l['2027-01-10'] === 1 && $l['2027-01-11'] === 1, 'new booking -> Channex shows 1 room left on both nights');
$ok($k->cancel('B') && !$k->cancel('B') && $free('10') === 2, 'cancellation -> nights released once, second cancel does nothing');
$k->push(); $off = kiosk($db, 'http://127.0.0.1:1'); $ok($off->book('C', ROOM, '2027-01-10', '2027-01-11') && !$off->push() && $pdo->query('SELECT COUNT(*) FROM room_stock WHERE dirty=1')->fetchColumn() == 1, 'Channex or internet down -> booking kept, night stays marked for sending');
$ok($k->push() && $pdo->query('SELECT COUNT(*) FROM room_stock WHERE dirty=1')->fetchColumn() == 0, 'connection back -> marked night is sent');
api('/_set', ['fail' => 2]); $k->book('D', ROOM, '2027-01-11', '2027-01-12'); $ok($k->push(), 'two "Too Many Requests" answers -> third try succeeds');
$fill(2); $rev = fn($id, $st, $in, $out) => ['type' => 'booking_revision', 'id' => $id, 'attributes' => ['booking_id' => 'OTA1', 'property_id' => PROP, 'status' => $st, 'rooms' => [['room_type_id' => ROOM, 'checkin_date' => $in, 'checkout_date' => $out]]]];
api('/_set', ['feed' => [$rev('r1', 'new', '2027-01-10', '2027-01-11'), $rev('r1b', 'new', '2027-01-10', '2027-01-11')]]); $k->pull();
$ok($free('10') === 1 && api('/_get')['feed'] === [], 'booking from another channel -> counted once although delivered twice, then acknowledged');
api('/_set', ['feed' => [$rev('r2', 'modified', '2027-01-12', '2027-01-13')]]); $k->pull(); $ok($free('10') === 2 && $free('12') === 1, 'that guest moves dates -> old night back, new night blocked');
api('/_set', ['feed' => [$rev('r3', 'cancelled', '2027-01-12', '2027-01-13')]]); $k->pull(); $ok($free('12') === 2, 'that guest cancels -> night back');
$rx = $rev('r4', 'new', '2027-01-10', '2027-01-11'); $rx['attributes']['booking_id'] = 'OTA2'; $rx['attributes']['rooms'][0]['room_type_id'] = 'unknown-room';
api('/_set', ['feed' => [$rx]]); $k->pull(); $ok(count(api('/_get')['feed']) === 1 && $free('10') === 2, 'booking for a room we do not know -> not acknowledged, so it is offered again');
proc_terminate($srv); array_map('unlink', glob("$dir/*")); rmdir($dir); echo $bad ? "$bad failed\n" : "all passed\n"; exit($bad ? 1 : 0);
