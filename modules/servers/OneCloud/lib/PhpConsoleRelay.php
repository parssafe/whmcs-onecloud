<?php

namespace WHMCS\Module\Server\OneCloud;

if (!defined('WHMCS')) { exit; }

/** Bounded request-lifetime TCP relay; only authenticated service routes call it. */
final class PhpConsoleRelay
{
    private const MAX_QUEUE = 2097152;
    private const LIFETIME = 300;
    private const START_TIMEOUT = 25;
    private const CONNECT_BUDGET = 20;
    private const BROWSER_TIMEOUT = 25;

    public static function available()
    {
        return function_exists('stream_socket_client') && function_exists('stream_select')
            && function_exists('openssl_encrypt') && function_exists('openssl_decrypt')
            && function_exists('openssl_get_cipher_methods')
            && in_array('aes-256-gcm', openssl_get_cipher_methods(), true);
    }

    public static function validTarget($host, $port)
    {
        if (!is_string($host) || !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
            || !is_int($port) || $port < 1 || $port > 65535) { return false; }
        $parts = array_map('intval', explode('.', $host));
        return $parts[0] < 224 && !($parts[0] === 100 && $parts[1] >= 64 && $parts[1] <= 127)
            && !($parts[0] === 192 && $parts[1] === 0 && in_array($parts[2], [0, 2], true))
            && !($parts[0] === 198 && in_array($parts[1], [18, 19], true))
            && !($parts[0] === 198 && $parts[1] === 51 && $parts[2] === 100)
            && !($parts[0] === 203 && $parts[1] === 0 && $parts[2] === 113);
    }

    private static function root()
    {
        if (!self::available()) { throw new \RuntimeException('PHP console transport is unavailable.'); }
        $root = rtrim(sys_get_temp_dir(), '/\\') . '/onecloud-console-' . substr(hash('sha256', __DIR__), 0, 24);
        if (is_link($root) || (!is_dir($root) && !@mkdir($root, 0700) && !is_dir($root))) {
            throw new \RuntimeException('Private console temporary storage is unavailable.');
        }
        @chmod($root, 0700);
        $real = realpath($root);
        $web = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
        if (!$real || !is_writable($real) || ($web !== '' && str_starts_with(strtolower($real . DIRECTORY_SEPARATOR), strtolower(rtrim($web, '/\\') . DIRECTORY_SEPARATOR)))
            || (DIRECTORY_SEPARATOR !== '\\' && (fileperms($root) & 0077) !== 0)) {
            throw new \RuntimeException('Console temporary storage must be private and outside the web root.');
        }
        return $root;
    }

    private static function owner(array $params, $vmId)
    {
        $actor = !empty($_SESSION['adminid']) ? 'admin:' . (int) $_SESSION['adminid'] : 'client:' . (int) ($_SESSION['uid'] ?? 0);
        if (session_id() === '' || $actor === 'client:0' || empty($params['serviceid']) || (string) $vmId === '') {
            throw new \RuntimeException('Console authentication is required.');
        }
        return hash('sha256', session_id() . ':' . $actor . ':' . (int) $params['serviceid'] . ':' . $vmId);
    }

    private static function path($ticket, $owner)
    {
        if (!is_string($ticket) || !preg_match('/^[a-f0-9]{64}$/D', $ticket)) {
            throw new \RuntimeException('Invalid console session.');
        }
        return self::root() . '/' . $owner . '-' . hash('sha256', $ticket) . '.session';
    }

    private static function seal(array $state, $ticket)
    {
        $iv = random_bytes(12);
        $data = openssl_encrypt(json_encode($state, JSON_THROW_ON_ERROR), 'aes-256-gcm', hex2bin($ticket), OPENSSL_RAW_DATA, $iv, $tag, 'onecloud-console-v1');
        if ($data === false) { throw new \RuntimeException('Console encryption failed.'); }
        return $iv . $tag . $data;
    }

    private static function update($path, $ticket, callable $callback)
    {
        if (is_link($path)) { throw new \RuntimeException('Invalid console storage.'); }
        $file = @fopen($path, 'r+b');
        if (!$file) { throw new \RuntimeException('Console session has expired.'); }
        try {
            if (!flock($file, LOCK_EX)) { throw new \RuntimeException('Console storage is busy.'); }
            $raw = stream_get_contents($file, 6000001);
            if (!is_string($raw) || strlen($raw) < 29 || strlen($raw) > 6000000) { throw new \RuntimeException('Invalid console storage.'); }
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hex2bin($ticket), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'onecloud-console-v1');
            $state = is_string($plain) ? json_decode($plain, true, 32, JSON_THROW_ON_ERROR) : null;
            if (!is_array($state) || ($state['expires'] ?? 0) < time()) { throw new \RuntimeException('Console session has expired.'); }
            $previous = $state;
            $result = $callback($state);
            if ($state !== $previous) {
                $encoded = self::seal($state, $ticket);
                rewind($file);
                if (!ftruncate($file, 0) || fwrite($file, $encoded) !== strlen($encoded) || !fflush($file)) {
                    throw new \RuntimeException('Console storage write failed.');
                }
            }
            return $result;
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }

    public static function issue(array $params, $vmId, $host, $port)
    {
        if (!self::validTarget($host, $port)) { throw new \RuntimeException('Provider console target is not a public IPv4 address.'); }
        $owner = self::owner($params, $vmId);
        $root = self::root();
        $guard = fopen($root . '/issue.lock', 'c+b');
        if (!$guard) { throw new \RuntimeException('Console storage is unavailable.'); }
        try {
            if (!flock($guard, LOCK_EX)) { throw new \RuntimeException('Console storage is busy.'); }
            foreach (glob($root . '/*.session') ?: [] as $old) {
                if (@filemtime($old) < time() - self::LIFETIME - 30) { @unlink($old); @unlink($old . '.run'); }
            }
            foreach (glob($root . '/' . $owner . '-*.session') ?: [] as $old) {
                // Replacing a console invalidates its old capability and stops its worker.
                @unlink($old); @unlink($old . '.run');
            }
            if (count(glob($root . '/*.session') ?: []) >= 12) { throw new \RuntimeException('Console capacity is temporarily full.'); }
            $ticket = bin2hex(random_bytes(32));
            $path = self::path($ticket, $owner);
            $state = ['host' => $host, 'port' => $port, 'created' => time(), 'expires' => time() + self::LIFETIME + 15,
                'state' => 'pending', 'code' => '', 'diagnostics' => [], 'heartbeat' => time(), 'worker' => 0, 'sequence' => 0, 'input' => '', 'output' => ''];
            $file = fopen($path, 'x+b');
            if (!$file) { throw new \RuntimeException('Console storage is unavailable.'); }
            try {
                @chmod($path, 0600);
                $sealed = self::seal($state, $ticket);
                if (fwrite($file, $sealed) !== strlen($sealed)) { throw new \RuntimeException('Console storage write failed.'); }
            } finally { fclose($file); }
            return $ticket;
        } finally { flock($guard, LOCK_UN); fclose($guard); }
    }

    public static function exchange(array $params, $vmId, array $input)
    {
        $ticket = $input['ticket'] ?? '';
        $path = self::path($ticket, self::owner($params, $vmId));
        $sequence = filter_var($input['sequence'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        $encoded = $input['data'] ?? '';
        if (!$sequence || !is_string($encoded) || strlen($encoded) > 87384) { throw new \RuntimeException('Invalid console packet.'); }
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || strlen($bytes) > 65536) { throw new \RuntimeException('Invalid console packet.'); }
        return self::update($path, $ticket, static function (&$state) use ($sequence, $bytes) {
            if ($sequence !== $state['sequence'] + 1) { throw new \RuntimeException('Console packet order was lost. Reconnect without replaying input.'); }
            $state['sequence'] = $sequence;
            $state['heartbeat'] = time();
            if (($state['state'] === 'pending' && time() - $state['created'] > self::START_TIMEOUT)
                || ($state['state'] === 'starting' && time() - $state['worker'] > self::START_TIMEOUT)
                || ($state['state'] === 'open' && time() - $state['worker'] > 10)) {
                $state['diagnostics'] = ['stage' => $state['state'] === 'pending' ? 'worker_start' : 'worker_heartbeat'];
                $state['state'] = 'closed'; $state['code'] = 'console_php_timeout';
            }
            $queued = base64_decode($state['input'], true) . $bytes;
            if (strlen($queued) > self::MAX_QUEUE) { throw new \RuntimeException('Console send buffer is full.'); }
            $state['input'] = $state['state'] === 'closed' ? '' : base64_encode($queued);
            $output = $state['output']; $state['output'] = '';
            return ['status' => 'success', 'state' => $state['state'], 'code' => $state['code'], 'sequence' => $sequence, 'data' => $output,
                'diagnostics' => $state['state'] === 'closed' ? ($state['diagnostics'] ?? []) : []];
        });
    }

    public static function close(array $params, $vmId, $ticket)
    {
        $path = self::path($ticket, self::owner($params, $vmId));
        if (is_file($path)) {
            self::update($path, $ticket, static function (&$state) { $state['state'] = 'closed'; $state['input'] = ''; $state['output'] = ''; });
            @unlink($path);
        }
        return ['status' => 'success'];
    }

    public static function run(array $params, $vmId, $ticket)
    {
        $path = self::path($ticket, self::owner($params, $vmId));
        if (!is_file($path) || is_link($path)) { throw new \RuntimeException('Console session has expired.'); }
        $run = fopen($path . '.run', 'c+b');
        if (!$run || !flock($run, LOCK_EX | LOCK_NB)) {
            if ($run) { fclose($run); }
            throw new \RuntimeException('Console worker is already running.');
        }
        $slot = null; $socket = null; $code = 'console_php_closed'; $diagnostics = [];
        try {
            // Bound the number of long-running PHP requests per installation.
            for ($i = 0; $i < 2; $i++) {
                $candidate = fopen(self::root() . '/worker-' . $i . '.lock', 'c+b');
                if ($candidate && flock($candidate, LOCK_EX | LOCK_NB)) { $slot = $candidate; break; }
                if ($candidate) { fclose($candidate); }
            }
            if (!$slot) { $code = 'console_php_busy'; return ['status' => 'success', 'code' => $code]; }
            $target = self::update($path, $ticket, static function (&$state) {
                if ($state['state'] !== 'pending' || time() - $state['created'] > self::START_TIMEOUT) { throw new \RuntimeException('Console start ticket has expired or was already used.'); }
                $state['state'] = 'starting'; $state['worker'] = time();
                return [$state['host'], $state['port']];
            });
            if (!self::validTarget($target[0], $target[1])) { throw new \RuntimeException('Invalid provider target.'); }
            if (function_exists('set_time_limit')) { @set_time_limit(self::LIFETIME + 10); }
            ignore_user_abort(true);
            [$socket, $code, $diagnostics] = self::connect($path, $ticket, $target);
            if (!$socket) {
                if (function_exists('logModuleCall')) {
                    try { \logModuleCall('OneCloud', 'console tcp connect', ['service_id' => (int) $params['serviceid']], ['code' => $code] + $diagnostics); } catch (\Throwable $ignored) {}
                }
                return ['status' => 'success', 'code' => $code, 'diagnostics' => $diagnostics];
            }
            $code = 'console_php_closed'; $diagnostics = [];
            stream_set_blocking($socket, false);
            self::update($path, $ticket, static function (&$state) { if ($state['state'] !== 'closed') { $state['state'] = 'open'; } });
            $deadline = microtime(true) + self::LIFETIME;
            $pending = ''; $received = '';
            while (microtime(true) < $deadline) {
                $next = self::update($path, $ticket, static function (&$state) use ($received) {
                    if ($state['state'] === 'closed' || time() - $state['heartbeat'] > self::BROWSER_TIMEOUT) { return null; }
                    $output = base64_decode($state['output'], true) . $received;
                    if (strlen($output) > self::MAX_QUEUE) { throw new \RuntimeException('Console receive buffer is full.'); }
                    $state['output'] = base64_encode($output);
                    $state['worker'] = time();
                    $send = base64_decode($state['input'], true); $state['input'] = '';
                    return ['input' => $send, 'capacity' => self::MAX_QUEUE - strlen($output)];
                });
                if ($next === null) { break; }
                $pending .= $next['input']; $received = '';
                if (strlen($pending) > self::MAX_QUEUE) { break; }
                // Stop reading a full queue; TCP flow control preserves large frames.
                $read = $next['capacity'] > 0 ? [$socket] : []; $write = $pending !== '' ? [$socket] : []; $except = [];
                if (!$read && !$write) { usleep(50000); continue; }
                if (@stream_select($read, $write, $except, 0, 50000) === false) { break; }
                if ($write) {
                    $written = @fwrite($socket, $pending);
                    if ($written === false) { break; }
                    $pending = substr($pending, $written);
                }
                if ($read) {
                    $received = @fread($socket, min(262144, $next['capacity']));
                    if ($received === false || ($received === '' && feof($socket))) { break; }
                }
            }
            if (microtime(true) >= $deadline) { $code = 'console_php_expired'; }
            return ['status' => 'success', 'code' => $code];
        } finally {
            if (is_resource($socket)) { fclose($socket); }
            try { self::update($path, $ticket, static function (&$state) use ($code, $diagnostics) {
                // A poll may already have identified a stopped worker; preserve that evidence.
                if ($state['state'] !== 'closed') { $state['code'] = $code; $state['diagnostics'] = $diagnostics; }
                $state['state'] = 'closed'; $state['input'] = '';
            }); } catch (\Throwable $ignored) {}
            if (is_resource($slot)) { flock($slot, LOCK_UN); fclose($slot); }
            flock($run, LOCK_UN); fclose($run); @unlink($path . '.run');
        }
    }

    private static function connectionFailureCode($errno)
    {
        foreach (['refused' => [61, 111, 10061], 'timeout' => [60, 110, 10060],
            'denied' => [1, 13, 10013], 'unreachable' => [51, 65, 101, 113, 10051, 10065]] as $reason => $codes) {
            if (in_array($errno, $codes, true)) { return 'console_tcp_' . $reason; }
        }
        return $errno === 0 ? 'console_tcp_init' : 'console_php_connect';
    }

    private static function connect($path, $ticket, array $target)
    {
        $started = microtime(true); $code = 'console_php_connect'; $errno = 0; $attempt = 0;
        // Retry only TCP establishment. No RFB authentication, keyboard or API request is replayed.
        while ($attempt < 3 && microtime(true) - $started < self::CONNECT_BUDGET) {
            self::update($path, $ticket, static function (&$state) {
                if ($state['state'] !== 'starting') { throw new \RuntimeException('Console attempt was cancelled.'); }
                $state['worker'] = time();
            });
            if ($attempt > 0) { usleep(250000 * $attempt); }
            $remaining = self::CONNECT_BUDGET - (microtime(true) - $started);
            if ($remaining <= 0) { break; }
            $attempt++; $errno = 0; $error = '';
            try { $socket = @stream_socket_client('tcp://' . $target[0] . ':' . $target[1], $errno, $error, min(6, $remaining), STREAM_CLIENT_CONNECT); }
            catch (\Throwable $ignored) { $socket = false; }
            if (is_resource($socket)) { return [$socket, '', []]; }
            $code = self::connectionFailureCode((int) $errno);
            if (in_array($code, ['console_tcp_denied', 'console_tcp_init'], true)) { break; }
        }
        return [false, $code, ['stage' => 'tcp_connect', 'errno' => max(0, min(65535, (int) $errno)),
            'attempts' => $attempt, 'elapsed_ms' => min(60000, (int) round((microtime(true) - $started) * 1000))]];
    }
}
