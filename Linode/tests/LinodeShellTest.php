<?php

namespace Modules\Servers\Linode\Tests;

use App\Models\Client;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Modules\Servers\Linode\LinodeShell;

/**
 * Runs inside a PNLCS install:
 *
 *   cd modules/Servers/Linode
 *   ../../../../vendor/bin/phpunit -c phpunit.xml --filter LinodeShellTest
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
                'linode_ipv4' => '203.0.113.42',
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

        $result = $shell->exec($this->service, 'whoami', '/root');

        $this->assertSame('203.0.113.42', $shell->capturedHost);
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

    public function test_cwd_is_quoted_into_the_wrapper_and_persisted_from_the_marker(): void
    {
        $ssh = new FakeSsh();
        $ssh->execOutput = "index.html\n\n__VPSX_CWD__/var/www/html\n";

        $shell = new RecordingShell();
        $shell->ssh = $ssh;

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

        $result = $shell->exec($this->service, 'whoami');

        $this->assertFalse($result['ok']);
        $this->assertSame('', $result['output']);
        $this->assertNotEmpty($result['message']);
        $this->assertNull($result['exit_code']);
    }

    public function test_login_false_returns_failure_and_never_executes(): void
    {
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
        $this->assertStringNotContainsString('203.0.113.42', $result['message']);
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

        $result = $shell->exec($this->service, '   ', '/root');

        $this->assertTrue($result['ok']);
        $this->assertSame('Connected.', $result['message']);
        $this->assertSame('', $result['output']);
        $this->assertNull($ssh->lastCommand);
        $this->assertSame('root', $ssh->lastUser);
        $this->assertSame('secret-pass', $ssh->lastPassword);
        $this->assertSame(1, $ssh->disconnectCalls);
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
}

class FakeSsh
{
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

    public function exec(Service $service, string $command, string $cwd = '/root'): array
    {
        $this->lastCall = [
            'service_id' => $service->id,
            'command' => $command,
            'cwd' => $cwd,
        ];

        return $this->result;
    }
}
