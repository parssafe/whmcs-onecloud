<?php
namespace WHMCS\Module\Addon\OneCloud;

if (!defined('WHMCS')) { exit; }

final class AdminNavigation
{
    public static function groups()
    {
        return [
            'dashboard' => ['title' => 'Overview', 'icon' => 'layout-dashboard', 'views' => ['dashboard' => 'Overview']],
            'vms' => ['title' => 'Virtual Machines', 'icon' => 'server', 'views' => ['vms' => 'VM List', 'projects' => 'Projects', 'tags' => 'Tags']],
            'products' => ['title' => 'Products', 'icon' => 'layers', 'views' => ['products' => 'Catalog', 'import' => 'Import / Sync', 'pricing' => 'Purchase Prices', 'os' => 'Operating Systems', 'locations' => 'Locations', 'ipv4' => 'Optional IPv4']],
            'accounts' => ['title' => 'Accounts', 'icon' => 'users', 'views' => ['accounts' => 'API Accounts']],
            'reports' => ['title' => 'Reports', 'icon' => 'activity', 'views' => ['logs' => 'Operations', 'invoices' => 'Provider Invoices', 'abuses' => 'Abuses', 'diagnostics' => 'Diagnostics', 'migration' => 'Advanced Recovery']],
            'settings' => ['title' => 'Settings', 'icon' => 'settings-2', 'views' => ['service-settings' => 'Service Defaults', 'notifications' => 'Traffic Email', 'settings' => 'Automation', 'api' => 'API Connection']],
        ];
    }

    public static function titles()
    {
        $titles = [];
        foreach (self::groups() as $group) { $titles += $group['views']; }
        return $titles;
    }

    public static function resolve($view)
    {
        if ($view === 'license') { return 'api'; }
        return is_string($view) && isset(self::titles()[$view]) ? $view : 'dashboard';
    }

    public static function group($view)
    {
        foreach (self::groups() as $key => $group) {
            if (isset($group['views'][$view])) { return $key; }
        }
        return 'dashboard';
    }
}
