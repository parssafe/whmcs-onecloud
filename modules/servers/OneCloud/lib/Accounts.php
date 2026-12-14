<?php

namespace WHMCS\Module\Server\OneCloud;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit;
}
require_once __DIR__ . '/Runtime.php';

final class Accounts
{
    public static function list()
    {
        $accounts = Runtime::read('accounts');
        $accounts['legacy'] = array_merge(['name' => 'Existing OneCloud account', 'active' => true, 'base_url' => 'https://api.oneprovider.com', 'project' => '000-000'], $accounts['legacy'] ?? []);
        return $accounts;
    }

    public static function validateBaseUrl($url)
    {
        if (!is_string($url) || rtrim($url, '/') !== 'https://api.oneprovider.com') {
            throw new \InvalidArgumentException('Only the official HTTPS OneProvider API origin is allowed.');
        }
        return 'https://api.oneprovider.com';
    }

    public static function save($id, array $input)
    {
        return Runtime::locked('accounts', function () use ($id, $input) {
            $accounts = Runtime::read('accounts');
            if ($id === '') {
                if (count($accounts) >= 25) {
                    throw new \RuntimeException('Account limit reached.');
                }
                $id = bin2hex(random_bytes(8));
            } elseif ($id !== 'legacy' && !isset($accounts[$id])) {
                throw new \InvalidArgumentException('Unknown account.');
            }
            $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
            if ($name === '' || strlen($name) > 120) {
                throw new \InvalidArgumentException('An account name is required.');
            }
            $record = $accounts[$id] ?? [];
            if ($id === 'legacy') {
                foreach (['api_key' => 'ApiKey', 'client_key' => 'ClientKey'] as $key => $setting) {
                    if (empty($record[$key]) && OneCloud::addonSetting($setting) !== '') {
                        $record[$key] = \encrypt(OneCloud::addonSetting($setting));
                    }
                }
            }
            foreach (['api_key', 'client_key'] as $key) {
                $secret = $input[$key] ?? '';
                if (!is_string($secret) || strlen($secret) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $secret)) {
                    throw new \InvalidArgumentException('Invalid API credential.');
                }
                if ($secret !== '') {
                    $record[$key] = \encrypt($secret);
                }
                if (empty($record[$key])) {
                    throw new \InvalidArgumentException('Both API credentials are required.');
                }
            }
            $record['name'] = $name;
            $record['base_url'] = self::validateBaseUrl($input['base_url'] ?? 'https://api.oneprovider.com');
            $record['active'] = !empty($input['active']);
            if (!$record['active'] && self::defaultAccount() === $id) {
                throw new \RuntimeException('Choose another default provisioning account before deactivating this account.');
            }
            $record['project'] = \OneCloud_apiIdentifier($input['project'] ?? '') ?: '000-000';
            $accounts[$id] = $record;
            Capsule::connection()->transaction(function () use ($accounts, $id) {
                Runtime::write('accounts', $accounts);
                if ($id === 'legacy') {
                    // Remove obsolete plaintext copies only after their encrypted replacement is saved.
                    Capsule::table('tbladdonmodules')->where('module', 'OneCloud')->whereIn('setting', ['ApiKey', 'ClientKey'])->update(['value' => '']);
                }
            });
            if ($id === 'legacy') {
                OneCloud::updateAddonSettingCache('ApiKey', '');
                OneCloud::updateAddonSettingCache('ClientKey', '');
            }
            return $id;
        });
    }

    public static function credentials($id)
    {
        $id = $id === '' ? 'legacy' : $id;
        $accounts = self::list();
        if ($id === 'legacy' && empty($accounts['legacy']['api_key'])) {
            return null;
        }
        if (!isset($accounts[$id])) {
            throw new \RuntimeException('The service account mapping is unavailable.');
        }
        $account = $accounts[$id];
        self::validateBaseUrl($account['base_url']);
        return ['base_url' => $account['base_url'], 'api_key' => \decrypt($account['api_key']), 'client_key' => \decrypt($account['client_key'])];
    }

    public static function remove($id)
    {
        return Runtime::locked('accounts', function () use ($id) {
            $accounts = Runtime::read('accounts');
            if ($id === 'legacy') {
                throw new \RuntimeException('The default account is retained for existing unbound services. Edit its credentials or deactivate new provisioning instead.');
            }
            if (!isset($accounts[$id])) {
                throw new \RuntimeException('Unknown account.');
            }
            if (self::defaultAccount() === $id) {
                throw new \RuntimeException('The default provisioning account cannot be deleted. Choose another default first.');
            }
            if (!empty($accounts[$id]['active'])) {
                throw new \RuntimeException('Deactivate this account and save before deleting it.');
            }
            if (Capsule::table('tblproducts')->where('servertype', 'OneCloud')->where('configoption4', $id)->exists()) {
                throw new \RuntimeException('This account is used by products. Reassign those products before deleting it.');
            }
            foreach (Capsule::table('tblconfiguration')->where('setting', 'like', 'OneCloudV4.binding.%')->pluck('value') as $value) {
                $binding = json_decode($value, true);
                if (!is_array($binding)) {
                    throw new \RuntimeException('Service bindings could not be verified. Account deletion was stopped.');
                }
                if (is_array($binding) && ($binding['account'] ?? '') === $id) {
                    throw new \RuntimeException('This account is used by service bindings and cannot be deleted.');
                }
            }
            unset($accounts[$id]);
            Runtime::write('accounts', $accounts);
        });
    }

    public static function productAccount($productId)
    {
        $id = (string) Capsule::table('tblproducts')->where('id', (int) $productId)->value('configoption4');
        return $id !== '' ? $id : 'legacy';
    }

    public static function withActive($id, callable $callback)
    {
        return Runtime::locked('accounts', function () use ($id, $callback) {
            if (empty(self::list()[$id]['active'])) {
                throw new \RuntimeException('The provisioning account is inactive or was removed.');
            }
            return $callback();
        });
    }

    public static function defaultAccount()
    {
        $value = Capsule::table('tblconfiguration')->where('setting', 'OneCloudV4.provisioning')->value('value');
        if ($value === null) {
            return '';
        }
        $setting = json_decode($value, true);
        if (!is_array($setting) || !is_string($setting['account'] ?? null)) {
            throw new \RuntimeException('The default provisioning account setting is invalid. Save it again in Accounts.');
        }
        return $setting['account'];
    }

    public static function setDefaultAccount($id)
    {
        return Runtime::locked('accounts', function () use ($id) {
            if (!is_string($id) || ($id !== '' && empty(self::list()[$id]['active']))) {
                throw new \InvalidArgumentException('Choose an active default provisioning account.');
            }
            Runtime::write('provisioning', ['account' => $id]);
        });
    }

    public static function provisioningAccount($productId)
    {
        $id = self::defaultAccount() ?: self::productAccount($productId);
        if (empty(self::list()[$id]['active'])) {
            throw new \RuntimeException('The provisioning account is inactive or was removed.');
        }
        return $id;
    }

    private static function binding($serviceId)
    {
        $value = Capsule::table('tblconfiguration')->where('setting', 'OneCloudV4.binding.' . $serviceId)->value('value');
        // Damaged records must never select a different account; missing records retain legacy behavior.
        if ($value === null) {
            return [];
        }
        $binding = json_decode($value, true);
        if (!is_array($binding) || ($binding && (!is_string($binding['account'] ?? null) || $binding['account'] === ''))) {
            throw new \RuntimeException('The service account binding is invalid. Provisioning and management were stopped.');
        }
        return $binding;
    }

    public static function serviceAccount(array $params, $provision = false)
    {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $binding = self::binding($serviceId);
        if (!empty($binding['account'])) {
            return (string) $binding['account'];
        }
        // Existing unbound services always retain the original account, independent of product edits.
        if (!$provision || \OneCloud_serviceVmId($params) !== '') {
            return 'legacy';
        }
        if ($serviceId <= 0) {
            throw new \InvalidArgumentException('A valid service ID is required before assigning an account.');
        }
        return Runtime::locked('accounts', function () use ($serviceId, $params) {
            $binding = self::binding($serviceId);
            if (!empty($binding['account'])) {
                return $binding['account'];
            }
            $pid = $params['pid'] ?? $params['packageid'] ?? 0;
            $id = self::provisioningAccount($pid);
            $override = self::defaultAccount() !== '';
            $defaults = Runtime::read('product.defaults');
            $project = $defaults['project'] ?? ($override ? (self::list()[$id]['project'] ?? '000-000') : ($params['configoption2'] ?? ''));
            Runtime::write('binding.' . $serviceId, [
                'account' => $id, 'catalog_account' => self::productAccount($pid),
                'plan' => \OneCloud_apiIdentifier(\OneCloud_extractApiValue($params['configoption1'] ?? '')),
                'project' => \OneCloud_apiIdentifier(\OneCloud_extractApiValue($project)),
                'project_from_default' => $override || array_key_exists('project', $defaults), 'at' => time(),
            ]);
            return $id;
        });
    }

    public static function api($id = 'legacy')
    {
        return new OneCloud(false, self::credentials($id));
    }

    public static function forService(array $params, $provision = false)
    {
        return self::api(self::serviceAccount($params, $provision));
    }
}
