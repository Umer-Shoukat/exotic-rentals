<?php
/** Service-specific amounts. Rental pricing remains owned by reservations.php. */
if (!defined('ABSPATH')) exit;

function echelon_payments_vehicle_deposit($vehicle_id) {
    // Reuse the existing self-drive field; the unrelated legacy specs field is untouched.
    $value = echelon_field('daily_rental_security_deposit', $vehicle_id, '');
    if ($value === '' || !is_numeric($value)) throw new RuntimeException('security_deposit_missing');
    try { return echelon_payments_minor_units($value); }
    catch (RuntimeException $e) { throw new RuntimeException('security_deposit_invalid'); }
}
function echelon_payments_terms($rental_total, $service, $vehicle_id, $pay_full = false) {
    $rental = echelon_payments_minor_units($rental_total);
    if ($service === 'self_drive') {
        $deposit = echelon_payments_vehicle_deposit($vehicle_id);
        $rental_paid = $pay_full ? $rental : 0;
        $plan = $pay_full ? 'self_drive_full' : 'self_drive_deposit';
    } elseif ($service === 'chauffeur') {
        $deposit = 0;
        $rental_paid = intdiv($rental + 1, 2); // Odd cent belongs to advance, never added to total.
        $plan = 'chauffeur_advance';
    } else { throw new RuntimeException('payment_service_invalid'); }
    $due = $rental_paid + $deposit;
    if ($due < 50 || $due > 99999999) throw new RuntimeException('amount_out_of_range');
    return ['version' => 2, 'payment_plan' => $plan, 'rental_total_minor' => $rental,
        'security_deposit_minor' => $deposit, 'rental_paid_now_minor' => $rental_paid,
        'amount_due_now_minor' => $due, 'rental_balance_after_payment_minor' => $rental - $rental_paid];
}
/** Browser values are comparison-only; the server always owns the actual quote. */
function echelon_payments_quote_matches($terms, $input) {
    foreach (['echelon_quote_minor' => 'amount_due_now_minor', 'echelon_rental_minor' => 'rental_total_minor', 'echelon_deposit_minor' => 'security_deposit_minor'] as $field => $key) {
        if (!isset($input[$field]) || !is_string($input[$field]) || $input[$field] !== (string) $terms[$key]) return false;
    }
    return true;
}
function echelon_payments_saved_terms($payment) {
    $quote = json_decode($payment->quote, true);
    return isset($quote['payment_terms']['version']) && (int) $quote['payment_terms']['version'] === 2 ? $quote['payment_terms'] : null;
}
function echelon_payments_terms_lines($payment) {
    $terms = echelon_payments_saved_terms($payment);
    if (!$terms) return []; // Never reinterpret legacy full-payment bookings.
    $format = static function ($minor) use ($payment) { return strtoupper($payment->currency) . ' ' . number_format($minor / 100, 2); };
    $lines = [__('Rental total', 'echelon') => $format($terms['rental_total_minor'])];
    if ($terms['security_deposit_minor']) $lines[__('Refundable security deposit', 'echelon')] = $format($terms['security_deposit_minor']);
    $lines[__('Checkout payment', 'echelon')] = $format($terms['amount_due_now_minor']);
    $lines[__('Amount received', 'echelon')] = $format((int) $payment->received_amount);
    $lines[__('Remaining rental balance', 'echelon')] = $format((int) $payment->rental_balance);
    if ($terms['payment_plan'] === 'chauffeur_advance') {
        $lines[__('Payment terms', 'echelon')] = __('50% advance confirms your booking. The balance is payable after service and is not collected through this checkout.', 'echelon');
    } elseif ($terms['payment_plan'] === 'self_drive_deposit') {
        $lines[__('Payment terms', 'echelon')] = __('The refundable security deposit confirms your booking. The rental balance remains payable separately.', 'echelon');
    } else {
        $lines[__('Payment terms', 'echelon')] = __('Rental paid in full on successful checkout; the security deposit is separate and refundable.', 'echelon');
    }
    return $lines;
}
function echelon_payments_line_items($payment, $reference) {
    $terms = echelon_payments_saved_terms($payment);
    if (!$terms) return [['quantity' => 1, 'price_data' => ['currency' => $payment->currency, 'unit_amount' => (int) $payment->amount, 'product_data' => ['name' => 'Vehicle reservation ' . $reference]]]];
    $items = [];
    foreach ([[$terms['rental_paid_now_minor'], $terms['payment_plan'] === 'chauffeur_advance' ? 'Chauffeur rental — 50% advance' : 'Self-drive rental'], [$terms['security_deposit_minor'], 'Refundable security deposit']] as [$amount, $label]) {
        if ($amount) $items[] = ['quantity' => 1, 'price_data' => ['currency' => $payment->currency, 'unit_amount' => $amount, 'product_data' => ['name' => $label . ' — ' . $reference]]];
    }
    return $items;
}
