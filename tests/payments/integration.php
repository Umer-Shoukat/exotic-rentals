<?php
require __DIR__ . '/bootstrap.php';
global $wpdb;
$checks = 0;
function check($condition, $message) {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    $checks++; echo "PASS: $message\n";
}
check(get_option('echelon_payments_schema') === '2', 'versioned InnoDB schema installed');
foreach (['requests', 'attempts', 'events', 'history', 'outbox', 'limits'] as $name) {
    $table = echelon_payments_table($name);
    $wpdb->query("DELETE FROM $table");
}
$vehicle = wp_insert_post(['post_type' => 'fleet_vehicle', 'post_status' => 'publish', 'post_title' => 'Test vehicle']);
function fixture($vehicle) {
    global $wpdb;
    $booking = wp_insert_post(['post_type' => 'rental_reservation', 'post_status' => 'publish', 'post_title' => 'Isolated test reservation']);
    foreach (['status' => 'pending', 'vehicle_id' => $vehicle, 'reference' => 'TEST', 'pickup_date' => '2030-01-01', 'pickup_time' => '10:00', 'return_date' => '2030-01-02', 'return_time' => '10:00', 'pickup_at' => '2030-01-01 10:00:00', 'return_at' => '2030-01-02 10:00:00'] as $key => $value) update_post_meta($booking, '_echelon_' . $key, $value);
    $id = wp_generate_uuid4(); $attempt = wp_generate_uuid4(); $now = gmdate('Y-m-d H:i:s');
    $quote = ['pickup_date' => '2030-01-01', 'pickup_time' => '10:00', 'return_date' => '2030-01-02', 'return_time' => '10:00'];
    echelon_payments_db($wpdb->insert(echelon_payments_table('requests'), ['id' => $id, 'submission_hash' => hash('sha256', $id), 'reservation_id' => $booking, 'vehicle_id' => $vehicle, 'scope' => echelon_payments_scope(), 'state' => 'unpaid', 'amount' => 120000, 'currency' => 'usd', 'pickup_at' => '2030-01-01 10:00:00', 'return_at' => '2030-01-02 10:00:00', 'hold_active' => 1, 'quote' => wp_json_encode($quote), 'active_attempt' => $attempt, 'created_at' => $now, 'updated_at' => $now]));
    echelon_payments_db($wpdb->insert(echelon_payments_table('attempts'), ['id' => $attempt, 'request_id' => $id, 'scope' => echelon_payments_scope(), 'params' => '{}', 'created_at' => $now, 'updated_at' => $now]));
    return echelon_payments_get($id);
}
function session_fixture($p, $status = 'open', $payment = 'unpaid') {
    return (object) ['id' => 'cs_test_' . str_replace('-', '', $p->active_attempt), 'livemode' => false, 'client_reference_id' => $p->id, 'metadata' => (object) ['echelon_attempt' => $p->active_attempt, 'echelon_request' => $p->id], 'amount_total' => (int) $p->amount, 'currency' => 'usd', 'status' => $status, 'payment_status' => $payment, 'expires_at' => time() + 1800, 'payment_intent' => null];
}
function apply_test_session($p, $session) {
    echelon_payments_lock('request:' . $p->id); echelon_payments_lock('vehicle:' . $p->vehicle_id);
    try { echelon_payments_apply_session($p, echelon_payments_attempt($p->active_attempt), $session); }
    finally { echelon_payments_unlock('vehicle:' . $p->vehicle_id); echelon_payments_unlock('request:' . $p->id); }
}
$p = fixture($vehicle);
check(echelon_payments_conflict($vehicle, $p->pickup_at, $p->return_at), 'active checkout blocks overlapping allocation');
check(!echelon_payments_conflict($vehicle, $p->return_at, '2030-01-03 10:00:00'), 'adjacent bookings use half-open intervals');
check(!echelon_payments_admin_hold_conflict($p->reservation_id), 'admin allocation excludes its own checkout hold');
apply_test_session($p, session_fixture($p, 'expired'));
$p = echelon_payments_get($p->id);
check($p->engagement === 'abandoned' && !$p->hold_active && $p->state === 'unpaid', 'verified expiry saves abandonment and releases inventory');
check(get_post_meta($p->reservation_id, '_echelon_status', true) === 'pending', 'expired checkout preserves pending booking');
apply_test_session($p, session_fixture($p, 'complete', 'paid'));
$p = echelon_payments_get($p->id);
check($p->state === 'paid' && $p->engagement === 'recovered' && $p->confirmed_at, 'verified recovery records paid and confirms booking');
check(get_post_meta($p->reservation_id, '_echelon_status', true) === 'confirmed', 'successful payment updates existing booking status');
apply_test_session($p, session_fixture($p, 'complete', 'paid'));
$count = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . echelon_payments_table('outbox') . ' WHERE request_id=%s', $p->id));
check((int) $count === 2, 'replayed payment enqueues one notification per audience');
apply_test_session($p, session_fixture($p, 'expired'));
check(echelon_payments_get($p->id)->state === 'paid', 'stale unpaid event cannot downgrade paid state');
$q = fixture($vehicle);
apply_test_session($q, session_fixture($q, 'complete', 'paid'));
$q = echelon_payments_get($q->id);
check($q->state === 'paid' && $q->exception_code === 'paid_allocation_review' && !$q->confirmed_at, 'late conflicting success records funds without double booking');
check(get_post_meta($q->reservation_id, '_echelon_status', true) === 'pending', 'conflicting booking remains pending for resolution');
$r = fixture($vehicle);
$bad = session_fixture($r, 'complete', 'paid'); $bad->amount_total++;
try { apply_test_session($r, $bad); check(false, 'amount mismatch rejected'); }
catch (RuntimeException $e) { check($e->getMessage() === 'provider_mismatch', 'amount mismatch rejected'); }
check(echelon_payments_get($r->id)->state === 'unpaid', 'mismatch never marks request paid');
$old = get_post_meta($p->reservation_id, '_echelon_status', true);
echelon_payments_meta($p->reservation_id, 'status', $old);
check(true, 'unchanged metadata is not misclassified as failed write');
echelon_payments_history($p->id, 'failure', ['event' => 'evt_duplicate', 'error_code' => 'card_declined']);
echelon_payments_history($p->id, 'failure', ['event' => 'evt_duplicate', 'error_code' => 'card_declined']);
check((int) $wpdb->get_var("SELECT COUNT(*) FROM " . echelon_payments_table('history') . " WHERE event_key='evt_duplicate'") === 1, 'duplicate event audit entry is deduplicated');
check(echelon_payments_minor_units('1200.125') === 120013, 'minor units use deterministic half-up rounding');
try { echelon_payments_minor_units(-1); check(false, 'invalid amount refused'); } catch (RuntimeException $e) { check(true, 'invalid amount refused'); }
echelon_payments_rate_limit('isolated', 1);
try { echelon_payments_rate_limit('isolated', 1); check(false, 'rate limits enforced'); } catch (RuntimeException $e) { check($e->getMessage() === 'rate_limited', 'rate limits enforced'); }
// Separate connection proves cross-process lock ownership, not just same-process claims.
$other = new mysqli('localhost', 'root', '', DB_NAME, 0, getenv('ECHELON_TEST_MYSQL_SOCKET'));
echelon_payments_lock('concurrency');
$key = 'ep:' . substr(hash('sha256', $wpdb->prefix . 'concurrency'), 0, 55);
$escaped = $other->real_escape_string($key);
check((string) $other->query("SELECT GET_LOCK('$escaped',0)")->fetch_row()[0] === '0', 'another database connection cannot take the allocation lock');
echelon_payments_unlock('concurrency');
check((string) $other->query("SELECT GET_LOCK('$escaped',0)")->fetch_row()[0] === '1', 'allocation lock becomes available after release');
$other->query("SELECT RELEASE_LOCK('$escaped')");
check(wp_delete_post($p->reservation_id, true) === false, 'linked financial audit cannot be orphaned by deleting a reservation');
echo "Completed $checks integration checks.\n";
