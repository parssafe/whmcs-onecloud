<?php

namespace WHMCS\Module\Server\OneCloud;

if (!defined('WHMCS')) {
    exit;
}
require_once __DIR__ . '/PhpConsoleRelay.php';

final class ConsoleSession
{
    private static function configuration()
    {
        return [
            'origin' => rtrim((string) (defined('ONECLOUD_CONSOLE_ORIGIN') ? constant('ONECLOUD_CONSOLE_ORIGIN') : getenv('ONECLOUD_CONSOLE_ORIGIN')), '/'),
            'secret' => (string) (defined('ONECLOUD_BRIDGE_SECRET') ? constant('ONECLOUD_BRIDGE_SECRET') : getenv('ONECLOUD_BRIDGE_SECRET')),
            'site' => parse_url(rtrim((string) ($GLOBALS['CONFIG']['SystemURL'] ?? ''), '/')),
        ];
    }

    public static function configurationStatus()
    {
        $config = self::configuration();
        return [
            'bridge_origin_valid' => (bool) preg_match('#^https://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?$#D', $config['origin']),
            'bridge_secret_valid' => strlen($config['secret']) >= 48,
            'whmcs_https' => ($config['site']['scheme'] ?? '') === 'https' && !empty($config['site']['host']),
        ];
    }

    public static function transportStatus()
    {
        $config = self::configuration();
        return self::configurationStatus() + [
            'selected_transport' => $config['origin'] !== '' || $config['secret'] !== '' ? 'websocket_bridge' : 'php_http',
            'php_network_crypto_available' => PhpConsoleRelay::available(),
            'host_concurrency_and_outbound_tcp' => 'not_tested',
        ];
    }

    public static function secureRequest()
    {
        // Do not trust a client-supplied X-Forwarded-Proto header.
        return self::configurationStatus()['whmcs_https'] && (PHP_SAPI === 'cli'
            || strtolower((string) ($_SERVER['HTTPS'] ?? '')) === 'on'
            || (string) ($_SERVER['HTTPS'] ?? '') === '1' || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);
    }

    public static function create($api, array $params, $vmId)
    {
        $config = self::configuration();
        $origin = $config['origin'];
        $secret = $config['secret'];
        $siteParts = $config['site'];
        $bridge = $origin !== '' || $secret !== '';
        $checks = self::configurationStatus();
        if (!self::secureRequest() || ($bridge && in_array(false, $checks, true))) {
            return ['status' => 'unavailable', 'code' => 'console_configuration', 'message' => ServicePanel::strings()['consoleNotConfigured']];
        }
        if (!$bridge && !PhpConsoleRelay::available()) {
            return ['status' => 'unavailable', 'code' => 'console_php_unavailable', 'message' => ServicePanel::strings()['consolePhpUnavailable']];
        }
        $browserOrigin = 'https://' . $siteParts['host'] . (isset($siteParts['port']) ? ':' . $siteParts['port'] : '');
        ['host' => $host, 'port' => $port, 'password' => $password] = self::credentials($api, $vmId);
        if (!$bridge) {
            try {
                $ticket = PhpConsoleRelay::issue($params, $vmId, $host, $port);
            } catch (\Throwable $e) {
                return ['status' => 'unavailable', 'code' => 'console_php_unavailable', 'message' => ServicePanel::strings()['consolePhpUnavailable']];
            }
            Runtime::audit((int) $params['serviceid'], 'ConsoleSession', 'php_issued');
            return ['status' => 'success', 'transport' => 'php', 'ticket' => $ticket, 'password' => $password];
        }
        $curl = curl_init($origin . '/sessions');
        try {
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode(['host' => $host, 'port' => $port, 'password' => $password,
                    'service' => (int) $params['serviceid'], 'actor' => !empty($_SESSION['adminid']) ? 'admin:' . (int) $_SESSION['adminid'] : 'client:' . (int) ($_SESSION['uid'] ?? 0),
                    'origin' => $browserOrigin], JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $secret],
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 5]);
            $body = curl_exec($curl);
            if (curl_errno($curl) || curl_getinfo($curl, CURLINFO_HTTP_CODE) !== 200) {
                throw new \RuntimeException('Console bridge is unavailable or its target allowlist needs updating.');
            }
            $session = json_decode((string) $body, true);
            if (!is_string($session['ticket'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $session['ticket'])) {
                throw new \RuntimeException('Invalid console bridge response.');
            }
            Runtime::audit((int) $params['serviceid'], 'ConsoleSession', 'issued');
            return ['status' => 'success', 'ticket' => $session['ticket'], 'url' => 'wss://' . substr($origin, 8) . '/websockify'];
        } finally {
            curl_close($curl);
        }
    }

    public static function external($api, array $params, $vmId)
    {
        if (!self::secureRequest()) {
            throw new \RuntimeException('HTTPS is required for console access.');
        }
        $credentials = self::credentials($api, $vmId);
        Runtime::audit((int) $params['serviceid'], 'ConsoleExternal', 'requested');
        return ['status' => 'success'] + $credentials;
    }

    private static function credentials($api, $vmId)
    {
        $result = $api->GetVNCVM($vmId);
        if (!\OneCloud_isApiSuccess($result)) {
            throw new \RuntimeException(\OneCloud_apiMessage($result));
        }
        $info = $result['response'] ?? [];
        $host = $info['vncip'] ?? '';
        $port = filter_var($info['vncport'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $password = \OneCloud_extractCredentialValue($info, ['vncpassword']);
        if (!is_string($host) || !filter_var($host, FILTER_VALIDATE_IP) || !$port || $password === '') {
            throw new \RuntimeException('The provider did not return valid console credentials.');
        }
        return ['host' => $host, 'port' => (int) $port, 'password' => $password];
    }
}
