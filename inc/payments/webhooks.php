<?php
if (!defined('ABSPATH')) exit;

function echelon_payments_webhook($request) {
    global $wpdb;
    $body = $request->get_body();
    if (strlen($body) > 1048576) return new WP_Error('payload_size', 'Payload too large.', ['status' => 413]);
    try {
        if (echelon_payments_configuration_error()) throw new RuntimeException('configuration');
        require_once __DIR__ . '/sdk/autoload.php';
        $event = \EchelonPaymentsVendor\Stripe\Webhook::constructEvent($body, $request->get_header('stripe-signature'), echelon_payments_config('webhook_secret'), 300);
    } catch (Throwable $e) { return new WP_Error('signature_invalid', 'Webhook not accepted.', ['status' => 400]); }
    if ((bool) $event->livemode !== (echelon_payments_mode() === 'live') || !empty($event->account)) return new WP_Error('scope_invalid', 'Wrong account scope.', ['status' => 400]);
    // Direct account events are authenticated by this account's endpoint signing secret.
    $types = ['checkout.session.completed', 'checkout.session.expired', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed',
        'payment_intent.payment_failed', 'payment_intent.processing', 'payment_intent.succeeded', 'payment_intent.canceled',
        'charge.failed', 'charge.refunded', 'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed', 'refund.created', 'refund.updated', 'refund.failed'];
    if (!in_array($event->type, $types, true)) return new WP_REST_Response(['received' => true], 200);
    $object = $event->data->object;
    $error = $object->last_payment_error ?? null;
    $summary = [
        'intent' => is_string($object->payment_intent ?? null) ? $object->payment_intent : '',
        'charge' => is_string($object->charge ?? null) ? $object->charge : '',
        'error_code' => sanitize_key($error->code ?? ($object->failure_code ?? '')),
        'decline_code' => sanitize_key($error->decline_code ?? ''),
        'status' => sanitize_key($object->status ?? ''),
        'reason' => sanitize_key($object->reason ?? ''),
        'amount' => (int) ($object->amount ?? 0), 'created' => (int) $event->created,
    ];
    try {
        $table = echelon_payments_table('events');
        $operation = (string) ($object->metadata->echelon_attempt ?? '');
        $result = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (event_id,scope,type,object_id,operation_id,payload,due_at,created_at) VALUES (%s,%s,%s,%s,%s,%s,%s,%s)",
            $event->id, echelon_payments_scope(), $event->type, $object->id, $operation, wp_json_encode($summary), gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')));
        echelon_payments_db($result);
        if (!$wpdb->get_var($wpdb->prepare("SELECT event_id FROM $table WHERE event_id=%s", $event->id))) throw new RuntimeException('inbox_missing');
    } catch (Throwable $e) {
        echelon_payments_log('webhook_persistence_failed');
        return new WP_Error('inbox_unavailable', 'Retry delivery.', ['status' => 503]);
    }
    return new WP_REST_Response(['received' => true], 200);
}
function echelon_payments_process_event($event) {
    global $wpdb;
    if ($event->scope !== echelon_payments_scope()) throw new RuntimeException('event_scope_configuration');
    $summary = json_decode($event->payload, true);
    $table = echelon_payments_table('attempts');
    $attempt = null;
    if ($event->operation_id) $attempt = echelon_payments_attempt($event->operation_id);
    if (!$attempt) $attempt = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE scope=%s AND (session_id=%s OR intent_id=%s OR intent_id=%s) LIMIT 1", $event->scope, $event->object_id, $event->object_id, $summary['intent']));
    if (!$attempt && $summary['charge']) {
        $charge = echelon_payments_stripe()->charges->retrieve($summary['charge']);
        $attempt = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE scope=%s AND intent_id=%s LIMIT 1", $event->scope, (string) $charge->payment_intent));
    }
    // Shared Stripe account can contain unrelated payments; ignore only if no module metadata.
    if (!$attempt) {
        if ($event->operation_id) throw new RuntimeException('event_operation_not_saved');
        return;
    }
    if ($attempt->scope !== $event->scope) throw new RuntimeException('event_scope_mismatch');
    echelon_payments_lock('request:' . $attempt->request_id);
    $vehicle_lock = '';
    try {
        $p = echelon_payments_get($attempt->request_id);
        $vehicle_lock = 'vehicle:' . $p->vehicle_id;
        echelon_payments_lock($vehicle_lock);
        $session = echelon_payments_session($attempt);
        if (!is_object($session->payment_intent) && $session->payment_intent) $session = echelon_payments_stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['payment_intent.latest_charge']]);
        echelon_payments_apply_session($p, $attempt, $session);
        // Preserve immutable event-time failure facts even if a later attempt succeeded.
        echelon_payments_history($p->id, $event->type, array_merge(['event' => $event->event_id, 'object' => $event->object_id], $summary));
        if ($summary['error_code'] && strtotime($attempt->updated_at . ' UTC') <= (int) $summary['created']) {
            echelon_payments_update('attempts', ['error_code' => $summary['error_code'], 'decline_code' => $summary['decline_code']], ['id' => $attempt->id]);
        }
        if (strpos($event->type, 'charge.dispute.') === 0 || $event->type === 'refund.failed') {
            echelon_payments_update('requests', ['exception_code' => strpos($event->type, 'charge.dispute.') === 0 ? 'dispute_review' : 'refund_failed'], ['id' => $p->id]);
        }
    } finally {
        if ($vehicle_lock) echelon_payments_unlock($vehicle_lock);
        echelon_payments_unlock('request:' . $attempt->request_id);
    }
}
