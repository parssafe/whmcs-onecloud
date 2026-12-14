<?php

namespace WHMCS\Module\Addon\OneCloud;

use WHMCS\Database\Capsule;
use WHMCS\Module\Server\OneCloud\{Accounts, Catalog, Ipv4Options, Runtime, SharedOptions};

if (!defined('WHMCS')) {
    exit;
}

final class ImportOptions
{
    private $preview;
    private $sync;
    private $api;
    private $deadline;
    private $force;
    private $locations;
    private $templates;
    private $plans;

    public function __construct(array $preview, $sync, $api, $force)
    {
        $this->preview = $preview;
        $this->sync = $sync;
        $this->api = $api;
        $this->force = $force;
        $this->deadline = microtime(true) + 18;
    }

    private function budget()
    {
        $remaining = $this->deadline - microtime(true);
        if ($remaining < 0.2) {
            throw new \RuntimeException('Batch time limit reached. Retry incomplete products to finish option setup.');
        }
        $this->api->setRequestBudget($remaining);
        return $remaining;
    }

    public function run($pid, array $item)
    {
        $preview = $this->preview;
        $account = $preview['account'];
        $product = Capsule::table('tblproducts')->where('id', $pid)->first();
        if (!$product || $product->servertype !== 'OneCloud' || Accounts::productAccount($pid) !== $account
            || \OneCloud_extractApiValue($product->configoption1) !== $item['plan']) {
            throw new \RuntimeException('Product mapping changed. Reload the import preview.');
        }
        $stages = [];
        $actions = [
            'locations' => function () use ($pid) {
                if ($this->locations === null) {
                    $this->locations = new \RuntimeException('The location catalog was not received. Retry incomplete products to fetch it again.');
                    $this->locations = $this->sync->locationsForProduct($pid, $this->force, min(10, $this->budget()));
                }
                if ($this->locations instanceof \Throwable) {
                    throw $this->locations;
                }
                $summary = $this->sync->ensureLocationConfigOption($pid, $this->locations);
                if (isset($summary['available']) && (int) $summary['available'] === 0) {
                    throw new \RuntimeException('No orderable location was confirmed for this plan. Existing location data was retained; retry to check current availability.');
                }
                return ['option' => (int) ($summary['option_id'] ?? 0), 'count' => (int) ($summary['available'] ?? 0)];
            },
            'operating_systems' => function () use ($pid, $account, $preview) {
                $preferred = $preview['os_option'] ?: SharedOptions::preferredOs($account);
                $option = $preferred ?: (SharedOptions::linked($pid, 'vmOSimage')->first()->id ?? 0);
                $createdDefault = !$option;
                $option = $option ?: SharedOptions::ensureOs($account);
                $row = Capsule::table('tblproductconfigoptions')->where('id', $option)->first();
                SharedOptions::osLinkable($row);
                $count = Capsule::table('tblproductconfigoptionssub')->where('configid', $option)->where('hidden', 0)->count();
                if (!$count && $createdDefault) {
                    if ($this->templates === null) {
                        $this->templates = new \RuntimeException('The shared operating system catalog was not received. Retry incomplete products to fetch it again.');
                        $this->budget();
                        $this->templates = Catalog::get($this->api, 'templates', false, true);
                    }
                    if ($this->templates instanceof \Throwable) {
                        throw $this->templates;
                    }
                    $count = SharedOptions::syncTemplates($account, $option, $this->templates);
                }
                if (!$count) {
                    throw new \RuntimeException('The selected shared OS option is empty. Sync it in Shared Configurable Options, then retry incomplete products.');
                }
                SharedOptions::bind($pid, 'vmOSimage', $option);
                return ['option' => (int) $option, 'count' => (int) $count];
            },
            'ipv4' => function () use ($pid, $account, $preview, $item) {
                $plan = $item['provider_plan'];
                if (Ipv4Options::inspect($plan)['state'] === 'unknown') {
                    if ($this->plans === null) {
                        $this->plans = new \RuntimeException('IPv4 addon details were not received. Retry incomplete products to fetch them again.');
                        $this->budget();
                        $this->plans = array_column(Catalog::get($this->api, 'sizes', false, true), null, 'id');
                    }
                    if ($this->plans instanceof \Throwable) {
                        throw $this->plans;
                    }
                    $plan = $this->plans[$item['plan']] ?? $plan;
                }
                $result = Ipv4Options::configure($pid, $account, $plan, $preview['profile']);
                if ($result['state'] !== 'included') {
                    $result['monthly_toman'] = $result['monthly_toman'] ?? Ipv4Options::prices($preview['profile'], '5.00')['monthly'];
                    if (isset($result['warning'])) { $result['message'] = $result['warning']; }
                    $result['default'] = 'yes';
                }
                return $result;
            },
        ];
        foreach ($actions as $name => $action) {
            try {
                $stages[$name] = ['status' => 'ready'] + $action();
            } catch (\Throwable $error) {
                $stages[$name] = ['status' => 'pending', 'message' => Runtime::adminErrorMessage($error)];
            }
        }
        return $stages;
    }
}
