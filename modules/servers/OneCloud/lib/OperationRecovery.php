<?php

namespace WHMCS\Module\Server\OneCloud;

if (!defined('WHMCS')) {
    exit;
}

/** Reconcile observable outcomes. Never replay an ambiguous provider mutation. */
final class OperationRecovery
{
    public static function poll($api, array $params, $vm, $alreadyLocked = false)
    {
        $sid = (int) $params['serviceid'];
        $check = function () use ($api, $params, $vm, $sid) {
            $record = Runtime::read('operation.' . $sid);
            $pending = in_array($record['state'] ?? '', ['sending', 'running', 'uncertain'], true)
                || (($record['action'] ?? '') === 'Rebuild' && in_array($record['stage'] ?? '', ['accepted', 'installing'], true));
            if (!$pending) { return $record; }
            $context = \WhmcsProviderWaitRecoveryV1::context('OneCloud', $sid);
            try {
                $live = $api->GetVMInformation($vm);
                self::observe($api, $params, $vm, array_merge($live, ['_onecloud_cache_status' => 'live', '_onecloud_scope' => $api->cacheScope()]), $record, $context);
                if (Lifecycle::pendingPower($record)) {
                    Lifecycle::reconcilePower($api, $params, $vm, $record,
                        array_merge($live, ['_onecloud_cache_status' => 'live', '_onecloud_scope' => $api->cacheScope()]));
                }
            } catch (\Throwable $e) {
                \WhmcsProviderWaitRecoveryV1::reset('OneCloud', $sid);
                throw $e;
            }
            return Runtime::read('operation.' . $sid);
        };
        return $alreadyLocked ? $check() : Runtime::locked('service.' . $sid, $check);
    }

    public static function observe($api, array $params, $vm, array $live, array $record, ?array $context)
    {
        $sid = (int) $params['serviceid'];
        if (Runtime::read('operation.' . $sid) !== $record || \OneCloud_serviceVmId($params) !== (string) $vm
            || ($live['_onecloud_cache_status'] ?? '') !== 'live' || ($live['_onecloud_scope'] ?? '') !== $api->cacheScope()
            || !\OneCloud_hasUsableVmInfo($live)) { \WhmcsProviderWaitRecoveryV1::reset('OneCloud', $sid); return; }
        $live = \OneCloud_normalizeVmInformation($live);
        if (isset($live['response']['server_info']['id']) && (string) $live['response']['server_info']['id'] !== (string) $vm) { \WhmcsProviderWaitRecoveryV1::reset('OneCloud', $sid); return; }
        $binding = $record['rebuild'] ?? [];
        if ($binding && (($binding['vm'] ?? '') !== (string) $vm
            || ($binding['account'] ?? '') !== Accounts::serviceAccount($params))) { \WhmcsProviderWaitRecoveryV1::reset('OneCloud', $sid); return; }
        // A rotated key cannot prove the old request succeeded, but the same pinned VM can still be observed idle.
        self::reconcileRebuild($api, $params, $vm, $live, $record);
        if (Runtime::read('operation.' . $sid) !== $record) { \WhmcsProviderWaitRecoveryV1::reset('OneCloud', $sid); return; }
        $power = $live['response']['server_state']['state'] ?? '';
        $stable = !empty($live['_onecloud_installation_known']) && $live['response']['is_installing'] === false
            && in_array($power, ['online', 'offline'], true);
        if ($stable && (($record['action'] ?? '') === 'AjaxStart' && $power === 'online'
            || in_array($record['action'] ?? '', ['AjaxStop', 'AjaxPowerOff'], true) && $power === 'offline')) {
            $record['state'] = 'success'; $record['stage'] = 'completed'; Runtime::write('operation.' . $sid, $record); return;
        }
        \WhmcsProviderWaitRecoveryV1::observe('OneCloud', $sid, $record, $context, $stable,
            ['vm' => (string) $vm, 'scope' => $api->cacheScope(), 'power' => $power,
                'os' => self::osName($live['response']['server_info']['template'] ?? '')]);
    }

    public static function monitor($factory = null)
    {
        Runtime::locked('operation.monitor', function () use ($factory) {
            $state = Runtime::read('operation.monitor');
            if (($state['at'] ?? 0) > time() - 240) { return; }
            $rows = \WHMCS\Database\Capsule::table('tblconfiguration')->where('setting', 'like', 'OneCloudV4.operation.%')
                ->where('setting', '>', (string) ($state['cursor'] ?? ''))->orderBy('setting')->limit(100)->get();
            $deadline = microtime(true) + 12; $cursor = ''; $processed = 0;
            foreach ($rows as $row) {
                if (microtime(true) > $deadline - 2) { break; }
                $cursor = $row->setting; $processed++;
                $sid = (int) substr($row->setting, strlen('OneCloudV4.operation.'));
                try {
                    $record = Runtime::read('operation.' . $sid);
                    if (!\WhmcsProviderWaitRecoveryV1::eligible($record)
                        && !Lifecycle::pendingPower($record)
                        && !(($record['action'] ?? '') === 'Rebuild' && in_array($record['stage'] ?? '', ['accepted', 'installing'], true))) { continue; }
                    $context = \WhmcsProviderWaitRecoveryV1::context('OneCloud', $sid);
                    if (!$context) { continue; }
                    $params = ['serviceid' => $sid, 'pid' => $context['product']];
                    $api = $factory ? $factory($params) : Accounts::forService($params);
                    $api->setRequestTimeouts(3, 8, 0); $api->setRequestBudget(min(8, max(2, $deadline - microtime(true))));
                    self::poll($api, $params, $context['binding']['server']);
                } catch (\Throwable $e) { Runtime::audit($sid, 'OperationMonitor', 'unverified_preserved'); }
            }
            Runtime::write('operation.monitor', ['at' => time(), 'cursor' => $processed < count($rows) || count($rows) === 100 ? $cursor : '']);
        });
    }

    public static function rebuildContext($api, array $params, $vm, $template)
    {
        $name = '';
        foreach (Catalog::get($api, 'templates', true) as $image) {
            if ((string) ($image['TemplateID'] ?? '') === $template) { $name = (string) ($image['TemplateName'] ?? ''); break; }
        }
        return ['vm' => (string) $vm, 'account' => Accounts::serviceAccount($params), 'scope' => $api->cacheScope(),
            'expected_os' => $name];
    }

    /** Caller holds the service lock. Correlate provider evidence without replaying installation. */
    public static function reconcileRebuild($api, array $params, $vm, array $live, array $record)
    {
        $sid = (int) $params['serviceid'];
        if (($record['action'] ?? '') !== 'Rebuild' || !in_array($record['state'] ?? '', ['success', 'sending', 'running', 'uncertain'], true)
            || ($record['stage'] ?? '') === 'completed' || Runtime::read('operation.' . $sid) !== $record
            || (int) ($record['at'] ?? 0) <= 0 || (int) $record['at'] > time()
            || \OneCloud_serviceVmId($params) !== (string) $vm || !\OneCloud_hasUsableVmInfo($live)
            || ($live['_onecloud_cache_status'] ?? '') !== 'live' || ($live['_onecloud_scope'] ?? '') !== $api->cacheScope()) { return false; }
        $live = \OneCloud_normalizeVmInformation($live);
        if (empty($live['_onecloud_installation_known'])
            || (isset($live['response']['server_info']['id']) && (string) $live['response']['server_info']['id'] !== (string) $vm)) { return false; }
        $context = $record['rebuild'] ?? [];
        if ($context && (($context['vm'] ?? '') !== (string) $vm || ($context['scope'] ?? '') !== $api->cacheScope()
            || ($context['account'] ?? '') !== Accounts::serviceAccount($params))) { return false; }
        if (!empty($live['response']['is_installing'])) {
            $record['state'] = 'success'; $record['stage'] = 'installing';
            Runtime::write('operation.' . $sid, $record);
            return false;
        }
        if (!in_array($live['response']['server_state']['state'] ?? '', ['online', 'offline'], true)) { return false; }
        $expected = $context['expected_os'] ?? '';
        $current = self::osName($live['response']['server_info']['template'] ?? '');
        if ($current === '') { return false; }
        if ($expected === '') {
            // Legacy journals only kept the request fingerprint. Recover its exact target, not a guessed OS.
            try { $templates = Catalog::get($api, 'templates', false); }
            catch (\Throwable $e) { return false; }
            foreach ($templates as $image) {
                $id = (string) ($image['TemplateID'] ?? '');
                if ($id !== '' && hash_equals((string) ($record['fingerprint'] ?? ''), hash('sha256', json_encode(['Rebuild', ['template' => $id]], JSON_THROW_ON_ERROR)))) {
                    $expected = (string) ($image['TemplateName'] ?? ''); break;
                }
            }
        }
        if ($current === '' || $current !== self::osName($expected)) { return false; }
        if (Runtime::read('operation.' . $sid) !== $record) { return false; }
        if (($record['stage'] ?? '') === 'installing') {
            $record['completion_evidence'] = 'installation_transition_and_target_os';
            return self::completeRebuild($sid, $record);
        }
        // Request logs and OS metadata can precede installation, even on a stable VM.
        return false;
    }
    private static function completeRebuild($sid, array $record)
    {
        $record['state'] = 'success'; $record['stage'] = 'completed';
        Runtime::write('operation.' . $sid, $record);
        Runtime::audit($sid, 'RebuildReconciliation', 'verified');
        return true;
    }
    private static function osName($name) { return is_string($name) ? strtolower(preg_replace('/\s+/', ' ', trim($name))) : ''; }

    public static function check($api, array $params, $vmId, $id, $priorId, $action)
    {
        $allowed = ['AjaxStart', 'AjaxStop', 'AjaxPowerOff', 'AjaxRestart', 'AjaxpaeOn', 'AjaxpaeOff',
            'Ajaxcda', 'Ajaxdca', 'HostChange', 'Rebuild', 'AjaxPassChange', 'IsoMount', 'IsoUnmount',
            'RescueEnable', 'RescueDisable', 'Ipv6Enable', 'RdnsAdd', 'RdnsEdit', 'RdnsDelete', 'SuspendAccount', 'UnsuspendAccount'];
        if (!in_array($action, $allowed, true) || !is_string($id) || !preg_match('/^[a-f0-9]{24,64}$/D', $id)
            || !is_string($priorId) || strlen($priorId) > 64) {
            throw new \InvalidArgumentException('Invalid recovery request.');
        }
        $nativePower = in_array($action, ['SuspendAccount', 'UnsuspendAccount'], true);
        Runtime::authorize($nativePower ? 'RetryOperation' : $action, $params);
        $serviceId = (int) $params['serviceid'];
        return Runtime::locked('service.' . $serviceId, function () use ($api, $params, $vmId, $id, $priorId, $action, $serviceId, $nativePower) {
            $key = 'operation.' . $serviceId;
            $record = Runtime::read($key);
            if (($record['id'] ?? '') !== $id) {
                $pending = in_array($record['state'] ?? '', ['sending', 'running', 'uncertain'], true)
                    || in_array($record['stage'] ?? '', ['accepted', 'installing'], true);
                return ['status' => 'success', 'resolution' => !$nativePower && !$pending && ($record['id'] ?? '') === $priorId ? 'retry' : 'superseded'];
            }
            if (in_array($record['action'] ?? '', ['OperationReview', 'OperationRecovery'], true)) {
                return ['status' => 'success', 'resolution' => 'superseded', 'operation' => Runtime::operationStatus($serviceId)];
            }
            if (($record['action'] ?? '') !== ($action === 'AjaxPassChange' ? 'ChangePassword' : $action)) {
                throw new \RuntimeException('The recorded operation does not match this request.');
            }
            if ($nativePower) {
                Lifecycle::reconcilePower($api, $params, $vmId, $record);
                $operation = Runtime::operationStatus($serviceId);
                // A native command may only be completed by observation here, never offered for replay.
                return ['status' => 'success', 'resolution' => $operation['state'] === 'success' ? 'applied'
                    : (Lifecycle::pendingPower($operation) ? 'pending' : 'unknown'), 'operation' => $operation];
            }
            if (($record['state'] ?? '') === 'rejected') {
                return ['status' => 'success', 'resolution' => 'retry', 'operation' => Runtime::operationStatus($serviceId)];
            }
            $rebuildPending = $action === 'Rebuild' && in_array($record['stage'] ?? '', ['accepted', 'installing'], true);
            if (($record['state'] ?? '') !== 'success' || $rebuildPending) {
                $context = \WhmcsProviderWaitRecoveryV1::context('OneCloud', $serviceId);
                try { $live = $api->GetVMInformation($vmId); }
                catch (\Throwable $e) { \WhmcsProviderWaitRecoveryV1::reset('OneCloud', $serviceId); throw $e; }
                if (!\OneCloud_hasUsableVmInfo($live)) {
                    \WhmcsProviderWaitRecoveryV1::reset('OneCloud', $serviceId);
                    throw new \RuntimeException('A current provider observation could not be obtained.');
                }
                if (Runtime::read($key) !== $record) {
                    return ['status' => 'success', 'resolution' => 'superseded', 'operation' => Runtime::operationStatus($serviceId)];
                }
                if (isset($live['response']['server_info']['id']) && (string) $live['response']['server_info']['id'] !== (string) $vmId) {
                    \WhmcsProviderWaitRecoveryV1::reset('OneCloud', $serviceId);
                    throw new \RuntimeException('The provider returned a different VM. The operation was preserved.');
                }
                self::observe($api, $params, $vmId, array_merge($live, ['_onecloud_cache_status' => 'live', '_onecloud_scope' => $api->cacheScope()]), $record, $context);
                $record = Runtime::read($key);
                if (($record['action'] ?? '') === 'OperationRecovery') {
                    return ['status' => 'success', 'resolution' => 'superseded', 'operation' => Runtime::operationStatus($serviceId)];
                }
                $payload = $live['response'];
                $hostname = $payload['server_info']['hostname'] ?? null;
                $power = $payload['server_state']['state'] ?? null;
                $boot = $payload['server_state']['bootorder'] ?? null;
                $pae = $payload['server_state']['pae'] ?? null;
                $paeKnown = in_array($pae, [true, false, 0, 1, '0', '1', 'on', 'off', 'true', 'false', 'yes', 'no'], true);
                $matched = ($action === 'HostChange' && !empty($record['hostname']) && is_string($hostname)
                        && \OneCloud_normalizeHostname($hostname) === $record['hostname'])
                    || ($action === 'AjaxStart' && $power === 'online')
                    || (in_array($action, ['AjaxStop', 'AjaxPowerOff'], true) && $power === 'offline')
                    || ($action === 'Ajaxcda' && $boot === 'cda') || ($action === 'Ajaxdca' && $boot === 'dca')
                    || ($paeKnown && in_array($action, ['AjaxpaeOn', 'AjaxpaeOff'], true)
                        && \OneCloud_booleanValue($pae) === ($action === 'AjaxpaeOn'));
                if ($matched) {
                    $record['state'] = 'success';
                    Runtime::write($key, $record);
                    Runtime::audit($serviceId, 'ClientRecovery', 'verified');
                    \OneCloud_invalidateVmInformationCache($params, $vmId);
                }
            }
            $result = ['status' => 'success', 'resolution' => ($record['state'] ?? '') === 'success' ? 'applied' : 'unknown'];
            if (in_array($record['stage'] ?? '', ['accepted', 'installing'], true)) {
                $result['resolution'] = 'pending';
            }
            if ($result['resolution'] === 'applied' && $action === 'HostChange' && !empty($record['hostname'])) {
                $stored = \OneCloud_updateClientProductFields($serviceId, ['domain' => $record['hostname']]);
                $result['hostname'] = $record['hostname'];
                if (!$stored['success']) {
                    $result['resolution'] = 'sync_pending';
                }
            }
            $result['operation'] = Runtime::operationStatus($serviceId);
            return $result;
        });
    }
}
