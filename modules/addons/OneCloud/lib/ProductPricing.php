<?php

namespace WHMCS\Module\Addon\OneCloud;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\OneCloud\Accounts;
use WHMCS\Module\Server\OneCloud\Catalog;
use WHMCS\Module\Server\OneCloud\Pricing;
use WHMCS\Module\Server\OneCloud\Runtime;
use WHMCS\Module\Server\OneCloud\Ipv4Options;

if (!defined('WHMCS')) {
    exit;
}
require_once dirname(__DIR__, 3) . '/servers/OneCloud/lib/Pricing.php';

final class ProductPricing
{
    public const CYCLES = ['monthly' => 1, 'quarterly' => 3, 'semiannually' => 6, 'annually' => 12, 'biennially' => 24, 'triennially' => 36];

    public static function profile(array $input)
    {
        $currency = Capsule::table('tblcurrencies')->where('id', (int) ($input['target_currency'] ?? 0))->first();
        if (!$currency || ($input['confirm_toman'] ?? '') !== '1') {
            throw new \InvalidArgumentException('Select the WHMCS currency used for Toman and confirm the units.');
        }
        $rate = $input['usd_toman'] ?? 0;
        $markup = $input['markup'] ?? 0;
        $rounding = $input['rounding'] ?? 1;
        Pricing::calculate(1, $markup, 1, $rate, $rounding);
        return ['currency' => (int) $currency->id, 'code' => $currency->code, 'usd_toman' => (float) $rate, 'markup' => (float) $markup, 'rounding' => (float) $rounding];
    }

    public static function amount($cost, array $profile, $months = 1)
    {
        if (!is_numeric($cost) || !is_finite((float) $cost) || $cost < 0) {
            throw new \RuntimeException('Invalid provider monthly price.');
        }
        return Pricing::calculate((float) $cost * $months, $profile['markup'], 1, $profile['usd_toman'], $profile['rounding']);
    }

    public static function preview($account, array $input, $api = null)
    {
        unset($_SESSION['onecloud_price_preview']);
        $profile = self::profile($input);
        $deadline = microtime(true) + 18;
        $catalogs = $warnings = [];
        $cycles = array_values(array_intersect(array_keys(self::CYCLES), is_array($input['cycles'] ?? null) ? $input['cycles'] : ['monthly']));
        if (!$cycles) {
            throw new \InvalidArgumentException('Select at least one billing cycle.');
        }
        $rows = [];
        foreach (Capsule::table('tblproducts')->where('servertype', 'OneCloud')->orderBy('id')->get() as $product) {
            $productAccount = $product->configoption4 ?: 'legacy';
            if ($account !== null && $productAccount !== $account) {
                continue;
            }
            if (!array_key_exists($productAccount, $catalogs)) {
                $catalogs[$productAccount] = [];
                try {
                    $remaining = $deadline - microtime(true);
                    if ($remaining < 1) {
                        throw new \RuntimeException('Catalog time budget exhausted. Preview again to verify remaining accounts.');
                    }
                    $client = is_callable($api) ? $api($productAccount) : ($api ?: Accounts::api($productAccount));
                    $client->setRequestBudget($remaining);
                    $client->setRequestTimeouts(3, min(10, $remaining), 1);
                    $catalogs[$productAccount] = array_column(Catalog::get($client, 'sizes', false, true), null, 'id');
                    if (!$catalogs[$productAccount]) {
                        throw new \RuntimeException('No verified provider catalog received. Existing prices were preserved.');
                    }
                } catch (\Throwable $error) {
                    $warnings[] = 'Account ' . $productAccount . ': ' . Runtime::adminErrorMessage($error);
                }
            }
            $plans = $catalogs[$productAccount];
            $plan = $plans[\OneCloud_extractApiValue($product->configoption1)] ?? [];
            if (!isset($plan['monthly_price']) || !is_numeric($plan['monthly_price'])) {
                if ($plans) { $warnings[] = 'Product #' . $product->id . ': its mapped plan has no verified monthly cost; its price was preserved.'; }
                continue;
            }
            $price = Capsule::table('tblpricing')->where(['type' => 'product', 'relid' => $product->id, 'currency' => $profile['currency']])->first();
            if (!$price) {
                $warnings[] = 'Product #' . $product->id . ': no native product price exists for the selected currency; no price was created.';
                continue;
            }
            foreach ($cycles as $cycle) {
                if (!is_numeric($price->$cycle) || $price->$cycle < 0) {
                    continue;
                }
                $rows[] = ['key' => $product->id . ':' . $cycle, 'product' => (int) $product->id, 'name' => $product->name, 'account' => $productAccount,
                    'plan' => (string) $product->configoption1, 'cycle' => $cycle, 'cost' => (string) $plan['monthly_price'],
                    'old' => (string) $price->$cycle, 'new' => self::amount($plan['monthly_price'], $profile, self::CYCLES[$cycle]), 'price_id' => (int) $price->id];
            }
            if (($input['include_ipv4'] ?? '') === '1') {
                try {
                    $rows = array_merge($rows, Ipv4Options::priceRows($product, $plan, $profile, $cycles));
                } catch (\Throwable $error) {
                    $warnings[] = 'Product #' . $product->id . ' IPv4: ' . Runtime::adminErrorMessage($error);
                }
            }
        }
        if (!$rows || count($rows) > 1200) {
            throw new \RuntimeException('No enabled product prices found, or the preview exceeds 1200 rows.');
        }
        $_SESSION['onecloud_price_preview'] = ['token' => bin2hex(random_bytes(24)), 'expires' => time() + 300,
            'admin' => (int) $_SESSION['adminid'], 'account' => $account, 'profile' => $profile, 'items' => $rows];
        Runtime::write('pricing.profile.global', $profile);
        return ['status' => 'success', 'price_preview' => $_SESSION['onecloud_price_preview'],
            'message' => 'Review product and selected IPv4 purchase prices across all accounts. Disabled cycles, setup fees, services and invoices remain unchanged.' . ($warnings ? ' Unverified items were excluded: ' . implode(' ', $warnings) : '')];
    }

    public static function importRows($product, array $plan, array $profile)
    {
        $price = Capsule::table('tblpricing')->where(['type' => 'product', 'relid' => $product->id, 'currency' => $profile['currency']])->first();
        if (!$price) { throw new \RuntimeException('No native price exists in the selected currency. Configure it before repricing this product.'); }
        $rows = [];
        foreach (self::CYCLES as $cycle => $months) {
            if (!is_numeric($price->$cycle) || $price->$cycle < 0) { continue; }
            $rows[] = ['key' => $product->id . ':' . $cycle, 'product' => (int) $product->id, 'name' => $product->name,
                'account' => $product->configoption4 ?: 'legacy', 'plan' => (string) $product->configoption1,
                'cycle' => $cycle, 'cost' => (string) $plan['monthly_price'], 'old' => (string) $price->$cycle,
                'new' => self::amount($plan['monthly_price'], $profile, $months), 'price_id' => (int) $price->id];
        }
        return array_merge($rows, Ipv4Options::priceRows($product, $plan, $profile, array_keys(self::CYCLES)));
    }

    /** Apply reviewed native purchase prices atomically; never touch service or invoice rows. */
    public static function applyRows(array $items, array $profile, $replay = false)
    {
        Runtime::locked('config.options', function () use ($items, $profile, $replay) {
            Capsule::connection()->transaction(function () use ($items, $profile, $replay) {
                foreach ($items as $item) {
                    $product = Capsule::table('tblproducts')->where('id', $item['product'])->lockForUpdate()->first();
                    if (!$product || $product->servertype !== 'OneCloud' || ($product->configoption4 ?: 'legacy') !== $item['account'] || $product->configoption1 !== $item['plan']) {
                        throw new \RuntimeException('A product mapping changed. Preview prices again.');
                    }
                    $type = $item['type'] ?? 'product';
                    if ($type === 'configoptions') { Ipv4Options::verifyPriceRow($item); }
                    $row = Capsule::table('tblpricing')->where(['id' => $item['price_id'], 'type' => $type, 'relid' => $item['relid'] ?? $item['product'], 'currency' => $profile['currency']])->lockForUpdate()->first();
                    $cycle = $item['cycle'];
                    if (!$row || ((string) $row->$cycle !== $item['old'] && !($replay && is_numeric($row->$cycle) && (float) $row->$cycle === (float) $item['new']))) {
                        throw new \RuntimeException('A price changed since preview. No changes applied; preview again.');
                    }
                    Capsule::table('tblpricing')->where('id', $row->id)->update([$cycle => $item['new']]);
                    // Explicit catalog prices must not be overridden by the legacy live cart quote mode.
                    $policy = Runtime::read('product.' . $item['product']);
                    $policy['pricing']['mode'] = 'manual';
                    Runtime::write('product.' . $item['product'], $policy);
                }
            });
        });
    }

    public static function apply(array $input)
    {
        $preview = $_SESSION['onecloud_price_preview'] ?? [];
        if (($preview['expires'] ?? 0) < time() || (int) ($preview['admin'] ?? 0) !== (int) $_SESSION['adminid']
            || !is_string($input['preview_token'] ?? null) || !hash_equals($preview['token'] ?? '', $input['preview_token'])) {
            throw new \RuntimeException('Price preview expired. Preview prices again.');
        }
        $selected = is_array($input['prices'] ?? null) ? array_unique($input['prices']) : [];
        $known = array_column($preview['items'], null, 'key');
        if (!$selected || count($selected) > 1200 || array_diff($selected, array_keys($known))) {
            throw new \RuntimeException('Select prices from the current preview.');
        }
        self::applyRows(array_map(function ($key) use ($known) { return $known[$key]; }, $selected), $preview['profile']);
        unset($_SESSION['onecloud_price_preview']);
        if (function_exists('logActivity')) {
            try {
                \logActivity('OneCloud admin #' . (int) $_SESSION['adminid'] . ' applied ' . count($selected) . ' product purchase prices. Services and invoices untouched.');
            } catch (\Throwable $error) {
                // Native prices have already committed; logging cannot turn that into a failed update.
            }
        }
        return ['status' => 'success', 'message' => count($selected) . ' product prices updated for new purchases only.'];
    }
}
