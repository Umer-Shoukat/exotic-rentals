<?php
/** Theme-owned Stripe payments. Disabling checkout never disables reconciliation. */
if (!defined('ABSPATH')) exit;

foreach (['settings', 'terms', 'repository', 'stripe-gateway', 'service', 'webhooks', 'jobs', 'rest-api', 'admin'] as $module) {
    require_once __DIR__ . '/' . $module . '.php';
}
add_action('init', 'echelon_payments_migrate', 5);
add_action('rest_api_init', 'echelon_payments_routes');
add_action('template_redirect', 'echelon_payments_customer_page', 1);
add_action('admin_post_echelon_payment_retry', 'echelon_payments_retry');
add_action('admin_post_nopriv_echelon_payment_retry', 'echelon_payments_retry');
add_action('echelon_payment_tick', 'echelon_payments_run');
add_action('init', static function () {
    if (!wp_next_scheduled('echelon_payment_tick')) wp_schedule_event(time() + 60, 'echelon_payment_minute', 'echelon_payment_tick');
});
add_filter('cron_schedules', static function ($schedules) {
    $schedules['echelon_payment_minute'] = ['interval' => 60, 'display' => 'Payment reconciliation every minute'];
    return $schedules;
});
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('echelon payments replay', static function ($args) {
        global $wpdb;
        $id = $args[0] ?? '';
        if (!preg_match('/^evt_[A-Za-z0-9_]+$/', $id)) WP_CLI::error('Provide a Stripe event ID.');
        echelon_payments_update('events', ['state' => 'pending', 'tries' => 0, 'due_at' => gmdate('Y-m-d H:i:s')], ['event_id' => $id]);
        WP_CLI::success('Event queued for replay.');
    });
    WP_CLI::add_command('echelon payments attach', static function ($args) {
        [$id, $session_id] = array_pad($args, 2, '');
        if (!preg_match('/^[a-f0-9-]{36}$/', $id) || !preg_match('/^cs_[A-Za-z0-9_]+$/', $session_id)) WP_CLI::error('Provide a local request UUID and Stripe Session ID.');
        echelon_payments_lock('request:' . $id);
        $lock = '';
        try {
            $p = echelon_payments_get($id);
            if (!$p || !$p->active_attempt) throw new RuntimeException('payment_missing');
            $lock = 'vehicle:' . $p->vehicle_id;
            echelon_payments_lock($lock);
            $session = echelon_payments_stripe()->checkout->sessions->retrieve($session_id, ['expand' => ['payment_intent.latest_charge']]);
            echelon_payments_apply_session($p, echelon_payments_attempt($p->active_attempt), $session);
            echelon_payments_history($id, 'operator_session_attached', ['session' => $session_id]);
            WP_CLI::success('Verified Stripe Session linked and reconciled.');
        } catch (Throwable $e) { WP_CLI::error(echelon_payments_safe_error($e), false); }
        finally { if ($lock) echelon_payments_unlock($lock); echelon_payments_unlock('request:' . $id); }
    });
    WP_CLI::add_command('echelon payments run', static function () {
        echelon_payments_run();
        WP_CLI::success('Payment inbox, reconciliation and notifications processed.');
    });
}
