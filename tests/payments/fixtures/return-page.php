<?php
// Standalone rendering fixture: no WordPress database or Stripe requests.
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);
$scenario = $argv[1] ?? 'launch';
$fixture = (object) ['id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa', 'created_at' => gmdate('Y-m-d H:i:s'), 'active_attempt' => 'attempt', 'reservation_id' => 1, 'state' => $scenario === 'paid' ? 'paid' : ($scenario === 'processing' ? 'processing' : 'unpaid'), 'engagement' => 'checkout_open', 'confirmed_at' => $scenario === 'paid' ? gmdate('Y-m-d H:i:s') : null, 'currency' => 'usd', 'amount' => 10000];
$fixture->exception_code = in_array($scenario, ['unavailable', 'available_again'], true) ? 'vehicle_unavailable' : '';
function echelon_payments_booking_conflict($p) { return $GLOBALS['scenario'] !== 'available_again'; }
$_GET = ['echelon_payment' => $fixture->id, 'key' => str_repeat('a', 64)];
if ($scenario !== 'back') $_GET['checkout'] = '1';
$_REQUEST = $_GET;
function sanitize_text_field($value) { return $value; }
function sanitize_key($value) { return $value; }
function wp_unslash($value) { return $value; }
function is_page_template($value) { return false; }
function is_page($value) { return false; }
function echelon_payments_private_headers() {}
function echelon_payments_get($id) { return $GLOBALS['fixture']; }
function echelon_payments_token($p) { return str_repeat('a', 64); }
function echelon_payments_rate_limit($key, $limit) {}
function echelon_payments_reconcile($id) {}
function echelon_payments_enabled() { return true; }
function echelon_payments_log($code, $id = '') {}
function echelon_payments_safe_error($error) { return $error->getMessage(); }
function echelon_payments_start($id) {
    if ($GLOBALS['scenario'] === 'failure') throw new RuntimeException('fixture_failure');
    return $GLOBALS['scenario'] === 'unsafe' ? 'https://example.test/unsafe' : 'https://checkout.stripe.com/c/pay/cs_test_fixture';
}
function wp_parse_url($url, $component) { return parse_url($url, $component); }
function get_post_meta($id, $key, $single) { return $key === '_echelon_status' ? ($GLOBALS['scenario'] === 'cancelled' ? 'cancelled' : ($GLOBALS['scenario'] === 'paid' ? 'confirmed' : 'pending')) : 'QA-REFERENCE'; }
function get_header() {}
function get_footer() {}
function esc_html($value) { return htmlspecialchars($value, ENT_QUOTES); }
function __($value, $domain) { return $value; }
function esc_html__($value, $domain) { return esc_html($value); }
function esc_attr($value) { return esc_html($value); }
function esc_url($value) { return esc_html($value); }
function home_url($path) { return 'https://example.test' . $path; }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function wp_nonce_field($action) {}
function echelon_payments_terms_lines($p) { return []; }
function echelon_payments_url($p) { return 'https://example.test/reservation/?echelon_payment=' . $p->id . '&key=' . str_repeat('a', 64); }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
// Load the actual URL guard while replacing provider operations with this fixture.
$service = file_get_contents(dirname(__DIR__, 3) . '/inc/payments/service.php');
if (!preg_match('/function echelon_payments_checkout_url\(\$url\) \{.*?\n\}/s', $service, $guard)) throw new RuntimeException('Checkout URL guard missing');
eval($guard[0]);
require dirname(__DIR__, 3) . '/inc/payments/rest-api.php';
echelon_payments_customer_page();
