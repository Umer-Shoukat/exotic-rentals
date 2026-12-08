import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const fixture = fileURLToPath(new URL('./fixtures/return-page.php', import.meta.url));
const render = (scenario) => execFileSync(process.env.ECHELON_TEST_PHP || 'php', [fixture, scenario], { encoding: 'utf8' });
for (const scenario of ['launch', 'back', 'paid', 'processing', 'cancelled', 'failure', 'unsafe', 'unavailable', 'available_again']) {
  const html = render(scenario);
  assert.ok(!html.includes('<script>'), `${scenario} must not automatically launch Checkout`);
  if (['paid', 'processing', 'cancelled', 'unavailable'].includes(scenario)) assert.ok(!html.includes('Continue to Stripe'), `${scenario} must not offer another payment`);
  else assert.ok(html.includes('Continue to Stripe'), `${scenario} retains safe retry`);
  if (scenario === 'unavailable') {
    assert.ok(html.includes('This car is unavailable for your selected dates and times.'), 'Availability conflict is clearly explained');
    assert.ok(html.includes('Change car or dates') && html.includes('Return home'), 'Unavailable checkout offers useful alternatives');
  }
  if (scenario === 'available_again') assert.ok(!html.includes('<h1>This car is unavailable'), 'A cleared temporary conflict does not permanently block retry');
}
console.log('PASS: saved payment pages never auto-launch Stripe; unpaid retry remains available; paid, processing and cancelled bookings cannot pay again.');
