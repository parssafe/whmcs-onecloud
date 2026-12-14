<?php
define('CLIENTAREA', true);
if (!ob_get_level()) { ob_start(); }
require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/OneCloud.php';
require_once __DIR__ . '/lib/ProductConfig.php';

if (empty($_SESSION['adminid'])) {
    http_response_code(403);
    OneCloud_jsonExit(['status' => 'error', 'message' => 'Administrator authentication is required.']);
}
try {
    OneCloud_jsonExit(WHMCS\Module\Server\OneCloud\ProductConfig::action());
} catch (\Throwable $error) {
    http_response_code(403);
    OneCloud_jsonExit(['status' => 'error', 'message' => WHMCS\Module\Server\OneCloud\Runtime::errorMessage($error)]);
}
