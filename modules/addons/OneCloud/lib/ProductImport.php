<?php

namespace WHMCS\Module\Addon\OneCloud;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\OneCloud\Accounts;
use WHMCS\Module\Server\OneCloud\Runtime;
use WHMCS\Module\Server\OneCloud\Pricing;
use WHMCS\Module\Server\OneCloud\Catalog;
use WHMCS\Module\Server\OneCloud\SharedOptions;

if (!defined('WHMCS')) {
    exit;
}
require_once dirname(__DIR__, 3) . '/servers/OneCloud/lib/Pricing.php';
require_once __DIR__ . '/ProductPricing.php';
require_once __DIR__ . '/ProductNames.php';
require_once __DIR__ . '/ImportOptions.php';

final class ProductImport
{
    public const FAMILIES = ['OCX' => 'OCX - General Purpose', 'OCXP' => 'OCXP - High Performance', 'OCXD' => 'OCXD - Development', 'STORAGE' => 'OCXS - Storage'];
    public static function price($cost, $markup, $sourceRate, $targetRate, $increment = 0.01)
    {
        return Pricing::calculate($cost, $markup, $sourceRate, $targetRate, $increment);
    }

    public static function preview($account, array $input, $api = null)
    {
        unset($_SESSION['onecloud_import_preview']);
        $groups = [];
        foreach (self::FAMILIES as $family => $label) {
            $group = (int) ($input['groups'][$family] ?? 0);
            if ($family === 'STORAGE' && !$group) {
                continue;
            }
            if (!Capsule::table('tblproductgroups')->where('id', $group)->value('id')) {
                throw new \RuntimeException('Choose a WHMCS product group for each family.');
            }
            $groups[$family] = $group;
        }
        $profile = ProductPricing::profile($input);
        $updatePrices = ($input['update_prices'] ?? '') === '1';
        $osOption = (int) ($input['os_option'] ?? 0);
        if ($osOption) {
            $option = Capsule::table('tblproductconfigoptions')->where('id', $osOption)->first();
            SharedOptions::osLinkable($option);
        }
        $project = Runtime::read('product.defaults')['project'] ?? (\OneCloud_apiIdentifier($input['project'] ?? '') ?: Catalog::MAIN_PROJECT);
        $api = $api ?: Accounts::api($account);
        $api->setRequestBudget(18);
        $api->setRequestTimeouts(3, 12, 1);
        $response = $api->GetSizes();
        if (!\OneCloud_isApiSuccess($response) || !is_array($response['response'] ?? null)) {
            throw new \RuntimeException('A fresh provider catalog is required for import.');
        }
        Catalog::verifyProject($api, $project);
        $items = [];
        $seenPlans = [];
        foreach ($response['response']['sizes'] ?? $response['response'] as $plan) {
            if (!is_array($plan) || empty($plan['id']) || !is_numeric($plan['monthly_price'] ?? null)
                || !\OneCloud_booleanValue($plan['creation_allowed'] ?? true, true)) {
                continue;
            }
            $id = \OneCloud_apiIdentifier($plan['id']);
            if ($id === '') {
                continue;
            }
            if (isset($seenPlans[$id])) {
                throw new \RuntimeException('The provider catalog contains duplicate plan IDs. No products were changed.');
            }
            $seenPlans[$id] = true;
            $existing = self::existing($account, $id);
            $ipv4 = \WHMCS\Module\Server\OneCloud\Ipv4Options::inspect($plan);
            if ($ipv4['state'] === 'optional' && $ipv4['cost'] === '5.00') {
                $ipv4['monthly_toman'] = \WHMCS\Module\Server\OneCloud\Ipv4Options::prices($profile, $ipv4['cost'])['monthly'];
            }
            $priceRows = []; $priceError = '';
            if ($updatePrices && $existing->count() === 1) {
                try { $priceRows = ProductPricing::importRows($existing->first(), $plan, $profile); }
                catch (\Throwable $error) { $priceError = Runtime::adminErrorMessage($error); }
            }
            $items[] = ['plan' => $id, 'provider_name' => Catalog::planName($plan), 'label' => Catalog::planLabel($plan), 'existing_products' => array_map('intval', $existing->pluck('id')->all()),
                'price_rows' => $priceRows, 'price_error' => $priceError,
                'existing_names' => $existing->pluck('name', 'id')->all(),
                'provider_plan' => Runtime::publicPayload(array_intersect_key($plan, array_flip(['id', 'name', 'plan_name', 'label', 'ipv4_included', 'ipv4', 'network', 'type', 'category', 'family', 'addons']))),
                'cost' => (string) $plan['monthly_price'], 'source_currency' => 'USD',
                'price' => ProductPricing::amount($plan['monthly_price'], $profile),
                'family' => self::family($plan), 'currency' => $profile['code'], 'ipv4' => $ipv4];
        }
        if (!$items) {
            throw new \RuntimeException('No priced plans were returned. No products were changed.');
        }
        $items = ProductNames::preview($items, $account);
        $familyOrder = array_flip(array_keys(self::FAMILIES));
        usort($items, function ($a, $b) use ($familyOrder) {
            return (($familyOrder[$a['family']] ?? 4) <=> ($familyOrder[$b['family']] ?? 4))
                ?: ((float) $a['cost'] <=> (float) $b['cost']) ?: strnatcasecmp($a['plan'], $b['plan']);
        });
        $token = bin2hex(random_bytes(24));
        $_SESSION['onecloud_import_preview'] = ['token' => $token, 'admin' => (int) $_SESSION['adminid'], 'expires' => time() + 1800,
            'account' => $account, 'groups' => $groups, 'project' => $project, 'os_option' => $osOption, 'currency' => $profile['currency'], 'profile' => $profile,
            'update_prices' => $updatePrices, 'rename_existing' => ($input['rename_existing'] ?? '') === '1', 'items' => $items];
        Runtime::write('pricing.profile.global', $profile);
        return ['status' => 'success', 'preview' => $_SESSION['onecloud_import_preview'], 'message' => $updatePrices
            ? 'Review server and optional IPv4 purchase prices. Enabled cycles will be updated; setup fees, existing services and invoices stay unchanged. Missing products become hidden drafts.'
            : 'Review product names and optional IPv4 prices. Existing prices and visibility stay unchanged; missing products become hidden drafts.'];
    }

    public static function existing($account, $plan)
    {
        return Capsule::table('tblproducts')->where('servertype', 'OneCloud')->where(function ($query) use ($account) {
            $query->where('configoption4', $account);
            if ($account === 'legacy') {
                $query->orWhereNull('configoption4')->orWhere('configoption4', '');
            }
        })->where(function ($query) use ($plan) {
            $query->where('configoption1', $plan)->orWhere('configoption1', 'like', addcslashes($plan, '%_\\') . '|%');
        })->orderBy('id')->get();
    }

    public static function apply(array $input, $sync = null, $api = null)
    {
        $preview = $_SESSION['onecloud_import_preview'] ?? [];
        if (empty($preview['profile']) || ($preview['expires'] ?? 0) < time() || (int) ($preview['admin'] ?? 0) !== (int) $_SESSION['adminid']
            || !is_string($input['preview_token'] ?? null) || !hash_equals($preview['token'] ?? '', $input['preview_token'])) {
            throw new \RuntimeException('Import preview expired. Review the current catalog again.');
        }
        $selected = is_array($input['plans'] ?? null) ? $input['plans'] : [];
        if (count($selected) > 5 || !$selected) {
            throw new \RuntimeException('Select between one and five plans per import batch.');
        }
        $knownPlans = array_column($preview['items'], 'plan');
        foreach ($selected as $plan) {
            if (!is_string($plan) || !in_array($plan, $knownPlans, true)) {
                throw new \RuntimeException('A selected plan is not part of this verified preview.');
            }
        }
        $results = [];
        $items = [];
        foreach ($preview['items'] as $item) {
            if (!in_array($item['plan'], $selected, true)) {
                continue;
            }
            $family = $input['families'][$item['plan']] ?? $item['family'];
            if (!is_string($family) || !isset($preview['groups'][$family])) {
                throw new \RuntimeException('Choose a family with a configured WHMCS product group for every selected plan.');
            }
            $item['group'] = $preview['groups'][$family];
            $item['name'] = $item['name_choices'][$family];
            if (!Capsule::table('tblproductgroups')->where('id', $item['group'])->exists()) {
                throw new \RuntimeException('A selected product group no longer exists.');
            }
            $items[] = $item;
        }
        if (empty(Accounts::list()[$preview['account']]['active'])) {
            throw new \RuntimeException('The provisioning account is inactive.');
        }
        $api = $api ?: Accounts::api($preview['account']);
        $sync = $sync ?: new \WHMCS\Module\Server\OneCloud\OneCloudSync($api);
        $options = new ImportOptions($preview, $sync, $api, ($input['retry_pending'] ?? '') === '1');
        // Persist the rolling preview lease before releasing the admin session lock.
        $_SESSION['onecloud_import_preview']['expires'] = time() + 1800;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $started = microtime(true);
        foreach ($items as $item) {
            if ($results && microtime(true) - $started >= 15) {
                break;
            }
            try {
                $results[] = Runtime::locked('import.' . $preview['account'] . '.' . $item['plan'], function () use ($preview, $item) {
                    $existing = self::existing($preview['account'], $item['plan']);
                    if ($existing->count() > 1) {
                        return ['plan' => $item['plan'], 'product' => 0, 'state' => 'ambiguous_mapping', 'warning' => 'Multiple products match this plan: ' . implode(', ', $existing->pluck('id')->all()) . '. Sync these products individually; none were changed.'];
                    }
                    if ($existing->count() === 1) {
                        return ['plan' => $item['plan'], 'product' => (int) $existing->first()->id, 'state' => 'existing'];
                    }
                    $key = 'import.' . $preview['account'] . '.' . $item['plan'];
                    $record = Runtime::read($key);
                    Runtime::assertNoPendingOperation($record);
                    $cycles = ['monthly' => $item['price'], 'msetupfee' => '0.00', 'quarterly' => '-1.00', 'semiannually' => '-1.00',
                        'annually' => '-1.00', 'biennially' => '-1.00', 'triennially' => '-1.00'];
                    $result = Runtime::locked('import.names', function () use ($preview, $item, $cycles, $key) {
                        ProductNames::assertAvailable($item['name']);
                        return Accounts::withActive($preview['account'], function () use ($preview, $item, $cycles, $key) {
                            Runtime::write($key, ['state' => 'sending', 'at' => time()]);
                            return \localAPI('AddProduct', ['type' => 'server', 'gid' => $item['group'], 'name' => $item['name'],
                            'hidden' => true, 'stockcontrol' => true, 'qty' => 0, 'showdomainoptions' => false, 'autosetup' => '',
                            'paytype' => 'recurring', 'module' => 'OneCloud', 'configoption1' => $item['plan'], 'configoption3' => 'on',
                            'configoption2' => $preview['project'], 'configoption4' => $preview['account'], 'pricing' => [$preview['currency'] => $cycles]]);
                        });
                    });
                    if (($result['result'] ?? '') !== 'success' || empty($result['pid'])) {
                        Runtime::write($key, ['state' => 'uncertain', 'at' => time()]);
                        throw new \RuntimeException('WHMCS product creation needs review before retry.');
                    }
                    Runtime::write($key, ['state' => 'success', 'pid' => (int) $result['pid'], 'at' => time(), 'pricing' => 'manual']);
                    return ['plan' => $item['plan'], 'product' => (int) $result['pid'], 'state' => 'hidden_draft'];
                });
            } catch (\Throwable $e) {
                $results[] = ['plan' => $item['plan'], 'product' => 0, 'state' => 'creation_unconfirmed', 'warning' => Runtime::adminErrorMessage($e)];
                continue;
            }
            $index = count($results) - 1;
            if (in_array($results[$index]['state'], ['hidden_draft', 'existing'], true)) {
                $wasExisting = $results[$index]['state'] === 'existing';
                try {
                    $pid = $results[$index]['product'];
                    $stages = $options->run($pid, $item);
                    if (!empty($preview['update_prices'])) {
                        try {
                            if (!empty($item['price_error'])) { throw new \RuntimeException($item['price_error'] . ' Preview again after correcting the price setup.'); }
                            if (($stages['ipv4']['status'] ?? '') !== 'ready') { throw new \RuntimeException('IPv4 setup is unverified. Server and IPv4 repricing was deferred together.'); }
                            if ($wasExisting && !$item['existing_products']) {
                                $created = Runtime::read('import.' . $preview['account'] . '.' . $item['plan']);
                                if ((int) ($created['pid'] ?? 0) !== $pid || ($created['state'] ?? '') !== 'success') {
                                    throw new \RuntimeException('A product was added after preview. Preview again before changing its prices.');
                                }
                            }
                            ProductPricing::applyRows($item['price_rows'], $preview['profile'], true);
                            if (($stages['ipv4']['state'] ?? '') === 'already_configured') {
                                $policy = Runtime::read('ipv4.product.' . $pid);
                                $stages['ipv4']['monthly_toman'] = (string) Capsule::table('tblpricing')->where(['type' => 'configoptions', 'relid' => $policy['yes'], 'currency' => $preview['profile']['currency']])->value('monthly');
                                unset($stages['ipv4']['warning'], $stages['ipv4']['message']);
                            }
                            $stages['prices'] = ['status' => 'ready', 'count' => count($item['price_rows'])];
                        } catch (\Throwable $error) {
                            $stages['prices'] = ['status' => 'pending', 'message' => Runtime::adminErrorMessage($error)];
                        }
                    }
                    if ($wasExisting && $preview['rename_existing']) {
                        try {
                            ProductNames::rename($pid, $preview['account'], $item);
                            $stages['name'] = ['status' => 'ready'];
                        } catch (\Throwable $error) {
                            $stages['name'] = ['status' => 'pending', 'message' => Runtime::adminErrorMessage($error)];
                        }
                    }
                    $results[$index]['stages'] = $stages;
                    $pending = array_filter($stages, function ($stage) {
                        return $stage['status'] === 'pending';
                    });
                    $results[$index]['state'] = $pending ? ($wasExisting ? 'existing_options_pending' : 'draft_options_pending') : ($wasExisting ? 'existing_synced' : 'hidden_draft');
                    $results[$index]['name'] = (string) Capsule::table('tblproducts')->where('id', $pid)->value('name');
                } catch (\Throwable $e) {
                    $results[$index]['state'] = $wasExisting ? 'existing_options_pending' : 'draft_options_pending';
                    $results[$index]['warning'] = Runtime::adminErrorMessage($e);
                }
            }
        }
        return ['status' => 'success', 'results' => $results, 'message' => !empty($preview['update_prices'])
            ? 'Import finished. Check each product result for server and IPv4 purchase price updates. Incomplete price stages require review; services, invoices and existing visibility were preserved.'
            : 'Import checks finished. Existing prices and visibility were preserved. New products remain hidden drafts; retry incomplete products before enabling ordering.'];
    }

    public static function family(array $plan)
    {
        if (preg_match('/^(so[0-9]+[.\-_]|ocxs(?:[-_. ]|[0-9]))/i', Catalog::planName($plan))) {
            return 'STORAGE';
        }
        if (preg_match('/^devd[0-9]/i', Catalog::planName($plan))) {
            return 'OCXD';
        }
        if (preg_match('/^gp[0-9]+[.]/i', Catalog::planName($plan))) {
            return 'OCX';
        }
        if (preg_match('/^hp[0-9]+[.\-_]/i', Catalog::planName($plan))) {
            return 'OCXP';
        }
        if (preg_match('/^(ocxp|ocxd|ocx)(?:[-_. ]|[0-9]|$)/i', Catalog::planName($plan), $match)) {
            return strtoupper($match[1]);
        }
        foreach (['family', 'type', 'category'] as $field) {
            $value = strtolower(\OneCloud_scalarText($plan[$field] ?? ''));
            if (in_array($value, ['storage', 'storage instances', 'storage optimized', 'storage optimized instances', 'storage-optimized'], true)) {
                return 'STORAGE';
            }
            $map = ['ocx' => 'OCX', 'ocxp' => 'OCXP', 'ocxd' => 'OCXD', 'general purpose' => 'OCX', 'general purpose instances' => 'OCX', 'public' => 'OCX', 'professional' => 'OCXP', 'high performance' => 'OCXP', 'high performance instances' => 'OCXP', 'development' => 'OCXD', 'development instances' => 'OCXD'];
            if (isset($map[$value])) {
                return $map[$value];
            }
        }
        return '';
    }
}
