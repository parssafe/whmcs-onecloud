<?php

if (!defined("WHMCS")) {
    exit("This file cannot be accessed directly");
}
if (defined('ONECLOUD_HOOKS_REGISTERED')) {
    return;
}
define('ONECLOUD_HOOKS_REGISTERED', true);

$oneCloudLoadServerLibrary = function () {
    static $loaded = false;
    if ($loaded || class_exists("WHMCS\\Module\\Server\\OneCloud\\OneCloudSync")) {
        $loaded = true;
        return true;
    }

    foreach ([
        __DIR__ . "/../../modules/servers/OneCloud/lib/OneCloud.php",
        __DIR__ . "/../../servers/OneCloud/lib/OneCloud.php",
    ] as $oneCloudLib) {
        if (file_exists($oneCloudLib)) {
            require_once $oneCloudLib;
            break;
        }
    }

    $loaded = class_exists("WHMCS\\Module\\Server\\OneCloud\\OneCloudSync");
    return $loaded;
};

$oneCloudLoadAddonLibrary = function () use ($oneCloudLoadServerLibrary) {
    static $loaded = false;
    if ($loaded || function_exists("OneCloud_refreshAdminVmCache")) {
        $loaded = true;
        return true;
    }

    $oneCloudLoadServerLibrary();
    $oneCloudAddonFile = __DIR__ . "/../../modules/addons/OneCloud/OneCloud.php";
    if (file_exists($oneCloudAddonFile)) {
        require_once $oneCloudAddonFile;
    }

    $loaded = function_exists("OneCloud_refreshAdminVmCache");
    return $loaded;
};

$oneCloudCronLog = function ($prefix, $error) {
    if (!function_exists("logActivity")) {
        return;
    }

    try {
        $message = 'Module hook could not complete. Existing data was preserved.';
        if (class_exists('WHMCS\\Module\\Server\\OneCloud\\Runtime', false)) {
            $message = $error instanceof \Throwable
                ? WHMCS\Module\Server\OneCloud\Runtime::adminErrorMessage($error)
                : WHMCS\Module\Server\OneCloud\Runtime::redactText(is_scalar($error) ? (string) $error : 'Unknown error');
        }
        $message = substr(preg_replace("/[\x00-\x1F\x7F]/", " ", trim($message)), 0, 500);
        logActivity($prefix . ($message !== "" ? $message : "Unknown error"));
    } catch (\Throwable $ignored) {
        // A failed logger must not interrupt other cron hooks.
    }
};

$oneCloudRunLocationSync = function () use ($oneCloudLoadServerLibrary, $oneCloudLoadAddonLibrary, $oneCloudCronLog) {
    static $ranThisRequest = false;
    if ($ranThisRequest) {
        return;
    }
    $ranThisRequest = true;

    try {
        if (!$oneCloudLoadServerLibrary()) {
            return;
        }

        if (WHMCS\Module\Server\OneCloud\OneCloudSync::locationSyncSchedule() === "off") {
            return;
        }

        $addonLoaded = $oneCloudLoadAddonLibrary();

        if ($addonLoaded && function_exists("OneCloud_vmInventoryRefreshDue") && function_exists("OneCloud_adminVmCacheRead") && function_exists("OneCloud_configSetting") && OneCloud_vmInventoryRefreshDue()) {
            $locationStatus = WHMCS\Module\Server\OneCloud\OneCloudSync::latestStatus();
            $lastLocationBatch = isset($locationStatus->last_batch_run) ? strtotime((string) $locationStatus->last_batch_run) : false;
            $inventoryCache = OneCloud_adminVmCacheRead();
            $lastInventoryAttemptValue = OneCloud_configSetting("OneCloudAdminVmLastAttempt", isset($inventoryCache["updated_at"]) ? $inventoryCache["updated_at"] : "");
            $lastInventoryAttempt = $lastInventoryAttemptValue !== "" ? strtotime((string) $lastInventoryAttemptValue) : false;
            if ($lastLocationBatch && (!$lastInventoryAttempt || $lastLocationBatch > $lastInventoryAttempt)) {
                return;
            }
        }

        $api = new WHMCS\Module\Server\OneCloud\OneCloud();
        if (method_exists($api, "setRequestTimeouts")) {
            $api->setRequestTimeouts(8, 35, 1);
        }
        $sync = new WHMCS\Module\Server\OneCloud\OneCloudSync($api);
        if ($sync->shouldRunScheduledSync()) {
            $GLOBALS["OneCloudLocationSyncRanThisCron"] = true;
            $result = $sync->syncLocationsCronBatch();
            if (isset($result["status"]) && in_array($result["status"], ["error", "warning"], true)) {
                $oneCloudCronLog("OneCloud location cron sync failed: ", isset($result["message"]) ? $result["message"] : "Unknown error");
            }
        }
    } catch (\Throwable $e) {
        $oneCloudCronLog("OneCloud location cron isolated failure: ", $e);
    }
};

add_hook('AfterCronJob', 99988, function () use ($oneCloudCronLog) {
    try {
        require_once __DIR__ . '/../../modules/servers/OneCloud/OneCloud.php';
        WHMCS\Module\Server\OneCloud\OperationRecovery::monitor();
        WhmcsPaidResumeV1::drain('OneCloud');
    } catch (\Throwable $e) { $oneCloudCronLog('OneCloud operation monitor preserved existing records: ', $e); }
});

add_hook('AfterCronJob', 99989, function () use ($oneCloudCronLog) {
    static $ran = false;
    if ($ran) {
        return;
    }
    $ran = true;
    try {
        require_once __DIR__ . '/../../modules/servers/OneCloud/OneCloud.php';
        require_once __DIR__ . '/../../modules/servers/OneCloud/lib/ProductStock.php';
        try {
            if (!\WHMCS\Module\Server\OneCloud\Runtime::read('order.display.v1')) {
                \WHMCS\Module\Server\OneCloud\Ipv4Options::relabel();
                \WHMCS\Module\Server\OneCloud\OsPolicy::enforce();
                \WHMCS\Module\Server\OneCloud\Runtime::write('order.display.v1', ['at' => time()]);
            }
        } catch (\Throwable $e) { $oneCloudCronLog('OneCloud order display migration preserved existing data: ', $e); }
        \WHMCS\Module\Server\OneCloud\ProductStock::batch();
    } catch (\Throwable $e) {
        $oneCloudCronLog('OneCloud stock sync preserved existing stock: ', $e);
    }
});

// Run after normal automation and third-party provisioning hooks.
add_hook("AfterCronJob", 99990, $oneCloudRunLocationSync);

$oneCloudRefreshVmInventory = function () use ($oneCloudLoadServerLibrary, $oneCloudLoadAddonLibrary, $oneCloudCronLog) {
    static $ranThisRequest = false;
    if ($ranThisRequest) {
        return;
    }
    $ranThisRequest = true;

    try {
        if (!$oneCloudLoadServerLibrary() || WHMCS\Module\Server\OneCloud\OneCloud::addonSetting("VmInventorySyncSchedule", "six_hours") === "off") {
            return;
        }
        if (!$oneCloudLoadAddonLibrary() || !function_exists("OneCloud_vmInventoryRefreshDue") || !function_exists("OneCloud_refreshAdminVmCache")) {
            return;
        }
        if (!empty($GLOBALS["OneCloudLocationSyncRanThisCron"])) {
            return;
        }

        if (!OneCloud_vmInventoryRefreshDue()) {
            return;
        }
        $GLOBALS['OneCloudInventoryRanThisCron'] = true;
        OneCloud_refreshAdminVmCache(48, "cron");
    } catch (\Throwable $e) {
        $oneCloudCronLog("OneCloud VM inventory cron isolated failure: ", $e);
    }
};

add_hook("AfterCronJob", 99991, $oneCloudRefreshVmInventory);

add_hook('AfterCronJob', 99992, function () use ($oneCloudCronLog) {
    if (!empty($GLOBALS['OneCloudLocationSyncRanThisCron']) || !empty($GLOBALS['OneCloudInventoryRanThisCron'])) {
        return;
    }
    try {
        require_once __DIR__ . '/../../modules/servers/OneCloud/OneCloud.php';
        require_once __DIR__ . '/../../modules/servers/OneCloud/lib/ServiceMonitor.php';
        WHMCS\Module\Server\OneCloud\ServiceMonitor::run();
    } catch (\Throwable $error) {
        $oneCloudCronLog('OneCloud traffic monitor isolated failure: ', $error);
    }
});

add_hook('OrderProductPricingOverride', 50, function ($vars) {
    $pid = (int) ($vars['pid'] ?? 0);
    if (!$pid || WHMCS\Database\Capsule::table('tblproducts')->where('id', $pid)->value('servertype') !== 'OneCloud') {
        return [];
    }
    try {
        require_once __DIR__ . '/../../modules/servers/OneCloud/OneCloud.php';
        require_once __DIR__ . '/../../modules/servers/OneCloud/lib/Pricing.php';
        $quote = WHMCS\Module\Server\OneCloud\Pricing::quote($pid, $vars['proddata']['billingcycle'] ?? '', WHMCS\Module\Server\OneCloud\Pricing::currencyId((int) ($_SESSION['uid'] ?? 0)));
        if (!$quote) {
            return [];
        }
        $submitting = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET';
        if (!$submitting) {
            $_SESSION['onecloud_price_review'][($vars['key'] ?? '') . ':' . $pid] = $quote['signature'];
        }
        return ['recurring' => $quote['recurring']];
    } catch (\Throwable $e) {
        unset($_SESSION['onecloud_price_review'][($vars['key'] ?? '') . ':' . $pid]);
        // Checkout validation will refuse an unconfirmed managed price; no invoice is modified.
        return [];
    }
});

add_hook('ShoppingCartValidateCheckout', 50, function ($vars) {
    $items = $_SESSION['cart']['products'] ?? [];
    if (!is_array($items) || !$items) {
        return [];
    }
    $ids = [];
    foreach ($items as $item) {
        if (is_array($item) && is_scalar($item['pid'] ?? null)) {
            $ids[] = (int) $item['pid'];
        }
    }
    if (!$ids) {
        return [];
    }
    $onecloud = WHMCS\Database\Capsule::table('tblproducts')->whereIn('id', $ids)->where('servertype', 'OneCloud')->value('id');
    if (!$onecloud) {
        return [];
    }
    try {
        require_once __DIR__ . '/../../modules/servers/OneCloud/OneCloud.php';
        require_once __DIR__ . '/../../modules/servers/OneCloud/lib/OrderGuard.php';
        return WHMCS\Module\Server\OneCloud\OrderGuard::validate($items, (int) ($vars['clientId'] ?? $_SESSION['uid'] ?? 0));
    } catch (\Throwable $e) {
        return ['OneCloud availability could not be checked. Please retry or contact support.'];
    }
});
