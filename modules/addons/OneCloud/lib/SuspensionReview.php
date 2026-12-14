<?php
namespace WHMCS\Module\Addon\OneCloud;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\OneCloud\{Accounts, Lifecycle, Runtime, PanelIcons};

if (!defined('WHMCS')) { exit; }
require_once __DIR__ . '/InventoryAdapter.php';
require_once dirname(__DIR__) . '/shared/OperationReview.php';

final class SuspensionReview
{
    private static function context($sid, $locked = false)
    {
        $query = Capsule::table('tblhosting')->where('id', $sid);
        if ($locked) { $query->lockForUpdate(); }
        $service = $query->first();
        if (!$service || !in_array($service->domainstatus, ['Active', 'Suspended'], true)
            || trim((string) $service->suspendreason) !== ''
            || Capsule::table('tblproducts')->where('id', $service->packageid)->value('servertype') !== 'OneCloud') {
            throw new \RuntimeException('Resolve the suspension and clear its native WHMCS reason before review.');
        }
        if ($locked) {
            foreach (['suspension.', 'operation.', 'binding.'] as $prefix) {
                Capsule::table('tblconfiguration')->where('setting', 'OneCloudV4.' . $prefix . $sid)->lockForUpdate()->first();
            }
            Capsule::table('tblcustomfieldsvalues')->where('relid', $sid)->lockForUpdate()->get();
        }
        $params = ['serviceid' => $sid, 'pid' => $service->packageid];
        $vm = \OneCloud_serviceVmId($params); $account = Accounts::serviceAccount($params);
        $scope = Accounts::forService($params)->cacheScope();
        if ($vm === '') { throw new \RuntimeException('A pinned VM identity is required.'); }
        $saved = Runtime::read('suspension.' . $sid); $operation = Runtime::read('operation.' . $sid);
        if (Lifecycle::pendingPower($operation)) {
            if (($operation['vm'] ?? '') !== $vm || ($operation['account'] ?? '') !== $account || ($operation['scope'] ?? '') !== $scope) {
                throw new \RuntimeException('Pending power identity differs from the service.');
            }
        } else {
            Runtime::assertNoPendingOperation($operation);
            if (Lifecycle::mayUnsuspend('', $saved) || ($service->domainstatus !== 'Suspended' && !$saved)) {
                throw new \RuntimeException('No blocked suspension hold requires review.');
            }
        }
        $context = ['native' => Lifecycle::nativeGuard($service, true), 'grant_guard' => Lifecycle::nativeGuard($service),
            'binding' => Runtime::read('binding.' . $sid), 'vm' => $vm, 'account' => $account, 'scope' => $scope,
            'saved' => $saved, 'operation' => $operation];
        return $context + ['fingerprint' => hash('sha256', json_encode($context, JSON_THROW_ON_ERROR))];
    }

    public static function release(array $input)
    {
        \WhmcsProviderOperationReviewV1::authorize();
        \OneCloud_verifyAdminPostRequest();
        $sid = filter_var($input['service_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$sid || ($input['hold_resolved'] ?? '') !== '1' || !is_string($input['vm_confirmation'] ?? null)
            || !is_string($input['fingerprint'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $input['fingerprint'])) {
            throw new \RuntimeException('Explicitly confirm the resolved hold and the displayed VM identity.');
        }
        return (new InventoryAdapter())->withBindingLock($sid, function () use ($sid, $input) {
            $context = self::context($sid);
            if (!hash_equals($context['fingerprint'], $input['fingerprint']) || !hash_equals($context['vm'], trim($input['vm_confirmation']))) {
                throw new \RuntimeException('Suspension review is stale. Reload the current service before confirming.');
            }
            $api = Accounts::api($context['account']); $api->setRequestTimeouts(3, 12, 0); $api->setRequestBudget(15);
            $live = $api->GetVMInformation($context['vm']);
            if (!\OneCloud_hasUsableVmInfo($live)) { throw new \RuntimeException('Current VM state is unavailable.'); }
            $live = \OneCloud_normalizeVmInformation($live);
            $data = $live['response'];
            if (($data['server_info']['id'] ?? '') !== $context['vm'] || empty($live['_onecloud_installation_known'])
                || $data['is_installing'] !== false || !in_array($data['server_state']['state'], ['online', 'offline'], true)) {
                throw new \RuntimeException('The exact VM must be verified and not installing before review.');
            }
            Capsule::connection()->transaction(function () use ($sid, $context, $data) {
                $current = self::context($sid, true);
                if (!hash_equals($context['fingerprint'], $current['fingerprint'])) {
                    throw new \RuntimeException('The service changed during review. Existing records were preserved.');
                }
                $archive = Runtime::read('suspension.archive.' . $sid);
                $archive[] = ['suspension' => $current['saved'], 'operation' => $current['operation'], 'native' => $current['native'],
                    'vm' => $current['vm'], 'account' => $current['account'], 'at' => time(), 'reviewed_by' => (int) $_SESSION['adminid'],
                    'observed_state' => $data['server_state']['state']];
                $archive = array_slice($archive, -4);
                while (count($archive) > 1 && strlen(json_encode($archive, JSON_THROW_ON_ERROR)) > 50000) { array_shift($archive); }
                Runtime::write('suspension.archive.' . $sid, $archive);
                Runtime::write('suspension.' . $sid, ['cause' => 'reviewed', 'at' => time(), 'expires' => time() + 900,
                    'reviewed_by' => (int) $_SESSION['adminid'], 'native_guard' => $current['grant_guard'],
                    'vm' => $current['vm'], 'account' => $current['account'], 'scope' => $current['scope']]);
                if (Lifecycle::pendingPower($current['operation'])) {
                    // Close only the reviewed local wait, never claim the old callback succeeded.
                    Runtime::write('operation.' . $sid, ['action' => 'SuspensionReview', 'state' => 'success', 'stage' => 'reviewed',
                        'id' => $current['operation']['id'] ?? bin2hex(random_bytes(12)), 'at' => time(), 'vm' => $current['vm'],
                        'account' => $current['account'], 'scope' => $current['scope'], 'reviewed_by' => (int) $_SESSION['adminid']]);
                }
            });
            Runtime::audit($sid, 'SuspensionReview', 'hold_released_locally');
            return ['message' => 'Local suspension hold reviewed. Use native WHMCS Unsuspend within 15 minutes. No VM command, service status or billing change was sent.'];
        });
    }

    public static function render($url, $token)
    {
        try { \WhmcsProviderOperationReviewV1::authorize(); } catch (\Throwable $e) { return; }
        $escape = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $selected = filter_var($_GET['suspension_service'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
        echo '<form method="get" action="addonmodules.php" data-suspension-lookup class="oc-form"><input type="hidden" name="module" value="OneCloud"><input type="hidden" name="view" value="' . $escape($query['view'] ?? 'logs') . '">';
        echo '<label>Suspension service ID<input name="suspension_service" type="number" min="1" required value="' . ($selected ?: '') . '"></label><button type="submit">' . PanelIcons::render('search') . 'Find suspension hold</button></form>';
        if (isset($_GET['suspension_service']) && !$selected) { echo '<p role="status">Enter a valid service ID.</p>'; return; }
        $rows = Capsule::table('tblhosting')->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
            ->where('tblproducts.servertype', 'OneCloud')->whereIn('tblhosting.domainstatus', ['Active', 'Suspended'])
            ->select('tblhosting.id')->orderBy('tblhosting.id');
        if ($selected) { $rows->where('tblhosting.id', $selected); }
        $rows = $rows->limit($selected ? 1 : 200)->get(); $shown = false;
        foreach ($rows as $row) {
            try { $context = self::context((int) $row->id); } catch (\Throwable $e) { continue; }
            $shown = true;
            echo '<details class="oc-management-section"><summary>' . PanelIcons::render('shield-check') . 'Review suspension hold #' . (int) $row->id . ' / VM ' . $escape($context['vm']) . '</summary>';
            echo '<form method="post" action="' . $escape($url) . '" data-operation-review data-suspension-review>';
            foreach (['oc_action' => 'suspension_review', 'token' => $token, 'service_id' => $row->id, 'fingerprint' => $context['fingerprint']] as $name => $value) {
                echo '<input type="hidden" name="' . $name . '" value="' . $escape($value) . '">';
            }
            echo '<p>Saved cause: ' . $escape($context['saved']['cause'] ?? 'unknown') . '</p><label>Type the VM ID<input name="vm_confirmation" required maxlength="120" dir="ltr" autocomplete="off"></label>';
            echo '<label><input type="checkbox" name="hold_resolved" value="1" required> I resolved the suspension hold, verified the provider state, and authorize native unsuspend.</label>';
            echo '<button type="submit">' . PanelIcons::render('check') . 'Release reviewed hold</button><p data-review-result role="status"></p></form></details>';
        }
        if ($selected && !$shown) { echo '<p role="status">No eligible OneCloud hold found. Check native status, cleared suspension reason and VM binding.</p>'; }
    }
}
