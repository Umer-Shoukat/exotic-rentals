# Agreed service payment rules and scope

Recorded: 2026-11-23. Status: implemented for new payment submissions; checkout remains disabled until explicitly configured. Existing quotes and Stripe Sessions keep their original terms.

This document is the source of truth for the service-specific payment amounts and overrides the earlier requirement to collect the full rental amount for every booking. Existing payment architecture and safeguards continue to apply.

## Amount definitions

- **Rental total (R):** the existing server-calculated estimated total, already confirmed as the payable rental price. Preserve the current rental pricing formula and add-on calculations.
- **Security deposit (D):** a separately editable vehicle meta field, fixed per booking for that car. It is refundable and applies only to self-drive bookings. It is charged through Checkout, not placed as a card authorization hold.
- A refundable security deposit is separate from the existing temporary inventory hold, which protects vehicle availability during Checkout.

## Confirmed payment rules

| Service / selection | Amount paid now | Rental balance remaining | Refundable deposit collected |
| --- | --- | --- | --- |
| Self-drive — default | D | R | D |
| Self-drive — optional full payment | R + D | 0 | D |
| Chauffeur | 50% of R | Remaining 50% of R | 0 |

### Self-drive

- Add a fixed refundable security-deposit amount to each car's editable vehicle metadata.
- By default, the customer pays only that car's security deposit to confirm the booking.
- Provide a clearly labelled checkbox, unchecked by default: **Pay the full rental amount now, plus the refundable security deposit.**
- Checking it changes the amount payable now to the rental total plus the security deposit. Unchecking it restores deposit-only payment.
- In either selection, the same deposit is separately identified as refundable; it is not rental revenue or a discount against the rental total.
- Explain any remaining rental balance without implying that deposit-only payment settles it. Collection timing/method for the self-drive rental balance has not been specified; do not invent or automate it.

### Chauffeur

- Show the full rental total for transparency.
- Collect only a 50% advance through this integration. There is no refundable security deposit for chauffeur bookings.
- Clearly show the amount due now and the remaining 50%, payable after completion of the service.
- Do not implement collection, scheduling, automatic charging, or reminders for the remaining 50% in this module.

## Booking and financial status

- Verified successful payment of the selected amount due now confirms the booking. Full rental settlement is not required for confirmation under these rules.
- Unpaid, declined, cancelled checkout, failed or processing payments leave the booking pending, subject to the existing cancellation and exception safeguards.
- Keep booking status, payment-attempt/provider status, rental balance and refundable-deposit amounts separate. A booking can be confirmed while a rental balance remains outstanding.
- Persist a server-owned snapshot of service, payment selection, rental total, security deposit, amount due now, amount received, rental balance remaining and currency, alongside the existing payment/booking audit references.
- Webhooks must verify the selected amount due now, rather than always expecting the full rental total. Successful retries must not duplicate the deposit or advance.
- Preserve the existing abandoned-checkout records, recovery history, signature checks, idempotency, inventory protection, reconciliation and confirmation-notification safeguards.
- Refundability does not authorize a new automatic refund workflow. Keep existing refund observation and operational handling; do not add automatic deposit refunds without a separately agreed trigger/policy.

## Strict change boundary

Only the following functional changes are in scope for the later implementation:

1. The per-car refundable security-deposit meta field.
2. The self-drive payment checkbox and service-specific amount breakdown/messages within the existing form.
3. Calculation, storage, Stripe amount verification and payment-facing displays needed to support these exact rules.
4. Focused regression checks proving both the new amounts and preservation of existing behavior.

Do not change unrelated functionality. Preserve the existing form steps, customer fields, vehicle/service selection, validation, rental rates and add-on formulas, date/duration logic, locations, private uploads, Stripe-hosted checkout, existing booking states, confirmation behavior, availability rules, failure/retry handling and payment administration except for the amount-specific additions required above. Do not refactor, rename or redesign unrelated code.

Do not retroactively recalculate or reinterpret existing bookings, quotes or Stripe Sessions. Their saved payment terms remain authoritative. A changed service/selection/quote must not silently mutate an already payable Session; retain the current safe reconciliation and replacement protections.

Before implementing, identify the exact affected code paths and record the expected changes against this scope. After implementing, record the changed files, validation results and any necessary deviations here. If a new requirement would expand the scope, explain it before making that change.

## Configuration and rounding policy

Do not guess monetary defaults or silently treat missing deposits as zero. The per-car deposit values and safe handling of existing cars without a configured deposit must be configured before enabling deposit-only checkout. Missing, invalid or below-minimum deposits block self-drive payment with a clear message. A zero-value deposit must not accidentally confirm an unpaid booking.

For a rental amount with an odd number of currency minor units, exact equal halves are impossible. The advance receives the odd cent (round up), and the balance is the rental total minus the advance, ensuring the two amounts equal the unchanged rental total.

## Change record

| Date | Action | Application behavior changed? |
| --- | --- | --- |
| 2026-11-23 | Recorded confirmed service payment rules, formulas and strict scope; updated project memory and architecture cross-reference. | No — documentation only. |
| 2026-11-23 | Implemented service-specific amounts and UI for new submissions; reused the existing self-drive deposit meta field; added schema v2 amount summaries and preserved legacy quotes/Sessions. | Yes — only the scoped service-payment additions. |

### Implementation scope recorded before completion

Affected paths: existing self-drive deposit field in `inc/acf-fields.php`; amount-only submission additions and email breakdown in `inc/reservations.php`; policy helpers in `inc/payments/terms.php`; additive request columns/migration in `repository.php`; saved amount/line-item integration in `service.php`; payment detail displays in `admin.php` and `rest-api.php`; existing form and its reservation JavaScript/SCSS; targeted payment tests. No SDK, webhook endpoint, inventory, refund workflow or unrelated form behavior changes are planned.

Implementation decisions: reuse `daily_rental_security_deposit`, fixed per booking; missing/invalid/below-Stripe-minimum deposits block self-drive payment with a clear explanation, with no invented defaults. For odd-cent chauffeur totals, round the advance up by one cent and subtract it from the remaining balance. Existing quote snapshots and Sessions retain their original payment terms.


### Verification and scope result

- 93 WordPress/MySQL/mocked-SDK regression and service-payment checks passed, including all original payment checks, three payment plans, missing/invalid deposits, separate Stripe line items, paid/balance persistence, replay safety, frozen deposit snapshots, legacy full-payment compatibility, schema upgrade preservation, and stale displayed rental-price detection during deposit-only checkout.
- Browser amount-policy tests passed, including 9,901 odd/even-cent chauffeur splits; enabled/disabled server-rendered forms and the admin list passed verification. The unchecked self-drive checkbox, fixed deposit metadata and summary markers are verified in the enabled form; the disabled form retains its original behavior.
- Production assets rebuilt; PHP/JavaScript syntax and whitespace checks passed. No real Stripe payment or live-site database change was performed during isolated testing.
- Changed paths are limited to the planned vehicle deposit definition, service-payment helpers and amount storage/integration/displays, existing reservation form JS/SCSS, schema-version gates, focused tests, rebuilt assets and documentation. No inventory policy, webhook endpoint/signature logic, refund automation, existing rental pricing formula, other customer fields, upload flow or unrelated feature was changed.
- No new monetary defaults were assigned to cars. Set **Vehicle Details → Add-ons & Policies → Self-Drive Refundable Security Deposit** for each car. The underlying existing meta key remains `daily_rental_security_deposit`; the other legacy `security_deposit` specs field remains untouched.
