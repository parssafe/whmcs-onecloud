<?php

namespace WHMCS\Module\Server\OneCloud;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit;
}
require_once __DIR__ . '/Pricing.php';
require_once __DIR__ . '/ProductStock.php';

final class OrderGuard
{
    public static function validate(array $items, $clientId)
    {
        $errors = [];
        $started = microtime(true);
        $sync = new OneCloudSync();
        $stockCatalogs = [];
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $pid = (int) ($item['pid'] ?? 0);
            $product = Capsule::table('tblproducts')->where('id', $pid)->first();
            if (!$product || $product->servertype !== 'OneCloud') {
                continue;
            }
            try {
                if (microtime(true) - $started >= 16) {
                    throw new \RuntimeException('Availability validation reached its time limit. Please retry checkout shortly.');
                }
                $account = Accounts::provisioningAccount($pid);
                if (empty(Accounts::list()[$account]['active'])) {
                    throw new \RuntimeException('The provisioning account is not available for new orders.');
                }
                // Checkout verification remains active even if scheduled stock writes are disabled.
                if (!array_key_exists($account, $stockCatalogs)) {
                    $stockCatalogs[$account] = new \RuntimeException('Provider stock could not be confirmed. Please retry checkout shortly.');
                    $stockApi = Accounts::api($account);
                    $stockApi->setRequestBudget(max(0.1, 16 - (microtime(true) - $started)));
                    $stockApi->setRequestTimeouts(3, 8, 0);
                    $stockCatalogs[$account] = ProductStock::catalog($stockApi->GetSizes());
                }
                if ($stockCatalogs[$account] instanceof \Throwable) {
                    throw $stockCatalogs[$account];
                }
                $plan = \OneCloud_extractApiValue($product->configoption1);
                if (!array_key_exists($plan, $stockCatalogs[$account]) || $stockCatalogs[$account][$plan] === false) {
                    throw new \RuntimeException('This VM plan is currently unavailable for new orders.');
                }
                $values = self::options($pid, is_array($item['configoptions'] ?? null) ? $item['configoptions'] : []);
                if (Runtime::read('ipv4.product.' . $pid) || array_key_exists(Ipv4Options::KIND, $values)) {
                    $ipv4Api = Accounts::api($account);
                    $ipv4Api->setRequestBudget(max(0.1, 16 - (microtime(true) - $started)));
                    Ipv4Options::checkout($pid, $account, $values[Ipv4Options::KIND] ?? null, Pricing::currencyId($clientId), $item['billingcycle'] ?? '', $ipv4Api, Accounts::productAccount($pid));
                }
                $quote = Pricing::quote($pid, $item['billingcycle'] ?? '', Pricing::currencyId($clientId), 16 - (microtime(true) - $started));
                if ($quote) {
                    Pricing::assertConfirmed($quote['signature'], $_SESSION['onecloud_price_review'][$index . ':' . $pid] ?? null);
                }
                $location = $values['location'] ?? '';
                $sync->validateLiveAvailability($pid, $location, 16 - (microtime(true) - $started), Accounts::api($account));
                $hostname = $item['hostname'] ?? $item['domain'] ?? '';
                if ($hostname !== '' && !\OneCloud_isValidHostname($hostname)) {
                    throw new \RuntimeException('Enter a valid server hostname.');
                }
                if (!empty($values['vmOSimage'])) {
                    $api = Accounts::api($account);
                    $api->setRequestBudget(16 - (microtime(true) - $started));
                    $templates = Catalog::get($api, 'templates');
                    if (!in_array($values['vmOSimage'], array_map('strval', array_column(OsPolicy::filter($templates), 'TemplateID')), true)) {
                        throw new \RuntimeException('The selected operating system is unavailable.');
                    }
                }
            } catch (\Throwable $e) {
                $errors[] = 'OneCloud #' . $pid . ': ' . htmlspecialchars(Runtime::errorMessage($e), ENT_QUOTES, 'UTF-8');
            }
        }
        return $errors;
    }

    public static function options($pid, array $selected)
    {
        $options = Capsule::table('tblproductconfigoptions AS o')
            ->join('tblproductconfiglinks AS l', 'l.gid', '=', 'o.gid')
            ->where('l.pid', (int) $pid)->select('o.id', 'o.optionname')->get();
        $result = [];
        foreach ($options as $option) {
            $name = explode('|', $option->optionname, 2)[0];
            if (!in_array($name, ['location', 'vmOSimage', Ipv4Options::KIND], true)) {
                continue;
            }
            $subId = $selected[$option->id] ?? null;
            if (!is_scalar($subId) || !ctype_digit((string) $subId)) {
                throw new \RuntimeException('A required configurable option is missing.');
            }
            $sub = Capsule::table('tblproductconfigoptionssub')->where('id', (int) $subId)->where('configid', (int) $option->id)->first();
            if (!$sub || (string) $sub->hidden === '1') {
                throw new \RuntimeException('A selected option is unavailable. Reconfigure the product before checkout.');
            }
            $result[$name] = \OneCloud_apiIdentifier(\OneCloud_extractApiValue($sub->optionname));
            if ($name === Ipv4Options::KIND) {
                $policy = Runtime::read('ipv4.product.' . $pid);
                $value = $result[$name];
                if (!in_array($value, ['yes', 'no'], true) || (int) ($policy[$value] ?? 0) !== (int) $sub->id || (int) ($policy['option'] ?? 0) !== (int) $option->id) {
                    throw new \RuntimeException('The selected IPv4 option no longer matches its billing configuration.');
                }
            }
        }
        return $result;
    }
}
