<?php
if (!defined('WHMCS')) { exit; }
include __DIR__ . '/product-data.php';
$pages = [
    'products' => 'product-catalog.php', 'import' => 'product-import.php',
    'pricing' => 'product-pricing.php', 'os' => 'product-options.php',
    'locations' => 'product-options.php', 'ipv4' => 'product-options.php',
    'service-settings' => 'service-defaults.php', 'notifications' => 'traffic-email.php',
];
if (isset($pages[$tab])) { include __DIR__ . '/' . $pages[$tab]; }
