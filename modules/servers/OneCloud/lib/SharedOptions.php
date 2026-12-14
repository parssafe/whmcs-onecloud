<?php

namespace WHMCS\Module\Server\OneCloud;

use WHMCS\Database\Capsule;
require_once __DIR__ . '/OsPolicy.php';

if (!defined('WHMCS')) {
    exit;
}

final class SharedOptions
{
    public static function preferredOs($account)
    {
        $global = Runtime::read('shared.os.global');
        return (int) ($global['option'] ?? (Runtime::read('shared.os.' . $account)['option'] ?? 0));
    }

    public static function ensureOs($account)
    {
        $preferred = self::preferredOs($account);
        if ($preferred) {
            $option = Capsule::table('tblproductconfigoptions')->where('id', $preferred)->first();
            self::osLinkable($option);
            if (explode('|', $option->optionname, 2)[0] !== 'vmOSimage') {
                throw new \RuntimeException('The default shared OS option is no longer an OS option.');
            }
            return (int) $preferred;
        }
        return Runtime::locked('config.options', function () use ($account) {
            return Capsule::connection()->transaction(function () use ($account) {
                $name = 'OneCloud OS - ' . $account;
                $gid = Capsule::table('tblproductconfiggroups')->where('name', $name)->value('id');
                if (!$gid) {
                    $gid = Capsule::table('tblproductconfiggroups')->insertGetId(['name' => $name, 'description' => 'Shared OneCloud operating systems']);
                }
                $option = Capsule::table('tblproductconfigoptions')->where('gid', $gid)->where('optionname', 'like', 'vmOSimage|%')->first();
                if ($option) {
                    self::owned($option, $account === 'global' ? null : $account);
                    return (int) $option->id;
                }
                return Capsule::table('tblproductconfigoptions')->insertGetId(['gid' => $gid, 'optionname' => 'vmOSimage|Operating System', 'optiontype' => 1, 'qtyminimum' => 0, 'qtymaximum' => 0, 'order' => 0, 'hidden' => '0']);
            });
        });
    }

    public static function reusableLocationGroup($pid, array $locations)
    {
        foreach (self::inventory() as $candidate) {
            if (explode('|', $candidate->optionname, 2)[0] !== 'location' || strpos($candidate->group_name, OneCloudSync::GROUP_NAME) !== 0) {
                continue;
            }
            if (Capsule::table('tblproductconfigoptions')->where('gid', $candidate->gid)->count() !== 1 || !Capsule::table('tblproductconfiglinks')->where('gid', $candidate->gid)->exists()) {
                continue;
            }
            $option = Capsule::table('tblproductconfigoptions')->where('id', $candidate->id)->first();
            try {
                if ((int) $option->hidden !== 0 || (int) $option->optiontype !== 1 || !self::freeLocationPrices($option->id)) {
                    continue;
                }
                self::assertLocationSharing($option, $pid, $locations);
            } catch (\RuntimeException $e) {
                continue;
            }
            Capsule::table('tblproductconfiglinks')->insert(['pid' => $pid, 'gid' => $candidate->gid]);
            return (int) $candidate->gid;
        }
        return 0;
    }

    private static function freeLocationPrices($optionId)
    {
        $values = self::optionValues($optionId);
        if (!$values) {
            return false;
        }
        $currencies = Capsule::table('tblcurrencies')->count();
        foreach ($values as $value) {
            if (count($value['prices']) !== $currencies) {
                return false;
            }
            foreach ($value['prices'] as $fields) {
                foreach ($fields as $amount) {
                    if (!is_numeric($amount) || (float) $amount !== 0.0) {
                        return false;
                    }
                }
            }
        }
        return true;
    }

    public static function linked($pid, $kind)
    {
        return Capsule::table('tblproductconfigoptions AS o')->join('tblproductconfiglinks AS l', 'l.gid', '=', 'o.gid')
            ->where('l.pid', (int) $pid)->where(function ($query) use ($kind) {
                $query->where('o.optionname', $kind)->orWhereRaw("o.optionname LIKE ? ESCAPE '!'", [strtr($kind, ['!' => '!!', '%' => '!%', '_' => '!_']) . '|%']);
            })->select('o.*')->distinct()->get();
    }

    public static function inventory()
    {
        return Capsule::table('tblproductconfigoptions AS o')->join('tblproductconfiggroups AS g', 'g.id', '=', 'o.gid')
            ->where(function ($query) {
                foreach (['location', 'vmOSimage'] as $kind) {
                    $query->orWhere('o.optionname', $kind)->orWhere('o.optionname', 'like', $kind . '|%');
                }
            })->select('o.id', 'o.gid', 'o.optionname', 'g.name AS group_name')->orderBy('o.id')->get();
    }

    public static function owned($option, $account)
    {
        if (!$option || !in_array((int) $option->optiontype, [1, 2], true)) {
            throw new \RuntimeException('Choose a dropdown or radio configurable option.');
        }
        $products = Capsule::table('tblproductconfiglinks AS l')->join('tblproducts AS p', 'p.id', '=', 'l.pid')
            ->where('l.gid', $option->gid)->select('p.*')->get();
        foreach ($products as $product) {
            if ($product->servertype !== 'OneCloud' || ($account !== null && ($product->configoption4 ?: 'legacy') !== $account)) {
                throw new \RuntimeException('Option group #' . (int) $option->gid . ' is also linked to product #' . (int) $product->id . ' (' . $product->servertype . ', account ' . ($product->configoption4 ?: 'legacy') . '). Its catalog cannot be changed from this account. Reuse the OS option without syncing it, or select an isolated group.');
            }
        }
        return $products;
    }

    public static function osLinkable($option)
    {
        if (!$option || !in_array((int) $option->optiontype, [1, 2], true) || explode('|', $option->optionname, 2)[0] !== 'vmOSimage'
            || Capsule::table('tblproductconfigoptions')->where('gid', $option->gid)->count() !== 1) {
            throw new \RuntimeException('Choose a single-option operating system dropdown or radio group. Mixed groups were preserved.');
        }
    }

    public static function osSharedOutsideAccount($option, $account)
    {
        self::osLinkable($option);
        try {
            self::owned($option, $account);
            return false;
        } catch (\RuntimeException $error) {
            return true;
        }
    }

    public static function locationSignature($plan, array $locations)
    {
        $map = [];
        $hasMetadata = false;
        foreach ($locations as $location) {
            $availability = $location['plan_availability'] ?? [];
            $hasMetadata = $hasMetadata || !empty($availability);
            $map[(string) $location['api_id']] = !empty($location['available']) && !empty($availability[strtolower((string) $plan)]);
        }
        if (!$hasMetadata || !$map) {
            throw new \RuntimeException('Plan availability is not verified. Existing options were preserved.');
        }
        ksort($map);
        return hash('sha256', json_encode($map));
    }

    public static function assertLocationSharing($option, $pid, array $locations)
    {
        $product = Capsule::table('tblproducts')->where('id', (int) $pid)->first();
        $signature = self::locationSignature(OneCloudSync::extractApiValue($product->configoption1), $locations);
        foreach (self::owned($option, Accounts::productAccount($pid)) as $linked) {
            if (self::locationSignature(OneCloudSync::extractApiValue($linked->configoption1), $locations) !== $signature) {
                throw new \RuntimeException('Linked plans now have different location availability. Select a separate location option for this product before syncing. Checkout still validates live availability.');
            }
        }
    }

    public static function bind($pid, $kind, $targetId, array $locations = [], $equivalentSource = 0)
    {
        if (!in_array($kind, ['vmOSimage', 'location'], true)) {
            throw new \InvalidArgumentException('Invalid option type.');
        }
        return Runtime::locked('config.options', function () use ($pid, $kind, $targetId, $locations, $equivalentSource) {
            return Capsule::connection()->transaction(function () use ($pid, $kind, $targetId, $locations, $equivalentSource) {
                $target = Capsule::table('tblproductconfigoptions')->where('id', (int) $targetId)->first();
                if (!$target || explode('|', $target->optionname, 2)[0] !== $kind) {
                    throw new \RuntimeException('Choose a matching configurable option.');
                }
                if (!Capsule::table('tblproducts')->where('id', $pid)->where('servertype', 'OneCloud')->exists()) {
                    throw new \RuntimeException('Select a OneCloud product.');
                }
                if ($kind === 'vmOSimage') {
                    self::osLinkable($target);
                } else {
                    self::owned($target, Accounts::productAccount($pid));
                }
                if ($kind === 'location') {
                    self::assertLocationSharing($target, $pid, $locations);
                }
                $sources = self::linked($pid, $kind);
                if ($sources->count() > 1) {
                    throw new \RuntimeException('Multiple matching options are linked. Resolve duplicate groups in WHMCS before rebinding.');
                }
                $source = $sources->first();
                if ($equivalentSource && (!$source || (int) $source->id !== (int) $equivalentSource
                    || (int) $source->optiontype !== (int) $target->optiontype
                    || self::optionValues($source->id) !== self::optionValues($target->id))) {
                    throw new \RuntimeException('Location option values or prices differ; existing group preserved.');
                }
                if ($source && (int) $source->id === (int) $target->id) {
                    return;
                }
                // WHMCS links whole groups, so detaching a mixed group would change unrelated options.
                foreach (array_filter([$source, $target]) as $option) {
                    if (Capsule::table('tblproductconfigoptions')->where('gid', $option->gid)->count() !== 1) {
                        throw new \RuntimeException('Automatic rebinding requires single-option groups; this group also contains other options. Its links were preserved.');
                    }
                }
                if ($source) {
                    if ($kind !== 'vmOSimage') {
                        self::owned($source, Accounts::productAccount($pid));
                    }
                    self::migrateSelections($pid, $source, $target);
                }
                if (!Capsule::table('tblproductconfiglinks')->where(['pid' => $pid, 'gid' => $target->gid])->exists()) {
                    Capsule::table('tblproductconfiglinks')->insert(['pid' => $pid, 'gid' => $target->gid]);
                }
                if ($source) {
                    Capsule::table('tblproductconfiglinks')->where(['pid' => $pid, 'gid' => $source->gid])->delete();
                }
            });
        });
    }

    public static function autoShareLocations($pid, array $locations)
    {
        $source = self::linked($pid, 'location')->first();
        if (!$source) {
            return 0;
        }
        foreach (self::inventory() as $candidate) {
            if ((int) $candidate->id >= (int) $source->id || explode('|', $candidate->optionname, 2)[0] !== 'location') {
                continue;
            }
            if (!Capsule::table('tblproductconfiglinks')->where('gid', $candidate->gid)->exists()) {
                continue;
            }
            try {
                // Recheck under the same lock as the native link/selection transaction.
                self::bind($pid, 'location', $candidate->id, $locations, $source->id);
                return (int) $candidate->id;
            } catch (\RuntimeException $e) {
                // An incompatible candidate stays separate; try the next compatible group.
            }
        }
        return (int) $source->id;
    }

    private static function optionValues($id)
    {
        $values = [];
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $id)->get() as $sub) {
            $apiId = OneCloudSync::extractApiValue($sub->optionname);
            if ($apiId === '' || isset($values[$apiId])) {
                throw new \RuntimeException('Duplicate or missing option API ID.');
            }
            $prices = [];
            foreach (Capsule::table('tblpricing')->where(['type' => 'configoptions', 'relid' => $sub->id])->get() as $price) {
                $fields = (array) $price;
                unset($fields['id'], $fields['type'], $fields['relid'], $fields['currency']);
                $prices[(string) $price->currency] = array_map(function ($value) {
                    return (string) $value;
                }, $fields);
                ksort($prices[(string) $price->currency]);
            }
            if (!$prices) {
                throw new \RuntimeException('Option pricing is incomplete.');
            }
            ksort($prices);
            $values[$apiId] = ['hidden' => (string) $sub->hidden === '1', 'prices' => $prices];
        }
        ksort($values);
        return $values;
    }

    private static function migrateSelections($pid, $source, $target)
    {
        $targets = [];
        foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $target->id)->get() as $sub) {
            $id = OneCloudSync::extractApiValue($sub->optionname);
            if (isset($targets[$id])) {
                throw new \RuntimeException('The target option contains duplicate API IDs.');
            }
            $targets[$id] = $sub;
        }
        $selections = Capsule::table('tblhostingconfigoptions AS c')->join('tblhosting AS h', 'h.id', '=', 'c.relid')
            ->where('h.packageid', $pid)->where('c.configid', $source->id)->select('c.*')->get();
        foreach ($selections as $selection) {
            $old = Capsule::table('tblproductconfigoptionssub')->where('configid', $source->id)->where('id', $selection->optionid)->first();
            $new = $old ? ($targets[OneCloudSync::extractApiValue($old->optionname)] ?? null) : null;
            if (!$new) {
                throw new \RuntimeException('A customer selection has no matching API ID in the target option. Sync the target first; existing selections were preserved.');
            }
            $oldPrices = Capsule::table('tblpricing')->where('type', 'configoptions')->where('relid', $old->id)->get();
            $newPrices = Capsule::table('tblpricing')->where('type', 'configoptions')->where('relid', $new->id)->get();
            if (!$oldPrices->count() || $oldPrices->count() !== $newPrices->count()) {
                throw new \RuntimeException('Option currency pricing is incomplete or differs. Existing customer selections were preserved.');
            }
            foreach ($oldPrices as $price) {
                $replacement = Capsule::table('tblpricing')->where(['type' => 'configoptions', 'relid' => $new->id, 'currency' => $price->currency])->first();
                foreach ((array) $price as $field => $value) {
                    if (in_array($field, ['id', 'type', 'relid', 'currency'], true)) {
                        continue;
                    }
                    if (!$replacement || (string) $replacement->$field !== (string) $value) {
                        throw new \RuntimeException('Option prices differ for an existing customer selection. Align the option prices before rebinding.');
                    }
                }
            }
            if (Capsule::table('tblhostingconfigoptions')->where(['relid' => $selection->relid, 'configid' => $target->id])->exists()) {
                throw new \RuntimeException('This service already has a target option selection. No selections were changed.');
            }
            Capsule::table('tblhostingconfigoptions')->where('id', $selection->id)->update(['configid' => $target->id, 'optionid' => $new->id]);
        }
    }

    public static function syncTemplates($account, $optionId, array $templates, $beforeWrite = null)
    {
        if (!$templates) {
            throw new \RuntimeException('No verified OS templates returned. Existing options were preserved.');
        }
        return Runtime::locked('config.options', function () use ($account, $optionId, $templates, $beforeWrite) {
            return Capsule::connection()->transaction(function () use ($account, $optionId, $templates, $beforeWrite) {
                $option = Capsule::table('tblproductconfigoptions')->where('id', (int) $optionId)->lockForUpdate()->first();
                self::owned($option, $account);
                if ($beforeWrite) {
                    $beforeWrite();
                }
                if (explode('|', $option->optionname, 2)[0] !== 'vmOSimage') {
                    throw new \RuntimeException('Select an OS option (vmOSimage).');
                }
                $existing = [];
                foreach (Capsule::table('tblproductconfigoptionssub')->where('configid', $optionId)->get() as $sub) {
                    $key = OneCloudSync::extractApiValue($sub->optionname);
                    if (isset($existing[$key])) {
                        throw new \RuntimeException('Duplicate OS API IDs; synchronization stopped without changes.');
                    }
                    $existing[$key] = $sub;
                }
                $seen = [];
                foreach ($templates as $index => $template) {
                    $id = \OneCloud_apiIdentifier($template['TemplateID'] ?? '');
                    $name = \OneCloud_scalarText($template['TemplateName'] ?? '', '', 200);
                    if ($id === '' || $name === '') {
                        throw new \RuntimeException('Incomplete OS catalog.');
                    }
                    if (isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    if (isset($existing[$id])) {
                        Capsule::table('tblproductconfigoptionssub')->where('id', $existing[$id]->id)->update(['hidden' => '0']);
                    } else {
                        $subId = Capsule::table('tblproductconfigoptionssub')->insertGetId(['configid' => $optionId, 'optionname' => $id . '|' . $name, 'sortorder' => $index, 'hidden' => '0']);
                        self::freePrices($subId);
                    }
                }
                foreach ($existing as $id => $sub) {
                    if (!isset($seen[$id])) {
                        Capsule::table('tblproductconfigoptionssub')->where('id', $sub->id)->update(['hidden' => '1']);
                    }
                }
                OsPolicy::synced($optionId, $templates);
                return count($seen);
            });
        });
    }

    public static function freePrices($subId)
    {
        foreach (Capsule::table('tblcurrencies')->pluck('id') as $currency) {
            $values = ['type' => 'configoptions', 'currency' => $currency, 'relid' => $subId];
            foreach (['monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'] as $cycle) {
                $values[$cycle] = '0.00';
            }
            Capsule::table('tblpricing')->insert($values);
        }
    }
}
