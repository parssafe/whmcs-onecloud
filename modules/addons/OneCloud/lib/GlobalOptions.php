<?php

namespace WHMCS\Module\Addon\OneCloud;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\OneCloud\{Accounts, Catalog, Ipv4Options, OneCloudSync, Runtime, SharedOptions};

if (!defined('WHMCS')) {
    exit;
}

final class GlobalOptions
{
    public static function createOs()
    {
        $option = SharedOptions::ensureOs('global');
        Runtime::write('shared.os.global', ['option' => $option]);
        return ['status' => 'success', 'message' => 'Global shared OS option #' . $option . ' is ready. Refresh the view, then sync its catalog and apply it to all products.'];
    }

    public static function batch(array $input, $apiFactory = null)
    {
        if (($input['scope'] ?? '') !== 'all' || ($input['confirm_binding'] ?? '') !== '1') {
            throw new \RuntimeException('Confirm applying shared options to all OneCloud products.');
        }
        $kind = $input['kind'] ?? '';
        if (!in_array($kind, ['vmOSimage', 'location', 'ipv4'], true)) {
            throw new \InvalidArgumentException('Invalid option type.');
        }
        $cursor = filter_var($input['cursor'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($cursor === false) {
            throw new \InvalidArgumentException('Invalid option batch cursor.');
        }
        $target = (int) ($input['option_id'] ?? 0);
        if ($kind === 'vmOSimage') {
            SharedOptions::osLinkable(Capsule::table('tblproductconfigoptions')->where('id', $target)->first());
            if (!Capsule::table('tblproductconfigoptionssub')->where('configid', $target)->where('hidden', 0)->exists()) {
                throw new \RuntimeException('Choose a populated OS option. Sync its catalog first.');
            }
            Runtime::write('shared.os.global', ['option' => $target]);
        }
        $profile = $kind === 'ipv4' ? ProductPricing::profile($input) : [];
        if ($profile) {
            Runtime::write('pricing.profile.global', $profile);
        }
        $products = Capsule::table('tblproducts')->where('servertype', 'OneCloud')->where('id', '>', $cursor)->orderBy('id')->limit(6)->get();
        $factory = $apiFactory ?: [Accounts::class, 'api'];
        $deadline = microtime(true) + 16;
        $catalogs = $results = [];
        $last = $cursor;
        foreach ($products->take(5) as $product) {
            $last = (int) $product->id;
            $account = $product->configoption4 ?: 'legacy';
            try {
                if ($kind === 'vmOSimage') {
                    SharedOptions::bind($last, $kind, $target);
                    $result = ['state' => 'linked', 'option' => $target];
                } else {
                    if (!array_key_exists($account, $catalogs)) {
                        $catalogs[$account] = new \RuntimeException('Provider catalog unavailable for this account. Existing options were preserved.');
                        $remaining = $deadline - microtime(true);
                        if ($remaining < 1) {
                            throw new \RuntimeException('Batch time limit reached. Run the global synchronization again to complete this product.');
                        }
                        $api = $factory($account);
                        $api->setRequestBudget($remaining);
                        $api->setRequestTimeouts(3, min(10, $remaining), 1);
                        $sync = new OneCloudSync($api);
                        $data = $kind === 'ipv4' ? array_column(Catalog::get($api, 'sizes', false, true), null, 'id')
                            : $sync->locationsForProduct($last, true, $remaining, $api);
                        $catalogs[$account] = ['data' => $data, 'sync' => $sync];
                    }
                    if ($catalogs[$account] instanceof \Throwable) {
                        throw $catalogs[$account];
                    }
                    $catalog = $catalogs[$account];
                    $current = ProductManager::product($last);
                    if ($current->configoption1 !== $product->configoption1 || ($current->configoption4 ?: 'legacy') !== $account) {
                        throw new \RuntimeException('Product mapping changed while reading its catalog. Run synchronization again.');
                    }
                    if ($kind === 'ipv4') {
                        $result = Ipv4Options::configure($last, $account, $catalog['data'][\OneCloud_extractApiValue($product->configoption1)] ?? [], $profile);
                        if ($result['state'] !== 'included') {
                            $result['monthly_toman'] = $result['monthly_toman'] ?? Ipv4Options::prices($profile, '5.00')['monthly'];
                        }
                    } else {
                        $summary = $catalog['sync']->ensureLocationConfigOption($last, $catalog['data']);
                        $result = ['state' => $summary['available'] > 0 ? 'linked' : 'no_available_locations', 'option' => $summary['option_id']];
                    }
                }
                $results[] = ['product' => $last, 'account' => $account] + $result;
            } catch (\Throwable $error) {
                if (isset($catalogs[$account]) && $catalogs[$account] instanceof \Throwable) {
                    $catalogs[$account] = $error;
                }
                $results[] = ['product' => $last, 'account' => $account, 'state' => 'preserved', 'warning' => Runtime::adminErrorMessage($error)];
            }
            if (microtime(true) >= $deadline) {
                break;
            }
        }
        return ['status' => 'success', 'option_results' => $results,
            'next_cursor' => $products->count() > count($results) ? $last : null,
            'message' => 'Global batch completed. Review preserved products below; existing services and prices were retained.'];
    }

    private static function accounts()
    {
        $ids = [];
        foreach (Accounts::list() as $id => $account) {
            if (!empty($account['active'])) {
                $ids[$id] = true;
            }
        }
        foreach (Capsule::table('tblproducts')->where('servertype', 'OneCloud')->pluck('configoption4') as $account) {
            $ids[$account ?: 'legacy'] = true;
        }
        $ids = array_keys($ids);
        sort($ids);
        return $ids;
    }

    private static function version($option)
    {
        $scopes = [];
        foreach (self::accounts() as $id) {
            $scopes[$id] = Accounts::api($id)->cacheScope();
        }
        return hash('sha256', json_encode([Accounts::list(), $scopes,
            Capsule::table('tblproducts')->where('servertype', 'OneCloud')->orderBy('id')->get(['id', 'configoption1', 'configoption4']),
            Capsule::table('tblproductconfigoptions')->where('id', $option)->first(),
            Capsule::table('tblproductconfigoptionssub')->where('configid', $option)->orderBy('id')->get(),
            Capsule::table('tblproductconfiglinks')->orderBy('gid')->orderBy('pid')->get()]));
    }

    public static function syncOs(array $input, $apiFactory = null)
    {
        if (($input['scope'] ?? '') !== 'all' || ($input['confirm_binding'] ?? '') !== '1') {
            throw new \RuntimeException('Confirm synchronizing the shared OS catalog across all accounts.');
        }
        $option = (int) ($input['option_id'] ?? 0);
        $row = Capsule::table('tblproductconfigoptions')->where('id', $option)->first();
        SharedOptions::osLinkable($row);
        SharedOptions::owned($row, null);
        $cursor = filter_var($input['cursor'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($cursor === false) {
            throw new \InvalidArgumentException('Invalid OS sync cursor.');
        }
        if (!$cursor) {
            $_SESSION['onecloud_global_os'] = ['token' => bin2hex(random_bytes(24)), 'option' => $option, 'admin' => (int) $_SESSION['adminid'],
                'expires' => time() + 600, 'cursor' => 0, 'accounts' => self::accounts(), 'version' => self::version($option), 'templates' => null];
        }
        $job = $_SESSION['onecloud_global_os'] ?? [];
        if (($job['expires'] ?? 0) < time() || ($job['option'] ?? 0) !== $option || ($job['cursor'] ?? -1) !== $cursor
            || ($job['admin'] ?? 0) !== (int) $_SESSION['adminid']
            || ($cursor && (!is_string($input['job_token'] ?? null) || !hash_equals($job['token'], $input['job_token'])))
            || ($job['version'] ?? '') !== self::version($option)) {
            throw new \RuntimeException('Shared OS sync changed or expired. Start synchronization again; existing options were preserved.');
        }
        $factory = $apiFactory ?: [Accounts::class, 'api'];
        $deadline = microtime(true) + 16;
        $results = [];
        foreach (array_slice($job['accounts'], $cursor, 2) as $account) {
            $remaining = $deadline - microtime(true);
            if ($remaining < 1) {
                break;
            }
            $api = $factory($account);
            $api->setRequestBudget($remaining);
            $api->setRequestTimeouts(3, min(10, $remaining), 1);
            $templates = array_column(Catalog::get($api, 'templates', false, true), null, 'TemplateID');
            if (!$templates) {
                throw new \RuntimeException('Account ' . $account . ' returned no verified OS catalog. No shared options were changed.');
            }
            if ($job['templates'] === null) {
                $job['templates'] = $templates;
            } else {
                $job['templates'] = array_filter(array_intersect_key($job['templates'], $templates), function ($template) use ($templates) {
                    return strcasecmp(trim($template['TemplateName']), trim($templates[$template['TemplateID']]['TemplateName'])) === 0;
                });
            }
            $job['cursor']++;
            $results[] = ['account' => $account, 'account_name' => Accounts::list()[$account]['name'] ?? $account, 'state' => 'catalog_verified', 'option' => $option];
        }
        $complete = $job['cursor'] === count($job['accounts']);
        if ($complete) {
            Runtime::locked('accounts', function () use ($job, $option) {
                SharedOptions::syncTemplates(null, $option, array_values($job['templates'] ?? []), function () use ($job, $option) {
                    if ($job['version'] !== self::version($option)) {
                        throw new \RuntimeException('Account or option settings changed. Restart global OS synchronization.');
                    }
                });
            });
            unset($_SESSION['onecloud_global_os']);
        } else {
            $job['expires'] = time() + 600;
            $_SESSION['onecloud_global_os'] = $job;
        }
        return ['status' => 'success', 'job_token' => $job['token'], 'option_results' => $results, 'next_cursor' => $complete ? null : $job['cursor'],
            'message' => $complete ? count($job['templates']) . ' shared operating systems synced across all accounts. Existing IDs, labels and prices were preserved.' : 'Account catalogs checked; shared OS changes will commit only after all accounts succeed.'];
    }
}
