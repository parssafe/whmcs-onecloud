<?php
namespace WHMCS\Module\Server\OneCloud;

if(!defined("WHMCS")) {
    exit("This file cannot be accessed directly");
}
require_once __DIR__ . DIRECTORY_SEPARATOR . "OneCloudSync.php";
require_once __DIR__ . '/Accounts.php';
require_once __DIR__ . '/ResponseDiagnostics.php';
class OneCloudClient
{
    private $curl;
    private $curlOptions = [];
    private $method = "GET";
    private $url = "";
    private $data = [];
    private $maxRetries = 2;
    private $requestDeadline = null;
    private $debugLogging = false;
    protected $requestSecrets = [];
    protected $httpHeader = [];
    protected $baseUrl;
    public function __construct($url, $verbose = false)
    {
        if(!function_exists("curl_init")) {
            throw new \RuntimeException("PHP cURL extension is required for the OneProvider API client.");
        }
        $this->baseUrl = rtrim($url, "/");
        $this->curl = curl_init();
        if($this->curl === false) {
            throw new \RuntimeException("PHP cURL could not initialize a OneProvider connection.");
        }
        $this->setCurlOption(CURLOPT_RETURNTRANSFER, true);
        $this->setCurlOption(CURLOPT_VERBOSE, $verbose);
        $this->setCurlOption(CURLOPT_CONNECTTIMEOUT, 5);
        $this->setCurlOption(CURLOPT_TIMEOUT, 15);
        $this->setCurlOption(CURLOPT_SSL_VERIFYPEER, true);
        $this->setCurlOption(CURLOPT_SSL_VERIFYHOST, 2);
        if(defined("CURLOPT_HTTP_VERSION") && defined("CURL_HTTP_VERSION_1_1")) {
            $this->setCurlOption(CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        }
        if(defined("CURLOPT_NOSIGNAL")) {
            $this->setCurlOption(CURLOPT_NOSIGNAL, true);
        }
        if(defined("CURLOPT_ENCODING")) {
            $this->setCurlOption(CURLOPT_ENCODING, "");
        }
        if(defined("CURLOPT_DNS_CACHE_TIMEOUT")) {
            $this->setCurlOption(CURLOPT_DNS_CACHE_TIMEOUT, 300);
        }
        if(defined("CURLOPT_TCP_NODELAY")) {
            $this->setCurlOption(CURLOPT_TCP_NODELAY, 1);
        }
        if(defined("CURLOPT_HAPPY_EYEBALLS_TIMEOUT_MS")) {
            $this->setCurlOption(CURLOPT_HAPPY_EYEBALLS_TIMEOUT_MS, 300);
        }
        if(defined("CURLOPT_TCP_KEEPALIVE")) {
            $this->setCurlOption(CURLOPT_TCP_KEEPALIVE, 1);
        }
        if(defined("CURLOPT_TCP_KEEPIDLE")) {
            $this->setCurlOption(CURLOPT_TCP_KEEPIDLE, 30);
        }
        if(defined("CURLOPT_TCP_KEEPINTVL")) {
            $this->setCurlOption(CURLOPT_TCP_KEEPINTVL, 15);
        }
    }
    protected function setCurlOption($option, $value)
    {
        $this->curlOptions[$option] = $value;
    }
    protected function getCurlOption($option)
    {
        return isset($this->curlOptions[$option]) ? $this->curlOptions[$option] : NULL;
    }
    public function setRequestTimeouts($connectTimeout, $timeout, $maxRetries = NULL)
    {
        $this->setCurlOption(CURLOPT_CONNECTTIMEOUT, max(1, (int) $connectTimeout));
        $this->setCurlOption(CURLOPT_TIMEOUT, max(1, (int) $timeout));
        if($maxRetries !== NULL) {
            $this->maxRetries = max(0, min(3, (int) $maxRetries));
        }
    }
    public function setRequestBudget($seconds)
    {
        $deadline = microtime(true) + max(0, (float) $seconds);
        // Helpers may shorten a caller's budget, but must never restart it.
        $this->requestDeadline = $this->requestDeadline === null ? $deadline : min($deadline, $this->requestDeadline);
    }
    public function setHttpHeader($name, $value)
    {
        if (!is_string($name) || !preg_match('/^[A-Za-z0-9-]+$/D', $name) || !is_string($value) || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new \InvalidArgumentException('Invalid API header.');
        }
        $this->httpHeader[] = $name . ": " . $value;
    }
    protected function setDebugLogging($enabled)
    {
        $this->debugLogging = (bool) $enabled;
    }
    protected function get($url)
    {
        $this->method = "GET";
        $this->url = $url;
        $this->data = [];
        return $this->executeRequest();
    }
    protected function post($url, $data = NULL)
    {
        $this->method = "POST";
        $this->url = $url;
        $this->data = is_array($data) ? $data : [];
        return $this->executeRequest();
    }
    protected function put($url, $data = NULL)
    {
        $this->method = "PUT";
        $this->url = $url;
        $this->data = is_array($data) ? $data : [];
        return $this->executeRequest();
    }
    protected function delete($url, $data = NULL)
    {
        $this->method = "DELETE";
        $this->url = $url;
        $this->data = is_array($data) ? $data : [];
        return $this->executeRequest();
    }
    protected function executeRequest()
    {
        $this->requestSecrets = [];
        foreach ($this->data as $key => $value) {
            if (preg_match('/password|token|secret/i', (string) $key) && is_string($value) && $value !== '') {
                $this->requestSecrets[] = $value;
                $this->requestSecrets[] = rawurlencode($value);
                $this->requestSecrets[] = substr(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
            }
        }
        $this->setCurlOption(CURLOPT_URL, $this->url);
        $this->setCurlOption(CURLOPT_HTTPHEADER, array_values($this->httpHeader));
        $this->setCurlOption(CURLOPT_CUSTOMREQUEST, $this->method);
        $this->setCurlOption(CURLOPT_HTTPGET, $this->method === "GET");
        $this->setCurlOption(CURLOPT_POST, $this->method === "POST");

        if($this->method === "GET" || empty($this->data)) {
            $this->setCurlOption(CURLOPT_POSTFIELDS, null);
        } else {
            $this->setCurlOption(CURLOPT_POSTFIELDS, http_build_query($this->data));
        }

        $attempt = 0;
        // libcurl can transparently replay requests on a stale reused connection.
        // A fresh connection prevents this for non-idempotent mutations.
        $unsafeMutation = $this->method !== 'GET' && !$this->requestCanBeRetried();
        $this->setCurlOption(CURLOPT_FRESH_CONNECT, $unsafeMutation);
        $this->setCurlOption(CURLOPT_FORBID_REUSE, $unsafeMutation);
        $response = false;
        $responseCode = 0;
        $curlError = "";
        $curlErrno = 0;
        $retryAfter = 0;
        $started = microtime(true);
        $deadline = min($started + (float) $this->getCurlOption(CURLOPT_TIMEOUT), $this->requestDeadline ?? PHP_FLOAT_MAX);

        do {
            $remainingMs = (int) floor(($deadline - microtime(true)) * 1000);
            if ($remainingMs < 1 || ($unsafeMutation && $this->requestDeadline !== null && $this->requestDeadline - microtime(true) < 3)) {
                $response = false;
                $curlErrno = CURLE_OPERATION_TIMEDOUT;
                $curlError = 'OneCloud request budget exhausted.';
                break;
            }
            curl_setopt_array($this->curl, $this->curlOptions);
            curl_setopt($this->curl, CURLOPT_TIMEOUT_MS, $remainingMs);
            curl_setopt($this->curl, CURLOPT_CONNECTTIMEOUT_MS, min($remainingMs, (int) $this->getCurlOption(CURLOPT_CONNECTTIMEOUT) * 1000));
            $retryAfter = 0;
            curl_setopt($this->curl, CURLOPT_HEADERFUNCTION, function ($handle, $line) use (&$retryAfter) {
                if (stripos($line, 'Retry-After:') === 0) {
                    $value = trim(substr($line, 12));
                    $seconds = ctype_digit($value) ? (int) $value : max(0, (int) strtotime($value) - time());
                    $retryAfter = min(300, max(0, $seconds));
                }
                return strlen($line);
            });
            $body = '';
            curl_setopt($this->curl, CURLOPT_WRITEFUNCTION, function ($handle, $chunk) use (&$body) {
                if (strlen($body) + strlen($chunk) > 4 * 1024 * 1024) { return 0; }
                $body .= $chunk;
                return strlen($chunk);
            });
            // POSTFIELDS changes cURL's request mode. Set the final method after resetting the body.
            if($this->method === 'GET') {
                curl_setopt($this->curl, CURLOPT_HTTPGET, true);
            }
            $response = curl_exec($this->curl);
            $response = $response === false ? false : $body;
            $responseCode = (int) curl_getinfo($this->curl, CURLINFO_HTTP_CODE);
            $curlErrno = (int) curl_errno($this->curl);
            $curlError = (string) curl_error($this->curl);
            $retry = $this->shouldRetryRequest($curlErrno, $curlError, $responseCode);
            if ($this->requestCanBeRetried() && $curlErrno === 0 && $responseCode >= 200 && $responseCode < 300) {
                // A proxy may truncate JSON while still reporting HTTP 200.
                $decoded = json_decode((string) $response, true);
                $retry = !is_array($decoded) || json_last_error() !== JSON_ERROR_NONE;
            }
            $attempt++;

            if($retry && $attempt <= $this->maxRetries && $retryAfter === 0 && $deadline - microtime(true) > 0.5) {
                $this->sleepBeforeRetry($attempt - 1, $deadline);
                if($this->shouldRetryWithIpv4($curlErrno, $curlError) && defined("CURLOPT_IPRESOLVE") && defined("CURL_IPRESOLVE_V4")) {
                    $this->setCurlOption(CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
                }
                $this->refreshCurlHandle();
            } else {
                break;
            }
        } while ($retry && $attempt <= $this->maxRetries);

        $result = [
            "response_code" => $responseCode,
            "response" => $response,
            "curl_errno" => $curlErrno,
            "curl_error" => $curlError,
            "method" => $this->method,
            "url" => $this->url,
            "request" => $this->data,
            "attempts" => $attempt,
            "elapsed_ms" => (int) round((microtime(true) - $started) * 1000),
            "retry_after" => $retryAfter,
        ];

        $this->logApiCall($result);
        return $result;
    }
    private function refreshCurlHandle()
    {
        if($this->curl) {
            curl_close($this->curl);
        }
        $this->curl = curl_init();
        if($this->curl === false) {
            throw new \RuntimeException("PHP cURL could not reinitialize the OneProvider connection.");
        }
    }
    public function __destruct()
    {
        if($this->curl) {
            curl_close($this->curl);
        }
    }
    private function shouldRetryRequest($curlErrno, $curlError, $responseCode)
    {
        if(!$this->requestCanBeRetried()) {
            return false;
        }

        if ((int) $curlErrno !== 0) {
            return $this->isRetryableCurlError($curlErrno, $curlError);
        }

        return in_array((int) $responseCode, [408, 425], true) || (int) $responseCode >= 500;
    }
    private function requestCanBeRetried()
    {
        if($this->method === "GET") {
            return true;
        }

        if($this->method !== "POST") {
            return false;
        }

        $path = parse_url($this->url, PHP_URL_PATH);
        return in_array($path, [
            "/vm/vnc",
            "/vm/rdns/get",
        ], true);
    }
    private function isRetryableCurlError($curlErrno, $curlError)
    {
        if((int) $curlErrno === 0) {
            return false;
        }

        $retryable = [];
        foreach ([
            "CURLE_HTTP2",
            "CURLE_HTTP2_STREAM",
            "CURLE_RECV_ERROR",
            "CURLE_SEND_ERROR",
            "CURLE_GOT_NOTHING",
            "CURLE_OPERATION_TIMEDOUT",
            "CURLE_COULDNT_CONNECT",
            "CURLE_COULDNT_RESOLVE_HOST",
            "CURLE_SSL_CONNECT_ERROR",
            "CURLE_PARTIAL_FILE",
        ] as $constant) {
            if(defined($constant)) {
                $retryable[] = constant($constant);
            }
        }

        if(in_array((int) $curlErrno, $retryable, true)) {
            return true;
        }

        return preg_match("/HTTP\\/?2|stream.*closed|transfer closed|connection.*reset|empty reply|SSL read/i", (string) $curlError) === 1;
    }
    private function shouldRetryWithIpv4($curlErrno, $curlError)
    {
        $ipv4FallbackErrors = [];
        foreach (["CURLE_COULDNT_CONNECT", "CURLE_OPERATION_TIMEDOUT", "CURLE_COULDNT_RESOLVE_HOST", "CURLE_SSL_CONNECT_ERROR"] as $constant) {
            if(defined($constant)) {
                $ipv4FallbackErrors[] = constant($constant);
            }
        }

        if(in_array((int) $curlErrno, $ipv4FallbackErrors, true)) {
            return true;
        }

        return preg_match("/IPv6|network is unreachable|no route to host|name resolution|SSL connect/i", (string) $curlError) === 1;
    }
    private function sleepBeforeRetry($attempt, $deadline)
    {
        $backoff = 250000 * (int) pow(2, max(0, (int) $attempt));
        $jitter = function_exists("mt_rand") ? mt_rand(0, 125000) : 0;
        usleep((int) min(max(0, ($deadline - microtime(true) - 0.1) * 1000000), 1800000, $backoff + $jitter));
    }
    protected function logApiCall(array $result, $force = false)
    {
        if(!function_exists("logModuleCall")) {
            return;
        }

        $response = $result["response"];
        $decoded = null;
        $invalidJson = false;
        if(is_string($response) && $response !== "") {
            $decoded = json_decode($response, true);
            $invalidJson = json_last_error() !== JSON_ERROR_NONE;
        }
        $isFailure = (int) $result["curl_errno"] !== 0
            || $response === false
            || $response === ""
            || (int) $result["response_code"] >= 400
            || $invalidJson
            || (is_array($decoded) && isset($decoded["result"]) && $decoded["result"] === "error");
        $path = parse_url($result["url"], PHP_URL_PATH);
        // WHMCS still controls persistence. PTR decoding errors can follow HTTP 200.
        if(!$this->debugLogging && !$isFailure && !$force && $path !== '/vm/rdns/get') {
            return;
        }

        // Retain timing, response shape and provider codes, never headers or payload values.
        try {
            $route = preg_replace('~^(/(?:vm/(?:info|listing)|tag/listing))/.*$~', '$1/{id}', (string) $path);
            $report = ResponseDiagnostics::transport($result);
            if (isset($report['provider_code'])) {
                $report['error'] = ['code' => (int) $report['provider_code']];
            }
            logModuleCall("OneCloud", "API " . $result["method"] . " " . $route,
                ['attempts' => (int) $result['attempts']], $report);
        } catch (\Throwable $e) {
            // Diagnostics must not turn an accepted provider operation into a failure.
        }
    }
}
class OneCloud extends OneCloudClient
{
    protected $ApiKey = "";
    protected $ClientKey = "";
    private static $addonSettingsCache = null;
    private $diagnosticsEnabled = false;
    private $lastResponseDiagnostics = [];

    public function __construct($verbose = false, ?array $credentials = null)
    {
        $credentials = $credentials ?? Accounts::credentials('legacy');
        $url = $credentials ? Accounts::validateBaseUrl($credentials['base_url'] ?? '') : 'https://api.oneprovider.com/';
        $this->ApiKey = $credentials ? (string) $credentials['api_key'] : (string) self::addonSetting('ApiKey');
        $this->ClientKey = $credentials ? (string) $credentials['client_key'] : (string) self::addonSetting('ClientKey');

        parent::__construct($url, $verbose);

        if(self::addonSetting("PreferIpv4", "on") !== "off" && defined("CURLOPT_IPRESOLVE") && defined("CURL_IPRESOLVE_V4")) {
            $this->setCurlOption(CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        }

        if($this->ApiKey !== "") {
            $this->setHttpHeader("Api-Key", $this->ApiKey);
        }

        if($this->ClientKey !== "") {
            $this->setHttpHeader("Client-Key", $this->ClientKey);
        }

        $apiDebug = self::addonSetting("ApiDebug", "") === "on";
        $this->setDebugLogging($apiDebug);
        if($apiDebug) {
            $this->setHttpHeader("X-Pretty-JSON", "1");
        }

        $this->setHttpHeader("Accept", "application/json");
        $this->setHttpHeader("Expect", "");
        $this->setHttpHeader("User-Agent", "OneApi/1.0 WHMCS-OneCloud/1.0");
    }
    protected function executeRequest()
    {
        $result = parent::executeRequest();

        if ($this->diagnosticsEnabled) {
            $this->lastResponseDiagnostics = ResponseDiagnostics::transport($result);
        }

        if($result["curl_errno"] !== 0 || $result["response"] === false) {
            return $this->apiError($this->transportErrorMessage($result), $result);
        }

        if((int) $result["response_code"] === 401 || (int) $result["response_code"] === 403) {
            return $this->apiError("OneProvider rejected the configured API credentials.", $result);
        }

        if((int) $result["response_code"] === 429) {
            return $this->apiError("OneProvider API rate limit reached. Please retry shortly.", $result);
        }

        $raw = (string) $result["response"];
        if($raw === "") {
            return $this->apiError("OneProvider returned an empty API response.", $result);
        }

        $response = json_decode($raw, true);
        if(json_last_error() !== JSON_ERROR_NONE || !is_array($response)) {
            return $this->apiError("OneProvider returned invalid JSON: " . json_last_error_msg(), $result);
        }

        $ptrRead = $result['method'] === 'POST' && parse_url($result['url'], PHP_URL_PATH) === '/vm/rdns/get';
        $ptrError = is_array($response['error'] ?? null) ? $response['error'] : [];
        // The provider reports an absent PTR as HTTP 200 with an error-only code 42 envelope.
        if ($ptrRead && (int) $result['response_code'] === 200
            && (!array_key_exists('result', $response) || $response['result'] === 'error')
            && !array_key_exists('response', $response)
            && in_array($ptrError['code'] ?? null, [42, '42'], true)
            && is_string($ptrError['message'] ?? null) && trim($ptrError['message']) === 'No rDNS records found.') {
            if ($this->diagnosticsEnabled) {
                $this->lastResponseDiagnostics['normalization'] = 'rdns_empty_code_42';
            }
            return ['result' => 'success', 'response' => []];
        }
        if (!array_key_exists('result', $response) && !empty($ptrError)) {
            $response['result'] = 'error';
        }
        // The documented PTR-add acknowledgement is a string, not an object.
        if ($result['method'] === 'POST' && parse_url($result['url'], PHP_URL_PATH) === '/vm/rdns/add'
            && ($response['result'] ?? '') === 'success' && ($response['response'] ?? null) === 'Reverse DNS added') {
            $response['response'] = ['message' => 'Reverse DNS added'];
        }
        $ptrString = $ptrRead && ($response['result'] ?? '') === 'success' && is_string($response['response'] ?? null);
        if (!in_array($response['result'] ?? null, ['success', 'error'], true)
            || (isset($response['response']) && !is_array($response['response']) && !$ptrString)
            || (isset($response['error']) && !is_array($response['error']))
            || (($response['result'] ?? '') === 'success' && !empty($response['error']))) {
            $this->logApiCall($result, true);
            return $this->apiError('OneProvider returned an invalid response envelope.', $result);
        }
        unset($response['error']['not_sent']);

        if ($response['result'] === 'success' && is_array($response['response'] ?? null)
            && ((isset($response['response']['result']) && $response['response']['result'] !== 'success') || !empty($response['response']['error']))) {
            return $this->apiError($response['response']['message'] ?? 'OneProvider rejected this operation.', $result);
        }
        if ($response['result'] === 'success' && $result['method'] === 'POST' && parse_url($result['url'], PHP_URL_PATH) === '/vm/destroy') {
            $payload = $response['response'] ?? [];
            if (!is_array($payload) || array_key_exists('bandwidthOverusageCost', $payload) || array_key_exists('additionalHoursForCharge', $payload)
                || !is_string($payload['message'] ?? null) || trim($payload['message']) !== 'Virtual server destroyed') {
                return $this->apiError('VM deletion was not confirmed. Review bandwidth overage in OneProvider; no extra charge was authorized.', $result);
            }
        }

        if(isset($response["result"]) && $response["result"] === "error" && empty($response["error"]["message"]) && isset($response["response"]["message"])) {
            $response["error"]["message"] = $this->safeErrorMessage($response["response"]["message"]);
        }

        if((int) $result["response_code"] < 200 || (int) $result["response_code"] >= 300) {
            $message = isset($response["error"]["message"]) ? $response["error"]["message"] : (isset($response["response"]["message"]) ? $response["response"]["message"] : "OneProvider API returned HTTP " . $result["response_code"]);
            return $this->apiError($message, $result);
        }

        if ($response['result'] === 'error') {
            // Replay decisions must use cURL metadata, never fields supplied in the JSON body.
            $response['error']['http_code'] = (int) $result['response_code'];
            $response['error']['retry_after'] = (int) $result['retry_after'];
            $response['error']['message'] = $this->safeErrorMessage($response['error']['message'] ?? 'OneProvider rejected this request.');
        }

        return $response;
    }
    public function cacheScope()
    {
        return hash('sha256', $this->baseUrl . "\0" . $this->ApiKey . "\0" . $this->ClientKey);
    }
    public function enableResponseDiagnostics()
    {
        $this->diagnosticsEnabled = true;
    }
    public function responseDiagnostics()
    {
        return $this->lastResponseDiagnostics;
    }
    private function apiError($message, array $transport)
    {
        $httpCode = (int) $transport['response_code'];
        $message = $this->safeErrorMessage($message);
        if(function_exists("logActivity") && self::addonSetting("ApiDebug", "") === "on") {
            try { logActivity("OneCloud API request failed (HTTP " . $httpCode . ")."); } catch (\Throwable $e) { /* Best-effort diagnostics. */ }
        }

        return [
            "result" => "error",
            "response" => ["message" => $message],
            "error" => ["message" => $message, "http_code" => $httpCode,
                'retry_after' => max($httpCode === 429 ? 5 : 0, (int) $transport['retry_after']),
                'not_sent' => $transport['attempts'] === 0],
        ];
    }
    private function safeErrorMessage($message)
    {
        if(!is_scalar($message) || trim((string) $message) === "") {
            return "OneProvider API request failed.";
        }

        $message = preg_replace("/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/", " ", trim((string) $message));
        foreach (array_merge([$this->ApiKey, $this->ClientKey], $this->requestSecrets) as $secret) {
            if ($secret !== '') { $message = str_replace($secret, '[redacted]', $message); }
        }
        return substr(Runtime::redactText($message), 0, 500);
    }
    private function transportErrorMessage(array $result)
    {
        $error = isset($result["curl_error"]) ? (string) $result["curl_error"] : "";
        $attempts = isset($result["attempts"]) ? (int) $result["attempts"] : 1;

        if(preg_match("/HTTP\\/?2|stream.*closed|transfer closed|connection.*reset|empty reply|SSL read/i", $error)) {
            return "OneProvider API connection was interrupted after " . max(1, $attempts) . " attempt(s). Please try again in a moment.";
        }

        if($error !== "") {
            return "OneProvider API is temporarily unreachable after " . max(1, $attempts) . " attempt(s).";
        }

        return "OneProvider API is temporarily unreachable. Please try again in a moment.";
    }
    public static function addonSetting($setting, $default = "")
    {
        if(self::$addonSettingsCache === null) {
            self::$addonSettingsCache = [];
            $rows = \WHMCS\Database\Capsule::table("tbladdonmodules")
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
    private static function localOpenSourceLicenseResults()
    {
        return [
            "status" => "Active",
            "message" => "Open-source mode is active. Vendor license verification is disabled.",
            "productname" => "OneCloud",
            "registeredname" => "Open Source Installation",
            "companyname" => "",
            "billingcycle" => "Open Source",
            "regdate" => date("Y-m-d"),
            "nextduedate" => "",
            "lastcheck" => date("Y-m-d"),
            "nextcheckdate" => "",
            "validdomain" => "local",
            "validip" => isset($_SERVER["SERVER_ADDR"]) && filter_var($_SERVER["SERVER_ADDR"], FILTER_VALIDATE_IP) ? (string) $_SERVER["SERVER_ADDR"] : "",
            "validdirectory" => defined("ROOTDIR") ? ROOTDIR : dirname(__DIR__),
            "addons" => [],
            "configoptions" => [],
            "customfields" => [],
            "localkey" => "",
            "remotecheck" => false,
        ];
    }
    public function OneCloud_LicenseCheck()
    {
        return "Active";
    }
    public function Get_OneCloudLicenseCheck()
    {
        return ["results" => self::localOpenSourceLicenseResults()];
    }
    public static function OneCloud_Lcheck($licensekey, $modver, $envdetails, $localkey = "")
    {
        return self::localOpenSourceLicenseResults();
    }
    public function generateconfigoption($optname, $descname, $id, $data, $monthly)
    {
        if(function_exists("logActivity")) {
            logActivity("OneCloud legacy generateconfigoption() skipped. Location sync is handled by OneCloudSync only.");
        }
        return false;
    }
    public function GetVMInformation($VMID)
    {
        return $this->get($this->baseUrl . "/vm/info/" . rawurlencode((string) $VMID));
    }
    public function BootVM($VMID)
    {
        return $this->post($this->baseUrl . "/vm/boot", ["vm_id" => $VMID]);
    }
    public function RebootVM($VMID)
    {
        return $this->post($this->baseUrl . "/vm/reboot", ["vm_id" => $VMID]);
    }
    public function ShutdownVM($VMID)
    {
        return $this->post($this->baseUrl . "/vm/shutdown", ["vm_id" => $VMID]);
    }
    public function GetVNCVM($VMID)
    {
        return $this->post($this->baseUrl . "/vm/vnc", ["vm_id" => $VMID]);
    }
    public function ChangeVNCPassVM($VMID)
    {
        $password = $this->randomPassword(8, 1, "lower_case,upper_case,numbers");
        return $this->post($this->baseUrl . "/vm/vnc/password", ["vm_id" => $VMID, "password" => $password]);
    }
    public function ChangeVMHostname($VMID, $hostname)
    {
        return $this->post($this->baseUrl . "/vm/hostname", ["vm_id" => $VMID, "hostname" => $hostname]);
    }
    public function GetTemplates()
    {
        return $this->formatTemplates($this->GetTemplatesResponse());
    }
    public function formatTemplates(array $Templates)
    {
        $OSList = [];
        if(($Templates['result'] ?? '') !== 'success' || empty($Templates["response"]) || !is_array($Templates["response"])) {
            return $OSList;
        }
        $rows = $Templates['response']['templates'] ?? $Templates['response'];
        if (!is_array($rows)) { return $OSList; }
        foreach (array_slice($rows, 0, 500) as $Template) {
            if(!is_array($Template)) {
                continue;
            }
            $templateId = isset($Template["id"]) && (is_string($Template["id"]) || is_int($Template["id"]))
                ? trim((string) $Template["id"])
                : "";
            $templateName = isset($Template["name"]) && is_scalar($Template["name"])
                ? substr(trim((string) $Template["name"]), 0, 255)
                : "";
            if($templateId === "" || strlen($templateId) > 120 || $templateName === "" || !preg_match("/^[a-zA-Z0-9_.:-]+$/D", $templateId)) {
                continue;
            }
            $OSList[] = [
                "TemplateID" => $templateId,
                "TemplateName" => $templateName,
                "TemplateSize" => isset($Template["size"]) && is_scalar($Template["size"]) ? substr((string) $Template["size"], 0, 80) : "",
                "TemplatePrefix" => isset($Template["display"]) && is_array($Template["display"]) && isset($Template["display"]["name"]) && is_scalar($Template["display"]["name"]) ? substr((string) $Template["display"]["name"], 0, 160) : "",
            ];
            if (is_string($Template['architecture'] ?? null)) { $OSList[count($OSList) - 1]['architecture'] = substr($Template['architecture'], 0, 30); }
        }
        return $OSList;
    }
    public function GetTemplatesResponse()
    {
        return $this->get($this->baseUrl . "/vm/templates");
    }
    public function Templates()
    {
        return $this->GetTemplates();
    }
    public function ReinstallVM($VMID, $OSTemplate)
    {
        return $this->post($this->baseUrl . "/vm/reinstall", ["vm_id" => $VMID, "template" => $OSTemplate]);
    }
    public function DelAddonVM($VMID, $addonid)
    {
        return $this->post($this->baseUrl . "/vm/addon/remove", ["vm_id" => $VMID, "addon_id" => $addonid]);
    }
    public function MountISOVM($VMID, $ISO)
    {
        return $this->post($this->baseUrl . "/vm/mountiso", ["vm_id" => $VMID, "iso" => $ISO]);
    }
    public function UnMountISOVM($VMID)
    {
        return $this->post($this->baseUrl . "/vm/unmountiso", ["vm_id" => $VMID]);
    }
    public function ChangeBootOrderVM($VMID, $bootorder)
    {
        return $this->post($this->baseUrl . "/vm/bootorder", ["vm_id" => $VMID, "bootorder" => $bootorder]);
    }
    public function TurnPAEOnOffVM($VMID, $pae)
    {
        return $this->post($this->baseUrl . "/vm/pae", ["vm_id" => $VMID, "pae" => $pae]);
    }
    public function GetLocation()
    {
        return $this->get($this->baseUrl . "/vm/locations");
    }
    public function GetSizes()
    {
        return $this->get($this->baseUrl . "/vm/sizes");
    }
    public function VMDestroy($VMID)
    {
        return $this->post($this->baseUrl . "/vm/destroy", ["vm_id" => $VMID]);
    }
    public function CreateVM($location_id, $instance_size, $template, $hostname, $project_uuid, $password = "", ?array $addons = null)
    {
        $data = ["location_id" => $location_id, "instance_size" => $instance_size, "template" => $template, "hostname" => $hostname, "project_uuid" => $project_uuid];
        if ($addons !== null) {
            if (count($addons) > 2 || count(array_unique($addons, SORT_REGULAR)) !== count($addons)
                || array_filter($addons, function ($id) { return !is_string($id) || !preg_match('/^[a-zA-Z0-9_.:-]{1,120}$/D', $id); })) {
                throw new \InvalidArgumentException('Invalid verified network addons.');
            }
            $data['addons'] = $addons;
        }
        if($password !== "") {
            throw new \InvalidArgumentException('Creation passwords are assigned by OneProvider; use the password endpoint after provisioning.');
        }
        return $this->post($this->baseUrl . "/vm/create", $data);
    }
    public function getCustomImageList()
    {
        return $this->get($this->baseUrl . "/vm/images/list");
    }
    public function GetcuStomTemplates()
    {
        $Templates = $this->getCustomImageList();
        $OSList = [];
        $images = isset($Templates["response"]["images"]) && is_array($Templates["response"]["images"])
            ? array_slice($Templates["response"]["images"], 0, 500)
            : [];
        foreach ($images as $Template) {
            if(!is_array($Template)) {
                continue;
            }
            $templateId = isset($Template["id"]) && is_scalar($Template["id"]) ? substr(trim((string) $Template["id"]), 0, 120) : "";
            $templateName = isset($Template["name"]) && is_scalar($Template["name"]) ? substr(trim((string) $Template["name"]), 0, 255) : "";
            if($templateId === "" || $templateName === "" || !preg_match("/^[a-zA-Z0-9_.:-]+$/", $templateId)) {
                continue;
            }
            $OSList[] = [
                "TemplateID" => $templateId,
                "TemplateName" => $templateName,
                "TemplateSize" => isset($Template["size"]) && is_scalar($Template["size"]) ? substr((string) $Template["size"], 0, 80) : "",
                "TemplatePrefix" => isset($Template["os"]) && is_array($Template["os"]) && isset($Template["os"]["display"]) && is_scalar($Template["os"]["display"]) ? substr((string) $Template["os"]["display"], 0, 160) : "",
            ];
        }
        return $OSList;
    }
    public function ChangePassVM($VMID, $password)
    {
        $payload = ["vm_id" => $VMID, "password" => $password];
        return $this->post($this->baseUrl . "/vm/password", $payload);
    }
    public function SSHKeyNew($keyName, $keyValue)
    {
        return $this->post($this->baseUrl . "/vm/sshkey/new", ["key_name" => $keyName, "key_value" => $keyValue]);
    }
    public function SSHKeyEdit($keyId, $keyName, $keyValue)
    {
        return $this->post($this->baseUrl . "/vm/sshkey/edit", ["key_name" => $keyName, "key_value" => $keyValue, "ssh_key" => $keyId]);
    }
    public function SSHKeyDelete($keyId)
    {
        return $this->post($this->baseUrl . "/vm/sshkey/delete", ["ssh_key" => $keyId]);
    }
    public function SSHKeyLists()
    {
        return $this->get($this->baseUrl . "/vm/sshkeys/list");
    }
    public function ReadAccountResource($resource, $project = '', array $filters = [])
    {
        $paths = ['projects' => '/vm/project/list', 'invoices' => '/invoices', 'abuses' => '/abuses'];
        if ($resource === 'tags' && is_string($project) && preg_match('/^[a-zA-Z0-9_.:-]{1,120}$/D', $project)) {
            return $this->get($this->baseUrl . '/tag/listing/' . rawurlencode($project));
        }
        if (!isset($paths[$resource])) { throw new \InvalidArgumentException('Unsupported account resource.'); }
        $query = [];
        if ($resource === 'invoices') {
            $query = ['page' => max(1, min(100000, (int) ($filters['page'] ?? 1))), 'limit' => 25];
            $status = $filters['status'] ?? '';
            if (!in_array($status, ['', 'Paid', 'Unpaid', 'Cancelled'], true)) {
                throw new \InvalidArgumentException('Invalid invoice status.');
            }
            if ($status !== '') { $query['status'] = $status; }
        }
        return $this->get($this->baseUrl . $paths[$resource] . ($query ? '?' . http_build_query($query) : ''));
    }
    public function VMRestorefromImage($VMID, $ImageID)
    {
        return $this->post($this->baseUrl . "/vm/restore", ["vm_id" => $VMID, "image" => $ImageID]);
    }
    public function PowerOffVM($VMID)
    {
        return $this->post($this->baseUrl . "/vm/poweroff", ["vm_id" => $VMID]);
    }
    public function EnableRescueVM($VMID, $password)
    {
        if (!is_string($password) || strlen($password) < 12 || strlen($password) > 128 || preg_match('/[\x00-\x1F\x7F]/', $password)) {
            throw new \InvalidArgumentException('A rescue password of 12 to 128 characters is required.');
        }
        return $this->post($this->baseUrl . "/vm/rescue/enable", ["vm_id" => $VMID, "password" => $password]);
    }
    public function DisableRescueVM($VMID)
    {
        return $this->post($this->baseUrl . "/vm/rescue/disable", ["vm_id" => $VMID]);
    }
    public function EnableIpv6VM($VMID)
    {
        return $this->post($this->baseUrl . "/vm/ipv6/enable", ["vm_id" => $VMID]);
    }
    public function ReverseDnsGet($ip)
    {
        return $this->post($this->baseUrl . "/vm/rdns/get", ["ip" => $ip]);
    }
    public function ReverseDnsAdd($ip, $hostname)
    {
        return $this->post($this->baseUrl . "/vm/rdns/add", ["ip" => $ip, "domain" => $hostname]);
    }
    public function ReverseDnsEdit($ip, $hostname)
    {
        return $this->post($this->baseUrl . "/vm/rdns/edit", ["ip" => $ip, "domain" => $hostname]);
    }
    public function ReverseDnsDelete($ip)
    {
        return $this->post($this->baseUrl . "/vm/rdns/delete", ["ip" => $ip]);
    }
    public function ImageRename($imageId, $imageName)
    {
        return $this->post($this->baseUrl . "/vm/image/rename", ["image" => $imageId, "new_name" => $imageName]);
    }
    public function ImageDelete($imageId)
    {
        return $this->post($this->baseUrl . "/vm/image/delete", ["image" => $imageId]);
    }
    public function ImageCreate($VMID)
    {
        return $this->post($this->baseUrl . "/vm/image/create", ["vm_id" => $VMID]);
    }
    public function BandwidthSuspendToggle($VMID, $toggleTo)
    {
        return $this->post($this->baseUrl . "/vm/bandwidth/suspend", ["vm_id" => $VMID, "toggle_to" => $toggleTo]);
    }
    public function ProjectLists()
    {
        $response = $this->ProjectListsResponse();
        return ($response['result'] ?? '') === 'success' && isset($response["response"]["projects"]) && is_array($response["response"]["projects"]) ? $response["response"]["projects"] : [];
    }
    public function ProjectListsResponse()
    {
        return $this->get($this->baseUrl . "/vm/project/list");
    }
    public function vmsByProject($projectUUId)
    {
        $response = $this->vmsByProjectResponse($projectUUId);
        return isset($response["response"]) && is_array($response["response"]) ? $response["response"] : [];
    }
    public function vmsByProjectResponse($projectUUId)
    {
        return $this->get($this->baseUrl . "/vm/listing/" . rawurlencode($projectUUId));
    }
    public function onecloud_OS_Match($OS)
    {
        $OS = is_scalar($OS) ? (string) $OS : "";
        static $platforms = ["/CentOS/" => "centos", "/Arch Linux/" => "archlinux", "/Fedora/" => "fedora", "/openSUSE|Suse/" => "suse", "/Nextcloud/" => "nextcloud", "/LAMP/" => "lamp", "/Debian/" => "debian", "/Ubuntu/" => "ubuntu", "/cPanel/" => "cpanel", "/Plesk/" => "plesk", "/Windows/" => "windows", "/Alma/" => "almalinux", "/Rocky/" => "rockylinux", "/FreeBSD/" => "freebsd", "/Scientific/" => "scientific", "/Docker/" => "docker", "/Webuzo/" => "webuzo", "/Openvpn/" => "openvpn"];
        foreach ($platforms as $pattern => $platform) {
            if(preg_match($pattern, $OS)) {
                return $platform;
            }
        }
        return "other";
    }
    public function formatSizeGBMB($GB)
    {
        return is_numeric($GB) && is_finite((float) $GB) ? round((float) $GB * 1024) : 0;
    }
    public function randomPassword($length, $count, $characters)
    {
        $symbols = [
            "lower_case" => "abcdefghijklmnopqrstuvwxyz",
            "upper_case" => "ABCDEFGHIJKLMNOPQRSTUVWXYZ",
            "numbers" => "1234567890",
        ];
        $selected = [];
        foreach (explode(",", is_scalar($characters) ? (string) $characters : "") as $value) {
            if(isset($symbols[$value])) {
                $selected[$value] = $symbols[$value];
            }
        }
        if(!$selected) {
            $selected = $symbols;
        }

        $usedSymbols = implode("", $selected);
        $length = max(8, min(128, (int) $length));
        $count = max(1, min(10, (int) $count));
        $symbolsLength = strlen($usedSymbols) - 1;
        $passwords = "";
        for ($p = 0; $p < $count; $p++) {
            $passwordCharacters = [];
            foreach ($selected as $characterSet) {
                $passwordCharacters[] = $characterSet[random_int(0, strlen($characterSet) - 1)];
            }
            while (count($passwordCharacters) < $length) {
                $passwordCharacters[] = $usedSymbols[random_int(0, $symbolsLength)];
            }
            for ($i = count($passwordCharacters) - 1; $i > 0; $i--) {
                $swapIndex = random_int(0, $i);
                $temporary = $passwordCharacters[$i];
                $passwordCharacters[$i] = $passwordCharacters[$swapIndex];
                $passwordCharacters[$swapIndex] = $temporary;
            }
            $passwords = implode("", $passwordCharacters);
        }
        return $passwords;
    }
    public function OneCloud_Log($action, $params, $request, $response)
    {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $safeAction = is_string($action) ? substr(preg_replace('/[^a-zA-Z0-9 _-]/', '', $action), 0, 100) : 'OneCloud action';
        try {
            logModuleCall("OneCloud", $safeAction, ['service_id' => $serviceId], ResponseDiagnostics::response($response));
        } catch (\Throwable $e) {
            // Logging is best-effort; never ask the caller to repeat an accepted operation.
        }
    }
}
