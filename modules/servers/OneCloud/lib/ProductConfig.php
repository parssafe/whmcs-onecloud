<?php

namespace WHMCS\Module\Server\OneCloud;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit;
}

final class ProductConfig
{
    public static function values($product)
    {
        if (!$product || $product->servertype !== 'OneCloud') {
            return ['', '', 'on', 'legacy'];
        }
        return [(string) $product->configoption1, (string) $product->configoption2,
            (string) ($product->configoption3 ?? 'on'), (string) ($product->configoption4 ?: 'legacy')];
    }

    public static function version(array $values)
    {
        return hash('sha256', json_encode($values));
    }

    public static function choices(array $plans)
    {
        $choices = [];
        foreach ($plans as $plan) {
            if (!is_array($plan) || ($id = \OneCloud_apiIdentifier($plan['id'] ?? '')) === ''
                || !\OneCloud_booleanValue($plan['creation_allowed'] ?? true, true)) {
                continue;
            }
            $choices[$id] = Catalog::planLabel($plan);
        }
        return $choices;
    }

    public static function render($id)
    {
        $id = max(0, (int) $id);
        $product = $id > 0 ? Capsule::table('tblproducts')->where('id', $id)->first() : null;
        $values = self::values($product);
        $saved = $product && $product->servertype === 'OneCloud';
        $selected = \OneCloud_extractApiValue($values[0]);
        $plans = [];
        $fresh = false;
        if ($saved) {
            try {
                // The product editor renders immediately; only the explicit AJAX read can contact the provider.
                $cached = Catalog::read(Accounts::api($values[3]), 'sizes', true);
                $plans = self::choices($cached['data']['items'] ?? []);
                $fresh = $cached['cache'] === 'fresh' && count($plans) > 0;
            } catch (\Throwable $error) {
                $plans = [];
            }
        }
        $selectedMissing = $selected !== '' && !isset($plans[$selected]);
        if ($selectedMissing) {
            $plans[$selected] = $selected . ' (saved plan)';
        }
        $accountName = Accounts::list()[$values[3]]['name'] ?? $values[3];
        $version = self::version($values);
        $escape = function ($value) {
            return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        ob_start();
        try {
            require dirname(__DIR__) . '/configs/ProductSettings.php';
            return ob_get_clean();
        } catch (\Throwable $error) {
            ob_end_clean();
            throw $error;
        }
    }

    public static function catalog($id, $version, $api = null)
    {
        $product = Capsule::table('tblproducts')->where('id', (int) $id)->where('servertype', 'OneCloud')->first();
        if (!$product) {
            throw new \RuntimeException('Save the OneCloud module selection before loading plans.');
        }
        $values = self::values($product);
        if (!is_string($version) || !hash_equals(self::version($values), $version)) {
            throw new \RuntimeException('Product settings changed. Reload the product editor before selecting a plan.');
        }
        if (empty(Accounts::list()[$values[3]]['active'])) {
            throw new \RuntimeException('The provisioning account is unavailable. Check this product in OneCloud management.');
        }
        $api = $api ?? Accounts::api($values[3]);
        $api->setRequestBudget(12);
        $result = Catalog::read($api, 'sizes', false, true);
        if (!\OneCloud_isApiSuccess($result['data'] ?? [])) {
            throw new \RuntimeException('Plans could not be loaded. The selected plan has been preserved. Try refreshing plans again.');
        }
        $plans = self::choices($result['data']['items'] ?? []);
        if (!$plans) {
            throw new \RuntimeException('No orderable plans were returned. The selected plan has been preserved.');
        }
        $current = Capsule::table('tblproducts')->where('id', (int) $id)->where('servertype', 'OneCloud')->first();
        if (!$current || !hash_equals(self::version(self::values($current)), $version)) {
            throw new \RuntimeException('Product settings changed while loading plans. Reload the product editor.');
        }
        $rows = [];
        foreach ($plans as $planId => $label) {
            $rows[] = ['id' => (string) $planId, 'label' => $label];
        }
        return ['status' => 'success', 'plans' => $rows];
    }

    public static function action()
    {
        if (empty($_SESSION['adminid']) || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !function_exists('check_token')) {
            throw new \RuntimeException('An authenticated administrator POST request is required.');
        }
        \check_token('WHMCS.admin.default');
        $username = (string) Capsule::table('tbladmins')->where('id', (int) $_SESSION['adminid'])->value('username');
        $details = $username !== '' ? \localAPI('GetAdminDetails', [], $username) : [];
        $permissions = is_string($details['allowedpermissions'] ?? null) ? array_map('trim', explode(',', $details['allowedpermissions'])) : [];
        if (($details['result'] ?? '') !== 'success' || (int) ($details['adminid'] ?? 0) !== (int) $_SESSION['adminid']
            || !in_array('Edit Products/Services', $permissions, true)) {
            throw new \RuntimeException('Edit Products/Services permission is required.');
        }
        if (($_POST['subaction'] ?? '') !== 'productPlans' || !is_scalar($_POST['productid'] ?? null)) {
            throw new \RuntimeException('Unknown product request.');
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        return self::catalog((int) $_POST['productid'], $_POST['version'] ?? null);
    }
}
