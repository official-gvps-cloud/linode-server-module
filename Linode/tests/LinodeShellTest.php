<?php

namespace Modules\Servers\Linode\Tests;

use App\Models\Client;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Servers\Linode\LinodeShell;

/**
 * Runs inside a PNLCS install:
 *
 *   cd modules/Servers/Linode
 *   ../../../vendor/bin/phpunit -c phpunit.xml --filter LinodeShellTest
 *
 * SSH is faked; no real socket, Linode API token or provider call is used.
 */
class LinodeShellTest extends BaseTestCase
{
    use RefreshDatabase;

    private Server $server;

    private Product $product;

    private Client $client;

    private Service $service;

    public function createApplication()
    {
        $app = require dirname(__DIR__, 4).'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function beforeRefreshingDatabase()
    {
        if (! app()->environment('testing') && config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Refusing to refresh a non-testing database. Run with APP_ENV=testing.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->server = Server::factory()->create([
            'type' => 'linode',
            'hostname' => 'api.linode.com',
            'ip_address' => '203.0.113.10',
            'access_hash' => 'test-token',
            'active' => true,
            'disabled' => false,
            'settings' => [
                'default_region' => 'us-east',
                'default_type' => 'g6-nanode-1',
                'default_image' => 'linode/ubuntu24.04',
                'brand_name' => 'Cloud VPS',
            ],
        ]);

        $this->product = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => [
                'package_name' => 'g6-standard-2',
                'linode_region' => 'us-east',
                'linode_image' => 'linode/ubuntu24.04',
            ],
        ]);

        $this->client = Client::factory()->create();

        $this->service = Service::factory()->create([
            'client_id' => $this->client->id,
            'product_id' => $this->product->id,
            'server_id' => $this->server->id,
            'domain' => 'web01.example.com',
            'status' => 'active',
            'username' => 'root',
            'password' => 'secret-pass',
            'module_data' => [
                'linode_id' => 123,
                'linode_status' => 'running',
                'linode_ipv4' => '172.104.10.42',
                'linode_label' => 'web01',
            ],
        ]);
    }

    // ─────────────────────────── SSH / shell unit ───────────────────────────

    public function test_exec_connects_logs_in_runs_and_parses_the_marker(): void
    {
        $ssh = new FakeSsh();
        $ssh->execOutput = "web01\n\n__VPSX_CWD__/var/www\n";

        $shell = new RecordingShell();
        $shell->ssh = $ssh;

        $this->confirmFirstUse($shell);
        $ssh->disconnectCalls = 0;
        $result = $shell->exec($this->service, 'whoami', '/root');

        $this->assertSame('172.104.10.42', $shell->capturedHost);
        $this->assertSame(10, $shell->capturedTimeout);

        $this->assertSame('root', $ssh->lastUser);
        $this->assertSame('secret-pass', $ssh->lastPassword);

        $this->assertStringContainsString("cd '/root'", $ssh->lastCommand);
        $this->assertStringContainsString('whoami', $ssh->lastCommand);
        $this->assertStringContainsString('__VPSX_CWD__', $ssh->lastCommand);

        $this->assertTrue($result['ok']);
        $this->assertSame('web01', $result['output']);
        $this->assertSame('/var/www', $result['cwd']);
        $this->assertStringContainsString('root@web01', $result['prompt']);
        $this->assertStringContainsString('/var/www', $result['prompt']);
        $this->assertSame(0, $result['exit_code']);
        $this->assertSame(1, $ssh->disconnectCalls);
    }

    public function test_first_use_requires_confirmation_and_does_not_pin_or_login(): void
    {
        $this->service->fresh()->update(['module_data' => $this->service->module_data + ['new_field' => 42]]);
        $shell = new RecordingShell();
        $shell->ssh = new FakeSsh();

        $result = $shell->exec($this->service, 'whoami');

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['confirmation_required']);
        $this->assertSame($this->fingerprintOf($shell->ssh->hostKey), $result['fingerprint']);
        $this->assertNull($shell->ssh->lastUser);
        $this->assertNull($shell->ssh->lastPassword);
        $this->assertNull($shell->ssh->lastCommand);

        $data = $this->service->fresh()->module_data;
        $this->assertSame(42, $data['new_field']);
        $this->assertArrayNotHasKey('linode_ssh_host_key', $data);
    }

    public function test_confirmed_first_use_pins_and_preserves_newer_module_data(): void
    {
        $this->service->fresh()->update(['module_data' => $this->service->module_data + ['new_field' => 42]]);
        $shell = new RecordingShell();
        $shell->ssh = new FakeSsh();
        $shell->ssh->loginResult = false;

        $this->assertFalse($shell->exec($this->service, '')['ok']);
        $result = $shell->exec($this->service, '', '/root', true);

        $this->assertStringContainsString('Sign-in failed', $result['message']);
        $data = $this->service->fresh()->module_data;
        $this->assertSame(42, $data['new_field']);
        $this->assertSame($shell->ssh->hostKey, $data['linode_ssh_host_key']);
        $this->assertFalse(Cache::has('linode_ssh_host_key_confirmation_'.$this->service->id));
    }

    public function test_confirmation_refuses_when_the_observed_key_changed_between_requests(): void
    {
        $shell = new RecordingShell();
        $shell->ssh = new FakeSsh();
        $this->assertFalse($shell->exec($this->service, '')['ok']);

        // The server presents a different key before the customer confirms.
        $shell->ssh = new FakeSsh();
        $shell->ssh->hostKey = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIEqhslnzco/TdZFFCOFbPbG7wkbpJM4a5hMD1TCmkJkQ';
        $result = $shell->exec($this->service, '', '/root', true);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('changed', $result['message']);
        $this->assertNull($shell->ssh->lastUser);
        $this->assertArrayNotHasKey('linode_ssh_host_key', $this->service->fresh()->module_data);
        // The failed confirmation cleared the cache: a second confirm without
        // a fresh offer refuses too.
        $this->assertFalse($shell->exec($this->service, '', '/root', true)['ok']);
    }

    public function test_confirmation_cache_is_used_once_and_the_pin_then_matches(): void
    {
        $shell = new RecordingShell();
        $this->confirmFirstUse($shell);
        $pin = $shell->ssh->hostKey;
        $this->assertFalse(Cache::has('linode_ssh_host_key_confirmation_'.$this->service->id));

        // A second plain connect needs no confirmation: the pin now matches.
        $shell->ssh = new FakeSsh();
        $this->assertTrue($shell->exec($this->service, '')['ok']);
        $this->assertSame($pin, $this->service->fresh()->module_data['linode_ssh_host_key']);
    }

    public function test_expected_fingerprint_setting_pins_automatically_without_confirmation(): void
    {
        $this->server->update(['settings' => [
            'ssh_expected_fingerprint' => $this->fingerprintOf((new FakeSsh())->hostKey),
        ]]);

        $shell = new RecordingShell();
        $this->assertTrue($shell->exec($this->service, '')['ok']);
        $this->assertSame('root', $shell->ssh->lastUser);
        $this->assertSame((new FakeSsh())->hostKey, $this->service->fresh()->module_data['linode_ssh_host_key']);
    }

    public function test_expected_fingerprint_setting_accepts_multiple_space_separated_values(): void
    {
        $fake = new FakeSsh();
        $this->server->update(['settings' => [
            'ssh_expected_fingerprint' => 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= '.$this->fingerprintOf($fake->hostKey),
        ]]);

        $shell = new RecordingShell();
        $this->assertTrue($shell->exec($this->service, '')['ok']);
        $this->assertSame($fake->hostKey, $this->service->fresh()->module_data['linode_ssh_host_key']);
    }

    public function test_expected_fingerprint_setting_refuses_other_keys_before_login(): void
    {
        $this->server->update(['settings' => [
            'ssh_expected_fingerprint' => 'SHA256:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
        ]]);

        $shell = new RecordingShell();
        $result = $shell->exec($this->service, '');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('fingerprint', strtolower($result['message']));
        $this->assertNull($shell->ssh->lastUser);
        $this->assertArrayNotHasKey('linode_ssh_host_key', $this->service->fresh()->module_data);
    }

    public function test_nonblank_invalid_expected_fingerprint_setting_fails_closed(): void
    {
        $this->server->update(['settings' => [
            'ssh_expected_fingerprint' => 'not-a-valid-fingerprint',
        ]]);

        $shell = new RecordingShell();
        $result = $shell->exec($this->service, '');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('fingerprint', strtolower($result['message']));
        $this->assertArrayNotHasKey('confirmation_required', $result);
        $this->assertNull($shell->ssh->lastUser);
        $this->assertArrayNotHasKey('linode_ssh_host_key', $this->service->fresh()->module_data);
    }

    public function test_matching_pin_allows_login_and_changed_key_blocks_login_even_with_stale_service(): void
    {
        $shell = new RecordingShell();
        $this->confirmFirstUse($shell);
        $pin = $shell->ssh->hostKey;

        $shell->ssh = new FakeSsh();
        $this->assertTrue($shell->exec($this->service, '')['ok']);
        $this->assertSame('root', $shell->ssh->lastUser);

        $shell->ssh = new FakeSsh();
        $shell->ssh->hostKey = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIEqhslnzco/TdZFFCOFbPbG7wkbpJM4a5hMD1TCmkJkQ';
        $result = $shell->exec($this->service, 'whoami');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('host key', $result['message']);
        $this->assertStringNotContainsString($shell->ssh->hostKey, $result['message']);
        $this->assertNull($shell->ssh->lastUser);
        $this->assertNull($shell->ssh->lastPassword);
        $this->assertNull($shell->ssh->lastCommand);
        $this->assertSame(1, $shell->ssh->disconnectCalls);
        $this->assertSame($pin, $this->service->fresh()->module_data['linode_ssh_host_key']);
    }

    public function test_rsa_signature_algorithm_variants_match_the_same_pin(): void
    {
        $public = \phpseclib3\Crypt\RSA::createKey(1024)->getPublicKey()->toString('OpenSSH', ['comment' => '']);
        $parts = preg_split('/\s+/', trim($public));
        $blob = (string) ($parts[1] ?? '');
        $this->assertNotSame('', $blob);

        $shell = new RecordingShell();
        $shell->ssh = new FakeSsh();
        $shell->ssh->hostKey = 'rsa-sha2-256 '.$blob;
        $this->assertFalse($shell->exec($this->service, '')['ok']);
        $this->assertTrue($shell->exec($this->service, '', '/root', true)['ok']);
        $this->assertSame('ssh-rsa '.$blob, $this->service->fresh()->module_data['linode_ssh_host_key']);

        // The same RSA key offered under either signature algorithm matches.
        foreach (['ssh-rsa', 'rsa-sha2-512'] as $algorithm) {
            $shell->ssh = new FakeSsh();
            $shell->ssh->hostKey = $algorithm.' '.$blob;
            $this->assertTrue($shell->exec($this->service, '')['ok'], $algorithm);
        }
    }

    public function test_a_pin_written_with_a_signature_algorithm_name_still_matches(): void
    {
        $public = \phpseclib3\Crypt\RSA::createKey(1024)->getPublicKey()->toString('OpenSSH', ['comment' => '']);
        $blob = (string) (preg_split('/\s+/', trim($public))[1] ?? '');

        $data = $this->service->module_data;
        $data['linode_ssh_host_key'] = 'rsa-sha2-512 '.$blob;
        $this->service->update(['module_data' => $data]);

        $shell = new RecordingShell();
        $shell->ssh = new FakeSsh();
        $shell->ssh->hostKey = 'ssh-rsa '.$blob;

        $this->assertTrue($shell->exec($this->service, '')['ok']);
        $this->assertSame('root', $shell->ssh->lastUser);
    }

    public function test_missing_or_malformed_key_never_pins_or_logs_in(): void
    {
        foreach ([false, '', 'invalid', 'ssh-ed25519 !!!', 'ssh-ed25519 YWJj'] as $key) {
            $shell = new RecordingShell();
            $shell->ssh = new FakeSsh();
            $shell->ssh->hostKey = $key;

            $this->assertFalse($shell->exec($this->service, 'whoami')['ok']);
            $this->assertNull($shell->ssh->lastUser);
            $this->assertSame(1, $shell->ssh->disconnectCalls);
            $this->assertArrayNotHasKey('linode_ssh_host_key', $this->service->fresh()->module_data);
        }
    }

    public function test_only_public_linode_ipv4_addresses_can_open_ssh(): void
    {
        $shell = new RecordingShell();
        foreach ([
            'localhost', '::1', '0.0.0.0', '0.1.2.3', '127.0.0.1', '10.0.0.1', '172.16.0.1',
            '192.168.1.1', '169.254.169.254', '100.64.0.1', '100.127.255.255', '192.88.99.1',
            '198.18.0.1', '203.0.113.42', '224.0.0.1', '239.255.255.255', '240.0.0.1', '255.255.255.255',
        ] as $address) {
            $this->service->module_data = array_merge($this->service->module_data, [
                'linode_ipv4' => $address,
                'pve_ipv4' => '172.104.10.42',
            ]);
            $this->assertFalse($shell->exec($this->service, '')['ok'], $address);
            $this->assertSame(0, $shell->openSshCalls, $address);
        }
    }

    public function test_primary_ip_fallback_requires_a_public_ipv4_address(): void
    {
        $data = $this->service->module_data;
        unset($data['linode_ipv4']);
        $shell = new RecordingShell();

        $data['pve_ipv4'] = '10.0.0.1';
        $this->service->update(['module_data' => $data]);
        $this->assertFalse($shell->exec($this->service, '')['ok']);
        $this->assertSame(0, $shell->openSshCalls);

        $data['pve_ipv4'] = '172.104.10.42';
        $this->service->update(['module_data' => $data]);
        $this->confirmFirstUse($shell);
        $this->assertTrue($shell->exec($this->service, '')['ok']);
        $this->assertSame('172.104.10.42', $shell->capturedHost);
        $this->assertSame('root', $shell->ssh->lastUser);
    }

    public function test_cwd_is_quoted_into_the_wrapper_and_persisted_from_the_marker(): void
    {
        $ssh = new FakeSsh();
        $ssh->execOutput = "index.html\n\n__VPSX_CWD__/var/www/html\n";

        $shell = new RecordingShell();
        $shell->ssh = $ssh;

        $this->confirmFirstUse($shell);
        $result = $shell->exec($this->service, 'ls', '/var/www/html');

        $this->assertStringContainsString("cd '/var/www/html'", $ssh->lastCommand);
        $this->assertTrue($result['ok']);
        $this->assertSame('index.html', $result['output']);
        $this->assertSame('/var/www/html', $result['cwd']);
        $this->assertStringContainsString('/var/www/html', $result['prompt']);
    }

    public function test_missing_marker_keeps_full_output_and_old_cwd(): void
    {
        $ssh = new FakeSsh();
        $ssh->execOutput = "plain output without marker\n";

        $shell = new RecordingShell();
        $shell->ssh = $ssh;

        $this->confirmFirstUse($shell);
        $result = $shell->exec($this->service, 'echo hi', '/etc');

        $this->assertTrue($result['ok']);
        $this->assertSame("plain output without marker\n", $result['output']);
        $this->assertSame('/etc', $result['cwd']);
        $this->assertStringContainsString('/etc', $result['prompt']);
    }

    public function test_exec_false_returns_a_failure_result(): void
    {
        $ssh = new FakeSsh();
        $ssh->execReturnsFalse = true;

        $shell = new RecordingShell();
        $shell->ssh = $ssh;

        $this->confirmFirstUse($shell);
        $result = $shell->exec($this->service, 'whoami');

        $this->assertFalse($result['ok']);
        $this->assertSame('', $result['output']);
        $this->assertNotEmpty($result['message']);
        $this->assertNull($result['exit_code']);
    }

    public function test_login_false_returns_failure_and_never_executes(): void
    {
        $data = $this->service->module_data;
        $data['linode_ssh_host_key'] = (new FakeSsh())->hostKey;
        $this->service->update(['module_data' => $data]);

        $ssh = new FakeSsh();
        $ssh->loginResult = false;

        $shell = new RecordingShell();
        $shell->ssh = $ssh;

        $result = $shell->exec($this->service, 'whoami');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Sign-in failed', $result['message']);
        $this->assertNull($ssh->lastCommand);
        $this->assertSame(1, $ssh->disconnectCalls);
    }

    public function test_openssh_throwing_returns_a_neutral_failure(): void
    {
        $shell = new ThrowingShell();

        $result = $shell->exec($this->service, 'whoami');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('timed out', strtolower($result['message']));
        $this->assertStringNotContainsString('secret-pass', $result['message']);
        $this->assertStringNotContainsString('172.104.10.42', $result['message']);
        $this->assertStringNotContainsString('after 10 seconds', $result['message']);
    }

    public function test_offline_service_fails_without_opening_ssh(): void
    {
        $this->service->module_data = array_merge($this->service->module_data, [
            'linode_status' => 'offline',
        ]);
        $this->service->save();

        $shell = new RecordingShell();
        $result = $shell->exec($this->service, 'whoami');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('offline', strtolower($result['message']));
        $this->assertSame(0, $shell->openSshCalls);
        $this->assertNull($shell->capturedHost);
    }

    public function test_busy_status_fails_without_opening_ssh(): void
    {
        $this->service->module_data = array_merge($this->service->module_data, [
            'linode_status' => 'provisioning',
        ]);
        $this->service->save();

        $shell = new RecordingShell();
        $result = $shell->exec($this->service, 'whoami');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('not ready', strtolower($result['message']));
        $this->assertSame(0, $shell->openSshCalls);
    }

    public function test_rescue_mode_explains_why_the_console_cannot_connect(): void
    {
        $this->service->module_data = array_merge($this->service->module_data, [
            'linode_status' => 'running',
            'linode_rescue_mode' => true,
        ]);
        $this->service->save();

        $shell = new RecordingShell();
        $result = $shell->exec($this->service, 'whoami');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('rescue mode', strtolower($result['message']));
        $this->assertStringContainsString('reboot', strtolower($result['message']));
        $this->assertSame(0, $shell->openSshCalls);
    }

    public function test_missing_password_fails_with_a_reset_message(): void
    {
        $this->service->password = null;
        $this->service->save();

        $shell = new RecordingShell();
        $result = $shell->exec($this->service, 'whoami');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('password', strtolower($result['message']));
        $this->assertStringContainsString('reset', strtolower($result['message']));
        $this->assertSame(0, $shell->openSshCalls);
    }

    public function test_empty_command_only_tests_login_and_does_not_exec(): void
    {
        $ssh = new FakeSsh();

        $shell = new RecordingShell();
        $shell->ssh = $ssh;

        $this->confirmFirstUse($shell);
        $result = $shell->exec($this->service, '   ', '/root');

        $this->assertTrue($result['ok']);
        $this->assertSame('Connected.', $result['message']);
        $this->assertSame('', $result['output']);
        $this->assertNull($ssh->lastCommand);
        $this->assertSame('root', $ssh->lastUser);
        $this->assertSame('secret-pass', $ssh->lastPassword);
        $this->assertSame(3, $ssh->disconnectCalls);
    }

    // ─────────────────────────── HTTP route / auth ───────────────────────────

    public function test_owner_can_post_a_command_and_gets_the_shell_json(): void
    {
        $this->actingAsOwner();

        $stub = new StubShell();
        $this->app->instance(LinodeShell::class, $stub);

        $response = $this->postJson(route('client.services.vps.shell', $this->service), [
            'command' => 'whoami',
            'cwd' => '/root',
        ]);

        $response->assertOk();
        $response->assertJsonStructure(['ok', 'message', 'output', 'cwd', 'prompt', 'exit_code']);

        $this->assertSame('whoami', $stub->lastCall['command']);
        $this->assertSame('/root', $stub->lastCall['cwd']);
        $this->assertSame($this->service->id, $stub->lastCall['service_id']);
        $this->assertFalse($stub->lastCall['confirm_host_key']);
    }

    public function test_owner_can_post_the_host_key_confirmation_flag(): void
    {
        $this->actingAsOwner();

        $stub = new StubShell();
        $this->app->instance(LinodeShell::class, $stub);

        $response = $this->postJson(route('client.services.vps.shell', $this->service), [
            'confirm_host_key' => true,
        ]);

        $response->assertOk();
        $this->assertTrue($stub->lastCall['confirm_host_key']);
    }

    public function test_guest_is_rejected_with_401(): void
    {
        $this->app->instance(LinodeShell::class, new StubShell());

        $response = $this->postJson(route('client.services.vps.shell', $this->service), [
            'command' => 'whoami',
        ]);

        $response->assertStatus(401);
    }

    public function test_other_clients_service_returns_403_and_does_not_run_shell(): void
    {
        $this->actingAsOwner();

        $otherClient = Client::factory()->create();
        $otherService = Service::factory()->create([
            'client_id' => $otherClient->id,
            'product_id' => $this->product->id,
            'server_id' => $this->server->id,
            'domain' => 'other.example.com',
            'status' => 'active',
            'username' => 'root',
            'password' => 'other-pass',
            'module_data' => [
                'linode_id' => 999,
                'linode_status' => 'running',
                'linode_ipv4' => '203.0.113.99',
                'linode_label' => 'other',
            ],
        ]);

        $stub = new StubShell();
        $this->app->instance(LinodeShell::class, $stub);

        $response = $this->postJson(route('client.services.vps.shell', $otherService), [
            'command' => 'whoami',
        ]);

        $response->assertStatus(403);
        $this->assertNull($stub->lastCall);
    }

    public function test_non_linode_product_or_server_is_forbidden_before_shell_execution(): void
    {
        $this->actingAsOwner();
        $stub = new StubShell();
        $this->app->instance(LinodeShell::class, $stub);
        $url = route('client.services.vps.shell', $this->service);

        $this->product->update(['server_type' => 'proxmox']);
        $this->postJson($url, ['command' => 'whoami'])->assertForbidden();
        $this->assertNull($stub->lastCall);

        $this->product->update(['server_type' => 'linode']);
        $this->server->update(['type' => 'proxmox']);
        $this->postJson($url, ['command' => 'whoami'])->assertForbidden();
        $this->assertNull($stub->lastCall);
    }

    public function test_non_active_service_returns_409_and_does_not_run_shell(): void
    {
        $this->actingAsOwner();

        $this->service->status = 'suspended';
        $this->service->save();

        $stub = new StubShell();
        $this->app->instance(LinodeShell::class, $stub);

        $response = $this->postJson(route('client.services.vps.shell', $this->service), [
            'command' => 'whoami',
        ]);

        $response->assertStatus(409);
        $response->assertJson(['ok' => false]);
        $this->assertNull($stub->lastCall);
    }

    public function test_shell_failure_result_is_returned_as_422(): void
    {
        $this->actingAsOwner();

        $stub = new StubShell();
        $stub->result = [
            'ok' => false,
            'message' => 'The server appears to be offline.',
            'output' => '',
            'cwd' => '/root',
            'prompt' => 'root@web01:~# ',
            'exit_code' => null,
        ];
        $this->app->instance(LinodeShell::class, $stub);

        $response = $this->postJson(route('client.services.vps.shell', $this->service), [
            'command' => 'reboot',
        ]);

        $response->assertStatus(422);
        $response->assertJson([
            'ok' => false,
            'message' => 'The server appears to be offline.',
        ]);
    }

    private function actingAsOwner(?Client $client = null): User
    {
        $client = $client ?? $this->client;

        $user = User::factory()->create();
        $user->clients()->attach($client->id, ['owner' => true]);

        $this->actingAs($user);

        return $user;
    }

    /** The SHA-256 fingerprint of a canonical public key, as the module prints it. */
    private function fingerprintOf(string $canonical): string
    {
        $parts = preg_split('/\s+/', trim($canonical));
        $blob = base64_decode((string) ($parts[1] ?? ''), true);

        return 'SHA256:'.base64_encode(hash('sha256', $blob, true));
    }

    /**
     * Drive a first-use connection through the explicit confirmation flow:
     * the first attempt must ask for confirmation, the confirmed retry pins
     * the key and connects.
     */
    private function confirmFirstUse(RecordingShell $shell): void
    {
        $first = $shell->exec($this->service, '');
        $this->assertFalse($first['ok']);
        $this->assertTrue($first['confirmation_required'] ?? false);
        $this->assertStringStartsWith('SHA256:', (string) ($first['fingerprint'] ?? ''));
        $this->assertTrue($shell->exec($this->service, '', '/root', true)['ok']);
    }
}

class FakeSsh
{
    public string|false $hostKey = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAICQxSgN9O+OCI4aWYgijx4KT4MGKDyY+WAa+/z/WGAAq';

    public function getServerPublicHostKey(): string|false
    {
        return $this->hostKey;
    }

    public bool $loginResult = true;

    public bool $execReturnsFalse = false;

    public ?string $execOutput = null;

    public ?int $exitCode = 0;

    public ?string $lastUser = null;

    public ?string $lastPassword = null;

    public ?string $lastCommand = null;

    public int $setTimeoutCalls = 0;

    public int $disconnectCalls = 0;

    public function login($user, $password)
    {
        $this->lastUser = $user;
        $this->lastPassword = $password;

        return $this->loginResult;
    }

    public function setTimeout($seconds): void
    {
        $this->setTimeoutCalls++;
    }

    public function exec($command)
    {
        $this->lastCommand = $command;

        if ($this->execReturnsFalse) {
            return false;
        }

        if ($this->execOutput !== null) {
            return $this->execOutput;
        }

        return "root\n\n__VPSX_CWD__/root\n";
    }

    public function getExitStatus()
    {
        return $this->exitCode;
    }

    public function disconnect(): void
    {
        $this->disconnectCalls++;
    }
}

class RecordingShell extends LinodeShell
{
    public ?FakeSsh $ssh = null;

    public ?string $capturedHost = null;

    public ?int $capturedTimeout = null;

    public int $openSshCalls = 0;

    protected function openSsh(string $host, int $timeout): object
    {
        $this->openSshCalls++;
        $this->capturedHost = $host;
        $this->capturedTimeout = $timeout;

        return $this->ssh ??= new FakeSsh();
    }
}

class ThrowingShell extends LinodeShell
{
    protected function openSsh(string $host, int $timeout): object
    {
        throw new \RuntimeException('Connection timed out after 10 seconds');
    }
}

class StubShell extends LinodeShell
{
    public ?array $lastCall = null;

    public array $result = [
        'ok' => true,
        'message' => '',
        'output' => 'web01',
        'cwd' => '/root',
        'prompt' => 'root@web01:~# ',
        'exit_code' => 0,
    ];

    public function exec(Service $service, string $command, string $cwd = '/root', bool $confirmHostKey = false): array
    {
        $this->lastCall = [
            'service_id' => $service->id,
            'command' => $command,
            'cwd' => $cwd,
            'confirm_host_key' => $confirmHostKey,
        ];

        return $this->result;
    }
}
