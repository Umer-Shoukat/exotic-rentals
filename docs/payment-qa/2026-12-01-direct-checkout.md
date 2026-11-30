# Direct checkout staging acceptance — 2026-12-01

Deployed with `npm run deploy:staging` to stripe.echelonmotions.net only. Production was not modified. Ran `wp cache flush` successfully on staging; no active page-cache plugin, advanced-cache.php drop-in, or LiteSpeed purge class was present. Built assets use filemtime versioned URLs. No claim is made that an external CDN cache was purged.

## Deployed behavior

- Initial valid Pay submission uses the server redirect straight to Stripe. Removed the saved-page launch flag and automatic navigation script.
- Existing saved-payment page remains available after Stripe cancel/return and checkout-start errors. It does not automatically reopen Stripe, including old `checkout=1` URLs.
- Pay loading label, spinner, accessible status, repeat-submit guard and pageshow restoration are included. Payment amounts and provider verification are unchanged.

## Staging browser results

- Chauffeur: USD 1,800 rental / USD 900 advance reached Stripe directly, with no visible intermediate payment page.
- Stripe's back/cancel link returned to the same saved unpaid reference, ER-261130-QGOHZQ, with Continue to Stripe. Retry opened Stripe again.
- Self-drive: vehicle 2286 still showed USD 1,000 deposit due and the correct deposit-only explanation.
- Separate chauffeur sandbox payment ER-261130-R4FWGT completed successfully: confirmation displayed USD 900 received / USD 900 remaining.
- The loading label attribute and status element were present on the deployed form. The browser automation waited through navigation and missed the transient loading state, so no loading screenshot is claimed. Isolated handler state checks from implementation passed for valid submission, invalid submission, repeat submit prevention, pageshow reset and unchanged legacy submission.
- Unpaid QA Sessions were explicitly expired and reconciled after testing to release their inventory holds. Completed sandbox records are retained for audit.

Used synthetic example.test customers and Stripe's test Visa. No live funds were charged. Provider Adaptive Pricing may display PKR; accounting and booking amounts remain USD.

Screenshots alongside this report show the cancel/retry page, Stripe and final confirmation. This was a focused acceptance pass for the navigation/loading change, not a repeat of all historical payment exception cases.
