<?php

namespace WHMCS\Module\Server\OneCloud;

if (!defined('WHMCS')) {
    exit;
}
require_once __DIR__ . '/ConsoleSession.php';
require_once __DIR__ . '/PanelIcons.php';
require_once __DIR__ . '/OperationRecovery.php';
require_once __DIR__ . '/ReverseDns.php';

final class ServicePanel
{
    public static function requireSecureAction($action)
    {
        if (in_array($action, ['RevealPassword', 'AjaxPassChange', 'ChangePassword', 'Rebuild', 'RescueEnable'], true)
            && !ConsoleSession::secureRequest()) {
            throw new \RuntimeException('HTTPS is required for service credential operations.');
        }
    }

    public static function entry(array $params, $admin)
    {
        $Action = \OneCloud_requestSubAction();
        $verifiedRequest = false;
        try {
            Runtime::authorize($Action ?: 'PanelStatus', $params);
            if ($admin && empty($_SESSION['adminid'])) {
                throw new \RuntimeException('Administrator authentication is required.');
            }
            if (in_array($params['status'] ?? '', ['Terminated', 'Cancelled', 'Fraud'], true)) {
                if ($Action !== '') { throw new \RuntimeException('VM controls are unavailable for this service status.'); }
                return [];
            }
            $VMID = \OneCloud_serviceVmId($params);
            $operation = Runtime::read('operation.' . (int) $params['serviceid']);
            if ($admin && $Action === '' && $VMID === '' && (!Runtime::read('binding.' . (int) $params['serviceid']) || (($operation['action'] ?? '') === 'CreateAccount' && ($operation['state'] ?? '') === 'rejected'))) {
                require_once dirname(__DIR__, 3) . '/addons/OneCloud/shared/service-attachment.php';
                return ['OneCloud' => \WhmcsProviderServiceAttachmentV1::render('OneCloud', (int) $params['serviceid'])];
            }
            if ($Action !== '') {
                \OneCloud_verifySubActionRequest($Action, $params);
                $verifiedRequest = true;
                Runtime::setRequestId($_POST['request_id'] ?? '');
                if (!in_array($params['status'] ?? '', ['Active', 'Suspended'], true)
                    || (($params['status'] ?? '') !== 'Active' && !\OneCloud_isReadOnlyClientAction($Action))) {
                    throw new \RuntimeException('VM controls are unavailable for this service status.');
                }
                if ($VMID === '') {
                    \OneCloud_jsonExit(['status' => 'empty'] + \OneCloud_dataTablesPayload([], 'VM ID is not set for this service.'));
                }
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                if (in_array($Action, ['ConsoleRun', 'ConsoleExchange', 'ConsoleClose'], true)) {
                    if (!ConsoleSession::secureRequest()) {
                        throw new \RuntimeException('HTTPS is required for console access.');
                    }
                    try {
                        $reply = $Action === 'ConsoleRun' ? PhpConsoleRelay::run($params, $VMID, $_POST['ticket'] ?? '')
                            : ($Action === 'ConsoleClose' ? PhpConsoleRelay::close($params, $VMID, $_POST['ticket'] ?? '')
                            : PhpConsoleRelay::exchange($params, $VMID, $_POST));
                    } catch (\Throwable $e) {
                        $reply = ['status' => 'error', 'code' => 'console_php_closed', 'message' => self::strings()['consolePhpClosed']];
                    }
                    \OneCloud_jsonExit($reply);
                }
                $OneCloud = Accounts::forService($params);
                $OneCloud->setRequestTimeouts(3, 10, 1);
                $OneCloud->setRequestBudget(in_array($Action, ['Rebuild', 'AjaxPassChange'], true) ? 28 : ($Action === 'getTemplates' ? 22 : 15));
                if ($OneCloud->OneCloud_LicenseCheck() !== 'Active') {
                    throw new \RuntimeException('The module is not available.');
                }
                if ($Action === 'RetryOperation') {
                    \OneCloud_jsonExit(OperationRecovery::check(
                        $OneCloud,
                        $params,
                        $VMID,
                        $_POST['request_id'] ?? '',
                        $_POST['prior_id'] ?? '',
                        $_POST['retry_action'] ?? ''
                    ));
                }
                if ($Action === 'RevealPassword') {
                    Runtime::audit((int) $params['serviceid'], 'RevealPassword', 'requested');
                    $password = \OneCloud_extractCredentialValue($params, ['password']);
                    $credential = Runtime::read('credential.' . (int) $params['serviceid']);
                    if (!$credential) {
                        // Old services may still have WHMCS's generated password, not the delivery password.
                        $live = $OneCloud->GetVMInformation($VMID);
                        $providerPassword = \OneCloud_isApiSuccess($live) ? \OneCloud_extractCredentialValue($live, ['rootpassword', 'root_password', 'password']) : '';
                        if ($providerPassword !== '') {
                            $password = $providerPassword;
                        }
                    }
                    if (!empty($credential['pending']) || !empty($credential['unverified'])) {
                        $password = '';
                    }
                    \OneCloud_jsonExit(['status' => $password === '' ? 'empty' : 'success', 'password' => $password,
                        'username' => \OneCloud_serviceUsername($params), 'message' => self::strings()['deliveryPassword']]);
                }
                if ($Action === 'AjaxVncInfo') {
                    \OneCloud_jsonExit(ConsoleSession::create($OneCloud, $params, $VMID));
                }
                if ($Action === 'ConsoleExternal') {
                    \OneCloud_jsonExit(ConsoleSession::external($OneCloud, $params, $VMID));
                }
                if ($Action === 'SshList' || $Action === 'SshAdd') {
                    $account = Accounts::serviceAccount($params);
                    $owner = SshKeys::owner($params);
                    if ($Action === 'SshAdd') {
                        SshKeys::register($OneCloud, $account, $owner, $_POST['name'] ?? '', $_POST['public_key'] ?? '', (int) $params['serviceid']);
                    }
                    $keys = [];
                    foreach (SshKeys::forService($account, $owner, (int) $params['serviceid']) as $id => $key) {
                        $keys[] = ['id' => $id, 'name' => $key['name'], 'fingerprint' => $key['fingerprint'], 'state' => $key['state'], 'publicKey' => $key['public_key'] ?? ''];
                    }
                    \OneCloud_jsonExit(['status' => 'success', 'keys' => $keys, 'message' => self::strings()['sshNotice']]);
                }
                if ($Action === 'AjaxChangeVNCPassword') {
                    \OneCloud_jsonExit(['status' => 'unavailable', 'message' => self::strings()['consoleUnavailable']]);
                }
                if ($Action === 'PanelStatus') {
                    \OneCloud_jsonExit(['status' => 'success', 'snapshot' => self::status($OneCloud, $params, $VMID, $admin)]);
                }
                $needsInfo = in_array($Action, ['Traffic', 'Rebuild', 'IsoMount', 'RdnsGet', 'RdnsAdd', 'RdnsEdit', 'RdnsDelete'], true)
                    || \OneCloud_actionNeedsVmInfo($Action);
                $freshAuthorization = in_array($Action, ['Rebuild', 'IsoMount', 'RdnsAdd', 'RdnsEdit', 'RdnsDelete'], true);
                $GetVMInformation = $needsInfo ? \OneCloud_getVmInformationResilient($OneCloud, $params, $VMID, !$freshAuthorization, true) : [];
                if ($Action === 'Traffic') {
                    if (!\OneCloud_hasUsableVmInfo($GetVMInformation)) {
                        throw new \RuntimeException('Traffic information is temporarily unavailable.');
                    }
                    $bandwidth = $GetVMInformation['response']['server_bandwidth'] ?? [];
                    $traffic = self::traffic($bandwidth, $_POST['from'] ?? '', $_POST['to'] ?? '');
                    $traffic['summary'] = TrafficPolicy::summary($GetVMInformation['response']['server_info'] ?? [], $GetVMInformation['response']['server_state'] ?? [], $bandwidth);
                    \OneCloud_jsonExit(['status' => 'success', 'traffic' => $traffic,
                        'cache' => $GetVMInformation['_onecloud_cache_status'] ?? 'live']);
                }
                self::validateAction($Action, $params, $VMID, $OneCloud, $GetVMInformation);
                $_LANG = \OneCloudHelper::getLang();
                $tpl = '';
                include dirname(__DIR__) . '/configs/ServiceAction.php';
            }
            $html = self::render($params, $VMID, $admin);
            return $admin ? ['OneCloud' => $html] : [
                'tabOverviewReplacementTemplate' => 'templates/panel.tpl',
                'templateVariables' => ['onecloudPanel' => $html],
            ];
        } catch (\Throwable $e) {
            if ($Action !== '') {
                if ($Action === 'Rebuild' && $verifiedRequest) {
                    $operation = Runtime::operationStatus((int) ($params['serviceid'] ?? 0));
                    \OneCloud_jsonExit(['status' => 'error', 'code' => 'rebuild_failed', 'operation' => $operation,
                        'message' => Runtime::errorMessage($e)]);
                }
                \OneCloud_jsonExit(['status' => 'error'] + \OneCloud_dataTablesPayload([], Runtime::errorMessage($e)));
            }
            return $admin ? \OneCloud_adminSafePanel('OneCloud', Runtime::adminErrorMessage($e))
                : \OneCloud_clientUnavailableResponse('Service management is temporarily unavailable. Please contact support.');
        }
    }

    private static function validateAction($action, array $params, $vmId, $api, array $info)
    {
        if ($action === 'Rebuild') {
            Runtime::assertNoPendingOperation(Runtime::read('operation.' . (int) $params['serviceid']));
            $template = \OneCloud_apiIdentifier($_POST['LinuxOS'] ?? '');
            if (($_POST['confirmation'] ?? '') !== 'yes') {
                throw new \RuntimeException('Confirm data erasure before reinstalling.');
            }
            if (!\OneCloud_hasUsableVmInfo($info) || !in_array($info['_onecloud_cache_status'] ?? '', ['live', 'fresh'], true)
                || empty($info['_onecloud_installation_known']) || !empty($info['response']['is_installing'])
                || !in_array($info['response']['server_state']['state'] ?? '', ['online', 'offline'], true)
                || (isset($info['response']['server_info']['id']) && (string) $info['response']['server_info']['id'] !== (string) $vmId)) {
                throw new \RuntimeException('A current non-installing VM status is required. No reinstall request was sent.');
            }
            $catalog = Catalog::read($api, 'templates', true);
            if ($catalog['cache'] !== 'fresh' || $catalog['observed_at'] < time() - 300) {
                $catalog = Catalog::read($api, 'templates', false, true);
            }
            if (!\OneCloud_isApiSuccess($catalog['data'])) {
                throw new \RuntimeException('The operating system list could not be verified. No reinstall request was sent.');
            }
            if ($template === '' || !in_array($template, array_map('strval', array_column(OsPolicy::filter($catalog['data']['items']), 'TemplateID')), true)) {
                throw new \RuntimeException('The selected operating system is not in the available template list. No reinstall request was sent.');
            }
        }
        if (in_array($action, ['RdnsAdd', 'RdnsEdit', 'RdnsDelete', 'IsoMount'], true)) {
            if (!\OneCloud_hasUsableVmInfo($info) || in_array($info['_onecloud_cache_status'] ?? '', ['stale', 'local', 'missing'], true)) {
                throw new \RuntimeException('Fresh provider information is required for this operation.');
            }
        }
        if ($action === 'RdnsAdd') {
            ReverseDns::authorize($info, $_POST['ip'] ?? '');
        }
        if ($action === 'IsoMount') {
            $images = [];
            foreach ($info['response']['iso_images'] ?? [] as $key => $iso) {
                if (is_string($iso)) {
                    $images[] = $iso;
                } elseif (is_array($iso)) {
                    $images[] = (string) ($iso['id'] ?? $iso['name'] ?? '');
                }
            }
            if (!is_string($_POST['isoimg'] ?? null) || !in_array($_POST['isoimg'], $images, true)) {
                throw new \RuntimeException('The ISO is not in the current provider image list.');
            }
        }
        if (in_array($action, ['RdnsEdit', 'RdnsDelete'], true)) {
            ReverseDns::authorize($info, $_POST['record_id'] ?? '');
        }
    }

    public static function status($api, array $params, $vmId, $admin)
    {
        $operation = Runtime::operationStatus((int) $params['serviceid']);
        $fresh = \WhmcsProviderWaitRecoveryV1::eligible($operation) || Lifecycle::pendingPower($operation) || ($operation['action'] === 'Rebuild' && (in_array($operation['state'], ['sending', 'running', 'uncertain'], true)
            || in_array($operation['stage'], ['accepted', 'installing'], true))) || (in_array($operation['action'], ['AjaxStart', 'AjaxStop', 'AjaxPowerOff', 'AjaxRestart'], true)
            && $operation['at'] >= time() - 120);
        $info = \OneCloud_getVmInformationResilient($api, $params, $vmId, !$fresh, true);
        return self::snapshot($params, $vmId, $info, $api, $admin);
    }

    public static function snapshot(array $params, $vmId, array $response, $api, $admin)
    {
        $payload = $response['response'] ?? [];
        $info = $payload['server_info'] ?? [];
        $state = $payload['server_state'] ?? [];
        $identity = \OneCloud_serverIdentityPayload($api, $info, $admin ? '../' : '');
        $features = Runtime::features($params);
        $operation = Runtime::operationStatus((int) ($params['serviceid'] ?? 0), $response);
        $ipv6 = '';
        foreach ($payload['ips'] ?? [] as $address) {
            if (is_array($address) && is_string($address['ip'] ?? null) && filter_var($address['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) { $ipv6 = $address['ip']; break; }
        }
        $snapshot = [
            'vmId' => $vmId, 'hostname' => $info['hostname'] ?? $params['domain'] ?? '',
            'ip' => $info['ipaddress'] ?? $params['dedicatedip'] ?? '', 'username' => \OneCloud_serviceUsername($params, $info),
            'ipv6' => $ipv6,
            'os' => $info['template'] ?? '', 'osImage' => $identity['os_image_url'],
            'flag' => $identity['country_flag_url'], 'location' => $identity['location_label'],
            'cpu' => TrafficPolicy::number($info['cpus'] ?? null) ?: null,
            'ram' => TrafficPolicy::number($info['ram_mb'] ?? null) ?: null,
            'disk' => TrafficPolicy::number($info['space_gb'] ?? null) ?: null,
            'quota' => $info['bandwidth_gb'] ?? '', 'state' => $state['state'] ?? 'unknown',
            'traffic' => TrafficPolicy::summary($info, $state, $payload['server_bandwidth'] ?? []),
            'resourceUsage' => [],
            'billingState' => $params['status'] ?? 'Unknown', 'cache' => $response['_onecloud_cache_status'] ?? 'live',
            'installing' => $payload['is_installing'] ?? false, 'progress' => $payload['progress'] ?? null,
            'bandSuspend' => TrafficPolicy::suspensionState($response),
            'message' => empty($response['_onecloud_cache_message']) ? '' : self::strings()['staleNotice'],
            'observedAt' => (int) ($response['_onecloud_observed_at'] ?? 0),
            'retryAfter' => (int) ($response['_onecloud_retry_after'] ?? 0),
            'operation' => $operation,
            'operationPending' => in_array($operation['state'], ['sending', 'running', 'uncertain'], true)
                || ($operation['action'] === 'Rebuild' && in_array($operation['stage'], ['accepted', 'installing'], true)),
        ];
        if (!\OneCloud_isApiSuccess($response)) {
            $snapshot['state'] = 'api_error';
            $snapshot['cache'] = 'local';
            $snapshot['message'] = self::strings()['statusUnavailable'];
        }
        if ($snapshot['installing']) {
            $snapshot['state'] = 'installing';
        }
        if ($admin || !empty($features['settings'])) {
            $snapshot['iso'] = $state['iso'] ?? '';
            $snapshot['bootorder'] = $state['bootorder'] ?? '';
            $snapshot['pae'] = isset($state['pae']) && $state['pae'] !== '' ? \OneCloud_booleanValue($state['pae']) : null;
        }
        if ($admin || !empty($features['settings'])) {
            $snapshot['isos'] = $payload['iso_images'] ?? [];
        }
        return Runtime::publicPayload($snapshot);
    }

    public static function traffic(array $bandwidth, $from, $to)
    {
        if (!is_string($from) || !is_string($to)) {
            throw new \InvalidArgumentException('Invalid date range.');
        }
        foreach ([$from, $to] as $date) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, new \DateTimeZone('UTC'));
            if (!$parsed || $parsed->format('Y-m-d') !== $date) {
                throw new \InvalidArgumentException('Use YYYY-MM-DD dates.');
            }
        }
        if ($from > $to || strtotime($to) - strtotime($from) > 180 * 86400) {
            throw new \InvalidArgumentException('The date range must not exceed 180 days.');
        }
        $rows = [];
        foreach ($bandwidth['usage'] ?? [] as $key => $usage) {
            $date = (string) $key;
            if (preg_match('/^\d{8}$/D', $date)) {
                $date = substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2);
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || $date < $from || $date > $to) {
                continue;
            }
            $number = function ($value) {
                return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0 ? (float) $value : null;
            };
            $rows[] = ['date' => $date, 'total' => $number($usage),
                'in' => $number($bandwidth['in'][$key] ?? null), 'out' => $number($bandwidth['out'][$key] ?? null)];
        }
        usort($rows, function ($a, $b) {
            return strcmp($a['date'], $b['date']);
        });
        $total = $rows && !in_array(null, array_column($rows, 'total'), true) ? array_sum(array_column($rows, 'total')) : null;
        return ['rows' => $rows, 'recordedTotal' => $total, 'unit' => 'GB', 'from' => $from, 'to' => $to,
            'timezone' => 'Provider reporting dates; timezone not supplied by API',
            'quota' => $bandwidth['limit'] ?? null, 'billingUsed' => $bandwidth['used'] ?? null,
            'billingFree' => $bandwidth['free'] ?? null];
    }

    public static function strings()
    {
        $language = strtolower((string) ($_SESSION['Language'] ?? $GLOBALS['CONFIG']['Language'] ?? 'english'));
        $file = in_array($language, ['farsi', 'persian', 'fa'], true) ? 'fa' : 'en';
        return require dirname(__DIR__) . '/lang/panel-' . $file . '.php';
    }

    public static function render(array $params, $vmId, $admin)
    {
        $labels = self::strings();
        $features = Runtime::features($params);
        $prefix = $admin ? '../' : '';
        $asset = $prefix . 'modules/servers/OneCloud/assets/';
        $url = $admin ? 'clientsservices.php?userid=' . (int) ($params['userid'] ?? $params['clientsdetails']['userid'] ?? 0) . '&id=' . (int) $params['serviceid']
            : 'clientarea.php?action=productdetails&id=' . (int) $params['serviceid'];
        $config = ['url' => $url, 'asset' => $asset, 'vmId' => $vmId, 'labels' => $labels, 'admin' => (bool) $admin,
            'features' => $features, 'active' => ($params['status'] ?? '') === 'Active'];
        $icon = [PanelIcons::class, 'render'];
        $e = function ($text) {
            return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };
        ob_start();
        try {
            include dirname(__DIR__) . '/templates/panel.php';
            return ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }
}
