<?php
/** Extends the real WordPress/MySQL + mocked SDK suite; no bank/API calls. */
require __DIR__ . '/gateway.php';
$vehicle = wp_insert_post(['post_type' => 'fleet_vehicle', 'post_status' => 'publish', 'post_title' => 'Deposit policy test']);
update_post_meta($vehicle, 'daily_rental_security_deposit', '350.50');
$deposit = echelon_payments_terms(1200, 'self_drive', $vehicle);
$full = echelon_payments_terms(1200, 'self_drive', $vehicle, true);
$advance = echelon_payments_terms('1200.01', 'chauffeur', $vehicle, true);
check($deposit['amount_due_now_minor'] === 35050 && $deposit['rental_balance_after_payment_minor'] === 120000, 'self-drive defaults to fixed per-car deposit with all rental fees outstanding');
check($full['amount_due_now_minor'] === 155050 && $full['rental_balance_after_payment_minor'] === 0, 'optional self-drive full payment includes rental plus separate deposit');
check($advance['amount_due_now_minor'] === 60001 && $advance['rental_balance_after_payment_minor'] === 60000 && $advance['security_deposit_minor'] === 0, 'chauffeur rounds advance up one cent and charges no security deposit');
check($advance['rental_paid_now_minor'] + $advance['rental_balance_after_payment_minor'] === $advance['rental_total_minor'], 'advance rounding conserves the unchanged rental total');
$missing = wp_insert_post(['post_type' => 'fleet_vehicle', 'post_status' => 'publish', 'post_title' => 'Missing deposit test']);
foreach (['', 0, -10, 'invalid', '0.49'] as $value) {
    update_post_meta($missing, 'daily_rental_security_deposit', $value);
    try { echelon_payments_terms(1200, 'self_drive', $missing); check(false, 'invalid deposit blocks payment'); }
    catch (RuntimeException $e) { check(in_array($e->getMessage(), ['security_deposit_missing', 'security_deposit_invalid'], true), 'missing/invalid deposit blocks payment instead of using zero'); }
}
update_post_meta($missing, 'security_deposit', 9999);
try { echelon_payments_vehicle_deposit($missing); check(false, 'unrelated legacy field is not a payment fallback'); }
catch (RuntimeException $e) { check(true, 'unrelated legacy specification field is not used as a deposit fallback'); }
check(echelon_payments_terms(1200, 'chauffeur', $missing)['amount_due_now_minor'] === 60000, 'chauffeur payment does not require a configured security deposit');
function terms_booking($service, $full, $deposit_value = 350.50) {
    global $data;
    $v = wp_insert_post(['post_type' => 'fleet_vehicle', 'post_status' => 'publish', 'post_title' => 'Service checkout fixture']);
    update_post_meta($v, 'daily_rental_security_deposit', $deposit_value);
    update_post_meta($v, 'price_per_hour', 400);
    update_post_meta($v, 'daily_rental_price', 1200);
    $id = echelon_payments_claim_submission(wp_generate_uuid4());
    $booking = wp_insert_post(['post_type' => 'rental_reservation', 'post_status' => 'publish', 'post_title' => 'New service payment fixture']);
    $d = $data;
    $d['vehicle_id'] = $v; $d['rental_service'] = $service;
    $d['billing_type'] = $service === 'self_drive' ? 'daily' : 'hourly';
    $d['unit_rate'] = $service === 'self_drive' ? 1200 : 400;
    $d['estimated_total'] = 1200;
    $d['duration_hours'] = $service === 'self_drive' ? 24 : 3;
    $d['return_date'] = $service === 'self_drive' ? '2030-02-02' : '2030-02-01';
    $d['return_time'] = $service === 'self_drive' ? '10:00' : '13:00';
    $d['status'] = 'pending';
    $d['pickup_at'] = $d['pickup_date'] . ' ' . $d['pickup_time'] . ':00';
    $d['return_at'] = $d['return_date'] . ' ' . $d['return_time'] . ':00';
    $d['payment_terms'] = echelon_payments_terms($d['estimated_total'], $service, $v, $full);
    foreach ($d as $key => $value) update_post_meta($booking, '_echelon_' . $key, $value);
    return echelon_payments_complete_submission($id, $booking, $d);
}
foreach ([['self_drive', false, 35050, 120000, 1], ['self_drive', true, 155050, 0, 2], ['chauffeur', false, 60000, 60000, 1]] as [$service, $pay_full, $due, $balance, $line_count]) {
    $p = terms_booking($service, $pay_full);
    check((int) $p->amount === $due && (int) $p->rental_total === 120000 && (int) $p->received_amount === 0 && (int) $p->rental_balance === 120000, 'new booking snapshots amount due and unpaid rental separately: ' . $p->payment_plan);
    echelon_payments_start($p->id);
    $p = echelon_payments_get($p->id); $a = echelon_payments_attempt($p->active_attempt);
    $params = json_decode($a->params, true);
    check(count($params['line_items']) === $line_count && (int) $http->sessions[$a->session_id]['amount_total'] === $due, 'Stripe line items charge only selected amount: ' . $p->payment_plan);
    if ($service === 'self_drive') {
        check(strpos(end($params['line_items'])['price_data']['product_data']['name'], 'Refundable security deposit') === 0, 'Stripe identifies refundable deposit separately');
    }
    $http->sessions[$a->session_id]['status'] = 'complete'; $http->sessions[$a->session_id]['payment_status'] = 'paid';
    echelon_payments_reconcile($p->id);
    $p = echelon_payments_get($p->id);
    check($p->state === 'paid' && get_post_meta($p->reservation_id, '_echelon_status', true) === 'confirmed', 'selected payment confirms booking without requiring rental settlement: ' . $p->payment_plan);
    check((int) $p->received_amount === $due && (int) $p->rental_balance === $balance, 'verified payment records received amount and correct outstanding rental: ' . $p->payment_plan);
    echelon_payments_reconcile($p->id);
    check((int) echelon_payments_get($p->id)->received_amount === $due, 'repeated webhook verification never double-counts selected payment');
    $lines = echelon_payments_terms_lines($p);
    check(isset($lines['Remaining rental balance']) && isset($lines['Payment terms']), 'customer/admin/email payment breakdown includes outstanding balance');
}
// Changing a vehicle deposit must not mutate an already created quote or Session.
$frozen = terms_booking('self_drive', false, 200);
echelon_payments_start($frozen->id);
$frozen = echelon_payments_get($frozen->id); $old_attempt = echelon_payments_attempt($frozen->active_attempt);
$old_params = $old_attempt->params;
update_post_meta($frozen->vehicle_id, 'daily_rental_security_deposit', 900);
echelon_payments_start($frozen->id);
check((int) echelon_payments_get($frozen->id)->amount === 20000 && echelon_payments_attempt($old_attempt->id)->params === $old_params, 'existing quote/Session retains its original deposit after vehicle changes');
$legacy = payable_fixture();
check(echelon_payments_saved_terms($legacy) === null && echelon_payments_terms_lines($legacy) === [], 'legacy payment snapshots are not reinterpreted with new service rules');
echelon_payments_start($legacy->id);
$legacy = echelon_payments_get($legacy->id);
check((int) $http->sessions[echelon_payments_attempt($legacy->active_attempt)->session_id]['amount_total'] === 120000, 'existing legacy chauffeur checkout keeps its full-payment amount');
$legacy_before = echelon_payments_get($legacy->id);
$legacy_params = echelon_payments_attempt($legacy_before->active_attempt)->params;
update_option('echelon_payments_schema', '1'); echelon_payments_migrate();
$legacy_after = echelon_payments_get($legacy->id);
check(get_option('echelon_payments_schema') === '2' && $legacy_before->quote === $legacy_after->quote && $legacy_before->amount === $legacy_after->amount && $legacy_after->payment_plan === null && echelon_payments_attempt($legacy_after->active_attempt)->params === $legacy_params, 'additive schema upgrade preserves legacy amounts, quotes and active Session parameters');
$posted = ['echelon_quote_minor' => '35050', 'echelon_rental_minor' => '120000', 'echelon_deposit_minor' => '35050'];
check(echelon_payments_quote_matches($deposit, $posted), 'unchanged displayed rental/deposit/due quote is accepted');
$changed_rental = $deposit; $changed_rental['rental_total_minor'] += 100;
check(!echelon_payments_quote_matches($changed_rental, $posted), 'deposit-only checkout detects a changed rental price even when amount due is unchanged');
$posted['echelon_deposit_minor'] = ['35050'];
check(!echelon_payments_quote_matches($deposit, $posted), 'malformed browser quote is rejected without trusting posted amounts');
echo "Completed $checks total regression and service-payment checks.\n";
