<?php
/** Database-free boundary checks for the public advisory endpoint. */
define('ABSPATH', __DIR__);
class WP_Error { public function __construct(public $code, public $message, public $data) {} }
class WP_REST_Response { public function __construct(public $data, public $status) {} }
class AvailabilityRequest {
    public function __construct(public $input) {}
    public function get_param($key) { return $this->input[$key] ?? null; }
}
$enabled = true; $confirmed = false; $held = false; $failure = ''; $hold_args = [];
function echelon_payments_private_headers() {}
function echelon_payments_enabled() { return $GLOBALS['enabled']; }
function get_option($key) { return '2'; }
function sanitize_text_field($value) { return trim($value); }
function absint($value) { return abs((int) $value); }
function get_post_type($id) { return $id === 2286 ? 'fleet_vehicle' : 'post'; }
function get_post_status($id) { return 'publish'; }
function wp_timezone() { return new DateTimeZone('America/New_York'); }
function wp_unslash($value) { return $value; }
function echelon_payments_rate_limit($key, $limit) { if ($GLOBALS['failure']) throw new RuntimeException($GLOBALS['failure']); }
function echelon_reservation_has_confirmed_conflict(...$args) { return $GLOBALS['confirmed']; }
function echelon_payments_conflict(...$args) { $GLOBALS['hold_args'] = $args; return $GLOBALS['held']; }
function echelon_payments_log($code) {}
// Reuse the real date parser, not a second implementation in this fixture.
$source = file_get_contents(dirname(__DIR__, 2) . '/inc/reservations.php');
if (!preg_match('/function echelon_parse_reservation_datetime\(.*?\n\}/s', $source, $parser)) throw new RuntimeException('Date parser missing');
eval($parser[0]);
require dirname(__DIR__, 2) . '/inc/payments/rest-api.php';
$input = ['vehicle_id' => '2286', 'pickup_date' => '06/12/2030', 'pickup_time' => '12:00', 'return_date' => '07/12/2030', 'return_time' => '12:00'];
function verify($value, $message) { if (!$value) throw new RuntimeException($message); }
$check = static fn($values) => echelon_payments_availability(new AvailabilityRequest($values));
$result = $check($input);
verify($result instanceof WP_REST_Response && $result->data === ['available' => true], 'Available response discloses only boolean');
verify($hold_args === [2286, '2030-12-06 17:00:00', '2030-12-07 17:00:00'], 'Inventory check uses server timezone converted to UTC');
$confirmed = true; verify($check($input)->data === ['available' => false], 'Confirmed reservation blocks availability');
$confirmed = false; $held = true; verify($check($input)->data === ['available' => false], 'Checkout inventory hold blocks availability');
$held = false;
foreach ([['vehicle_id' => '2286bad'], ['vehicle_id' => ['2286']], ['vehicle_id' => '999'], ['pickup_date' => '31/02/2030'], ['return_date' => '05/12/2030'], ['return_time' => '25:00'], ['pickup_time' => null]] as $invalid) {
    $result = $check(array_replace($input, $invalid));
    verify($result instanceof WP_Error && $result->data['status'] === 400, 'Invalid selection rejected');
}
$failure = 'rate_limited'; verify($check($input)->data['status'] === 429, 'Rate limit is explicit');
$failure = 'database_unavailable'; verify($check($input)->data['status'] === 503, 'Infrastructure failure never claims availability');
$failure = ''; $enabled = false; verify($check($input)->data['status'] === 503, 'Disabled checkout preserves legacy behavior');
echo "PASS: availability/holds, timezone conversion, invalid inputs, rate limits, unavailable infrastructure and minimal response.\n";
