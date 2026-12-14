<?php
namespace WHMCS\Module\Server\OneCloud;

use Exception;
use stdClass;
use WHMCS\Database\Capsule;

if(!defined("WHMCS")) {
    exit("This file cannot be accessed directly");
}
require_once __DIR__ . '/SharedOptions.php';
require_once __DIR__ . '/LocationLabels.php';

class OneCloudSync
{
    const GROUP_NAME = "OneCloud Locations";
    const OPTION_NAME = "location|Location";
    const STATUS_PREFIX = "OneCloudLocationSync";
    const VM_ID_FIELD = "oneprovider_vm_id";
    const DEFAULT_CRON_BATCH_SIZE = 5;
    const CRON_MAX_SECONDS = 45;
    const CRON_ERROR_BACKOFF_SECONDS = 900;

    /** @var OneCloud */
    private $api;
    private $accountLocations = [];
    private static $addonSettingsCache = null;
    private static $syncSettingCache = [];
    private static $syncSettingPresence = [];
    private static $syncLockName = "";
    private static $schemaInstalled = false;

    public function __construct(OneCloud $api = null)
    {
        $this->api = $api ?: new OneCloud();
    }

    public static function installSchema()
    {
        if(self::$schemaInstalled) {
            return;
        }

        $defaults = [
            "Schedule" => self::addonSetting("LocationSyncSchedule", "six_hours"),
            "LastStatus" => "never",
            "LastMessage" => "",
            "LastRun" => "",
            "LastBatchRun" => "",
            "LastCount" => "0",
            "Warnings" => "",
            "Cursor" => "0",
            "BatchSize" => (string) self::locationSyncBatchSize(),
            "LastProductsProcessed" => "0",
            "LastProductsTotal" => "0",
            "CycleStarted" => "",
            "RetryAfter" => "0",
            "BatchLocations" => "",
            "BatchLocationsExpires" => "0",
        ];
        $settingNames = [];
        foreach ($defaults as $key => $default) {
            $settingNames[] = self::STATUS_PREFIX . $key;
        }

        $existingRows = Capsule::table("tblconfiguration")
            ->whereIn("setting", $settingNames)
            ->select(["setting", "value"])
            ->get();
        $existing = [];
        foreach ($existingRows as $row) {
            $existing[(string) $row->setting] = (string) $row->value;
        }

        $inserts = [];
        foreach ($defaults as $key => $default) {
            $setting = self::STATUS_PREFIX . $key;
            if(array_key_exists($setting, $existing)) {
                self::$syncSettingCache[$key] = $existing[$setting];
                self::$syncSettingPresence[$key] = true;
                continue;
            }

            $value = (string) $default;
            $inserts[] = ["setting" => $setting, "value" => $value];
            self::$syncSettingCache[$key] = $value;
            self::$syncSettingPresence[$key] = false;
        }

        if(!empty($inserts)) {
            try {
                Capsule::table("tblconfiguration")->insert($inserts);
                foreach ($defaults as $key => $default) {
                    self::$syncSettingPresence[$key] = true;
                }
            } catch (Exception $e) {
                foreach ($defaults as $key => $default) {
                    $setting = self::STATUS_PREFIX . $key;
                    $existingValue = Capsule::table("tblconfiguration")->where("setting", $setting)->value("value");
                    if($existingValue === null) {
                        Capsule::table("tblconfiguration")->insert(["setting" => $setting, "value" => (string) $default]);
                        $existingValue = (string) $default;
                    }
                    self::$syncSettingCache[$key] = (string) $existingValue;
                    self::$syncSettingPresence[$key] = true;
                }
            }
        }
        self::$schemaInstalled = true;
    }

    public function syncAll()
    {
        return $this->syncLocationsForAllProducts();
    }

    public function syncLocationsForAllProducts()
    {
        // A manual run has the same bounded workload as a cron tick.
        return $this->syncLocationsCronBatch();
    }


    public function syncLocationsCronBatch($batchSize = null, $maxSeconds = null)
    {
        self::installSchema();

        $batchSize = self::locationSyncBatchSize($batchSize);
        $maxSeconds = $maxSeconds === null ? self::CRON_MAX_SECONDS : max(10, (int) $maxSeconds);

        try {
            if(!self::acquireSyncLock($maxSeconds + 180)) {
                return ["status" => "skipped", "message" => "Location sync is already running."];
            }
        } catch (\Throwable $e) {
            if(function_exists("logActivity")) {
                logActivity("OneCloud location cron lock failed: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
            }
            return ["status" => "error", "message" => "Location cron sync could not acquire its lock."];
        }

        $warnings = [];

        try {
            $products = $this->oneCloudProductIds();
            $totalProducts = count($products);
            if($totalProducts === 0) {
                self::setSyncSetting("Cursor", "0");
                self::setSyncSetting("RetryAfter", "0");
                self::setSyncStatus("success", "Location cron sync completed. No OneCloud products found.", 0, []);
                self::setSyncSetting("LastProductsProcessed", "0");
                self::setSyncSetting("LastProductsTotal", "0");
                return ["status" => "success", "message" => "No OneCloud products found.", "products_count" => 0];
            }

            $cursor = (int) self::syncSetting("Cursor", "0");
            if($cursor <= 0) {
                self::setSyncSetting("CycleStarted", date("Y-m-d H:i:s"));
                self::setSyncSetting("CycleFailures", "0");
            }

            $batch = $this->productBatchAfterCursor($products, $cursor, $batchSize);
            if(empty($batch) && $cursor > 0) {
                $cursor = 0;
                self::setSyncSetting("Cursor", "0");
                self::setSyncSetting("CycleStarted", date("Y-m-d H:i:s"));
                $batch = $this->productBatchAfterCursor($products, $cursor, $batchSize);
            }

            if(empty($batch)) {
                self::setSyncStatus("success", "Location cron sync completed. No product batch was due.", 0, []);
                return ["status" => "success", "message" => "No product batch was due.", "products_count" => 0];
            }

            $start = microtime(true);
            $locations = [];
            $processedProductIds = [];
            $available = 0;
            $failures = (int) self::syncSetting("CycleFailures", "0");

            foreach ($batch as $productId) {
                if(!empty($processedProductIds) && microtime(true) - $start >= $maxSeconds) {
                    break;
                }

                try {
                    $locations = $this->locationsForProduct((int) $productId, false, $maxSeconds - (microtime(true) - $start));
                    $summary = $this->ensureLocationConfigOption((int) $productId, $locations);
                } catch (\Throwable $e) {
                    $warnings[] = 'Product ' . (int) $productId . ': ' . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e);
                    $failures++;
                    $processedProductIds[] = (int) $productId;
                    continue;
                }
                $processedProductIds[] = (int) $productId;
                $available += (int) $summary["available"];
                if(!empty($summary["warnings"])) {
                    $warnings = array_merge($warnings, $summary["warnings"]);
                }
            }

            $lastProductId = empty($processedProductIds) ? $cursor : max($processedProductIds);
            $completed = $lastProductId >= max($products);
            $processedTotal = $this->countProductsThroughCursor($products, $lastProductId);

            self::setSyncSetting("RetryAfter", "0");
            self::setSyncSetting("LastProductsProcessed", (string) $processedTotal);
            self::setSyncSetting("LastProductsTotal", (string) $totalProducts);
            self::setSyncSetting("CycleFailures", (string) $failures);

            if($completed) {
                self::setSyncSetting("Cursor", "0");
                $finalStatus = $failures > 0 ? "warning" : "success";
                $finalMessage = "Location cycle checked " . $totalProducts . " products; failed products: " . $failures . ". Failed product options were preserved.";
                self::setSyncStatus($finalStatus, $finalMessage, count($locations), $warnings);

                return [
                    "status" => $finalStatus,
                    "message" => $finalMessage,
                    "locations_count" => count($locations),
                    "products_processed" => count($processedProductIds),
                    "products_total" => $totalProducts,
                    "available" => $available,
                    "warnings" => $warnings,
                ];
            }

            self::setSyncSetting("Cursor", (string) $lastProductId);
            self::setPartialSyncStatus(
                "Location cron sync batch completed. Processed " . $processedTotal . " of " . $totalProducts . " products.",
                count($locations),
                $warnings
            );

            return [
                "status" => "partial",
                "message" => "Location cron sync batch completed.",
                "locations_count" => count($locations),
                "products_processed" => count($processedProductIds),
                "products_total" => $totalProducts,
                "cursor" => $lastProductId,
                "available" => $available,
                "warnings" => $warnings,
            ];
        } catch (\Throwable $e) {
            $previousCount = (int) self::syncSetting("LastCount", "0");
            self::setErrorSyncStatus(\WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e), $previousCount, $warnings);
            self::setSyncSetting("RetryAfter", (string) (time() + self::CRON_ERROR_BACKOFF_SECONDS));
            return ["status" => "error", "message" => \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e), "warnings" => $warnings];
        } finally {
            self::releaseSyncLock();
        }
    }

    private function oneCloudProductIds()
    {
        $products = Capsule::table("tblproducts")
            ->where("servertype", "OneCloud")
            ->orderBy("id", "asc")
            ->pluck("id");

        $productIds = [];
        foreach ($products as $productId) {
            $productIds[] = (int) $productId;
        }

        return $productIds;
    }

    private function syncLocationsForProductIds(array $productIds, array $locations)
    {
        $available = 0;
        $warnings = [];

        foreach ($productIds as $productId) {
            $summary = $this->ensureLocationConfigOption((int) $productId, $locations);
            $available += (int) $summary["available"];
            if(!empty($summary["warnings"])) {
                $warnings = array_merge($warnings, $summary["warnings"]);
            }
        }

        return [
            "available" => $available,
            "warnings" => array_values(array_unique($warnings)),
        ];
    }

    private function productBatchAfterCursor(array $productIds, $cursor, $batchSize)
    {
        $batch = [];
        foreach ($productIds as $productId) {
            $productId = (int) $productId;
            if($productId <= (int) $cursor) {
                continue;
            }

            $batch[] = $productId;
            if(count($batch) >= (int) $batchSize) {
                break;
            }
        }

        return $batch;
    }

    private function countProductsThroughCursor(array $productIds, $cursor)
    {
        $count = 0;
        foreach ($productIds as $productId) {
            if((int) $productId <= (int) $cursor) {
                $count++;
            }
        }

        return $count;
    }

    private static function cacheCronLocations(array $locations)
    {
        $snapshot = [];
        foreach ($locations as $location) {
            if(!is_array($location) || empty($location["api_id"])) {
                continue;
            }
            $snapshot[] = [
                "api_id" => (string) $location["api_id"],
                "label" => isset($location["label"]) ? (string) $location["label"] : (string) $location["api_id"],
                "available" => !empty($location["available"]),
                "plan_ids" => isset($location["plan_ids"]) && is_array($location["plan_ids"]) ? array_values($location["plan_ids"]) : [],
                "plan_availability" => isset($location["plan_availability"]) && is_array($location["plan_availability"]) ? $location["plan_availability"] : [],
            ];
        }
        $jsonOptions = defined("JSON_INVALID_UTF8_SUBSTITUTE") ? JSON_INVALID_UTF8_SUBSTITUTE : 0;
        $encoded = json_encode($snapshot, $jsonOptions);
        if($encoded === false || $encoded === "") {
            return;
        }
        self::setSyncSetting("BatchLocations", $encoded);
        self::setSyncSetting("BatchLocationsExpires", (string) (time() + 300));
    }

    private static function cachedCronLocations()
    {
        if((int) self::syncSetting("BatchLocationsExpires", "0") < time()) {
            return [];
        }
        $locations = json_decode(self::syncSetting("BatchLocations", ""), true);
        return is_array($locations) ? $locations : [];
    }

    public function syncLocationsForProduct($productId)
    {
        self::installSchema();

        try {
            if(!self::acquireSyncLock()) {
                return ["status" => "skipped", "message" => "Location sync is already running."];
            }
        } catch (\Throwable $e) {
            if(function_exists("logActivity")) {
                logActivity("OneCloud product location sync lock failed: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
            }
            return ["status" => "error", "message" => "Location sync could not acquire its lock."];
        }

        try {
            $locations = $this->locationsForProduct((int) $productId, true);
            $summary = $this->ensureLocationConfigOption((int) $productId, $locations);
            self::setSyncStatus("success", "Location sync completed for product " . (int) $productId . ".", count($locations), $summary["warnings"]);

            return ["status" => "success"] + $summary;
        } catch (\Throwable $e) {
            $previousCount = (int) self::syncSetting("LastCount", "0");
            self::setErrorSyncStatus(\WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e), $previousCount, []);
            return ["status" => "error", "message" => \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e)];
        } finally {
            self::releaseSyncLock();
        }
    }

    public function ensureFreshCache()
    {
        if($this->shouldRunScheduledSync()) {
            return $this->syncLocationsCronBatch();
        }

        return ["status" => "fresh"];
    }

    public function isCacheFresh()
    {
        $lastRun = self::syncSetting("LastRun", "");
        if($lastRun === "") {
            return false;
        }

        $schedule = self::locationSyncSchedule();
        if($schedule === "off") {
            return true;
        }

        $seconds = self::locationSyncScheduleSeconds($schedule);
        if($seconds <= 0) {
            return true;
        }
        return strtotime($lastRun) >= (time() - $seconds);
    }

    public function shouldRunScheduledSync()
    {
        if(self::locationSyncSchedule() === "off") {
            return false;
        }

        $retryAfter = (int) self::syncSetting("RetryAfter", "0");
        if($retryAfter > time()) {
            return false;
        }

        if((int) self::syncSetting("Cursor", "0") > 0) {
            return true;
        }

        return !$this->isCacheFresh();
    }

    public function getAvailable($type)
    {
        if($type !== "location") {
            return [];
        }

        $rows = Capsule::table("tblproductconfigoptionssub")
            ->join("tblproductconfigoptions", "tblproductconfigoptions.id", "=", "tblproductconfigoptionssub.configid")
            ->join("tblproductconfiggroups", "tblproductconfiggroups.id", "=", "tblproductconfigoptions.gid")
            ->where("tblproductconfiggroups.name", "like", self::GROUP_NAME . "%")
            ->where("tblproductconfigoptions.optionname", "like", "location|%")
            ->where(function ($query) {
                $query->where("tblproductconfigoptionssub.hidden", "")
                    ->orWhere("tblproductconfigoptionssub.hidden", "0")
                    ->orWhereNull("tblproductconfigoptionssub.hidden");
            })
            ->select("tblproductconfigoptionssub.optionname")
            ->distinct()
            ->get();

        $locations = [];
        foreach ($rows as $row) {
            $locations[] = self::optionObject($row->optionname);
        }

        return $locations;
    }

    public function validateAvailability($type, $apiId, $productId = 0)
    {
        if($type !== "location") {
            return ["valid" => true];
        }

        $apiId = self::extractApiValue($apiId);
        if($apiId === "" || strlen($apiId) > 120 || !preg_match("/^[a-zA-Z0-9_.:-]+$/", $apiId)) {
            return ["valid" => false, "message" => "Location is required."];
        }
        $apiIdLike = addcslashes($apiId, "\\%_");

        $query = Capsule::table("tblproductconfigoptionssub")
            ->join("tblproductconfigoptions", "tblproductconfigoptions.id", "=", "tblproductconfigoptionssub.configid")
            ->join("tblproductconfiggroups", "tblproductconfiggroups.id", "=", "tblproductconfigoptions.gid")
            ->where("tblproductconfigoptionssub.optionname", "like", $apiIdLike . "|%")
            ->where("tblproductconfigoptions.optionname", "like", "location|%")
            ->where(function ($query) {
                $query->where("tblproductconfigoptionssub.hidden", "")
                    ->orWhere("tblproductconfigoptionssub.hidden", "0")
                    ->orWhereNull("tblproductconfigoptionssub.hidden");
            });

        if((int) $productId > 0) {
            $query->join("tblproductconfiglinks", "tblproductconfiglinks.gid", "=", "tblproductconfiggroups.id")
                ->where("tblproductconfiglinks.pid", (int) $productId);
        }

        $exists = $query
            ->select("tblproductconfigoptionssub.id")
            ->value("id");

        if($exists) {
            return ["valid" => true];
        }

        $legacy = Capsule::table("tblproductconfigoptionssub")->where("optionname", "like", $apiIdLike . "|%")->value("id");
        if($legacy) {
            return ["valid" => false, "message" => "Selected location is unavailable or legacy."];
        }

        return ["valid" => false, "message" => "Selected location is not present in the synced OneProvider locations."];
    }

    public function ensureProductConfigOptions($productId)
    {
        $locations = $this->locationsForProduct((int) $productId);
        return $this->ensureLocationConfigOption((int) $productId, $locations);
    }

    public function locationsForProduct($productId, $force = false, $maxSeconds = null, OneCloud $destinationApi = null)
    {
        $accountId = Accounts::productAccount($productId);
        $api = $destinationApi ?: ($accountId === 'legacy' ? $this->api : Accounts::api($accountId));
        $accountId = $api->cacheScope() . ($force ? ':live' : ':cached');
        if (isset($this->accountLocations[$accountId])) {
            if ($this->accountLocations[$accountId] instanceof \Throwable) {
                throw $this->accountLocations[$accountId];
            }
            return $this->accountLocations[$accountId];
        }
        if ($maxSeconds !== null) {
            $api->setRequestBudget($maxSeconds);
        }
        $key = 'locations.' . substr($api->cacheScope(), 0, 40);
        $cached = Runtime::read($key);
        if (!$force && ($cached['at'] ?? 0) > time() - 300 && !empty($cached['locations'])) {
            return $this->accountLocations[$accountId] = $cached['locations'];
        }
        $lock = Runtime::lock($key);
        if ($lock === '') {
            throw new \RuntimeException('Location availability is being refreshed. Please retry shortly.');
        }
        try {
            $api->setRequestTimeouts(3, 8, 1);
            $locations = (new self($api))->fetchLocations();
            $compact = array_map(function ($location) { unset($location['payload']); return $location; }, $locations);
            try {
                Runtime::write($key, ['at' => time(), 'locations' => $compact]);
            } catch (\Throwable $cacheError) {
                Runtime::audit(0, 'LocationCache', 'write_failed_live_read_retained');
            }
            return $this->accountLocations[$accountId] = $compact;
        } catch (\Throwable $e) {
            $this->accountLocations[$accountId] = $e;
            throw $e;
        } finally {
            Runtime::unlock($lock);
        }
    }

    public function validateLiveAvailability($productId, $locationId, $maxSeconds = null, OneCloud $destinationApi = null)
    {
        $locations = $this->locationsForProduct((int) $productId, true, $maxSeconds, $destinationApi);
        $filter = $this->productLocationFilter((int) $productId);
        $filter['enforce_plan_scope'] = true;
        if (!$filter['has_plan_id'] || !$this->locationsHavePlanData($locations)) {
            throw new \RuntimeException('The provider did not confirm availability for the selected plan. Please contact support.');
        }
        foreach ($locations as $location) {
            if ((string) $location['api_id'] === (string) $locationId && $this->locationAvailableForProduct($location, $filter)) {
                return true;
            }
        }
        throw new \RuntimeException('The selected location is not currently available for this VM plan.');
    }

    public function ensureLocationConfigOption($productId, array $locations)
    {
        foreach ($locations as &$location) {
            $payload = $location['payload'] ?? [];
            if (!$payload && !empty($location['label'])) { $payload['city'] = trim(preg_replace('/\s*\([^)]*\)\s*$/u', '', $location['label'])); }
            $hint = function_exists('OneCloud_countryCodeFromServerInfo')
                ? \OneCloud_countryCodeFromServerInfo($payload + ['location' => $location['label'] ?? '']) : '';
            $location['label'] = LocationLabels::format($payload, $location['label'] ?? $location['api_id'], $hint);
        }
        unset($location);
        $summary = Runtime::locked('config.options', function () use ($productId, $locations) {
            return Capsule::connection()->transaction(function () use ($productId, $locations) {
                return $this->writeLocationConfigOption($productId, $locations);
            });
        });
        $summary['option_id'] = SharedOptions::autoShareLocations($productId, $locations);
        // A reused group may predate readable labels. Rename its rows in place too.
        $labels = array_column($locations, 'label', 'api_id');
        Runtime::locked('config.options', function () use ($summary, $labels) {
            Capsule::connection()->transaction(function () use ($summary, $labels) {
                $option = Capsule::table('tblproductconfigoptions')->where('id', $summary['option_id'])->lockForUpdate()->first();
                SharedOptions::owned($option, null);
                foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $option->id)->get() as $sub) {
                    $key = self::extractApiValue($sub->optionname);
                    if (isset($labels[$key]) && $sub->optionname !== $key . '|' . $labels[$key]) {
                        Capsule::table('tblproductconfigoptionssub')->where('id', $sub->id)->update(['optionname' => $key . '|' . $labels[$key]]);
                    }
                }
            });
        });
        return $summary;
    }

    private function writeLocationConfigOption($productId, array $locations)
    {
        if($productId <= 0) {
            throw new Exception("Invalid WHMCS product id.");
        }

        $filter = $this->productLocationFilter($productId);
        $hasPlanScopedData = $this->locationsHavePlanData($locations);
        if ($filter['has_plan_id'] && !$hasPlanScopedData) {
            throw new \RuntimeException('Provider response has no verified per-plan availability. Existing location options were preserved; global locations were not substituted.');
        }
        $linked = SharedOptions::linked($productId, 'location');
        if ($linked->count() > 1) { throw new \RuntimeException('Multiple location options are linked. Resolve duplicate groups before syncing.'); }
        $option = $linked->first();
        if ($option) {
            SharedOptions::assertLocationSharing($option, $productId, $locations);
            $groupId = (int) $option->gid;
            $optionId = (int) $option->id;
        } else {
            $groupId = SharedOptions::reusableLocationGroup($productId, $locations);
            if ($groupId) {
                $optionId = (int) SharedOptions::linked($productId, 'location')->first()->id;
            } else {
                $groupId = $this->ensureGroup($productId);
                $optionId = $this->ensureOption($groupId);
            }
        }
        $filter["enforce_plan_scope"] = $hasPlanScopedData;
        $seen = [];
        $warnings = [];
        $available = 0;
        $existingSubs = Capsule::table("tblproductconfigoptionssub")
            ->where("configid", $optionId)
            ->get();
        $subsByApiId = [];
        foreach ($existingSubs as $sub) {
            $existingApiId = self::extractApiValue($sub->optionname);
            if($existingApiId === "") {
                continue;
            }
            $existingKey = strtolower($existingApiId);
            if(isset($subsByApiId[$existingKey])) {
                if((string) $sub->hidden !== "1") {
                    Capsule::table("tblproductconfigoptionssub")->where("id", $sub->id)->update(["hidden" => "1"]);
                }
                $warnings[] = $existingApiId . " duplicate option was hidden; no data was deleted.";
                continue;
            }
            $subsByApiId[$existingKey] = $sub;
        }
        $subIds = [];

        foreach ($locations as $index => $location) {
            $apiId = (string) $location["api_id"];
            $apiKey = strtolower($apiId);
            $seen[] = $apiKey;
            $label = (string) $location["label"];
            $allowedByProduct = $this->locationAllowedForProduct($location, $filter);
            $isAvailable = $this->locationAvailableForProduct($location, $filter) && $allowedByProduct;
            if($isAvailable) {
                $available++;
            } elseif(!empty($location["available"]) && !$allowedByProduct) {
                $warnings[] = $label . " hidden because selected VM plan " . $filter["plan_id"] . " is not offered there.";
            } else {
                $warnings[] = $label . " is unavailable.";
            }

            $sub = isset($subsByApiId[$apiKey]) ? $subsByApiId[$apiKey] : null;

            $values = [
                "optionname" => $apiId . "|" . $label,
                "sortorder" => $index,
                "hidden" => $isAvailable ? 0 : 1,
            ];

            if($sub) {
                if((string) $sub->optionname !== (string) $values["optionname"] || (string) $sub->sortorder !== (string) $values["sortorder"] || (string) $sub->hidden !== (string) $values["hidden"]) {
                    Capsule::table("tblproductconfigoptionssub")->where("id", $sub->id)->update($values);
                }
                $subId = (int) $sub->id;
            } else {
                $values["configid"] = $optionId;
                $subId = Capsule::table("tblproductconfigoptionssub")->insertGetId($values);
            }

            $subIds[] = $subId;
        }

        $this->ensurePricingRowsForSubs($subIds);
        $this->markMissingLocationsLegacy($optionId, $seen, $productId, $warnings, $existingSubs);

        if($filter["has_plan_id"] && $hasPlanScopedData && $available === 0) {
            $warnings[] = "No active locations are visible for selected VM plan " . $filter["plan_id"] . ". Check the selected plan or OneProvider location availability.";
        }

        return [
            "option_id" => $optionId,
            "locations_count" => count($locations),
            "available" => $available,
            "plan_id" => $filter["plan_id"],
            "plan_scoped" => $hasPlanScopedData,
            "warnings" => array_values(array_unique($warnings)),
        ];
    }

    public function fetchLocations()
    {
        $response = $this->api->GetLocation();
        if(isset($response["result"]) && $response["result"] === "error") {
            $message = isset($response["error"]["message"]) ? $response["error"]["message"] : "Could not fetch OneProvider locations.";
            $message = is_scalar($message) && trim((string) $message) !== "" ? substr(trim((string) $message), 0, 500) : "Could not fetch OneProvider locations.";
            throw new Exception($message);
        }

        $payload = isset($response["response"]) ? $response["response"] : $response;
        $flat = $this->flattenLocationGroups($payload);
        $locationsById = [];

        foreach ($flat as $location) {
            if(!is_array($location)) {
                continue;
            }

            $id = isset($location["id"]) ? self::safeScalarText($location["id"], 120) : (isset($location["location_id"]) ? self::safeScalarText($location["location_id"], 120) : "");
            if($id === "" || !preg_match("/^[a-zA-Z0-9_.:-]{1,120}$/", $id)) {
                continue;
            }

            $city = isset($location["city"]) ? self::safeScalarText($location["city"], 160) : $id;
            $region = isset($location["region"]) ? self::safeScalarText($location["region"], 160) : (isset($location["country"]) ? self::safeScalarText($location["country"], 160) : "");
            if($city === "") {
                $city = $id;
            }
            $label = trim($city . ($region ? " (" . $region . ")" : ""));
            $hint = function_exists('OneCloud_countryCodeFromServerInfo') ? \OneCloud_countryCodeFromServerInfo($location) : '';
            $label = LocationLabels::format($location, $label, $hint);
            $available = true;
            foreach (["creation_allowed", "available", "is_available"] as $availabilityKey) {
                if(isset($location[$availabilityKey])) {
                    $available = self::booleanAvailability($location[$availabilityKey], $available);
                    break;
                }
            }
            $locationStatus = isset($location["status"]) ? strtolower(self::safeScalarText($location["status"], 40)) : "";
            if(in_array($locationStatus, ["disabled", "unavailable", "inactive", "legacy", "soldout", "sold_out", "sold-out", "out_of_stock"], true)) {
                $available = false;
            }
            $available = self::availabilityFromContext(isset($location["_onecloud_context"]) && is_array($location["_onecloud_context"]) ? $location["_onecloud_context"] : [], $available);

            $planAvailability = self::detectLocationPlanAvailability($location, $available);
            $ipAvailability = [];
            foreach (['ipv4', 'ipv6'] as $family) {
                $flag = $location['available_ips'][$family] ?? null;
                $ipAvailability[$family] = in_array($flag, [true, 1, '1'], true) ? true : (in_array($flag, [false, 0, '0'], true) ? false : null);
            }

            $locationRow = [
                "api_id" => $id,
                "label" => $label,
                "available" => $available,
                "plan_ids" => array_keys($planAvailability),
                "plan_availability" => $planAvailability,
                'ip_availability' => $ipAvailability,
                "payload" => $location,
            ];

            $mapKey = strtolower((string) $id);
            if(isset($locationsById[$mapKey])) {
                foreach (['ipv4', 'ipv6'] as $family) {
                    if ($locationsById[$mapKey]['ip_availability'][$family] !== $ipAvailability[$family]) { $locationsById[$mapKey]['ip_availability'][$family] = null; }
                }
                $locationsById[$mapKey]["available"] = !empty($locationsById[$mapKey]["available"]) || $available;
                $locationsById[$mapKey]["plan_ids"] = array_values(array_unique(array_merge($locationsById[$mapKey]["plan_ids"], $locationRow["plan_ids"])));
                foreach ($locationRow["plan_availability"] as $planId => $planAvailable) {
                    $locationsById[$mapKey]["plan_availability"][$planId] = !empty($locationsById[$mapKey]["plan_availability"][$planId]) || $planAvailable;
                }
            } else {
                $locationsById[$mapKey] = $locationRow;
            }
        }

        $locations = array_values($locationsById);
        if(empty($locations)) {
            throw new Exception("OneProvider returned no locations. Existing WHMCS options were left untouched.");
        }

        return $locations;
    }

    public static function ensureServiceCustomFields($productId)
    {
        return Runtime::locked('fields.' . (int) $productId, function () use ($productId) {
            return self::ensureServiceFieldDefinitions($productId);
        });
    }

    private static function ensureServiceFieldDefinitions($productId)
    {
        $fields = [
            self::VM_ID_FIELD => "OneProvider VM ID",
        ];

        foreach ($fields as $fieldName => $description) {
            $fieldQuery = Capsule::table("tblcustomfields")
                ->where(["type" => "product", "relid" => (int) $productId])
                ->where(function ($query) use ($fieldName) {
                    $query->where("fieldname", $fieldName)
                        ->orWhereRaw('substr(fieldname, 1, ?) = ?', [strlen($fieldName) + 1, $fieldName . '|']);
                });
            $exists = (clone $fieldQuery)->value("id");

            if(!$exists) {
                Capsule::table("tblcustomfields")->insert([
                    "type" => "product",
                    "relid" => (int) $productId,
                    "fieldname" => $fieldName,
                    "fieldtype" => "text",
                    "description" => $description,
                    "adminonly" => "on",
                    "required" => "",
                    "showorder" => "",
                    "showinvoice" => "",
                    "sortorder" => 0,
                ]);
            } else {
                (clone $fieldQuery)
                    ->where(function ($query) {
                        $query->where("adminonly", "<>", "on")
                            ->orWhereNull("adminonly")
                            ->orWhere("required", "<>", "")
                            ->orWhereNull("required")
                            ->orWhere("showorder", "<>", "")
                            ->orWhereNull("showorder")
                            ->orWhere("showinvoice", "<>", "")
                            ->orWhereNull("showinvoice");
                    })
                    ->update(["adminonly" => "on", "required" => "", "showorder" => "", "showinvoice" => ""]);
            }
        }
    }

    public static function getServiceField($serviceId, $fieldName)
    {
        $serviceId = (int) $serviceId;
        if($serviceId <= 0) {
            return "";
        }

        $values = Capsule::table("tblcustomfieldsvalues")
            ->join("tblcustomfields", "tblcustomfields.id", "=", "tblcustomfieldsvalues.fieldid")
            ->join("tblhosting", "tblhosting.id", "=", "tblcustomfieldsvalues.relid")
            ->where("tblcustomfieldsvalues.relid", $serviceId)
            ->where("tblcustomfields.type", "product")
            ->whereRaw("tblcustomfields.relid = tblhosting.packageid")
            ->where(function ($query) use ($fieldName) {
                $query->where("tblcustomfields.fieldname", $fieldName)
                    ->orWhereRaw('substr(tblcustomfields.fieldname, 1, ?) = ?', [strlen($fieldName) + 1, $fieldName . '|']);
            })
            ->pluck("tblcustomfieldsvalues.value");
        $unique = array_values(array_unique(array_filter(array_map('trim', $values->all()), 'strlen')));
        if (count($unique) > 1) {
            throw new \RuntimeException('Conflicting oneprovider_vm_id custom field values require administrator review.');
        }
        return $unique[0] ?? '';
    }

    public static function setServiceField($serviceId, $fieldName, $value)
    {
        if(!is_scalar($value) || is_bool($value)) {
            return false;
        }
        $value = trim((string) $value);
        if($fieldName === self::VM_ID_FIELD && ($value === "" || strlen($value) > 120 || !preg_match("/^[a-zA-Z0-9_.:-]+$/", $value))) {
            return false;
        }

        $productId = (int) Capsule::table("tblhosting")->where("id", (int) $serviceId)->value("packageid");
        if($productId <= 0) {
            return false;
        }

        self::ensureServiceCustomFields($productId);
        $field = self::serviceFieldDefinition($serviceId, $fieldName, $productId);
        if(!$field) {
            return false;
        }

        $exists = Capsule::table("tblcustomfieldsvalues")->where(["fieldid" => $field->id, "relid" => (int) $serviceId])->value("id");
        $values = ["fieldid" => $field->id, "relid" => (int) $serviceId, "value" => $value];

        if($exists) {
            return Capsule::table("tblcustomfieldsvalues")->where("id", $exists)->update(["value" => $value]) !== false;
        }

        return (bool) Capsule::table("tblcustomfieldsvalues")->insert($values);
    }

    public static function saveServiceMeta($serviceId, array $data)
    {
        $map = [
            "vm_id" => self::VM_ID_FIELD,
        ];

        $saved = true;
        foreach ($map as $key => $fieldName) {
            if(array_key_exists($key, $data)) {
                $saved = self::setServiceField($serviceId, $fieldName, $data[$key]) && $saved;
            }
        }

        return $saved;
    }

    public static function getServiceMeta($serviceId)
    {
        $meta = new stdClass();
        $meta->vm_id = self::getServiceField($serviceId, self::VM_ID_FIELD);
        return $meta;
    }

    public static function latestStatus()
    {
        $status = new stdClass();
        $status->status = self::syncSetting("LastStatus", "never");
        $status->message = self::syncSetting("LastMessage", "");
        $status->finished_at = self::syncSetting("LastRun", "");
        $status->last_batch_run = self::syncSetting("LastBatchRun", "");
        $status->locations_count = (int) self::syncSetting("LastCount", "0");
        $status->warnings = self::syncSetting("Warnings", "");
        $status->products_processed = (int) self::syncSetting("LastProductsProcessed", "0");
        $status->products_total = (int) self::syncSetting("LastProductsTotal", "0");
        $status->cursor = (int) self::syncSetting("Cursor", "0");
        $status->retry_after = (int) self::syncSetting("RetryAfter", "0");
        return $status;
    }

    public static function extractApiValue($value)
    {
        if(is_array($value)) {
            $value = reset($value);
        }

        if(!is_scalar($value) || is_bool($value)) {
            return "";
        }

        $value = trim((string) $value);
        if($value === "") {
            return "";
        }

        $parts = explode("|", $value, 2);
        return trim($parts[0]);
    }

    public static function addonSetting($setting, $default = "")
    {
        if(self::$addonSettingsCache === null) {
            self::$addonSettingsCache = [];
            $rows = Capsule::table("tbladdonmodules")
                ->where("module", "OneCloud")
                ->select(["setting", "value"])
                ->get();
            foreach ($rows as $row) {
                self::$addonSettingsCache[(string) $row->setting] = (string) $row->value;
            }
        }

        $value = array_key_exists($setting, self::$addonSettingsCache) ? self::$addonSettingsCache[$setting] : null;

        return $value !== null && $value !== "" ? $value : $default;
    }

    public static function updateAddonSettingCache($setting, $value)
    {
        if(self::$addonSettingsCache !== null) {
            self::$addonSettingsCache[(string) $setting] = (string) $value;
        }
    }

    public static function locationSyncSchedule()
    {
        $schedule = self::addonSetting("LocationSyncSchedule", self::syncSetting("Schedule", "six_hours"));
        return array_key_exists($schedule, self::locationSyncScheduleOptions()) ? $schedule : "six_hours";
    }

    public static function locationSyncScheduleOptions()
    {
        return [
            "off" => 0,
            "one_hour" => 3600,
            "three_hours" => 10800,
            "six_hours" => 21600,
            "twelve_hours" => 43200,
            "daily" => 86400,
        ];
    }

    public static function locationSyncScheduleSeconds($schedule = null)
    {
        $schedule = $schedule === null ? self::locationSyncSchedule() : $schedule;
        $options = self::locationSyncScheduleOptions();
        return array_key_exists($schedule, $options) ? (int) $options[$schedule] : 21600;
    }

    public static function locationSyncBatchSize($override = null)
    {
        $value = $override === null ? self::addonSetting("LocationSyncBatchSize", self::syncSetting("BatchSize", (string) self::DEFAULT_CRON_BATCH_SIZE)) : $override;
        $value = (int) $value;
        if($value < 1) {
            return self::DEFAULT_CRON_BATCH_SIZE;
        }

        return min($value, 30);
    }

    public static function productLocationGroupName($productId)
    {
        return self::GROUP_NAME . " - Product " . (int) $productId;
    }

    public static function syncSetting($key, $default = "")
    {
        if(array_key_exists($key, self::$syncSettingCache)) {
            $cached = self::$syncSettingCache[$key];
            return $cached !== "" ? $cached : $default;
        }

        $setting = self::STATUS_PREFIX . $key;
        $value = Capsule::table("tblconfiguration")->where("setting", $setting)->value("value");
        self::$syncSettingPresence[$key] = $value !== null;
        self::$syncSettingCache[$key] = $value !== null ? (string) $value : "";
        return $value !== null && $value !== "" ? $value : $default;
    }

    public static function setSyncSetting($key, $value)
    {
        $setting = self::STATUS_PREFIX . $key;
        $exists = array_key_exists($key, self::$syncSettingPresence)
            ? self::$syncSettingPresence[$key]
            : (bool) Capsule::table("tblconfiguration")->where("setting", $setting)->value("setting");
        if($exists) {
            Capsule::table("tblconfiguration")->where("setting", $setting)->update(["value" => (string) $value]);
        } else {
            Capsule::table("tblconfiguration")->insert(["setting" => $setting, "value" => (string) $value]);
        }
        self::$syncSettingPresence[$key] = true;
        self::$syncSettingCache[$key] = (string) $value;
    }

    private function ensureGroup($productId)
    {
        $legacyGroupId = (int) Capsule::table('tblproductconfiggroups')->where('name', self::GROUP_NAME)->value('id');
        if ($legacyGroupId && Capsule::table('tblproductconfiglinks')->where(['gid' => $legacyGroupId, 'pid' => $productId])->value('gid')) {
            throw new \RuntimeException('This product still uses the shared legacy location group. Review and migrate its native service option selections before unlinking that group. No links or customer selections were changed.');
        }
        $groupName = self::productLocationGroupName($productId);
        $groupId = (int) Capsule::table("tblproductconfiggroups")->where("name", $groupName)->value("id");
        if(!$groupId) {
            $groupId = Capsule::table("tblproductconfiggroups")->insertGetId([
                "name" => $groupName,
                "description" => "Synced OneProvider locations only for product " . (int) $productId . ".",
            ]);
        }

        $linkExists = Capsule::table("tblproductconfiglinks")->where(["gid" => $groupId, "pid" => $productId])->value("gid");
        if(!$linkExists) {
            Capsule::table("tblproductconfiglinks")->insert(["gid" => $groupId, "pid" => $productId]);
        }

        return $groupId;
    }

    private function productLocationFilter($productId)
    {
        $product = Capsule::table("tblproducts")
            ->select(["configoption1"])
            ->where("id", (int) $productId)
            ->first();

        $planId = $product ? self::normalizePlanId($product->configoption1) : "";

        return [
            "plan_id" => $planId,
            "has_plan_id" => $planId !== "",
        ];
    }

    private function locationAllowedForProduct(array $location, array $filter)
    {
        if(!$filter["has_plan_id"]) {
            return true;
        }

        $planAvailability = $this->locationPlanAvailability($location);
        if(empty($planAvailability)) {
            return empty($filter["enforce_plan_scope"]);
        }

        return array_key_exists($filter["plan_id"], $planAvailability);
    }

    private function locationAvailableForProduct(array $location, array $filter)
    {
        if(!$filter["has_plan_id"]) {
            return !empty($location["available"]);
        }

        $planAvailability = $this->locationPlanAvailability($location);
        if(array_key_exists($filter["plan_id"], $planAvailability)) {
            return !empty($location["available"]) && !empty($planAvailability[$filter["plan_id"]]);
        }

        return empty($planAvailability) && empty($filter["enforce_plan_scope"]) && !empty($location["available"]);
    }

    private function locationsHavePlanData(array $locations)
    {
        foreach ($locations as $location) {
            if(is_array($location) && !empty($this->locationPlanAvailability($location))) {
                return true;
            }
        }

        return false;
    }

    private function locationPlanAvailability(array $location)
    {
        return isset($location["plan_availability"]) && is_array($location["plan_availability"]) ? $location["plan_availability"] : [];
    }

    private function ensureOption($groupId)
    {
        $option = Capsule::table("tblproductconfigoptions")
            ->where("gid", $groupId)
            ->where(function ($query) {
                $query->where("optionname", "location")->orWhere("optionname", "like", "location|%");
            })
            ->first();

        if($option) {
            $values = [
                "optionname" => self::OPTION_NAME,
                "optiontype" => "1",
                "hidden" => 0,
            ];
            if((string) $option->optionname !== (string) $values["optionname"] || (string) $option->optiontype !== (string) $values["optiontype"] || (string) $option->hidden !== "0") {
                Capsule::table("tblproductconfigoptions")->where("id", $option->id)->update($values);
            }
            return (int) $option->id;
        }

        return Capsule::table("tblproductconfigoptions")->insertGetId([
            "gid" => $groupId,
            "optionname" => self::OPTION_NAME,
            "optiontype" => "1",
            "qtyminimum" => 0,
            "qtymaximum" => 0,
            "order" => 0,
            "hidden" => 0,
        ]);
    }

    private function markMissingLocationsLegacy($optionId, array $seen, $productId, array &$warnings, $subs = null)
    {
        if($subs === null) {
            $subs = Capsule::table("tblproductconfigoptionssub")->where("configid", $optionId)->get();
        }
        $seenMap = array_fill_keys($seen, true);
        $usedLocations = $this->activeLocationApiIds($productId, $optionId);
        foreach ($subs as $sub) {
            $apiId = self::extractApiValue($sub->optionname);
            $apiKey = strtolower($apiId);
            if(isset($seenMap[$apiKey])) {
                continue;
            }

            if(isset($usedLocations[$apiKey])) {
                if((string) $sub->hidden !== "1") {
                    Capsule::table("tblproductconfigoptionssub")->where("id", $sub->id)->update(["hidden" => "1"]);
                }
                $warnings[] = $apiId . " marked legacy because active services may use it.";
            } else {
                if((string) $sub->hidden !== "1") {
                    Capsule::table("tblproductconfigoptionssub")->where("id", $sub->id)->update(["hidden" => "1"]);
                }
            }
        }
    }

    private function activeLocationApiIds($productId, $optionId)
    {
        $rows = Capsule::table("tblhostingconfigoptions")
            ->join("tblhosting", "tblhosting.id", "=", "tblhostingconfigoptions.relid")
            ->join("tblproductconfigoptionssub", "tblproductconfigoptionssub.id", "=", "tblhostingconfigoptions.optionid")
            ->where("tblhosting.packageid", (int) $productId)
            ->whereIn("tblhosting.domainstatus", ["Active", "Suspended", "Pending"])
            ->where("tblproductconfigoptionssub.configid", (int) $optionId)
            ->pluck("tblproductconfigoptionssub.optionname");

        $used = [];
        foreach ($rows as $optionName) {
            $apiId = self::extractApiValue($optionName);
            if($apiId !== "") {
                $used[strtolower($apiId)] = true;
            }
        }
        return $used;
    }

    private function ensurePricingRowsForSubs(array $subIds)
    {
        $currencyIds = array_map('intval', Capsule::table('tblcurrencies')->pluck('id')->all());

        $subIds = array_values(array_unique(array_filter(array_map("intval", $subIds))));
        if(empty($currencyIds) || empty($subIds)) {
            return;
        }

        $existingRows = Capsule::table("tblpricing")
            ->where("type", "configoptions")
            ->whereIn("relid", $subIds)
            ->whereIn("currency", $currencyIds)
            ->select(["relid", "currency"])
            ->get();
        $existing = [];
        foreach ($existingRows as $row) {
            $existing[(int) $row->relid . ":" . (int) $row->currency] = true;
        }

        $inserts = [];
        foreach ($subIds as $subId) {
            foreach ($currencyIds as $currencyId) {
                if(isset($existing[$subId . ":" . $currencyId])) {
                    continue;
                }
                $inserts[] = [
                    "type" => "configoptions",
                    "currency" => $currencyId,
                    "relid" => $subId,
                    "monthly" => "0.00",
                    "quarterly" => "0.00",
                    "semiannually" => "0.00",
                    "annually" => "0.00",
                    "biennially" => "0.00",
                    "triennially" => "0.00",
                ];
            }
        }

        foreach (array_chunk($inserts, 500) as $chunk) {
            Capsule::table("tblpricing")->insert($chunk);
        }
    }

    private function flattenLocationGroups($payload, array $context = [], $depth = 0)
    {
        $locations = [];
        if(!is_array($payload) || (int) $depth >= 8) {
            return $locations;
        }

        $isList = self::isListArray($payload);
        $itemCount = 0;
        foreach ($payload as $key => $value) {
            if($itemCount >= 2000 || count($locations) >= 2000) {
                break;
            }
            $nextContext = $context;
            if(!$isList && (is_string($key) || is_int($key))) {
                $nextContext[] = (string) $key;
            }

            if(is_array($value) && isset($value["id"])) {
                $value["_onecloud_context"] = $nextContext;
                $locations[] = $value;
            } elseif(is_array($value)) {
                foreach ($this->flattenLocationGroups($value, $nextContext, (int) $depth + 1) as $nestedLocation) {
                    if(count($locations) >= 2000) {
                        break;
                    }
                    $locations[] = $nestedLocation;
                }
            }
            $itemCount++;
        }

        return $locations;
    }

    private static function detectLocationPlanAvailability(array $location, $defaultAvailable)
    {
        $availability = [];
        $contextAvailable = self::availabilityFromContext(isset($location["_onecloud_context"]) && is_array($location["_onecloud_context"]) ? $location["_onecloud_context"] : [], $defaultAvailable);
        if(isset($location["_onecloud_context"]) && is_array($location["_onecloud_context"])) {
            foreach ($location["_onecloud_context"] as $contextItem) {
                if(self::isConcretePlanId($contextItem)) {
                    self::addPlanAvailability($availability, $contextItem, $contextAvailable);
                }
            }
        }

        foreach (["plan", "plans", "plan_id", "plan_ids", "size", "sizes", "size_id", "size_ids", "instance_size", "instance_sizes", "package", "packages", "package_id", "package_ids", "available_plans", "allowed_plans", "available_sizes", "allowed_sizes", "products", "offers", "pricing", "prices"] as $key) {
            if(isset($location[$key])) {
                self::collectPlanAvailability($location[$key], $availability, $defaultAvailable, true);
            }
        }

        return $availability;
    }

    private static function collectPlanAvailability($value, array &$availability, $defaultAvailable, $insidePlanContext = false, $depth = 0)
    {
        if((int) $depth >= 8 || count($availability) >= 5000) {
            return;
        }
        if(is_scalar($value)) {
            if($insidePlanContext) {
                self::addPlanAvailability($availability, $value, $defaultAvailable);
            }
            return;
        }

        if(!is_array($value)) {
            return;
        }

        $isList = self::isListArray($value);
        if(!$isList && self::looksLikePlanObject($value)) {
            $itemAvailable = self::availabilityFromPayload($value, $defaultAvailable);
            foreach (["id", "plan_id", "size_id", "instance_size", "package_id"] as $idKey) {
                if(isset($value[$idKey])) {
                    self::addPlanAvailability($availability, $value[$idKey], $itemAvailable);
                }
            }
            foreach (["plans", "plan_ids", "sizes", "size_ids", "instance_sizes", "packages", "package_ids"] as $nestedKey) {
                if(isset($value[$nestedKey])) {
                    self::collectPlanAvailability($value[$nestedKey], $availability, $itemAvailable, true, (int) $depth + 1);
                }
            }
            return;
        }

        if(!$isList) {
            $itemCount = 0;
            foreach ($value as $key => $item) {
                if($itemCount >= 5000 || count($availability) >= 5000) {
                    break;
                }
                $itemCount++;
                $statusKey = strtolower((string) $key);
                if(in_array($statusKey, ["available", "allowed", "enabled", "active"], true)) {
                    self::collectPlanAvailability($item, $availability, true, true, (int) $depth + 1);
                    continue;
                }
                if(in_array($statusKey, ["unavailable", "disabled", "inactive", "legacy", "soldout", "sold_out"], true)) {
                    self::collectPlanAvailability($item, $availability, false, true, (int) $depth + 1);
                    continue;
                }

                $itemAvailable = self::availabilityFromPayload($item, $defaultAvailable);
                if(is_scalar($item)) {
                    if(self::isConcretePlanId($key)) {
                        self::addPlanAvailability($availability, $key, $itemAvailable);
                    } else {
                        self::addPlanAvailability($availability, $item, $itemAvailable);
                    }
                } else {
                    if(self::isConcretePlanId($key)) {
                        self::addPlanAvailability($availability, $key, $itemAvailable);
                    }
                    self::collectPlanAvailability($item, $availability, $itemAvailable, true, (int) $depth + 1);
                }
            }
        } else {
            $itemCount = 0;
            foreach ($value as $item) {
                if($itemCount >= 5000 || count($availability) >= 5000) {
                    break;
                }
                self::collectPlanAvailability($item, $availability, $defaultAvailable, true, (int) $depth + 1);
                $itemCount++;
            }
        }

        if(isset($value["id"])) {
            self::addPlanAvailability($availability, $value["id"], self::availabilityFromPayload($value, $defaultAvailable));
        }

        foreach (["plan", "plans", "plan_id", "plan_ids", "size", "sizes", "size_id", "size_ids", "instance_size", "instance_sizes", "package", "packages", "package_id", "package_ids"] as $key) {
            if(isset($value[$key])) {
                self::collectPlanAvailability($value[$key], $availability, self::availabilityFromPayload($value, $defaultAvailable), true, (int) $depth + 1);
            }
        }
    }

    private static function addPlanAvailability(array &$availability, $planId, $available)
    {
        $planId = self::normalizePlanId($planId);
        if($planId === "") {
            return;
        }

        $availability[$planId] = !empty($availability[$planId]) || (bool) $available;
    }

    private static function looksLikePlanObject(array $value)
    {
        foreach (["id", "plan_id", "size_id", "instance_size", "package_id"] as $key) {
            if(isset($value[$key])) {
                return true;
            }
        }

        return false;
    }

    private static function availabilityFromPayload($payload, $defaultAvailable)
    {
        $available = self::booleanAvailability($defaultAvailable, true);
        if(!is_array($payload)) {
            return $available;
        }

        foreach (["creation_allowed", "available", "is_available", "enabled"] as $availabilityKey) {
            if(isset($payload[$availabilityKey])) {
                $available = self::booleanAvailability($payload[$availabilityKey], $available);
                break;
            }
        }

        $status = isset($payload["status"]) ? strtolower(self::safeScalarText($payload["status"], 40)) : "";
        if(in_array($status, ["disabled", "unavailable", "inactive", "legacy", "soldout", "sold_out", "sold-out", "out_of_stock"], true)) {
            $available = false;
        }

        return $available;
    }

    private static function booleanAvailability($value, $defaultAvailable)
    {
        if(is_bool($value)) {
            return $value;
        }
        if(is_int($value) || is_float($value)) {
            return $value != 0;
        }
        if(is_string($value)) {
            $normalized = strtolower(trim($value));
            if(in_array($normalized, ["0", "false", "no", "off", "disabled", "unavailable", "inactive", "legacy", "soldout", "sold_out", "sold-out", "out_of_stock"], true)) {
                return false;
            }
            if(in_array($normalized, ["1", "true", "yes", "on", "enabled", "available", "active", "allowed"], true)) {
                return true;
            }
        }

        return (bool) $defaultAvailable;
    }

    private static function safeScalarText($value, $maxLength)
    {
        if(!is_scalar($value) || is_bool($value)) {
            return "";
        }

        $value = preg_replace("/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/", " ", trim((string) $value));
        return substr($value, 0, max(1, (int) $maxLength));
    }

    private static function availabilityFromContext(array $context, $defaultAvailable)
    {
        $available = self::booleanAvailability($defaultAvailable, true);
        foreach ($context as $item) {
            if(!is_scalar($item)) {
                continue;
            }
            $item = strtolower(trim((string) $item));
            if(in_array($item, ["unavailable", "disabled", "inactive", "legacy", "soldout", "sold_out", "sold-out", "out_of_stock"], true)) {
                return false;
            }
            if(in_array($item, ["available", "allowed", "enabled", "active"], true)) {
                $available = true;
            }
        }

        return $available;
    }

    private static function normalizePlanId($value)
    {
        if(is_array($value)) {
            $value = reset($value);
        }

        if(is_bool($value) || $value === null) {
            return "";
        }

        $value = self::extractApiValue(trim((string) $value));
        if(preg_match("/\\s/", $value)) {
            return "";
        }

        $value = strtolower($value);
        $value = preg_replace("/[^a-z0-9_.:-]/", "", $value);
        $genericGroups = ["public", "professional", "development", "developer", "dev", "unlimited", "unmetered", "general", "generalpurpose", "highperformance", "storage", "plans", "sizes", "packages", "locations"];
        return in_array($value, $genericGroups, true) ? "" : $value;
    }

    private static function isConcretePlanId($value)
    {
        $value = self::normalizePlanId($value);
        return $value !== "" && (bool) preg_match("/[0-9]/", $value);
    }

    private static function isListArray(array $value)
    {
        if($value === []) {
            return true;
        }

        return array_keys($value) === range(0, count($value) - 1);
    }

    private static function serviceFieldDefinition($serviceId, $fieldName, $productId = 0)
    {
        $productId = (int) $productId;
        if($productId <= 0) {
            $productId = (int) Capsule::table("tblhosting")->where("id", (int) $serviceId)->value("packageid");
        }
        if($productId <= 0) {
            return null;
        }

        return Capsule::table("tblcustomfields")
            ->where(["type" => "product", "relid" => $productId])
            ->where(function ($query) use ($fieldName) {
                $query->where("fieldname", $fieldName)
                    ->orWhereRaw('substr(fieldname, 1, ?) = ?', [strlen($fieldName) + 1, $fieldName . '|']);
            })
            ->first();
    }

    private static function ensureSyncSetting($key, $default)
    {
        if(self::syncSetting($key, "") === "") {
            self::setSyncSetting($key, $default);
        }
    }

    private static function acquireSyncLock($ttlSeconds = 1800)
    {
        unset($ttlSeconds);
        $lockName = "onecloud_" . substr(md5(__DIR__), 0, 12) . "_location_sync";
        $row = Capsule::connection()->selectOne("SELECT GET_LOCK(?, 0) AS acquired", [$lockName]);
        $acquired = is_object($row) && isset($row->acquired) ? $row->acquired : (is_array($row) && isset($row["acquired"]) ? $row["acquired"] : 0);
        if((int) $acquired === 1) {
            self::$syncLockName = $lockName;
            return true;
        }

        return false;
    }

    private static function releaseSyncLock()
    {
        if(self::$syncLockName === "") {
            return;
        }

        try {
            Capsule::connection()->selectOne("SELECT RELEASE_LOCK(?) AS released", [self::$syncLockName]);
        } catch (\Throwable $e) {
            if(function_exists("logActivity")) {
                logActivity("OneCloud location sync lock release warning: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
            }
        } finally {
            self::$syncLockName = "";
        }
    }

    private static function setSyncStatus($status, $message, $count, array $warnings)
    {
        self::setSyncSetting("LastStatus", $status);
        self::setSyncSetting("LastMessage", $message);
        self::setSyncSetting("LastRun", date("Y-m-d H:i:s"));
        self::setSyncSetting("LastBatchRun", date("Y-m-d H:i:s"));
        self::setSyncSetting("LastCount", (string) $count);
        self::setSyncSetting("Warnings", implode("\n", array_slice(array_values(array_unique($warnings)), 0, 50)));
    }

    private static function setPartialSyncStatus($message, $count, array $warnings)
    {
        self::setSyncSetting("LastStatus", "partial");
        self::setSyncSetting("LastMessage", $message);
        self::setSyncSetting("LastBatchRun", date("Y-m-d H:i:s"));
        self::setSyncSetting("LastCount", (string) $count);
        self::setSyncSetting("Warnings", implode("\n", array_slice(array_values(array_unique($warnings)), 0, 50)));
    }

    private static function setErrorSyncStatus($message, $count, array $warnings)
    {
        self::setSyncSetting("LastStatus", "error");
        self::setSyncSetting("LastMessage", $message);
        self::setSyncSetting("LastBatchRun", date("Y-m-d H:i:s"));
        self::setSyncSetting("LastCount", (string) $count);
        self::setSyncSetting("Warnings", implode("\n", array_slice(array_values(array_unique($warnings)), 0, 50)));
    }

    private static function optionObject($optionName)
    {
        $object = new stdClass();
        $object->api_id = self::extractApiValue($optionName);
        $parts = explode("|", (string) $optionName, 2);
        $object->label = isset($parts[1]) ? $parts[1] : $object->api_id;
        return $object;
    }
}
