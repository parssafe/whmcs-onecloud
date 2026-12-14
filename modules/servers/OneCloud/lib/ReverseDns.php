<?php

namespace WHMCS\Module\Server\OneCloud;

if (!defined('WHMCS')) {
    exit;
}

final class ReverseDns
{
    public static function addresses(array $info)
    {
        if (!\OneCloud_hasUsableVmInfo($info)) {
            throw new \RuntimeException('Current VM addresses are unavailable.');
        }
        $addresses = [];
        foreach ($info['response']['ips'] ?? [] as $row) {
            if (is_array($row)) {
                $addresses[] = $row['ip'] ?? '';
            }
        }
        $addresses[] = $info['response']['server_info']['ipaddress'] ?? '';
        return array_values(array_unique(array_filter($addresses, function ($ip) {
            return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        })));
    }

    public static function authorize(array $info, $ip)
    {
        if (in_array($info['_onecloud_cache_status'] ?? '', ['stale', 'local', 'missing'], true)
            || !is_string($ip) || !in_array($ip, self::addresses($info), true)) {
            throw new \RuntimeException('The IPv4 address could not be verified for this VM.');
        }
    }

    public static function read($api, array $info)
    {
        $records = [];
        $resolved = [];
        $failures = [];
        $partial = in_array($info['_onecloud_cache_status'] ?? '', ['stale', 'local', 'missing'], true);
        $addresses = self::addresses($info);
        if (count($addresses) > 32) {
            $partial = true;
        }
        foreach (array_slice($addresses, 0, 32) as $ip) {
            $response = null;
            try {
                $response = $api->ReverseDnsGet($ip);
                if (!\OneCloud_isApiSuccess($response) || !array_key_exists('response', $response)) {
                    $http = (int) ($response['error']['http_code'] ?? 0);
                    $failures[] = in_array($http, [401, 403], true) ? 'authorization' : ($http === 429 ? 'rate_limit' : 'provider');
                    throw new \RuntimeException('Reverse DNS read failed.');
                }
                $records = array_merge($records, self::normalize($response['response'], $ip));
                $resolved[] = $ip;
            } catch (\Throwable $error) {
                $partial = true;
                if (\OneCloud_isApiSuccess($response ?? [])) {
                    $failures[] = 'response_format';
                } elseif ($response === null) {
                    $failures[] = 'provider';
                }
            }
        }
        return ['status' => 'success', 'records' => $records, 'partial' => $partial,
            'addresses' => $addresses, 'resolved_ips' => $resolved, 'failures' => array_values(array_unique($failures)), 'cache' => $info['_onecloud_cache_status'] ?? 'live'];
    }

    public static function normalize($payload, $ip, $depth = 0)
    {
        if ($depth > 5) {
            throw new \RuntimeException('Reverse DNS response nesting exceeded.');
        }
        if ($payload === [] || $payload === '' || $payload === null) {
            return [];
        }
        if (is_array($payload) && array_key_exists('ip', $payload) && $payload['ip'] !== $ip) {
            throw new \RuntimeException('Unexpected reverse DNS address.');
        }
        if (is_array($payload)) {
            // Live OneCloud replies wrap a PTR in record.content with its owning IP.
            if (array_key_exists('record', $payload)) {
                $record = $payload['record'];
                if (!is_array($record) || ($record['ip'] ?? null) !== $ip || !array_key_exists('content', $record)) {
                    throw new \RuntimeException('Unverified reverse DNS record identity.');
                }
                return self::normalize($record['content'], $ip, $depth + 1);
            }
            // Only explicit PTR containers are accepted; provider messages are never hostnames.
            foreach (['records', 'reverse_dns', 'ptr', $ip] as $key) {
                if (array_key_exists($key, $payload)) {
                    return self::normalize($payload[$key], $ip, $depth + 1);
                }
            }
        }
        if (is_array($payload) && array_is_list($payload)) {
            if (count($payload) > 32) {
                throw new \RuntimeException('Reverse DNS response contains too many records.');
            }
            $records = [];
            foreach ($payload as $row) {
                $records = array_merge($records, self::normalize($row, $ip, $depth + 1));
            }
            return $records;
        }
        $hostname = is_string($payload) ? $payload : null;
        if (is_array($payload)) {
            foreach (['domain', 'hostname', 'value', 'rdns'] as $key) {
                if (array_key_exists($key, $payload)) {
                    return self::normalize($payload[$key], $ip, $depth + 1);
                }
            }
        }
        if (!is_string($hostname) || !\OneCloud_isValidHostname(rtrim($hostname, '.'))) {
            throw new \RuntimeException('Unrecognized reverse DNS response.');
        }
        // The provider edits/deletes PTR records by IP, not by a record ID.
        return [['id' => $ip, 'ip' => $ip, 'hostname' => $hostname]];
    }
}
