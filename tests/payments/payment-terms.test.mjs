import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
const source = await readFile(new URL('../../assets/src/js/modules/payment-terms.js', import.meta.url), 'utf8');
const { paymentAmounts } = await import(`data:text/javascript;base64,${Buffer.from(source).toString('base64')}`);
assert.deepEqual(paymentAmounts(1200, 'self_drive', 35050), { rental: 120000, deposit: 35050, due: 35050, remaining: 120000 });
assert.deepEqual(paymentAmounts(1200, 'self_drive', 35050, true), { rental: 120000, deposit: 35050, due: 155050, remaining: 0 });
assert.deepEqual(paymentAmounts(1200.01, 'chauffeur', 35050, true), { rental: 120001, deposit: 0, due: 60001, remaining: 60000 });
for (const deposit of ['', null, undefined, 0, -1, 49, 'invalid']) assert.equal(paymentAmounts(1200, 'self_drive', deposit), null);
assert.equal(paymentAmounts(1200, '', 35050), null);
assert.equal(paymentAmounts(0.50, 'chauffeur', 0), null);
assert.equal(paymentAmounts(999999.99, 'self_drive', 100, true), null);
for (let rental = 100; rental <= 10000; rental++) {
  const amounts = paymentAmounts(rental / 100, 'chauffeur', '');
  assert.equal(amounts.due + amounts.remaining, rental);
}
console.log('PASS: browser payment policy, invalid deposits, limits and 9,901 odd/even-cent splits.');
