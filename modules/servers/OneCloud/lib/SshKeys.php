<?php

namespace WHMCS\Module\Server\OneCloud;

use WHMCS\Database\Capsule;

if (!defined('WHMCS')) {
    exit;
}

final class SshKeys
{
    private static function key($account, $owner)
    {
        return 'ssh.' . hash('sha256', $account) . '.' . (int) $owner;
    }

    public static function owner(array $params)
    {
        $id = (int) Capsule::table('tblhosting')->where('id', (int) ($params['serviceid'] ?? 0))->value('userid');
        if ($id <= 0) {
            throw new \RuntimeException('Service owner could not be verified.');
        }
        return $id;
    }

    public static function list($account, $owner)
    {
        return Runtime::read(self::key($account, $owner));
    }

    public static function resolve($account, $owner, $id)
    {
        $keys = self::list($account, $owner);
        if (!isset($keys[$id]) || ($keys[$id]['state'] ?? '') !== 'registered' || empty($keys[$id]['provider_id'])) {
            throw new \RuntimeException('The SSH key is not registered to this client and account.');
        }
        return $keys[$id]['provider_id'];
    }

    public static function forService($account, $owner, $serviceId)
    {
        return array_filter(self::list($account, $owner), function ($key) use ($serviceId) {
            return in_array((int) $serviceId, $key['services'] ?? [], true);
        });
    }

    public static function register($api, $account, $owner, $name, $publicKey, $serviceId = 0)
    {
        if (!is_string($name) || trim($name) === '' || strlen($name) > 80 || !is_string($publicKey) || strlen($publicKey) > 4096) {
            throw new \InvalidArgumentException('A key name and a valid public key are required.');
        }
        $parsed = Runtime::parsePublicKey($publicKey);
        if ($serviceId > 0 && self::owner(['serviceid' => $serviceId]) !== (int) $owner) {
            throw new \RuntimeException('Service ownership could not be verified.');
        }
        return Runtime::locked(self::key($account, $owner), function () use ($api, $account, $owner, $name, $parsed, $serviceId) {
            $keys = self::list($account, $owner);
            foreach ($keys as $id => $key) {
                if ($key['fingerprint'] === $parsed['fingerprint']) {
                    if ($key['state'] !== 'registered') {
                        throw new \RuntimeException('This key registration needs administrator reconciliation before retry.');
                    }
                    $keys[$id]['services'] = array_values(array_unique(array_merge($key['services'] ?? [], $serviceId > 0 ? [(int) $serviceId] : [])));
                    $keys[$id]['public_key'] = $parsed['public_key'];
                    Runtime::write(self::key($account, $owner), $keys);
                    return ['id' => $id] + $keys[$id];
                }
            }
            if (count($keys) >= 5) {
                throw new \RuntimeException('Five keys per client and account are supported. Contact support to retire a key.');
            }
            $id = bin2hex(random_bytes(16));
            $keys[$id] = ['name' => trim($name), 'fingerprint' => $parsed['fingerprint'], 'state' => 'sending', 'at' => time(),
                'public_key' => $parsed['public_key'], 'services' => $serviceId > 0 ? [(int) $serviceId] : []];
            Runtime::write(self::key($account, $owner), $keys);
            $providerName = 'whmcs-' . $owner . '-' . $id;
            $response = $api->SSHKeyNew($providerName, $parsed['public_key']);
            $providerId = \OneCloud_apiIdentifier($response['response']['sshKey'] ?? $response['response']['uuid'] ?? $response['response']['id'] ?? '');
            if (is_array($response['response'] ?? null) && array_key_exists('keys', $response['response'])) {
                $matches = [];
                foreach (is_array($response['response']['keys']) ? $response['response']['keys'] : [] as $row) {
                    if (!is_array($row) || ($row['name'] ?? '') !== $providerName || ($row['value'] ?? '') !== $parsed['public_key']) { continue; }
                    $candidate = \OneCloud_apiIdentifier($row['uuid'] ?? '');
                    if ($candidate !== '') { $matches[] = $candidate; }
                }
                $providerId = count($matches) === 1 ? $matches[0] : '';
            }
            if (!\OneCloud_isApiSuccess($response) || $providerId === '') {
                $keys[$id]['state'] = 'uncertain';
                Runtime::write(self::key($account, $owner), $keys);
                throw new \RuntimeException('The provider did not confirm a key identifier. Support must reconcile the registration; it was not retried.');
            }
            $keys[$id]['state'] = 'registered';
            $keys[$id]['provider_id'] = $providerId;
            Runtime::write(self::key($account, $owner), $keys);
            return ['id' => $id] + $keys[$id];
        });
    }
}
