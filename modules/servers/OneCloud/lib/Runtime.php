<?php

namespace WHMCS\Module\Server\OneCloud;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit;
}

/** Small, bounded records only; VM identity remains in the native service field. */
require_once __DIR__ . '/shared/WaitRecovery.php';
require_once __DIR__ . '/shared/PublicData.php';
require_once __DIR__ . '/shared/BillingResume.php';
final class Runtime
{
    private static $requestId = '';

    public static function setRequestId($id)
    {
        if (!is_string($id) || ($id !== '' && !preg_match('/^[a-f0-9]{24,64}$/D', $id))) {
            throw new \InvalidArgumentException('Invalid request identifier.');
        }
        self::$requestId = $id;
    }
    public static function read($key, array $default = [])
    {
        $setting = self::key($key);
        $value = Capsule::table('tblconfiguration')->where('setting', $setting)->value('value');
        // Older installs with wider columns may still hold journals under the full key.
        if ($value === null && $setting !== 'OneCloudV4.' . $key) {
            $value = Capsule::table('tblconfiguration')->where('setting', 'OneCloudV4.' . $key)->value('value');
            if ($value === null && Capsule::table('tblconfiguration')->where('setting', substr('OneCloudV4.' . $key, 0, 64))->value('value') !== null) {
                throw new \RuntimeException('An older OneCloud record has a truncated key. Its ownership must be reconciled before retrying; no operation was resent.');
            }
        }
        if ($value === null) {
            return $default;
        }
        $decoded = is_string($value) ? json_decode($value, true) : null;
        if (!is_array($decoded)) {
            throw new \RuntimeException('A saved OneCloud record is invalid. No operation was resent; review the module records before retrying.');
        }
        return $decoded;
    }

    public static function write($key, array $value)
    {
        $encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($encoded) > 60000) {
            throw new \RuntimeException('OneCloud record exceeds its storage limit.');
        }
        Capsule::table('tblconfiguration')->updateOrInsert(['setting' => self::key($key)], ['value' => $encoded]);
    }

    private static function key($key)
    {
        if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_.:-]{1,256}$/D', $key)) {
            throw new \InvalidArgumentException('Invalid OneCloud settings key.');
        }
        $setting = 'OneCloudV4.' . $key;
        $prefix = 'OneCloudV4.hash.';
        return strlen($setting) <= 64 ? $setting : $prefix . substr(hash('sha256', $key), 0, 64 - strlen($prefix));
    }

    public static function locked($key, callable $callback)
    {
        $name = self::lock($key);
        if ($name === '') {
            throw new \RuntimeException('Another OneCloud request is in progress. Please wait.');
        }
        try {
            return $callback();
        } finally {
            self::unlock($name);
        }
    }

    public static function lock($key)
    {
        $name = substr('oc4:' . hash('sha256', $key), 0, 64);
        $row = Capsule::connection()->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name]);
        return $row && (int) $row->acquired === 1 ? $name : '';
    }

    public static function unlock($name)
    {
        if ($name !== '') {
            Capsule::connection()->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
        }
    }

    public static function features(array $params)
    {
        $settings = self::read('product.defaults') ?: self::read('product.' . (int) ($params['pid'] ?? $params['packageid'] ?? 0));
        return array_merge([
            'network' => true, 'traffic' => true, 'reinstall' => true, 'settings' => true,
            'logs' => true, 'password' => true, 'power' => true, 'console' => true,
            'recovery' => false, 'ssh' => true, 'images' => false,
        ], array_intersect_key($settings['features'] ?? [], array_flip([
            'network', 'traffic', 'reinstall', 'settings', 'logs', 'password', 'power',
            'console', 'recovery', 'ssh', 'images',
        ])));
    }

    public static function notifications($productId = 0)
    {
        $global = self::read('traffic.notifications');
        return $global ?: (self::read('product.' . (int) $productId)['notifications'] ?? ['enabled' => false, 'threshold' => 80]);
    }

    public static function actionFeature($action)
    {
        $groups = [
            'power' => ['AjaxStart', 'AjaxStop', 'AjaxPowerOff', 'AjaxRestart'],
            'network' => ['getIPs', 'RdnsGet', 'RdnsAdd', 'RdnsEdit', 'RdnsDelete', 'Ipv6Enable'],
            'reinstall' => ['Rebuild', 'getTemplates'],
            'recovery' => ['RescueEnable', 'RescueDisable'],
            'settings' => ['HostChange', 'AjaxpaeOn', 'AjaxpaeOff', 'Ajaxcda', 'Ajaxdca', 'IsoMount', 'IsoUnmount'],
            'password' => ['RevealPassword', 'AjaxPassChange', 'ChangePassword'],
            'console' => ['AjaxVncInfo', 'AjaxChangeVNCPassword', 'ConsoleRun', 'ConsoleExchange', 'ConsoleClose', 'ConsoleExternal'],
            'logs' => ['getInstancelogs'],
            'traffic' => ['Traffic'],
            'ssh' => ['SshList', 'SshAdd'],
        ];
        foreach ($groups as $feature => $actions) {
            if (in_array($action, $actions, true)) {
                return $feature;
            }
        }
        return '';
    }

    public static function authorize($action, array $params)
    {
        \OneCloud_verifyClientServiceOwnership($params);
        if (in_array($action, ['StorageAdd', 'getStorage'], true)) {
            throw new \RuntimeException('This operation is no longer supported.');
        }
        if (!empty($_SESSION['adminid'])) {
            if (!function_exists('localAPI')) {
                throw new \RuntimeException('WHMCS administrator permission validation is unavailable.');
            }
            $username = (string) Capsule::table('tbladmins')->where('id', (int) $_SESSION['adminid'])->value('username');
            $details = $username !== '' ? \localAPI('GetAdminDetails', [], $username) : [];
            $allowed = is_string($details['allowedpermissions'] ?? null) ? array_map('trim', explode(',', $details['allowedpermissions'])) : [];
            if (($details['result'] ?? '') !== 'success' || (int) ($details['adminid'] ?? 0) !== (int) $_SESSION['adminid'] || !in_array('View Clients Products/Services', $allowed, true)) {
                throw new \RuntimeException('View Clients Products/Services permission is required.');
            }
            if (!\OneCloud_isReadOnlyClientAction($action) || in_array($action, ['RevealPassword', 'RetryOperation'], true)) {
                if (!in_array('Perform Module Command Operations', $allowed, true) && !in_array('Perform Server Operations', $allowed, true)) {
                    throw new \RuntimeException('Perform Module Command Operations permission is required.');
                }
            }
            return;
        }
        self::authorizeClientPermission($action);
        if ($action === 'AjaxChangeVNCPassword') {
            throw new \RuntimeException('This operation requires an administrator.');
        }
        $feature = self::actionFeature($action);
        if ($feature !== '' && empty(self::features($params)[$feature])) {
            throw new \RuntimeException('This feature is disabled for this product.');
        }
    }

    private static function authorizeClientPermission($action)
    {
        if (!class_exists('\WHMCS\Authentication\CurrentUser')) {
            if (!empty($_SESSION['cid'])) {
                throw new \RuntimeException('Service management requires a verified account user.');
            }
            return;
        }
        $current = new \WHMCS\Authentication\CurrentUser();
        $user = $current->user();
        $client = $current->client();
        if (!$user || !$client || (int) $user->id <= 0 || (int) $client->id !== (int) ($_SESSION['uid'] ?? 0)) {
            throw new \RuntimeException('The authenticated user and client account could not be verified.');
        }
        if ($client->isOwnedBy($user)) { return; }
        $result = function_exists('localAPI') ? \localAPI('GetUserPermissions', ['user_id' => (int) $user->id, 'client_id' => (int) $client->id]) : [];
        $permissions = $result['permissions'] ?? [];
        if (is_string($permissions)) { $permissions = array_map('trim', explode(',', $permissions)); }
        if (!is_array($permissions) || ($result['result'] ?? '') !== 'success') { $permissions = []; }
        // Unknown response shapes fail closed; a successful lookup alone grants no permissions.
        $required = \OneCloud_isReadOnlyClientAction($action) && !in_array($action, ['RevealPassword', 'RetryOperation'], true) ? 'products' : 'manageproducts';
        if (!in_array('products', $permissions, true) || !in_array($required, $permissions, true)) {
            throw new \RuntimeException('The authenticated user does not have permission to manage this service.');
        }
    }

    public static function assertNoPendingOperation(array $record)
    {
        if (in_array($record['state'] ?? '', ['sending', 'running', 'uncertain'], true)) {
            throw new \RuntimeException('The previous request has an unknown result. Support must reconcile it in OneProvider before another attempt.');
        }
        if (($record['action'] ?? '') === 'Rebuild' && in_array($record['stage'] ?? '', ['accepted', 'installing'], true)) {
            throw new \RuntimeException('Reinstallation has been accepted. Wait for confirmed completion or ask support to reconcile its status.');
        }
    }

    public static function operationStatus($serviceId, array $info = [])
    {
        $key = 'operation.' . (int) $serviceId;
        $record = self::read($key);
        // Status serialization must not reconcile an unscoped or older snapshot.
        $pending = in_array($record['state'] ?? '', ['sending', 'running', 'uncertain'], true)
            || in_array($record['stage'] ?? '', ['accepted', 'installing'], true);
        return ['action' => $record['action'] ?? '', 'state' => $record['state'] ?? '',
            'id' => $record['id'] ?? '', 'stage' => $record['stage'] ?? '', 'at' => (int) ($record['at'] ?? 0),
            'reviewRequired' => ($record['action'] ?? '') === 'Rebuild' && $pending
                && (int) ($record['at'] ?? 0) > 0 && time() - (int) $record['at'] >= 900];
    }

    public static function credentialsReady(array $operation, array $info, array $credential = [])
    {
        if (!empty($credential['unverified']) && !(($operation['action'] ?? '') === 'Rebuild'
            && ($operation['state'] ?? '') === 'success' && ($operation['stage'] ?? '') === 'completed'
            && (int) ($operation['at'] ?? 0) >= (int) ($credential['at'] ?? PHP_INT_MAX))) { return false; }
        if (($operation['action'] ?? '') === 'OperationRecovery' && !empty($operation['credentials_cleared'])) { return false; }
        if (empty($info['_onecloud_installation_known']) || !empty($info['response']['is_installing'])) {
            return false;
        }
        if (in_array($operation['action'] ?? '', ['Rebuild', 'ChangePassword'], true)
            && in_array($operation['state'] ?? '', ['sending', 'running', 'uncertain'], true)) {
            return false;
        }
        if (($operation['action'] ?? '') === 'Rebuild' && ($operation['state'] ?? '') === 'success') {
            return ($operation['stage'] ?? '') === 'completed';
        }
        return true;
    }

    /** Persist before transmission. Never retry an ambiguous billable/destructive operation. */
    public static function mutation($serviceId, $action, array $safeInput, callable $send, $complete = null)
    {
        return self::locked('service.' . (int) $serviceId, function () use ($serviceId, $action, $safeInput, $send, $complete) {
            $key = 'operation.' . (int) $serviceId;
            $previous = self::read($key);
            \WhmcsProviderWaitRecoveryV1::assertNotRetired('OneCloud', $serviceId, self::$requestId);
            self::assertNoPendingOperation($previous);
            if ($action === 'CreateAccount' && ($previous['action'] ?? '') === $action && ($previous['state'] ?? '') === 'success') {
                throw new \RuntimeException('VM creation was already accepted. Recover its confirmed ID before retrying provisioning.');
            }
            $fingerprint = hash('sha256', json_encode([$action, $action === 'Rebuild' ? array_diff_key($safeInput, ['rebuild_evidence' => true]) : $safeInput], JSON_THROW_ON_ERROR));
            if (self::$requestId !== '' && ($previous['id'] ?? '') === self::$requestId
                && (($previous['fingerprint'] ?? '') !== $fingerprint || ($previous['state'] ?? '') === 'success')) {
                throw new \RuntimeException('This request was already recorded. Check its result before another attempt.');
            }
            if (($previous['fingerprint'] ?? '') === $fingerprint && ($previous['state'] ?? '') === 'success'
                && time() - (int) ($previous['at'] ?? 0) < 120) {
                throw new \RuntimeException('This request was already accepted. Refresh the VM state before repeating it.');
            }
            $record = ['action' => $action, 'state' => 'sending', 'at' => time(), 'fingerprint' => $fingerprint,
                'id' => self::$requestId !== '' ? self::$requestId : bin2hex(random_bytes(12))];
            if ($action === 'Rebuild' && isset($safeInput['rebuild_evidence'])) { $record['rebuild'] = $safeInput['rebuild_evidence']; }
            if ($action === 'HostChange') {
                $record['hostname'] = \OneCloud_normalizeHostname($safeInput[1] ?? '');
            }
            self::write($key, $record);
            try {
                $response = $send();
                $code = (int) ($response['error']['http_code'] ?? 0);
                $success = \OneCloud_isApiSuccess($response);
                $notSent = ($response['error']['not_sent'] ?? false) === true;
                $record['state'] = $success ? 'success' : (($notSent || ($code >= 400 && $code < 500 && !in_array($code, [408, 425, 429], true))) ? 'rejected' : 'uncertain');
                if ($success && $action === 'Rebuild') {
                    $record['stage'] = 'accepted';
                }
                self::write($key, $record);
                self::audit($serviceId, $action, $record['state']);
            } catch (\Throwable $e) {
                $record['state'] = 'uncertain';
                self::write($key, $record);
                throw $e;
            }
            // Credential/native completion must not run after a newer mutation can acquire this lock.
            return $complete ? $complete($response, $record) : $response;
        });
    }

    public static function audit($serviceId, $action, $result)
    {
        $actor = !empty($_SESSION['adminid']) ? 'admin:' . (int) $_SESSION['adminid'] : 'client:' . (int) ($_SESSION['uid'] ?? 0);
        if (function_exists('logActivity')) {
            try {
                \logActivity('OneCloud service #' . (int) $serviceId . ' ' . preg_replace('/[^A-Za-z0-9_]/', '', $action)
                    . ' [' . $result . '] ' . $actor);
            } catch (\Throwable $e) {
                // The persistent operation journal remains authoritative if activity logging fails.
            }
        }
    }

    use \WhmcsProviderPublicDataV1;

    public static function errorMessage(\Throwable $error)
    {
        // Query exceptions can embed SQL bindings, including encrypted or plaintext secrets.
        if ($error instanceof \PDOException || $error instanceof \Error) {
            return 'The request could not be completed. Please contact support.';
        }
        $message = trim(preg_replace('/[\x00-\x1F\x7F]/', ' ', self::redactText($error->getMessage())));
        return $message === '' ? 'Request unavailable.' : substr($message, 0, 300);
    }

    public static function adminErrorMessage(\Throwable $error)
    {
        if ($error instanceof \Error) {
            // Never expose TypeError arguments, SQL bindings, full paths or stack traces.
            $kind = preg_replace('/[^A-Za-z0-9_]/', '', get_class($error));
            return 'Module runtime error [' . $kind . ' at ' . basename($error->getFile()) . ':' . $error->getLine()
                . ']. Existing data was preserved. Verify that all files from the same release were uploaded and PHP OPcache was refreshed.';
        }
        if (!$error instanceof \PDOException) {
            return self::errorMessage($error);
        }
        $info = $error->errorInfo ?? [];
        $state = preg_match('/^[A-Z0-9]{5}$/D', (string) ($info[0] ?? '')) ? $info[0] : 'unknown';
        $code = (int) ($info[1] ?? 0);
        $reasons = [1406 => 'A value exceeds the database column limit', 1366 => 'A value does not match the database column type',
            1054 => 'The installed database schema differs from the expected columns', 1146 => 'A required native table is missing',
            1142 => 'The database user lacks a required permission', 1205 => 'The database is busy; retry this batch', 1213 => 'Concurrent database update; retry this batch'];
        return ($reasons[$code] ?? 'The database rejected this update') . ' (SQLSTATE ' . $state . ', code ' . $code . '). No SQL bindings or credentials are included.';
    }

    public static function parsePublicKey($input)
    {
        if (!is_string($input) || strlen($input) > 16384 || strpos($input, 'PRIVATE KEY') !== false
            || !preg_match('/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(?:256|384|521)) ([A-Za-z0-9+\/]+=*)(?: [^\r\n]*)?$/D', trim($input), $m)) {
            throw new \InvalidArgumentException('A single OpenSSH public key is required. Private keys are not accepted.');
        }
        $binary = base64_decode($m[2], true);
        if ($binary === false || strlen($binary) < 12) {
            throw new \InvalidArgumentException('Invalid SSH public key.');
        }
        $length = unpack('N', substr($binary, 0, 4))[1];
        if ($length !== strlen($m[1]) || substr($binary, 4, $length) !== $m[1]) {
            throw new \InvalidArgumentException('SSH key type does not match its contents.');
        }
        $offset = 4 + $length;
        $readPart = function () use ($binary, &$offset) {
            if ($offset + 4 > strlen($binary)) {
                throw new \InvalidArgumentException('Truncated SSH key.');
            }
            $size = unpack('N', substr($binary, $offset, 4))[1];
            $offset += 4;
            if ($size < 1 || $offset + $size > strlen($binary)) {
                throw new \InvalidArgumentException('Invalid SSH key field.');
            }
            $part = substr($binary, $offset, $size);
            $offset += $size;
            return $part;
        };
        $first = $readPart();
        if ($m[1] === 'ssh-ed25519') {
            if (strlen($first) !== 32) {
                throw new \InvalidArgumentException('Invalid Ed25519 public key length.');
            }
        } elseif ($m[1] === 'ssh-rsa') {
            $modulus = $readPart();
            if (strlen($first) > 8 || strlen(ltrim($modulus, "\0")) < 256) {
                throw new \InvalidArgumentException('RSA keys must be at least 2048 bits.');
            }
        } else {
            $point = $readPart();
            $curve = substr($m[1], strlen('ecdsa-sha2-'));
            $sizes = ['nistp256' => 65, 'nistp384' => 97, 'nistp521' => 133];
            if ($first !== $curve || strlen($point) !== $sizes[$curve] || ord($point[0]) !== 4) {
                throw new \InvalidArgumentException('Invalid ECDSA public key.');
            }
        }
        if ($offset !== strlen($binary)) {
            throw new \InvalidArgumentException('Unexpected SSH key trailing data.');
        }
        return ['public_key' => $m[1] . ' ' . $m[2], 'fingerprint' => 'SHA256:' . rtrim(base64_encode(hash('sha256', $binary, true)), '=')];
    }
}
