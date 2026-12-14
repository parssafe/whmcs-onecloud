<?php

namespace WHMCS\Module\Server\OneCloud;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit;
}

final class Pricing
{
    public static function calculate($cost, $markup, $sourceRate, $targetRate, $increment = 0.01)
    {
        foreach ([$cost, $markup, $sourceRate, $targetRate, $increment] as $number) {
            if (!is_numeric($number) || !is_finite((float) $number)) {
                throw new \InvalidArgumentException('Invalid pricing number.');
            }
        }
        if ($cost < 0 || $markup < 0 || $markup > 1000 || $sourceRate <= 0 || $targetRate <= 0 || $increment < 0.01 || $increment > 10000) {
            throw new \InvalidArgumentException('Pricing values are outside permitted bounds.');
        }
        $price = ceil(round((float) $cost * (1 + $markup / 100) * $targetRate / $sourceRate / $increment, 8)) * $increment;
        if ($price > 99999999) {
            throw new \InvalidArgumentException('Calculated price is too large.');
        }
        return number_format($price, 2, '.', '');
    }

    public static function policy($pid)
    {
        return Runtime::read('product.' . (int) $pid)['pricing'] ?? ['mode' => 'manual'];
    }

    public static function currencyId($clientId = 0)
    {
        if ((int) $clientId > 0) {
            return (int) Capsule::table('tblclients')->where('id', (int) $clientId)->value('currency');
        }
        if (is_scalar($_SESSION['currency'] ?? null) && (int) $_SESSION['currency'] > 0) {
            return (int) $_SESSION['currency'];
        }
        return (int) Capsule::table('tblcurrencies')->where('default', 1)->value('id');
    }

    public static function quote($pid, $cycle, $currencyId, $maxSeconds = null)
    {
        $policy = self::policy($pid);
        if (($policy['mode'] ?? 'manual') !== 'managed') {
            return null;
        }
        if ($cycle !== 'monthly') {
            throw new \RuntimeException('Managed OneCloud pricing is available for monthly orders only.');
        }
        $product = Capsule::table('tblproducts')->where('id', (int) $pid)->where('servertype', 'OneCloud')->first();
        if (!$product) {
            return null;
        }
        $account = Accounts::provisioningAccount($pid);
        $api = Accounts::api($account);
        if ($maxSeconds !== null) {
            $api->setRequestBudget($maxSeconds);
        }
        $key = 'quote.' . $api->cacheScope();
        $cache = Runtime::read($key);
        if (($cache['at'] ?? 0) < time() - 60 || empty($cache['plans'])) {
            $cache = Runtime::locked($key, function () use ($api, $key) {
                $current = Runtime::read($key);
                if (($current['at'] ?? 0) >= time() - 60 && !empty($current['plans'])) {
                    return $current;
                }
                $api->setRequestTimeouts(3, 8, 1);
                $response = $api->GetSizes();
                if (!\OneCloud_isApiSuccess($response) || !is_array($response['response'] ?? null)) {
                    throw new \RuntimeException('A current OneCloud price could not be confirmed. Please retry checkout shortly.');
                }
                $plans = [];
                $rows = $response['response']['sizes'] ?? $response['response'];
                if (!is_array($rows)) {
                    throw new \RuntimeException('The provider returned an invalid price catalog.');
                }
                foreach ($rows as $plan) {
                    $id = is_array($plan) ? \OneCloud_apiIdentifier($plan['id'] ?? '') : '';
                    if ($id !== '') {
                        if (isset($plans[$id])) {
                            throw new \RuntimeException('The provider returned duplicate plan prices. Review the catalog before checkout.');
                        }
                        $plans[$id] = ['price' => $plan['monthly_price'] ?? null, 'available' => \OneCloud_booleanValue($plan['creation_allowed'] ?? true, true)];
                    }
                }
                if (!$plans) {
                    throw new \RuntimeException('The provider returned no priced plans.');
                }
                $current = ['at' => time(), 'plans' => $plans];
                Runtime::write($key, $current);
                return $current;
            });
        }
        $planId = \OneCloud_apiIdentifier(\OneCloud_extractApiValue($product->configoption1));
        $plan = $cache['plans'][$planId] ?? [];
        if (empty($plan['available']) || !is_numeric($plan['price'] ?? null)) {
            throw new \RuntimeException('This OneCloud plan is not currently available for ordering.');
        }
        $source = Capsule::table('tblcurrencies')->where('id', (int) ($policy['source_currency'] ?? 0))->first();
        $target = Capsule::table('tblcurrencies')->where('id', (int) $currencyId)->first();
        if (!$source || !$target) {
            throw new \RuntimeException('The product price currency has not been configured.');
        }
        $price = self::calculate($plan['price'], $policy['markup'], $source->rate, $target->rate, $policy['rounding']);
        return ['recurring' => $price, 'signature' => hash('sha256', implode(':', [$account, $planId, $currencyId, $cycle, $price]))];
    }

    public static function assertConfirmed($signature, $seen)
    {
        if (!is_string($seen) || !hash_equals($signature, $seen)) {
            throw new \RuntimeException('The OneCloud price has changed or has not been reviewed. Return to the cart to review the final total before paying.');
        }
    }
}
