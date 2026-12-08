# Availability feedback acceptance — 2026-12-06

Deployed to stripe.echelonmotions.net with `npm run deploy:staging`, after backing up the staging theme outside public_html. WordPress cache was flushed. Production was not modified.

## Scoped changes

- Saved payment pages now explain `vehicle_unavailable` with: “This car is unavailable for your selected dates and times.” The accompanying message tells the customer to choose different dates/another car or contact concierge. Other payment states retain their own messages.
- Retry failures persist their current safe exception code, so a later error is not mislabelled with an older availability failure.
- The existing date section now performs a debounced, read-only advisory availability check. The public POST endpoint validates inputs, rate-limits requests, returns only an availability boolean and uses the same confirmed-booking/active-hold predicates as checkout. It does not return customer details or reserve inventory.
- Client requests cancel obsolete work and ignore stale replies. Lookup failure is shown as unknown, not available. Results remain advisory; the final locked Pay check is unchanged.

No changes to form steps, rates, deposit/advance calculations, uploads, email behavior, Stripe navigation or booking allocation rules. The follow-up below intentionally adjusts the actions offered for unavailable selections.

## Verification

- Standalone endpoint checks passed: free inventory, confirmed conflict, active hold, New York to UTC conversion, malformed/array inputs, rate limit, infrastructure failure and disabled checkout.
- Saved-page regression passed, including the new unavailable heading and existing paid/processing/cancelled guards.
- Payment amount tests passed, including 9,901 odd/even-cent splits. Production build, PHP syntax and diff whitespace checks passed.
- Real staging endpoint returned `{ "available": false }` for vehicle 2286 on Dec 6 noon to Dec 7 noon, New York time, and `{ "available": true }` for Dec 8–9 noon. Invalid vehicle input returned HTTP 400.
- In Chrome, step 2 displayed the red unavailable notice for the conflicting selection. Changing dates in the calendar to Dec 8–9 updated the notice to available. Switching to self-drive retained the same inventory result.
- Existing booking ER-261206-HCGSBX now displays the clear unavailability heading and alert on its authorized saved-payment page.

Screenshot evidence is alongside this report. No new booking or Stripe payment was created for this acceptance pass.

## Follow-up: prevent unavailable checkout

At the user's request, a known conflict now prevents progression from the date step and blocks form submission if reached later. An in-flight check also keeps the user on the date step; unknown lookup failures still defer to the existing safe server check at Pay.

An unavailable saved booking now shows **Change car or dates** and **Return home**, without **Continue to Stripe**. Rendering rechecks the existing conflict predicates so a cleared temporary hold does not permanently remove retry.

Deployed the follow-up to staging and flushed WordPress cache. Actual Chrome checks passed:

- A conflicting Dec 6–7 selection remained on **When & Where** after Continue; **Your Information** stayed hidden.
- Changing the calendar selection to free Dec 8–9 dates allowed normal progression to **Your Information**.
- Booking ER-261206-HCGSBX displayed the unavailable heading and alternative actions, with zero Stripe retry buttons.

Saved-page regression also covers unavailable actions and restored retry after a temporary conflict clears. The frontend validation checks passed for checking/unavailable/available/unknown states. No test booking or charge was created.
