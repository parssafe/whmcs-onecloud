<?php

namespace WHMCS\Module\Server\OneCloud;

if (!defined('WHMCS')) {
    exit;
}

final class Lifecycle
{
    public static function confirmAbsent($api, array $params, $vm)
    {
        $sid = (int) $params['serviceid'];
        return Runtime::locked('service.' . $sid, function () use ($api, $params, $vm, $sid) {
            if (\OneCloud_serviceVmId($params) !== (string) $vm || $api->cacheScope() !== Accounts::forService($params)->cacheScope()) {
                throw new \RuntimeException('Termination account binding mismatch.');
            }
            if (!\OneCloud_isVmMissingResponse($api->GetVMInformation($vm))) { return false; }
            $previous = Runtime::read('operation.' . $sid);
            if (($previous['action'] ?? '') === 'CreateAccount' && in_array($previous['state'] ?? '', ['sending', 'uncertain'], true)) {
                throw new \RuntimeException('Provisioning is not yet confirmed. Server absence cannot retire a pending creation.');
            }
            Runtime::write('operation.' . $sid, ['action' => 'TerminateAccount', 'state' => 'success', 'stage' => 'completed',
                'at' => time(), 'id' => bin2hex(random_bytes(12)), 'vm' => (string) $vm,
                'account' => Accounts::serviceAccount($params), 'scope' => $api->cacheScope(), 'absence_verified' => true]);
            \OneCloud_invalidateVmInformationCache($params, $vm);
            Runtime::audit($sid, 'TerminateAccount', 'absence_verified');
            return true;
        });
    }
    public static function power(array $params, $suspend)
    {
        $sid = (int) ($params['serviceid'] ?? 0);
        if ($sid <= 0) { throw new \InvalidArgumentException('A valid service ID is required.'); }
        return Runtime::locked('service.' . $sid, function () use ($params, $sid, $suspend) {
            $service = \WHMCS\Database\Capsule::table('tblhosting')->where('id', $sid)->first();
            if (!$service || !in_array($service->domainstatus, ['Active', 'Suspended'], true)) {
                throw new \RuntimeException('Power lifecycle controls are unavailable for this service status.');
            }
            $reason = $suspend ? ($params['suspendreason'] ?? $service->suspendreason) : $service->suspendreason;
            $guard = self::nativeGuard($service, $suspend && in_array(self::suspensionCause($reason), ['billing', 'unknown'], true));
            $saved = Runtime::read('suspension.' . $sid);
            if (!$suspend) { self::assertUnsuspendAllowed($sid); }
            $vm = \OneCloud_serviceVmId($params);
            if ($vm === '') { throw new \RuntimeException('VM ID is not set for this service.'); }
            $account = Accounts::serviceAccount($params);
            $api = Accounts::api($account);
            $api->setRequestTimeouts(3, 8, 0);
            $api->setRequestBudget(24);
            $action = $suspend ? 'SuspendAccount' : 'UnsuspendAccount';
            $target = $suspend ? 'offline' : 'online';
            $record = Runtime::read('operation.' . $sid);
            if (($record['action'] ?? '') === $action && in_array($record['state'] ?? '', ['sending', 'uncertain'], true)) {
                if (($record['vm'] ?? '') !== $vm || ($record['account'] ?? '') !== $account || ($record['scope'] ?? '') !== $api->cacheScope()) {
                    throw new \RuntimeException('The pending operation identity changed. No power request was resent.');
                }
                return self::confirmPower($api, $params, $record);
            }
            $record = OperationRecovery::poll($api, $params, $vm, true);
            Runtime::assertNoPendingOperation($record);
            $live = self::powerObservation($api, $vm);
            self::assertNativeGuard($sid, ['native_guard' => $guard]);
            if (!$suspend) { self::assertUnsuspendAllowed($sid); }
            if ($suspend && self::suspensionCause($reason) === 'traffic' && empty($_SESSION['adminid'])) {
                $payload = $live['response'];
                $traffic = TrafficPolicy::summary($payload['server_info'] ?? [], $payload['server_state'] ?? [], $payload['server_bandwidth'] ?? []);
                if ($traffic['mode'] !== 'limited' || $traffic['percent'] === null || $traffic['percent'] < 100) {
                    throw new \RuntimeException('Traffic suspension skipped: an exhausted finite quota was not confirmed.');
                }
            }
            $cause = $suspend ? self::suspensionCause($reason, !empty($_SESSION['adminid'])) : '';
            if ($suspend && ($saved['cause'] ?? '') === 'traffic' && ($saved['at'] ?? 0) > time() - 60) { $cause = 'traffic'; }
            $record = ['action' => $action, 'state' => 'sending', 'stage' => 'sending', 'at' => time(),
                'id' => bin2hex(random_bytes(12)), 'account' => $account, 'scope' => $api->cacheScope(), 'vm' => $vm, 'cause' => $cause, 'native_guard' => $guard];
            if (!$suspend && $live['response']['server_state']['state'] !== $target) {
                \WhmcsPaidResumeV1::beforeStart('OneCloud',$sid);
            }
            Runtime::write('operation.' . $sid, $record);
            if ($live['response']['server_state']['state'] === $target) {
                return self::completePower($params, $record);
            }
            try {
                $reply = $suspend ? $api->ShutdownVM($vm) : $api->BootVM($vm);
                $code = (int) ($reply['error']['http_code'] ?? 0);
                $rejected = ($reply['error']['not_sent'] ?? false) === true
                    || ($code >= 400 && $code < 500 && !in_array($code, [408, 425, 429], true));
                $record['state'] = \OneCloud_isApiSuccess($reply) ? 'sending' : ($rejected ? 'rejected' : 'uncertain');
                $record['stage'] = \OneCloud_isApiSuccess($reply) ? 'accepted' : $record['state'];
            } catch (\Throwable $error) {
                $record['state'] = $record['stage'] = 'uncertain';
                Runtime::write('operation.' . $sid, $record);
                throw $error;
            }
            Runtime::write('operation.' . $sid, $record);
            Runtime::audit($sid, $action, $record['state']);
            \OneCloud_invalidateVmInformationCache($params, $vm);
            if ($record['state'] === 'rejected') { return \OneCloud_apiMessage($reply); }
            return self::confirmPower($api, $params, $record);
        });
    }

    public static function pendingPower(array $record)
    {
        return in_array($record['action'] ?? '', ['SuspendAccount', 'UnsuspendAccount'], true)
            && in_array($record['state'] ?? '', ['sending', 'uncertain'], true);
    }

    /** Caller holds the service lock from before the live observation through completion. */
    public static function reconcilePower($api, array $params, $vm, array $record, ?array $live = null)
    {
        if (!self::pendingPower($record)) { return false; }
        if ($live !== null && ($record['account'] ?? '') === Accounts::serviceAccount($params)
            && ($record['vm'] ?? '') === $vm && ($record['scope'] ?? '') === $api->cacheScope()
            && ($live['_onecloud_cache_status'] ?? '') === 'live' && ($live['_onecloud_scope'] ?? '') === $api->cacheScope()
            && \OneCloud_hasUsableVmInfo($live) && ($record['action'] ?? '') === 'SuspendAccount') {
            $info = \OneCloud_normalizeVmInformation($live);
            $state = $info['response']['server_state']['state'] ?? '';
            $idle = !empty($info['_onecloud_installation_known']) && $info['response']['is_installing'] === false
                && (string)($info['response']['server_info']['id'] ?? $vm) === $vm;
            if (\WhmcsPaidResumeV1::obsoleteStop('OneCloud',(int)$params['serviceid'],$record,
                ['online'=>'running','offline'=>'stopped'][$state] ?? '',$idle)) { return false; }
        }
        self::assertPowerIdentity($params, $record);
        if ($vm !== $record['vm'] || $api->cacheScope() !== $record['scope']) {
            throw new \RuntimeException('The observation does not belong to the pending power operation.');
        }
        $invalidate = $live === null;
        if ($live === null) {
            try { $live = self::powerObservation($api, $vm); }
            catch (\Throwable $error) { return false; }
        } elseif (($live['_onecloud_cache_status'] ?? '') !== 'live' || ($live['_onecloud_scope'] ?? '') !== $record['scope']) {
            return false;
        }
        if (!\OneCloud_hasUsableVmInfo($live)) { return false; }
        $live = \OneCloud_normalizeVmInformation($live);
        $target = $record['action'] === 'SuspendAccount' ? 'offline' : 'online';
        if (empty($live['_onecloud_installation_known']) || !empty($live['response']['is_installing'])
            || ($live['response']['server_state']['state'] ?? '') !== $target) {
            return false;
        }
        // A supplied live response is already replacing the cache; do not invalidate its own CAS write.
        self::completePower($params, $record, $invalidate);
        return true;
    }

    private static function powerObservation($api, $vm)
    {
        $live = $api->GetVMInformation($vm);
        if (!\OneCloud_hasUsableVmInfo($live)) { throw new \RuntimeException('A current VM power state could not be verified.'); }
        $live = \OneCloud_normalizeVmInformation($live);
        if (empty($live['_onecloud_installation_known']) || !empty($live['response']['is_installing'])
            || !in_array($live['response']['server_state']['state'] ?? '', ['online', 'offline'], true)) {
            throw new \RuntimeException('A current non-installing VM power state is required.');
        }
        return $live;
    }

    private static function confirmPower($api, array $params, array $record)
    {
        return self::reconcilePower($api, $params, $record['vm'], $record) ? 'success'
            : 'Power operation pending verification. Check status again; no power request was resent.';
    }

    private static function assertPowerIdentity(array $params, array $record)
    {
        $sid = (int) $params['serviceid'];
        self::assertNativeGuard($sid, $record);
        $status = \WHMCS\Database\Capsule::table('tblhosting')->where('id', $sid)->value('domainstatus');
        if (!in_array($status, ['Active', 'Suspended'], true) || Runtime::read('operation.' . $sid) !== $record
            || \OneCloud_serviceVmId($params) !== ($record['vm'] ?? '') || Accounts::serviceAccount($params) !== ($record['account'] ?? '')
            || Accounts::api($record['account'])->cacheScope() !== ($record['scope'] ?? '')) {
            throw new \RuntimeException('The power operation identity changed. Existing records were preserved.');
        }
        if (($record['action'] ?? '') === 'UnsuspendAccount') { self::assertUnsuspendAllowed($sid); }
    }

    private static function assertUnsuspendAllowed($sid)
    {
        $reason = \WHMCS\Database\Capsule::table('tblhosting')->where('id', $sid)->value('suspendreason');
        $saved = Runtime::read('suspension.' . $sid);
        if (!self::mayUnsuspend($reason, $saved)) {
            throw new \RuntimeException('This service has a non-billing or unknown suspension hold. After resolving it and clearing the native reason, use OneCloud Operations / Logs suspension review before unsuspending.');
        }
        if (($saved['cause'] ?? '') === 'reviewed') {
            self::assertNativeGuard($sid, $saved);
            $params = ['serviceid' => $sid];
            if (\OneCloud_serviceVmId($params) !== ($saved['vm'] ?? '') || Accounts::serviceAccount($params) !== ($saved['account'] ?? '')
                || Accounts::forService($params)->cacheScope() !== ($saved['scope'] ?? '')) {
                throw new \RuntimeException('Reviewed suspension identity changed. Review the service again.');
            }
        }
    }

    public static function nativeGuard($service, $dates = false)
    {
        $guard = [];
        foreach (['userid', 'packageid', 'domainstatus', 'suspendreason'] as $field) { $guard[$field] = (string) ($service->$field ?? ''); }
        if ($dates) {
            foreach (['nextduedate', 'billingcycle'] as $field) { $guard[$field] = $service->$field ?? null; }
        }
        return $guard;
    }

    private static function assertNativeGuard($sid, array $record, $locked = false)
    {
        $guard = $record['native_guard'] ?? null;
        if (!is_array($guard) || !isset($guard['userid'], $guard['packageid'], $guard['domainstatus'], $guard['suspendreason'])) {
            throw new \RuntimeException('The old power operation lacks a native service snapshot. Administrator review is required; no request was repeated.');
        }
        $query = \WHMCS\Database\Capsule::table('tblhosting')->where('id', $sid);
        if ($locked) { $query->lockForUpdate(); }
        $service = $query->first();
        if (!$service || self::nativeGuard($service, array_key_exists('nextduedate', $guard)) !== $guard) {
            throw new \RuntimeException('The native service or payment changed during the power operation. Administrator review is required; no request was repeated.');
        }
    }

    private static function completePower(array $params, array $record, $invalidate = true)
    {
        self::assertPowerIdentity($params, $record);
        $sid = (int) $params['serviceid'];
        $record['state'] = 'success'; $record['stage'] = 'completed';
        \WHMCS\Database\Capsule::connection()->transaction(function () use ($sid, $record) {
            self::assertNativeGuard($sid, $record, true);
            $saved = Runtime::read('suspension.' . $sid);
            // Keep a reviewed grant for idempotent native completion retries until it expires.
            if (($record['action'] ?? '') !== 'UnsuspendAccount' || ($saved['cause'] ?? '') !== 'reviewed') {
                Runtime::write('suspension.' . $sid, ['cause' => $record['cause'], 'at' => time()]);
            }
            Runtime::write('operation.' . $sid, $record);
        });
        if ($invalidate) { \OneCloud_invalidateVmInformationCache($params, $record['vm']); }
        Runtime::audit($sid, $record['action'], 'verified');
        // Reconciliation changes only module records. The native WHMCS caller owns service status.
        return 'success';
    }

    public static function suspensionCause($reason, $admin = false)
    {
        $reason = strtolower(trim((string) $reason));
        if (preg_match('/bandwidth|traffic|overusage/', $reason)) {
            return 'traffic';
        }
        if (preg_match('/abuse|fraud/', $reason)) {
            return 'abuse';
        }
        if (in_array($reason, ['overdue on payment', 'overdue payment'], true)) {
            return 'billing';
        }
        return $admin ? 'manual' : 'unknown';
    }

    public static function mayUnsuspend($reason, array $saved, $admin = false)
    {
        // Invoice payment can run in an admin session; the legacy flag is not an override.
        if (in_array($saved['cause'] ?? '', ['traffic', 'abuse', 'manual'], true)) {
            return false;
        }
        $cause = self::suspensionCause($reason);
        $reviewed = ($saved['cause'] ?? '') === 'reviewed' && (int) ($saved['reviewed_by'] ?? 0) > 0
            && (int) ($saved['expires'] ?? 0) > time();
        return $cause === 'billing' || (trim((string) $reason) === '' && (($saved['cause'] ?? '') === 'billing' || $reviewed));
    }

    public static function usageRatio($used, $limit)
    {
        if (!is_numeric($used) || !is_numeric($limit) || !is_finite((float) $used) || !is_finite((float) $limit) || $used < 0 || $limit <= 0) {
            return null;
        }
        return (float) $used / (float) $limit * 100;
    }
}
