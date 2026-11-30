<?php
use Symfony\Component\Finder\Finder;
return [
    'prefix' => 'EchelonPaymentsVendor',
    'finders' => [Finder::create()->files()->in(__DIR__ . '/vendor/stripe/stripe-php')->notName('composer.json')->notName('init.php')],
    'exclude-namespaces' => ['Psr\\Log'],
];
