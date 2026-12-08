<?php
if (!defined('ABSPATH')) exit;

function echelon_payments_routes() {
    register_rest_route('echelon-payments/v1', '/stripe/webhook', ['methods' => 'POST', 'callback' => 'echelon_payments_webhook', 'permission_callback' => '__return_true']);
    register_rest_route('echelon-payments/v1', '/availability', ['methods' => 'POST', 'callback' => 'echelon_payments_availability', 'permission_callback' => '__return_true']);
}
/** Advisory only: disclose no reservation details and never acquire inventory. */
function echelon_payments_availability($request) {
    echelon_payments_private_headers();
    if (!echelon_payments_enabled() || get_option('echelon_payments_schema') !== '2') return new WP_Error('availability_unavailable', 'Availability could not be checked.', ['status' => 503]);
    $input = [];
    foreach (['vehicle_id', 'pickup_date', 'pickup_time', 'return_date', 'return_time'] as $key) {
        $value = $request->get_param($key);
        if (!is_scalar($value) || strlen((string) $value) > 36) return new WP_Error('availability_invalid', 'Select a valid car, dates and times.', ['status' => 400]);
        $input[$key] = sanitize_text_field((string) $value);
    }
    if (!preg_match('/^[1-9][0-9]*$/', $input['vehicle_id'])) return new WP_Error('availability_invalid', 'Select a valid car, dates and times.', ['status' => 400]);
    $vehicle = absint($input['vehicle_id']);
    $start = echelon_parse_reservation_datetime($input['pickup_date'], $input['pickup_time']);
    $end = echelon_parse_reservation_datetime($input['return_date'], $input['return_time']);
    if (!$vehicle || get_post_type($vehicle) !== 'fleet_vehicle' || get_post_status($vehicle) !== 'publish' || !$start || !$end || $end <= $start) return new WP_Error('availability_invalid', 'Select a valid car, dates and times.', ['status' => 400]);
    try { echelon_payments_rate_limit('availability:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 180); }
    catch (Throwable $e) {
        $limited = $e->getMessage() === 'rate_limited';
        if (!$limited) echelon_payments_log('availability_check_failed');
        return new WP_Error($limited ? 'availability_limited' : 'availability_unavailable', 'Availability could not be checked. Please try again later.', ['status' => $limited ? 429 : 503]);
    }
    try {
        $conflict = echelon_reservation_has_confirmed_conflict($vehicle, $start->format('Y-m-d'), $end->format('Y-m-d'), 0, $start->format('H:i'), $end->format('H:i'))
            || echelon_payments_conflict($vehicle, $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        return new WP_REST_Response(['available' => !$conflict], 200);
    } catch (Throwable $e) {
        echelon_payments_log('availability_check_failed');
        return new WP_Error('availability_unavailable', 'Availability could not be checked. Please try again later.', ['status' => 503]);
    }
}
function echelon_payments_checkout_error_message($code) {
    return $code === 'vehicle_unavailable'
        ? __('This car is unavailable for your selected dates and times. Please choose different dates or another car, or contact our concierge.', 'echelon')
        : __('Checkout could not start. Your booking is saved. Please retry later or contact our concierge.', 'echelon');
}
function echelon_payments_authorized_request() {
    $id = sanitize_text_field(wp_unslash($_REQUEST['echelon_payment'] ?? ''));
    $key = sanitize_text_field(wp_unslash($_REQUEST['key'] ?? ''));
    if (!preg_match('/^[a-f0-9-]{36}$/', $id) || !preg_match('/^[a-f0-9]{64}$/', $key)) return null;
    $p = echelon_payments_get($id);
    return $p && strtotime($p->created_at . ' UTC') >= time() - 30 * DAY_IN_SECONDS && hash_equals(echelon_payments_token($p), $key) ? $p : null;
}
function echelon_payments_customer_page() {
    // Exclude the normal form from full-page caches: nonce + submission token are per render.
    if (is_page_template('page-reservation.php') || is_page('reservation')) echelon_payments_private_headers();
    if (!isset($_GET['echelon_payment'])) return;
    echelon_payments_private_headers();
    $p = echelon_payments_authorized_request();
    if (!$p) { status_header(404); wp_die('Payment record not found.', 'Payment', ['response' => 404]); }
    // A return URL can be replayed. It is only a request to verify, never payment proof.
    try { echelon_payments_rate_limit('status:' . $p->id, 60); }
    catch (Throwable $e) { wp_die('Please try again later.', 'Payment', ['response' => 429]); }
    try {
        if ($p->active_attempt) echelon_payments_reconcile($p->id);
    } catch (Throwable $e) { echelon_payments_log('return_verification_pending', $p->id); }
    $p = echelon_payments_get($p->id);
    $result = sanitize_key($_GET['result'] ?? '');
    if ($result === 'cancel' && $p->state !== 'paid' && $p->engagement !== 'returned') {
        // A historical observation only; it must not mutate financial/hold state.
        try { echelon_payments_history($p->id, 'customer_returned_without_payment'); } catch (Throwable $e) { echelon_payments_log('return_history_failed', $p->id); }
    }
    $booking_status = get_post_meta($p->reservation_id, '_echelon_status', true);
    $paid = $p->state === 'paid';
    $availability_blocked = false;
    if (!$paid && $p->state === 'unpaid' && $booking_status !== 'cancelled' && ($p->exception_code ?? '') === 'vehicle_unavailable') {
        $availability_blocked = true;
        // A temporary hold may have cleared since the previous checkout failure.
        try { $availability_blocked = echelon_payments_booking_conflict($p); }
        catch (Throwable $e) { echelon_payments_log('availability_check_failed', $p->id); }
    }
    $confirmed = $paid && $p->confirmed_at && $booking_status === 'confirmed';
    $heading = $confirmed ? 'Payment received. Booking confirmed.' : ($paid ? 'Payment received. Our team is resolving your booking.' : 'Your booking is saved. Payment is not complete.');
    $message = $paid ? ($confirmed ? 'Your vehicle is reserved. Keep your reference; our concierge will contact you using the details provided.' : 'Please contact our concierge. Do not pay again.') : ($p->state === 'processing' ? 'Your payment is processing. Please check again shortly; do not start another payment.' : 'You can retry payment without filling out the form or uploading your documents again. Availability will be checked before checkout.');
    if ($availability_blocked) {
        $heading = __('This car is unavailable for your selected dates and times.', 'echelon');
        $message = __('Your booking details are saved. Please choose different dates or another car, or contact our concierge.', 'echelon');
    }
    if ($booking_status === 'cancelled') {
        $heading = 'Your booking is cancelled.';
        $message = $paid ? 'Payment was received. Contact our concierge about the cancellation and refund status. Please do not pay again.' : 'No payment is required for this cancelled booking. Contact our concierge to book again.';
    }
    get_header();
    if ($confirmed) {
        require __DIR__ . '/views/confirmed.php';
        get_footer();
        exit;
    }
    echo '<main class="reservation"><div class="reservation__shell"><section class="reservation-success"><p class="reservation__eyebrow">Secure payment</p><h1>' . esc_html($heading) . '</h1><p>' . esc_html($message) . '</p>';
    echo '<p>Reference: <strong>' . esc_html(get_post_meta($p->reservation_id, '_echelon_reference', true)) . '</strong></p><p>Amount: ' . esc_html(strtoupper($p->currency) . ' ' . number_format($p->amount / 100, 2)) . '</p>';
    foreach (echelon_payments_terms_lines($p) as $label => $value) echo '<p>' . esc_html($label) . ': <strong>' . esc_html($value) . '</strong></p>';
    $booking_status = get_post_meta($p->reservation_id, '_echelon_status', true);
    if (!$paid && $p->state === 'unpaid' && !$availability_blocked && $booking_status !== 'cancelled' && echelon_payments_enabled()) {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="echelon_payment_retry"><input type="hidden" name="echelon_payment" value="' . esc_attr($p->id) . '"><input type="hidden" name="key" value="' . esc_attr(echelon_payments_token($p)) . '">';
        wp_nonce_field('echelon_payment_retry:' . $p->id);
        echo '<button class="btn btn--primary" type="submit">Continue to Stripe</button></form>';
    }
    if ($availability_blocked) echo '<p><a class="btn btn--primary" href="' . esc_url(home_url('/reservation/')) . '">' . esc_html__('Change car or dates', 'echelon') . '</a></p>';
    $checkout_error_code = $p->exception_code ?? '';
    if ($checkout_error_code === 'vehicle_unavailable' && !$availability_blocked) $checkout_error_code = '';
    if (isset($_GET['retry_error']) && !$paid && $p->state === 'unpaid' && $booking_status !== 'cancelled') echo '<p role="alert">' . esc_html(echelon_payments_checkout_error_message($checkout_error_code)) . '</p>';
    echo '<p><a href="' . esc_url(echelon_payments_url($p)) . '">Check payment status</a></p><a class="btn btn--outline" href="' . esc_url(home_url('/')) . '">Return home</a></section></div></main>';
    get_footer();
    exit;
}
function echelon_payments_retry() {
    echelon_payments_private_headers();
    $p = echelon_payments_authorized_request();
    if (!$p || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'] ?? '')), 'echelon_payment_retry:' . $p->id)) wp_die('Invalid payment request.', 'Payment', ['response' => 403]);
    try {
        echelon_payments_rate_limit('checkout-ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 30);
        echelon_payments_redirect_stripe(echelon_payments_start($p->id));
    } catch (Throwable $e) {
        echelon_payments_log(echelon_payments_safe_error($e), $p->id);
        try { echelon_payments_update('requests', ['exception_code' => echelon_payments_safe_error($e)], ['id' => $p->id]); }
        catch (Throwable $save_error) { echelon_payments_log('retry_error_save_failed', $p->id); }
        wp_safe_redirect(add_query_arg('retry_error', '1', echelon_payments_url($p)), 303);
        exit;
    }
}
