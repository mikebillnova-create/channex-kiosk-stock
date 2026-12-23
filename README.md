# Hotel kiosk stock for Channex (PHP)

The part of a Cloudbeds to Channex swap where double bookings come from: one class in the style of a CodeIgniter 3 library, two tables, and a test.

**Run it:** `php test.php` (tested on PHP 8.4, needs curl and pdo_sqlite). It starts a small stand-in for Channex on your own machine.

**What the test shows.** Twelve guests confirm the last room at the same moment.
- The kiosk only asks Channex again before confirming: 12 bookings are sold. Channex queues availability updates; in the stand-in a new count becomes readable 1.5 seconds later.
- The kiosk takes the room from its own count first: 1 booking is sold.

It also covers a stay where one night is full, a cancellation (and a second cancellation), Channex or the internet being down, "Too Many Requests", and a booking from another channel that is new, moved, cancelled, delivered twice or impossible to store.

**Not done yet.** It has not run against Channex staging or a real kiosk. The test uses SQLite; the queries are plain SQL meant for MySQL (InnoDB) and still have to be run there. Prices are only read, so they are left out here.

Paths and answer formats come from docs.channex.io, read on 23 December 2026.
