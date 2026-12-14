<?php

namespace WHMCS\Module\Server\OneCloud;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit;
}
require_once __DIR__ . '/Pricing.php';

final class Ipv4Options
{
    public const KIND = 'onecloud_ipv4';
    public const CYCLES = ['monthly' => 1, 'quarterly' => 3, 'semiannually' => 6, 'annually' => 12, 'biennially' => 24, 'triennially' => 36];

    public static function inspect(array $plan)
    {
        $included = null;
        $values = in_array($plan['ipv4'] ?? null, ['included', 'addon', 'none'], true)
            ? [$plan['ipv4']] : [$plan['ipv4_included'] ?? null, $plan['ipv4'] ?? null, $plan['network']['ipv4'] ?? null];
        foreach ($values as $value) {
            if ($value === 'none') {
                return ['state' => 'unknown', 'reason' => 'The provider marks IPv4 unavailable for this plan. No paid option was created.'];
            }
            if (in_array($value, [true, 1, '1', 'included'], true)) {
                $included = true;
                break;
            }
            if (in_array($value, [false, 0, '0', 'optional', 'addon', 'not_included'], true)) {
                $included = false;
            }
        }
        if ($included === null) {
            // Catalog rules confirmed by the operator; explicit API metadata takes precedence.
            $name = strtolower(Catalog::planName($plan));
            $category = strtolower(\OneCloud_scalarText($plan['type'] ?? $plan['category'] ?? $plan['family'] ?? ''));
            if ($name === 'gp1.1-1-10-v6' || preg_match('/^(devd[0-9]|ocxd[-_.])/', $name)
                || in_array($category, ['development', 'development instances'], true)) {
                $included = false;
            } elseif (preg_match('/^(gp[0-9]+[.]|so[0-9]+[.]|ocxp?[-_.])/', $name)
                || in_array($category, ['general purpose', 'general purpose instances', 'public', 'high performance', 'high performance instances', 'professional', 'storage optimized', 'storage optimized instances'], true)) {
                $included = true;
            }
        }
        if ($included === true) {
            return ['state' => 'included'];
        }
        if ($included !== false) {
            return ['state' => 'unknown', 'reason' => 'The catalog does not explicitly confirm whether IPv4 is included. No paid option was created.'];
        }
        $candidates = [];
        $addons = $plan['addons']['available'] ?? $plan['addons'] ?? [];
        foreach (is_array($addons) ? $addons : [] as $addon) {
            if (!is_array($addon) || !in_array(strtolower(\OneCloud_scalarText($addon['type'] ?? $addon['name'] ?? '')), ['ipv4', 'additional ipv4'], true)) {
                continue;
            }
            $id = \OneCloud_apiIdentifier($addon['id'] ?? '');
            $cost = $addon['monthly_price'] ?? null;
            if ($id !== '' && is_numeric($cost) && (float) $cost > 0 && is_finite((float) $cost) && (!isset($addon['currency']) || $addon['currency'] === 'USD')
                && in_array($addon['can_order'] ?? true, [true, 1, '1'], true)) {
                $candidates[] = ['state' => 'optional', 'addon' => $id, 'cost' => number_format((float) $cost, 2, '.', '')];
            }
        }
        return count($candidates) === 1 ? $candidates[0] : ['state' => 'unknown', 'needs_ipv4' => true, 'reason' => 'IPv4 is not included, but its addon ID and monthly USD cost were not verified. No paid option was created.'];
    }

    public static function withFreeIpv6(array $plan, ?array $addons, $required = false, $locationAvailable = null)
    {
        $addons = $addons ?? [];
        if (($plan['ipv6'] ?? '') === 'included') { return $addons; }
        $candidates = [];
        if (($plan['ipv6'] ?? '') === 'addon' && $locationAvailable === true) {
            $available = $plan['addons']['available'] ?? $plan['addons'] ?? [];
            foreach (is_array($available) ? $available : [] as $addon) {
                if (!is_array($addon) || strtolower(\OneCloud_scalarText($addon['type'] ?? '')) !== 'ipv6') { continue; }
                $id = \OneCloud_apiIdentifier($addon['id'] ?? '');
                if ($id !== '' && is_numeric($addon['monthly_price'] ?? null) && (float) $addon['monthly_price'] === 0.0
                    && is_numeric($addon['hourly_price'] ?? null) && (float) $addon['hourly_price'] === 0.0
                    && in_array($addon['can_order'] ?? true, [true, 1, '1'], true)) { $candidates[] = $id; }
            }
        }
        if (count($candidates) === 1) {
            return in_array($candidates[0], $addons, true) ? $addons : array_merge($addons, $candidates);
        }
        if ($required) { throw new \RuntimeException('Free IPv6 could not be verified for this IPv6-only order. No VM was created.'); }
        return $addons;
    }

    public static function prices(array $profile, $cost)
    {
        if (empty($profile['currency']) || !Capsule::table('tblcurrencies')->where('id', $profile['currency'])->exists()) {
            throw new \RuntimeException('Confirm a Toman pricing profile before configuring IPv4.');
        }
        $prices = array_fill_keys(['msetupfee', 'qsetupfee', 'ssetupfee', 'asetupfee', 'bsetupfee', 'tsetupfee'], '0.00');
        foreach (self::CYCLES as $cycle => $months) {
            $prices[$cycle] = Pricing::calculate((float) $cost * $months, $profile['markup'] ?? 0, 1, $profile['usd_toman'] ?? 0, $profile['rounding'] ?? 1);
        }
        return $prices;
    }

    public static function configure($pid, $account, array $plan, array $profile)
    {
        $details = self::inspect($plan);
        if ($details['state'] === 'unknown') {
            throw new \RuntimeException($details['reason']);
        }
        if ($details['state'] === 'included') {
            if (SharedOptions::linked($pid, self::KIND)->count()) {
                throw new \RuntimeException('IPv4 is now included but an older paid option is linked. Review it before accepting orders; existing service selections were preserved.');
            }
            return ['state' => 'included', 'option' => 0];
        }
        if ($details['cost'] !== '5.00') {
            throw new \RuntimeException('Provider IPv4 cost differs from the approved 5.00 USD/month. No billing option was changed.');
        }
        $prices = self::prices($profile, $details['cost']);
        return Runtime::locked('config.options', function () use ($pid, $account, $plan, $details, $profile, $prices) {
            return Capsule::connection()->transaction(function () use ($pid, $account, $plan, $details, $profile, $prices) {
                $product = Capsule::table('tblproducts')->where('id', $pid)->lockForUpdate()->first();
                if (!$product || $product->servertype !== 'OneCloud' || ($product->configoption4 ?: 'legacy') !== $account
                    || \OneCloud_extractApiValue($product->configoption1) !== (string) ($plan['id'] ?? '')) {
                    throw new \RuntimeException('Product mapping changed. Refresh the catalog before configuring IPv4.');
                }
                $policy = Runtime::read('ipv4.product.' . $pid);
                $linked = SharedOptions::linked($pid, self::KIND);
                if ($linked->count()) {
                    if ($linked->count() !== 1 || !$policy || (int) $linked->first()->id !== (int) ($policy['option'] ?? 0)) {
                        throw new \RuntimeException('An unmanaged IPv4 option already exists. Its values and prices were preserved.');
                    }
                    self::assertPolicy($pid, $account, $policy, $details);
                    self::labels($policy['option']);
                    $row = Capsule::table('tblpricing')->where(['type' => 'configoptions', 'relid' => $policy['yes'], 'currency' => $profile['currency']])->first();
                    if ((int) $policy['currency'] !== (int) $profile['currency'] || !$row) {
                        throw new \RuntimeException('IPv4 billing currency differs or its pricing is missing. Existing options were preserved.');
                    }
                    $result = ['state' => 'already_configured', 'option' => $policy['option'], 'monthly_toman' => (string) $row->monthly];
                    foreach ($prices as $cycle => $price) {
                        if ((float) $row->$cycle !== (float) $price) {
                            $result['warning'] = 'Existing IPv4 prices were retained. Use Purchase Prices with Optional IPv4 selected to update new-order prices.';
                            break;
                        }
                    }
                    return $result;
                }
                // Single-option groups are isolated from OS/location groups and customer selections.
                $gid = Capsule::table('tblproductconfiggroups')->insertGetId(['name' => 'OneCloud IPv4 - product ' . $pid, 'description' => 'Optional IPv4 for new OneCloud orders']);
                $option = Capsule::table('tblproductconfigoptions')->insertGetId(['gid' => $gid, 'optionname' => self::KIND . '|IPv4', 'optiontype' => 1, 'qtyminimum' => 0, 'qtymaximum' => 0, 'order' => 0, 'hidden' => '0']);
                $ids = [];
                foreach (self::labelMap() as $value => $label) {
                    $sub = Capsule::table('tblproductconfigoptionssub')->insertGetId(['configid' => $option, 'optionname' => $value . '|' . $label, 'sortorder' => count($ids), 'hidden' => '0']);
                    $ids[$value] = $sub;
                    Capsule::table('tblpricing')->insert(['type' => 'configoptions', 'relid' => $sub, 'currency' => $profile['currency']] + ($value === 'yes' ? $prices : array_fill_keys(array_keys($prices), '0.00')));
                }
                Capsule::table('tblproductconfiglinks')->insert(['gid' => $gid, 'pid' => $pid]);
                Runtime::write('ipv4.product.' . $pid, $details + ['account' => $account, 'plan' => (string) $plan['id'], 'option' => (int) $option, 'yes' => (int) $ids['yes'], 'no' => (int) $ids['no'], 'currency' => (int) $profile['currency']]);
                return ['state' => 'configured', 'option' => (int) $option];
            });
        });
    }

    private static function assertPolicy($pid, $account, array $policy, array $details)
    {
        if (($policy['account'] ?? '') !== $account || $policy['plan'] !== \OneCloud_extractApiValue(Capsule::table('tblproducts')->where('id', $pid)->value('configoption1'))
            || ($details['state'] ?? '') !== 'optional' || $policy['addon'] !== $details['addon'] || $policy['cost'] !== $details['cost']) {
            throw new \RuntimeException('IPv4 catalog or product mapping changed. Review the product IPv4 option before ordering.');
        }
        $linked = SharedOptions::linked($pid, self::KIND);
        if ($linked->count() !== 1 || (int) $linked->first()->id !== (int) $policy['option'] || (int) $linked->first()->optiontype !== 1 || (int) $linked->first()->hidden !== 0) {
            throw new \RuntimeException('The configured IPv4 ordering option is unavailable.');
        }
    }

    private static function labelMap()
    {
        return ['yes' => "\u{0628}\u{0644}\u{0647}", 'no' => "\u{0646}\u{06CC}\u{0627}\u{0632} \u{0646}\u{062F}\u{0627}\u{0631}\u{0645}"];
    }
    private static function labels($id)
    {
        $option = Capsule::table('tblproductconfigoptions')->where('id', $id)->first();
        if (!$option || explode('|', $option->optionname)[0] !== self::KIND
            || Capsule::table('tblproductconfiglinks')->join('tblproducts AS p', 'p.id', '=', 'tblproductconfiglinks.pid')
                ->where('tblproductconfiglinks.gid', $option->gid)->where('p.servertype', '!=', 'OneCloud')->exists()) {
            throw new \RuntimeException('IPv4 option ownership could not be verified. Existing options were preserved.');
        }
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $id)->get() as $sub) {
            $key = explode('|', $sub->optionname, 2)[0];
            if (isset(self::labelMap()[$key])) { Capsule::table('tblproductconfigoptionssub')->where('id', $sub->id)->update(['optionname' => $key . '|' . self::labelMap()[$key]]); }
        }
    }
    public static function relabel()
    {
        return Runtime::locked('config.options', function () {
            return Capsule::connection()->transaction(function () {
                $groups = Capsule::table('tblproductconfiglinks')->join('tblproducts AS p', 'p.id', '=', 'tblproductconfiglinks.pid')
                    ->where('p.servertype', 'OneCloud')->pluck('tblproductconfiglinks.gid')->all();
                foreach (Capsule::table('tblproductconfigoptions')->whereIn('gid', $groups)->where('optionname', 'like', self::KIND . '|%')->get() as $option) { self::labels($option->id); }
            });
        });
    }

    public static function priceRows($product, array $plan, array $profile, array $cycles)
    {
        $policy = Runtime::read('ipv4.product.' . $product->id);
        if (!$policy) { return []; }
        $account = $product->configoption4 ?: 'legacy';
        self::assertPolicy($product->id, $account, $policy, self::inspect($plan));
        if ((int) $profile['currency'] !== (int) $policy['currency']) {
            throw new \RuntimeException('The managed IPv4 currency differs from the selected currency. Its prices were preserved.');
        }
        $price = Capsule::table('tblpricing')->where(['type' => 'configoptions', 'relid' => $policy['yes'], 'currency' => $profile['currency']])->first();
        $new = self::prices($profile, $policy['cost']);
        $rows = [];
        foreach ($cycles as $cycle) {
            if (!$price || !is_numeric($price->$cycle) || $price->$cycle < 0) { continue; }
            $rows[] = ['key' => 'ipv4:' . $product->id . ':' . $cycle, 'type' => 'configoptions', 'product' => (int) $product->id,
                'relid' => (int) $policy['yes'], 'ipv4_policy' => $policy, 'name' => $product->name . ' / Optional IPv4',
                'account' => $account, 'plan' => (string) $product->configoption1, 'cycle' => $cycle, 'cost' => $policy['cost'],
                'old' => (string) $price->$cycle, 'new' => $new[$cycle], 'price_id' => (int) $price->id];
        }
        return $rows;
    }

    public static function verifyPriceRow(array $item)
    {
        $policy = Runtime::read('ipv4.product.' . $item['product']);
        if (!$policy || $policy !== $item['ipv4_policy'] || (int) $policy['yes'] !== $item['relid']) {
            throw new \RuntimeException('IPv4 configuration changed. Preview prices again.');
        }
        self::assertPolicy($item['product'], $item['account'], $policy, $policy);
        $sub = Capsule::table('tblproductconfigoptionssub')->where('id', $item['relid'])->first();
        $option = SharedOptions::linked($item['product'], self::KIND)->first();
        if (!$sub || (int) $sub->configid !== (int) $policy['option'] || (int) $sub->hidden !== 0
            || \OneCloud_extractApiValue($sub->optionname) !== 'yes'
            || Capsule::table('tblproductconfiglinks')->where('gid', $option->gid)->where('pid', '!=', $item['product'])->exists()) {
            throw new \RuntimeException('IPv4 option ownership or choices changed. Preview prices again.');
        }
    }

    public static function addons($pid, $account, $selection, $api, $catalogAccount = null)
    {
        $policy = Runtime::read('ipv4.product.' . $pid);
        if (!$policy) {
            if ($selection !== null || SharedOptions::linked($pid, self::KIND)->count()) {
                throw new \RuntimeException('IPv4 billing is not configured for this product.');
            }
            return null;
        }
        if (!in_array($selection, ['yes', 'no'], true)) {
            throw new \RuntimeException('Choose whether to add IPv4 before ordering this product.');
        }
        $plans = Catalog::get($api, 'sizes', false, true);
        $plans = array_column($plans, null, 'id');
        $details = self::inspect($plans[$policy['plan']] ?? []);
        // Billing belongs to the catalog; addon identity and cost are confirmed on the destination API.
        self::assertPolicy($pid, $catalogAccount ?? $account, $policy, $details);
        return $selection === 'yes' ? [$policy['addon']] : [];
    }

    public static function checkout($pid, $account, $selection, $currency, $cycle, $api, $catalogAccount = null)
    {
        $addons = self::addons($pid, $account, $selection, $api, $catalogAccount);
        if ($addons === null) {
            return;
        }
        $policy = Runtime::read('ipv4.product.' . $pid);
        if ((int) $currency !== $policy['currency'] || !isset(self::CYCLES[$cycle])) {
            throw new \RuntimeException('IPv4 ordering is not configured for this currency or billing cycle.');
        }
        $price = Capsule::table('tblpricing')->where(['type' => 'configoptions', 'relid' => $policy[$selection], 'currency' => $currency])->value($cycle);
        if (!is_numeric($price) || ($selection === 'yes' ? $price <= 0 : (float) $price !== 0.0)) {
            throw new \RuntimeException('The IPv4 option price is unavailable. No order was provisioned.');
        }
    }
}
