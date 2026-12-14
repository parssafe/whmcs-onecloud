<?php

namespace WHMCS\Module\Addon\OneCloud;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\OneCloud\Accounts;
use WHMCS\Module\Server\OneCloud\Catalog;
use WHMCS\Module\Server\OneCloud\Runtime;
use WHMCS\Module\Server\OneCloud\OneCloudSync;
use WHMCS\Module\Server\OneCloud\SharedOptions;

if (!defined('WHMCS')) {
    exit;
}
require_once __DIR__ . '/GlobalOptions.php';

final class ProductManager
{
    public const FEATURES = ['network', 'traffic', 'reinstall', 'settings', 'recovery', 'logs', 'password', 'power', 'console', 'ssh'];

    public static function product($id)
    {
        $product = Capsule::table('tblproducts')->where('id', (int) $id)->where('servertype', 'OneCloud')->first();
        if (!$product) {
            throw new \RuntimeException('Select a OneCloud product.');
        }
        return $product;
    }

    public static function load($id)
    {
        $product = self::product($id);
        $policy = Runtime::read('product.' . $id);
        return ['status' => 'success', 'product_settings' => [
            'productid' => (int) $id, 'account' => $product->configoption4 ?: 'legacy',
            'plan' => \OneCloud_extractApiValue($product->configoption1), 'project' => \OneCloud_extractApiValue($product->configoption2) ?: Catalog::MAIN_PROJECT,
            'bandwidth_suspend' => $product->configoption3 !== 'off',
            'hostname_prefix' => $policy['hostname_prefix'] ?? 'cloudvm',
            'features' => Runtime::features(['pid' => $id]), 'notifications' => $policy['notifications'] ?? ['enabled' => false, 'threshold' => 80],
            'os_option' => (int) (SharedOptions::linked($id, 'vmOSimage')->first()->id ?? 0),
            'location_option' => (int) (SharedOptions::linked($id, 'location')->first()->id ?? 0),
            'version' => self::version($product, $policy)], 'message' => 'Product settings loaded.'];
    }

    public static function version($product, array $policy)
    {
        return hash('sha256', json_encode([$product->configoption1, $product->configoption2, $product->configoption3, $product->configoption4, $policy]));
    }

    public static function save(array $input)
    {
        $id = (int) ($input['productid'] ?? 0);
        self::product($id);
        $account = $input['account'] ?? '';
        if (!is_string($account) || empty(Accounts::list()[$account]['active'])) {
            throw new \RuntimeException('Choose an active provisioning account.');
        }
        $plan = \OneCloud_apiIdentifier($input['plan'] ?? '');
        $product = self::product($id);
        if ($plan === '') {
            throw new \InvalidArgumentException('A plan is required.');
        }
        if ($account !== ($product->configoption4 ?: 'legacy') || $plan !== \OneCloud_extractApiValue($product->configoption1)) {
            $api = Accounts::api($account);
            $api->setRequestBudget(18);
            $plans = Catalog::get($api, 'sizes', false, true);
            if (!in_array($plan, array_map('strval', array_column($plans, 'id')), true)) {
                throw new \RuntimeException('Plan or project could not be verified for this account. Refresh the catalog and retry.');
            }
        }
        Accounts::withActive($account, function () use ($id, $account, $plan, $input) {
            Runtime::locked('config.options', function () use ($id, $account, $plan, $input) {
                Capsule::connection()->transaction(function () use ($id, $account, $plan, $input) {
                    $product = self::product($id);
                    $policy = Runtime::read('product.' . $id);
                    if (!hash_equals(self::version($product, $policy), (string) ($input['version'] ?? ''))) {
                        throw new \RuntimeException('Settings changed since loading. Reload this product before saving.');
                    }
                    if ($account !== ($product->configoption4 ?: 'legacy')) {
                        foreach (['vmOSimage', 'location'] as $kind) {
                            foreach (SharedOptions::linked($id, $kind) as $option) {
                                if (Capsule::table('tblproductconfiglinks')->where('gid', $option->gid)->where('pid', '!=', $id)->exists()) {
                                    throw new \RuntimeException('Detach shared options before switching this product to another provider account.');
                                }
                            }
                        }
                    }
                    Capsule::table('tblproducts')->where('id', $id)->update(['configoption1' => $plan, 'configoption4' => $account]);
                });
            });
        });
        return self::load($id) + ['saved' => true];
    }

    public static function defaults()
    {
        $saved = Runtime::read('product.defaults');
        if ($saved) {
            return $saved;
        }
        $features = Runtime::features([]);
        // On first adoption, do not preselect a permission previously disabled on any product.
        foreach (Capsule::table('tblproducts')->where('servertype', 'OneCloud')->pluck('id') as $id) {
            foreach (Runtime::features(['pid' => $id]) as $feature => $enabled) {
                $features[$feature] = $features[$feature] && $enabled;
            }
        }
        return ['hostname_prefix' => 'cloudvm', 'project' => Catalog::MAIN_PROJECT, 'bandwidth_suspend' => true, 'features' => $features];
    }

    public static function saveDefaults(array $input, $apiFactory = null)
    {
        $prefix = $input['hostname_prefix'] ?? '';
        if (!is_string($prefix) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9-]{0,31}$/D', $prefix)) {
            throw new \InvalidArgumentException('Invalid hostname prefix.');
        }
        $project = \OneCloud_apiIdentifier($input['project'] ?? '');
        if ($project === '') {
            throw new \InvalidArgumentException('Select a project.');
        }
        $accounts = Accounts::list();
        // The main project is an API-defined default. Custom UUIDs must exist on every active account.
        if ($project !== Catalog::MAIN_PROJECT) {
            $deadline = microtime(true) + 18;
            foreach ($accounts as $id => $account) {
                if (empty($account['active'])) { continue; }
                $remaining = $deadline - microtime(true);
                if ($remaining < 1) { throw new \RuntimeException('Project verification timed out. No global settings were changed.'); }
                $api = $apiFactory ? $apiFactory($id) : Accounts::api($id);
                $api->setRequestBudget($remaining);
                Catalog::verifyProject($api, $project);
            }
        }
        $features = ['images' => false];
        foreach (self::FEATURES as $feature) {
            $features[$feature] = ($input['features'][$feature] ?? '') === '1';
        }
        Runtime::locked('accounts', function () use ($accounts, $input, $prefix, $project, $features) {
            if ($accounts !== Accounts::list()) { throw new \RuntimeException('Accounts changed. Reload settings before saving.'); }
            Runtime::locked('product.defaults', function () use ($input, $prefix, $project, $features) {
                if (!hash_equals(hash('sha256', json_encode(self::defaults())), (string) ($input['version'] ?? ''))) {
                    throw new \RuntimeException('Global settings changed. Reload before saving.');
                }
                Runtime::write('product.defaults', ['hostname_prefix' => strtolower($prefix), 'project' => $project,
                    'bandwidth_suspend' => ($input['bandwidth_suspend'] ?? '') === '1', 'features' => $features]);
            });
        });
        return ['status' => 'success', 'defaults_version' => hash('sha256', json_encode(self::defaults())),
            'message' => 'Global service settings saved for all products. Existing VM account/project bindings remain unchanged.'];
    }

    public static function options(array $input)
    {
        $id = (int) ($input['productid'] ?? 0);
        self::product($id);
        $account = Accounts::productAccount($id);
        $action = $input['option_action'] ?? '';
        $sync = new OneCloudSync(Accounts::api($account));
        if ($action === 'create_os') {
            throw new \RuntimeException('Refresh Products and use Create Global OS Option in Shared Configurable Options.');
        }
        if ($action === 'locations') {
            return $sync->syncLocationsForProduct($id);
        }
        if ($action === 'templates') {
            throw new \RuntimeException('Use Sync Shared OS Catalog in Shared Configurable Options to update the catalog across all accounts.');
        }
        if ($action === 'bind' && ($input['confirm_binding'] ?? '') === '1') {
            $kind = $input['kind'] ?? '';
            $locations = $kind === 'location' ? $sync->locationsForProduct($id, true, 18) : [];
            SharedOptions::bind($id, $kind, (int) ($input['option_id'] ?? 0), $locations);
            return ['status' => 'success', 'message' => 'Configurable option linked. Matching customer selections were retained; service amounts were not changed.'];
        }
        throw new \RuntimeException('Choose an option action and confirm any rebinding.');
    }

    public static function saveEmail(array $input)
    {
        $threshold = $input['threshold'] ?? 80;
        if (!is_numeric($threshold) || !is_finite((float) $threshold) || $threshold < 1 || $threshold > 100) {
            throw new \InvalidArgumentException('Traffic threshold must be between 1 and 100.');
        }
        $subject = $input['subject'] ?? '';
        $body = $input['body'] ?? '';
        if (!is_string($subject) || trim($subject) === '' || strlen($subject) > 500 || preg_match('/[\r\n]/', $subject)
            || !is_string($body) || trim($body) === '' || strlen($body) > 24000) {
            throw new \InvalidArgumentException('Enter a subject and email body (up to 24 KB).');
        }
        Capsule::connection()->transaction(function () use ($input, $threshold, $subject, $body) {
            Runtime::write('traffic.email', ['subject' => trim($subject), 'body' => $body]);
            Runtime::write('traffic.notifications', ['enabled' => ($input['notify'] ?? '') === '1', 'threshold' => (float) $threshold]);
        });
        return ['status' => 'success', 'message' => 'Global traffic notification settings and email template saved. No email was sent.'];
    }

    public static function bulkOptions(array $input, $apiFactory = null)
    {
        return GlobalOptions::batch($input, $apiFactory);
    }
}
