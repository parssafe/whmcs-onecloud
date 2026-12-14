<?php

namespace WHMCS\Module\Addon\OneCloud;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\OneCloud\Accounts;
use WHMCS\Module\Server\OneCloud\ConsoleSession;
use WHMCS\Module\Server\OneCloud\ResponseDiagnostics;
use WHMCS\Module\Server\OneCloud\ReverseDns;

if (!defined('WHMCS')) {
    exit;
}

final class ServiceDiagnostics
{
    public const BUILD = '1.0 Final';

    public static function failure($scope, $stage)
    {
        return ['status' => 'error', 'message' => 'Diagnostic incomplete. No service changes were made. See the report below.',
            'diagnostic' => self::metadata($scope) + ['outcome' => 'diagnostic_failed', 'failed_stage' => $stage]];
    }

    private static function metadata($scope)
    {
        return ['build' => self::BUILD, 'checked_at_utc' => gmdate('c'),
            'scope' => in_array($scope, ['network', 'console'], true) ? $scope : 'unknown'];
    }

    public static function run($serviceId, $scope)
    {
        if (!in_array($scope, ['network', 'console'], true)) {
            throw new \InvalidArgumentException('Choose Network or Console.');
        }
        $stage = 'service_lookup';
        try {
            $service = Capsule::table('tblhosting AS h')->join('tblproducts AS p', 'p.id', '=', 'h.packageid')
                ->where('h.id', $serviceId)->where('p.servertype', 'OneCloud')
                ->select('h.id', 'h.packageid', 'h.domainstatus')->first();
            if (!$service || !in_array($service->domainstatus, ['Active', 'Suspended'], true)) {
                throw new \RuntimeException('Select an active or suspended OneCloud service.');
            }
            $stage = 'vm_binding';
            $params = ['serviceid' => (int) $service->id, 'pid' => (int) $service->packageid];
            $vmId = \OneCloud_serviceVmId($params);
            if ($vmId === '') {
                throw new \RuntimeException('This service has no verified VM binding.');
            }
            $stage = 'provider_account';
            $api = Accounts::forService($params);
            $api->setRequestTimeouts(3, 6, 1);
            $api->setRequestBudget(18);
            $api->enableResponseDiagnostics();
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $report = self::inspect($api, $vmId, $scope);
            $failed = ($report['outcome'] ?? '') === 'diagnostic_failed';
            return ['status' => $failed ? 'error' : 'success', 'message' => $failed
                ? 'Diagnostic incomplete. Completed checks and the failure stage are shown below.'
                : 'Diagnostic report received. No service changes were made.',
                'diagnostic' => self::metadata($scope) + $report];
        } catch (\Throwable $error) {
            $failure = self::failure($scope, $stage);
            if ($scope === 'console') {
                $failure['diagnostic']['local_console'] = ConsoleSession::transportStatus();
            }
            return $failure;
        }
    }

    public static function inspect($api, $vmId, $scope)
    {
        $report = [];
        if ($scope === 'console') {
            $report['local_console'] = ConsoleSession::transportStatus();
        }
        $stage = 'vm_information';
        try {
            $info = $api->GetVMInformation($vmId);
            $report['vm_information'] = self::snapshot($api, $info);
            if (!\OneCloud_hasUsableVmInfo($info)) {
                $report['outcome'] = 'vm_information_unavailable';
                return $report;
            }
            if ($scope === 'console') {
                $stage = 'provider_console';
                $response = $api->GetVNCVM($vmId);
                $report['provider_console'] = self::snapshot($api, $response);
                // Schema evidence only: a field name is not proof of a usable authenticated WebSocket.
                $report['outcome'] = \OneCloud_isApiSuccess($response) ? 'console_response_received_not_connected' : 'console_read_failed';
                return $report;
            }
            $addresses = ReverseDns::addresses($info);
            $stage = 'reverse_dns';
            $report['ipv4_count'] = count($addresses);
            $report['rdns'] = [];
            foreach (array_slice($addresses, 0, 2) as $index => $ip) {
                $response = $api->ReverseDnsGet($ip);
                $row = ['address_number' => $index + 1, 'api' => self::snapshot($api, $response), 'outcome' => 'read_failed'];
                if (\OneCloud_isApiSuccess($response) && array_key_exists('response', $response)) {
                    try {
                        $row['record_count'] = count(ReverseDns::normalize($response['response'], $ip));
                        $row['outcome'] = 'confirmed';
                    } catch (\Throwable $error) {
                        $row['outcome'] = 'unrecognized_ptr_payload';
                    }
                }
                $report['rdns'][] = $row;
            }
            $report['unchecked_ipv4_count'] = max(0, count($addresses) - 2);
            $report['outcome'] = $addresses ? 'network_diagnostic_complete' : 'no_ipv4_rdns_not_applicable';
            return $report;
        } catch (\Throwable $error) {
            // Keep completed checks, but never include exception text or provider credentials.
            return $report + ['outcome' => 'diagnostic_failed', 'failed_stage' => $stage];
        }
    }

    private static function snapshot($api, $response)
    {
        return ['accepted' => \OneCloud_isApiSuccess($response)] + ($api->responseDiagnostics() ?: ResponseDiagnostics::response($response));
    }
}
