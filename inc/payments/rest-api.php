<?php
if (!defined('ABSPATH')) exit;

function echelon_payments_routes() {
    register_rest_route('echelon-payments/v1', '/stripe/webhook', ['methods' => 'POST', 'callback' => 'echelon_payments_webhook', 'permission_callback' => '__return_true']);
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
    $confirmed = $paid && $p->confirmed_at && $booking_status === 'confirmed';
    $heading = $confirmed ? 'Payment received. Booking confirmed.' : ($paid ? 'Payment received. Our team is resolving your booking.' : 'Your booking is saved. Payment is not complete.');
    $message = $paid ? ($confirmed ? 'Your vehicle is reserved. Keep your reference; our concierge will contact you using the details provided.' : 'Please contact our concierge. Do not pay again.') : ($p->state === 'processing' ? 'Your payment is processing. Please check again shortly; do not start another payment.' : 'You can retry payment without filling out the form or uploading your documents again. Availability will be checked before checkout.');
    if ($booking_status === 'cancelled') {
        $heading = 'Your booking is cancelled.';
        $message = $paid ? 'Payment was received. Contact our concierge about the cancellation and refund status. Please do not pay again.' : 'No payment is required for this cancelled booking. Contact our concierge to book again.';
    }
    get_header();
    echo '<main class="reservation"><div class="reservation__shell"><section class="reservation-success"><p class="reservation__eyebrow">Secure payment</p><h1>' . esc_html($heading) . '</h1><p>' . esc_html($message) . '</p>';
    echo '<p>Reference: <strong>' . esc_html(get_post_meta($p->reservation_id, '_echelon_reference', true)) . '</strong></p><p>Amount: ' . esc_html(strtoupper($p->currency) . ' ' . number_format($p->amount / 100, 2)) . '</p>';
    foreach (echelon_payments_terms_lines($p) as $label => $value) echo '<p>' . esc_html($label) . ': <strong>' . esc_html($value) . '</strong></p>';
    $booking_status = get_post_meta($p->reservation_id, '_echelon_status', true);
    if (!$paid && $p->state === 'unpaid' && $booking_status !== 'cancelled' && echelon_payments_enabled()) {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="echelon_payment_retry"><input type="hidden" name="echelon_payment" value="' . esc_attr($p->id) . '"><input type="hidden" name="key" value="' . esc_attr(echelon_payments_token($p)) . '">';
        wp_nonce_field('echelon_payment_retry:' . $p->id);
        echo '<button class="btn btn--primary" type="submit">Continue to Stripe</button></form>';
    }
    if (isset($_GET['retry_error'])) echo '<p role="alert">Checkout could not start. Your booking is saved. Please retry later or contact our concierge.</p>';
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
        wp_safe_redirect(add_query_arg('retry_error', '1', echelon_payments_url($p)), 303);
        exit;
    }
}
