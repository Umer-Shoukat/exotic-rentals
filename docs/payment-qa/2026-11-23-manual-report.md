# Stripe sandbox acceptance — 2026-11-23

Environment: running universal-apps.local WordPress installation, Stripe test mode, local CLI webhook forwarding. Synthetic customer details, example.test addresses and clearly synthetic identity-document images were used. No live funds or real identity documents were used. Test records remain available for audit.

## Browser checkout and database verification

| Case | Result | Evidence |
| --- | --- | --- |
| Chauffeur 50% advance | Pass | Booking 2218 / ER-261123-UGKELL: USD 675 rental, 337.50 received, 337.50 rental balance; confirmed |
| Self-drive default deposit | Pass | Booking 2220 / ER-261123-DEUEBK: USD 1,195 rental, 1,000 separate deposit received; 1,195 rental balance; confirmed |
| Self-drive optional full payment | Pass | Booking 2221 / ER-261123-IWVXKB: USD 2,195 received, rental balance zero; rental and deposit separate Checkout line items |
| Successful 3DS | Pass | Booking 2221: provider charge reports three_d_secure.result=authenticated |
| Generic card decline | Pass | Booking 2219: visible decline, retained pending/unpaid, provider failure persisted |
| Insufficient funds | Pass | Booking 2219: visible insufficient-funds message; no false confirmation |
| Failed 3DS | Pass | Booking 2219: authentication failure retained; no false confirmation |
| Checkout back/cancel | Pass | Saved unpaid recovery page, original booking retained |
| Forged success return parameter | Pass | Unpaid checkout remained unpaid despite result=success |
| Retry before expiry | Pass | Reused original Session |
| Expiry and abandonment | Pass, API-assisted expiry | Real Stripe Session expired; webhook processing recorded abandonment and released hold |
| Recovery after expiry | Pass | Replacement Session on same booking 2219 / ER-261123-9IZMZQ; successful payment changed engagement to recovered |
| Dispute notification | Pass | Dispute test card on recovered booking produced dispute_review exception; payment remained recorded |
| Payment method icons | Pass | Cards, Apple Pay and Google Pay icons above Pay; conditional on payment checkout, device/browser eligibility note; payment logic unchanged |

## Provider/API-assisted verification

- Partial refund of USD 25 on booking 2218 succeeded and was observed on the provider charge.
- Remaining USD 312.50 refund succeeded. Provider and local attempt both report 33,750 minor units refunded. Refund recording does not automatically cancel the reservation.
- Reprocessed the persisted real checkout.session.completed event twice for booking 2221. Notification outbox remained at two records and received amount remained 219,500 minor units. This checks handler idempotency; it is not a separate HTTP webhook-redelivery test.
- Actual payment completion, failure, expiry, refund and dispute events were consumed through the webhook inbox. Unsigned webhook POST was rejected with HTTP 400.
- Checkout may present PKR through account Adaptive Pricing. Verified Session/PaymentIntent integration amounts remain USD; no account pricing settings were changed.

## Limits and operational follow-up

This is a completed acceptance pass for the cases above, not proof of every possible payment failure. Apple Pay, Google Pay and Link transactions, live-mode payments, asynchronous payment methods, real email delivery, a new manual concurrency race, and running-site infrastructure outage injection were not exercised. Prior isolated automated verification is documented separately; it must not be described as manual sandbox coverage.

The local CLI listener is development infrastructure. Production still requires a public HTTPS webhook endpoint, production-specific signing secret and dependable worker scheduling. A dispute-review test record intentionally remains for admin inspection. Refunds and disputes require operator review; no automatic refund or follow-up balance collection was introduced.

The user confirmed the temporary Chrome file-URL permission was restored to off after synthetic uploads. Existing vehicle images failed to load during browser inspection; this was outside the scoped payment-icon change and was not modified.

Screenshots are stored alongside this report. The icon-only change passed PHP syntax validation and the production asset build; existing Vite/Sass deprecation warnings remain.
