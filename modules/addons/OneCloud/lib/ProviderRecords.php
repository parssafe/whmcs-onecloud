<?php

namespace WHMCS\Module\Addon\OneCloud;

use WHMCS\Module\Server\OneCloud\Runtime;

if (!defined('WHMCS')) {
    exit;
}

final class ProviderRecords
{
    public static function normalize($resource, array $response)
    {
        if (!\OneCloud_isApiSuccess($response)) {
            throw new \RuntimeException(\OneCloud_apiMessage($response));
        }
        $payload = $response['response'] ?? null;
        if (!is_array($payload)) {
            throw new \RuntimeException('The provider returned an incomplete response. Retry loading the records.');
        }
        $rows = $payload[$resource] ?? $payload;
        if (!is_array($rows)) {
            throw new \RuntimeException('Unrecognized provider record list.');
        }
        if ($rows && !isset($payload[$resource]) && !array_is_list($rows)) {
            throw new \RuntimeException('The provider response did not contain the requested record list.');
        }
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException('Invalid provider record.');
            }
        }
        return ['provider_data' => Runtime::publicPayload(array_values($rows)),
            'pagination' => ['page' => max(1, (int) ($payload['current_page'] ?? 1)),
                'pages' => max(1, (int) ($payload['total_pages'] ?? 1)),
                'total' => max(0, (int) ($payload['total_number_of_entries'] ?? count($rows)))]];
    }
}
