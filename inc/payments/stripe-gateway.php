<?php
if (!defined('ABSPATH')) exit;

function echelon_payments_stripe() {
    static $client;
    if ($client) return $client;
    $error = echelon_payments_configuration_error();
    if ($error) throw new RuntimeException('configuration_' . $error);
    require_once __DIR__ . '/sdk/autoload.php';
    $http = new \EchelonPaymentsVendor\Stripe\HttpClient\CurlClient();
    $http->setTimeout(15);
    $http->setConnectTimeout(5);
    \EchelonPaymentsVendor\Stripe\ApiRequestor::setHttpClient(apply_filters('echelon_payments_stripe_http_client', $http));
    $candidate = new \EchelonPaymentsVendor\Stripe\StripeClient([
        'api_key' => echelon_payments_config('secret_key'),
        // Pinned to the version tested by the bundled SDK, not account defaults.
        'stripe_version' => \EchelonPaymentsVendor\Stripe\Util\ApiVersion::CURRENT,
    ]);
    $account = $candidate->accounts->retrieve();
    if ($account->id !== echelon_payments_config('account_id')) {
        $client = null;
        throw new RuntimeException('stripe_account_mismatch');
    }
    $client = $candidate;
    return $client;
}
function echelon_payments_session($attempt) {
    $stripe = echelon_payments_stripe();
    if ($attempt->session_id) {
        return $stripe->checkout->sessions->retrieve($attempt->session_id, ['expand' => ['payment_intent.latest_charge']]);
    }
    // Never repeat an uncertain create after Stripe may have discarded its key.
    if (strtotime($attempt->created_at . ' UTC') < time() - 23 * HOUR_IN_SECONDS) throw new RuntimeException('uncertain_operation_review');
    $params = json_decode($attempt->params, true);
    $payment = echelon_payments_get($attempt->request_id);
    foreach (['success_url', 'cancel_url'] as $key) $params[$key] = str_replace('{{payment_return}}', echelon_payments_url($payment), $params[$key]);
    return $stripe->checkout->sessions->create($params, ['idempotency_key' => 'echelon:' . $attempt->id]);
}
function echelon_payments_safe_error($e) {
    $code = $e instanceof RuntimeException ? $e->getMessage() : 'provider_unavailable';
    if ($e instanceof \EchelonPaymentsVendor\Stripe\Exception\ApiErrorException) {
        $code = $e->getStripeCode() ?: 'provider_error';
    }
    // Whitelist syntax, never retain exception messages containing request/PII.
    return preg_match('/^[a-z][a-z0-9_]{0,79}$/', $code) ? $code : 'payment_error';
}
