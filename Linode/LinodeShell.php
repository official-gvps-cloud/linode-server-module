<?php

namespace Modules\Servers\Linode;

use App\Models\Service;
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
     * @return array{ok: bool, message: string, output: string, cwd: string, prompt: string, exit_code: int|null}
     */
    public function exec(Service $service, string $command, string $cwd = '/root'): array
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
            return $this->payload(false, 'No IPv4 address is recorded for this server yet. Once it has been deployed and has an address, try again.', '', $cwd, $prompt, null);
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

            if (method_exists($ssh, 'setTimeout')) {
                $ssh->setTimeout(self::EXEC_TIMEOUT);
            }

            if ($ssh->login($user, $password) === false) {
                return $this->payload(false, 'Sign-in failed. If the root password was changed outside this page, reset it in the server settings and try again.', '', $cwd, $prompt, null);
            }

            if ($command === '') {
                return $this->payload(true, 'Connected.', '', $cwd, $prompt, null);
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
            $fallback = $service->primaryIp();
            $host = $fallback !== null ? trim($fallback) : '';
        }

        if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $host;
        }

        return null;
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
