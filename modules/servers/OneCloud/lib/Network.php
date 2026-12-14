<?php
namespace WHMCS\Module\Server\OneCloud;
require_once __DIR__ . '/shared/NativeNetwork.php';

final class Network
{
    public static function addresses(array $payload)
    {
        $info = $payload['server_info'] ?? $payload;
        $ips = [$info['ipaddress'] ?? $info['ip_address'] ?? $info['ip'] ?? ''];
        foreach (is_array($payload['ips'] ?? null) ? $payload['ips'] : [] as $ip) { $ips[] = is_array($ip) ? ($ip['ip'] ?? '') : $ip; }
        return $ips;
    }
    public static function sync($sid, array $payload)
    {
        self::save($sid, self::addresses($payload));
    }
    public static function save($sid, array $addresses) { \WhmcsProviderNativeNetworkV1::sync($sid, 'OneCloud', $addresses); }
}
