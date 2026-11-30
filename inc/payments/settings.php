<?php
if (!defined('ABSPATH')) exit;

function echelon_payments_config($key, $default = '') {
    $name = 'ECHELON_PAYMENTS_' . strtoupper($key);
    return defined($name) ? constant($name) : (($value = getenv($name)) !== false ? $value : $default);
}
function echelon_payments_enabled() {
    return filter_var(echelon_payments_config('enabled', false), FILTER_VALIDATE_BOOLEAN);
}
function echelon_payments_mode() {
    return echelon_payments_config('mode', 'test') === 'live' ? 'live' : 'test';
}
function echelon_payments_scope() {
    return echelon_payments_mode() . ':' . echelon_payments_config('account_id');
}
function echelon_payments_currency() {
    return strtolower((string) echelon_payments_config('currency', 'usd'));
}
function echelon_payments_configuration_error() {
    if (!extension_loaded('curl') || !extension_loaded('mbstring')) return 'php_extensions';
    if (!file_exists(__DIR__ . '/sdk/autoload.php')) return 'sdk_missing';
    // Existing pricing and currency displays are USD. Reject a silent currency conversion.
    if (echelon_payments_currency() !== 'usd') return 'currency_unsupported';
    if (!in_array(echelon_payments_config('mode', 'test'), ['test', 'live'], true)) return 'mode_invalid';
    $prefix = echelon_payments_mode() === 'live' ? 'sk_live_' : 'sk_test_';
    if (strpos((string) echelon_payments_config('secret_key'), $prefix) !== 0) return 'secret_key';
    if (!preg_match('/^acct_[A-Za-z0-9]+$/', (string) echelon_payments_config('account_id'))) return 'account_id';
    if (strpos((string) echelon_payments_config('webhook_secret'), 'whsec_') !== 0) return 'webhook_secret';
    if (echelon_payments_mode() === 'live' && wp_parse_url(home_url(), PHP_URL_SCHEME) !== 'https') return 'https_required';
    if (get_option('echelon_payments_schema') !== '2') return 'schema_missing';
    return '';
}
function echelon_payments_log($code, $id = '') {
    // Never log provider messages, request bodies, URLs or customer data.
    error_log(wp_json_encode(['module' => 'echelon_payments', 'code' => sanitize_key($code), 'payment' => sanitize_key($id)]));
}
function echelon_payments_minor_units($amount) {
    if (!is_numeric($amount) || !is_finite((float) $amount)) throw new RuntimeException('invalid_amount');
    $minor = (int) round((float) $amount * 100, 0, PHP_ROUND_HALF_UP);
    if ($minor < 50 || $minor > 99999999) throw new RuntimeException('amount_out_of_range');
    return $minor;
}
function echelon_payments_token($payment) {
    return hash_hmac('sha256', 'payment:' . $payment->id . ':' . $payment->submission_hash, wp_salt('auth'));
}
function echelon_payments_url($payment) {
    return add_query_arg(['echelon_payment' => $payment->id, 'key' => echelon_payments_token($payment)], home_url('/reservation/'));
}
function echelon_payments_private_headers() {
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
}
