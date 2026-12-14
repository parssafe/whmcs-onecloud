<?php

namespace WHMCS\Module\Addon\OneCloud;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\OneCloud\Accounts;
use WHMCS\Module\Server\OneCloud\Runtime;
use WHMCS\Module\Server\OneCloud\Catalog;

if (!defined('WHMCS')) {
    exit;
}
require_once dirname(__DIR__, 3) . '/servers/OneCloud/OneCloud.php';
require_once __DIR__ . '/ProductImport.php';
require_once __DIR__ . '/ProductManager.php';
require_once __DIR__ . '/ProviderRecords.php';
require_once __DIR__ . '/ServiceDiagnostics.php';
require_once __DIR__ . '/AdminNavigation.php';
require_once dirname(__DIR__, 3) . '/servers/OneCloud/lib/ProductStock.php';

final class AdminPanel
{
    public static function permissions()
    {
        if (empty($_SESSION['adminid'])) {
            throw new \RuntimeException('Administrator authentication is required.');
        }
        $username = (string) Capsule::table('tbladmins')->where('id', (int) $_SESSION['adminid'])->value('username');
        $details = $username !== '' ? \localAPI('GetAdminDetails', [], $username) : [];
        if (($details['result'] ?? '') !== 'success' || (int) ($details['adminid'] ?? 0) !== (int) $_SESSION['adminid']) {
            throw new \RuntimeException('Administrator validation failed.');
        }
        $permissions = is_string($details['allowedpermissions'] ?? null) ? array_map('trim', explode(',', $details['allowedpermissions'])) : [];
        if (!in_array('Addon Modules', $permissions, true)) {
            throw new \RuntimeException('Addon Modules permission is required.');
        }
        return $permissions;
    }

    public static function action()
    {
        $permissions = self::permissions();
        \OneCloud_verifyAdminPostRequest();
        $action = is_string($_POST['oc_action'] ?? null) ? $_POST['oc_action'] : '';
        if ($action === 'suspension_review') {
            require_once __DIR__ . '/SuspensionReview.php';
            return ['status' => 'success'] + SuspensionReview::release($_POST);
        }
        if (in_array($action,['operation_review','reconcile'],true)) {
            require_once __DIR__ . '/InventoryAdapter.php'; require_once dirname(__DIR__) . '/shared/OperationReview.php';
            return ['status'=>'success'] + (new \WhmcsProviderOperationReviewV1(new InventoryAdapter()))->close($_POST);
        }
        if (strpos($action, 'inventory_') === 0) {
            require_once __DIR__ . '/InventoryAdapter.php'; require_once dirname(__DIR__) . '/shared/Inventory.php';
            return ['status' => 'success'] + (new \WhmcsProviderInventoryV1(new InventoryAdapter()))->dispatch($action, $_POST);
        }
        if ($action === 'saveOsPolicy') {
            if (!in_array('Configure Addon Modules', $permissions, true) || !in_array('Edit Products/Services', $permissions, true)) {
                throw new \RuntimeException('Module configuration and product editing permissions are required.');
            }
            return ['status' => 'success'] + \WHMCS\Module\Server\OneCloud\OsPolicy::save($_POST);
        }
        $account = is_string($_POST['account'] ?? null) ? $_POST['account'] : 'legacy';
        if ($action === 'diagnoseService') {
            if (!in_array('Configure Addon Modules', $permissions, true) || !in_array('View Clients Products/Services', $permissions, true)) {
                throw new \RuntimeException('Module configuration and service viewing permissions are required.');
            }
            $id = filter_var($_POST['service_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$id || !is_string($_POST['scope'] ?? null)) {
                throw new \InvalidArgumentException('Select a service and diagnostic scope.');
            }
            return ServiceDiagnostics::run($id, $_POST['scope']);
        }
        if (!isset(Accounts::list()[$account]) && !in_array($action, ['saveAccount', 'bulkOptions', 'syncSharedOs', 'createSharedOs', 'pricePreview', 'priceApply', 'stockSync', 'productLoad', 'productOptions', 'saveTrafficEmail', 'saveProductDefaults'], true)) {
            throw new \RuntimeException('Unknown account.');
        }
        if ($action === 'saveProvisioningDefault') {
            if (!in_array('Configure Addon Modules', $permissions, true)) {
                throw new \RuntimeException('Configure Addon Modules permission is required.');
            }
            Accounts::setDefaultAccount($_POST['default_account'] ?? null);
            return ['status' => 'success', 'default_account' => Accounts::defaultAccount(),
                'message' => 'Default provisioning account saved. Existing services and started provisioning requests keep their original accounts.'];
        }
        if (in_array($action, ['stockSync', 'productLoad', 'productSave', 'productOptions', 'bulkOptions', 'syncSharedOs', 'createSharedOs', 'pricePreview', 'priceApply', 'saveTrafficEmail', 'saveProductDefaults'], true)) {
            if (!in_array('Edit Products/Services', $permissions, true)) {
                throw new \RuntimeException('Edit Products/Services permission is required.');
            }
            if (in_array($action, ['saveTrafficEmail', 'saveProductDefaults'], true) && !in_array('Configure Addon Modules', $permissions, true)) {
                throw new \RuntimeException('Configure Addon Modules permission is required.');
            }
            if ($action === 'productLoad') {
                return ProductManager::load((int) ($_POST['productid'] ?? 0));
            }
            if ($action === 'saveProductDefaults') {
                return ProductManager::saveDefaults($_POST);
            }
            if ($action === 'stockSync') {
                $cursor = filter_var($_POST['cursor'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($cursor === false) {
                    throw new \InvalidArgumentException('Invalid stock batch cursor.');
                }
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                return \WHMCS\Module\Server\OneCloud\ProductStock::batch($cursor);
            }
            if ($action === 'productSave') {
                return ProductManager::save($_POST);
            }
            if ($action === 'productOptions') {
                return ProductManager::options($_POST);
            }
            if ($action === 'bulkOptions') {
                return ProductManager::bulkOptions($_POST);
            }
            if ($action === 'syncSharedOs') {
                return GlobalOptions::syncOs($_POST);
            }
            if ($action === 'createSharedOs') {
                return GlobalOptions::createOs();
            }
            if ($action === 'pricePreview') {
                return ProductPricing::preview(null, $_POST);
            }
            if ($action === 'priceApply') {
                return ProductPricing::apply($_POST);
            }
            return ProductManager::saveEmail($_POST);
        }
        if (in_array($action, ['saveSchedule', 'saveSettings'], true)) {
            if (!in_array('Configure Addon Modules', $permissions, true)) {
                throw new \RuntimeException('Configure Addon Modules permission is required.');
            }
            $sync = \WHMCS\Module\Server\OneCloud\OneCloudSync::class;
            $section = $action === 'saveSchedule' ? 'automation' : ($_POST['settings_section'] ?? 'all');
            if (!in_array($section, ['automation', 'api', 'all'], true)) {
                throw new \InvalidArgumentException('Choose a valid settings section.');
            }
            $automation = $section !== 'api';
            $api = $action === 'saveSettings' && $section !== 'automation';
            foreach ($automation ? ['location_schedule', 'inventory_schedule'] : [] as $field) {
                $value = $_POST[$field] ?? '';
                if (!is_string($value) || !isset($sync::locationSyncScheduleOptions()[$value])) {
                    throw new \InvalidArgumentException('Choose a valid schedule.');
                }
            }
            $batch = (int) ($_POST['batch_size'] ?? 5);
            if ($automation && !in_array($batch, [3, 5, 10, 15, 30], true)) {
                throw new \InvalidArgumentException('Invalid batch size.');
            }
            if ($api && !in_array($_POST['prefer_ipv4'] ?? '', ['on', 'off'], true)) {
                throw new \InvalidArgumentException('Choose an API connection preference.');
            }
            Capsule::connection()->transaction(function () use ($sync, $batch, $action, $section, $automation, $api) {
                if ($automation) {
                    \OneCloud_setAddonSetting('LocationSyncSchedule', $_POST['location_schedule']);
                    \OneCloud_setAddonSetting('VmInventorySyncSchedule', $_POST['inventory_schedule']);
                    \OneCloud_setAddonSetting('LocationSyncBatchSize', (string) $batch);
                    $sync::setSyncSetting('Schedule', $_POST['location_schedule']);
                    $sync::setSyncSetting('BatchSize', (string) $batch);
                    if ($action === 'saveSettings') {
                        \OneCloud_setAddonSetting('ProductStockSync', ($_POST['stock_sync'] ?? '') === '1' ? 'on' : 'off');
                    }
                }
                if ($api) {
                    \OneCloud_setAddonSetting('PreferIpv4', $_POST['prefer_ipv4']);
                    \OneCloud_setAddonSetting('ApiDebug', ($_POST['api_debug'] ?? '') === '1' ? 'on' : '');
                }
                if ($section === 'all') {
                    \OneCloud_setAddonSetting('discos', ($_POST['custom_images'] ?? '') === '1' ? 'on' : '');
                }
            });
            return ['status' => 'success', 'message' => 'Module settings saved. Existing credentials, products and services were preserved.'];
        }
        if ($action === 'syncLocations') {
            if (!in_array('Edit Products/Services', $permissions, true)) {
                throw new \RuntimeException('Edit Products/Services permission is required.');
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $sync = new \WHMCS\Module\Server\OneCloud\OneCloudSync();
            $result = $sync->syncLocationsCronBatch(null, 12);
            return ['status' => in_array($result['status'], ['success', 'partial'], true) ? 'success' : 'error',
                'message' => $result['message'], 'summary' => $result];
        }
        if (in_array($action, ['importPreview', 'importApply'], true)) {
            if (!in_array('Create New Products/Services', $permissions, true) || !in_array('Edit Products/Services', $permissions, true)) {
                throw new \RuntimeException('Product creation and editing permissions are required.');
            }
            return $action === 'importPreview' ? ProductImport::preview($account, $_POST) : ProductImport::apply($_POST);
        }
        if (in_array($action, ['saveAccount', 'deleteAccount'], true)) {
            if (!in_array('Configure Addon Modules', $permissions, true)) {
                throw new \RuntimeException('Configure Addon Modules permission is required.');
            }
            if ($action === 'deleteAccount') {
                if (($_POST['confirmation'] ?? '') !== 'DELETE') {
                    throw new \RuntimeException('Account deletion confirmation is required.');
                }
                Accounts::remove($account);
                return ['status' => 'success', 'deleted_account' => $account, 'message' => 'Local account removed. No provider VM, product or invoice was deleted.'];
            }
            $id = Accounts::save(is_string($_POST['account_id'] ?? null) ? $_POST['account_id'] : '', $_POST);
            $record = Accounts::list()[$id];
            return ['status' => 'success', 'message' => 'Account saved. Existing service mappings were preserved.', 'id' => $id,
                'account_record' => ['name' => $record['name'], 'project' => $record['project'], 'active' => $record['active']]];
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if ($action === 'testAccount') {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $api = Accounts::api($account);
            $api->setRequestTimeouts(3, 12, 1);
            $response = $api->ProjectListsResponse();
            Runtime::write('health.' . $account, ['at' => time(), 'ok' => \OneCloud_isApiSuccess($response)]);
            return ['status' => \OneCloud_isApiSuccess($response) ? 'success' : 'error', 'message' => \OneCloud_isApiSuccess($response) ? 'Connection verified.' : \OneCloud_apiMessage($response)];
        }
        if ($action === 'scan') {
            if (!in_array('View Clients Products/Services', $permissions, true)) {
                throw new \RuntimeException('Service viewing permission is required.');
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            return \OneCloud_refreshAdminVmCache(20, 'manual', $account);
        }
        if ($action === 'previewMapping') {
            if (!in_array('View Clients Products/Services', $permissions, true)) {
                throw new \RuntimeException('Service viewing permission is required.');
            }
            $id = is_scalar($_POST['service_id'] ?? null) ? (int) $_POST['service_id'] : 0;
            $vm = \OneCloud_apiIdentifier($_POST['vm_id'] ?? '');
            $service = Capsule::table('tblhosting AS h')->join('tblproducts AS p', 'p.id', '=', 'h.packageid')
                ->where('h.id', $id)->where('p.servertype', 'OneCloud')->select('h.id', 'h.userid', 'h.packageid')->first();
            if (!$service || $vm === '') {
                throw new \RuntimeException('Select a OneCloud service and a valid VM ID.');
            }
            $api = Accounts::api($account);
            $api->setRequestTimeouts(3, 8, 0);
            $info = $api->GetVMInformation($vm);
            if (!\OneCloud_hasUsableVmInfo($info)) {
                throw new \RuntimeException('The selected VM could not be verified in this account.');
            }
            $assignments = \OneCloud_adminVmAssignmentMap($account)[strtolower($vm)] ?? [];
            return ['status' => 'success', 'mapping' => ['service' => $id, 'client' => (int) $service->userid,
                'current_vm' => \OneCloud_serviceVmId(['serviceid' => $id]), 'current_account' => Accounts::serviceAccount(['serviceid' => $id]),
                'proposed_vm' => $vm, 'proposed_account' => $account, 'existing_assignments' => $assignments,
                'hostname' => $info['response']['server_info']['hostname'] ?? ''],
                'message' => 'Read-only mapping preview. Check conflicts before editing oneprovider_vm_id. Account rebinding and remote VM/project transfers are not performed automatically.'];
        }
        if ($action === 'providerList') {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $resource = is_string($_POST['resource'] ?? null) ? $_POST['resource'] : '';
            $project = \OneCloud_apiIdentifier($_POST['project'] ?? '');
            $api = Accounts::api($account);
            $api->setRequestTimeouts(3, 12, 1);
            $api->setRequestBudget(18);
            $response = $api->ReadAccountResource($resource, $project, ['page' => $_POST['page'] ?? 1, 'status' => $_POST['invoice_status'] ?? '']);
            if (!\OneCloud_isApiSuccess($response)) {
                throw new \RuntimeException(\OneCloud_apiMessage($response));
            }
            return ['status' => 'success', 'resource' => $resource,
                'message' => 'Provider records loaded. Provider invoices are separate from WHMCS client invoices.'] + ProviderRecords::normalize($resource, $response);
        }
        if ($action === 'catalog') {
            return Catalog::selection($account, is_string($_POST['kind'] ?? null) ? $_POST['kind'] : 'all');
        }
        throw new \RuntimeException('Unsupported administrator action.');
    }

    public static function render(array $vars)
    {
        $diagnosticRequest = ($_POST['oc_action'] ?? null) === 'diagnoseService';
        $diagnosticPage = $diagnosticRequest && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
            && ($_POST['diagnostic_display'] ?? null) === 'page';
        $diagnosticResult = null;
        try {
            self::permissions();
            if (!empty($_POST['oc_action'])) {
                try {
                    $result = self::action();
                } catch (\Throwable $e) {
                    $result = $diagnosticRequest ? ServiceDiagnostics::failure($_POST['scope'] ?? '', 'request_validation')
                        : ['status' => 'error', 'message' => Runtime::errorMessage($e)];
                }
                if (!$diagnosticPage) {
                    \OneCloud_jsonExit($result);
                }
                $diagnosticResult = $result;
            }
            $tabs = AdminNavigation::titles();
            $tab = AdminNavigation::resolve($_GET['view'] ?? null);
            if ($diagnosticPage) {
                $tab = 'diagnostics';
            }
            $account = is_string($_GET['account'] ?? null) && isset(Accounts::list()[$_GET['account']]) ? $_GET['account'] : 'legacy';
            $e = function ($value) {
                return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            };
            $link = $vars['modulelink'];
            $token = function_exists('generate_token') ? \generate_token('plain') : '';
            include dirname(__DIR__) . '/templates/admin.php';
        } catch (\Throwable $e) {
            if ($diagnosticRequest) {
                $result = ServiceDiagnostics::failure($_POST['scope'] ?? '', 'admin_page');
                if (!$diagnosticPage) {
                    \OneCloud_jsonExit($result);
                }
                echo '<div class="errorbox">Diagnostic incomplete. No service changes were made.</div><pre>'
                    . htmlspecialchars(json_encode($result['diagnostic'], JSON_PRETTY_PRINT), ENT_QUOTES, 'UTF-8') . '</pre>';
                return;
            }
            echo '<div class="errorbox">' . htmlspecialchars(Runtime::errorMessage($e), ENT_QUOTES, 'UTF-8') . '</div>';
        }
    }
}
