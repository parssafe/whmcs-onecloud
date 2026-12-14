<?php

namespace WHMCS\Module\Server\OneCloud;

if (!defined('WHMCS')) {
    exit;
}

final class ResponseDiagnostics
{
    // Only schema names are retained. Provider values and unknown keys may contain secrets.
    private const FIELDS = ['result', 'response', 'error', 'code', 'message', 'status', 'data', 'records',
        'reverse_dns', 'ptr', 'domain', 'hostname', 'value', 'rdns', 'ip', 'ipaddress', 'ip_id', 'vm_id',
        'id', 'server_info', 'server_state', 'ips', 'vncip', 'vncport', 'vncpassword', 'sockethost',
        'socketport', 'socketpassword', 'sockethash', 'url', 'wss_url', 'websocket_url', 'console_url',
        'vnc', 'console', 'host', 'port', 'password', 'token', 'success', 'errors', 'details'];

    public static function transport(array $transport)
    {
        $raw = $transport['response'] ?? false;
        $body = is_string($raw) ? json_decode($raw, true, 64) : null;
        $format = !is_string($raw) || $raw === '' ? 'empty' : (json_last_error() === JSON_ERROR_NONE ? 'json' : 'invalid_json');
        $report = ['http_code' => (int) ($transport['response_code'] ?? 0),
            'curl_errno' => (int) ($transport['curl_errno'] ?? 0), 'attempts' => (int) ($transport['attempts'] ?? 0),
            'elapsed_ms' => (int) ($transport['elapsed_ms'] ?? 0), 'body_format' => $format];
        if ($format === 'json') {
            $report += self::response($body);
        }
        return $report;
    }

    public static function response($body)
    {
        $result = is_array($body) ? ($body['result'] ?? null) : null;
        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : [];
        $code = $error['code'] ?? null;
        $budget = 80;
        return ['result' => in_array($result, ['success', 'error'], true) ? $result : 'unrecognized',
            'provider_code' => (is_int($code) || is_string($code)) && preg_match('/^[0-9]{1,8}$/D', (string) $code) ? (string) $code : null,
            'error_terms' => self::errorTerms($error['message'] ?? (is_array($body) && is_array($body['response'] ?? null) ? ($body['response']['message'] ?? null) : null)),
            'shape' => self::shape($body, 0, $budget)];
    }

    private static function errorTerms($message)
    {
        if (!is_string($message)) {
            return [];
        }
        $terms = [];
        foreach (['ip', 'ipaddress', 'ip_id', 'vm_id', 'domain', 'hostname', 'rdns', 'reverse', 'dns',
            'missing', 'required', 'invalid', 'empty', 'not found', 'not set', 'no record', 'not supported',
            'permission', 'denied', 'unauthorized', 'forbidden', 'limit', 'timeout', 'parameter'] as $term) {
            if (preg_match('/\b' . preg_quote($term, '/') . '\b/i', substr($message, 0, 1000))) {
                $terms[] = $term;
            }
        }
        return $terms;
    }

    private static function shape($value, $depth, &$budget)
    {
        if (--$budget < 0 || $depth > 5) {
            return 'truncated';
        }
        if (is_string($value)) {
            return $value === '' ? 'empty_string' : 'string';
        }
        if (!is_array($value)) {
            return is_bool($value) ? ($value ? 'true' : 'false') : gettype($value);
        }
        if (array_is_list($value)) {
            $items = [];
            foreach (array_slice($value, 0, 2) as $item) {
                $items[] = self::shape($item, $depth + 1, $budget);
            }
            return ['type' => 'list', 'count' => count($value), 'sample_shapes' => $items];
        }
        $fields = [];
        foreach (self::FIELDS as $key) {
            if (array_key_exists($key, $value)) {
                $fields[$key] = self::shape($value[$key], $depth + 1, $budget);
            }
        }
        return ['type' => 'object', 'fields' => $fields, 'other_fields' => count($value) - count($fields)];
    }
}
