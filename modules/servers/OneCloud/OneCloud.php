<?php

if(!defined("WHMCS")) {
    exit("This file cannot be accessed directly");
}
require_once __DIR__ . DIRECTORY_SEPARATOR . "lib" . DIRECTORY_SEPARATOR . "OneCloud.php";
require_once __DIR__ . DIRECTORY_SEPARATOR . "lib" . DIRECTORY_SEPARATOR . "OneCloudAuto.php";
require_once __DIR__ . '/lib/Runtime.php';
require_once __DIR__ . '/lib/ReadCache.php';
require_once __DIR__ . '/lib/Catalog.php';
require_once __DIR__ . '/lib/SshKeys.php';
require_once __DIR__ . '/lib/Lifecycle.php';
require_once __DIR__ . '/lib/TrafficPolicy.php';
require_once __DIR__ . '/lib/ServicePanel.php';
require_once __DIR__ . '/lib/Ipv4Options.php';
require_once __DIR__ . '/lib/Network.php';

class OneCloudHelper
{
    public static function getLang()
    {
        $languageDir = dirname(__FILE__) . DIRECTORY_SEPARATOR . "lang" . DIRECTORY_SEPARATOR;
        $config = isset($GLOBALS["CONFIG"]) && is_array($GLOBALS["CONFIG"]) ? $GLOBALS["CONFIG"] : [];
        $language = isset($_SESSION["Language"]) ? $_SESSION["Language"] : (isset($config["Language"]) ? $config["Language"] : "english");
        $language = preg_replace("/[^a-zA-Z0-9_-]/", "", (string) $language);
        $languageFile = file_exists($languageDir . $language . ".php") ? $language : "english";
        $englishFile = $languageDir . "english.php";
        if(file_exists($englishFile)) {
            include $englishFile;
        }
        if($languageFile !== "english") {
            include $languageDir . $languageFile . ".php";
        }
        return isset($_LANG) ? $_LANG : [];
    }
}
function OneCloud_extractApiValue($value)
{
    return WHMCS\Module\Server\OneCloud\OneCloudSync::extractApiValue($value);
}
function OneCloud_isApiSuccess($response)
{
    return is_array($response) && ($response['result'] ?? '') === 'success' && empty($response['error'])
        && (!is_array($response['response'] ?? null) || (empty($response['response']['error'])
            && (!isset($response['response']['result']) || $response['response']['result'] === 'success')));
}
function OneCloud_apiMessage($response)
{
    if(!is_array($response)) {
        return "OneProvider API request failed.";
    }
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
    return "OneProvider API request failed.";
}
function OneCloud_scalarText($value, $default = "", $maxLength = 500)
{
    if(!is_scalar($value) || is_bool($value)) {
        return (string) $default;
    }

    $value = preg_replace("/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/", " ", trim((string) $value));
    return substr($value, 0, max(1, (int) $maxLength));
}
function OneCloud_booleanValue($value, $default = false)
{
    if(is_bool($value)) {
        return $value;
    }
    if(is_int($value) || is_float($value)) {
        return $value != 0;
    }
    if(is_string($value)) {
        $normalized = strtolower(trim($value));
        if(in_array($normalized, ["0", "false", "no", "off", "disabled", "unavailable", "inactive"], true)) {
            return false;
        }
        if(in_array($normalized, ["1", "true", "yes", "on", "enabled", "available", "active"], true)) {
            return true;
        }
    }

    return (bool) $default;
}
function OneCloud_apiIdentifier($value, $maxLength = 120)
{
    if (!is_string($value) && !is_int($value)) {
        return "";
    }
    $value = trim((string) $value);
    return $value !== "" && strlen($value) <= $maxLength && preg_match("/^[a-zA-Z0-9_.:-]+$/D", $value) ? $value : "";
}
function OneCloud_numericSeries($values, $limit = 180)
{
    if(!is_array($values)) {
        return [];
    }

    $series = [];
    foreach (array_slice(array_values($values), -max(1, (int) $limit)) as $value) {
        $series[] = is_numeric($value) && is_finite((float) $value) ? (float) $value : 0;
    }
    return $series;
}
function OneCloud_jsonForScript($value)
{
    $options = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    if(defined("JSON_INVALID_UTF8_SUBSTITUTE")) {
        $options |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $encoded = json_encode($value, $options);
    return $encoded !== false ? $encoded : "[]";
}
function OneCloud_extractCredentialValue($payload, array $keys, $maxLength = 1024)
{
    if(!is_array($payload)) {
        return "";
    }

    $containers = [];
    if(isset($payload["response"]["server_info"]) && is_array($payload["response"]["server_info"])) {
        $containers[] = $payload["response"]["server_info"];
    }
    if(isset($payload["server_info"]) && is_array($payload["server_info"])) {
        $containers[] = $payload["server_info"];
    }
    if(isset($payload["response"]) && is_array($payload["response"])) {
        $containers[] = $payload["response"];
    }
    $containers[] = $payload;

    foreach ($containers as $container) {
        foreach ($keys as $key) {
            if(!array_key_exists($key, $container)) {
                continue;
            }
            $value = is_string($container[$key]) ? $container[$key] : '';
            if(strlen($value) > $maxLength || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                continue;
            }
            $normalizedValue = strtolower(trim($value));
            $maskedValue = preg_match("/^\*{4,}$/", $value) === 1
                || in_array($normalizedValue, ["null", "n/a", "not available", "hidden", "redacted", "[redacted]"], true);
            if($value !== "" && !$maskedValue) {
                return $value;
            }
        }
    }

    return "";
}
function OneCloud_safeLogParams($params)
{
    $safe = [];
    foreach (['serviceid', 'pid', 'packageid'] as $key) {
        $value = $params[$key] ?? null;
        if (is_int($value) || (is_string($value) && preg_match('/^[0-9]{1,10}$/D', $value))) {
            $safe[$key] = (int) $value;
        }
    }
    return $safe;
}
function OneCloud_safeExceptionContext($exception)
{
    if(!is_object($exception)) {
        return "OneCloud exception context is unavailable.";
    }

    return get_class($exception) . " in " . basename((string) $exception->getFile()) . ":" . (int) $exception->getLine();
}
function OneCloud_jsonExit(array $payload)
{
    if(ob_get_length()) {
        ob_clean();
    }
    if(!headers_sent()) {
        header("Content-Type: application/json; charset=utf-8");
        header("Cache-Control: no-store, private");
        header("X-Content-Type-Options: nosniff");
    }
    $jsonOptions = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if(defined("JSON_INVALID_UTF8_SUBSTITUTE")) {
        $jsonOptions |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $encoded = json_encode($payload, $jsonOptions);
    if($encoded === false) {
        $fallback = ["status" => "error", "message" => "OneCloud could not encode the API response."];
        if(array_key_exists("data", $payload)) {
            $fallback += ["draw" => isset($payload["draw"]) ? (int) $payload["draw"] : 1, "recordsTotal" => 0, "recordsFiltered" => 0, "data" => []];
        }
        $encoded = json_encode($fallback);
    }
    echo $encoded;
    exit;
}
function OneCloud_dataTablesPayload(array $data = [], $error = "")
{
    $draw = isset($_REQUEST["draw"]) && is_scalar($_REQUEST["draw"]) ? (int) $_REQUEST["draw"] : 1;
    $payload = [
        "draw" => $draw,
        "recordsTotal" => count($data),
        "recordsFiltered" => count($data),
        "data" => $data,
    ];

    if($error !== "") {
        $payload["message"] = $error;
    }

    return $payload;
}
function OneCloud_unavailableActionResponse($action, $message)
{
    if(in_array($action, ["getIPs", "getInstancelogs"], true)) {
        OneCloud_jsonExit(['status' => 'error'] + OneCloud_dataTablesPayload([], $message));
    }

    if($action === "AjaxInstallStatus") {
        OneCloud_jsonExit(['status' => 'error', "installing" => "unknown", "progress" => null, "message" => $message]);
    }

    if($action === "AjaxServerStatus") {
        OneCloud_jsonExit(["srvstatus" => "unavailable", "status" => "error", "message" => $message, "progress" => ""]);
    }

    OneCloud_jsonExit(["status" => $message, "message" => $message]);
}
function OneCloud_adminSafePanel($title, $message, $vmId = "")
{
    $html = "<div class=\"infobox\">";
    $html .= "<strong>" . htmlspecialchars($title, ENT_QUOTES, "UTF-8") . "</strong><br>";
    $html .= nl2br(htmlspecialchars($message, ENT_QUOTES, "UTF-8"));
    if($vmId !== "") {
        $html .= "<br><br><strong>Current VM ID:</strong> <code>" . htmlspecialchars($vmId, ENT_QUOTES, "UTF-8") . "</code>";
    }
    $html .= "</div>";

    return ["OneCloud" => $html];
}
function OneCloud_clientUnavailableResponse($message)
{
    return [
        "tabOverviewReplacementTemplate" => "templates/unavailable.tpl",
        "templateVariables" => [
            "onecloud_unavailable_message" => $message,
        ],
    ];
}
function OneCloud_hasUsableVmInfo($response)
{
    $installing = is_array($response) && OneCloud_booleanValue($response['response']['is_installing'] ?? false, false);
    // During installation the API omits server_info/server_state entirely.
    if (OneCloud_isApiSuccess($response) && $installing && is_array($response['response'] ?? null)
        && (!isset($response['response']['server_info']) || is_array($response['response']['server_info']))
        && (!isset($response['response']['server_state']) || is_array($response['response']['server_state']))) { return true; }
    return OneCloud_isApiSuccess($response)
        && isset($response["response"])
        && is_array($response["response"])
        && isset($response["response"]["server_state"])
        && is_array($response["response"]["server_state"])
        && isset($response["response"]["server_info"])
        && is_array($response["response"]["server_info"])
        && (!empty($response['response']['server_info']) || $installing)
        && (OneCloud_scalarText($response['response']['server_state']['state'] ?? '') !== '' || $installing);
}
function OneCloud_isVmMissingResponse($response)
{
    if(!is_array($response) || OneCloud_isApiSuccess($response)) {
        return false;
    }

    // A missing API route or undocumented numeric code is not proof of VM deletion.
    return preg_match('/^(?:The )?(?:requested )?(?:VM|virtual server|virtual machine|instance)(?: was| is)? (?:not found|does not exist)\.?$/iD', trim(OneCloud_apiMessage($response))) === 1;
}
function OneCloud_normalizeLocationToken($value)
{
    $value = strtolower(OneCloud_scalarText($value, "", 255));
    $value = preg_replace("/\\([^)]*\\)/", " ", $value);
    $value = preg_replace("/[^a-z0-9]+/", " ", $value);
    return trim(preg_replace("/\\s+/", " ", $value));
}
function OneCloud_countryCodeMap()
{
    static $map = null;
    if($map !== null) {
        return $map;
    }

    $map = [
        "ae" => "ae", "uae" => "ae", "united arab emirates" => "ae", "dubai" => "ae",
        "ar" => "ar", "argentina" => "ar", "buenos aires" => "ar",
        "at" => "at", "austria" => "at", "vienna" => "at",
        "au" => "au", "australia" => "au", "sydney" => "au", "melbourne" => "au",
        "be" => "be", "belgium" => "be", "brussels" => "be",
        "bg" => "bg", "bulgaria" => "bg", "sofia" => "bg",
        "bo" => "bo", "bolivia" => "bo", "la paz" => "bo",
        "br" => "br", "brazil" => "br", "sao paulo" => "br",
        "ca" => "ca", "canada" => "ca", "vancouver" => "ca", "toronto" => "ca", "montreal" => "ca",
        "ch" => "ch", "switzerland" => "ch", "zurich" => "ch",
        "cl" => "cl", "chile" => "cl", "santiago" => "cl",
        "co" => "co", "colombia" => "co", "bogota" => "co",
        "cr" => "cr", "costa rica" => "cr", "san jose" => "cr",
        "cy" => "cy", "cyprus" => "cy", "nicosia" => "cy",
        "cz" => "cz", "czech republic" => "cz", "czechia" => "cz", "prague" => "cz",
        "de" => "de", "germany" => "de", "frankfurt" => "de", "dusseldorf" => "de", "duesseldorf" => "de",
        "dk" => "dk", "denmark" => "dk", "copenhagen" => "dk",
        "ec" => "ec", "ecuador" => "ec", "quito" => "ec",
        "es" => "es", "spain" => "es", "madrid" => "es",
        "fi" => "fi", "finland" => "fi", "helsinki" => "fi",
        "fr" => "fr", "france" => "fr", "paris" => "fr",
        "gb" => "gb", "uk" => "gb", "united kingdom" => "gb", "england" => "gb", "london" => "gb",
        "hk" => "hk", "hong kong" => "hk",
        "ie" => "ie", "ireland" => "ie", "dublin" => "ie",
        "il" => "il", "israel" => "il", "tel aviv" => "il",
        "in" => "in", "india" => "in", "mumbai" => "in",
        "it" => "it", "italy" => "it", "milan" => "it", "rome" => "it",
        "jp" => "jp", "japan" => "jp", "tokyo" => "jp", "osaka" => "jp",
        "kr" => "kr", "korea" => "kr", "south korea" => "kr", "seoul" => "kr",
        "ma" => "ma", "morocco" => "ma", "fez" => "ma", "fes" => "ma", "casablanca" => "ma",
        "mx" => "mx", "mexico" => "mx", "mexico city" => "mx",
        "my" => "my", "malaysia" => "my", "kuala lumpur" => "my",
        "ng" => "ng", "nigeria" => "ng", "lagos" => "ng",
        "nl" => "nl", "netherlands" => "nl", "amsterdam" => "nl",
        "no" => "no", "norway" => "no", "oslo" => "no",
        "nz" => "nz", "new zealand" => "nz", "auckland" => "nz",
        "pe" => "pe", "peru" => "pe", "lima" => "pe",
        "pk" => "pk", "pakistan" => "pk", "islamabad" => "pk",
        "pl" => "pl", "poland" => "pl", "warsaw" => "pl",
        "pr" => "pr", "puerto rico" => "pr", "san juan" => "pr",
        "pt" => "pt", "portugal" => "pt", "lisbon" => "pt",
        "ro" => "ro", "romania" => "ro", "bucharest" => "ro",
        "ru" => "ru", "russia" => "ru", "russian federation" => "ru", "moscow" => "ru",
        "se" => "se", "sweden" => "se", "stockholm" => "se",
        "sg" => "sg", "singapore" => "sg",
        "th" => "th", "thailand" => "th", "bangkok" => "th",
        "tr" => "tr", "turkey" => "tr", "turkiye" => "tr", "istanbul" => "tr",
        "tw" => "tw", "taiwan" => "tw", "taipei" => "tw",
        "us" => "us", "usa" => "us", "united states" => "us", "united states of america" => "us", "kansas city" => "us", "los angeles" => "us", "new york" => "us", "chicago" => "us", "miami" => "us",
        "za" => "za", "south africa" => "za", "johannesburg" => "za",
    ];
    return $map;
}
function OneCloud_countryCodeFromServerInfo(array $serverInfo)
{
    foreach (["country", "city", "location"] as $field) {
        $fieldValue = isset($serverInfo[$field]) ? OneCloud_scalarText($serverInfo[$field], "", 255) : "";
        if($fieldValue !== "" && preg_match("/\\(([a-z]{2})\\)/i", $fieldValue, $matches)) {
            return strtolower($matches[1]);
        }
    }

    foreach (["country", "city", "location"] as $field) {
        $raw = isset($serverInfo[$field]) ? OneCloud_scalarText($serverInfo[$field], "", 255) : "";
        if($raw === "") {
            continue;
        }
        if(preg_match("/^[a-z]{2}$/i", $raw)) {
            return strtolower($raw);
        }
    }

    $map = OneCloud_countryCodeMap();
    foreach (["country", "city", "location"] as $field) {
        $fieldValue = isset($serverInfo[$field]) ? OneCloud_scalarText($serverInfo[$field], "", 255) : "";
        if($fieldValue === "") {
            continue;
        }
        $token = OneCloud_normalizeLocationToken($fieldValue);
        if(isset($map[$token])) {
            return $map[$token];
        }
        foreach ($map as $needle => $code) {
            if($needle !== "" && preg_match("/(^|\\s)" . preg_quote($needle, "/") . "(\\s|$)/", $token)) {
                return $code;
            }
        }
    }

    return "";
}
function OneCloud_countryFlagUrl($countryCode, $assetPrefix = "")
{
    $countryCode = strtolower(trim((string) $countryCode));
    if(preg_match("/^[a-z]{2}$/", $countryCode) && is_file(__DIR__ . '/assets/img/flags/' . $countryCode . '.svg')) {
        return $assetPrefix . 'modules/servers/OneCloud/assets/img/flags/' . $countryCode . '.svg';
    }

    return $assetPrefix . "modules/servers/OneCloud/assets/img/flags/unknown.svg";
}
function OneCloud_serverLocationLabel(array $serverInfo)
{
    $city = isset($serverInfo["city"]) ? OneCloud_scalarText($serverInfo["city"], "", 160) : "";
    $country = isset($serverInfo["country"]) ? OneCloud_scalarText($serverInfo["country"], "", 160) : "";
    if($city !== "" && $country !== "") {
        return $city . " (" . $country . ")";
    }
    if($city !== "") {
        return $city;
    }

    return $country;
}
function OneCloud_safeAssetName($value, $fallback = "other")
{
    $value = preg_replace("/[^a-zA-Z0-9_-]/", "", (string) $value);
    return $value !== "" ? $value : $fallback;
}
function OneCloud_serverIdentityPayload($OneCloud, array $serverInfo, $assetPrefix = "")
{
    $template = isset($serverInfo["template"]) ? OneCloud_scalarText($serverInfo["template"], "", 255) : "";
    $templateImg = method_exists($OneCloud, "onecloud_OS_Match") ? $OneCloud->onecloud_OS_Match($template) : "other";
    $templateImg = OneCloud_safeAssetName($templateImg);
    if (!is_file(__DIR__ . '/assets/img/' . $templateImg . '.svg')) {
        $templateImg = 'other';
    }
    $osSrc = $assetPrefix . "modules/servers/OneCloud/assets/img/" . $templateImg . ".svg";
    $countryCode = OneCloud_countryCodeFromServerInfo($serverInfo);
    $flagUrl = OneCloud_countryFlagUrl($countryCode, $assetPrefix);

    return [
        "template_img_name" => $templateImg,
        "os_image_url" => $osSrc,
        "os_image_html" => "<img loading=\"lazy\" decoding=\"async\" class=\"onecloud-img-thumbnail\" src=\"" . htmlspecialchars($osSrc, ENT_QUOTES, "UTF-8") . "\" alt=\"" . htmlspecialchars($templateImg, ENT_QUOTES, "UTF-8") . "\">",
        "country_code" => $countryCode,
        "country_flag_url" => $flagUrl,
        "location_label" => OneCloud_serverLocationLabel($serverInfo),
    ];
}
function OneCloud_normalizeVmInformation($response)
{
    $response = is_array($response) ? $response : [];
    $vmResponse = isset($response["response"]) && is_array($response["response"]) ? $response["response"] : [];
    $serverInfoDefaults = [
        "template" => "",
        "hostname" => "",
        "city" => "",
        "country" => "",
        "location" => "",
        "username" => "",
        "cpus" => "",
        "space_gb" => "",
        "ram_mb" => "",
        "ipaddress" => "",
        "rootpassword" => "",
        "bandwidth_gb" => 0,
    ];
    $serverInfoPayload = isset($vmResponse["server_info"]) && is_array($vmResponse["server_info"]) ? $vmResponse["server_info"] : [];
    $serverInfoPayload["rootpassword"] = OneCloud_extractCredentialValue($response, ["rootpassword", "root_password", "rootPassword", "password"]);
    $serverInfoPayload["username"] = OneCloud_extractCredentialValue($response, ["username", "user", "login_user", "loginUser"], 128);
    $serverInfo = array_merge($serverInfoDefaults, array_intersect_key($serverInfoPayload, $serverInfoDefaults));
    if (array_key_exists('id', $serverInfoPayload)) { $serverInfo['id'] = OneCloud_apiIdentifier($serverInfoPayload['id']); }
    foreach (["template", "hostname", "city", "country", "location", "username", "cpus", "space_gb", "ram_mb", "ipaddress", "bandwidth_gb"] as $serverInfoKey) {
        if(array_key_exists($serverInfoKey, $serverInfo)) {
            $serverInfo[$serverInfoKey] = OneCloud_scalarText($serverInfo[$serverInfoKey], "", 500);
        }
    }
    $serverInfo["rootpassword"] = OneCloud_extractCredentialValue($serverInfo, ['rootpassword']);
    $serverInfo["country_code"] = OneCloud_countryCodeFromServerInfo($serverInfo);
    $serverInfo["location_label"] = OneCloud_serverLocationLabel($serverInfo);
    $serverStateDefaults = [
        "state" => "unknown",
        "pae" => "",
        "bootorder" => "",
        "iso" => "",
        "band_suspend" => "",
        "bandwidth_used_percentage" => '',
        "bandwidth_used_gb" => "",
        "mainipaddress" => "",
    ];
    $serverStatePayload = isset($vmResponse["server_state"]) && is_array($vmResponse["server_state"]) ? $vmResponse["server_state"] : [];
    $serverState = array_merge($serverStateDefaults, array_intersect_key($serverStatePayload, $serverStateDefaults));
    foreach (["state", "pae", "bootorder", "iso", "band_suspend", "bandwidth_used_percentage", "bandwidth_used_gb", "mainipaddress"] as $serverStateKey) {
        if(array_key_exists($serverStateKey, $serverState)) {
            $value = $serverState[$serverStateKey];
            $serverState[$serverStateKey] = in_array($serverStateKey, ['pae', 'band_suspend'], true) && is_bool($value)
                ? ($value ? '1' : '0') : OneCloud_scalarText($value, "", 500);
        }
    }
    if($serverInfo["ipaddress"] === "" && $serverState["mainipaddress"] !== "") {
        $serverInfo["ipaddress"] = $serverState["mainipaddress"];
    }
    $addonsPayload = isset($vmResponse["addons"]) && is_array($vmResponse["addons"]) ? $vmResponse["addons"] : [];
    $addons = [
        "active" => isset($addonsPayload["active"]) && is_array($addonsPayload["active"]) ? array_slice($addonsPayload["active"], 0, 200) : [],
        "available" => isset($addonsPayload["available"]) && is_array($addonsPayload["available"]) ? array_slice($addonsPayload["available"], 0, 200) : [],
    ];
    $serverBandwidthDefaults = [
        "usage" => [],
        "in" => [],
        "out" => [],
        "limit" => null,
        "total_in" => null,
        "total_out" => null,
        "used" => null,
        "free" => null,
    ];
    $serverBandwidthPayload = isset($vmResponse["server_bandwidth"]) && is_array($vmResponse["server_bandwidth"]) ? $vmResponse["server_bandwidth"] : [];
    $serverBandwidth = array_merge($serverBandwidthDefaults, array_intersect_key($serverBandwidthPayload, $serverBandwidthDefaults));
    foreach (["usage", "in", "out"] as $bandwidthSeriesKey) {
        if(!isset($serverBandwidth[$bandwidthSeriesKey]) || !is_array($serverBandwidth[$bandwidthSeriesKey])) {
            $serverBandwidth[$bandwidthSeriesKey] = [];
        } else {
            $serverBandwidth[$bandwidthSeriesKey] = array_slice($serverBandwidth[$bandwidthSeriesKey], -180, null, true);
        }
    }
    foreach (["limit", "total_in", "total_out", "used", "free"] as $bandwidthValueKey) {
        $serverBandwidth[$bandwidthValueKey] = OneCloud_scalarText($serverBandwidth[$bandwidthValueKey], "", 80);
    }
    $flag = $vmResponse['is_installing'] ?? null;
    // Full VM replies use server_install; progress-only replies use is_installing.
    if (!array_key_exists('is_installing', $vmResponse) && is_bool($vmResponse['server_install'] ?? null)) { $flag = $vmResponse['server_install']; }
    $installationKnown = is_bool($flag) || in_array($flag, [0, 1, '0', '1', 'true', 'false', 'yes', 'no', 'on', 'off'], true);
    $installing = OneCloud_booleanValue($flag, false);
    if (is_bool($vmResponse['server_install'] ?? null) && array_key_exists('is_installing', $vmResponse)
        && (!$installationKnown || $installing !== $vmResponse['server_install'])) {
        $installationKnown = false;
        $installing = $installing || $vmResponse['server_install'];
    }
    if (!array_key_exists('_onecloud_installation_known', $response)) { $response['_onecloud_installation_known'] = $installationKnown; }
    $response["response"] = [
        "server_info" => $serverInfo,
        "server_state" => $serverState,
        "server_bandwidth" => $serverBandwidth,
        "addons" => $addons,
        "iso_images" => isset($vmResponse["iso_images"]) && is_array($vmResponse["iso_images"]) ? array_slice($vmResponse["iso_images"], 0, 500) : [],
        "ips" => isset($vmResponse["ips"]) && is_array($vmResponse["ips"]) ? array_slice($vmResponse["ips"], 0, 200) : [],
        "log" => isset($vmResponse["log"]) && is_array($vmResponse["log"]) ? array_slice($vmResponse["log"], -100) : [],
        "progress" => isset($vmResponse["progress"]) && is_numeric($vmResponse["progress"]) && is_finite((float) $vmResponse['progress']) && $vmResponse['progress'] >= 0 && $vmResponse['progress'] <= 100 ? (float) $vmResponse['progress'] : null,
        "is_installing" => $installing,
    ];
    if(isset($vmResponse["message"])) {
        $response["response"]["message"] = OneCloud_scalarText($vmResponse["message"], "", 500);
    }

    return $response;
}
function OneCloud_allowSlowApi()
{
    if(function_exists("set_time_limit")) {
        @set_time_limit(90);
    }
}
function OneCloud_cacheSettingName($prefix, $serviceId = 0, $suffix = "")
{
    $name = (string) $prefix . "_" . (int) $serviceId;
    if($suffix !== "") {
        $name .= "_" . md5((string) $suffix);
    }

    return substr($name, 0, 190);
}
function OneCloud_readCachePayload($setting, $allowStale = true)
{
    try {
        $encoded = (string) WHMCS\Database\Capsule::table("tblconfiguration")->where("setting", $setting)->value("value");
        if($encoded === "") {
            return null;
        }

        $payload = json_decode($encoded, true);
        if(!is_array($payload) || !array_key_exists("data", $payload)) {
            return null;
        }

        $now = time();
        $expiresAt = isset($payload["expires_at"]) ? (int) $payload["expires_at"] : 0;
        $staleUntil = isset($payload["stale_until"]) ? (int) $payload["stale_until"] : 0;
        if($expiresAt >= $now) {
            $payload["cache_status"] = "fresh";
            return $payload;
        }

        if($allowStale && $staleUntil >= $now) {
            $payload["cache_status"] = "stale";
            return $payload;
        }
    } catch (Exception $e) {
        logActivity("OneCloud cache read warning: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
    } catch (\Throwable $e) {
        logActivity("OneCloud cache read warning: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
    }

    return null;
}
function OneCloud_writeCachePayload($setting, $data, $ttl = 45, $staleTtl = 1800)
{
    $jsonOptions = defined("JSON_INVALID_UTF8_SUBSTITUTE") ? JSON_INVALID_UTF8_SUBSTITUTE : 0;
    $encoded = json_encode([
        "expires_at" => time() + (int) $ttl,
        "stale_until" => time() + (int) $staleTtl,
        "data" => $data,
    ], $jsonOptions);
    if($encoded === false || $encoded === "" || strlen($encoded) > 60000) {
        return;
    }

    try {
        $updated = WHMCS\Database\Capsule::table("tblconfiguration")
            ->where("setting", $setting)
            ->update(["value" => $encoded]);
        if((int) $updated === 0) {
            try {
                WHMCS\Database\Capsule::table("tblconfiguration")->insert(["setting" => $setting, "value" => $encoded]);
            } catch (\Throwable $e) {
                WHMCS\Database\Capsule::table("tblconfiguration")
                    ->where("setting", $setting)
                    ->update(["value" => $encoded]);
            }
        }
    } catch (Exception $e) {
        logActivity("OneCloud cache write warning: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
    } catch (\Throwable $e) {
        logActivity("OneCloud cache write warning: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
    }
}
function OneCloud_invalidateVmInformationCache(array $params, $vmId)
{
    $serviceId = isset($params["serviceid"]) ? (int) $params["serviceid"] : 0;
    $vmId = OneCloud_apiIdentifier($vmId);
    if($serviceId <= 0 || $vmId === "") {
        return;
    }

    try {
        WHMCS\Database\Capsule::table("tblconfiguration")->updateOrInsert(
            ['setting' => OneCloud_cacheSettingName("OneCloudVmInfoCache", $serviceId, WHMCS\Module\Server\OneCloud\Accounts::serviceAccount($params) . ':' . $vmId)],
            ['value' => json_encode(['invalidated' => bin2hex(random_bytes(12))])]
        );
    } catch (\Throwable $e) {
        logActivity("OneCloud VM cache invalidation warning for service " . $serviceId . ": " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
    }
}
function OneCloud_prepareVmInfoForCache(array $response)
{
    if(isset($response["response"]["server_info"]) && is_array($response["response"]["server_info"])) {
        $response["response"]["server_info"]["rootpassword"] = "";
    }

    if(isset($response["response"]["log"]) && is_array($response["response"]["log"])) {
        $response["response"]["log"] = array_slice($response["response"]["log"], -100);
    }

    if(isset($response["response"]["server_bandwidth"]) && is_array($response["response"]["server_bandwidth"])) {
        foreach (["usage", "in", "out"] as $series) {
            if(isset($response["response"]["server_bandwidth"][$series]) && is_array($response["response"]["server_bandwidth"][$series])) {
                $response["response"]["server_bandwidth"][$series] = array_slice($response["response"]["server_bandwidth"][$series], -180, null, true);
            }
        }
    }

    return WHMCS\Module\Server\OneCloud\Runtime::publicPayload($response);
}
function OneCloud_localVmInformationFallback(array $params, $vmId, $message = "")
{
    $serverInfo = [
        "template" => "",
        "hostname" => isset($params["domain"]) ? (string) $params["domain"] : "",
        "city" => "",
        "country" => "",
        "username" => OneCloud_serviceUsername($params),
        "cpus" => "",
        "space_gb" => "",
        "ram_mb" => "",
        "ipaddress" => isset($params["dedicatedip"]) ? (string) $params["dedicatedip"] : "",
        "rootpassword" => "",
        "bandwidth_gb" => '',
    ];

    $response = OneCloud_normalizeVmInformation([
        "result" => "success",
        "response" => [
            "server_info" => $serverInfo,
            "server_state" => [
                "state" => "unknown",
                "mainipaddress" => $serverInfo["ipaddress"],
            ],
            "server_bandwidth" => [],
            "addons" => ["active" => [], "available" => []],
            "iso_images" => [],
            "ips" => [],
            "log" => [],
            "progress" => "",
            "is_installing" => false,
        ],
    ]);
    $response["_onecloud_cache_status"] = "local";
    $response["_onecloud_cache_message"] = $message !== "" ? $message : "OneProvider information is not cached yet.";
    return $response;
}
function OneCloud_getVmInformationResilient($OneCloud, array $params, $vmId, $preferFreshCache = true, $fetchOnCacheMiss = false)
{
    $serviceId = isset($params["serviceid"]) ? (int) $params["serviceid"] : 0;
    $cacheKey = OneCloud_cacheSettingName("OneCloudVmInfoCache", $serviceId, WHMCS\Module\Server\OneCloud\Accounts::serviceAccount($params) . ':' . $vmId);
    $scope = $OneCloud->cacheScope();
    $valid = function ($response) use ($scope) {
        return ($response['_onecloud_scope'] ?? '') === $scope
            && (OneCloud_hasUsableVmInfo($response) || OneCloud_isVmMissingResponse($response));
    };
    $cached = WHMCS\Module\Server\OneCloud\ReadCache::get($cacheKey, function () use ($OneCloud, $params, $vmId, $serviceId, $scope) {
        return WHMCS\Module\Server\OneCloud\Runtime::locked('service.' . $serviceId, function () use ($OneCloud, $params, $vmId, $serviceId, $scope) {
            $operation = WHMCS\Module\Server\OneCloud\Runtime::read('operation.' . $serviceId);
            $recoveryContext = \WhmcsProviderWaitRecoveryV1::eligible($operation)
                ? \WhmcsProviderWaitRecoveryV1::context('OneCloud', $serviceId) : null;
            $response = $OneCloud->GetVMInformation($vmId);
            if (OneCloud_isVmMissingResponse($response)) {
                return ['result' => 'error', 'error' => ['code' => '801', 'message' => 'VM not found.'], '_onecloud_scope' => $scope];
            }
            if (!OneCloud_hasUsableVmInfo($response)) {
                \WhmcsProviderWaitRecoveryV1::reset('OneCloud', $serviceId);
                return $response;
            }
            if (isset($response['response']['server_info']['id']) && (string) $response['response']['server_info']['id'] !== (string) $vmId) {
                return ['result' => 'error', 'error' => ['message' => 'The provider returned a different VM.']];
            }
            $response = OneCloud_normalizeVmInformation($response);
            $response['_onecloud_scope'] = $scope;
            try {
                WHMCS\Module\Server\OneCloud\OperationRecovery::observe($OneCloud, $params, $vmId,
                    array_merge($response, ['_onecloud_cache_status' => 'live']), $operation, $recoveryContext);
            } catch (\Throwable $e) {
                WHMCS\Module\Server\OneCloud\Runtime::audit($serviceId, 'RebuildReconciliation', 'preserved');
            }
            try {
                WHMCS\Module\Server\OneCloud\Lifecycle::reconcilePower($OneCloud, $params, $vmId, $operation,
                    array_merge($response, ['_onecloud_cache_status' => 'live']));
            } catch (\Throwable $e) {
                WHMCS\Module\Server\OneCloud\Runtime::audit($serviceId, 'PowerReconciliation', 'preserved');
            }
            try {
                if ($serviceId > 0 && OneCloud_serviceVmId($params) === (string) $vmId) {
                    WHMCS\Module\Server\OneCloud\Network::sync($serviceId, $response['response']);
                }
            } catch (\Throwable $e) { WHMCS\Module\Server\OneCloud\Runtime::audit($serviceId, 'NetworkPersistence', 'warning'); }
            try {
                $info = $response['response']['server_info'];
                $credential = WHMCS\Module\Server\OneCloud\Runtime::read('credential.' . $serviceId);
                $username = OneCloud_serviceUsername(!empty($credential['pending']) ? array_diff_key($params, ['username' => true]) : $params, $info);
                $fields = [];
                if ($username !== '' && $username !== ($params['username'] ?? '')) {
                    $fields['serviceusername'] = $username;
                }
                if ($info['rootpassword'] !== '' && (OneCloud_extractCredentialValue($params, ['password']) === '' || !empty($credential['pending']))
                    && WHMCS\Module\Server\OneCloud\Runtime::credentialsReady(WHMCS\Module\Server\OneCloud\Runtime::read('operation.' . $serviceId), $response, $credential)) {
                    $fields['servicepassword'] = $info['rootpassword'];
                }
                if ($fields && $serviceId > 0) {
                    $saved = OneCloud_updateClientProductFields($serviceId, $fields);
                    if ($saved['success'] && isset($fields['servicepassword'])) {
                        WHMCS\Module\Server\OneCloud\Runtime::write('credential.' . $serviceId, ['pending' => false, 'at' => time()]);
                    }
                }
            } catch (\Throwable $e) {
                WHMCS\Module\Server\OneCloud\Runtime::audit($serviceId, 'CredentialPersistence', 'warning');
            }
            return OneCloud_prepareVmInfoForCache($response);
        });
    }, $valid, function ($response) use ($serviceId) {
        $operation = WHMCS\Module\Server\OneCloud\Runtime::read('operation.' . $serviceId);
        $rebuildPending = ($operation['action'] ?? '') === 'Rebuild' && in_array($operation['stage'] ?? '', ['accepted', 'installing'], true);
        return !empty($response['response']['is_installing']) || $rebuildPending ? 15 : 75;
    }, 1800, $preferFreshCache && !$fetchOnCacheMiss, !$preferFreshCache);
    $response = OneCloud_prepareVmInfoForCache(OneCloud_normalizeVmInformation($cached['data']));
    $response['_onecloud_cache_status'] = OneCloud_isVmMissingResponse($response) ? 'missing' : $cached['cache'];
    $response['_onecloud_observed_at'] = $cached['observed_at'];
    $response['_onecloud_retry_after'] = $cached['retry_after'];
    if (in_array($cached['cache'], ['local', 'stale'], true)) {
        $response['_onecloud_cache_message'] = 'Provider information is temporarily unavailable.';
    }
    unset($response['_onecloud_scope']);
    return $response;
}
function OneCloud_getTemplatesResilient($OneCloud, $cacheOnly = false)
{
    return WHMCS\Module\Server\OneCloud\Catalog::get($OneCloud, 'templates', $cacheOnly);
}
function OneCloud_getSizesResilient($OneCloud, $allowApi = true)
{
    return WHMCS\Module\Server\OneCloud\Catalog::get($OneCloud, 'sizes', !$allowApi);
}
function OneCloud_getProjectsResilient($OneCloud, $allowApi = true)
{
    return WHMCS\Module\Server\OneCloud\Catalog::get($OneCloud, 'projects', !$allowApi);
}
function OneCloud_actionNeedsVmInfo($action)
{
    return in_array($action, ["AjaxServerStatus", "AjaxInstallStatus", "getInstancelogs", "getIPs"], true);
}
function OneCloud_isReadOnlyClientAction($action)
{
    return in_array($action, ["PanelStatus", "RetryOperation", "Traffic", "RevealPassword", "RdnsGet", "getTemplates", "AjaxServerStatus", "AjaxInstallStatus", "getInstancelogs", "getIPs", "SshList"], true);
}
function OneCloud_serviceVmId($params)
{
    $serviceId = isset($params["serviceid"]) ? (int) $params["serviceid"] : 0;
    if($serviceId > 0) {
        return OneCloud_apiIdentifier(WHMCS\Module\Server\OneCloud\OneCloudSync::getServiceField($serviceId, WHMCS\Module\Server\OneCloud\OneCloudSync::VM_ID_FIELD));
    }

    return "";
}
function OneCloud_serviceUsername(array $params, array $serverInfo = [])
{
    $username = isset($serverInfo["username"]) ? OneCloud_scalarText($serverInfo["username"], "", 128) : "";
    if($username === "" && isset($params["username"])) {
        $username = OneCloud_scalarText($params["username"], "", 128);
    }
    if($username !== "") {
        return $username;
    }

    $template = isset($serverInfo["template"]) ? OneCloud_scalarText($serverInfo["template"], "", 255) : "";
    if($template === "" && isset($params["configoptions"]) && is_array($params["configoptions"]) && isset($params["configoptions"]["vmOSimage"])) {
        $template = OneCloud_scalarText($params["configoptions"]["vmOSimage"], "", 255);
    }
    if($template === "" && isset($params["customfields"]) && is_array($params["customfields"]) && isset($params["customfields"]["os"])) {
        $template = OneCloud_scalarText($params["customfields"]["os"], "", 255);
    }
    return preg_match("/windows/i", $template) ? "Administrator" : "root";
}
function OneCloud_updateClientProductFields($serviceId, array $fields)
{
    $serviceId = (int) $serviceId;
    if($serviceId <= 0) {
        return ["success" => false, "message" => "Invalid WHMCS service id."];
    }
    if(!function_exists("localAPI")) {
        return ["success" => false, "message" => "WHMCS Local API is unavailable."];
    }

    $allowed = ["serviceusername", "servicepassword", "dedicatedip", "domain"];
    $postData = ["serviceid" => $serviceId];
    foreach ($allowed as $field) {
        if(array_key_exists($field, $fields) && $fields[$field] !== null) {
            $postData[$field] = (string) $fields[$field];
        }
    }
    if(count($postData) === 1) {
        return ["success" => true, "message" => "Nothing to update."];
    }

    try {
        $response = localAPI("UpdateClientProduct", $postData);
    } catch (\Throwable $e) {
        return ["success" => false, "message" => "WHMCS could not store the service credentials."];
    }
    if(is_array($response) && isset($response["result"]) && strtolower((string) $response["result"]) === "success") {
        return ["success" => true, "message" => "Service credentials updated."];
    }

    $message = is_array($response) && isset($response["message"])
        ? OneCloud_scalarText($response["message"], "WHMCS rejected the credential update.", 300)
        : "WHMCS rejected the credential update.";
    return ["success" => false, "message" => $message];
}
function OneCloud_changeVmPasswordTo($OneCloud, array $params, $vmId, $logAction, $password, $persistInWhmcs = true)
{
    $serviceId = isset($params["serviceid"]) ? (int) $params["serviceid"] : 0;
    if(!is_scalar($password)) {
        return ["status" => "error", "message" => "A valid server password is required."];
    }
    $password = (string) $password;
    if($password === "" || strlen($password) > 1024 || preg_match("/[\x00-\x1F\x7F]/", $password)) {
        return ["status" => "error", "message" => "The server password is empty or contains unsupported characters."];
    }

    return WHMCS\Module\Server\OneCloud\Runtime::mutation($serviceId, 'ChangePassword', [], function () use ($OneCloud, $vmId, $password) {
        return $OneCloud->ChangePassVM($vmId, $password);
    }, function ($apiResponse, $operation) use ($OneCloud, $params, $vmId, $logAction, $password, $persistInWhmcs) {
        return OneCloud_completeVmPasswordChange($OneCloud, $params, $vmId, $logAction, $password, $persistInWhmcs, $apiResponse, $operation);
    });
}
function OneCloud_completeVmPasswordChange($OneCloud, array $params, $vmId, $logAction, $password, $persistInWhmcs, array $apiResponse, array $operation)
{
    $serviceId = (int) $params['serviceid'];
    $OneCloud->OneCloud_Log($logAction, $params, ["vm_id" => $vmId, "password" => "***"], $apiResponse);
    if(!OneCloud_isApiSuccess($apiResponse)) {
        $httpCode = isset($apiResponse["error"]["http_code"]) ? (int) $apiResponse["error"]["http_code"] : 0;
        $transportUncertain = $httpCode === 0 || preg_match("/connection|stream|transport|unreachable|timed out|empty response/i", OneCloud_apiMessage($apiResponse));
        if($transportUncertain) {
            try {
                if(method_exists($OneCloud, "setRequestTimeouts")) {
                    $OneCloud->setRequestTimeouts(4, 10, 0);
                }
                $verification = $OneCloud->GetVMInformation($vmId);
                $verifiedPassword = OneCloud_extractCredentialValue($verification, ["rootpassword", "root_password", "rootPassword", "password"]);
                $OneCloud->OneCloud_Log($logAction . " Verification", $params, ["vm_id" => $vmId, "password" => "***"], $verification);
                if(OneCloud_isApiSuccess($verification) && $verifiedPassword !== "" && hash_equals($password, $verifiedPassword)
                    && WHMCS\Module\Server\OneCloud\Runtime::read('operation.' . $serviceId) === $operation) {
                    $apiResponse = ["result" => "success", "response" => ["message" => "Password change verified after an interrupted API response."]];
                    $operation['state'] = 'success';
                    WHMCS\Module\Server\OneCloud\Runtime::write('operation.' . $serviceId, $operation);
                }
            } catch (\Throwable $e) {
                // The original controlled transport error remains the actionable result.
            }
        }
        if(!OneCloud_isApiSuccess($apiResponse)) {
            return ["status" => "error", "message" => OneCloud_apiMessage($apiResponse)];
        }
    }

    if (WHMCS\Module\Server\OneCloud\Runtime::read('operation.' . $serviceId) !== $operation) {
        throw new \RuntimeException('The operation changed during credential verification. Existing credentials were preserved.');
    }
    $username = OneCloud_serviceUsername($params);
    WHMCS\Module\Server\OneCloud\Runtime::write('credential.' . $serviceId, ['pending' => $persistInWhmcs, 'at' => time()]);
    OneCloud_invalidateVmInformationCache($params, $vmId);
    if(!$persistInWhmcs) {
        return [
            "status" => "success",
            "message" => "رمز عبور سرور با موفقیت در OneProvider تغییر کرد.",
            "username" => $username,
            "password" => $password,
        ];
    }

    $stored = OneCloud_updateClientProductFields($serviceId, [
        "serviceusername" => $username,
        "servicepassword" => $password,
    ]);
    if ($stored['success']) {
        WHMCS\Module\Server\OneCloud\Runtime::write('credential.' . $serviceId, ['pending' => false, 'at' => time()]);
    }
    if(!$stored["success"]) {
        OneCloud_appendServiceNote($serviceId, "OneCloud warning: the VM password changed remotely, but WHMCS could not persist the new credential. Reset it again after resolving the Local API error.");
        return [
            "status" => "warning",
            "message" => "رمز سرور در OneProvider تغییر کرد، اما ذخیره آن در WHMCS ناموفق بود. همین حالا رمز نمایش‌داده‌شده را نگه دارید و با پشتیبانی تماس بگیرید.",
            "username" => $username,
            "password" => $password,
        ];
    }

    return [
        "status" => "success",
        "message" => "رمز عبور سرور با موفقیت تغییر و در WHMCS ذخیره شد.",
        "username" => $username,
        "password" => $password,
    ];
}
function OneCloud_resetVmPassword($OneCloud, array $params, $vmId, $logAction)
{
    $password = $OneCloud->randomPassword(18, 1, "lower_case,upper_case,numbers");
    return OneCloud_changeVmPasswordTo($OneCloud, $params, $vmId, $logAction, $password, true);
}
function OneCloud_productAutoBandwidthEnabled($params)
{
    $defaults = WHMCS\Module\Server\OneCloud\Runtime::read('product.defaults');
    if (array_key_exists('bandwidth_suspend', $defaults)) {
        return $defaults['bandwidth_suspend'] === true;
    }
    if(!array_key_exists("configoption3", $params) || $params["configoption3"] === "") {
        return true;
    }

    return in_array(strtolower((string) $params["configoption3"]), ["on", "yes", "1", "true"], true);
}
function OneCloud_appendServiceNote($serviceId, $note)
{
    try {
        $existing = (string) WHMCS\Database\Capsule::table("tblhosting")->where("id", (int) $serviceId)->value("notes");
        $stamp = date("Y-m-d H:i:s");
        $newNote = trim($existing . "\n[" . $stamp . "] " . $note);
        WHMCS\Database\Capsule::table("tblhosting")->where("id", (int) $serviceId)->update(["notes" => $newNote]);
    } catch (Exception $e) {
        logActivity("OneCloud service note warning: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
    }
}
function OneCloud_acquireProvisionLock($serviceId)
{
    $serviceId = (int) $serviceId;
    if($serviceId <= 0) {
        return "";
    }

    $lockName = "onecloud_" . substr(md5(__DIR__), 0, 12) . "_provision_" . $serviceId;
    try {
        $row = WHMCS\Database\Capsule::connection()->selectOne("SELECT GET_LOCK(?, 0) AS acquired", [$lockName]);
        $acquired = is_object($row) && isset($row->acquired) ? $row->acquired : (is_array($row) && isset($row["acquired"]) ? $row["acquired"] : 0);
        return (int) $acquired === 1 ? $lockName : "";
    } catch (\Throwable $e) {
        logActivity("OneCloud provisioning lock warning: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
        return "";
    }
}
function OneCloud_releaseProvisionLock($lockName)
{
    $lockName = OneCloud_scalarText($lockName, "", 64);
    if($lockName === "") {
        return;
    }

    try {
        WHMCS\Database\Capsule::connection()->selectOne("SELECT RELEASE_LOCK(?) AS released", [$lockName]);
    } catch (\Throwable $e) {
        logActivity("OneCloud provisioning lock release warning: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
    }
}
function OneCloud_acquireServiceActionLock($serviceId, $action)
{
    $serviceId = (int) $serviceId;
    $action = preg_replace("/[^a-z0-9_]/", "", strtolower((string) $action));
    if($serviceId <= 0 || $action === "") {
        return "";
    }

    $lockName = "onecloud_" . substr(md5(__DIR__), 0, 12) . "_" . substr($action, 0, 18) . "_" . $serviceId;
    try {
        $row = WHMCS\Database\Capsule::connection()->selectOne("SELECT GET_LOCK(?, 0) AS acquired", [$lockName]);
        $acquired = is_object($row) && isset($row->acquired) ? $row->acquired : (is_array($row) && isset($row["acquired"]) ? $row["acquired"] : 0);
        return (int) $acquired === 1 ? $lockName : "";
    } catch (\Throwable $e) {
        logActivity("OneCloud service action lock warning: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e));
        return "";
    }
}
function OneCloud_normalizeHostname($hostname)
{
    return strtolower(rtrim(OneCloud_scalarText($hostname, "", 253), "."));
}
function OneCloud_isValidHostname($hostname)
{
    $hostname = OneCloud_normalizeHostname($hostname);
    if($hostname === "" || strlen($hostname) > 253 || filter_var($hostname, FILTER_VALIDATE_IP)) {
        return false;
    }

    foreach (explode(".", $hostname) as $label) {
        if($label === "" || strlen($label) > 63 || !preg_match("/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/", $label)) {
            return false;
        }
    }

    return true;
}
function OneCloud_storeVmMetaOrWarn($serviceId, array $meta, $context)
{
    $vmId = isset($meta["vm_id"]) ? OneCloud_apiIdentifier($meta["vm_id"]) : "";
    if($vmId === "") {
        return false;
    }
    $meta["vm_id"] = $vmId;
    try {
        $saved = WHMCS\Module\Server\OneCloud\OneCloudSync::saveServiceMeta($serviceId, $meta);
        $stored = WHMCS\Module\Server\OneCloud\OneCloudSync::getServiceField($serviceId, WHMCS\Module\Server\OneCloud\OneCloudSync::VM_ID_FIELD);
        if($saved && $vmId !== "" && $stored === $vmId) {
            return true;
        }

        $message = "OneCloud warning: WHMCS could not verify oneprovider_vm_id storage after " . $context . ". VM ID: " . $vmId;
        logActivity($message);
        OneCloud_appendServiceNote($serviceId, $message);
    } catch (Exception $e) {
        $message = "OneCloud warning: WHMCS failed to store oneprovider_vm_id after " . $context . ". VM ID: " . $vmId . ". Error: " . \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e);
        logActivity($message);
        OneCloud_appendServiceNote($serviceId, $message);
    }

    return false;
}
function OneCloud_enableAutoBandwidthSuspend($OneCloud, array $params, $vmId, $planBandwidth = null)
{
    if(!OneCloud_productAutoBandwidthEnabled($params) || WHMCS\Module\Server\OneCloud\TrafficPolicy::unlimited($planBandwidth)) {
        return;
    }

    if(method_exists($OneCloud, "setRequestTimeouts")) {
        $OneCloud->setRequestTimeouts(4, 8, 0);
    }
    try {
        if (WHMCS\Module\Server\OneCloud\TrafficPolicy::number($planBandwidth) === null
            || WHMCS\Module\Server\OneCloud\TrafficPolicy::number($planBandwidth) <= 0) {
            $info = $OneCloud->GetVMInformation($vmId);
            $payload = OneCloud_isApiSuccess($info) ? ($info['response'] ?? []) : [];
            $traffic = WHMCS\Module\Server\OneCloud\TrafficPolicy::summary($payload['server_info'] ?? [], $payload['server_state'] ?? [], $payload['server_bandwidth'] ?? []);
            if ($traffic['mode'] === 'unlimited') {
                return;
            }
            if ($traffic['mode'] !== 'limited') {
                throw new RuntimeException('The traffic quota is not confirmed.');
            }
        }
        $BandwidthSuspend = $OneCloud->BandwidthSuspendToggle($vmId, "on");
        if (OneCloud_isApiSuccess($BandwidthSuspend)
            && WHMCS\Module\Server\OneCloud\TrafficPolicy::suspensionState($OneCloud->GetVMInformation($vmId)) !== true) {
            $BandwidthSuspend = ['result' => 'error', 'error' => ['message' => 'The activation request was accepted, but the live band_suspend flag is not confirmed on. Check the provider policy before relying on the traffic cap.']];
        }
    } catch (\Throwable $e) {
        $BandwidthSuspend = ['result' => 'error', 'error' => ['message' => 'Provider request interrupted. Enable bandwidth suspension manually.']];
    }
    try {
        $OneCloud->OneCloud_Log("OneCloud VM Auto Bandwidth Suspend Enable", $params, "{\"VM ID\": \"" . $vmId . "\", \"toggle_to\": \"on\" }", $BandwidthSuspend);
        if(!OneCloud_isApiSuccess($BandwidthSuspend)) {
            $warning = "OneCloud warning: Auto bandwidth suspension could not be enabled after provisioning. " . OneCloud_apiMessage($BandwidthSuspend);
            logActivity($warning);
            OneCloud_appendServiceNote($params["serviceid"], $warning);
        }
    } catch (\Throwable $e) {
        error_log('OneCloud: post-provision bandwidth policy warning could not be written to the module log.');
    }
}
function OneCloud_requestSubAction()
{
    $action = isset($_POST["subaction"]) ? $_POST["subaction"] : (isset($_GET["subaction"]) ? $_GET["subaction"] : "");
    return is_scalar($action) ? preg_replace("/[^a-zA-Z0-9_]/", "", (string) $action) : "";
}
function OneCloud_verifyClientServiceOwnership(array $params)
{
    if(!empty($_SESSION["adminid"])) {
        return true;
    }

    $clientId = isset($_SESSION["uid"]) ? (int) $_SESSION["uid"] : 0;
    $serviceId = isset($params["serviceid"]) ? (int) $params["serviceid"] : 0;
    if($clientId <= 0 || $serviceId <= 0) {
        throw new RuntimeException("Client authentication is required for this VM action.");
    }

    $ownerId = (int) WHMCS\Database\Capsule::table("tblhosting")
        ->where("id", $serviceId)
        ->value("userid");
    if($ownerId !== $clientId) {
        throw new RuntimeException("The requested service does not belong to the authenticated client.");
    }

    return true;
}
function OneCloud_verifySubActionRequest($action, array $params = [])
{
    $allowedActions = [
        "AjaxRestart", "AjaxStart", "AjaxStop", "AjaxPowerOff", "AjaxpaeOn", "AjaxpaeOff",
        "AjaxChangeVNCPassword", "Rebuild", "IsoMount", "IsoUnmount", "HostChange",
        "RescueEnable", "RescueDisable", "Ipv6Enable", "RdnsGet", "RdnsAdd", "RdnsEdit", "RdnsDelete",
        "getTemplates", "AjaxVncInfo", "AjaxServerStatus", "Ajaxcda", "Ajaxdca", "getInstancelogs",
        "ConsoleRun", "ConsoleExchange", "ConsoleClose", "ConsoleExternal",
        "AjaxInstallStatus", "AjaxPassChange", "getIPs", "RevealPassword", "PanelStatus", "RetryOperation", "Traffic", "SshList", "SshAdd",
    ];
    if(!in_array($action, $allowedActions, true)) {
        throw new RuntimeException("Unsupported OneCloud VM action.");
    }
    if(!isset($_SERVER["REQUEST_METHOD"]) || strtoupper((string) $_SERVER["REQUEST_METHOD"]) !== "POST") {
        throw new Exception("Invalid request method for this VM action.");
    }

    if(!function_exists("check_token")) {
        throw new RuntimeException("WHMCS CSRF validation is unavailable.");
    }
    $namespace = !empty($_SESSION["adminid"]) ? "WHMCS.admin.default" : "WHMCS.default";
    check_token($namespace);
    OneCloud_verifyClientServiceOwnership($params);
    WHMCS\Module\Server\OneCloud\Runtime::authorize($action, $params);
    WHMCS\Module\Server\OneCloud\ServicePanel::requireSecureAction($action);

    return true;
}
function OneCloud_MetaData()
{
    return ["DisplayName" => "OneCloud (OneProvider VM) Automation", "APIVersion" => "3.19", "ServiceSingleSignOnLabel" => "Login to Panel as User", "RequiresServer" => true];
}
function OneCloud_TestConnection($params)
{
    $success = false;
    $errorMsg = "";
    try {
        $OneCloud = new WHMCS\Module\Server\OneCloud\OneCloud();
        if(method_exists($OneCloud, "setRequestTimeouts")) {
            $OneCloud->setRequestTimeouts(5, 20, 1);
        }
        $single = $OneCloud->ProjectListsResponse();
        if(OneCloud_isApiSuccess($single) && isset($single["response"]["projects"]) && is_array($single["response"]["projects"])) {
            $success = true;
        } else {
            $errorMsg = OneCloud_apiMessage($single);
        }
    } catch (\Throwable $e) {
        logModuleCall("OneCloud", "OneCloud_TestConnection", OneCloud_safeLogParams($params), \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e), OneCloud_safeExceptionContext($e));
        $success = false;
        $errorMsg = "OneProvider connection test could not be completed. Check the module log for details.";
    }
    return ["success" => $success, "error" => $errorMsg];
}
function OneCloud_ConfigOptions()
{
    require_once __DIR__ . '/lib/ProductConfig.php';
    $id = (int) App::getFromRequest("id");
    $product = $id > 0 ? WHMCS\Database\Capsule::table('tblproducts')->where('id', $id)->first() : null;
    $values = WHMCS\Module\Server\OneCloud\ProductConfig::values($product);
    if (App::getFromRequest("action") !== "save") {
        OneCloud_jsonExit(['content' => WHMCS\Module\Server\OneCloud\ProductConfig::render($id)]);
    }
    // Keep native configuration positions stable for provisioning and existing services.
    return [
        'VM Plan' => ['Type' => 'text', 'Default' => $values[0]],
        'Project UUID' => ['Type' => 'text', 'Default' => $values[1]],
        'Auto Bandwidth Suspension' => ['Type' => 'text', 'Default' => $values[2]],
        'OneCloud Account' => ['Type' => 'text', 'Default' => $values[3]],
    ];
}
function OneCloud_CreateAccount($params)
{
    $serviceStatus = isset($params["status"]) ? (string) $params["status"] : "";
    if($serviceStatus != "Pending" && $serviceStatus != "Terminated") {
        return "Cannot create service.";
    }
    $serviceId = isset($params["serviceid"]) ? (int) $params["serviceid"] : 0;
    if($serviceId <= 0) {
        return "Invalid WHMCS service id.";
    }
    $provisionLockName = "";
    try {
        $provisionLockName = OneCloud_acquireProvisionLock($serviceId);
        if($provisionLockName === "") {
            return "Provisioning is already in progress for this service. Please wait and try again.";
        }

        $OneCloud = WHMCS\Module\Server\OneCloud\Accounts::forService($params, true);
        if(method_exists($OneCloud, "setRequestTimeouts")) {
            $OneCloud->setRequestTimeouts(8, 35, 1);
        }
        $sync = new WHMCS\Module\Server\OneCloud\OneCloudSync($OneCloud);
        $productId = isset($params["pid"]) ? (int) $params["pid"] : (isset($params["packageid"]) ? (int) $params["packageid"] : 0);
        if($productId > 0) {
            WHMCS\Module\Server\OneCloud\OneCloudSync::ensureServiceCustomFields($productId);
        }
        if($OneCloud->OneCloud_LicenseCheck() == "Active") {
            $existingMeta = WHMCS\Module\Server\OneCloud\OneCloudSync::getServiceMeta($serviceId);
            if($existingMeta && !empty($existingMeta->vm_id)) {
                if(OneCloud_apiIdentifier($existingMeta->vm_id) !== "") {
                    return "success";
                }
                return "The oneprovider_vm_id custom field contains an invalid value. Correct it before provisioning.";
            }

            $configoptions = isset($params["configoptions"]) && is_array($params["configoptions"]) ? $params["configoptions"] : [];
            $customfields = isset($params["customfields"]) && is_array($params["customfields"]) ? $params["customfields"] : [];
            $template = OneCloud_apiIdentifier(OneCloud_extractApiValue(isset($configoptions["vmOSimage"]) ? $configoptions["vmOSimage"] : (isset($customfields["os"]) ? $customfields["os"] : "")));
            $location_id = OneCloud_apiIdentifier(OneCloud_extractApiValue(isset($configoptions["location"]) ? $configoptions["location"] : (isset($customfields["location"]) ? $customfields["location"] : "")));
            $instance_size = OneCloud_apiIdentifier(OneCloud_extractApiValue($params['configoption1'] ?? ''));
            $binding = WHMCS\Module\Server\OneCloud\Runtime::read('binding.' . $serviceId);
            if (!empty($binding['project_from_default'])) {
                $projectUUId = OneCloud_apiIdentifier($binding['project'] ?? '');
            } elseif(isset($params["configoption2"])) {
                $projectUUId = OneCloud_apiIdentifier(OneCloud_extractApiValue($params["configoption2"]));
            } else {
                $projectUUId = "";
                foreach (OneCloud_getProjectsResilient($OneCloud) as $ProjectLists) {
                    if(!empty($ProjectLists["uuid"]) && isset($ProjectLists["is_default"]) && OneCloud_booleanValue($ProjectLists["is_default"], false)) {
                        $projectUUId = OneCloud_apiIdentifier($ProjectLists["uuid"]);
                        break;
                    }
                }
            }
            if($projectUUId === "") {
                $account = WHMCS\Module\Server\OneCloud\Accounts::list()[WHMCS\Module\Server\OneCloud\Accounts::serviceAccount($params)] ?? [];
                $projectUUId = OneCloud_apiIdentifier($account['project'] ?? '');
            }

            if($location_id === "" || $instance_size === "" || $template === "" || $projectUUId === "") {
                return "Location, VM plan, OS template, and project must be configured before provisioning.";
            }
            $boundAccount = WHMCS\Module\Server\OneCloud\Accounts::serviceAccount($params);
            if (($binding['catalog_account'] ?? $boundAccount) !== WHMCS\Module\Server\OneCloud\Accounts::productAccount($productId)) {
                return 'The product account differs from the pinned service account. Administrator review is required before provisioning.';
            }
            if (isset($binding['plan']) && $binding['plan'] !== $instance_size) {
                return 'The product plan differs from the pinned service plan. Administrator review is required before provisioning.';
            }
            if (!empty($binding['project']) && $binding['project'] !== $projectUUId) {
                return 'The configured project differs from the pinned service project. Administrator review is required.';
            }
            $binding['project'] = $projectUUId;
            WHMCS\Module\Server\OneCloud\Runtime::write('binding.' . $serviceId, $binding);

            $availability = $sync->validateAvailability("location", $location_id, $productId);
            if(!$availability["valid"]) {
                return $availability["message"];
            }
            $sync->validateLiveAvailability($productId, $location_id, null, $OneCloud);
            $availablePlan = null;
            foreach (WHMCS\Module\Server\OneCloud\Catalog::get($OneCloud, 'sizes', false, true) as $plan) {
                if ((string) ($plan['id'] ?? '') === $instance_size && OneCloud_booleanValue($plan['creation_allowed'] ?? false, false)) {
                    $availablePlan = $plan;
                    break;
                }
            }
            if ($availablePlan === null) {
                return 'The selected VM plan is unavailable in the destination provisioning account. No VM was created.';
            }
            $templates = WHMCS\Module\Server\OneCloud\Catalog::get($OneCloud, 'templates', false, true);
            if (!in_array($template, array_map('strval', array_column(WHMCS\Module\Server\OneCloud\OsPolicy::filter($templates), 'TemplateID')), true)) {
                return 'The selected OS template could not be verified. Refresh the template selection before provisioning.';
            }

            $domain = isset($params["domain"]) ? OneCloud_scalarText($params["domain"], "", 253) : "";
            $productPolicy = WHMCS\Module\Server\OneCloud\Runtime::read('product.defaults') ?: WHMCS\Module\Server\OneCloud\Runtime::read('product.' . $productId);
            $hostnamePrefix = OneCloud_scalarText($productPolicy['hostname_prefix'] ?? 'cloudvm', 'cloudvm', 32);
            $hostname = $domain !== "" ? $domain : $hostnamePrefix . "-" . preg_replace("/[^a-zA-Z0-9-]/", "-", $location_id) . "-" . $serviceId;
            $hostname = strtolower(preg_replace("/[^a-zA-Z0-9.-]/", "-", $hostname));
            if(!OneCloud_isValidHostname($hostname)) {
                return "A valid hostname is required before provisioning.";
            }
            if (strlen($hostname) < 6 && strpos($hostname, '.') === false) { $hostname = 'cloud-' . $hostname; }
            $_LANG = OneCloudHelper::getLang();


            $ipv4Selection = isset($params['configoptions']['onecloud_ipv4']) ? OneCloud_extractApiValue($params['configoptions']['onecloud_ipv4']) : null;
            $addons = WHMCS\Module\Server\OneCloud\Ipv4Options::addons($productId, $boundAccount, $ipv4Selection, $OneCloud, WHMCS\Module\Server\OneCloud\Accounts::productAccount($productId));
            $ipAvailability = [];
            foreach ($sync->locationsForProduct($productId, true, null, $OneCloud) as $location) {
                if ((string) $location['api_id'] === $location_id) { $ipAvailability = $location['ip_availability'] ?? []; break; }
            }
            if ($ipv4Selection === 'yes' && ($ipAvailability['ipv4'] ?? null) !== true) {
                return 'IPv4 availability was not confirmed in the selected location. No VM was created.';
            }
            $requiresIpv6 = $ipv4Selection === 'no' || (in_array($availablePlan['ipv4'] ?? '', ['addon', 'none'], true) && !$addons);
            $addons = WHMCS\Module\Server\OneCloud\Ipv4Options::withFreeIpv6($availablePlan, $addons, $requiresIpv6, $ipAvailability['ipv6'] ?? null);
            $CreateVM = WHMCS\Module\Server\OneCloud\Runtime::mutation($serviceId, 'CreateAccount', [
                'location' => $location_id, 'size' => $instance_size, 'template' => $template, 'project' => $projectUUId,
                'addons' => $addons,
            ], function () use ($OneCloud, $location_id, $instance_size, $template, $hostname, $projectUUId, $addons) {
                $response = $OneCloud->CreateVM($location_id, $instance_size, $template, $hostname, $projectUUId, '', $addons);
                if (OneCloud_isApiSuccess($response) && OneCloud_apiIdentifier($response['response']['id'] ?? '') === '') {
                    return ['result' => 'error', 'error' => ['message' => 'The create response has no valid VM ID. Reconciliation is required.']];
                }
                return $response;
            });
            if(OneCloud_isApiSuccess($CreateVM)) {
                $createResponse = isset($CreateVM["response"]) && is_array($CreateVM["response"]) ? $CreateVM["response"] : [];
                $createdVmId = isset($createResponse["id"]) ? OneCloud_apiIdentifier($createResponse["id"]) : "";
                if($createdVmId !== "") {
                    $rootPassword = OneCloud_extractCredentialValue($CreateVM, ["rootpassword", "root_password", "rootPassword", "password"]);
                    $serviceUsername = OneCloud_extractCredentialValue($CreateVM, ["username", "user", "login_user", "loginUser"], 128);
                    if($serviceUsername === "") {
                        $templateName = '';
                        foreach ($templates as $candidate) {
                            if ((string) $candidate['TemplateID'] === $template) { $templateName = $candidate['TemplateName']; break; }
                        }
                        $serviceUsername = OneCloud_serviceUsername(array_diff_key($params, ['username' => true]), ['template' => $templateName]);
                    }
                    $meta = [
                        "vm_id" => $createdVmId,
                    ];
                    if(!OneCloud_storeVmMetaOrWarn($serviceId, $meta, "VM create")) {
                        return "OneProvider VM was created, but WHMCS could not store oneprovider_vm_id. VM ID: " . $createdVmId . ". Resolve this before retrying CreateAccount.";
                    }
                    WHMCS\Module\Server\OneCloud\Network::sync($serviceId, $createResponse);
                    $postData = ["serviceid" => $serviceId, "serviceusername" => $serviceUsername, "domain" => $hostname];
                    if($rootPassword !== "") {
                        $postData["servicepassword"] = $rootPassword;
                    }
                    $credentialUpdate = OneCloud_updateClientProductFields($serviceId, array_diff_key($postData, ["serviceid" => true]));
                    WHMCS\Module\Server\OneCloud\Runtime::write('credential.' . $serviceId, ['pending' => $rootPassword === '' || !$credentialUpdate['success'], 'at' => time()]);
                    if(!$credentialUpdate["success"]) {
                        OneCloud_appendServiceNote($serviceId, "OneCloud warning: VM credentials could not be stored in WHMCS after provisioning. Reset the VM password before delivery. " . $credentialUpdate["message"]);
                    }
                    $planBandwidth = null;
                    try {
                        foreach (WHMCS\Module\Server\OneCloud\Catalog::get($OneCloud, 'sizes', true) as $plan) {
                            if ((string) ($plan['id'] ?? '') === $instance_size) {
                                $planBandwidth = $plan['bandwidth'] ?? null;
                                break;
                            }
                        }
                    } catch (\Throwable $e) {
                        // The quota fallback below is warning-only after a successful create.
                    }
                    OneCloud_enableAutoBandwidthSuspend($OneCloud, $params, $createdVmId, $planBandwidth);
                    $result = "success";
                    $OneCloud->OneCloud_Log("OneCloud VM Create", $params, ["template_id" => $template, "location_id" => $location_id, "plan_id" => $instance_size, "project_id" => $projectUUId, "hostname" => $hostname], $CreateVM);
                } else {
                    $result = OneCloud_apiMessage($CreateVM);
                    $OneCloud->OneCloud_Log("OneCloud VM Create", $params, ["template_id" => $template, "location_id" => $location_id, "plan_id" => $instance_size, "hostname" => $hostname], $CreateVM);
                }
            } else {
                $result = OneCloud_apiMessage($CreateVM);
            }
            return $result;
        }
    } catch (\Throwable $e) {
        logModuleCall("OneCloud", "OneCloud_CreateAccount", OneCloud_safeLogParams($params), \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e), OneCloud_safeExceptionContext($e));
        return "OneCloud provisioning could not be completed. Check the WHMCS module log for details.";
    } finally {
        OneCloud_releaseProvisionLock($provisionLockName);
    }
}
function OneCloud_SuspendAccount($params)
{
    try {
        return WHMCS\Module\Server\OneCloud\Lifecycle::power($params, true);
    } catch (\Throwable $e) {
        logModuleCall("OneCloud", "OneCloud_SuspendAccount", OneCloud_safeLogParams($params), \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e), OneCloud_safeExceptionContext($e));
        return "OneCloud suspend command could not be completed. Check the WHMCS module log.";
    }
}
function OneCloud_UnsuspendAccount($params)
{
    try {
        return WhmcsPaidResumeV1::request('OneCloud', $params, function () use ($params) {
            return WHMCS\Module\Server\OneCloud\Lifecycle::power($params, false);
        });
    } catch (\Throwable $e) {
        logModuleCall("OneCloud", "OneCloud_UnsuspendAccount", OneCloud_safeLogParams($params), \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e), OneCloud_safeExceptionContext($e));
        return "OneCloud unsuspend command could not be completed. Check the WHMCS module log.";
    }
}
function OneCloud_TerminateAccount($params)
{
    $serviceStatus = isset($params["status"]) ? (string) $params["status"] : "";
    if($serviceStatus != "Active" && $serviceStatus != "Suspended") {
        return "Cannot terminate service";
    }
    try {
        $VMID = OneCloud_serviceVmId($params);
        if($VMID) {
            $OneCloud = WHMCS\Module\Server\OneCloud\Accounts::forService($params);
            if(method_exists($OneCloud, "setRequestTimeouts")) {
                $OneCloud->setRequestTimeouts(6, 30, 0);
            }
            if (WHMCS\Module\Server\OneCloud\Lifecycle::confirmAbsent($OneCloud, $params, $VMID)) { return 'success'; }
            $VmDelete = WHMCS\Module\Server\OneCloud\Runtime::mutation((int) $params['serviceid'], 'TerminateAccount', [], function () use ($OneCloud, $VMID) {
                $response = $OneCloud->VMDestroy($VMID);
                return OneCloud_isVmMissingResponse($response) ? ['result' => 'success', 'response' => ['message' => 'VM already absent.']] : $response;
            });
            $OneCloud->OneCloud_Log("OneCloud VM Terminate", $params, "{\"VM ID\": \"" . $VMID . "\" }", $VmDelete);
            if(OneCloud_isApiSuccess($VmDelete) || OneCloud_isVmMissingResponse($VmDelete)) {
                OneCloud_invalidateVmInformationCache($params, $VMID);
                if(!OneCloud_isApiSuccess($VmDelete)) {
                    OneCloud_appendServiceNote(isset($params["serviceid"]) ? (int) $params["serviceid"] : 0, "OneCloud terminate completed locally because the linked VM was already absent from OneProvider.");
                }
                $result = "success";
            } else {
                $result = OneCloud_apiMessage($VmDelete);
            }
            return $result;
        }
        return "VM ID is not set for this service.";
    } catch (\Throwable $e) {
        logModuleCall("OneCloud", "OneCloud_TerminateAccount", OneCloud_safeLogParams($params), \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e), OneCloud_safeExceptionContext($e));
        return "OneCloud terminate command could not be completed. Check the WHMCS module log.";
    }
}
function OneCloud_ChangePassword($params)
{
    try {
        if (!empty($_SESSION['uid']) || !empty($_SESSION['adminid'])) {
            WHMCS\Module\Server\OneCloud\Runtime::authorize('ChangePassword', $params);
            WHMCS\Module\Server\OneCloud\ServicePanel::requireSecureAction('ChangePassword');
        }
        $OneCloud = WHMCS\Module\Server\OneCloud\Accounts::forService($params);
        if(method_exists($OneCloud, "setRequestTimeouts")) {
            $OneCloud->setRequestTimeouts(6, 25, 0);
        }
        if($OneCloud->OneCloud_LicenseCheck() == "Active") {
            $VMID = OneCloud_serviceVmId($params);
            if(!$VMID) {
                return "VM ID is not set for this service.";
            }
            $requestedPassword = OneCloud_extractCredentialValue($params, ["password"]);
            if($requestedPassword === "") {
                return "A new service password is required.";
            }
            $passwordLock = OneCloud_acquireServiceActionLock(isset($params["serviceid"]) ? (int) $params["serviceid"] : 0, "password");
            if($passwordLock === "") {
                return "Another password reset is already in progress for this service.";
            }
            try {
                // WHMCS persists params[password] after this core command returns success.
                $result = OneCloud_changeVmPasswordTo($OneCloud, $params, $VMID, "OneCloud VM Password Change Admin", $requestedPassword, false);
            } finally {
                OneCloud_releaseProvisionLock($passwordLock);
            }
            return $result["status"] === "success" ? "success" : $result["message"];
        }
    } catch (\Throwable $e) {
        logModuleCall("OneCloud", "OneCloud_ChangePassword", OneCloud_safeLogParams($params), \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e), OneCloud_safeExceptionContext($e));
        return "OneCloud password command could not be completed. Check the WHMCS module log.";
    }
}
function OneCloud_ChangePackage($params)
{
    return "Automatic resizing is not enabled in this build. OneProvider provides /vm/resize, but its billable parameters must be verified before use. Review the requested upgrade in OnePanel.";
}
function OneCloud_BandwidthSuspendToggle($params)
{
    try {
        if (empty($_SESSION['adminid'])) {
            return 'Bandwidth suspension policy is controlled by the administrator.';
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !function_exists('check_token')) {
            return 'An authenticated POST request is required.';
        }
        check_token('WHMCS.admin.default');
        WHMCS\Module\Server\OneCloud\Runtime::authorize('BandwidthSuspendToggle', $params);
        if(!OneCloud_interactiveVmActionAllowed($params)) {
            return "Bandwidth suspension controls are not available for the current service or user.";
        }
        $OneCloud = WHMCS\Module\Server\OneCloud\Accounts::forService($params);
        if(method_exists($OneCloud, "setRequestTimeouts")) {
            $OneCloud->setRequestTimeouts(4, 12, 1);
        }
        if($OneCloud->OneCloud_LicenseCheck() == "Active") {
            $VMID = OneCloud_serviceVmId($params);
            if(!$VMID) {
                return "VM ID is not set for this service.";
            }
            $GetVMInformation = OneCloud_getVmInformationResilient($OneCloud, $params, $VMID, true, true);
            if(!OneCloud_hasUsableVmInfo($GetVMInformation)) {
                return OneCloud_apiMessage($GetVMInformation);
            }
            $bandSuspendState = isset($GetVMInformation["response"]["server_state"]["band_suspend"]) ? strtolower(OneCloud_scalarText($GetVMInformation["response"]["server_state"]["band_suspend"], "", 20)) : "";
            if(!in_array($bandSuspendState, ["0", "1", "on", "off", "true", "false"], true)) {
                return "Bandwidth suspension state is not available yet.";
            }
            $bwOnOff = in_array($bandSuspendState, ["0", "off", "false"], true) ? "on" : "off";
            $payload = $GetVMInformation['response'];
            $traffic = WHMCS\Module\Server\OneCloud\TrafficPolicy::summary($payload['server_info'] ?? [], $payload['server_state'] ?? [], $payload['server_bandwidth'] ?? []);
            if ($bwOnOff === 'on' && ($traffic['mode'] !== 'limited' || in_array($GetVMInformation['_onecloud_cache_status'] ?? '', ['stale', 'local', 'missing'], true))) {
                return 'Bandwidth suspension can only be enabled for a confirmed finite traffic quota.';
            }
            if(method_exists($OneCloud, "setRequestTimeouts")) {
                $OneCloud->setRequestTimeouts(5, 13, 1);
            }
            $Toggle = WHMCS\Module\Server\OneCloud\Runtime::mutation((int) $params['serviceid'], 'BandwidthSuspendToggle', ['toggle_to' => $bwOnOff], function () use ($OneCloud, $VMID, $bwOnOff) {
                return $OneCloud->BandwidthSuspendToggle($VMID, $bwOnOff);
            });
            $OneCloud->OneCloud_Log("OneCloud VM Bandwidth Suspend Toggle", $params, "{\"VM ID\": \"" . $VMID . "\" }", $Toggle);
            if(OneCloud_isApiSuccess($Toggle)) {
                OneCloud_invalidateVmInformationCache($params, $VMID);
                $confirmed = WHMCS\Module\Server\OneCloud\TrafficPolicy::suspensionState($OneCloud->GetVMInformation($VMID));
                $result = $confirmed === ($bwOnOff === 'on') ? 'success'
                    : 'The provider accepted the request, but its live bandwidth suspension state is not confirmed yet. Refresh the service status; the command was not repeated.';
            } else {
                $result = OneCloud_apiMessage($Toggle);
            }
            return $result;
        }
    } catch (\Throwable $e) {
        logModuleCall("OneCloud", "OneCloud_BandwidthSuspendToggle", OneCloud_safeLogParams($params), \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e), OneCloud_safeExceptionContext($e));
        return "OneCloud bandwidth command could not be completed. Check the WHMCS module log.";
    }
}
function OneCloud_AdminCustomButtonArray($params)
{
    $serviceStatus = isset($params["status"]) ? (string) $params["status"] : "";
    if(!in_array($serviceStatus, ["Active", "Suspended"], true)) {
        return [];
    }
    return [
        "Boot VM" => "Boot",
        "Reboot VM" => "Reboot",
        "Shutdown VM" => "Shutdown",
        "Power Off VM" => "PowerOff",
        "Disable Rescue Mode" => "RescueDisable",
        "Enable IPv6" => "EnableIpv6",
        "Bandwidth Suspend Toggle" => "BandwidthSuspendToggle",
    ];
}
function OneCloud_ClientAreaCustomButtonArray($params)
{
    // The shared panel owns client controls, including feature flags, POST and confirmations.
    return [];
}
function OneCloud_interactiveVmActionAllowed(array $params)
{
    $serviceStatus = isset($params["status"]) ? (string) $params["status"] : "";
    if(!empty($_SESSION["adminid"])) {
        return in_array($serviceStatus, ["Active", "Suspended"], true);
    }
    if($serviceStatus !== "Active" || empty($_SESSION["uid"])) {
        return false;
    }

    try {
        return OneCloud_verifyClientServiceOwnership($params);
    } catch (\Throwable $e) {
        return false;
    }
}
function OneCloud_adminVmAction($params, $label, $method)
{
    try {
        $actions = ['BootVM' => 'AjaxStart', 'RebootVM' => 'AjaxRestart', 'ShutdownVM' => 'AjaxStop', 'PowerOffVM' => 'AjaxPowerOff',
            'EnableIpv6VM' => 'Ipv6Enable', 'EnableRescueVM' => 'RescueEnable', 'DisableRescueVM' => 'RescueDisable'];
        OneCloud_verifySubActionRequest($actions[$method] ?? $method, $params);
        WHMCS\Module\Server\OneCloud\Runtime::authorize($actions[$method] ?? $method, $params);
        if(!OneCloud_interactiveVmActionAllowed($params)) {
            return "This VM action is not available for the current service or user.";
        }
        $OneCloud = WHMCS\Module\Server\OneCloud\Accounts::forService($params);
        if(method_exists($OneCloud, "setRequestTimeouts")) {
            $OneCloud->setRequestTimeouts(5, 13, 1);
        }
        $VMID = OneCloud_serviceVmId($params);
        if(!$VMID) {
            return "VM ID is not set for this service.";
        }

        $response = WHMCS\Module\Server\OneCloud\Runtime::mutation((int) $params['serviceid'], $actions[$method] ?? $method, [$VMID], function () use ($OneCloud, $method, $VMID) {
            return $OneCloud->{$method}($VMID);
        });
        $OneCloud->OneCloud_Log("OneCloud VM " . $label, $params, "{\"VM ID\": \"" . $VMID . "\" }", $response);
        if(OneCloud_isApiSuccess($response)) {
            OneCloud_invalidateVmInformationCache($params, $VMID);
            return "success";
        }
        return OneCloud_apiMessage($response);
    } catch (\Throwable $e) {
        logModuleCall("OneCloud", "OneCloud_adminVmAction_" . $label, OneCloud_safeLogParams($params), \WHMCS\Module\Server\OneCloud\Runtime::errorMessage($e), OneCloud_safeExceptionContext($e));
        return "OneCloud VM command could not be completed. Check the WHMCS module log.";
    }
}
function OneCloud_Boot($params)
{
    return OneCloud_adminVmAction($params, "Boot", "BootVM");
}
function OneCloud_Reboot($params)
{
    return OneCloud_adminVmAction($params, "Reboot", "RebootVM");
}
function OneCloud_Shutdown($params)
{
    return OneCloud_adminVmAction($params, "Shutdown", "ShutdownVM");
}
function OneCloud_PowerOff($params)
{
    return OneCloud_adminVmAction($params, "Power Off", "PowerOffVM");
}
function OneCloud_RescueEnable($params)
{
    return 'Use the service panel recovery controls and provide a rescue password.';
}
function OneCloud_RescueDisable($params)
{
    return OneCloud_adminVmAction($params, "Rescue Disable", "DisableRescueVM");
}
function OneCloud_EnableIpv6($params)
{
    return OneCloud_adminVmAction($params, "IPv6 Enable", "EnableIpv6VM");
}
function OneCloud_GetVncCredentials($params)
{
    return 'Use the authenticated Console button in the OneCloud service panel. Permanent VNC credentials are not displayed.';
}
function OneCloud_AdminServicesTabFields($params)
{
    return WHMCS\Module\Server\OneCloud\ServicePanel::entry($params, true);
}
function OneCloud_ClientArea($params)
{
    return WHMCS\Module\Server\OneCloud\ServicePanel::entry($params, false);
}
function OneCloud_UsageUpdate($params)
{
    // WHMCS calls this per Server, not per customer VM. The bounded hook handles that case.
    if (empty($params['serviceid'])) { return; }
    try {
        require_once __DIR__ . '/lib/ServiceMonitor.php';
        $service = WHMCS\Database\Capsule::table('tblhosting AS h')
            ->join('tblproducts AS p', 'p.id', '=', 'h.packageid')
            ->where('h.id', (int) $params['serviceid'])->where('p.servertype', 'OneCloud')
            ->where('h.domainstatus', 'Active')->select('h.packageid')->first();
        if (!$service) { return; }
        $vmId = OneCloud_serviceVmId($params);
        if ($vmId === '') { return; }
        $api = WHMCS\Module\Server\OneCloud\Accounts::forService($params);
        $api->setRequestTimeouts(3, 8, 0);
        $info = $api->GetVMInformation($vmId);
        if (!OneCloud_hasUsableVmInfo($info)) { return; }
        WHMCS\Module\Server\OneCloud\ServiceMonitor::observe($params, $info['response'], WHMCS\Module\Server\OneCloud\Runtime::notifications((int) $service->packageid));
    } catch (\Throwable $e) {
        logActivity('OneCloud usage refresh failed for service #' . (int) $params['serviceid'] . '; no billing state changed.');
    }
}
function OneCloudClientAreaPrimarySidebarHook(array $params)
{
    add_hook("ClientAreaPrimarySidebar", 1, function ($primarySidebar) use ($params) {
        $panel = $primarySidebar->getChild("Service Details Overview");
        if(is_a($panel, "WHMCS\\View\\Menu\\Item")) {
            $panel = $panel->getChild("Information");
            if(is_a($panel, "WHMCS\\View\\Menu\\Item")) {
                $panel->setUri("clientarea.php?action=productdetails&id=" . $params["serviceid"]);
                $panel->setAttributes([]);
            }
        }
    });
}
