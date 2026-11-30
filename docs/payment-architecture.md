# Stripe payment architecture — proposal

**Payment amount update — 2026-11-23:** [Service payment rules](payment-rules.md) supersede the full-payment-for-all amounts below: self-drive defaults to a refundable per-car deposit, optionally rental plus deposit; chauffeur collects a 50% advance with no deposit. This update is documentation only; existing implementation references describe the prior full-payment baseline. All unrelated behavior and payment safeguards remain in scope for preservation.

Date: 2026-11-22. Status: implemented following the user’s instruction to proceed. Checkout remains disabled by default pending Stripe configuration and real sandbox acceptance. See `payment-operations.md` for deployment and recovery.

Confirmed decisions: Stripe-hosted Checkout using Checkout Sessions; collect the full booking amount. Payment starts immediately from the completed booking form: show supported methods, change the final button to Pay, validate/save server-side, then redirect to Stripe. Verified payment automatically confirms the booking. The existing estimated total is the payable price. Stripe-aligned inventory holds are accepted; use 30 minutes as the implementation baseline.

## Objective and existing behavior

Add payment capabilities within the theme, preserving the current reservation form with the explicitly agreed checkout and automatic-confirmation additions. Avoid a second plugin deployment.

The form posts to `echelon_handle_reservation_submission()` in `inc/reservations.php`. That handler validates inputs, calculates an estimated total on the server, uses a transient submission guard, creates a reservation and private uploads, writes metadata, sends received emails, then redirects and exits. WordPress insert/save hooks occur before all reservation metadata is written; they are not a reliable signal that submission has fully completed. There is currently no explicit post-submission domain hook.

Admin status changes are handled by `echelon_save_reservation_status()`. Availability checks consider confirmed reservations. Reservation status and financial state represent different facts and must remain independent.

## Agreed checkout boundary and recommended flow

The user explicitly authorized changing the final button to Pay, showing payment methods beside it, and sending the customer to Stripe-hosted Checkout immediately after a valid form submission. This supersedes the earlier after-admin-review recommendation and the prohibition on changing the final submission redirect. Preserve all existing fields, steps, validation, pricing calculations, document handling, and unrelated behavior.

1. Customer completes the existing form. Show the full payable amount and supported payment-method indicators next to Pay. These indicators are informational; actual method selection happens on Stripe. Do not display a method unless enabled and eligible for the configured account/currency; dynamic wallets can also depend on device and customer eligibility.
2. The existing handler performs validation, server pricing, persistence, and private uploads. Add a narrow post-persistence payment handoff before its final redirect. Do not use early post-insert/save hooks to start payment.
3. The module snapshots the server-calculated full amount/currency and atomically claims the local checkout operation. Create or reuse a Stripe Checkout Session using its durable idempotency key, associate the Session/PaymentIntent with the reservation, then issue a 303 redirect to the trusted Stripe checkout URL. Keep the legacy path when payments are disabled.
4. Customer selects a payment method and pays on Stripe. Success returns to a payment-status view; cancellation returns to a secure retry/review view without resubmitting uploads or creating a duplicate booking. Exact recovery UI remains to be designed.
5. Verified webhooks and server reconciliation record paid/processing/failed state. The browser return is not payment proof. A return before webhook delivery shows processing while verification completes.

The reservation remains pending during unpaid/failed/processing checkout. Verified successful payment automatically transitions it to confirmed. Store exact Stripe Session/PaymentIntent states separately; do not replace the existing booking status vocabulary with provider values. Use a shared idempotent confirmation service for webhook and server reconciliation, protected by the shared vehicle lock, and emit confirmation notifications once. Do not call the admin POST handler from a webhook; its nonce/user checks are specific to interactive admin requests.

Confirmed: the current server-calculated estimated total is the payable booking price. Preserve the existing formula, snapshot the result in currency minor units, and show the amount due clearly at checkout. Do not duplicate pricing logic, accept browser totals, or add taxes/fees/unpriced extras without an explicit policy. Align payment-facing copy with a payable total rather than implying another quotation is needed.

A Stripe creation failure must preserve the reservation and private uploads and offer a secure retry. A timeout is an uncertain operation to reconcile, not a reason to create another payment. Payment-specific notifications are additive; existing received emails must not imply paid/confirmed status, and any wording change needs to be identified explicitly before coding.

## Inventory policy required before production

Immediate payment and Stripe-aligned inventory holds are confirmed. Use a 30-minute hold and Checkout expiry as the implementation baseline, owned by the payment module before redirecting to Stripe. Serialize acquisition by vehicle, check existing confirmed reservations and active payment holds, then persist the hold atomically. Define a consistent lock order and bounded lock wait; do not hold a database transaction open while calling Stripe.

A hold must remain effective while the customer can still pay or an asynchronous payment is processing. Releasing a local hold without expiring/reconciling its Stripe Session permits late payment and double-selling. Restrict the initial release to immediate payment methods if long asynchronous holds are unacceptable. Verified successful payment converts its own valid hold into a confirmed booking under the same allocation lock. Admin confirmation must observe active holds. A delayed webhook must not lose inventory merely because its local timer elapsed; verify provider state before release. Late success with genuinely conflicting allocation is a paid operational exception requiring resolution, not permission to double-book.

Existing admin confirmation does not read payment holds and its current check is not atomic. Therefore a hold confined to the module cannot by itself guarantee inventory safety against admin confirmation. A narrow shared availability check/locking seam would be required for that guarantee; it is a targeted integration required by the confirmed immediate-payment and automatic-confirmation behavior. Preserve unrelated admin rules and add shared lock/hold awareness. Do not launch until checkout and admin allocation participate in the same concurrency strategy.

## Code ownership

Implemented module layout:

```text
inc/payments/
  bootstrap.php          # feature gate, dependency loading, hook registration
  settings.php           # environment configuration and non-secret settings
  service.php            # request creation, lifecycle rules, reconciliation
  repository.php         # payment/event/outbox storage and atomic claims
  stripe-gateway.php     # official Stripe PHP SDK boundary
  rest-api.php           # narrow payment/status/webhook endpoints
  webhooks.php           # signature verification and durable event intake
  jobs.php               # event processing, retries, reconciliation, alerts
  admin.php              # separate reservation payment panel/actions
```

Use existing Echelon naming conventions and small focused modules; avoid a generic multi-provider framework. Add a single bootstrap include to `functions.php` in the implementation phase. Package production SDK dependencies with the theme, using an isolated/prefixed dependency build if needed to prevent collisions with other WordPress plugins. No Composer execution should be required on the production server.

## Stripe UI/API decision

- Confirmed: use Stripe-hosted Checkout and the Checkout Sessions API for a one-time payment of the full approved booking amount.
- The payment module creates or resumes a Session server-side and directs the customer to its Stripe-hosted URL from the validated booking submission, with a separate secure retry entry point. No on-site card fields or Stripe Elements are needed.
- Our server must never receive card numbers or CVC. Do not implement booking deposits, security holds, or a separate authorization/capture flow as the initial payment model.
- After payment, the return page reports verified financial status and verified payment triggers booking confirmation through the shared handler. The final valid-submission redirect now goes to Stripe when payments are enabled; payment success/cancel views must preserve the saved booking for recovery.

References: [Stripe integration options](https://docs.stripe.com/payments/checkout), [API comparison](https://docs.stripe.com/payments/checkout-sessions-and-payment-intents-comparison).

## Data and concurrency

Keep existing reservation storage unchanged. Use versioned, indexed custom tables for financial records rather than extending the booking postmeta model into an event ledger:

- Payment requests: reservation ID, purpose, immutable approved amount in integer currency minor units, currency, environment/account scope, quote revision, lifecycle status, timestamps, optional expiry, and hashed access token.
- Payment attempts: request ID, local operation UUID, Stripe Session/PaymentIntent IDs, durable idempotency key, provider state, and reconciliation metadata. Enforce provider ID uniqueness within account/environment and serialize active attempts for each request.
- Webhook inbox: unique account/environment/event ID, object ID, event type, processing status, lease/retry timestamps, and bounded diagnostic data. Index due work and object lookups; define retention without storing unnecessary customer data.
- Outbox: unique business notification/action key and retry state for recoverable side effects. Refund operations need durable records and idempotency as well; record captured/refunded amounts separately from request lifecycle.

Use InnoDB transactions for local financial state and outbox changes; never hold a database transaction open during a Stripe network call. Claim work atomically, persist an operation key before contacting Stripe, then finalize or reconcile. Stripe idempotency does not replace durable local duplicate protection: keys can be pruned after at least 24 hours. Resolve uncertain operations before creating replacements. Do not depend on the existing form transient for financial idempotency.

Scope records to the WordPress site and Stripe account/environment. Multi-organization payments and Stripe Connect are not assumed; introduce explicit organization/account boundaries before offering that product capability.

## APIs and lifecycle

Use a versioned REST namespace such as `echelon-payments/v1`:

- Admin create/revoke request and refund operations: authenticated WordPress capability checks and CSRF protection; refunds only when policy and scope are agreed.
- Customer initialize/resume and status endpoints: scoped, expiring high-entropy credentials, rate limits, eligibility checks, and minimal responses. A public reservation reference or WordPress guest nonce alone is not authorization.
- Stripe webhook endpoint: publicly reachable HTTPS, authenticated by Stripe signature over the exact raw request body, with timestamp tolerance and environment/account validation.

Financial lifecycle includes payable, processing, paid, expired, and cancelled request states, with attempt failures/retries tracked separately. Authorization and capture need additional explicit states only if that model is selected. Refunds and disputes are separate financial facts; a failed later attempt must not overwrite an earlier successful payment.

Browser return URLs display status; they cannot mark a request paid. Verified provider state must match the expected object, account/environment, amount, currency, and local request. Verified payment success updates `_echelon_status` to `confirmed` once through the shared inventory-aware confirmation handler; unrelated failures cannot downgrade it. Booking cancellation does not imply an automatic refund.

## Exception handling and abandoned checkout records — confirmed scope

Persist the completed valid booking and checkout operation before redirecting to Stripe, so customers who never return remain traceable. An abandoned cart means a submitted booking whose checkout was not completed; capturing partially typed forms before submission is outside this scope and would require additional form behavior and a separate retention decision.

Track three independent dimensions: existing reservation approval; financial state (unpaid, processing, paid, refunded totals, disputes); and checkout engagement (created, checkout open, returned without payment, expired, abandonment suspected, abandoned, recovered). Record the evidence/source and UTC timestamp for every transition. Abandonment is a derived operational classification, not a Stripe payment status and not a financial failure.

| Scenario | Database record and recovery |
| --- | --- |
| Customer returns via cancel URL | Record an authenticated return-without-payment observation; verify Stripe status before offering resume. Do not mark paid attempts cancelled or assume the Session cannot still be paid. |
| Customer closes tab or loses connection | There is no reliable close-tab webhook. Reconcile stale open checkouts, use a configurable inactivity threshold for suspected abandonment, and classify abandoned only after verifying no paid/processing attempt and provider expiry. |
| Session expires | Process `checkout.session.expired`, reconcile payment/hold state, and mark that Session expired. An older expired Session must not mark a newer active checkout abandoned. |
| Card declined, insufficient funds, invalid payment details, or blocked payment | Store available safe provider error/decline codes and each observable failed payment operation; Checkout handles customer correction. Keep the request unpaid and retryable where appropriate. A decline does not terminate an otherwise open Session. |
| Authentication required, failed, or interrupted | Persist provider-observable action/failure state; allow Checkout to manage authentication. Do not assume every UI interaction produces a webhook or that unavailable issuer reasons can be inferred. |
| Asynchronous payment pending/succeeds/fails | Record processing until verified final outcome; handle `checkout.session.async_payment_succeeded` / `checkout.session.async_payment_failed` if those methods are enabled. Processing payments must not become abandoned merely due to elapsed time. |
| Session creation fails due to invalid configuration/input | Preserve the saved booking, record a categorized setup failure, show a safe message, and alert the administrator. Do not repeatedly retry permanent configuration errors. |
| Stripe timeout, connection error, rate limit, or service outage | Record retryable or uncertain outcome; bounded backoff and reconcile using the saved operation identity. Never blindly create a replacement that could produce a second charge. |
| Local persistence failure | Before provider creation: fail closed without redirect/charge and report save failure. After a possible provider success: reconcile the durable operation; alerts and webhook retry must recover the missing association. Never claim a payment is safely tracked when persistence failed. |
| Duplicate clicks, retries, or webhook delivery | Atomically claim the operation and deduplicate events/side effects. Reuse an eligible Session and retain prior failures; do not create another booking on checkout retry. |
| Invalid webhook, delayed event, or worker failure | Reject invalid signatures, retry durable-intake failures, and reconcile delayed/reordered events. Record worker errors with retry/dead-letter status and expose operational alerts. |
| Inventory disappears, amount mismatch, or payment succeeds after local expiry/cancellation | Record verified money movement and an operational exception requiring resolution; do not pretend payment failed or automatically allocate an unavailable vehicle. Release holds only under the agreed provider-aware policy. |
| Refund or dispute occurs | Record the provider outcome, amounts, reason and references independently of the original success. Observe dashboard-initiated changes too; creating automatic refunds still depends on the agreed policy. |

Subscribe to Session completion/expiry and relevant PaymentIntent/Charge failures as well as supported asynchronous outcomes. Store a history of observable failed charge operations even when Stripe reuses a PaymentIntent for retries; local Session attempts alone do not represent every card attempt. Deduplicate overlapping events by provider operation IDs while retaining event provenance. Never classify a Session completed event as paid without checking its payment status.

### Complete record and admin visibility

Use the existing reservation as the authoritative source for submitted customer name, email/phone where supplied, vehicle, dates/times, locations, service, options, and private document references. Preserve a minimal immutable quote snapshot (line items, amount, currency, pricing revision) for financial audit. Keep sensitive licence/insurance documents in their current private storage; do not copy their contents into a cart or Stripe metadata.

Payment records retain local request/attempt IDs; Stripe account/environment, Session, PaymentIntent and observable Charge IDs; payment method type where available; safe normalized failure category and provider error/decline code; retryability; created/submitted/checkout-started/failed/expired/paid/recovered timestamps; checkout expiry; and an ordered audit trail of provider events, reconciliation, returns and admin actions. Missing contact or failure information must remain explicitly unavailable, never fabricated. Do not store PAN, CVC, access tokens, client secrets, or unrestricted raw provider payloads as “complete information.”

Add a module-owned admin list for unpaid, failed, expired, abandoned, processing, recovered and paid checkouts with filters, indexed cursor pagination, booking links, amounts and safe failure explanations. A detail timeline shows all attempts, not just the latest outcome. Restrict access by WordPress capabilities; mask sensitive fields and define retention/anonymization and document cleanup together with reservation retention. Retaining financial records must not depend on a reservation post never being deleted.

Secure recovery must recheck unpaid status, current availability, hold validity, quote validity, and the existing provider Session before resuming or replacing it. Do not automatically reuse an expired quote, lost inventory, or the previous hold. Preserve prior abandonment history and mark recovery after verified payment rather than deleting the old state. Disable Stripe automatic recovery links initially unless they are routed through an agreed revalidation strategy: a newly recovered Session must not bypass local inventory checks. Automated recovery emails are a separate delivery/consent decision and are not enabled merely by collecting abandoned-checkout records.

References: [Stripe abandoned checkout guidance](https://docs.stripe.com/payments/checkout/abandoned-carts), [Stripe event types](https://docs.stripe.com/api/events/types), [Stripe declines](https://docs.stripe.com/declines).

## Webhooks and background work

Verify signatures before accepting events. Persist each supported event durably, then acknowledge promptly. Return a retriable failure when durable intake fails. Duplicate deliveries can be acknowledged after confirming durable ownership; unsupported valid events can be ignored explicitly.

Workers process inbox events with leases, bounded backoff, and recoverable failure states. Reconcile current Stripe object state when events arrive out of order; serialize changes per payment request. Apply financial updates and enqueue side effects transactionally. Notification delivery must tolerate crash recovery and use deduplication where supported.

Choose event subscriptions after choosing the Stripe API: session completion alone does not imply funds were received for every payment method. Handle asynchronous success/failure, expiry, and the relevant payment/refund/dispute events for the approved scope.

Use a server-driven WP-CLI worker/scheduled runner for the module's database queue; traffic-triggered WP-Cron alone is insufficient for reliable financial processing. Define deployment ownership of scheduling and alert on stalled workers, old unprocessed events, mismatched amounts, and uncertain Stripe operations. Periodically reconcile pending/uncertain records in bounded batches using indexed cursor pagination.

References: [Stripe webhooks](https://docs.stripe.com/webhooks), [idempotent requests](https://docs.stripe.com/api/idempotent_requests).

## Risks and operating requirements

- Pending reservations do not reserve inventory. Immediate checkout requires the inventory policy above; the existing confirmation check is not an atomic inventory lock. No payment or admin path may claim race-free booking guarantees without a shared concurrency strategy.
- Theme switching disables these endpoints and workers. Accept this coupling explicitly for the requested theme-only delivery model, keep the theme active during operations, and provide a reconciliation/recovery runbook. Never delete payment records on theme switch or ordinary updates.
- Secrets belong in environment variables or deployment-managed WordPress configuration outside the theme. Separate test/live configuration, pin a stable Stripe API version and SDK, and redact tokens, client secrets, and personal data from diagnostics.
- Theme-only deployment still requires database migrations, HTTPS/webhook setup, external secrets, and a dependable scheduled runner. Use idempotent versioned migrations, not activation hooks that miss ordinary theme updates.
- Use correlation IDs, reservation/payment IDs, and provider IDs in structured logs. Exclude license/insurance documents and unrelated booking PII from Stripe metadata and webhook storage.

## Final backend readiness review — 2026-11-22

Architecture is sufficient to start a disabled foundation, but the following items must be settled or explicitly implemented before enabling customer payments. This is a source/configuration review, not a runtime or production infrastructure certification.

### Business decisions affecting implementation

- Decided: verified payment automatically confirms the booking. Implement shared allocation locking and exactly-once business effects; keep technical failures and manual cancellation from silently being undone by replayed old events.
- Decided: the existing estimated total is the payable price, with no new pricing rules. Confirm the charge currency; disclose any separately handled extras without silently changing the charge. Existing unlimited mileage requests and out-of-state travel do not currently add a quoted charge.
- Decided: Stripe-aligned hold duration is acceptable; use 30 minutes for implementation. Eligible methods remain to be configured; recommend cards and eligible card wallets for the first release. Stripe timed Session expiry accepts 30 minutes to 24 hours. Do not release inventory on the local timer alone.
- Define cancellation/refund authority, late-success handling, abandonment/retention periods, and receipt versus booking-confirmation wording. Refund observation is required even if refund creation initially occurs only in Stripe Dashboard.

### Targeted code safeguards

- The submission transient uses a non-atomic read then write and does not map a token to an existing reservation. Payment-level idempotency alone cannot prevent two simultaneously created reservations from producing two payments. Add an atomic database-backed submission claim and durable reservation mapping, preserving the submitted form shape. Track claim/completion/retry states so upload/save failure and process crashes do not permanently trap customers. A different token from another tab still requires the shared inventory policy; do not deduplicate unrelated bookings merely by matching email/dates.
- Reservation metadata is currently written without checking persistence outcomes. Before Checkout creation, verify required reservation/quote/document references are durably saved and create the payment record successfully. Distinguish unchanged meta from failed writes; `update_post_meta()` returning false alone is not a sufficient error test. Handle file/database partial failures with explicit compensation/recovery.
- Add the narrow checkout hook only after full persistence. Define how existing received emails interact with payment-start failures; email delivery failure must not cause booking or charge duplication. Payment completion, booking confirmation and receipts must remain distinct.
- Availability checks must cover final submit and recovery as well as the agreed admin integration. Use a persistent vehicle lock row or another verified cross-process lock shared by all allocating paths; a transaction plus an overlap query alone does not prevent competing inserts. Specify interval boundaries, turnaround buffers, site timezone/DST behavior, and conversion to UTC instants for payment-owned holds.
- Keep existing pricing ownership, but normalize its output deterministically to supported currency minor units, with explicit rounding and provider amount limits. Confirm browser displayed quote and server quote match; if a price changes while the form is open, require review rather than silently charging a different amount. Freeze Session amounts and invalidate/reconcile earlier sessions before revisions become payable.
- Correlate provider objects using a durable operation ID in Session and PaymentIntent metadata. Webhooks may arrive before the API response is saved; securely match and reconcile such events instead of discarding them or trusting arbitrary metadata as authorization.
- Scope new payment/refund/export privileges explicitly; existing reservations use standard post capabilities. Do not grant financial actions to every role capable of editing posts. Protect state-changing retry/cancel endpoints against CSRF and token replay, redact URL tokens, and set private/no-store and referrer controls on customer payment/status pages.
- Rate-limit checkout creation, retries, uploads and active holds to deter card testing, storage abuse and inventory starvation. Use per-operation/customer/site bounds in addition to IP controls; a WordPress nonce or honeypot alone is not anti-abuse protection.
- Define payments-disabled versus provider-unavailable behavior. Disabled payments may retain the legacy flow; enabled payments with a provider failure must show saved-unpaid/retry status, never silently claim checkout success or fall back to an apparently completed booking.

### Deployment and evidence required

- Verify actual web and CLI PHP versions/extensions and official SDK support; the current shell resolves PHP under a `php@7.4` path, which does not establish the site's runtime. Composer is available in this shell; WP-CLI is not on its PATH. Resolve worker execution and dependency compatibility in the real environment before implementation choices rely on them.
- Verify MySQL/InnoDB transaction support and isolation, migration/backfill strategy, database backups, production HTTPS, publicly reachable webhook routing, raw-body preservation through security middleware, and cache exclusions for per-customer responses and the form's nonce/submission token.
- Configure API/webhook secrets outside the theme, a stable pinned provider API version, test/live separation and secret rotation. Provision scheduled workers, health monitoring, reconciliation alerts and a documented replay procedure.
- Deploy backward-compatible schema changes and use a feature gate that stops new checkouts while continuing webhook processing, reconciliation and outstanding payment recovery. A rollback must not disable handling of money already in flight.
- Execute concurrent duplicate-submit and same-vehicle tests, crash/timeout injection around provider calls, webhook-before-response, reordered events, price revision, cancel-versus-success races, SDK collision checks, and booking regression tests. Source review and lint alone cannot validate payment correctness.

References: [Stripe Session expiry and limited inventory](https://docs.stripe.com/payments/checkout/managing-limited-inventory.md?ui=full-page), [Stripe fulfillment and concurrency](https://docs.stripe.com/checkout/fulfillment.md?ui=full-page).

## Implementation sequence and validation

1. Configure currency and eligible methods; define refunds, retention, success/cancel recovery and notification wording. Immediate hosted Checkout, full existing payable total, automatic confirmation on verified success and Stripe-aligned holds are decided.
2. Add disabled-by-default module bootstrap, packaged SDK, configuration validation, migrations, and repositories.
3. Add payment service, the post-persistence checkout handoff, Pay button and supported-method display, secure retry/return entry points, and separate admin payment visibility. Add agreed availability seams before enabling payment.
4. Add webhook intake, workers, notifications as agreed, reconciliation, exception categorization, abandoned-checkout admin records/timelines, and secure recovery.
5. Test duplicate requests, concurrent attempts, API timeout recovery, invalid signatures, duplicate/reordered webhooks, asynchronous outcomes, expired links, amount mismatches, partial refunds if supported, and cancellation/payment races in Stripe test mode. Verify preserved booking fields, steps, validation, pricing, uploads, received emails, disabled-module legacy redirects, and admin behavior; test the explicitly changed Pay handoff and method display, inventory contention, and saved-booking retry.
6. Verify declined/authentication-failed payments, cancel returns, closed-browser expiry, failure then successful retry within one Session, processing beyond abandonment thresholds, old Session expiry after a new checkout starts, late success, and abandoned-checkout recovery without duplicate bookings/charges.
7. Configure production secrets, webhook subscriptions and scheduling; enable only after end-to-end review.

Implementation includes the theme module, scoped official SDK, durable storage, shared inventory locking, checkout handoff, verified webhook processing, recovery/status page, admin payment history, and operational documentation. Automated verification: 55 isolated WordPress/MySQL/API/webhook checks, enabled/disabled form rendering, PHP lint and the production Vite build. Real Stripe sandbox payment and production infrastructure acceptance remain required.
