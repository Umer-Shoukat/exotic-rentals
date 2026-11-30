<?php
if (!defined('ABSPATH')) exit;

function echelon_payments_table($name) {
    global $wpdb;
    return $wpdb->prefix . 'echelon_pay_' . $name;
}
function echelon_payments_db($result) {
    if ($result === false) throw new RuntimeException('database_write_failed');
    return $result;
}
function echelon_payments_migrate() {
    if (get_option('echelon_payments_schema') === '2') return;
    // Do not create payment tables on unrelated requests unless explicitly enabled/admin.
    if (!echelon_payments_enabled() && !is_admin() && !(defined('WP_CLI') && WP_CLI)) return;
    global $wpdb;
    $lock = 'migrate';
    try {
        echelon_payments_lock($lock);
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $definitions = [
            'requests' => "id varchar(36) NOT NULL, submission_hash char(64) NOT NULL, reservation_id bigint unsigned DEFAULT NULL, vehicle_id bigint unsigned NOT NULL DEFAULT 0, scope varchar(100) NOT NULL, state varchar(24) NOT NULL DEFAULT 'saving', engagement varchar(24) NOT NULL DEFAULT 'created', amount bigint unsigned NOT NULL DEFAULT 0, currency char(3) NOT NULL DEFAULT 'usd', payment_plan varchar(32) DEFAULT NULL, rental_total bigint unsigned DEFAULT NULL, security_deposit bigint unsigned DEFAULT NULL, rental_balance bigint unsigned DEFAULT NULL, received_amount bigint unsigned DEFAULT NULL, pickup_at datetime DEFAULT NULL, return_at datetime DEFAULT NULL, hold_active tinyint NOT NULL DEFAULT 0, quote longtext NOT NULL, exception_code varchar(80) NOT NULL DEFAULT '', active_attempt varchar(36) DEFAULT NULL, paid_attempt varchar(36) DEFAULT NULL, confirmed_at datetime DEFAULT NULL, abandoned_at datetime DEFAULT NULL, recovered_at datetime DEFAULT NULL, created_at datetime NOT NULL, updated_at datetime NOT NULL, next_check datetime DEFAULT NULL, PRIMARY KEY  (id), UNIQUE KEY submission (submission_hash), UNIQUE KEY reservation (reservation_id), KEY due (next_check,id), KEY inventory (vehicle_id,hold_active,pickup_at,return_at), KEY listing (engagement,id), KEY financial (state,id), KEY exceptions (exception_code)",
            'attempts' => "id varchar(36) NOT NULL, request_id varchar(36) NOT NULL, scope varchar(100) NOT NULL, session_id varchar(255) DEFAULT NULL, intent_id varchar(255) DEFAULT NULL, status varchar(40) NOT NULL DEFAULT 'creating', payment_status varchar(40) NOT NULL DEFAULT 'unpaid', intent_status varchar(40) NOT NULL DEFAULT '', payment_method varchar(40) NOT NULL DEFAULT '', charge_id varchar(255) DEFAULT NULL, amount_refunded bigint unsigned NOT NULL DEFAULT 0, error_code varchar(100) NOT NULL DEFAULT '', decline_code varchar(100) NOT NULL DEFAULT '', params longtext NOT NULL, created_at datetime NOT NULL, expires_at datetime DEFAULT NULL, updated_at datetime NOT NULL, PRIMARY KEY  (id), UNIQUE KEY session (scope,session_id), KEY request (request_id,id), KEY intent (intent_id)",
            'events' => "event_id varchar(255) NOT NULL, scope varchar(100) NOT NULL, type varchar(100) NOT NULL, object_id varchar(255) NOT NULL, operation_id varchar(36) NOT NULL DEFAULT '', payload longtext NOT NULL, state varchar(20) NOT NULL DEFAULT 'pending', tries int unsigned NOT NULL DEFAULT 0, due_at datetime NOT NULL, error_code varchar(80) NOT NULL DEFAULT '', created_at datetime NOT NULL, PRIMARY KEY  (event_id), KEY due (state,due_at)",
            'history' => "id bigint unsigned NOT NULL AUTO_INCREMENT, request_id varchar(36) NOT NULL, event_key varchar(255) DEFAULT NULL, kind varchar(100) NOT NULL, detail longtext NOT NULL, created_at datetime NOT NULL, PRIMARY KEY  (id), UNIQUE KEY event_once (event_key), KEY timeline (request_id,id)",
            'outbox' => "id varchar(100) NOT NULL, request_id varchar(36) NOT NULL, audience varchar(20) NOT NULL, state varchar(20) NOT NULL DEFAULT 'pending', tries int unsigned NOT NULL DEFAULT 0, due_at datetime NOT NULL, PRIMARY KEY  (id), KEY due (state,due_at)",
            'limits' => "id char(64) NOT NULL, hits int unsigned NOT NULL DEFAULT 1, expires_at datetime NOT NULL, PRIMARY KEY  (id), KEY expiry (expires_at)",
        ];
        foreach ($definitions as $name => $definition) {
            $sql = 'CREATE TABLE ' . echelon_payments_table($name) . " ($definition) ENGINE=InnoDB $charset;";
            // dbDelta expects one field/index per line.
            $sql = preg_replace('/, (?=[a-zA-Z_]+ (?:varchar|char|bigint|tinyint|longtext|datetime|int)|PRIMARY KEY|UNIQUE KEY|KEY )/', ",\n", $sql);
            dbDelta($sql);
            $engine = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', echelon_payments_table($name)));
            if (!$engine || strtolower($engine->Engine) !== 'innodb') throw new RuntimeException('innodb_required');
        }
        foreach ([$wpdb->posts, $wpdb->postmeta] as $table) {
            $engine = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $table));
            if (!$engine || strtolower($engine->Engine) !== 'innodb') throw new RuntimeException('wordpress_innodb_required');
        }
        foreach (['payment_plan', 'rental_total', 'security_deposit', 'rental_balance', 'received_amount'] as $column) {
            if (!$wpdb->get_row($wpdb->prepare('SHOW COLUMNS FROM ' . echelon_payments_table('requests') . ' LIKE %s', $column))) throw new RuntimeException('amount_migration_incomplete');
        }
        update_option('echelon_payments_schema', '2', false);
    } catch (Throwable $e) {
        echelon_payments_log('migration_failed');
    } finally { echelon_payments_unlock($lock); }
}
function echelon_payments_lock($name) {
    global $wpdb;
    $key = 'ep:' . substr(hash('sha256', $wpdb->prefix . $name), 0, 55);
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 3)', $key)) !== '1') throw new RuntimeException('payment_busy');
}
function echelon_payments_unlock($name) {
    global $wpdb;
    $key = 'ep:' . substr(hash('sha256', $wpdb->prefix . $name), 0, 55);
    $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
}
function echelon_payments_get($id) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . echelon_payments_table('requests') . ' WHERE id=%s', $id));
}
function echelon_payments_for_reservation($id) {
    global $wpdb;
    if (get_option('echelon_payments_schema') !== '2') return null;
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . echelon_payments_table('requests') . ' WHERE reservation_id=%d', $id));
}
function echelon_payments_attempt($id) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . echelon_payments_table('attempts') . ' WHERE id=%s', $id));
}
function echelon_payments_update($table, $data, $where) {
    global $wpdb;
    if ($table === 'requests' || $table === 'attempts') $data['updated_at'] = gmdate('Y-m-d H:i:s');
    echelon_payments_db($wpdb->update(echelon_payments_table($table), $data, $where));
}
function echelon_payments_history($id, $kind, $detail = []) {
    global $wpdb;
    $table = echelon_payments_table('history');
    if (!empty($detail['event'])) {
        echelon_payments_db($wpdb->query($wpdb->prepare("INSERT IGNORE INTO $table (request_id,event_key,kind,detail,created_at) VALUES (%s,%s,%s,%s,%s)", $id, $detail['event'], $kind, wp_json_encode($detail), gmdate('Y-m-d H:i:s'))));
    } else {
        echelon_payments_db($wpdb->insert($table, ['request_id' => $id, 'kind' => $kind, 'detail' => wp_json_encode($detail), 'created_at' => gmdate('Y-m-d H:i:s')]));
    }
}
function echelon_payments_rate_limit($subject, $maximum = 12) {
    global $wpdb;
    $bucket = (int) floor(time() / 3600);
    $key = hash_hmac('sha256', $subject . ':' . $bucket, wp_salt('nonce'));
    $table = echelon_payments_table('limits');
    echelon_payments_db($wpdb->query($wpdb->prepare("INSERT INTO $table (id,hits,expires_at) VALUES (%s,1,%s) ON DUPLICATE KEY UPDATE hits=hits+1", $key, gmdate('Y-m-d H:i:s', time() + 7200))));
    if ((int) $wpdb->get_var($wpdb->prepare("SELECT hits FROM $table WHERE id=%s", $key)) > $maximum) throw new RuntimeException('rate_limited');
}
function echelon_payments_conflict($vehicle, $start, $end, $exclude = '') {
    global $wpdb;
    $sql = 'SELECT id FROM ' . echelon_payments_table('requests') . ' WHERE vehicle_id=%d AND hold_active=1 AND pickup_at<%s AND return_at>%s AND id<>%s LIMIT 1';
    // Expired local timers do not free holds: Stripe must first be reconciled.
    $conflict = $wpdb->get_var($wpdb->prepare($sql, $vehicle, $end, $start, $exclude));
    if ($wpdb->last_error) throw new RuntimeException('inventory_read_failed');
    return (bool) $conflict;
}
function echelon_payments_meta($id, $key, $value) {
    update_post_meta($id, '_echelon_' . $key, $value);
    if ((string) get_post_meta($id, '_echelon_' . $key, true) !== (string) $value) throw new RuntimeException('reservation_write_failed');
}
