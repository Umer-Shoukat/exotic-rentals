<?php
if (!defined('ABSPATH')) exit;

/** Claim one submitted form for its entire lifetime; retain mapping after retry. */
function echelon_payments_claim_submission($token) {
    global $wpdb;
    if (!preg_match('/^[a-f0-9-]{36}$/', $token)) throw new RuntimeException('invalid_submission');
    if ($error = echelon_payments_configuration_error()) throw new RuntimeException('configuration_' . $error);
    echelon_payments_rate_limit('submit:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 20);
    $hash = hash_hmac('sha256', $token, wp_salt('nonce'));
    echelon_payments_lock('submit:' . $hash);
    // Connection-scoped lock is intentionally held until PHP request shutdown.
    $existing = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . echelon_payments_table('requests') . ' WHERE submission_hash=%s', $hash));
    if ($existing) {
        if ($existing->reservation_id && $existing->state !== 'saving') {
            wp_safe_redirect(echelon_payments_url($existing), 303);
            exit;
        }
        // Do not recreate a reservation if a previous process died mid-persistence.
        if ($existing->state !== 'save_failed') throw new RuntimeException('submission_needs_review');
        return $existing->id;
    }
    $id = wp_generate_uuid4();
    $now = gmdate('Y-m-d H:i:s');
    echelon_payments_db($wpdb->insert(echelon_payments_table('requests'), [
        'id' => $id, 'submission_hash' => $hash, 'scope' => echelon_payments_scope(), 'quote' => '{}',
        'created_at' => $now, 'updated_at' => $now, 'next_check' => gmdate('Y-m-d H:i:s', time() + 600),
    ]));
    return $id;
}
function echelon_payments_submission_failed($id) {
    if ($id) echelon_payments_update('requests', ['state' => 'save_failed', 'reservation_id' => null], ['id' => $id]);
}
function echelon_payments_complete_submission($id, $reservation, $data) {
    // Check persisted values, including serialized private document references.
    foreach ($data as $key => $value) {
        if ((string) maybe_serialize(get_post_meta($reservation, '_echelon_' . $key, true)) !== (string) maybe_serialize($value)) throw new RuntimeException('reservation_incomplete');
    }
    $start = echelon_parse_reservation_datetime($data['pickup_date'], $data['pickup_time']);
    $end = echelon_parse_reservation_datetime($data['return_date'], $data['return_time']);
    $quote = [];
    foreach (['reference', 'vehicle_id', 'rental_service', 'billing_type', 'duration_hours', 'duration_days', 'unit_rate', 'addon_total', 'estimated_total', 'pickup_date', 'pickup_time', 'return_date', 'return_time', 'pickup_location_id', 'return_location_id', 'drop_off_service', 'smoking_option', 'smoking_option_price', 'chauffeur_smoking_option', 'chauffeur_smoking_option_price', 'out_of_state_travel', 'estimated_mileage'] as $key) $quote[$key] = $data[$key];
    $terms = $data['payment_terms'] ?? null;
    if ($terms) $quote['payment_terms'] = $terms;
    echelon_payments_update('requests', [
        'payment_plan' => $terms ? $terms['payment_plan'] : null,
        'rental_total' => $terms ? $terms['rental_total_minor'] : null,
        'security_deposit' => $terms ? $terms['security_deposit_minor'] : null,
        'rental_balance' => $terms ? $terms['rental_total_minor'] : null,
        'received_amount' => $terms ? 0 : null,
        'reservation_id' => $reservation, 'vehicle_id' => $data['vehicle_id'], 'state' => 'unpaid',
        'amount' => $terms ? $terms['amount_due_now_minor'] : echelon_payments_minor_units($data['estimated_total']), 'currency' => echelon_payments_currency(),
        'pickup_at' => $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'return_at' => $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        'quote' => wp_json_encode($quote), 'next_check' => gmdate('Y-m-d H:i:s', time() + 600),
    ], ['id' => $id]);
    echelon_payments_history($id, 'booking_saved');
    return echelon_payments_get($id);
}
function echelon_payments_booking_conflict($p) {
    $q = json_decode($p->quote, true);
    return echelon_reservation_has_confirmed_conflict($p->vehicle_id, $q['pickup_date'], $q['return_date'], $p->reservation_id, $q['pickup_time'], $q['return_time'])
        || echelon_payments_conflict($p->vehicle_id, $p->pickup_at, $p->return_at, $p->id);
}
/** Both caller and reconciler take request -> vehicle locks, never the reverse. */
function echelon_payments_start($id) {
    global $wpdb;
    if (!echelon_payments_enabled()) throw new RuntimeException('new_payments_disabled');
    echelon_payments_lock('request:' . $id);
    $vehicle_lock = '';
    try {
        $p = echelon_payments_get($id);
        if (!$p || !$p->reservation_id || $p->scope !== echelon_payments_scope()) throw new RuntimeException('payment_unavailable');
        echelon_payments_rate_limit('retry:' . $id, 12);
        if (!in_array($p->state, ['unpaid', 'processing', 'paid'], true)) throw new RuntimeException('booking_save_incomplete');
        if ($p->state === 'paid') throw new RuntimeException('already_paid');
        clean_post_cache($p->reservation_id);
        if (get_post_meta($p->reservation_id, '_echelon_status', true) === 'cancelled') throw new RuntimeException('booking_cancelled');
        if (get_post_type($p->reservation_id) !== 'rental_reservation' || get_post_status($p->reservation_id) !== 'publish') throw new RuntimeException('booking_unavailable');
        if (strtotime($p->pickup_at . ' UTC') <= time()) throw new RuntimeException('pickup_in_past');
        $vehicle_lock = 'vehicle:' . $p->vehicle_id;
        echelon_payments_lock($vehicle_lock);
        if (echelon_payments_booking_conflict($p)) throw new RuntimeException('vehicle_unavailable');
        $attempt = $p->active_attempt ? echelon_payments_attempt($p->active_attempt) : null;
        if ($attempt && !in_array($attempt->status, ['expired', 'create_failed'], true)) {
            $session = echelon_payments_session($attempt);
            echelon_payments_apply_session($p, $attempt, $session);
            if ($session->status === 'open' && $session->payment_status === 'unpaid') return $session->url;
            if ($session->status !== 'expired') throw new RuntimeException('payment_not_retryable');
            $p = echelon_payments_get($id);
        }
        // A recovered/expired checkout cannot buy a disabled service or stale rate.
        $quote = json_decode($p->quote, true);
        $service = $quote['rental_service'];
        $rate_key = $service === 'self_drive' ? 'daily_rental_price' : 'price_per_hour';
        if (get_post_status($p->vehicle_id) !== 'publish' || !echelon_vehicle_supports_service($p->vehicle_id, $service)
            || (float) echelon_field($rate_key, $p->vehicle_id, 0) !== (float) $quote['unit_rate']
            || (!empty($quote['smoking_option']) && (!echelon_vehicle_self_drive_smoking_enabled($p->vehicle_id) || (float) echelon_field('smoking_option_price', $p->vehicle_id, 450) !== (float) $quote['smoking_option_price']))
            || (!empty($quote['chauffeur_smoking_option']) && (!(bool) echelon_field('chauffeur_smoking_option_enabled', $p->vehicle_id, false) || (float) echelon_field('chauffeur_smoking_option_price', $p->vehicle_id, 100) !== (float) $quote['chauffeur_smoking_option_price']))) {
            throw new RuntimeException('quote_needs_review');
        }
        $attempt_id = wp_generate_uuid4();
        $expires = time() + 1830; // 30 minutes plus transport margin for Stripe's minimum.
        $return = echelon_payments_url($p);
        $metadata = ['echelon_request' => $p->id, 'echelon_attempt' => $attempt_id, 'echelon_site' => (string) get_current_blog_id()];
        $params = [
            'mode' => 'payment', 'payment_method_types' => ['card'], 'expires_at' => $expires,
            'client_reference_id' => $p->id, 'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
            'success_url' => '{{payment_return}}&result=success', 'cancel_url' => '{{payment_return}}&result=cancel',
            'line_items' => echelon_payments_line_items($p, get_post_meta($p->reservation_id, '_echelon_reference', true)),
        ];
        $now = gmdate('Y-m-d H:i:s');
        echelon_payments_db($wpdb->query('START TRANSACTION'));
        try {
            echelon_payments_db($wpdb->insert(echelon_payments_table('attempts'), [
                'id' => $attempt_id, 'request_id' => $p->id, 'scope' => $p->scope, 'params' => wp_json_encode($params),
                'created_at' => $now, 'updated_at' => $now, 'expires_at' => gmdate('Y-m-d H:i:s', $expires),
            ]));
            echelon_payments_update('requests', ['active_attempt' => $attempt_id, 'hold_active' => 1, 'engagement' => 'checkout_open', 'exception_code' => '', 'next_check' => gmdate('Y-m-d H:i:s', time() + 60)], ['id' => $id]);
            echelon_payments_db($wpdb->query('COMMIT'));
        } catch (Throwable $e) { $wpdb->query('ROLLBACK'); throw $e; }
        $p = echelon_payments_get($id);
        $attempt = echelon_payments_attempt($attempt_id);
        echelon_payments_history($id, 'checkout_creating', ['attempt' => $attempt_id]);
        try {
            $session = echelon_payments_session($attempt);
        } catch (Throwable $e) {
            $code = echelon_payments_safe_error($e);
            // Only definite request rejection permits releasing this attempt's hold.
            $definite = $e instanceof \EchelonPaymentsVendor\Stripe\Exception\InvalidRequestException
                || $e instanceof \EchelonPaymentsVendor\Stripe\Exception\AuthenticationException
                || $e instanceof \EchelonPaymentsVendor\Stripe\Exception\PermissionException;
            echelon_payments_update('attempts', ['status' => $definite ? 'create_failed' : 'uncertain', 'error_code' => $code], ['id' => $attempt_id]);
            echelon_payments_update('requests', ['hold_active' => $definite ? 0 : 1, 'exception_code' => $code], ['id' => $id]);
            echelon_payments_history($id, 'checkout_error', ['attempt' => $attempt_id, 'code' => $code]);
            throw $e;
        }
        echelon_payments_apply_session($p, $attempt, $session);
        return $session->url;
    } finally {
        if ($vehicle_lock) echelon_payments_unlock($vehicle_lock);
        echelon_payments_unlock('request:' . $id);
    }
}
function echelon_payments_checkout_url($url) {
    if (wp_parse_url($url, PHP_URL_SCHEME) !== 'https' || wp_parse_url($url, PHP_URL_HOST) !== 'checkout.stripe.com') throw new RuntimeException('invalid_checkout_url');
    return $url;
}
function echelon_payments_redirect_stripe($url) {
    echelon_payments_checkout_url($url);
    wp_redirect($url, 303, 'Echelon Checkout');
    exit;
}
/** Caller must hold both request and vehicle locks. Current Stripe state wins. */
function echelon_payments_apply_session($p, $attempt, $session) {
    global $wpdb;
    if ($p->scope !== echelon_payments_scope() || $attempt->scope !== $p->scope
        || (bool) $session->livemode !== (echelon_payments_mode() === 'live')
        || $session->client_reference_id !== $p->id || ($session->metadata->echelon_attempt ?? '') !== $attempt->id
        || ($session->metadata->echelon_request ?? '') !== $p->id
        || (int) $session->amount_total !== (int) $p->amount || $session->currency !== $p->currency
        || ($attempt->session_id && $attempt->session_id !== $session->id)) {
        echelon_payments_update('requests', ['exception_code' => 'provider_mismatch'], ['id' => $p->id]);
        throw new RuntimeException('provider_mismatch');
    }
    clean_post_cache($p->reservation_id);
    $intent = is_object($session->payment_intent) ? $session->payment_intent : null;
    $intent_id = $intent ? $intent->id : ($session->payment_intent ?: null);
    $paid = $session->payment_status === 'paid';
    $processing = $intent && in_array($intent->status, ['processing', 'requires_capture'], true);
    $expired = $session->status === 'expired' && !$paid && !$processing;
    $active = $p->active_attempt === $attempt->id;
    $state = $p->state === 'paid' || $paid ? 'paid' : ($active ? ($processing ? 'processing' : 'unpaid') : $p->state);
    $error = $intent ? $intent->last_payment_error : null;
    $values = [
        'session_id' => $session->id, 'intent_id' => $intent_id,
        'status' => (string) $session->status, 'payment_status' => (string) $session->payment_status,
        'intent_status' => $intent ? (string) $intent->status : '',
        'expires_at' => gmdate('Y-m-d H:i:s', (int) $session->expires_at),
    ];
    if ($error) {
        $values['error_code'] = sanitize_key($error->code ?: 'payment_failed');
        $values['decline_code'] = sanitize_key($error->decline_code ?: '');
    }
    echelon_payments_db($wpdb->query('START TRANSACTION'));
    try {
        echelon_payments_update('attempts', $values, ['id' => $attempt->id]);
        $updates = ['state' => $state];
        $terms = echelon_payments_saved_terms($p);
        if ($paid && $terms && (!$p->paid_attempt || $p->paid_attempt === $attempt->id)) {
            $updates['received_amount'] = (int) $p->amount;
            $updates['rental_balance'] = $terms['rental_balance_after_payment_minor'];
        }
        if ($paid && !$p->paid_attempt) $updates['paid_attempt'] = $attempt->id;
        if ($paid && $p->paid_attempt && $p->paid_attempt !== $attempt->id) $updates['exception_code'] = 'duplicate_payment_review';
        if (!isset($updates['exception_code']) && !in_array($p->exception_code, ['paid_allocation_review', 'dispute_review', 'refund_failed', 'duplicate_payment_review'], true)) $updates['exception_code'] = '';
        if ($expired && $active && !$p->abandoned_at && $p->state !== 'paid') $updates['abandoned_at'] = gmdate('Y-m-d H:i:s');
        if ($paid && $p->abandoned_at && !$p->recovered_at) $updates['recovered_at'] = gmdate('Y-m-d H:i:s');
        if ($active && $p->state !== 'paid') {
            $updates['hold_active'] = $expired ? 0 : 1;
            $updates['engagement'] = $paid ? ($p->abandoned_at ? 'recovered' : 'paid') : ($expired ? 'abandoned' : 'checkout_open');
            $updates['next_check'] = $expired ? null : gmdate('Y-m-d H:i:s', time() + 120);
        }
        if ($paid && !$p->confirmed_at) {
            $booking_status = get_post_meta($p->reservation_id, '_echelon_status', true);
            if (get_post_type($p->reservation_id) !== 'rental_reservation' || get_post_status($p->reservation_id) !== 'publish'
                || $booking_status === 'cancelled' || $p->exception_code === 'paid_allocation_review' || strtotime($p->pickup_at . ' UTC') <= time() || echelon_payments_booking_conflict($p)) {
                $updates['exception_code'] = 'paid_allocation_review';
                $updates['hold_active'] = 0;
            } else {
                echelon_payments_meta($p->reservation_id, 'status', 'confirmed');
                $updates['confirmed_at'] = gmdate('Y-m-d H:i:s');
                $updates['hold_active'] = 0; // Confirmed reservation now owns inventory.
                $updates['exception_code'] = '';
                foreach (['customer', 'admin'] as $audience) {
                    echelon_payments_db($wpdb->query($wpdb->prepare('INSERT IGNORE INTO ' . echelon_payments_table('outbox') . ' (id,request_id,audience,due_at) VALUES (%s,%s,%s,%s)', 'confirmed:' . $p->id . ':' . $audience, $p->id, $audience, gmdate('Y-m-d H:i:s'))));
                }
                echelon_payments_history($p->id, 'payment_confirmed_booking', ['session' => $session->id]);
            }
            $updates['engagement'] = $p->abandoned_at ? 'recovered' : 'paid';
        }
        // Paid requests stay in periodic reconciliation for refunds/disputes (worker batches).
        if ($state === 'paid') $updates['next_check'] = gmdate('Y-m-d H:i:s', time() + ($paid && !$active ? 60 : DAY_IN_SECONDS));
        echelon_payments_update('requests', $updates, ['id' => $p->id]);
        if ($attempt->status !== $values['status'] || $attempt->payment_status !== $values['payment_status']) {
            echelon_payments_history($p->id, 'stripe_session', ['attempt' => $attempt->id, 'status' => $values['status'], 'payment_status' => $values['payment_status']]);
        }
        echelon_payments_db($wpdb->query('COMMIT'));
    } catch (Throwable $e) { $wpdb->query('ROLLBACK'); throw $e; }
    finally { clean_post_cache($p->reservation_id); }
    if ($intent && is_object($intent->latest_charge)) {
        echelon_payments_observe_charge($p, $attempt, $intent->latest_charge);
    }
}
function echelon_payments_observe_charge($p, $attempt, $charge) {
    $refunded = (int) $charge->amount_refunded;
    echelon_payments_update('attempts', ['charge_id' => $charge->id, 'payment_method' => sanitize_key($charge->payment_method_details->type ?? '')], ['id' => $attempt->id]);
    if ($refunded !== (int) $attempt->amount_refunded) {
        echelon_payments_update('attempts', ['amount_refunded' => $refunded], ['id' => $attempt->id]);
        echelon_payments_history($p->id, 'refund_total', ['charge' => $charge->id, 'amount_refunded' => $refunded]);
    }
    if ($charge->disputed) {
        echelon_payments_update('requests', ['exception_code' => 'dispute_review'], ['id' => $p->id]);
    }
}
function echelon_payments_reconcile($id) {
    echelon_payments_lock('request:' . $id);
    $lock = '';
    try {
        $p = echelon_payments_get($id);
        if (!$p || $p->scope !== echelon_payments_scope()) return;
        if (!$p->active_attempt) {
            $saving = in_array($p->state, ['saving', 'save_failed'], true);
            echelon_payments_update('requests', ['engagement' => $saving ? 'save_incomplete' : 'abandoned', 'abandoned_at' => $saving ? null : gmdate('Y-m-d H:i:s'), 'exception_code' => $saving ? 'submission_needs_review' : $p->exception_code, 'next_check' => null], ['id' => $p->id]);
            return;
        }
        $lock = 'vehicle:' . $p->vehicle_id;
        echelon_payments_lock($lock);
        $attempt = echelon_payments_attempt($p->active_attempt);
        if ($attempt->status === 'create_failed') {
            echelon_payments_update('requests', ['next_check' => null, 'engagement' => 'abandoned', 'abandoned_at' => $p->abandoned_at ?: gmdate('Y-m-d H:i:s'), 'hold_active' => 0], ['id' => $id]);
            return;
        }
        $session = echelon_payments_session($attempt);
        if ((get_post_meta($p->reservation_id, '_echelon_status', true) === 'cancelled' || get_post_status($p->reservation_id) !== 'publish' || ($p->state === 'paid' && $p->paid_attempt && $p->paid_attempt !== $attempt->id)) && $session->status === 'open') {
            echelon_payments_stripe()->checkout->sessions->expire($session->id, [], ['idempotency_key' => 'cancel:' . $attempt->id]);
            $session = echelon_payments_stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['payment_intent.latest_charge']]);
        }
        // Retrieve expansions after a recovered create so pending intent state is known.
        if (!is_object($session->payment_intent) && $session->payment_intent) {
            $session = echelon_payments_stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['payment_intent.latest_charge']]);
        }
        echelon_payments_apply_session($p, $attempt, $session);
    } finally {
        if ($lock) echelon_payments_unlock($lock);
        echelon_payments_unlock('request:' . $id);
    }
}

/** Called under the same vehicle lock used by checkout and confirmation. */
function echelon_payments_admin_hold_conflict($reservation) {
    $p = echelon_payments_for_reservation($reservation);
    $start = echelon_parse_reservation_datetime(get_post_meta($reservation, '_echelon_pickup_date', true), get_post_meta($reservation, '_echelon_pickup_time', true));
    $end = echelon_parse_reservation_datetime(get_post_meta($reservation, '_echelon_return_date', true), get_post_meta($reservation, '_echelon_return_time', true));
    if (!$start || !$end) return true;
    return echelon_payments_conflict((int) get_post_meta($reservation, '_echelon_vehicle_id', true), $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $p ? $p->id : '');
}
