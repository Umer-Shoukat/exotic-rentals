/** Currency minor units mirror the server-owned service payment policy. */
export function paymentAmounts(rentalTotal, service, depositMinor, payFull = false) {
  const rental = Math.round((Number(rentalTotal) + Number.EPSILON) * 100);
  if (!Number.isSafeInteger(rental) || rental < 50 || rental > 99999999) return null;
  let deposit = 0;
  let rentalPaid;
  if (service === 'self_drive') {
    deposit = Number(depositMinor);
    if (!Number.isSafeInteger(deposit) || deposit < 50 || deposit > 99999999) return null;
    rentalPaid = payFull ? rental : 0;
  } else if (service === 'chauffeur') {
    rentalPaid = Math.ceil(rental / 2);
  } else return null;
  const due = rentalPaid + deposit;
  if (due < 50 || due > 99999999) return null;
  return { rental, deposit, due, remaining: rental - rentalPaid };
}
