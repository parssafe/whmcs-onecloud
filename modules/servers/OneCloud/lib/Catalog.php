<?php

namespace WHMCS\Module\Server\OneCloud;
require_once __DIR__ . '/OsPolicy.php';

if (!defined('WHMCS')) {
    exit;
}

final class Catalog
{
    public const MAIN_PROJECT = '000-000';

    public static function planName(array $plan)
    {
        foreach (['name', 'plan_name', 'label'] as $key) {
            $name = \OneCloud_scalarText($plan[$key] ?? '', '', 160);
            if ($name !== '') {
                return $name;
            }
        }
        return 'Plan ' . \OneCloud_apiIdentifier($plan['id'] ?? '');
    }

    public static function planLabel(array $plan)
    {
        $parts = [self::planName($plan)];
        $cost = $plan['monthly_price'] ?? null;
        if (is_numeric($cost) && is_finite((float) $cost) && (float) $cost >= 0) {
            $parts[] = '$' . rtrim(rtrim(number_format((float) $cost, 4, '.', ''), '0'), '.') . ' USD/month';
        }
        foreach (['cores' => ' vCPU', 'ram' => ' MB RAM', 'hdd' => ' GB Disk'] as $key => $unit) {
            $value = \OneCloud_scalarText($plan[$key] ?? ($key === 'hdd' ? ($plan['disk'] ?? '') : ''), '', 120);
            if ($value !== '') {
                $parts[] = $value . $unit;
            }
        }
        $parts[] = '#' . \OneCloud_apiIdentifier($plan['id'] ?? '');
        return implode(' | ', $parts);
    }

    public static function projectChoices(array $projects)
    {
        $choices = [self::MAIN_PROJECT => ['id' => self::MAIN_PROJECT, 'label' => 'Main project (default) | ' . self::MAIN_PROJECT]];
        foreach ($projects as $project) {
            if (!is_array($project) || ($id = \OneCloud_apiIdentifier($project['uuid'] ?? '')) === '') {
                continue;
            }
            $choices[$id] = ['id' => $id, 'label' => (\OneCloud_scalarText($project['name'] ?? '') ?: $id) . ' | ' . $id];
        }
        return array_values($choices);
    }

    public static function verifyProject($api, $project)
    {
        // The provider's built-in Main project exists even when no custom projects were created.
        if ($project === self::MAIN_PROJECT) {
            return;
        }
        $projects = self::read($api, 'projects', false, true);
        if (!\OneCloud_isApiSuccess($projects['data'] ?? []) || !in_array($project, array_map('strval', array_column($projects['data']['items'] ?? [], 'uuid')), true)) {
            throw new \RuntimeException('The selected custom project could not be verified in this account.');
        }
    }

    public static function selection($account, $kind = 'all', $api = null)
    {
        if (!isset(Accounts::list()[$account]) || !in_array($kind, ['all', 'projects', 'plans'], true)) {
            throw new \RuntimeException('Invalid catalog request.');
        }
        $api = $api ?? Accounts::api($account);
        $api->setRequestBudget(18);
        $result = ['status' => 'success', 'account' => $account, 'plan_choices' => [], 'project_choices' => self::projectChoices([]), 'warnings' => []];
        if ($kind !== 'projects') {
            $plans = self::read($api, 'sizes');
            foreach ($plans['data']['items'] ?? [] as $plan) {
                if (!is_array($plan) || ($id = \OneCloud_apiIdentifier($plan['id'] ?? '')) === '' || !\OneCloud_booleanValue($plan['creation_allowed'] ?? true, true)) {
                    continue;
                }
                $result['plan_choices'][] = ['id' => $id, 'label' => self::planLabel($plan)];
            }
            if (!$result['plan_choices']) {
                $result['warnings'][] = 'Plans could not be loaded. Previous selection was preserved; refresh to retry.';
            } elseif (($plans['cache'] ?? '') === 'stale') {
                $result['warnings'][] = 'Showing previously received plans; the provider refresh did not complete.';
            }
        }
        if ($kind === 'plans') { return $result; }
        $projects = self::read($api, 'projects');
        $result['project_choices'] = self::projectChoices($projects['data']['items'] ?? []);
        if (!\OneCloud_isApiSuccess($projects['data'] ?? [])) {
            $result['warnings'][] = 'Custom projects could not be loaded. Main project remains selectable; refresh to retry.';
        } elseif (($projects['cache'] ?? '') === 'stale') {
            $result['warnings'][] = 'Showing previously received projects; the provider refresh did not complete.';
        }
        return $result;
    }

    public static function cacheKey($api, $type)
    {
        // WHMCS installations can limit tblconfiguration.setting to 64 characters.
        return 'OCCatalog_' . $type . '_' . substr(hash('sha256', $api->cacheScope()), 0, 40);
    }
    public static function get($api, $type, $cacheOnly = false, $requireFresh = false)
    {
        $result = self::read($api, $type, $cacheOnly, $requireFresh);
        return $result['data']['items'] ?? [];
    }

    public static function read($api, $type, $cacheOnly = false, $requireFresh = false)
    {
        if (!in_array($type, ['templates', 'projects', 'sizes'], true)) {
            throw new \InvalidArgumentException('Unknown OneCloud catalog.');
        }
        $key = self::cacheKey($api, $type);
        return ReadCache::get($key, function () use ($api, $type) {
            $api->setRequestTimeouts($type === 'templates' ? 5 : 3, $type === 'templates' ? 20 : 10, 1);
            $methods = ['templates' => 'GetTemplatesResponse', 'projects' => 'ProjectListsResponse', 'sizes' => 'GetSizes'];
            $response = $api->{$methods[$type]}();
            $payload = $response['response'] ?? null;
            $items = is_array($payload) ? ($payload[$type] ?? $payload) : null;
            if (!\OneCloud_isApiSuccess($response) || !is_array($items)) {
                return ['result' => 'error', 'error' => $response['error'] ?? []];
            }
            $ids = [];
            $validItems = [];
            foreach ($items as $item) {
                $id = is_array($item) ? \OneCloud_apiIdentifier($item[$type === 'projects' ? 'uuid' : 'id'] ?? '') : '';
                if ($id === '' && $type !== 'templates') {
                    continue;
                }
                if ($id === '' || isset($ids[$id])) {
                    return ['result' => 'error', 'error' => ['message' => 'Incomplete or ambiguous provider catalog; previous data was preserved.']];
                }
                $ids[$id] = true;
                $validItems[] = $item;
            }
            if ($items && !$validItems) {
                return ['result' => 'error', 'error' => ['message' => 'Unrecognized provider catalog response.']];
            }
            $items = $validItems;
            if ($type === 'templates') {
                $count = count($items);
                $items = $api->formatTemplates($response);
                if (count($items) !== $count) {
                    return ['result' => 'error', 'error' => ['message' => 'Incomplete operating system catalog; existing options were preserved.']];
                }
                if (!$items && !empty($response['response']['templates'] ?? $response['response'])) {
                    return ['result' => 'error', 'error' => ['message' => 'Unrecognized operating system catalog response.']];
                }
            }
            return ['result' => 'success', 'items' => Runtime::publicPayload($items)];
        }, function ($response) {
            return \OneCloud_isApiSuccess($response) && is_array($response['items'] ?? null);
        }, 3600, 86400, $cacheOnly, $requireFresh, true);
    }
}
