<?php

namespace WHMCS\Module\Server\OneCloud;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit;
}

final class ServiceMonitor
{
    public static function run($apiFactory = null)
    {
        return Runtime::locked('service.monitor', function () use ($apiFactory) {
            $cursor = Runtime::read('monitor.cursor');
            if (($cursor['next'] ?? 0) > time()) {
                return;
            }
            $policies = [];
            $global = Runtime::read('traffic.notifications');
            if ($global) {
                if (empty($global['enabled'])) { return; }
                foreach (Capsule::table('tblproducts')->where('servertype', 'OneCloud')->pluck('id') as $pid) {
                    $policies[(int) $pid] = $global;
                }
            } else {
                foreach (Capsule::table('tblconfiguration')->where('setting', 'like', 'OneCloudV4.product.%')->select('setting', 'value')->get() as $row) {
                    $policy = json_decode($row->value, true);
                    if (!empty($policy['notifications']['enabled'])) {
                        $policies[(int) substr($row->setting, strlen('OneCloudV4.product.'))] = $policy['notifications'];
                    }
                }
            }
            if (!$policies) {
                return;
            }
            $service = Capsule::table('tblhosting AS h')->join('tblproducts AS p', 'p.id', '=', 'h.packageid')
                ->where('p.servertype', 'OneCloud')->whereIn('p.id', array_keys($policies))
                ->where('h.domainstatus', 'Active')->where('h.id', '>', (int) ($cursor['last'] ?? 0))
                ->orderBy('h.id')->select('h.id', 'h.packageid', 'h.domain', 'h.dedicatedip')->first();
            if (!$service) {
                Runtime::write('monitor.cursor', ['last' => 0, 'next' => time() + 3600]);
                return;
            }
            // Advance before external I/O, so an unreachable VM never starves later services.
            Runtime::write('monitor.cursor', ['last' => (int) $service->id, 'next' => time() + 60]);
            $params = ['serviceid' => (int) $service->id, 'pid' => (int) $service->packageid];
            $vmId = \OneCloud_serviceVmId($params);
            if ($vmId === '') {
                return;
            }
            $api = $apiFactory ? $apiFactory($params) : Accounts::forService($params);
            $api->setRequestTimeouts(3, 8, 1);
            $info = $api->GetVMInformation($vmId);
            if (!\OneCloud_hasUsableVmInfo($info)) {
                Runtime::audit($service->id, 'TrafficMonitor', 'provider_unavailable');
                return;
            }
            self::observe($params, $info['response'], $policies[$service->packageid]);
        });
    }

    public static function observe(array $params, array $payload, array $policy)
    {
        $sid = (int) ($params['serviceid'] ?? 0);
        $traffic = TrafficPolicy::summary($payload['server_info'] ?? [], $payload['server_state'] ?? [], $payload['server_bandwidth'] ?? []);
        $used = $traffic['used'];
        $limit = $traffic['quota'];
        $ratio = $traffic['percent'];
        if ($sid <= 0 || $ratio === null || !is_finite($used * 1024) || !is_finite($limit * 1024)) {
            return;
        }
        // WHMCS usage fields are MB. No invoice, service status, or suspension is changed here.
        Capsule::table('tblhosting')->where('id', $sid)->update([
            'bwusage' => (float) $used * 1024, 'bwlimit' => (float) $limit * 1024, 'lastupdate' => date('Y-m-d H:i:s'),
        ]);
        if (empty($policy['enabled']) || !is_numeric($policy['threshold'] ?? null)
            || $policy['threshold'] < 1 || $policy['threshold'] > 100 || $ratio < $policy['threshold']) {
            return;
        }
        Runtime::locked('traffic.notice.' . $sid, function () use ($sid, $ratio) {
            $key = 'traffic.notice.' . $sid;
            $record = Runtime::read($key);
            if (($record['attempted_at'] ?? 0) > time() - 86400) {
                return;
            }
            $template = Runtime::read('traffic.email');
            if (!$template && !Capsule::table('tblemailtemplates')->where('type', 'product')->where('name', 'OneCloud Datatraffic Notification')->value('id')) {
                Runtime::audit($sid, 'TrafficNotice', 'email_template_missing');
                return;
            }
            $record = ['attempted_at' => time(), 'state' => 'sending'];
            Runtime::write($key, $record);
            $email = ['id' => $sid, 'customvars' => base64_encode(serialize(['bwused' => number_format($ratio, 2, '.', '')]))];
            if ($template) {
                $email += ['customtype' => 'product', 'customsubject' => $template['subject'], 'custommessage' => $template['body']];
            } else {
                $email['messagename'] = 'OneCloud Datatraffic Notification';
            }
            $response = \localAPI('SendEmail', $email);
            $record['state'] = ($response['result'] ?? '') === 'success' ? 'success' : 'error';
            Runtime::write($key, $record);
            Runtime::audit($sid, 'TrafficNotice', $record['state']);
        });
    }
}
