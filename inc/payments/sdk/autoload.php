<?php
/** Stripe PHP v19.0.0, isolated by PHP-Scoper. See scripts/payments/ for rebuild. */
if (!defined('ABSPATH')) exit;
spl_autoload_register(static function ($class) {
    $prefix = 'EchelonPaymentsVendor\\Stripe\\';
    if (strpos($class, $prefix) !== 0) return;
    $relative = substr($class, strlen($prefix));
    if (!preg_match('/^[A-Za-z0-9_\\\\]+$/', $relative)) return;
    $path = __DIR__ . '/lib/' . str_replace('\\', '/', $relative) . '.php';
    if (file_exists($path)) require $path;
});