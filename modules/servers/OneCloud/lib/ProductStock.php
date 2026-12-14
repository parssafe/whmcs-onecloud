<?php

namespace WHMCS\Module\Server\OneCloud;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit;
}

final class ProductStock
{
    public static function enabled()
    {
        return OneCloud::addonSetting('ProductStockSync', 'on') !== 'off';
    }

    public static function catalog(array $response)
    {
        if (!\OneCloud_isApiSuccess($response) || !is_array($response['response'] ?? null)) {
            throw new \RuntimeException('Provider stock was not confirmed. Existing stock was preserved.');
        }
        $rows = $response['response']['sizes'] ?? $response['response'];
        if (!is_array($rows) || !$rows) {
            throw new \RuntimeException('Provider stock catalog is empty. Existing stock was preserved.');
        }
        $plans = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? \OneCloud_apiIdentifier($row['id'] ?? '') : '';
            if ($id === '' || array_key_exists($id, $plans)) {
                throw new \RuntimeException('Provider stock catalog is ambiguous. Existing stock was preserved.');
            }
            $plans[$id] = self::flag($row['creation_allowed'] ?? null);
        }
        return $plans;
    }

    private static function flag($value)
    {
        if (in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($value, [false, 0, '0', 'false', 'no', 'off'], true)) {
            return false;
        }
        return null;
    }

    public static function locationAvailability($plan, array $locations)
    {
        $seen = false;
        $unknown = false;
        foreach ($locations as $location) {
            $map = $location['plan_availability'] ?? [];
            if (!is_array($map) || !$map) {
                $unknown = true;
                continue;
            }
            if (!array_key_exists($plan, $map)) {
                continue;
            }
            $allowed = self::flag($map[$plan]);
            $available = self::flag($location['available'] ?? null);
            if ($allowed === null || $available === null) {
                $unknown = true;
                continue;
            }
            $seen = true;
            if ($allowed && $available) {
                return true;
            }
        }
        return $seen && !$unknown ? false : null;
    }

    // Verified provider availability owns stock limits; visibility remains independent.
    public static function apply($pid, $account, $plan, $available, $scope = null)
    {
        if (!is_bool($available)) {
            return 'unverified_preserved';
        }
        return Accounts::withActive($account, function () use ($pid, $account, $plan, $available, $scope) {
            if (!self::enabled()) {
                return 'disabled_preserved';
            }
            if ($scope !== null && Accounts::api($account)->cacheScope() !== $scope) {
                throw new \RuntimeException('Account credentials changed. Stock was preserved.');
            }
            return Capsule::connection()->transaction(function () use ($pid, $account, $plan, $available) {
                $product = Capsule::table('tblproducts')->where('id', $pid)->lockForUpdate()->first();
                if (!$product || $product->servertype !== 'OneCloud' || \OneCloud_extractApiValue($product->configoption1) !== $plan
                    || Accounts::provisioningAccount($pid) !== $account) {
                    throw new \RuntimeException('Product routing changed. Stock was preserved.');
                }
                $key = 'stock.product.' . $pid;
                $controlled = \OneCloud_booleanValue($product->stockcontrol, false);
                $qty = (int) $product->qty;
                if ($controlled !== !$available || $qty !== 0) {
                    Capsule::table('tblproducts')->where('id', $pid)->update(['stockcontrol' => $available ? 0 : 1, 'qty' => 0]);
                }
                // Retire pre-RC2.29 restoration snapshots only after verified stock is applied.
                if (Runtime::read($key)) {
                    Runtime::write($key, []);
                }
                return $available ? 'available_unlimited' : 'provider_sold_out';
            });
        });
    }

    public static function batch($cursor = null, $apiFactory = null)
    {
        if (!self::enabled()) {
            return ['status' => 'success', 'option_results' => [], 'next_cursor' => null, 'message' => 'Automatic product stock is disabled.'];
        }
        return Runtime::locked('stock.batch', function () use ($cursor, $apiFactory) {
            $previous = Runtime::read('stock.batch');
            $cursor = $cursor === null ? (int) ($previous['cursor'] ?? 0) : max(0, (int) $cursor);
            $products = Capsule::table('tblproducts')->where('servertype', 'OneCloud')->where('id', '>', $cursor)->orderBy('id')->limit(5)->get();
            $started = microtime(true);
            $catalogs = $locations = $apis = $results = [];
            foreach ($products as $product) {
                if ($results && microtime(true) - $started >= 12) {
                    break;
                }
                $pid = (int) $product->id;
                $row = ['product' => $pid, 'state' => 'unverified_preserved'];
                $stage = 'routing';
                try {
                    $account = Accounts::provisioningAccount($pid);
                    $plan = \OneCloud_apiIdentifier(\OneCloud_extractApiValue($product->configoption1));
                    if ($plan === '') {
                        throw new \RuntimeException('No verified plan mapping. Stock was preserved.');
                    }
                    if (!array_key_exists($account, $catalogs)) {
                        $stage = 'sizes';
                        // Memoize failures too: one failing account must not cost five timeouts.
                        $catalogs[$account] = new \RuntimeException('Account stock could not be verified.');
                        $api = $apiFactory ? $apiFactory($account) : Accounts::api($account);
                        $apis[$account] = $api;
                        $api->setRequestBudget(max(1, 12 - (microtime(true) - $started)));
                        $api->setRequestTimeouts(3, 8, 0);
                        $catalogs[$account] = self::catalog($api->GetSizes());
                    }
                    if ($catalogs[$account] instanceof \Throwable) {
                        throw $catalogs[$account];
                    }
                    $available = $catalogs[$account][$plan] ?? null;
                    if ($available === true) {
                        $stage = 'locations';
                        if (!array_key_exists($account, $locations)) {
                            $locations[$account] = new \RuntimeException('Location stock could not be verified.');
                            $locations[$account] = (new OneCloudSync($apis[$account]))->fetchLocations();
                        }
                        if ($locations[$account] instanceof \Throwable) {
                            throw $locations[$account];
                        }
                        $available = self::locationAvailability($plan, $locations[$account]);
                    }
                    $stage = 'stock_update';
                    $row['state'] = self::apply($pid, $account, $plan, $available, $apis[$account]->cacheScope());
                    if ($available === null) {
                        $row['warning'] = 'The provider did not confirm plan/location availability. Current stock was preserved.';
                    }
                } catch (\Throwable $e) {
                    if ($stage === 'sizes') { $catalogs[$account] = $e; }
                    if ($stage === 'locations' && isset($locations[$account]) && $locations[$account] instanceof \Throwable) { $locations[$account] = $e; }
                    $row['warning'] = '[' . $stage . '] ' . Runtime::adminErrorMessage($e);
                }
                $results[] = $row;
                $cursor = $pid;
            }
            $more = Capsule::table('tblproducts')->where('servertype', 'OneCloud')->where('id', '>', $cursor)->exists();
            $next = $more ? $cursor : null;
            Runtime::write('stock.batch', ['cursor' => $next ?? 0, 'at' => time(), 'results' => $results]);
            return ['status' => 'success', 'option_results' => $results, 'next_cursor' => $next,
                'message' => 'Stock checked for new orders: available plans are unlimited; unavailable plans have zero stock. Unverified stock and product visibility were preserved.'];
        });
    }
}
