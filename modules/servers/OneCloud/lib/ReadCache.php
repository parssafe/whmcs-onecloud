<?php

namespace WHMCS\Module\Server\OneCloud;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit;
}

/** Single-flight reads with bounded stale fallback. Never used for mutations. */
final class ReadCache
{
    public static function get($key, callable $fetch, callable $valid, $ttl, $staleTtl, $cacheOnly = false, $requireFresh = false, $allowUncachedCatalog = false)
    {
        $read = self::read($key);
        $entry = $read['entry'];
        if (is_array($entry['data'] ?? null) && !$valid($entry['data'])) {
            $entry = [];
        }
        $cached = self::cached($entry, $valid);
        if (!$requireFresh && $cached && ($cacheOnly || $cached['cache'] === 'fresh')) {
            return $cached;
        }
        if ($cacheOnly) {
            return self::unavailable();
        }
        if (($entry['retry_at'] ?? 0) > time()) {
            return self::fallback($cached, $entry, $requireFresh);
        }

        $lock = '';
        try {
            $lock = Runtime::lock('read.' . $key);
            if ($lock === '') {
                // A competing reader must not publish a negative cache entry.
                return self::fallback(self::cached(self::read($key)['entry'], $valid), ['retry_at' => time() + 2], $requireFresh);
            }
            $read = self::read($key);
            $entry = $read['entry'];
            if (is_array($entry['data'] ?? null) && !$valid($entry['data'])) {
                $entry = [];
            }
            $cached = self::cached($entry, $valid);
            if (!$requireFresh && $cached && $cached['cache'] === 'fresh') {
                return $cached;
            }
            if (($entry['retry_at'] ?? 0) > time()) {
                return self::fallback($cached, $entry, $requireFresh);
            }
            try {
                $response = $fetch();
            } catch (\Throwable $error) {
                $response = ['result' => 'error', 'error' => ['message' => Runtime::errorMessage($error)]];
            }
            if (is_array($response) && $valid($response)) {
                $now = time();
                $freshSeconds = is_callable($ttl) ? $ttl($response) : $ttl;
                $entry = ['data' => $response, 'observed_at' => $now, 'expires_at' => $now + $freshSeconds, 'stale_until' => $now + $staleTtl];
                try {
                    $saved = self::save($key, $entry, $read['raw']);
                } catch (\Throwable $error) {
                    // Catalog persistence is an optimization, not a reason to discard a verified live list.
                    if (!$allowUncachedCatalog) {
                        throw $error;
                    }
                    Runtime::audit(0, 'CatalogCache', 'write_failed_live_read_retained');
                    return ['data' => $response, 'cache' => 'live', 'observed_at' => $now, 'retry_after' => 0];
                }
                if (!$saved) {
                    // Invalidation during a read means its result can no longer authorize controls.
                    if ($requireFresh) {
                        return self::unavailable(2);
                    }
                    return ['data' => $response, 'cache' => 'stale', 'observed_at' => $now, 'retry_after' => 2];
                }
                return ['data' => $response, 'cache' => 'live', 'observed_at' => $now, 'retry_after' => 0];
            }

            $failures = min(5, (int) ($entry['failures'] ?? 0) + 1);
            $code = (int) ($response['error']['http_code'] ?? 0);
            $delay = in_array($code, [401, 403], true) ? 60 : min(60, 5 * 2 ** ($failures - 1));
            $delay = min(300, max($delay, (int) ($response['error']['retry_after'] ?? 0)));
            // Preserve the observation time and hard stale deadline, including during a long outage.
            $entry['failures'] = $failures;
            $entry['retry_at'] = time() + $delay;
            self::save($key, $entry, $read['raw']);
            return self::fallback($cached, $entry, $requireFresh);
        } catch (\Throwable $error) {
            return self::fallback($cached, ['retry_at' => time() + 5], $requireFresh);
        } finally {
            if ($lock !== '') {
                Runtime::unlock($lock);
            }
        }
    }

    private static function read($key)
    {
        $raw = Capsule::table('tblconfiguration')->where('setting', $key)->value('value');
        $entry = is_string($raw) ? json_decode($raw, true) : null;
        return ['raw' => $raw, 'entry' => is_array($entry) ? $entry : []];
    }

    private static function cached(array $entry, callable $valid)
    {
        if (!is_array($entry['data'] ?? null) || !$valid($entry['data']) || (int) ($entry['stale_until'] ?? 0) <= time()) {
            return null;
        }
        return ['data' => $entry['data'], 'cache' => empty($entry['failures']) && (int) ($entry['expires_at'] ?? 0) > time() ? 'fresh' : 'stale',
            'observed_at' => (int) ($entry['observed_at'] ?? 0), 'retry_after' => max(0, (int) ($entry['retry_at'] ?? 0) - time())];
    }

    private static function fallback($cached, array $entry, $requireFresh)
    {
        $retry = max(1, (int) ($entry['retry_at'] ?? time() + 5) - time());
        if (!$requireFresh && $cached) {
            $cached['cache'] = 'stale';
            $cached['retry_after'] = $retry;
            return $cached;
        }
        return self::unavailable($retry);
    }

    private static function unavailable($retry = 5)
    {
        return ['data' => ['result' => 'error', 'error' => ['message' => 'Provider information is temporarily unavailable.']],
            'cache' => 'local', 'observed_at' => 0, 'retry_after' => $retry];
    }

    private static function save($key, array $entry, $expected)
    {
        $encoded = json_encode($entry, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($encoded) > 60000) {
            // A valid large catalog can be used live without storing an oversized SQL record.
            return Capsule::table('tblconfiguration')->where('setting', $key)->value('value') === $expected;
        }
        if ($expected !== null) {
            if ($expected === $encoded) {
                return Capsule::table('tblconfiguration')->where('setting', $key)->value('value') === $expected;
            }
            // Compare-and-swap prevents an in-flight pre-mutation read from undoing invalidation.
            return (int) Capsule::table('tblconfiguration')->where('setting', $key)->where('value', $expected)->update(['value' => $encoded]) > 0;
        }
        Capsule::table('tblconfiguration')->insert(['setting' => $key, 'value' => $encoded]);
        return true;
    }
}
