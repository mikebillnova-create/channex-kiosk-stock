# Hotel kiosk stock for Channex (PHP)

The part of a Cloudbeds to Channex swap where double bookings come from: one class in the style of a CodeIgniter 3 library, two tables, and a test.

**Run it:** `php test.php` (tested on PHP 7.4 and 8.4, needs curl and pdo_sqlite). It starts a small stand-in for Channex on your own machine.

**On MySQL:** set `TEST_DSN` (for example `mysql:host=127.0.0.1;dbname=kiosk_test`), `TEST_USER` and `TEST_PASS`, and use an empty test database, because the two tables are dropped first. All cases passed three times on PHP 7.4 with MySQL 8.0 (InnoDB) on 26 December 2026. GitHub repeats the test on MySQL 8.0 after every change.

**What the test shows.** Twelve guests confirm the last room at the same moment.
- The kiosk only asks Channex again before confirming: 12 bookings are sold. Channex queues availability updates; in the stand-in a new count becomes readable 1.5 seconds later.
- The kiosk takes the room from its own count first: 1 booking is sold.

It also covers a stay where one night is full, a cancellation (and a second cancellation), Channex or the internet being down, "Too Many Requests", and a booking from another channel that is new, moved, cancelled, delivered twice or impossible to store.

**Not done yet.** It has not run against Channex staging or a real kiosk. Prices are only read, so they are left out here.

**Channex limits.** Since 14 December 2026 Channex blocks more than 10 availability updates per minute per property. `push()` sends every changed night in one call, and a night that was refused stays marked for the next call.

Paths and answer formats come from docs.channex.io, read on 23 and 26 December 2026.
