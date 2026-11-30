<?php
if (!defined('ABSPATH')) exit;

add_action('admin_menu', static function () {
    add_submenu_page('edit.php?post_type=rental_reservation', 'Payments & Abandoned Checkouts', 'Payments', 'manage_options', 'echelon-payments', 'echelon_payments_admin');
});
add_action('admin_notices', static function () {
    if (!current_user_can('manage_options')) return;
    $error = echelon_payments_enabled() ? echelon_payments_configuration_error() : '';
    if ($error) echo '<div class="notice notice-error"><p>Echelon payments configuration: ' . esc_html($error) . '. Checkout is unavailable until corrected.</p></div>';
    if (get_option('echelon_payments_schema') === '2') {
        global $wpdb;
        $exceptions = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . echelon_payments_table('requests') . " WHERE exception_code<>''");
        $dead = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . echelon_payments_table('events') . " WHERE state='dead'");
        $stale = echelon_payments_enabled() && (int) get_option('echelon_payments_worker_at') < time() - 600;
        if ($exceptions || $dead || $stale) echo '<div class="notice notice-warning"><p>Echelon payments require attention: ' . esc_html($exceptions . ' exceptions, ' . $dead . ' dead webhook events' . ($stale ? ', worker heartbeat missing/stale' : '')) . '. <a href="' . esc_url(admin_url('edit.php?post_type=rental_reservation&page=echelon-payments')) . '">Review payments</a>.</p></div>';
    }
});
add_action('add_meta_boxes', static function () {
    if (current_user_can('manage_options')) add_meta_box('echelon-payment', 'Payment history', static function ($post) {
        $p = echelon_payments_for_reservation($post->ID);
        if (!$p) { echo '<p>No payment checkout linked.</p>'; return; }
        echo '<p>Payment: <strong>' . esc_html($p->state) . '</strong> · Checkout: ' . esc_html($p->engagement) . '</p><p><a href="' . esc_url(admin_url('edit.php?post_type=rental_reservation&page=echelon-payments&payment=' . $p->id)) . '">View attempts and timeline</a></p>';
    }, 'rental_reservation', 'side');
});
function echelon_payments_admin() {
    if (!current_user_can('manage_options')) return;
    global $wpdb;
    echo '<div class="wrap"><h1>Payments & Abandoned Checkouts</h1><p>New checkout: <strong>' . (echelon_payments_enabled() ? 'enabled' : 'disabled') . '</strong> · Currency: ' . esc_html(strtoupper(echelon_payments_currency())) . ' · Cards and eligible card wallets on Stripe · Hold: approximately 30 minutes</p>';
    echo '<p>Webhook: <code>' . esc_html(rest_url('echelon-payments/v1/stripe/webhook')) . '</code></p>';
    if (get_option('echelon_payments_schema') !== '2') { echo '<p>Payment storage is unavailable.</p></div>'; return; }
    $id = sanitize_text_field(wp_unslash($_GET['payment'] ?? ''));
    if ($id && ($p = echelon_payments_get($id))) {
        echo '<h2>Booking and payment</h2><p><a href="' . esc_url(admin_url('post.php?post=' . (int) $p->reservation_id . '&action=edit')) . '">Open reservation and private documents</a></p>';
        $fields = ['id', 'reservation_id', 'state', 'engagement', 'amount', 'currency', 'payment_plan', 'rental_total', 'security_deposit', 'rental_balance', 'received_amount', 'scope', 'hold_active', 'exception_code', 'confirmed_at', 'abandoned_at', 'recovered_at', 'created_at', 'updated_at'];
        echo '<table class="widefat striped"><tbody>';
        foreach ($fields as $field) echo '<tr><th>' . esc_html($field) . '</th><td>' . esc_html((string) $p->$field) . '</td></tr>';
        echo '</tbody></table><h3>Booking and quote snapshot</h3><pre>' . esc_html(wp_json_encode(json_decode($p->quote), JSON_PRETTY_PRINT)) . '</pre>';
        foreach (echelon_payments_terms_lines($p) as $label => $value) echo '<p><strong>' . esc_html($label) . ':</strong> ' . esc_html($value) . '</p>';
        // Contacts/documents remain in the protected reservation, not copied to cart tables.
        echo '<h3>Payment attempts</h3><table class="widefat striped"><thead><tr><th>Attempt / Session / Intent</th><th>Stripe states</th><th>Method / Charge</th><th>Failure / decline</th><th>Refunded minor units</th></tr></thead><tbody>';
        $attempts = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . echelon_payments_table('attempts') . ' WHERE request_id=%s ORDER BY created_at,id LIMIT 100', $id));
        foreach ($attempts as $a) echo '<tr><td>' . esc_html($a->id . ' / ' . $a->session_id . ' / ' . $a->intent_id) . '</td><td>' . esc_html($a->status . ' / ' . $a->payment_status . ' / ' . $a->intent_status) . '</td><td>' . esc_html($a->payment_method . ' / ' . $a->charge_id) . '</td><td>' . esc_html($a->error_code . ' / ' . $a->decline_code) . '</td><td>' . (int) $a->amount_refunded . '</td></tr>';
        echo '</tbody></table><h3>Event timeline (latest 100)</h3><table class="widefat striped"><thead><tr><th>UTC</th><th>Event</th><th>Details</th></tr></thead><tbody>';
        $history = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . echelon_payments_table('history') . ' WHERE request_id=%s ORDER BY id DESC LIMIT 100', $id));
        foreach ($history as $h) echo '<tr><td>' . esc_html($h->created_at) . '</td><td>' . esc_html($h->kind) . '</td><td><code>' . esc_html($h->detail) . '</code></td></tr>';
        echo '</tbody></table>';
        echo '<p>Contact details and documents follow reservation access and retention. Recovery is authenticated by the customer payment URL; do not publish it.</p></div>';
        return;
    }
    $filter = sanitize_key($_GET['state'] ?? '');
    $allowed = ['unpaid', 'processing', 'paid', 'failed', 'expired', 'abandoned', 'recovered', 'exception'];
    echo '<p><a href="' . esc_url(admin_url('edit.php?post_type=rental_reservation&page=echelon-payments')) . '">All</a>';
    foreach ($allowed as $choice) echo ' | <a href="' . esc_url(admin_url('edit.php?post_type=rental_reservation&page=echelon-payments&state=' . $choice)) . '">' . esc_html(ucfirst($choice)) . '</a>';
    echo '</p>';
    $where = '1=1'; $args = [];
    if ($filter === 'abandoned') { $where .= ' AND engagement=%s'; $args[] = 'abandoned'; }
    elseif ($filter === 'recovered') { $where .= ' AND engagement=%s'; $args[] = 'recovered'; }
    elseif ($filter === 'failed' || $filter === 'expired') {
        $attempts = echelon_payments_table('attempts');
        $requests = echelon_payments_table('requests');
        $where .= " AND state='unpaid' AND EXISTS (SELECT 1 FROM $attempts a WHERE a.id=$requests.active_attempt AND " . ($filter === 'expired' ? "a.status='expired'" : "a.error_code<>''") . ')';
    }
    elseif ($filter === 'exception') $where .= " AND exception_code<>''";
    elseif (in_array($filter, ['unpaid', 'processing', 'paid'], true)) { $where .= ' AND state=%s'; $args[] = $filter; }
    $before = sanitize_text_field(wp_unslash($_GET['before'] ?? ''));
    if ($before) { $where .= ' AND id<%s'; $args[] = $before; }
    $sql = 'SELECT * FROM ' . echelon_payments_table('requests') . " WHERE $where ORDER BY id DESC LIMIT 51";
    $rows = $wpdb->get_results($args ? $wpdb->prepare($sql, $args) : $sql);
    $more = count($rows) > 50; $rows = array_slice($rows, 0, 50);
    echo '<table class="widefat striped"><thead><tr><th>Reference / Customer</th><th>Payment / Checkout</th><th>Amount</th><th>Exception</th><th>Created UTC</th></tr></thead><tbody>';
    foreach ($rows as $p) {
        echo '<tr><td><a href="' . esc_url(admin_url('edit.php?post_type=rental_reservation&page=echelon-payments&payment=' . $p->id)) . '">' . esc_html(get_post_meta($p->reservation_id, '_echelon_reference', true) ?: $p->id) . '</a><br>' . esc_html(get_post_meta($p->reservation_id, '_echelon_customer_name', true)) . '</td><td>' . esc_html($p->state . ' / ' . $p->engagement) . '</td><td>' . esc_html(strtoupper($p->currency) . ' ' . number_format($p->amount / 100, 2)) . '</td><td>' . esc_html($p->exception_code) . '</td><td>' . esc_html($p->created_at) . '</td></tr>';
    }
    echo '</tbody></table>';
    if ($more) echo '<p><a href="' . esc_url(add_query_arg(['before' => end($rows)->id])) . '">Next page</a></p>';
    echo '</div>';
}

// Do not orphan audit/abandoned-cart contact and document references accidentally.
add_filter('pre_delete_post', static function ($delete, $post) {
    if ($post->post_type === 'rental_reservation' && echelon_payments_for_reservation($post->ID)) return false;
    return $delete;
}, 10, 2);
