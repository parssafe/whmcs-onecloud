<?php
if(!defined("WHMCS")) {
    exit("This file cannot be accessed directly");
}
foreach ([__DIR__ . "/../servers/OneCloud/lib/OneCloud.php", __DIR__ . "/../../servers/OneCloud/lib/OneCloud.php"] as $oneCloudLib) {
    if(file_exists($oneCloudLib)) {
        require_once $oneCloudLib;
        break;
    }
}
function OneCloud_config()
{
    return [
        "name" => "OneCloud Automation",
        "version" => "1.0",
        "author" => "Mahdi Sedighi",
        "description" => "OneCloud VM Manager 1.0 Final. Designed by Mahdi Sedighi. Manage accounts and settings under Addons > OneCloud.",
        "language" => "english",
        "fields" => [],
    ];
}
function OneCloud_ensurePlaceholderServer()
{
    $exists = WHMCS\Database\Capsule::table("tblservers")
        ->where("hostname", "oneprovider.onecloud.automation")
        ->where("type", "OneCloud")
        ->value("id");
    if($exists) {
        return;
    }

    WHMCS\Database\Capsule::table("tblservers")->insert([
        "name" => "None",
        "hostname" => "oneprovider.onecloud.automation",
        "ipaddress" => "127.0.0.1",
        "type" => "OneCloud",
        "active" => 1,
        "maxaccounts" => 200,
        "secure" => "on",
        "noc" => "OneProvider",
    ]);
}
function OneCloud_activate()
{
    try {
        if(class_exists("WHMCS\\Module\\Server\\OneCloud\\OneCloudSync")) {
            WHMCS\Module\Server\OneCloud\OneCloudSync::installSchema();
        }
        OneCloud_ensurePlaceholderServer();
        if(!WHMCS\Database\Capsule::table("tblemailtemplates")->where(["type" => "product", "name" => "OneCloud Datatraffic Notification"])->value("id")) {
            WHMCS\Database\Capsule::table("tblemailtemplates")->insert(["type" => "product", "name" => "OneCloud Datatraffic Notification", "subject" => "{\$company_name} - Bandwidth Overdue Notification", "message" => "<p>Dear {\$client_first_name},</p>\n<p>We are pleased to tell you that the Cloud Server you are having with us has now been used {\$bwused}% bandwidth limit of total assigned.</p>\n<p>Billing Panel URL: {\$whmcs_link}<br /> Domain: {\$service_domain}<br />Server Main IP: {\$service_ip}<br />Bandwidth Used : {\$bwused}% of the total assigned</p>\n<p>{\$signature}</p>", "custom" => "0"]);
        }
    } catch (Throwable $ex) {
        $message = \WHMCS\Module\Server\OneCloud\Runtime::adminErrorMessage($ex);
        logActivity("OneCloud Automation activation failed: " . $message);
        return ["status" => "error", "description" => $message];
    }
    return ["status" => "success", "description" => "OneCloud 1.0 Final activated. Designed by Mahdi Sedighi. Open Addons > OneCloud to configure the module."];
}
function OneCloud_deactivate()
{
    try {
        logActivity("OneCloud Automation deactivated. No database rows were deleted by the module.");
    } catch (Exception $ex) {
        logActivity("OneCloud Automation Deactivation error: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($ex));
    }
    return ["status" => "success", "description" => "Module has been deactivated successfully."];
}
function OneCloud_upgrade()
{
    try {
        if(class_exists("WHMCS\\Module\\Server\\OneCloud\\OneCloudSync")) {
            WHMCS\Module\Server\OneCloud\OneCloudSync::installSchema();
        }
        OneCloud_ensurePlaceholderServer();
    } catch (Throwable $ex) {
        logActivity("OneCloud Automation Upgrade error: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($ex));
    }
}
function OneCloud_setAddonSetting($setting, $value)
{
    WHMCS\Database\Capsule::table("tbladdonmodules")->updateOrInsert(["module" => "OneCloud", "setting" => $setting], ["value" => (string) $value]);
    if(class_exists("WHMCS\\Module\\Server\\OneCloud\\OneCloud")) {
        WHMCS\Module\Server\OneCloud\OneCloud::updateAddonSettingCache($setting, $value);
    }
    if(class_exists("WHMCS\\Module\\Server\\OneCloud\\OneCloudSync")) {
        WHMCS\Module\Server\OneCloud\OneCloudSync::updateAddonSettingCache($setting, $value);
    }
}
function OneCloud_configSetting($setting, $default = "")
{
    $cacheKey = (string) $setting;
    if(isset($GLOBALS["OneCloudConfigSettingCache"]) && array_key_exists($cacheKey, $GLOBALS["OneCloudConfigSettingCache"])) {
        $value = $GLOBALS["OneCloudConfigSettingCache"][$cacheKey];
        return $value !== null && $value !== "" ? $value : $default;
    }

    $value = WHMCS\Database\Capsule::table("tblconfiguration")->where("setting", $cacheKey)->value("value");
    if(!isset($GLOBALS["OneCloudConfigSettingCache"]) || !is_array($GLOBALS["OneCloudConfigSettingCache"])) {
        $GLOBALS["OneCloudConfigSettingCache"] = [];
    }
    $GLOBALS["OneCloudConfigSettingCache"][$cacheKey] = $value;
    return $value !== null && $value !== "" ? $value : $default;
}
function OneCloud_setConfigSetting($setting, $value)
{
    $setting = (string) $setting;
    $value = (string) $value;
    $updated = WHMCS\Database\Capsule::table("tblconfiguration")
        ->where("setting", $setting)
        ->update(["value" => $value]);
    $exists = (int) $updated > 0 || WHMCS\Database\Capsule::table("tblconfiguration")->where("setting", $setting)->exists();
    if(!$exists) {
        try {
            WHMCS\Database\Capsule::table("tblconfiguration")->insert(["setting" => $setting, "value" => $value]);
        } catch (\Throwable $e) {
            WHMCS\Database\Capsule::table("tblconfiguration")
                ->where("setting", $setting)
                ->update(["value" => $value]);
        }
    }
    if(!isset($GLOBALS["OneCloudConfigSettingCache"]) || !is_array($GLOBALS["OneCloudConfigSettingCache"])) {
        $GLOBALS["OneCloudConfigSettingCache"] = [];
    }
    $GLOBALS["OneCloudConfigSettingCache"][$setting] = $value;
}
function OneCloud_verifyAdminPostRequest()
{
    if(!isset($_SERVER["REQUEST_METHOD"]) || strtoupper((string) $_SERVER["REQUEST_METHOD"]) !== "POST") {
        throw new RuntimeException("POST is required for this admin action.");
    }
    if(!function_exists("check_token")) {
        throw new RuntimeException("WHMCS CSRF validation is unavailable.");
    }
    check_token("WHMCS.admin.default");
}
function OneCloud_adminVmScanLock($acquire, $ttl = 90)
{
    static $heldLockName = "";
    unset($ttl);
    $lockName = "onecloud_" . substr(md5(__DIR__), 0, 12) . "_vm_inventory";
    try {
        if(!$acquire) {
            if($heldLockName !== "") {
                $releaseLockName = $heldLockName;
                $heldLockName = "";
                WHMCS\Database\Capsule::connection()->selectOne("SELECT RELEASE_LOCK(?) AS released", [$releaseLockName]);
            }
            return true;
        }

        $row = WHMCS\Database\Capsule::connection()->selectOne("SELECT GET_LOCK(?, 0) AS acquired", [$lockName]);
        $acquired = is_object($row) && isset($row->acquired) ? $row->acquired : (is_array($row) && isset($row["acquired"]) ? $row["acquired"] : 0);
        if((int) $acquired === 1) {
            $heldLockName = $lockName;
            return true;
        }

        return false;
    } catch (Throwable $e) {
        logActivity("OneCloud remote VM scan lock failed: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
        return null;
    }
}
function OneCloud_adminVmCacheRead($account = 'legacy')
{
    if(isset($GLOBALS["OneCloudAdminVmCacheRequest"][$account]) && is_array($GLOBALS["OneCloudAdminVmCacheRequest"][$account])) {
        return $GLOBALS["OneCloudAdminVmCacheRequest"][$account];
    }

    $defaults = [
        "rows" => [],
        "updated_at" => "",
        "message" => "No remote VM cache yet.",
        "complete" => false,
        "source" => "",
        "projects_total" => 0,
        "projects_scanned" => 0,
        "origin" => "",
    ];
    $encoded = OneCloud_configSetting("OneCloudAdminVmRowsCache" . ($account === 'legacy' ? '' : '_' . hash('sha256', $account)), "");
    if($encoded === "") {
        $GLOBALS["OneCloudAdminVmCacheRequest"][$account] = $defaults;
        return $GLOBALS["OneCloudAdminVmCacheRequest"][$account];
    }

    $payload = json_decode($encoded, true);
    if(!is_array($payload) || !isset($payload["rows"]) || !is_array($payload["rows"])) {
        $defaults["message"] = "Remote VM cache is not readable.";
        $GLOBALS["OneCloudAdminVmCacheRequest"][$account] = $defaults;
        return $GLOBALS["OneCloudAdminVmCacheRequest"][$account];
    }
    $cachedRowCount = count($payload["rows"]);

    $GLOBALS["OneCloudAdminVmCacheRequest"][$account] = array_merge($defaults, [
        "rows" => array_slice($payload["rows"], 0, 5000),
        "updated_at" => isset($payload["updated_at"]) ? substr(OneCloud_adminScalarValue($payload["updated_at"]), 0, 32) : "",
        "message" => isset($payload["message"]) ? OneCloud_adminScalarValue($payload["message"]) : "",
        "complete" => !empty($payload["complete"]) && $cachedRowCount <= 5000,
        "source" => isset($payload["source"]) ? substr(OneCloud_adminScalarValue($payload["source"]), 0, 64) : "",
        "projects_total" => isset($payload["projects_total"]) ? (int) $payload["projects_total"] : 0,
        "projects_scanned" => isset($payload["projects_scanned"]) ? (int) $payload["projects_scanned"] : 0,
        "origin" => isset($payload["origin"]) ? substr(OneCloud_adminScalarValue($payload["origin"]), 0, 16) : "",
    ]);
    return $GLOBALS["OneCloudAdminVmCacheRequest"][$account];
}
function OneCloud_adminVmCacheWrite(array $rows, $message = "", array $meta = [], $account = 'legacy')
{
    if(count($rows) > 5000) {
        logActivity("OneCloud remote VM cache write skipped: the safe row limit was exceeded.");
        return false;
    }
    $payload = [
        "updated_at" => date("Y-m-d H:i:s"),
        "rows" => array_values($rows),
        "message" => OneCloud_adminScalarValue($message),
        "complete" => array_key_exists("complete", $meta) ? (bool) $meta["complete"] : true,
        "source" => isset($meta["source"]) ? substr(OneCloud_adminScalarValue($meta["source"]), 0, 64) : "",
        "projects_total" => isset($meta["projects_total"]) ? (int) $meta["projects_total"] : 0,
        "projects_scanned" => isset($meta["projects_scanned"]) ? (int) $meta["projects_scanned"] : 0,
        "origin" => isset($meta["origin"]) ? substr(OneCloud_adminScalarValue($meta["origin"]), 0, 16) : "",
    ];
    $jsonOptions = defined("JSON_INVALID_UTF8_SUBSTITUTE") ? JSON_INVALID_UTF8_SUBSTITUTE : 0;
    $encoded = json_encode($payload, $jsonOptions);
    if($encoded === false || $encoded === "" || strlen($encoded) > 60000) {
        logActivity("OneCloud remote VM cache write skipped: JSON encoding failed.");
        return false;
    }

    try {
        OneCloud_setConfigSetting("OneCloudAdminVmRowsCache" . ($account === 'legacy' ? '' : '_' . hash('sha256', $account)), $encoded);
        unset($GLOBALS["OneCloudAdminVmCacheRequest"][$account]);
        return true;
    } catch (Exception $e) {
        logActivity("OneCloud remote VM cache write failed: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
    } catch (Throwable $e) {
        logActivity("OneCloud remote VM cache write failed: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
    }

    return false;
}
function OneCloud_adminScalarValue($value)
{
    if(is_scalar($value)) {
        $value = preg_replace("/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/", " ", trim((string) $value));
        return substr($value, 0, 500);
    }

    if(is_object($value)) {
        $value = (array) $value;
    }

    if(is_array($value)) {
        foreach (["id", "uuid", "vm_id", "instance_id", "instanceId", "vmid", "hostname", "name", "label", "domain", "ip", "ipaddress", "ip_address", "main_ip", "mainipaddress", "primary_ip", "state", "status", "billing_status", "value"] as $nestedKey) {
            if(isset($value[$nestedKey])) {
                $scalar = OneCloud_adminScalarValue($value[$nestedKey]);
                if($scalar !== "") {
                    return $scalar;
                }
            }
        }
    }

    return "";
}
function OneCloud_adminScalarFromKeys(array $row, array $keys)
{
    foreach ($keys as $key) {
        if(isset($row[$key])) {
            $scalar = OneCloud_adminScalarValue($row[$key]);
            if($scalar !== "") {
                return $scalar;
            }
        }
    }

    return "";
}
function OneCloud_adminLocationValue($value)
{
    if(is_object($value)) {
        $value = (array) $value;
    }

    if(is_array($value)) {
        $city = OneCloud_adminScalarFromKeys($value, ["city", "name", "label"]);
        $country = OneCloud_adminScalarFromKeys($value, ["country", "region", "country_code"]);
        $label = trim($city . ($country !== "" && $country !== $city ? " - " . $country : ""));
        if($label !== "") {
            return $label;
        }
    }

    return OneCloud_adminScalarValue($value);
}
function OneCloud_adminValuePresent($value)
{
    if(is_array($value)) {
        return !empty($value);
    }

    if(is_object($value)) {
        return !empty((array) $value);
    }

    return trim((string) $value) !== "";
}
function OneCloud_normalizeAdminVmRow(array $row)
{
    $id = "";
    foreach (["id", "vm_id", "instance_id", "instanceId", "vmid"] as $idKey) {
        if(isset($row[$idKey])) {
            $idValue = OneCloud_adminScalarValue($row[$idKey]);
            if($idValue !== "") {
                $id = $idValue;
                break;
            }
        }
    }
    if($id === "" && isset($row["_onecloud_hint_id"])) {
        $hintId = OneCloud_adminScalarValue($row["_onecloud_hint_id"]);
        if($hintId !== "" && preg_match("/^[a-zA-Z0-9_.:-]{3,120}$/", $hintId)) {
            $id = $hintId;
        }
    }
    if($id === "") {
        return null;
    }
    if(strlen($id) > 120 || !preg_match("/^[a-zA-Z0-9_.:-]+$/", $id)) {
        return null;
    }

    $looksLikeVm = false;
    foreach (["hostname", "name", "label", "domain", "ip", "ipaddress", "ip_address", "main_ip", "mainipaddress", "primary_ip", "billing_status", "status", "state", "server_state", "ram_mb", "memory", "space_gb", "storage", "cores", "cpus"] as $vmKey) {
        if(isset($row[$vmKey]) && OneCloud_adminValuePresent($row[$vmKey])) {
            $looksLikeVm = true;
            break;
        }
    }
    if(!$looksLikeVm) {
        return null;
    }

    $hostname = OneCloud_adminScalarFromKeys($row, ["hostname", "name", "label", "domain", "instance_name"]);
    if($hostname === "") {
        $hostname = $id;
    }

    $ip = OneCloud_adminScalarFromKeys($row, ["ip", "ipaddress", "ip_address", "main_ip", "mainipaddress", "primary_ip"]);

    $status = OneCloud_adminScalarFromKeys($row, ["billing_status", "status", "state"]);
    if($status === "" && isset($row["server_state"])) {
        $serverState = is_array($row["server_state"]) ? $row["server_state"] : (array) $row["server_state"];
        $status = OneCloud_adminScalarFromKeys($serverState, ["state", "status"]);
    }
    $location = isset($row["location"]) ? OneCloud_adminLocationValue($row["location"]) : "";
    if($location === "") {
        $city = OneCloud_adminScalarFromKeys($row, ["city"]);
        $country = OneCloud_adminScalarFromKeys($row, ["country", "region"]);
        $location = trim($city . ($country ? " - " . $country : ""));
    }

    return [
        "id" => (string) $id,
        "hostname" => (string) $hostname,
        "ip" => (string) $ip,
        "billing_status" => (string) $status,
        "location" => (string) $location,
        "memory" => OneCloud_adminScalarFromKeys($row, ["memory", "ram_mb", "ram"]),
        "storage" => OneCloud_adminScalarFromKeys($row, ["storage", "space_gb", "hdd"]),
        "cores" => OneCloud_adminScalarFromKeys($row, ["cores", "cpus", "cpu"]),
    ];
}
function OneCloud_collectAdminVmRows($payload, array &$rows, $hintId = "", $depth = 0)
{
    if(!is_array($payload) || (int) $depth >= 8 || count($rows) >= 5000) {
        return;
    }

    if($hintId !== "" && !isset($payload["_onecloud_hint_id"])) {
        $payload["_onecloud_hint_id"] = $hintId;
    }

    $normalized = OneCloud_normalizeAdminVmRow($payload);
    if($normalized) {
        $rows[$normalized["id"]] = $normalized;
    }

    $itemCount = 0;
    foreach ($payload as $key => $value) {
        if($itemCount >= 5000 || count($rows) >= 5000) {
            break;
        }
        if(is_array($value)) {
            $childHintId = "";
            if(!is_int($key) && preg_match("/^[a-zA-Z0-9_.:-]{3,120}$/", (string) $key)) {
                $childHintId = (string) $key;
            }
            OneCloud_collectAdminVmRows($value, $rows, $childHintId, (int) $depth + 1);
        }
        $itemCount++;
    }
}
function OneCloud_adminApiSuccess($response)
{
    if(!is_array($response)) {
        return false;
    }
    if(isset($response["result"])) {
        if(!is_scalar($response["result"]) || strtolower((string) $response["result"]) !== "success") {
            return false;
        }
    }

    return array_key_exists("response", $response) && is_array($response["response"]);
}
function OneCloud_adminApiMessage($response, $fallback = "OneProvider did not return a usable response.")
{
    if(is_array($response)) {
        foreach ([
            isset($response["error"]["message"]) ? $response["error"]["message"] : "",
            isset($response["response"]["message"]) ? $response["response"]["message"] : "",
            isset($response["message"]) ? $response["message"] : "",
        ] as $message) {
            if(is_scalar($message) && trim((string) $message) !== "") {
                $message = preg_replace("/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/", " ", trim((string) $message));
                return substr($message, 0, 500);
            }
        }
    }

    return (string) $fallback;
}
function OneCloud_adminVmListingIsExplicitlyEmpty($payload)
{
    if(!is_array($payload)) {
        return false;
    }
    if($payload === []) {
        return true;
    }

    foreach (["vms", "servers", "instances", "items", "data", "listing"] as $containerKey) {
        if(array_key_exists($containerKey, $payload) && is_array($payload[$containerKey]) && $payload[$containerKey] === []) {
            return true;
        }
    }
    foreach (["total", "count", "recordsTotal"] as $countKey) {
        if(array_key_exists($countKey, $payload) && is_numeric($payload[$countKey]) && (int) $payload[$countKey] === 0) {
            return true;
        }
    }

    $message = OneCloud_adminApiMessage(["response" => $payload], "");
    return $message !== "" && preg_match("/\b(?:no|zero)\b.{0,80}\b(?:vms?|virtual machines?|instances?|servers?)\b/i", $message) === 1;
}
function OneCloud_remoteAdminVmScan($OneCloud, $maxSeconds = 42)
{
    $rows = [];
    $startedAt = microtime(true);
    $maxSeconds = max(8, min(120, (int) $maxSeconds));
    if (method_exists($OneCloud, 'setRequestBudget')) {
        $OneCloud->setRequestBudget($maxSeconds);
    }
    $projectsTotal = 0;
    $projectsScanned = 0;
    $failureMessage = "";
    $configureForBudget = function ($retries = 0) use ($OneCloud, $startedAt, $maxSeconds) {
        $remaining = (float) $maxSeconds - (microtime(true) - $startedAt);
        if($remaining < 3) {
            return false;
        }
        $retries = max(0, min(1, (int) $retries));
        $requestSeconds = min(12, (int) floor($remaining - 0.5));
        if(method_exists($OneCloud, "setRequestTimeouts")) {
            $OneCloud->setRequestTimeouts(min(4, $requestSeconds), $requestSeconds, $retries);
        }
        return true;
    };

    try {
        $projectsResponse = $configureForBudget(1) ? $OneCloud->ProjectListsResponse() : [];
        if(!OneCloud_adminApiSuccess($projectsResponse) || !isset($projectsResponse["response"]["projects"]) || !is_array($projectsResponse["response"]["projects"])) {
            $failureMessage = OneCloud_adminApiMessage($projectsResponse, "The OneProvider project list was unavailable.");
        } else {
            $projects = [];
            foreach ($projectsResponse["response"]["projects"] as $project) {
                $uuid = is_array($project) && isset($project["uuid"]) ? OneCloud_adminScalarValue($project["uuid"]) : "";
                if($uuid === "" || strlen($uuid) > 120 || !preg_match("/^[a-zA-Z0-9_.:-]+$/", $uuid)) {
                    $failureMessage = "OneProvider returned a project without a UUID.";
                    continue;
                }
                $projects[$uuid] = $project;
            }
            $projectsTotal = count($projects);

            foreach ($projects as $uuid => $project) {
                if(!$configureForBudget(1)) {
                    $failureMessage = "The VM scan reached its time budget before every project was checked.";
                    break;
                }

                $listingResponse = method_exists($OneCloud, "vmsByProjectResponse")
                    ? $OneCloud->vmsByProjectResponse($uuid)
                    : [];
                if(!OneCloud_adminApiSuccess($listingResponse)) {
                    $failureMessage = "Project " . $uuid . ": " . OneCloud_adminApiMessage($listingResponse);
                    break;
                }

                $listingPayload = $listingResponse["response"];
                $projectRows = [];
                if(array_key_exists("instances", $listingPayload)) {
                    if(!is_array($listingPayload["instances"])) {
                        $failureMessage = "Project " . $uuid . ": OneProvider returned an invalid instances list.";
                        break;
                    }
                    $invalidInstance = false;
                    $instanceCount = 0;
                    foreach ($listingPayload["instances"] as $instanceKey => $instance) {
                        if($instanceCount >= 5000) {
                            $failureMessage = "Project " . $uuid . ": the VM listing exceeded the safe row limit.";
                            break;
                        }
                        $instanceCount++;
                        if(!is_array($instance)) {
                            $invalidInstance = true;
                            break;
                        }
                        if(!isset($instance["id"]) && !is_int($instanceKey) && preg_match("/^[a-zA-Z0-9_.:-]{3,120}$/", (string) $instanceKey)) {
                            $instance["_onecloud_hint_id"] = (string) $instanceKey;
                        }
                        $normalizedInstance = OneCloud_normalizeAdminVmRow($instance);
                        if(!$normalizedInstance) {
                            $invalidInstance = true;
                            break;
                        }
                        $projectRows[$normalizedInstance["id"]] = $normalizedInstance;
                    }
                    if($failureMessage !== "") {
                        break;
                    }
                    if($invalidInstance) {
                        $failureMessage = "Project " . $uuid . ": OneProvider returned an invalid VM row.";
                        break;
                    }
                } else {
                    OneCloud_collectAdminVmRows($listingPayload, $projectRows);
                }
                if(empty($projectRows) && !OneCloud_adminVmListingIsExplicitlyEmpty($listingResponse["response"])) {
                    $failureMessage = "Project " . $uuid . ": OneProvider returned an unrecognized VM listing payload.";
                    break;
                }
                foreach ($projectRows as $vmId => $projectRow) {
                    if(!isset($rows[$vmId]) && count($rows) >= 5000) {
                        $failureMessage = "The OneCloud VM inventory exceeded the safe global row limit.";
                        break;
                    }
                    $projectRow['project'] = (string) $uuid;
                    $rows[$vmId] = $projectRow;
                }
                if($failureMessage !== "") {
                    break;
                }
                $projectsScanned++;
            }

            if($failureMessage === "" && $projectsScanned === $projectsTotal) {
                return [
                    "status" => "success",
                    "complete" => true,
                    "rows" => array_values($rows),
                    "message" => count($rows) . " remote VMs found across " . $projectsScanned . " project(s).",
                    "source" => "project_listing",
                    "projects_total" => $projectsTotal,
                    "projects_scanned" => $projectsScanned,
                ];
            }
        }
    } catch (Throwable $e) {
        $failureMessage = \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e);
    }

    return [
        "status" => !empty($rows) ? "partial" : "error",
        "complete" => false,
        "rows" => array_values($rows),
        "message" => $failureMessage !== "" ? $failureMessage : "The VM scan did not finish before its time budget expired.",
        "source" => "project_listing",
        "projects_total" => $projectsTotal,
        "projects_scanned" => $projectsScanned,
    ];
}
function OneCloud_refreshAdminVmCache($maxSeconds = 42, $origin = "manual", $account = 'legacy')
{
    $maxSeconds = max(8, min(120, (int) $maxSeconds));
    $origin = $origin === "cron" ? "cron" : "manual";
    $scanLock = OneCloud_adminVmScanLock(true, max(90, $maxSeconds + 30));
    if($scanLock === null) {
        return ["status" => "error", "complete" => false, "message" => "The VM scan lock could not be acquired.", "rows" => []];
    }
    if(!$scanLock) {
        return ["status" => "locked", "complete" => false, "message" => "A OneCloud VM scan is already running.", "rows" => []];
    }

    try {
        OneCloud_setConfigSetting("OneCloudAdminVmLastAttempt", date("Y-m-d H:i:s"));
        if(function_exists("set_time_limit")) {
            @set_time_limit(max(90, $maxSeconds + 30));
        }
        if ($origin === 'cron') {
            $oldest = PHP_INT_MAX;
            $account = '';
            foreach (WHMCS\Module\Server\OneCloud\Accounts::list() as $id => $record) {
                $retry = WHMCS\Module\Server\OneCloud\Runtime::read('inventory.' . $id);
                if (($retry['retry_after'] ?? 0) > time()) { continue; }
                $time = strtotime(OneCloud_adminVmCacheRead($id)['updated_at']) ?: 0;
                if ($time < $oldest) { $oldest = $time; $account = $id; }
            }
            if ($account === '') { return ['status' => 'skipped', 'message' => 'Accounts are in retry backoff.']; }
        }
        $api = WHMCS\Module\Server\OneCloud\Accounts::api($account);
        $scan = OneCloud_remoteAdminVmScan($api, $maxSeconds);
        $scan["origin"] = $origin;

        if(!empty($scan["complete"])) {
            $message = count($scan["rows"]) . " remote VMs cached from " . str_replace("_", " ", $scan["source"]) . ".";
            if(!OneCloud_adminVmCacheWrite($scan["rows"], $message, $scan, $account)) {
                throw new RuntimeException("The complete VM scan could not be saved.");
            }
            OneCloud_setConfigSetting("OneCloudAdminVmRetryAfter", "0");
            WHMCS\Module\Server\OneCloud\Runtime::write('inventory.' . $account, ['retry_after' => 0, 'at' => time(), 'state' => 'success']);
            $scan["status"] = "success";
            $scan["message"] = $message;
            return $scan;
        }

        OneCloud_setConfigSetting("OneCloudAdminVmRetryAfter", (string) (time() + 900));
        WHMCS\Module\Server\OneCloud\Runtime::write('inventory.' . $account, ['retry_after' => time() + 900, 'at' => time(), 'state' => 'incomplete']);
        logActivity("OneCloud remote VM cache kept after an incomplete " . $origin . " scan: " . $scan["message"]);
        return $scan;
    } catch (Throwable $e) {
        try {
            OneCloud_setConfigSetting("OneCloudAdminVmRetryAfter", (string) (time() + 900));
            WHMCS\Module\Server\OneCloud\Runtime::write('inventory.' . $account, ['retry_after' => time() + 900, 'at' => time(), 'state' => 'error']);
        } catch (Throwable $ignored) {
        }
        logActivity("OneCloud remote VM cache refresh failed: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
        return ["status" => "error", "complete" => false, "message" => "The VM inventory refresh could not be completed. Check the WHMCS activity log.", "rows" => []];
    } finally {
        OneCloud_adminVmScanLock(false);
    }
}
function OneCloud_vmInventoryScheduleOptions()
{
    return [
        "off" => "Off",
        "one_hour" => "Every Hour",
        "three_hours" => "Every 3 Hours",
        "six_hours" => "Every 6 Hours",
        "twelve_hours" => "Every 12 Hours",
        "daily" => "Daily",
    ];
}
function OneCloud_vmInventorySyncSchedule()
{
    $schedule = class_exists("WHMCS\\Module\\Server\\OneCloud\\OneCloud")
        ? WHMCS\Module\Server\OneCloud\OneCloud::addonSetting("VmInventorySyncSchedule", "six_hours")
        : "six_hours";
    return array_key_exists($schedule, OneCloud_vmInventoryScheduleOptions()) ? $schedule : "six_hours";
}
function OneCloud_vmInventoryScheduleSeconds($schedule)
{
    $seconds = [
        "one_hour" => 3600,
        "three_hours" => 10800,
        "six_hours" => 21600,
        "twelve_hours" => 43200,
        "daily" => 86400,
    ];
    return isset($seconds[$schedule]) ? $seconds[$schedule] : 0;
}
function OneCloud_vmInventoryRefreshDue()
{
    $schedule = OneCloud_vmInventorySyncSchedule();
    $interval = OneCloud_vmInventoryScheduleSeconds($schedule);
    if($schedule === "off" || $interval <= 0) {
        return false;
    }
    foreach (WHMCS\Module\Server\OneCloud\Accounts::list() as $account => $record) {
        if ((WHMCS\Module\Server\OneCloud\Runtime::read('inventory.' . $account)['retry_after'] ?? 0) > time()) { continue; }
        $cache = OneCloud_adminVmCacheRead($account);
        $updatedAt = strtotime($cache['updated_at']) ?: 0;
        if (empty($cache['complete']) || time() - $updatedAt >= $interval) { return true; }
    }
    return false;
}
function OneCloud_adminVmAssignmentMap($account = 'legacy')
{
    static $cachedAssignments = [];
    if(isset($cachedAssignments[$account])) {
        return $cachedAssignments[$account];
    }

    $assignments = [];

    try {
        $assignmentRows = WHMCS\Database\Capsule::table("tblcustomfieldsvalues")
            ->join("tblcustomfields", "tblcustomfields.id", "=", "tblcustomfieldsvalues.fieldid")
            ->join("tblhosting", "tblhosting.id", "=", "tblcustomfieldsvalues.relid")
            ->join("tblproducts", "tblproducts.id", "=", "tblhosting.packageid")
            ->leftJoin("tblclients", "tblclients.id", "=", "tblhosting.userid")
            ->where("tblcustomfields.type", "product")
            ->where("tblproducts.servertype", "OneCloud")
            ->whereRaw("tblcustomfields.relid = tblhosting.packageid")
            ->where("tblcustomfieldsvalues.value", "<>", "")
            ->whereIn("tblhosting.domainstatus", ["Active", "Suspended", "Pending"])
            ->where(function ($query) {
                $query->where("tblcustomfields.fieldname", WHMCS\Module\Server\OneCloud\OneCloudSync::VM_ID_FIELD)
                    ->orWhereRaw('substr(tblcustomfields.fieldname, 1, ?) = ?', [strlen(WHMCS\Module\Server\OneCloud\OneCloudSync::VM_ID_FIELD) + 1, WHMCS\Module\Server\OneCloud\OneCloudSync::VM_ID_FIELD . '|']);
            })
            ->select([
                "tblcustomfieldsvalues.value as vm_id",
                "tblhosting.id as service_id",
                "tblhosting.userid",
                "tblhosting.domain",
                "tblhosting.dedicatedip",
                "tblhosting.domainstatus",
                "tblhosting.packageid",
                "tblclients.firstname",
                "tblclients.lastname",
                "tblclients.companyname",
                "tblclients.email",
                "tblproducts.name as product_name",
            ])
            ->get();

        $serviceIds = [];
        foreach ($assignmentRows as $assignmentRow) {
            $serviceIds[] = (int) $assignmentRow->service_id;
        }
        $serviceIds = array_values(array_unique(array_filter($serviceIds)));
        if(empty($serviceIds)) {
            $cachedAssignments[$account] = [];
            return $cachedAssignments[$account];
        }

        $locations = [];
        $locationRows = WHMCS\Database\Capsule::table("tblhostingconfigoptions")
            ->join("tblproductconfigoptionssub", "tblproductconfigoptionssub.id", "=", "tblhostingconfigoptions.optionid")
            ->join("tblproductconfigoptions", "tblproductconfigoptions.id", "=", "tblproductconfigoptionssub.configid")
            ->whereIn("tblhostingconfigoptions.relid", $serviceIds)
            ->where("tblproductconfigoptions.optionname", "like", "location|%")
            ->select(["tblhostingconfigoptions.relid", "tblproductconfigoptionssub.optionname"])
            ->get();
        foreach ($locationRows as $locationRow) {
            $parts = explode("|", (string) $locationRow->optionname, 2);
            $locations[(int) $locationRow->relid] = isset($parts[1]) ? $parts[1] : $parts[0];
        }

        $bindings = [];
        foreach (array_chunk($serviceIds, 500) as $chunk) {
            $keys = array_map(function ($id) { return 'OneCloudV4.binding.' . $id; }, $chunk);
            foreach (WHMCS\Database\Capsule::table('tblconfiguration')->whereIn('setting', $keys)->select('setting', 'value')->get() as $record) {
                $bindings[(int) substr($record->setting, strlen('OneCloudV4.binding.'))] = json_decode($record->value, true) ?: [];
            }
        }
        foreach ($assignmentRows as $service) {
            $serviceId = (int) $service->service_id;
            $binding = $bindings[$serviceId] ?? [];
            if (($binding["account"] ?? "legacy") !== $account) { continue; }
            $vmId = OneCloud_adminScalarValue($service->vm_id);
            if($vmId === "" || strlen($vmId) > 120 || !preg_match("/^[a-zA-Z0-9_.:-]+$/", $vmId)) {
                continue;
            }

            $clientName = trim((string) $service->firstname . " " . (string) $service->lastname);
            if($clientName === "" && trim((string) $service->companyname) !== "") {
                $clientName = trim((string) $service->companyname);
            }
            if($clientName === "" && trim((string) $service->email) !== "") {
                $clientName = trim((string) $service->email);
            }
            if($clientName === "") {
                $clientName = "Client #" . (int) $service->userid;
            }

            $assignment = [
                "vm_id" => $vmId,
                "service_id" => $serviceId,
                "user_id" => (int) $service->userid,
                "client_name" => $clientName,
                "client_email" => (string) $service->email,
                "service_domain" => trim((string) $service->domain) !== "" ? (string) $service->domain : "Service #" . $serviceId,
                "service_status" => (string) $service->domainstatus,
                "product_name" => (string) $service->product_name,
                "dedicatedip" => (string) $service->dedicatedip,
                "location" => isset($locations[$serviceId]) ? $locations[$serviceId] : "",
            ];
            $assignmentKey = strtolower($vmId);
            if(!empty($assignments[$assignmentKey])) {
                foreach ($assignments[$assignmentKey] as $existingAssignment) {
                    if(isset($existingAssignment["service_id"]) && (int) $existingAssignment["service_id"] === $serviceId) {
                        continue 2;
                    }
                }
            }
            $assignments[$assignmentKey][] = $assignment;
        }
    } catch (Throwable $e) {
        logActivity("OneCloud admin local VM listing failed: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
    }

    $cachedAssignments[$account] = $assignments;
    return $cachedAssignments[$account];
}
function OneCloud_adminVmRows($account = 'legacy')
{
    $rows = [];
    $assignmentsByVmId = OneCloud_adminVmAssignmentMap($account);

    $cache = OneCloud_adminVmCacheRead($account);
    foreach ($cache["rows"] as $remoteRow) {
        if(!is_array($remoteRow) || empty($remoteRow["id"])) {
            continue;
        }

        $normalized = OneCloud_normalizeAdminVmRow($remoteRow);
        if(!$normalized) {
            continue;
        }

        $vmId = (string) $normalized["id"];
        $key = strtolower($vmId);
        $assignments = isset($assignmentsByVmId[$key]) ? $assignmentsByVmId[$key] : [];
        $firstAssignment = !empty($assignments) ? $assignments[0] : null;
        if($firstAssignment) {
            if($normalized["ip"] === "" && $firstAssignment["dedicatedip"] !== "") {
                $normalized["ip"] = $firstAssignment["dedicatedip"];
            }
            if($normalized["location"] === "" && $firstAssignment["location"] !== "") {
                $normalized["location"] = $firstAssignment["location"];
            }
            if($normalized["hostname"] === "" && $firstAssignment["service_domain"] !== "") {
                $normalized["hostname"] = $firstAssignment["service_domain"];
            }
        }

        $normalized["assignment"] = $firstAssignment ? "assigned" : "unassigned";
        $normalized['project'] = OneCloud_adminScalarValue($remoteRow['project'] ?? '');
        $normalized["assignments"] = $assignments;
        $normalized["service_id"] = $firstAssignment ? (int) $firstAssignment["service_id"] : 0;
        $normalized["user_id"] = $firstAssignment ? (int) $firstAssignment["user_id"] : 0;
        $normalized["whmcs_status"] = $firstAssignment ? (string) $firstAssignment["service_status"] : "";
        $normalized["source"] = "onecloud_cache";
        $rows["remote:" . $vmId] = $normalized;
    }

    return array_values($rows);
}
function OneCloud_adminStaleAssignments($account = 'legacy')
{
    $cache = OneCloud_adminVmCacheRead($account);
    if(empty($cache["complete"]) || $cache["updated_at"] === "") {
        return [];
    }

    $remoteVmIds = [];
    foreach ($cache["rows"] as $remoteRow) {
        $normalized = is_array($remoteRow) ? OneCloud_normalizeAdminVmRow($remoteRow) : null;
        if($normalized && $normalized["id"] !== "") {
            $remoteVmIds[strtolower((string) $normalized["id"])] = true;
        }
    }

    $stale = [];
    foreach (OneCloud_adminVmAssignmentMap($account) as $vmIdKey => $assignments) {
        if(isset($remoteVmIds[$vmIdKey])) {
            continue;
        }
        foreach ($assignments as $assignment) {
            if(is_array($assignment)) {
                $stale[] = $assignment;
            }
        }
    }

    return $stale;
}
function OneCloud_locationProductSummaryRows()
{
    $rows = [];
    $products = WHMCS\Database\Capsule::table("tblproducts")
        ->where("servertype", "OneCloud")
        ->orderBy("id", "asc")
        ->select(["id", "name", "configoption1"])
        ->get();

    $productIds = [];
    foreach ($products as $product) {
        $productIds[] = (int) $product->id;
    }
    $summaries = [];
    if(!empty($productIds)) {
        $optionRows = WHMCS\Database\Capsule::table("tblproductconfiglinks")
            ->join("tblproductconfiggroups", "tblproductconfiggroups.id", "=", "tblproductconfiglinks.gid")
            ->join("tblproductconfigoptions", "tblproductconfigoptions.gid", "=", "tblproductconfiggroups.id")
            ->leftJoin("tblproductconfigoptionssub", "tblproductconfigoptionssub.configid", "=", "tblproductconfigoptions.id")
            ->whereIn("tblproductconfiglinks.pid", $productIds)
            ->where("tblproductconfigoptions.optionname", "like", "location|%")
            ->select([
                "tblproductconfiglinks.pid",
                "tblproductconfiggroups.id as group_id",
                "tblproductconfiggroups.name as group_name",
                "tblproductconfigoptionssub.id as sub_id",
                "tblproductconfigoptionssub.hidden as sub_hidden",
            ])
            ->get();
        foreach ($optionRows as $optionRow) {
            $pid = (int) $optionRow->pid;
            if(!isset($summaries[$pid])) {
                $summaries[$pid] = ["group_id" => (int) $optionRow->group_id, "total" => 0, "active" => 0];
            }
            if($optionRow->sub_id === null) {
                continue;
            }
            $summaries[$pid]["total"]++;
            if($optionRow->sub_hidden === null || in_array((string) $optionRow->sub_hidden, ["", "0"], true)) {
                $summaries[$pid]["active"]++;
            }
        }
    }

    foreach ($products as $product) {
        $productId = (int) $product->id;
        $groupName = WHMCS\Module\Server\OneCloud\OneCloudSync::productLocationGroupName($productId);
        $summary = isset($summaries[$productId]) ? $summaries[$productId] : ["group_id" => 0, "total" => 0, "active" => 0];

        $rows[] = [
            "product_id" => $productId,
            "product_name" => (string) $product->name,
            "plan_id" => (string) $product->configoption1,
            "group_name" => $groupName,
            "group_id" => (int) $summary["group_id"],
            "total" => (int) $summary["total"],
            "active" => (int) $summary["active"],
            "hidden" => max(0, (int) $summary["total"] - (int) $summary["active"]),
        ];
    }

    return $rows;
}
function OneCloud_renderSyncDashboard($modulelink)
{
    if(!class_exists("WHMCS\\Module\\Server\\OneCloud\\OneCloudSync")) {
        echo "<div class=\"errorbox\">OneCloud server module library could not be loaded. Verify the servers/OneCloud directory is installed.</div>";
        return;
    }

    WHMCS\Module\Server\OneCloud\OneCloudSync::installSchema();
    $notice = "";

    if(isset($_POST["onecloud_action"]) && $_POST["onecloud_action"] === "save_schedule") {
        OneCloud_verifyAdminPostRequest();
        $schedule = isset($_POST["location_sync_schedule"]) && is_scalar($_POST["location_sync_schedule"]) ? (string) $_POST["location_sync_schedule"] : "six_hours";
        if(!array_key_exists($schedule, WHMCS\Module\Server\OneCloud\OneCloudSync::locationSyncScheduleOptions())) {
            $schedule = "six_hours";
        }
        OneCloud_setAddonSetting("LocationSyncSchedule", $schedule);
        WHMCS\Module\Server\OneCloud\OneCloudSync::setSyncSetting("Schedule", $schedule);
        $batchSize = isset($_POST["location_sync_batch_size"]) && is_scalar($_POST["location_sync_batch_size"]) ? (int) $_POST["location_sync_batch_size"] : WHMCS\Module\Server\OneCloud\OneCloudSync::DEFAULT_CRON_BATCH_SIZE;
        $batchSize = WHMCS\Module\Server\OneCloud\OneCloudSync::locationSyncBatchSize($batchSize);
        OneCloud_setAddonSetting("LocationSyncBatchSize", (string) $batchSize);
        WHMCS\Module\Server\OneCloud\OneCloudSync::setSyncSetting("BatchSize", (string) $batchSize);
        $vmInventorySchedule = isset($_POST["vm_inventory_sync_schedule"]) && is_scalar($_POST["vm_inventory_sync_schedule"]) ? (string) $_POST["vm_inventory_sync_schedule"] : "six_hours";
        if(!array_key_exists($vmInventorySchedule, OneCloud_vmInventoryScheduleOptions())) {
            $vmInventorySchedule = "six_hours";
        }
        OneCloud_setAddonSetting("VmInventorySyncSchedule", $vmInventorySchedule);
        $notice = "<div class=\"successbox\"><strong>Location and VM inventory schedules saved.</strong></div>";
    }

    if(isset($_POST["onecloud_action"]) && $_POST["onecloud_action"] === "sync_now") {
        OneCloud_verifyAdminPostRequest();
        $api = new WHMCS\Module\Server\OneCloud\OneCloud();
        if(method_exists($api, "setRequestTimeouts")) {
            $api->setRequestTimeouts(8, 35, 1);
        }
        $sync = new WHMCS\Module\Server\OneCloud\OneCloudSync($api);
        $result = $sync->syncLocationsForAllProducts();
        if($result["status"] === "success") {
            $notice = "<div class=\"successbox\"><strong>Location sync completed.</strong> Locations: " . (int) $result["locations_count"] . ".</div>";
        } else {
            $notice = "<div class=\"errorbox\"><strong>Sync failed.</strong> " . htmlspecialchars($result["message"], ENT_QUOTES, "UTF-8") . "</div>";
        }
    }

    if(isset($_POST["onecloud_action"]) && $_POST["onecloud_action"] === "refresh_vm_cache") {
        OneCloud_verifyAdminPostRequest();
        $scanResult = OneCloud_refreshAdminVmCache(26, "manual");
        if($scanResult["status"] === "success") {
            $notice = "<div class=\"successbox\"><strong>Remote VM cache refreshed.</strong> VMs cached: " . count($scanResult["rows"]) . ". A complete empty result is accepted, so remotely deleted VMs disappear from the live inventory.</div>";
        } elseif($scanResult["status"] === "locked") {
            $notice = "<div class=\"infobox\"><strong>A OneCloud VM scan is already running.</strong> The current cache remains available.</div>";
        } else {
            $notice = "<div class=\"errorbox\"><strong>Remote VM cache was not replaced.</strong> The scan was incomplete, so the previous complete cache was kept. " . htmlspecialchars($scanResult["message"], ENT_QUOTES, "UTF-8") . "</div>";
        }
    }

    $status = WHMCS\Module\Server\OneCloud\OneCloudSync::latestStatus();
    $schedule = WHMCS\Module\Server\OneCloud\OneCloudSync::locationSyncSchedule();
    $batchSize = WHMCS\Module\Server\OneCloud\OneCloudSync::locationSyncBatchSize();
    $vmInventorySchedule = OneCloud_vmInventorySyncSchedule();
    $locationCount = (int) $status->locations_count;
    $warnings = trim((string) $status->warnings);
    $remoteVmCache = OneCloud_adminVmCacheRead();
    $whmcsVersion = WHMCS\Database\Capsule::table("tblconfiguration")->where("setting", "Version")->value("value");
    $token = function_exists("generate_token") ? generate_token("plain") : "";

    echo $notice;
    echo "<div class=\"panel panel-default\">";
    echo "<div class=\"panel-heading\"><strong>OneProvider Location Sync</strong></div>";
    echo "<div class=\"panel-body\">";
    echo "<form method=\"post\" action=\"" . htmlspecialchars($modulelink, ENT_QUOTES, "UTF-8") . "\" class=\"form-inline\">";
    echo "<input type=\"hidden\" name=\"onecloud_action\" value=\"save_schedule\">";
    if($token) {
        echo "<input type=\"hidden\" name=\"token\" value=\"" . htmlspecialchars($token, ENT_QUOTES, "UTF-8") . "\">";
    }
    echo "<label>Schedule&nbsp;</label><select name=\"location_sync_schedule\" class=\"form-control input-sm\">";
    foreach (["off" => "Off", "one_hour" => "Every Hour", "three_hours" => "Every 3 Hours", "six_hours" => "Every 6 Hours", "twelve_hours" => "Every 12 Hours", "daily" => "Daily"] as $value => $label) {
        echo "<option value=\"" . $value . "\"" . ($schedule === $value ? " selected" : "") . ">" . $label . "</option>";
    }
    echo "</select> <label style=\"margin-left:10px;\">Cron batch&nbsp;</label><select name=\"location_sync_batch_size\" class=\"form-control input-sm\">";
    foreach ([3, 5, 10, 15, 30] as $value) {
        echo "<option value=\"" . $value . "\"" . ($batchSize === $value ? " selected" : "") . ">" . $value . " products/run</option>";
    }
    echo "</select> <label style=\"margin-left:10px;\">VM inventory&nbsp;</label><select name=\"vm_inventory_sync_schedule\" class=\"form-control input-sm\">";
    foreach (OneCloud_vmInventoryScheduleOptions() as $value => $label) {
        echo "<option value=\"" . htmlspecialchars($value, ENT_QUOTES, "UTF-8") . "\"" . ($vmInventorySchedule === $value ? " selected" : "") . ">" . htmlspecialchars($label, ENT_QUOTES, "UTF-8") . "</option>";
    }
    echo "</select> <button type=\"submit\" class=\"btn btn-default btn-sm\">Save Schedules</button>";
    echo "</form><br>";
    echo "<form method=\"post\" action=\"" . htmlspecialchars($modulelink, ENT_QUOTES, "UTF-8") . "\">";
    echo "<input type=\"hidden\" name=\"onecloud_action\" value=\"sync_now\">";
    if($token) {
        echo "<input type=\"hidden\" name=\"token\" value=\"" . htmlspecialchars($token, ENT_QUOTES, "UTF-8") . "\">";
    }
    echo "<button type=\"submit\" class=\"btn btn-primary\"><i class=\"fa fa-refresh\"></i> Sync Locations Now</button>";
    echo "</form>";
    echo "<form method=\"post\" action=\"" . htmlspecialchars($modulelink, ENT_QUOTES, "UTF-8") . "\" style=\"margin-top:8px;\">";
    echo "<input type=\"hidden\" name=\"onecloud_action\" value=\"refresh_vm_cache\">";
    if($token) {
        echo "<input type=\"hidden\" name=\"token\" value=\"" . htmlspecialchars($token, ENT_QUOTES, "UTF-8") . "\">";
    }
    echo "<button type=\"submit\" class=\"btn btn-default\"><i class=\"fa fa-cloud-download\"></i> Scan OneCloud VM List</button>";
    echo " <small>Atomically refreshes the read-only VM cache and matches ownership by <code>oneprovider_vm_id</code>. Last complete scan: " . htmlspecialchars($remoteVmCache["updated_at"] !== "" ? $remoteVmCache["updated_at"] : "Never", ENT_QUOTES, "UTF-8") . ".</small>";
    echo "</form>";
    echo "<br><table class=\"table table-striped table-bordered\"><tbody>";
    echo "<tr><td>Last Sync</td><td>" . htmlspecialchars($status && $status->finished_at ? $status->finished_at : "Never", ENT_QUOTES, "UTF-8") . "</td><td>Status</td><td>" . htmlspecialchars($status ? $status->status : "not synced", ENT_QUOTES, "UTF-8") . "</td></tr>";
    echo "<tr><td>Schedule</td><td>" . htmlspecialchars($schedule, ENT_QUOTES, "UTF-8") . "</td><td>Last Message</td><td>" . htmlspecialchars($status ? $status->message : "", ENT_QUOTES, "UTF-8") . "</td></tr>";
    echo "<tr><td>Cron Batch Size</td><td>" . (int) $batchSize . " products/run</td><td>Cron Progress</td><td>" . (int) $status->products_processed . " / " . (int) $status->products_total . ($status->retry_after > time() ? " (retry after " . date("Y-m-d H:i:s", $status->retry_after) . ")" : "") . "</td></tr>";
    echo "<tr><td>VM Inventory Cron</td><td>" . htmlspecialchars($vmInventorySchedule, ENT_QUOTES, "UTF-8") . "</td><td>VM Cache</td><td>" . (!empty($remoteVmCache["complete"]) ? "Complete" : "Awaiting a complete scan") . " / " . count($remoteVmCache["rows"]) . " VM(s) / " . htmlspecialchars($remoteVmCache["source"] !== "" ? $remoteVmCache["source"] : "unknown source", ENT_QUOTES, "UTF-8") . "</td></tr>";
    echo "<tr><td>PHP Version</td><td>" . PHP_VERSION . "</td><td>WHMCS Version</td><td>" . htmlspecialchars($whmcsVersion, ENT_QUOTES, "UTF-8") . "</td></tr>";
    echo "</tbody></table>";
    $productSummaryRows = OneCloud_locationProductSummaryRows();
    $activeLocationTotal = 0;
    $hiddenLocationTotal = 0;
    foreach ($productSummaryRows as $summaryRow) {
        $activeLocationTotal += (int) $summaryRow["active"];
        $hiddenLocationTotal += (int) $summaryRow["hidden"];
    }
    echo "<div class=\"row\">";
    echo "<div class=\"col-sm-3\"><div class=\"well text-center\"><strong>API Locations</strong><br><span class=\"lead\">" . $locationCount . "</span></div></div>";
    echo "<div class=\"col-sm-3\"><div class=\"well text-center\"><strong>OneCloud Products</strong><br><span class=\"lead\">" . count($productSummaryRows) . "</span></div></div>";
    echo "<div class=\"col-sm-3\"><div class=\"well text-center\"><strong>Active Product Locations</strong><br><span class=\"lead\">" . $activeLocationTotal . "</span></div></div>";
    echo "<div class=\"col-sm-3\"><div class=\"well text-center\"><strong>Hidden / Legacy</strong><br><span class=\"lead\">" . $hiddenLocationTotal . "</span></div></div>";
    echo "</div>";
    if(!empty($productSummaryRows)) {
        echo "<h4>Location Availability by Product</h4>";
        echo "<table class=\"table table-striped table-bordered\"><thead><tr><th>Product</th><th>VM Plan</th><th>Location Group</th><th>Active</th><th>Hidden / Legacy</th><th>Total</th></tr></thead><tbody>";
        foreach ($productSummaryRows as $summaryRow) {
            $groupLabel = $summaryRow["group_id"] > 0 ? "<span class=\"label label-success\">Linked</span><br><small><code>" . htmlspecialchars($summaryRow["group_name"], ENT_QUOTES, "UTF-8") . "</code></small>" : "<span class=\"label label-warning\">Not Created</span>";
            echo "<tr>";
            echo "<td><strong>#" . (int) $summaryRow["product_id"] . "</strong> " . htmlspecialchars($summaryRow["product_name"], ENT_QUOTES, "UTF-8") . "</td>";
            echo "<td><code>" . htmlspecialchars($summaryRow["plan_id"], ENT_QUOTES, "UTF-8") . "</code></td>";
            echo "<td>" . $groupLabel . "</td>";
            echo "<td><span class=\"label label-success\">" . (int) $summaryRow["active"] . "</span></td>";
            echo "<td><span class=\"label label-default\">" . (int) $summaryRow["hidden"] . "</span></td>";
            echo "<td>" . (int) $summaryRow["total"] . "</td>";
            echo "</tr>";
        }
        echo "</tbody></table>";
    }
    if($warnings !== "") {
        $warningLines = preg_split("/\\r\\n|\\r|\\n/", $warnings);
        $warningCount = is_array($warningLines) ? count(array_filter($warningLines)) : 0;
        echo "<div class=\"alert alert-warning\"><strong>Sync Notes</strong><br>";
        echo "<details><summary>Show technical location notes" . ($warningCount ? " (" . (int) $warningCount . ")" : "") . "</summary>";
        echo "<pre style=\"white-space:pre-wrap;margin:8px 0 0;\">" . htmlspecialchars($warnings, ENT_QUOTES, "UTF-8") . "</pre>";
        echo "</details></div>";
    }
    echo "</div></div>";
}
function OneCloud_output($vars)
{
    require_once __DIR__ . '/lib/AdminPanel.php';
    WHMCS\Module\Addon\OneCloud\AdminPanel::render($vars);
}
