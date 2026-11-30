import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const fixture = fileURLToPath(new URL('./fixtures/return-page.php', import.meta.url));
const render = (scenario) => execFileSync(process.env.ECHELON_TEST_PHP || 'php', [fixture, scenario], { encoding: 'utf8' });
for (const scenario of ['launch', 'back', 'paid', 'processing', 'cancelled', 'failure', 'unsafe']) {
  const html = render(scenario);
  assert.ok(!html.includes('<script>'), `${scenario} must not automatically launch Checkout`);
  if (['paid', 'processing', 'cancelled'].includes(scenario)) assert.ok(!html.includes('Continue to Stripe'), `${scenario} must not offer another payment`);
  else assert.ok(html.includes('Continue to Stripe'), `${scenario} retains safe retry`);
}
console.log('PASS: saved payment pages never auto-launch Stripe; unpaid retry remains available; paid, processing and cancelled bookings cannot pay again.');
