<?php
putenv('ECHELON_TEST_PAYMENTS_ENABLED=1');
putenv('ECHELON_PAYMENTS_SECRET_KEY=sk_test_isolated_fixture');
putenv('ECHELON_PAYMENTS_WEBHOOK_SECRET=whsec_isolated_fixture');
putenv('ECHELON_PAYMENTS_ACCOUNT_ID=acct_fixture');
if (!function_exists('get_field')) {
    function get_field($key, $id = false) { return $id ? get_post_meta($id, $key, true) : null; }
}
require __DIR__ . '/integration.php';
require_once dirname(__DIR__, 2) . '/inc/payments/sdk/autoload.php';
class IsolatedStripeHttp implements \EchelonPaymentsVendor\Stripe\HttpClient\ClientInterface {
    public $sessions = [];
    public $keys = [];
    public $creates = 0;
    public $timeout = false;
    public $bad_request = false;
    public function request($method, $url, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null) {
        if (str_ends_with($url, '/v1/account')) return [json_encode(['object' => 'account', 'id' => 'acct_fixture']), 200, []];
        $key = '';
        foreach ($headers as $header) if (stripos($header, 'Idempotency-Key:') === 0) $key = trim(substr($header, strlen('Idempotency-Key:')));
        if ($method === 'post' && str_ends_with($url, '/checkout/sessions')) {
            $this->creates++;
            if ($this->bad_request) { $this->bad_request = false; return [json_encode(['error' => ['type' => 'invalid_request_error', 'message' => 'Fixture request rejected.', 'code' => 'parameter_invalid_integer']]), 400, []]; }
            if (!isset($this->keys[$key])) {
                $id = 'cs_test_' . str_replace('-', '', $params['metadata']['echelon_attempt']);
                $this->keys[$key] = $id;
                $this->sessions[$id] = [
                    'object' => 'checkout.session', 'id' => $id, 'livemode' => false, 'status' => 'open', 'payment_status' => 'unpaid',
                    'amount_total' => array_sum(array_map(static function ($line) { return $line['quantity'] * $line['price_data']['unit_amount']; }, $params['line_items'])), 'currency' => 'usd', 'metadata' => $params['metadata'],
                    'client_reference_id' => $params['client_reference_id'], 'expires_at' => $params['expires_at'], 'payment_intent' => null,
                    'url' => 'https://checkout.stripe.com/c/pay/' . $id,
                ];
            }
            if ($this->timeout) { $this->timeout = false; throw new \EchelonPaymentsVendor\Stripe\Exception\ApiConnectionException('Isolated timeout after provider persistence.'); }
            return [json_encode($this->sessions[$this->keys[$key]]), 200, []];
        }
        $id = basename($url);
        if ($method === 'get' && isset($this->sessions[$id])) return [json_encode($this->sessions[$id]), 200, []];
        if ($method === 'post' && str_ends_with($url, '/expire')) {
            $id = basename(dirname($url)); $this->sessions[$id]['status'] = 'expired';
            return [json_encode($this->sessions[$id]), 200, []];
        }
        throw new RuntimeException('unexpected_test_api_request');
    }
}
$http = new IsolatedStripeHttp();
add_filter('echelon_payments_stripe_http_client', static function () use ($http) { return $http; });
check(echelon_payments_configuration_error() === '', 'test configuration accepts scoped SDK and account settings');
check(!class_exists('Stripe\\Stripe', false), 'bundled SDK does not load the global Stripe namespace');
function payable_fixture() {
    $vehicle = wp_insert_post(['post_type' => 'fleet_vehicle', 'post_status' => 'publish', 'post_title' => 'Checkout vehicle']);
    update_post_meta($vehicle, 'price_per_hour', 100);
    $p = fixture($vehicle);
    update_post_meta($p->reservation_id, '_echelon_customer_email', 'customer@example.test');
    $quote = json_decode($p->quote, true);
    $quote['rental_service'] = 'chauffeur'; $quote['unit_rate'] = 100;
    echelon_payments_update('requests', ['active_attempt' => null, 'hold_active' => 0, 'quote' => wp_json_encode($quote)], ['id' => $p->id]);
    return echelon_payments_get($p->id);
}
$p = payable_fixture();
$original_reservation = $p->reservation_id;
$url = echelon_payments_start($p->id);
$p = echelon_payments_get($p->id); $a = echelon_payments_attempt($p->active_attempt);
check(strpos($url, 'https://checkout.stripe.com/') === 0 && $a->session_id, 'validated booking creates hosted Stripe Checkout');
check((int) $p->hold_active === 1, 'checkout creation holds vehicle inventory');
check(strpos($a->params, echelon_payments_token($p)) === false, 'stored API parameters do not contain bearer recovery token');
$again = echelon_payments_start($p->id);
check($again === $url && $http->creates === 1, 'repeat checkout resumes the existing Session');
$http->sessions[$a->session_id]['status'] = 'expired';
$new_url = echelon_payments_start($p->id);
$p = echelon_payments_get($p->id); $new_attempt = echelon_payments_attempt($p->active_attempt);
check($new_url !== $url && $http->creates === 2, 'verified expiry permits a new checkout in the same retry request');
check($p->reservation_id === $original_reservation, 'retry preserves the existing reservation');
// Timeout after provider persisted: local request must keep hold and reuse its operation key.
$q = payable_fixture(); $http->timeout = true;
try { echelon_payments_start($q->id); check(false, 'transport timeout handled'); }
catch (\EchelonPaymentsVendor\Stripe\Exception\ApiConnectionException $e) { check(true, 'transport timeout handled'); }
$q = echelon_payments_get($q->id); $uncertain = echelon_payments_attempt($q->active_attempt);
check($q->hold_active && $uncertain->status === 'uncertain', 'uncertain result retains inventory and saved operation');
$provider_count = count($http->sessions);
echelon_payments_start($q->id);
check(count($http->sessions) === $provider_count, 'retry after lost response does not create a second provider Session');
$q = echelon_payments_get($q->id); $qa = echelon_payments_attempt($q->active_attempt);
// Construct and sign a real SDK-verifiable webhook payload.
$http->sessions[$qa->session_id]['status'] = 'complete';
$http->sessions[$qa->session_id]['payment_status'] = 'paid';
function signed_request($id, $type, $object, $secret = 'whsec_isolated_fixture') {
    $body = json_encode(['id' => $id, 'object' => 'event', 'type' => $type, 'created' => time(), 'livemode' => false, 'data' => ['object' => $object]]);
    $t = time(); $signature = hash_hmac('sha256', $t . '.' . $body, $secret);
    $request = new WP_REST_Request('POST', '/echelon-payments/v1/stripe/webhook');
    $request->set_body($body); $request->set_header('stripe-signature', 't=' . $t . ',v1=' . $signature);
    return $request;
}
$evt = signed_request('evt_success_fixture', 'checkout.session.completed', $http->sessions[$qa->session_id]);
$response = echelon_payments_webhook($evt);
check($response instanceof WP_REST_Response && $response->get_status() === 200, 'valid signed webhook persists before acknowledgement');
echelon_payments_webhook($evt);
check((int) $wpdb->get_var("SELECT COUNT(*) FROM " . echelon_payments_table('events') . " WHERE event_id='evt_success_fixture'") === 1, 'duplicate signed webhook is durably deduplicated');
$invalid = echelon_payments_webhook(signed_request('evt_bad_fixture', 'checkout.session.completed', $http->sessions[$qa->session_id], 'wrong_secret'));
check(is_wp_error($invalid) && $invalid->get_error_data()['status'] === 400, 'invalid webhook signature is rejected');
add_filter('pre_wp_mail', static function () { return true; });
echelon_payments_run();
$q = echelon_payments_get($q->id);
check($q->state === 'paid' && get_post_meta($q->reservation_id, '_echelon_status', true) === 'confirmed', 'webhook worker verifies provider state and confirms booking');
check($wpdb->get_var("SELECT state FROM " . echelon_payments_table('events') . " WHERE event_id='evt_success_fixture'") === 'done', 'successful webhook leaves retry queue');
$sent = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . echelon_payments_table('outbox') . " WHERE request_id=%s AND state='sent'", $q->id));
check($sent === 2, 'confirmation notification jobs use existing branded mail path');
// Signed failure history is retained even after successful payment.
$intent = ['object' => 'payment_intent', 'id' => 'pi_declined_fixture', 'metadata' => ['echelon_attempt' => $qa->id], 'status' => 'requires_payment_method', 'last_payment_error' => ['code' => 'card_declined', 'decline_code' => 'insufficient_funds']];
echelon_payments_webhook(signed_request('evt_declined_fixture', 'payment_intent.payment_failed', $intent));
echelon_payments_run();
check(echelon_payments_get($q->id)->state === 'paid', 'late decline event cannot undo verified payment');
check((int) $wpdb->get_var("SELECT COUNT(*) FROM " . echelon_payments_table('history') . " WHERE event_key='evt_declined_fixture' AND detail LIKE '%insufficient_funds%'") === 1, 'decline reason remains in the audit timeline');
// Cancelled booking expires its provider Session before the hold is released.
echelon_payments_meta($p->reservation_id, 'status', 'cancelled');
echelon_payments_reconcile($p->id);
check($http->sessions[$new_attempt->session_id]['status'] === 'expired' && !echelon_payments_get($p->id)->hold_active, 'booking cancellation reconciles Stripe expiry before freeing inventory');
// A stale quote cannot create a new charge after expiry.
$r = payable_fixture(); update_post_meta($r->vehicle_id, 'price_per_hour', 101);
try { echelon_payments_start($r->id); check(false, 'stale rate rejected'); }
catch (RuntimeException $e) { check($e->getMessage() === 'quote_needs_review', 'stale rate rejected'); }
// Definitive API rejection must not reserve inventory indefinitely.
$reject = payable_fixture(); $http->bad_request = true;
try { echelon_payments_start($reject->id); check(false, 'provider validation failure handled'); }
catch (\EchelonPaymentsVendor\Stripe\Exception\InvalidRequestException $e) { check(true, 'provider validation failure handled'); }
$reject = echelon_payments_get($reject->id);
check(!$reject->hold_active && echelon_payments_attempt($reject->active_attempt)->status === 'create_failed', 'definite API rejection releases inventory and records failed operation');
// Processing is not abandonment and does not confirm a booking prematurely.
$processing_vehicle = wp_insert_post(['post_type' => 'fleet_vehicle', 'post_status' => 'publish', 'post_title' => 'Processing fixture']);
$processing = fixture($processing_vehicle);
$pending_session = session_fixture($processing, 'complete', 'unpaid');
$pending_session->payment_intent = (object) ['id' => 'pi_processing', 'status' => 'processing', 'last_payment_error' => null, 'latest_charge' => null];
apply_test_session($processing, $pending_session);
$processing = echelon_payments_get($processing->id);
check($processing->state === 'processing' && $processing->hold_active && get_post_meta($processing->reservation_id, '_echelon_status', true) === 'pending', 'processing funds keep the hold and booking pending');
// Browser cancellation is not provider cancellation; unfinished open sessions retain holds.
$cancel_return = payable_fixture(); echelon_payments_start($cancel_return->id);
echelon_payments_reconcile($cancel_return->id);
check(echelon_payments_get($cancel_return->id)->hold_active && echelon_payments_get($cancel_return->id)->state === 'unpaid', 'an open unpaid provider Session retains its hold');
// Dashboard refund/dispute observations do not erase successful payment.
$http->sessions[$qa->session_id]['payment_intent'] = ['object' => 'payment_intent', 'id' => 'pi_paid_fixture', 'status' => 'succeeded', 'last_payment_error' => null,
    'latest_charge' => ['object' => 'charge', 'id' => 'ch_fixture', 'amount_refunded' => 5000, 'disputed' => true, 'payment_method_details' => ['type' => 'card']]];
echelon_payments_webhook(signed_request('evt_refund_fixture', 'charge.refunded', ['object' => 'charge', 'id' => 'ch_fixture', 'payment_intent' => 'pi_paid_fixture', 'metadata' => ['echelon_attempt' => $qa->id]]));
echelon_payments_run();
$refunded_attempt = echelon_payments_attempt($qa->id);
check((int) $refunded_attempt->amount_refunded === 5000 && $refunded_attempt->payment_method === 'card', 'refund amount and payment method are persisted from provider state');
check(echelon_payments_get($q->id)->state === 'paid' && echelon_payments_get($q->id)->exception_code === 'dispute_review', 'disputes are tracked separately from original payment success');
// Durable submitted form mapping prevents a second reservation on replay.
$token = wp_generate_uuid4(); $claim = echelon_payments_claim_submission($token);
$booking = wp_insert_post(['post_type' => 'rental_reservation', 'post_status' => 'publish', 'post_title' => 'Submission mapping fixture']);
$data = ['reference' => 'CLAIM', 'vehicle_id' => $processing_vehicle, 'rental_service' => 'chauffeur', 'billing_type' => 'hourly', 'duration_hours' => 24, 'duration_days' => 1,
    'unit_rate' => 100, 'addon_total' => 0, 'estimated_total' => 2400, 'pickup_date' => '2030-02-01', 'pickup_time' => '10:00', 'return_date' => '2030-02-02', 'return_time' => '10:00',
    'pickup_location_id' => 1, 'return_location_id' => 1, 'drop_off_service' => 0, 'smoking_option' => 0, 'smoking_option_price' => 450, 'chauffeur_smoking_option' => 0, 'chauffeur_smoking_option_price' => 100,
    'out_of_state_travel' => 0, 'estimated_mileage' => ''];
foreach ($data as $key => $value) update_post_meta($booking, '_echelon_' . $key, $value);
$mapped = echelon_payments_complete_submission($claim, $booking, $data);
check((int) $mapped->reservation_id === $booking && (int) $mapped->amount === 240000, 'submission verifies persisted metadata and snapshots payable amount');
$intercept = static function ($url) { throw new RuntimeException('existing_submission_redirect'); };
add_filter('wp_redirect', $intercept);
try { echelon_payments_claim_submission($token); check(false, 'duplicate submission resumes saved booking'); }
catch (RuntimeException $e) { check($e->getMessage() === 'existing_submission_redirect', 'duplicate submission resumes saved booking'); }
remove_filter('wp_redirect', $intercept);
check((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . echelon_payments_table('requests') . ' WHERE submission_hash=%s', $mapped->submission_hash)) === 1, 'submission replay retains exactly one payment request');
$bad_data = $data; $bad_data['unit_rate'] = 101;
try { echelon_payments_complete_submission($claim, $booking, $bad_data); check(false, 'incomplete persistence rejected'); }
catch (RuntimeException $e) { check($e->getMessage() === 'reservation_incomplete', 'incomplete persistence rejected before checkout'); }
$paid_before = echelon_payments_get($q->id);
$second_id = wp_generate_uuid4(); $now = gmdate('Y-m-d H:i:s');
echelon_payments_db($wpdb->insert(echelon_payments_table('attempts'), ['id' => $second_id, 'request_id' => $q->id, 'scope' => $q->scope, 'params' => '{}', 'created_at' => $now, 'updated_at' => $now]));
$duplicate_session = session_fixture($paid_before, 'complete', 'paid');
$duplicate_session->id = 'cs_test_duplicate_payment'; $duplicate_session->metadata->echelon_attempt = $second_id;
echelon_payments_lock('request:' . $q->id); echelon_payments_lock('vehicle:' . $q->vehicle_id);
try { echelon_payments_apply_session($paid_before, echelon_payments_attempt($second_id), $duplicate_session); }
finally { echelon_payments_unlock('vehicle:' . $q->vehicle_id); echelon_payments_unlock('request:' . $q->id); }
check(echelon_payments_get($q->id)->exception_code === 'duplicate_payment_review', 'unexpected second provider success raises an explicit duplicate-payment exception');
$recovery = payable_fixture(); echelon_payments_start($recovery->id);
$recovery = echelon_payments_get($recovery->id); $old_session = echelon_payments_attempt($recovery->active_attempt)->session_id;
$http->sessions[$old_session]['status'] = 'expired';
echelon_payments_start($recovery->id);
$recovery = echelon_payments_get($recovery->id); $recovered_session = echelon_payments_attempt($recovery->active_attempt)->session_id;
$http->sessions[$recovered_session]['status'] = 'complete'; $http->sessions[$recovered_session]['payment_status'] = 'paid';
echelon_payments_reconcile($recovery->id);
$recovery = echelon_payments_get($recovery->id);
check($recovery->engagement === 'recovered' && $recovery->abandoned_at && $recovery->recovered_at, 'new checkout recovery preserves original abandonment and recovery timestamps');
echo "Completed $checks total integration/API/webhook checks.\n";
