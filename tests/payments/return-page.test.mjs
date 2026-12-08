import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const fixture = fileURLToPath(new URL('./fixtures/return-page.php', import.meta.url));
const render = (scenario) => execFileSync(process.env.ECHELON_TEST_PHP || 'php', [fixture, scenario], { encoding: 'utf8' });
for (const scenario of ['launch', 'back', 'unpaid_terms', 'paid', 'paid_terms', 'paid_unconfirmed', 'paid_cancelled', 'processing', 'cancelled', 'failure', 'unsafe', 'unavailable', 'available_again']) {
  const html = render(scenario);
  assert.ok(!html.includes('<script>'), `${scenario} must not automatically launch Checkout`);
  if (['paid', 'paid_terms', 'paid_unconfirmed', 'paid_cancelled', 'processing', 'cancelled', 'unavailable'].includes(scenario)) assert.ok(!html.includes('Continue to Stripe'), `${scenario} must not offer another payment`);
  else assert.ok(html.includes('Continue to Stripe'), `${scenario} retains safe retry`);
  if (scenario === 'unavailable') {
    assert.ok(html.includes('This car is unavailable for your selected dates and times.'), 'Availability conflict is clearly explained');
    assert.ok(html.includes('Change car or dates') && html.includes('Return home'), 'Unavailable checkout offers useful alternatives');
  }
  if (scenario === 'available_again') assert.ok(!html.includes('<h1>This car is unavailable'), 'A cleared temporary conflict does not permanently block retry');
  if (['paid', 'paid_terms'].includes(scenario)) {
    assert.ok(html.includes('Thank you. Your journey is booked.') && html.includes('What happens next'), 'Confirmed payment shows thank-you page and next steps');
    assert.ok(html.includes('Manhattan') && html.includes('JFK Airport') && html.includes('America/New_York'), 'Booking schedule and locations are shown');
    assert.ok(!html.includes('private@example.test') && !html.includes('555-0100'), 'Customer contact data is not duplicated on the summary');
    assert.ok(html.includes('&lt;script&gt;'), 'Saved booking text is escaped');
    if (scenario === 'paid_terms') assert.ok(html.includes('Remaining rental balance') && html.includes('50% advance'), 'Saved financial terms remain visible');
    else assert.ok(!html.includes('Remaining rental balance'), 'Legacy records are not assigned new balance terms');
  } else {
    assert.ok(!html.includes('Your journey is booked.'), `${scenario} cannot display confirmed-success content`);
    assert.ok(html.includes('payment-status__actions') && html.includes('Check payment status') && html.includes('Return home'), `${scenario} retains status and home actions`);
    if (scenario === 'unpaid_terms') assert.ok(html.includes('USD 0.00') && html.includes('USD 200.00') && html.includes('50% advance'), 'Unpaid view preserves saved amounts and terms without claiming money received');
  }
}
console.log('PASS: saved payment pages never auto-launch Stripe; unpaid retry remains available; paid, processing and cancelled bookings cannot pay again.');
