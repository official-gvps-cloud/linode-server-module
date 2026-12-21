<?php

namespace Modules\Servers\Linode;

use App\Models\Service;
use Illuminate\Support\Facades\Cache;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SSH2;

/**
 * Browser-based shell for a customer's own VPS.
 *
 * The Linode API has no console endpoint, so commands run over SSH using the
 * root password the module stored when the instance was deployed. Every result
 * uses the same six-key shape so the controller and the panel can render it
 * without branching on the failure point.
 */
class LinodeShell
{
    private const OFFLINE_STATUSES = ['offline', 'stopped', 'shutting_down', 'billing_suspension'];

    private const CONNECT_TIMEOUT = 10;

    private const EXEC_TIMEOUT = 20;

    private const MAX_COMMAND_LENGTH = 4000;

    private const MAX_CWD_LENGTH = 200;

    /**
     * Run one command, or only test the login when the command is empty.
     *
     * $confirmHostKey re-enters the first-use host-key check after the
     * customer confirmed the fingerprint shown by the previous attempt; the
     * controller passes it from the shell route's confirm button.
     *
     * @return array{ok: bool, message: string, output: string, cwd: string, prompt: string, exit_code: int|null, confirmation_required?: bool, fingerprint?: string}
     */
    public function exec(Service $service, string $command, string $cwd = '/root', bool $confirmHostKey = false): array
    {
        $data = is_array($service->module_data) ? $service->module_data : [];
        $power = strtolower(trim((string) ($data['linode_status'] ?? '')));

        $label = $this->resolveLabel($service, $data);
        $user = $this->resolveUser($service);
        $cwd = $this->normalizeCwd($cwd);
        $prompt = $this->buildPrompt($user, $label, $cwd);

        if (strtolower((string) $service->status) !== 'active') {
            return $this->payload(false, 'Management actions are available while the service is active.', '', $cwd, $prompt, null);
        }

        if (in_array($power, self::OFFLINE_STATUSES, true)) {
            return $this->payload(false, 'The server appears to be offline. Start it from the server controls and wait for it to finish booting before opening the console.', '', $cwd, $prompt, null);
        }

        if (! empty($data['linode_rescue_mode']) && $power === 'running') {
            return $this->payload(false, 'The server is in rescue mode. The web console connects over SSH to your installed system and is unavailable while the rescue environment is running. From your computer, connect with an SSH client such as Termius or PuTTY as root using your root password, or choose Reboot to normal system in the panel first.', '', $cwd, $prompt, null);
        }

        if ($power !== 'running') {
            return $this->payload(false, 'The server is not ready for a console connection yet. Wait a moment for it to finish its current task, then refresh and try again.', '', $cwd, $prompt, null);
        }

        $host = $this->resolveHost($service, $data);
        if ($host === null) {
            return $this->payload(false, 'A public IPv4 address is required for the console.', '', $cwd, $prompt, null);
        }

        try {
            $password = $service->password;
        } catch (\Throwable $e) {
            $password = null;
        }

        if (! is_string($password) || $password === '') {
            return $this->payload(false, 'The root password is not available. Reset the root password from the server settings, then try again.', '', $cwd, $prompt, null);
        }

        if (str_contains($command, "\0")) {
            return $this->payload(false, 'The command contains an invalid character.', '', $cwd, $prompt, null);
        }

        $command = trim($command);

        if (mb_strlen($command) > self::MAX_COMMAND_LENGTH) {
            return $this->payload(false, 'The command is too long. Please keep it under '.self::MAX_COMMAND_LENGTH.' characters.', '', $cwd, $prompt, null);
        }

        $ssh = null;

        try {
            $ssh = $this->openSsh($host, self::CONNECT_TIMEOUT);

            $key = method_exists($ssh, 'getServerPublicHostKey') ? $ssh->getServerPublicHostKey() : false;
            $verified = is_string($key) ? $this->verifyHostKey($service, $host, $key, $confirmHostKey) : false;
            if ($verified !== true) {
                $result = $this->payload(false, is_string($verified)
                    ? $verified
                    : 'The SSH host key could not be verified. Contact support before reconnecting.', '', $cwd, $prompt, null);
                if (is_array($verified) && ! empty($verified['confirmation_required'])) {
                    $result['confirmation_required'] = true;
                    $result['fingerprint'] = (string) ($verified['fingerprint'] ?? '');
                }

                return $result;
            }

            if ($ssh->login($user, $password) === false) {
                return $this->payload(false, 'Sign-in failed. If the root password was changed outside this page, reset it in the server settings and try again.', '', $cwd, $prompt, null);
            }

            if ($command === '') {
                return $this->payload(true, 'Connected.', '', $cwd, $prompt, null);
            }

            if (method_exists($ssh, 'setTimeout')) {
                $ssh->setTimeout(self::EXEC_TIMEOUT);
            }

            $raw = $ssh->exec($this->buildWrapper($cwd, $command));

            if ($raw === false) {
                return $this->payload(false, 'The console command did not complete. The connection may have timed out; please try again.', '', $cwd, $prompt, null);
            }

            $exitCode = null;
            if (method_exists($ssh, 'getExitStatus')) {
                $code = $ssh->getExitStatus();
                if (is_int($code)) {
                    $exitCode = $code;
                }
            }

            [$output, $newCwd] = $this->parseOutput((string) $raw, $cwd);
            $newPrompt = $this->buildPrompt($user, $label, $newCwd);

            return $this->payload(true, '', $output, $newCwd, $newPrompt, $exitCode);
        } catch (\Throwable $e) {
            return $this->payload(false, $this->connectionMessage($e), '', $cwd, $prompt, null);
        } finally {
            if ($ssh !== null && method_exists($ssh, 'disconnect')) {
                try {
                    $ssh->disconnect();
                } catch (\Throwable $e) {
                    // A disconnect failure must not mask the command result.
                }
            }
        }
    }

    /**
     * Open the transport. Isolated so tests can substitute an in-memory SSH
     * double without opening a real socket.
     */
    protected function openSsh(string $host, int $timeout): object
    {
        return new SSH2($host, 22, $timeout);
    }

    /**
     * @return array{ok: bool, message: string, output: string, cwd: string, prompt: string, exit_code: int|null}
     */
    private function payload(bool $ok, string $message, string $output, string $cwd, string $prompt, ?int $exitCode): array
    {
        return [
            'ok' => $ok,
            'message' => $message,
            'output' => $output,
            'cwd' => $cwd,
            'prompt' => $prompt,
            'exit_code' => $exitCode,
        ];
    }

    private function resolveLabel(Service $service, array $data): string
    {
        $label = trim((string) ($data['linode_label'] ?? ''));

        if ($label === '') {
            $label = trim((string) ($service->domain ?? ''));
        }

        return $label !== '' ? $label : 'server';
    }

    private function resolveUser(Service $service): string
    {
        $user = trim((string) ($service->username ?? ''));

        return $user !== '' ? $user : 'root';
    }

    private function resolveHost(Service $service, array $data): ?string
    {
        $host = trim((string) ($data['linode_ipv4'] ?? ''));
        if ($host === '') {
            $host = trim((string) $service->primaryIp());
        }

        // PHP's global-range filter still accepts multicast and deprecated 6to4 relay addresses.
        if (! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)
            || (int) $host >= 224 || str_starts_with($host, '192.88.99.')) {
            return null;
        }

        return $host;
    }

    /**
     * Decide whether the server's public key may be used.
     *
     * True means verified; a string is a refusal message; an array with
     * confirmation_required asks the caller to surface the fingerprint and
     * re-enter with $confirm = true. First use is never trusted silently: the
     * observed canonical key is cached per service for ten minutes and pinned
     * only when the customer confirms and the freshly observed key still
     * equals the cached one (fail closed otherwise). An operator-configured
     * expected fingerprint skips the confirmation and pins immediately on a
     * match.
     *
     * @return true|string|array{confirmation_required: true, fingerprint: string}
     */
    private function verifyHostKey(Service $service, string $host, string $key, bool $confirm): true|string|array
    {
        $canonical = $this->canonicalHostKey($key);
        if ($canonical === null) {
            return 'The SSH host key could not be read in a known format. Contact support before reconnecting.';
        }

        $fingerprint = $this->hostKeyFingerprint($canonical);
        if ($fingerprint === null) {
            return 'The SSH host key could not be fingerprinted. Contact support before reconnecting.';
        }

        $expected = $this->expectedFingerprints($service);
        if ($expected === null) {
            return 'The configured SSH host-key fingerprints are invalid. Contact support before reconnecting.';
        }
        if ($expected !== [] && ! in_array($fingerprint, $expected, true)) {
            return 'The SSH host key does not match any fingerprint configured for this server. Contact support before reconnecting.';
        }

        // Serialize first use and merge with the latest data. Never hold the
        // lock across SSH I/O.
        $decision = $service->getConnection()->transaction(function () use ($service, $host, $canonical, $expected): string {
            $current = $service->newQuery()->lockForUpdate()->findOrFail($service->getKey());
            $data = $current->module_data;
            if (! is_array($data) || $this->resolveHost($current, $data) !== $host
                || ($data['linode_id'] ?? null) !== ($service->module_data['linode_id'] ?? null)
                || $current->client_id !== $service->client_id || $current->server_id !== $service->server_id
                || $current->product_id !== $service->product_id || strtolower((string) $current->status) !== 'active') {
                return 'refused';
            }

            if (array_key_exists('linode_ssh_host_key', $data)) {
                // Compare the canonical key, not the negotiated signature
                // name: the same RSA key is offered as ssh-rsa or
                // rsa-sha2-256/512 depending on the handshake, and a pin must
                // survive that. A pin written by an older copy is
                // canonicalized here too.
                $pinned = $this->canonicalHostKey((string) $data['linode_ssh_host_key']);

                return $pinned !== null && hash_equals($pinned, $canonical) ? 'ok' : 'mismatch';
            }

            if ($expected !== []) {
                // An operator set the fingerprint this key matches: trust and
                // pin it without asking the customer.
                $data['linode_ssh_host_key'] = $canonical;
                $current->module_data = $data;

                return $current->save() ? 'ok' : 'failed';
            }

            return 'first-use';
        });

        if ($decision === 'ok') {
            return true;
        }
        if ($decision === 'mismatch') {
            return 'The SSH host key does not match the one saved for this server. The server may have been reinstalled or replaced; contact support if you did not expect this.';
        }
        if ($decision === 'failed') {
            return 'The SSH host key could not be saved. Contact support before reconnecting.';
        }
        if ($decision === 'refused') {
            return 'The service changed while the console was connecting. Refresh the page and try again.';
        }

        // First use with no pin and no expected fingerprint: the customer must
        // confirm the fingerprint before anything is trusted.
        $cacheKey = 'linode_ssh_host_key_confirmation_'.$service->getKey();

        if (! $confirm) {
            Cache::put($cacheKey, $canonical, now()->addMinutes(10));

            return ['confirmation_required' => true, 'fingerprint' => $fingerprint];
        }

        $cached = Cache::pull($cacheKey);
        $cachedCanonical = is_string($cached) ? $this->canonicalHostKey($cached) : null;
        if ($cachedCanonical === null || ! hash_equals($cachedCanonical, $canonical)) {
            // Fail closed: the key changed between the offer and the confirm.
            return 'The SSH host key changed between when it was shown and your confirmation. Reload the console and confirm the new fingerprint.';
        }

        $saved = $service->getConnection()->transaction(function () use ($service, $host, $canonical): bool {
            $current = $service->newQuery()->lockForUpdate()->findOrFail($service->getKey());
            $data = $current->module_data;
            if (! is_array($data) || $this->resolveHost($current, $data) !== $host
                || ($data['linode_id'] ?? null) !== ($service->module_data['linode_id'] ?? null)
                || $current->client_id !== $service->client_id || $current->server_id !== $service->server_id
                || $current->product_id !== $service->product_id || strtolower((string) $current->status) !== 'active') {
                return false;
            }

            $data['linode_ssh_host_key'] = $canonical;
            $current->module_data = $data;

            return $current->save();
        });

        return $saved ? true : 'The SSH host key could not be saved. Contact support before reconnecting.';
    }

    /**
     * The SHA-256 fingerprint of a canonical public key, in the SSH form
     * (SHA256:<base64>) that ssh-keygen prints and the expected-fingerprint
     * setting accepts. The hash covers the decoded wire-format key blob.
     */
    private function hostKeyFingerprint(string $canonical): ?string
    {
        if (! preg_match('/\A[\w-]+ ([A-Za-z0-9+\/]+=*)\z/', trim($canonical), $parts)) {
            return null;
        }

        $blob = base64_decode($parts[1], true);
        if ($blob === false) {
            return null;
        }

        return 'SHA256:'.base64_encode(hash('sha256', $blob, true));
    }

    /**
     * The SHA-256 fingerprints configured on the server record, normalized to
     * the SHA256:<base64> form. A bare base64 token is accepted too, so the
     * setting is not fussy about the prefix.
     *
     * @return list<string>|null Null means a nonblank setting contained no valid fingerprints.
     */
    private function expectedFingerprints(Service $service): ?array
    {
        $server = $service->server;
        $raw = trim((string) ($server?->setting('ssh_expected_fingerprint', '')));
        if ($raw === '') {
            return [];
        }

        $fingerprints = [];
        foreach (preg_split('/\s+/', $raw) as $token) {
            $token = trim($token);
            if ($token === '') {
                continue;
            }
            if (str_starts_with(strtolower($token), 'sha256:')) {
                $token = substr($token, 7);
            }
            $decoded = base64_decode($token, true);
            if ($decoded !== false && strlen($decoded) === 32) {
                $fingerprints[] = 'SHA256:'.base64_encode($decoded);
            }
        }

        return $fingerprints !== [] ? $fingerprints : null;
    }

    /**
     * The key in one stable form: algorithm and blob, with the RSA signature
     * variants phpseclib may report folded back to the ssh-rsa key type.
     * Null when the value is not a well-formed, self-consistent public key.
     */
    private function canonicalHostKey(string $key): ?string
    {
        if (! preg_match('/\A([\w-]+) ([A-Za-z0-9+\/]+=*)\z/', trim($key), $parts)) {
            return null;
        }

        // RSA SHA-2 is a signature algorithm; the key blob stays ssh-rsa.
        $algorithm = in_array($parts[1], ['rsa-sha2-256', 'rsa-sha2-512'], true) ? 'ssh-rsa' : $parts[1];
        $publicKey = $algorithm.' '.$parts[2];
        try {
            $parsed = PublicKeyLoader::loadPublicKey($publicKey);
            if (rtrim($parsed->toString('OpenSSH', ['comment' => ''])) !== $publicKey) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        return $publicKey;
    }

    private function normalizeCwd(string $cwd): string
    {
        $cwd = trim($cwd);

        if ($cwd === '') {
            return '/root';
        }

        $invalid = ! str_starts_with($cwd, '/')
            || str_contains($cwd, "\0")
            || str_contains($cwd, "\n")
            || str_contains($cwd, "\r")
            || mb_strlen($cwd) > self::MAX_CWD_LENGTH;

        return $invalid ? '/root' : $cwd;
    }

    private function buildPrompt(string $user, string $label, string $cwd): string
    {
        $display = $cwd;

        if ($cwd === '/root') {
            $display = '~';
        } elseif (str_starts_with($cwd, '/root/')) {
            $display = '~'.substr($cwd, 5);
        }

        $sign = $user === 'root' ? '#' : '$';

        return $user.'@'.$label.':'.$display.$sign.' ';
    }

    /**
     * Quote a path for the remote POSIX shell. The Windows build of PHP's
     * escapeshellarg() emits double quotes, but the console runs against Linux,
     * where single quotes are the safe, literal form.
     */
    private function shellQuote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    private function buildWrapper(string $cwd, string $command): string
    {
        $quotedCwd = $this->shellQuote($cwd);

        return 'cd '.$quotedCwd.' 2>/dev/null || cd /root; exec 2>&1; '
            .$command
            .'; __vpsx_rc=$?; printf "\n__VPSX_CWD__%s\n" "$PWD"; exit $__vpsx_rc';
    }

    /**
     * Split the trailing cwd marker from the command output.
     *
     * The wrapper appends: newline, __VPSX_CWD__, the working directory, newline.
     * When the marker is absent (an older shell or a truncated stream) the full
     * output and the previous directory are kept.
     *
     * @return array{0: string, 1: string} [output, cwd]
     */
    private function parseOutput(string $raw, string $oldCwd): array
    {
        $marker = "\n__VPSX_CWD__";
        $pos = strrpos($raw, $marker);

        if ($pos === false) {
            return [$raw, $oldCwd];
        }

        $output = substr($raw, 0, $pos);

        if (str_ends_with($output, "\n")) {
            $output = substr($output, 0, -1);
        }

        $after = (string) substr($raw, $pos + strlen($marker));
        $after = rtrim($after, "\r\n");

        if ($after === ''
            || str_contains($after, "\n")
            || str_contains($after, "\r")
            || ! str_starts_with($after, '/')) {
            return [$output, $oldCwd];
        }

        return [$output, $after];
    }

    private function connectionMessage(\Throwable $e): string
    {
        $detail = strtolower($e->getMessage());

        if (str_contains($detail, 'timed out') || str_contains($detail, 'timeout')) {
            return 'The connection timed out. The server may still be starting up or is unreachable; wait a moment and try again.';
        }

        return 'Could not connect to the server over SSH. Make sure the server is running and reachable, then try again.';
    }
}
