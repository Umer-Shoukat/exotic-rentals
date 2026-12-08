# Payment verification

Run `php tests/payments/availability.php` for database-free public availability boundary checks: confirmed bookings, active holds, UTC conversion, malformed inputs, minimal responses, rate limits and infrastructure failure. Staging browser acceptance must also verify the date-section message updates when the selection changes.

The database-free return-page regression check runs with `node tests/payments/return-page.test.mjs` (set `ECHELON_TEST_PHP` to a PHP 8.1+ executable if needed). It exercises the actual customer-page renderer with isolated provider/WordPress fixtures. It checks that saved pages never automatically launch Stripe, unpaid retry remains available, and paid/processing/cancelled bookings cannot pay again. It does not substitute for deployed browser acceptance.

Use PHP 8.2+ with mysqli, curl and mbstring. Provide a **dedicated temporary MySQL instance**, never your site's socket. The bootstrap refuses a socket outside `/tmp/echelon-payment-tests*`, creates database `echelon_payments_tests`, installs WordPress into it using this workspace's core files, and never reads the site's `wp-config.php`. Root access without a password is intended only for that isolated local instance.

```sh
mysqld --no-defaults --initialize-insecure --datadir=/tmp/echelon-payment-tests-db
mysqld --no-defaults --datadir=/tmp/echelon-payment-tests-db \
  --socket=/tmp/echelon-payment-tests.sock --skip-networking \
  --log-error=/tmp/echelon-payment-tests-db/server.log \
  --pid-file=/tmp/echelon-payment-tests-db/server.pid
```

In another shell, using the PHP binary compatible with the local installation:

```sh
export ECHELON_TEST_MYSQL_SOCKET=/tmp/echelon-payment-tests.sock
php tests/payments/integration.php
php tests/payments/gateway.php
php tests/payments/service-terms.php
node tests/payments/payment-terms.test.mjs
php tests/payments/views.php
ECHELON_TEST_PAYMENTS_ENABLED=1 php tests/payments/views.php
npm run build
```

`gateway.php` includes the database integration suite and adds the isolated official-SDK HTTP transport tests. It never calls Stripe and intercepts notification delivery. Coverage includes inventory locks across separate database connections, half-open schedule overlap, provider expiry and abandonment, late/conflicting success, payment confirmation, duplicate event/outbox handling, strict amount checks, deterministic minor units, rate limits, SDK namespace isolation, resuming checkout, expiry recovery without a duplicate booking, uncertain API results with a durable idempotency key, verified webhook intake, invalid signatures, notification processing, late declines, cancellation reconciliation and stale quote rejection.

The view checks render both enabled and disabled reservation forms and the admin payment list. They check preservation of the existing four steps and document/customer fields. This is server-rendered verification, not browser visual acceptance.

After tests, stop only the temporary server with `mysqladmin --no-defaults --socket=/tmp/echelon-payment-tests.sock -u root shutdown`. Its directory can be retained for reruns or removed explicitly. No tests mutate the user's site database.

Before live enablement, run real Stripe sandbox success, decline, authentication, cancel, expiry, webhook retries/reordering and same-vehicle simultaneous checkout tests through the deployed site's public HTTPS endpoint. Configure the real scheduled runner and verify logs, queue monitoring, page-cache exclusions, account/API version, SDK compatibility with installed plugins, and the documented operational recovery process.

`service-terms.php` includes the original suite and verifies the three new payment plans, missing/invalid per-car deposits, odd-cent advances, separate Stripe line items, outstanding balances, repeated success, unchanged legacy quotes/Sessions, schema v2 upgrades and amount-review comparisons. It currently runs 93 combined checks. `payment-terms.test.mjs` independently checks the browser policy and 9,901 odd/even-cent splits.
