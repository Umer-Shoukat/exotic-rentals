# Payment module operations

## Checkout navigation — updated 2026-12-01

Availability feedback (2026-12-06): the date section performs a debounced advisory POST to `/wp-json/echelon-payments/v1/availability` using only the car and date/time selection. It checks confirmed bookings and provider-backed inventory holds with the same existing predicates as checkout. Responses expose only an availability boolean, are not cached, and are rate-limited. The check does not reserve a car. The date step waits for an in-flight check and blocks progression/submission for a known conflict; final inventory locking at Pay remains authoritative. A lookup outage remains explicitly unknown, with the final server check providing safety. Missing availability responses show an unknown-state message rather than a false promise. Saved-payment pages clearly explain vehicle/date conflicts. While a conflict remains, they offer Change car or dates and Return home instead of Continue to Stripe; retry becomes available again if a temporary conflict clears.

Initial valid Pay submission redirects directly to Stripe using the server's 303 redirect. There is no intermediate saved-payment page or automatic launch script. The booking is still persisted server-side before creating Checkout; this is necessary for reliable payment processing and does not add a visible step. Pay shows a spinner and opening-checkout label after validation, prevents repeat clicks, and resets when the form is restored through browser history.

Stripe back/cancel returns to the authorized saved-payment page. Checkout-start errors also lead there once the booking is saved. Paid and processing returns display the existing verified status; only eligible unpaid bookings offer retry. Ordinary card declines stay on Stripe's hosted page so the customer can try another card; this integration cannot force that hosted UI to redirect after every decline. Browser Back follows normal browser history to the original form rather than a deliberately inserted intermediate page. This supersedes the November 24–25 history bridge.

The module is implemented inside the theme and is disabled by default. No plugin or production Composer installation is needed. Existing booking behavior remains when checkout is disabled. Database migrations run on admin visits or when payment is enabled; they require InnoDB for the module tables and WordPress posts/postmeta. Back up the database before deploying.

## Service payment amounts (2026-11-23)

Email decision (2026-12-01): keep existing request-received emails and verified payment-confirmation emails unchanged. The proposed suppression and new failure/cancel emails were cancelled by the user before deployment.

New submissions follow `payment-rules.md`: self-drive defaults to the fixed per-car refundable security deposit, with an optional checkbox to pay rental plus deposit. Chauffeur charges a 50% advance with no deposit; the balance is payable after service outside this checkout. Successful payment of the selected amount confirms the booking, even with rental balance outstanding. The odd cent, if any, goes to the advance. No follow-up charge or automatic refund is created.

Configure the existing **Self-Drive Refundable Security Deposit** field (`daily_rental_security_deposit`) under each vehicle's Add-ons & Policies. It is per booking, not per day. No deposit defaults are invented: missing, invalid, zero or below-Stripe-minimum deposits block self-drive checkout. Chauffeur is unaffected by missing deposit configuration.

The additive schema v2 migration adds payment plan, rental total, security deposit, rental balance and received amount summaries. New quote snapshots freeze these terms. Existing rows/quotes/Sessions are not recalculated; their original full-payment behavior remains valid. Back up before migration as usual. Validate both self-drive choices and chauffeur advance using real sandbox payments before enabling live checkout.

## Configuration outside the theme

Set these constants in deployment-managed `wp-config.php`, or corresponding environment variables. Values below are placeholders, not working credentials:

```php
define('ECHELON_PAYMENTS_ENABLED', false); // Enable only after test acceptance.
define('ECHELON_PAYMENTS_MODE', 'test');   // test or live
define('ECHELON_PAYMENTS_CURRENCY', 'usd');
define('ECHELON_PAYMENTS_ACCOUNT_ID', 'acct_YOUR_ACCOUNT');
define('ECHELON_PAYMENTS_SECRET_KEY', 'sk_test_YOUR_KEY');
define('ECHELON_PAYMENTS_WEBHOOK_SECRET', 'whsec_YOUR_ENDPOINT_SECRET');
```

USD is the only supported currency in this release because the existing theme's price inputs and displays are USD. Cards are enabled explicitly; eligible card wallets are presented by Stripe according to account/device/domain eligibility. No ACH or other delayed methods are enabled. Checkout and inventory expiry use 30 minutes plus a 30-second transport margin. This is not a card authorization hold. No automatic refunds, subscriptions, card storage, automatic recovery emails, or off-session charges are created.

Register an HTTPS POST endpoint at `/wp-json/echelon-payments/v1/stripe/webhook`. Subscribe to:

- `checkout.session.completed`, `checkout.session.expired`, `checkout.session.async_payment_succeeded`, `checkout.session.async_payment_failed`.
- `payment_intent.payment_failed`, `payment_intent.processing`, `payment_intent.succeeded`, `payment_intent.canceled`.
- `charge.failed`, `charge.refunded`, `charge.dispute.created`, `charge.dispute.updated`, `charge.dispute.closed`.
- `refund.created`, `refund.updated`, `refund.failed`.

Pin the endpoint snapshot-event API version to `2025-11-17.clover`, the bundled SDK's `EchelonPaymentsVendor\Stripe\Util\ApiVersion::CURRENT`. The API client explicitly uses that version. The integration expects direct account events; Stripe Connect account events are rejected. Verify the configured account ID using the same account's API key. Different accounts or test/live payment history must be processed with their original configuration; do not switch a production site's active account/mode while payments are in flight. Use separate test/staging and production sites.

## Workers and monitoring

Run `wp echelon payments run` every minute using server cron and the correct site `--path`/PHP binary. The built-in one-minute WP-Cron event is a fallback and is dependent on site traffic; it is not the production scheduling guarantee. The worker has a bounded event/reconciliation batch and uses a database advisory lock to prevent simultaneous workers. A crashed process releases the lock; pending inbox/outbox work remains retryable. Increase runner frequency/capacity only after monitoring queue age and throughput.

Reservations → Payments displays financial and engagement state, attempts, errors, quote snapshots, and an audit timeline. The linked reservation retains customer/contact details and private documents. Only administrators (`manage_options`) can view payment administration. Monitor:

- `echelon_payments_worker_at` heartbeat (alert after 10 minutes without a run).
- Due/old inbox events, events with `state=dead`, failed notification jobs, requests with `exception_code` (including `duplicate_payment_review`), and long-held uncertain operations.
- Structured PHP logs with module `echelon_payments`; these contain codes and local IDs, not provider messages or customer/card data.

Use a public staging endpoint or Stripe CLI forwarding for real sandbox checkout/webhook acceptance. A successful browser return is not proof of payment. Payment is recorded and booking confirmed by the verified server reconciliation path. Replayed or out-of-order events must not downgrade a paid booking or send routine duplicate confirmations.

## Recovery and support

- Customers use their private status URL to review/retry payment without resubmitting the booking or private documents. It expires 30 days after the original submission. Treat it as a credential: do not publish it, include it in analytics, or log query strings. A cancel return preserves the Session and hold until provider expiry; it does not cancel the reservation or refund anything.
- An expired unpaid Session becomes abandoned and frees its hold only after provider verification. A retry rechecks inventory and existing vehicle rates/service eligibility. Stale prices require review/new booking rather than silent repricing.
- Unknown API results retain their hold. Retry with the same saved operation and parameters. Automatic creation retries stop after 23 hours to avoid Stripe idempotency-key expiry. Inspect the original operation in Stripe before taking action; do not manually create a replacement charge.
- To repair a known Session association, run `wp echelon payments attach REQUEST_UUID cs_SESSION`. This verifies ownership/amount/currency/environment before attaching and reconciling. Never attach by email or public booking reference alone.
- After resolving an event's underlying failure, `wp echelon payments replay evt_EVENT_ID` queues it again, then run the worker. Audit event rows are deduplicated by provider event ID. Failed notification jobs should be investigated before administrator-controlled database requeue; SMTP acceptance is not proof of inbox delivery.
- A verified payment with cancelled/missing/conflicting inventory is recorded as paid with `paid_allocation_review`, not silently rejected or double-booked. Resolve the reservation under the admin allocation checks or issue an authorized refund in Stripe Dashboard. Refund/dispute webhooks retain the financial record; they do not automatically cancel a booking.
- Admin cancellation/trashing of an unpaid booking causes the reconciliation worker to expire its open Stripe Session before releasing inventory. A processing/already successful payment must be resolved according to the refund policy. Cancelling a booking never automatically refunds money.

## Deployment, rollback, privacy

Deploy schema-compatible code with checkout disabled, configure secrets/webhooks/worker, validate sandbox flows, then enable checkout. To stop new payments, set `ECHELON_PAYMENTS_ENABLED=false` and retain this module, its credentials and workers: outstanding webhooks/reconciliation continue. Do not roll back to a theme version without payment processing while Sessions or money are in flight. Keep signing secrets and WordPress auth salts stable during active checkout; rotating salts invalidates recovery links and changes derived callback URLs for uncertain creates, so coordinate rotation with expiry/reconciliation and an operator recovery plan.

Exclude the reservation form, payment status/recovery pages, POST endpoints, and webhook route from CDN/page caches. Respect `Cache-Control` and `Referrer-Policy`; prevent token-bearing query strings from access/analytics logs. Preserve the raw webhook body through security middleware. Never log raw request bodies or Stripe errors containing personal data.

Financial records and their linked reservations are retained. Hard deletion of a linked reservation is blocked so cart/customer/document references are not accidentally orphaned. No automatic retention purge is enabled: agree a retention/anonymization policy before production, including private documents, event history, backups, and financial records. Rate-limit counters expire and are cleaned in bounded batches. Partial form autosave/tracking is not implemented.

Notification jobs are deduplicated in the database, but `wp_mail` cannot provide exactly-once email delivery if a process crashes after SMTP acceptance and before persisting success. That narrow window may resend an email. Money movement and booking confirmation remain idempotent; use an idempotent transactional mail provider if strict delivery deduplication is required.

## SDK build and testing

The committed runtime in `inc/payments/sdk/` is the official Stripe PHP SDK v19.0.0, namespaced by PHP-Scoper under `EchelonPaymentsVendor`. To rebuild with PHP 8.2+:

```sh
cd scripts/payments
composer install --no-interaction --prefer-dist
php build.php
```

Only the scoped runtime is required on the server. SDK build dependencies are ignored by git and excluded from theme deployment. PHP runtime requires cURL, JSON, and mbstring. Test actual web and CLI versions before deployment.

`tests/payments/` uses a separate WordPress installation/database and explicit isolated MySQL socket; it never loads the site's `wp-config.php`. See its README for commands and coverage. Mock transport tests verify SDK integration, not bank acceptance. A real Stripe sandbox checkout, signed webhook replay and production infrastructure verification are still required before live enablement.
