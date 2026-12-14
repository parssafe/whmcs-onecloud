<?php

namespace WHMCS\Module\Server\OneCloud;

if (!defined('WHMCS')) {
    exit;
}

/** Normalizes GB quota fields without treating missing/zero values as unlimited. */
final class TrafficPolicy
{
    public static function suspensionState(array $response)
    {
        if (!\OneCloud_isApiSuccess($response)) {
            return null;
        }
        $flag = $response['response']['server_state']['band_suspend'] ?? null;
        if (is_string($flag)) {
            $flag = strtolower(trim($flag));
        }
        if (in_array($flag, [true, 1, '1', 'on', 'true', 'yes'], true)) {
            return true;
        }
        if (in_array($flag, [false, 0, '0', 'off', 'false', 'no'], true)) {
            return false;
        }
        return null;
    }

    public static function number($value)
    {
        if (is_bool($value) || !is_scalar($value)) {
            return null;
        }
        if (is_string($value)) {
            $value = trim($value);
            if (preg_match('/^(\d+(?:\.\d+)?)\s*GB$/iD', $value, $match)) {
                $value = $match[1];
            }
        }
        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0 ? (float) $value : null;
    }

    public static function unlimited($value)
    {
        return is_string($value) && preg_match('/^(?:unmetered|unlimited)(?:\s+GB)?$/iD', trim($value)) === 1;
    }

    public static function summary(array $info = [], array $state = [], array $bandwidth = [])
    {
        $allocation = $info['bandwidth_gb'] ?? null;
        $reportedLimit = $bandwidth['limit'] ?? null;
        // The VM plan's explicit unmetered label overrides the provider's internal numeric counter.
        $unlimited = self::unlimited($allocation) || self::unlimited($reportedLimit);
        $quota = self::number($allocation);
        if ($quota === null || $quota <= 0) {
            $quota = self::number($reportedLimit);
        }
        $mode = $unlimited ? 'unlimited' : ($quota !== null && $quota > 0 ? 'limited' : 'unknown');
        $used = self::number($bandwidth['used'] ?? null) ?? self::number($state['bandwidth_used_gb'] ?? null);
        $in = self::number($bandwidth['total_in'] ?? null);
        $out = self::number($bandwidth['total_out'] ?? null);
        if ($used === null && $in !== null && $out !== null && is_finite($in + $out)) {
            $used = $in + $out;
        }
        $percent = $mode === 'limited' && $used !== null ? ($used / $quota * 100) : null;
        if ($percent !== null && !is_finite($percent)) {
            $percent = null;
        }
        return [
            'mode' => $mode, 'quota' => $mode === 'limited' ? $quota : null,
            'used' => $used, 'in' => $in, 'out' => $out, 'unit' => 'GB',
            'remaining' => $mode === 'limited' && $used !== null ? max(0, $quota - $used) : null,
            'percent' => $percent,
            'level' => $percent === null ? 'normal' : ($percent >= 100 ? 'exceeded' : ($percent >= 85 ? 'near' : 'normal')),
            'period' => 'provider',
        ];
    }
}
