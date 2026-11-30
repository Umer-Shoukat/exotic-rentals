# Staging checkout verification — 2026-11-25

Target: https://stripe.echelonmotions.net/reservation/?vehicle=2286

## Findings and changes

- Vehicle 2286 had an empty `daily_rental_security_deposit`; its unrelated legacy `security_deposit` contained 1000. The payment module correctly refused to invent a payable deposit. The user explicitly approved setting the new refundable self-drive deposit to USD 1,000 on staging. Updated that vehicle only; legacy values and rental rates remain unchanged.
- Chauffeur Pay reached Stripe successfully during reproduction. Browser Back reproduced the first-step reset despite the earlier bridge change. The saved payment page navigated away while still loading, allowing the browser to replace the intermediate history entry. Updated the launcher to wait for window load and the next task before assigning the Stripe URL. Its one-time launch flag is still removed before navigation.
- Backed up the staging theme outside the public web directory, ran a staging dry run, then deployed with `npm run deploy:staging`. No production deployment or secret/configuration changes were performed.

## Actual staging browser checks

| Check | Outcome |
| --- | --- |
| Self-drive default due now | USD 1,000 deposit, USD 1,742 rental balance |
| Optional full-payment checkbox | USD 2,742 due, then toggled back to deposit-only |
| Required synthetic document uploads and details | Accepted; no real identity data used |
| Self-drive Pay | Opened real Stripe sandbox Checkout for USD 1,000 deposit |
| Browser Back | Saved payment review, same reference and amounts; no fresh form |
| Continue to Stripe | Reused the same Session; database shows one payment attempt |
| Sandbox Visa payment | Successful; reservation 2323 / ER-261124-VYH0JA confirmed |
| Database financial result | 100000 minor units received; 174200 rental balance; no payment exception |
| Signed success webhooks | checkout.session.completed and payment_intent.succeeded both done, no error |

The sandbox success used Stripe's test card and moved no live funds. Stripe account Adaptive Pricing presented PKR, while the Session and local accounting remained USD. Screenshot evidence is stored alongside this report.

The focused return-page regression now asserts that Stripe navigation waits until after load and a scheduled task. Payment amount regression checks, including 9,901 odd/even-cent splits, passed; PHP syntax validation and the production asset build passed. Existing build deprecation warnings remain.

Four other inspected staging cars (2063, 2048, 2030, 1995) also had blank new deposit fields. Their prices were not assigned without authorization; they continue to require their own configured self-drive deposit. This is intentional validation, not an availability/calendar failure.
