<?php // Stand-in for Channex: same paths and JSON shapes as the docs, updates become readable 1.5 s later, like their queue.
$f = getenv('MOCK_STATE'); $h = fopen($f, 'c+'); flock($h, LOCK_EX); $s = json_decode(stream_get_contents($h), true) ?: ['live' => [], 'queue' => [], 'feed' => [], 'fail' => 0, 'posts' => 0];
foreach ($s['queue'] as $k => $q) if ($q['at'] <= microtime(true)) { foreach ($q['v'] as $v) $s['live'][$v['room_type_id']][$v['date']] = $v['availability']; unset($s['queue'][$k]); }
$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH); $m = $_SERVER['REQUEST_METHOD']; $code = 200; $out = [];
$in = json_decode(file_get_contents('php://input'), true);
if ($p === '/_set') { foreach ($in as $k => $v) $s[$k] = $v; }
elseif ($p === '/_get') $out = $s;
elseif (($_SERVER['HTTP_USER_API_KEY'] ?? '') !== 'test') { $code = 401; $out = ['errors' => ['code' => 'unauthorized']]; }
elseif ($s['fail'] > 0) { $s['fail']--; $code = 429; $out = ['errors' => ['code' => 'http_too_many_requests']]; }
elseif ($p === '/availability' && $m === 'GET') $out = ['data' => $s['live']];
elseif ($p === '/availability') { $s['posts']++; $s['queue'][] = ['at' => microtime(true) + 1.5, 'v' => $in['values']]; $out = ['data' => [['id' => uniqid(), 'type' => 'task']], 'meta' => ['message' => 'Success', 'warnings' => []]]; }
elseif ($p === '/booking_revisions/feed') $out = ['data' => array_values($s['feed'])];
elseif (preg_match('~^/booking_revisions/(.+)/ack$~', $p, $x)) $s['feed'] = array_values(array_filter($s['feed'], fn($r) => $r['id'] !== $x[1]));
else $code = 404;
ftruncate($h, 0); rewind($h); fwrite($h, json_encode($s)); flock($h, LOCK_UN);
http_response_code($code); header('Content-Type: application/json'); echo json_encode($out);
