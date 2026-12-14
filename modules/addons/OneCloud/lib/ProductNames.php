<?php

namespace WHMCS\Module\Addon\OneCloud;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\OneCloud\Accounts;

if (!defined('WHMCS')) {
    exit;
}

final class ProductNames
{
    public const PREFIXES = ['OCX' => 'ocx', 'OCXP' => 'ocxp', 'OCXD' => 'ocxd', 'STORAGE' => 'ocxs'];

    public static function preview(array $items, $account)
    {
        $products = Capsule::table('tblproducts')->select('id', 'name', 'servertype', 'configoption1', 'configoption4')->orderBy('id')->get();
        foreach (self::PREFIXES as $family => $prefix) {
            $used = $assigned = [];
            foreach ($products as $product) {
                if (!preg_match('/^' . $prefix . '([1-9][0-9]*)1$/iD', (string) $product->name, $match)) {
                    continue;
                }
                $used[(int) $match[1]] = true;
                if ($product->servertype === 'OneCloud' && ($product->configoption4 ?: 'legacy') === $account) {
                    $assigned[\OneCloud_extractApiValue($product->configoption1)] = strtolower($product->name);
                }
            }
            $order = array_keys($items);
            usort($order, function ($a, $b) use ($items, $family) {
                return (($items[$a]['family'] !== $family) <=> ($items[$b]['family'] !== $family))
                    ?: ((float) $items[$a]['cost'] <=> (float) $items[$b]['cost'])
                    ?: strnatcasecmp($items[$a]['plan'], $items[$b]['plan']);
            });
            $number = 1;
            foreach ($order as $index) {
                $plan = $items[$index]['plan'];
                if (!isset($assigned[$plan])) {
                    while (isset($used[$number])) {
                        $number++;
                    }
                    $assigned[$plan] = $prefix . $number . '1';
                    $used[$number++] = true;
                }
                $items[$index]['name_choices'][$family] = $assigned[$plan];
            }
        }
        foreach ($items as &$item) {
            $item['name'] = $item['name_choices'][$item['family']] ?? '';
        }
        unset($item);
        return $items;
    }

    public static function assertAvailable($name, $except = 0)
    {
        if (!preg_match('/^ocx[psd]?[1-9][0-9]*1$/D', $name)) {
            throw new \RuntimeException('Review the generated product name in a fresh import preview.');
        }
        if (Capsule::table('tblproducts')->whereRaw('LOWER(name) = ?', [$name])->where('id', '!=', $except)->exists()) {
            throw new \RuntimeException('This product name is now in use. Refresh the import preview; existing products were preserved.');
        }
    }

    public static function rename($pid, $account, array $item)
    {
        return \WHMCS\Module\Server\OneCloud\Runtime::locked('import.names', function () use ($pid, $account, $item) {
            return Capsule::connection()->transaction(function () use ($pid, $account, $item) {
                $product = Capsule::table('tblproducts')->where('id', $pid)->lockForUpdate()->first();
                if (!$product || $product->servertype !== 'OneCloud' || Accounts::productAccount($pid) !== $account
                    || \OneCloud_extractApiValue($product->configoption1) !== $item['plan']) {
                    throw new \RuntimeException('Product mapping changed. Refresh the import preview before renaming.');
                }
                if ($product->name === $item['name']) {
                    return;
                }
                if (($item['existing_names'][$pid] ?? null) !== $product->name) {
                    throw new \RuntimeException('Product name changed after preview. Refresh before renaming; its current name was preserved.');
                }
                self::assertAvailable($item['name'], $pid);
                Capsule::table('tblproducts')->where('id', $pid)->update(['name' => $item['name']]);
            });
        });
    }
}
