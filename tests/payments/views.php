<?php
if (!function_exists('get_field')) {
    function get_field($key, $id = false) { return $id ? get_post_meta($id, $key, true) : null; }
}
require __DIR__ . '/bootstrap.php';
$vehicle = wp_insert_post(['post_type' => 'fleet_vehicle', 'post_status' => 'publish', 'post_title' => 'Form render vehicle']);
update_post_meta($vehicle, 'price_per_hour', 100);
update_post_meta($vehicle, 'daily_rental_security_deposit', '350.50');
$location = wp_insert_post(['post_type' => 'location', 'post_status' => 'publish', 'post_title' => 'Form render location']);
ob_start(); require dirname(__DIR__, 2) . '/page-reservation.php'; $html = ob_get_clean();
foreach ([1, 2, 3, 4] as $step) if (strpos($html, 'data-step="' . $step . '"') === false) throw new RuntimeException('Existing form step missing.');
foreach (['vehicle_id', 'pickup_date', 'return_date', 'customer_name', 'licence_front', 'insurance_document', 'terms_accepted'] as $field) if (strpos($html, 'name="' . $field . '"') === false) throw new RuntimeException('Existing field missing.');
$enabled = echelon_payments_enabled();
if ($enabled) {
    if (!preg_match('/<input[^>]*name="pay_full_rental"[^>]*>/', $html, $choice) || strpos($choice[0], 'checked') !== false || strpos($html, 'data-vehicle-deposit-minor="35050"') === false || strpos($html, 'data-payment-breakdown') === false) throw new RuntimeException('Service payment UI/default missing.');
    if (strpos($html, 'name="echelon_quote_minor"') === false || strpos($html, '>Pay ') === false || strpos($html, 'class="reservation-payment-methods"') === false) throw new RuntimeException('Checkout additions missing.');
} elseif (strpos($html, 'name="pay_full_rental"') !== false || strpos($html, 'data-payment-breakdown') !== false || strpos($html, 'Confirm Reservation') === false || strpos($html, 'name="echelon_quote_minor"') !== false) throw new RuntimeException('Legacy form behavior changed.');
file_put_contents('/tmp/echelon-payment-form-' . ($enabled ? 'enabled' : 'disabled') . '.html', $html);
wp_set_current_user(1);
ob_start(); echelon_payments_admin(); $admin = ob_get_clean();
if (strpos($admin, 'Payments &amp; Abandoned') === false && strpos($admin, 'Payments & Abandoned Checkouts') === false) throw new RuntimeException('Payment administration missing.');
echo 'PASS: ' . ($enabled ? 'enabled Pay/method display' : 'disabled legacy submit') . "; four booking steps and existing fields preserved; admin list rendered.\n";
