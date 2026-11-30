<?php
/** Run after composer install in this directory; ship sdk/, never build dependencies. */
if (PHP_VERSION_ID < 80200) throw new RuntimeException('Build requires PHP 8.2+.');
$theme = dirname(__DIR__, 2);
$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/vendor/humbug/php-scoper/bin/php-scoper')
    . ' add-prefix --config=' . escapeshellarg(__DIR__ . '/scoper.inc.php') . ' --output-dir=' . escapeshellarg(__DIR__ . '/build') . ' --force --no-interaction';
chdir(__DIR__);
passthru($command, $code);
if ($code) exit($code);
function payment_copy_tree($from, $to) {
    if (!is_dir($to)) mkdir($to, 0755, true);
    foreach (new DirectoryIterator($from) as $file) {
        if ($file->isDot()) continue;
        $dest = $to . '/' . $file->getFilename();
        if ($file->isDir()) payment_copy_tree($file->getPathname(), $dest);
        else copy($file->getPathname(), $dest);
    }
}
$source = __DIR__ . '/build';
if (!is_dir($source)) throw new RuntimeException('Scoped SDK output missing.');
$dest = $theme . '/inc/payments/sdk';
payment_copy_tree($source . '/lib', $dest . '/lib');
payment_copy_tree($source . '/data', $dest . '/data');
copy(__DIR__ . '/vendor/stripe/stripe-php/LICENSE', $dest . '/LICENSE');
file_put_contents($dest . '/autoload.php', <<<'AUTOLOAD'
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
AUTOLOAD
);
echo "Scoped Stripe runtime written to inc/payments/sdk.\n";
