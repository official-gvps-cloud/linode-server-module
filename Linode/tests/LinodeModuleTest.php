<?php

namespace Modules\Servers\Linode\Tests;

use App\Models\BillableItem;
use App\Models\Client;
use App\Models\ConfigOption;
use App\Models\ConfigOptionGroup;
use App\Models\ConfigOptionSub;
use App\Models\Currency;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\ModuleLog;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceConfigOption;
use App\Models\ServiceUsageMetric;
use App\Models\Upgrade;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Modules\Servers\Linode\LinodeModule;

/**
 * Runs inside a PNLCS install:
 *
 *   cd modules/Servers/Linode
 *   ../../../vendor/bin/phpunit -c phpunit.xml
 *
 * Every HTTP call is faked; no Linode API token is needed.
 */
class LinodeModuleTest extends BaseTestCase
{
    use RefreshDatabase;

    private LinodeModule $module;

    private Server $server;

    private Service $service;

    public function createApplication()
    {
        $app = require dirname(__DIR__, 4).'/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    /**
     * Never refresh a real database: the suite is meant for a disposable
     * testing database only.
     */
    protected function beforeRefreshingDatabase()
    {
        if (! app()->environment('testing') && config('database.default') !== 'sqlite') {
            $this->markTestSkipped('Refusing to refresh a non-testing database. Run with APP_ENV=testing.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The service card reads the Linode catalog while it renders. With
        // stray requests prevented, a test that does not fake the catalog gets
        // an empty one (the client turns the refusal into a failed result)
        // instead of a real API call; tests that need a catalog fake one.
        Http::preventStrayRequests();

        $this->module = new LinodeModule();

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

        $product = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => [
                'package_name' => 'g6-standard-2',
                'linode_region' => 'us-east',
                'linode_image' => 'linode/ubuntu24.04',
            ],
        ]);

        $this->service = Service::factory()->create([
            'client_id' => Client::factory()->create()->id,
            'product_id' => $product->id,
            'server_id' => $this->server->id,
            'domain' => 'web01.example.com',
            'status' => 'pending',
        ]);
    }

    // ─────────────────────────── platform contracts ───────────────────────────

    public function test_the_module_loads_against_the_platform_contracts(): void
    {
        // ServerModuleInterface still requires getConfigFields(): a module
        // that leaves it out cannot be loaded at all.
        $this->assertInstanceOf(\App\Contracts\ServerModuleInterface::class, $this->module);
        $this->assertSame([], $this->module->getConfigFields());
    }

    public function test_the_manifest_declares_the_server_form_and_usage(): void
    {
        $manifest = $this->module->manifest();

        // PNLCS defaults the port to 8443; the Linode API is on 443, so the
        // module must declare its own port rather than leave it unset.
        $this->assertSame(443, $manifest->serverForm?->port);
        $this->assertFalse((bool) $manifest->serverForm?->username);
        $this->assertSame('Linode API Token', $manifest->serverForm?->hashLabel);
        $this->assertSame($this->module, $manifest->usage);
    }

    public function test_usage_metrics_feed_the_legacy_billing_columns(): void
    {
        $metrics = collect($this->module->metrics());

        $this->assertSame(['cpu', 'disk_io', 'bandwidth', 'network_in', 'network_out', 'swap'], $metrics->pluck('key')->all());
        $this->assertSame('count', $metrics->firstWhere('key', 'disk_io')['unit']);
        // The strip renders a bare number, so the unit is part of the label.
        $this->assertSame('Disk I/O (blocks/min)', $metrics->firstWhere('key', 'disk_io')['label']);
        $this->assertSame('count', $metrics->firstWhere('key', 'swap')['unit']);
        $this->assertSame('Swap I/O (blocks/min)', $metrics->firstWhere('key', 'swap')['label']);
        $this->assertSame('bw_usage', $metrics->firstWhere('key', 'bandwidth')['legacy_used']);
        $this->assertSame('bw_limit', $metrics->firstWhere('key', 'bandwidth')['legacy_limit']);
    }

    public function test_the_token_is_declared_as_a_required_credential(): void
    {
        $credential = \App\Support\Module\ModuleCredential::normalize($this->module->credentialRequirement());

        $this->assertSame('token', $credential['kind']);
        $this->assertTrue($credential['required']);
        $this->assertSame(['access_hash'], \App\Support\Module\ModuleCredential::columns($credential));
    }

    public function test_server_defaults_carry_a_valid_image_id(): void
    {
        $schema = collect($this->module->configSchema('server'));

        $image = $schema->firstWhere('name', 'default_image');
        $this->assertSame('linode/ubuntu24.04', $image['default']);

        // Product scope declares nothing: the product card owns those inputs.
        $this->assertSame([], $this->module->configSchema('product'));
    }

    public function test_an_invalid_image_id_is_refused_by_shape(): void
    {
        $errors = $this->module->validateConfig('server', ['default_image' => 'ubuntu2404']);

        $this->assertArrayHasKey('default_image', $errors);
        $this->assertSame([], $this->module->validateConfig('server', ['default_image' => 'linode/ubuntu24.04']));
    }

    // ─────────────────────────── provisioning ───────────────────────────

    public function test_create_provisions_an_instance_and_records_it(): void
    {
        Http::fake([
            'api.linode.com/v4/linode/instances' => Http::response([
                'id' => 123,
                'label' => 'web01-example-com',
                'region' => 'us-east',
                'type' => 'g6-standard-2',
                'image' => 'linode/ubuntu24.04',
                'status' => 'provisioning',
                'ipv4' => ['203.0.113.42', '192.168.130.10'],
                'ipv6' => '2600:3c01::/128',
                'specs' => ['disk' => 81920, 'memory' => 4096, 'vcpus' => 2, 'transfer' => 4000],
            ], 200),
        ]);

        $result = $this->module->create($this->service);

        $this->assertTrue($result['success'], $result['message']);

        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->method() === 'POST'
                && str_ends_with($request->url(), '/linode/instances')
                && $request->hasHeader('Authorization', 'Bearer test-token')
                && ($body['region'] ?? '') === 'us-east'
                // The Package field decides the plan.
                && ($body['type'] ?? '') === 'g6-standard-2'
                && ($body['image'] ?? '') === 'linode/ubuntu24.04'
                && ! empty($body['root_pass'])
                && ($body['tags'] ?? []) === ['cloud-vps-'.$this->service->id];
        });

        $this->service->refresh();
        $this->assertSame('active', $this->service->status);
        $this->assertSame('root', $this->service->username);
        $this->assertNotEmpty($this->service->password);
        $this->assertSame(81920, $this->service->disk_limit);

        $data = $this->service->module_data;
        $this->assertSame(123, $data['linode_id']);
        // primaryIp() on the staff and client lists reads this core key.
        $this->assertSame('203.0.113.42', $data['vultr_main_ip']);
        $this->assertSame('203.0.113.42', $this->service->primaryIp());
        // The private address is kept for display, never as the primary.
        $this->assertSame('192.168.130.10', $data['linode_private_ipv4']);

        $this->assertTrue($this->module->isProvisioned($this->service));
        $this->assertSame(1, ModuleLog::where('module', 'linode')->where('action', 'create')->count());
    }

    public function test_create_falls_back_to_the_server_defaults(): void
    {
        $this->service->product->update(['config_options' => []]);

        Http::fake([
            'api.linode.com/v4/linode/instances' => Http::response([
                'id' => 9, 'status' => 'provisioning', 'ipv4' => ['203.0.113.50'],
                'specs' => ['disk' => 25600],
            ], 200),
        ]);

        $result = $this->module->create($this->service);

        $this->assertTrue($result['success'], $result['message']);

        Http::assertSent(function ($request) {
            $body = $request->data();

            return ($body['type'] ?? '') === 'g6-nanode-1'
                && ($body['image'] ?? '') === 'linode/ubuntu24.04'
                && ($body['region'] ?? '') === 'us-east';
        });
    }

    public function test_a_label_that_cannot_start_with_a_digit_is_prefixed(): void
    {
        $this->service->update(['domain' => '123web.example.com']);

        Http::fake([
            'api.linode.com/v4/linode/instances' => Http::response([
                'id' => 7, 'status' => 'provisioning', 'ipv4' => ['203.0.113.51'],
            ], 200),
        ]);

        $result = $this->module->create($this->service);

        $this->assertTrue($result['success'], $result['message']);

        Http::assertSent(function ($request) {
            $label = (string) $request->data()['label'];

            // Linode requires labels to begin with a letter.
            return preg_match('/^[A-Za-z]/', $label) === 1
                && strlen($label) >= 3
                && strlen($label) <= 64;
        });
    }

    public function test_an_order_without_a_hostname_gets_a_neutral_label(): void
    {
        // The order form asks for no hostname.
        $this->service->update(['domain' => '']);

        $label = 'cloud-vps-'.$this->service->id;

        Http::fake([
            'api.linode.com/v4/linode/instances' => Http::response([
                'id' => 321, 'label' => $label, 'status' => 'provisioning', 'ipv4' => ['203.0.113.60'],
            ], 200),
        ]);

        $result = $this->module->create($this->service);

        $this->assertTrue($result['success'], $result['message']);

        // Never the provider's own "linode<id>" name: the customer sees this.
        Http::assertSent(function ($request) {
            $sent = (string) ($request->data()['label'] ?? '');

            return $sent !== '' && preg_match('/^linode\d+$/i', $sent) !== 1;
        });

        $this->service->refresh();

        // The service takes the instance name, so the lists and the service
        // page have one to show.
        $this->assertSame($label, $this->service->domain);
        $this->assertSame($label, $this->service->module_data['linode_label']);
    }

    public function test_a_given_hostname_names_the_instance_and_is_kept(): void
    {
        Http::fake([
            'api.linode.com/v4/linode/instances' => Http::response([
                'id' => 322, 'label' => 'web01.example.com', 'status' => 'provisioning', 'ipv4' => ['203.0.113.61'],
            ], 200),
        ]);

        $this->assertTrue($this->module->create($this->service)['success']);

        Http::assertSent(function ($request) {
            return ($request->data()['label'] ?? '') === 'web01.example.com';
        });
        $this->assertSame('web01.example.com', $this->service->refresh()->domain);
    }

    public function test_a_failure_carries_what_the_retry_queue_reads(): void
    {
        // No instance is recorded yet, so there is nothing to change.
        $result = $this->module->changePassword($this->service, 'a-secure-password');

        $this->assertFalse($result['success']);
        $this->assertFalse($result['retryable']);
        $this->assertSame('NO_INSTANCE', $result['error_code']);
        $this->assertSame([], $result['data']);
        $this->assertStringContainsString('no instance', $result['message']);
    }

    public function test_create_is_never_run_twice(): void
    {
        $this->withInstance();

        $result = $this->module->create($this->service);

        $this->assertTrue($result['success']);
        $this->assertSame(123, $result['data']['linode_id']);
        Http::assertNothingSent();
    }

    public function test_an_ambiguous_create_is_reconciled_by_tag_without_a_second_post(): void
    {
        $posts = 0;
        $visible = false;
        Http::fake(function ($request) use (&$posts, &$visible) {
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/linode/instances')) {
                $posts++;

                return Http::response([], 500);
            }

            return Http::response([
                'data' => $visible ? [[
                    'id' => 987,
                    'label' => 'web01.example.com',
                    'tags' => ['cloud-vps-'.$this->service->id],
                    'status' => 'provisioning',
                    'region' => 'us-east',
                    'type' => 'g6-standard-2',
                    'image' => 'linode/ubuntu24.04',
                    'specs' => ['disk' => 81920],
                ]] : [],
                'page' => 1, 'pages' => 1, 'results' => $visible ? 1 : 0,
            ], 200);
        });

        $first = $this->module->create($this->service);
        $this->assertFalse($first['success']);
        $this->assertTrue($first['retryable']);
        $this->assertTrue((bool) $this->service->refresh()->module_data['linode_create_pending']);

        $second = $this->module->create($this->service);
        $this->assertFalse($second['success']);
        $this->assertTrue($second['retryable']);
        $this->assertSame(1, $posts);

        $visible = true;
        $third = $this->module->create($this->service);
        $this->assertTrue($third['success'], $third['message']);
        $this->assertSame(987, $this->service->refresh()->module_data['linode_id']);
        $this->assertFalse((bool) $this->service->module_data['linode_create_pending']);
        $this->assertSame(1, $posts);
    }

    public function test_a_bad_image_fails_once_and_is_not_retried(): void
    {
        $this->service->product->update(['config_options' => [
            'package_name' => 'g6-nanode-1',
            'linode_region' => 'us-east',
            'linode_image' => 'linode/ubuntu24-04',
        ]]);

        Http::fake([
            'api.linode.com/v4/linode/instances' => Http::response([
                'errors' => [['field' => 'image', 'reason' => 'image is not valid']],
            ], 400),
        ]);

        $result = $this->module->create($this->service);

        $this->assertFalse($result['success']);
        $this->assertFalse($result['retryable']);
        $this->assertSame('INVALID_IMAGE', $result['error_code']);
        $this->assertStringContainsString('image is not valid', $result['message']);

        // The service stays pending with no instance recorded.
        $this->assertSame('pending', $this->service->refresh()->status);
        $this->assertArrayNotHasKey('linode_id', (array) $this->service->module_data);
    }

    public function test_a_server_error_is_marked_retryable(): void
    {
        Http::fake([
            'api.linode.com/v4/linode/instances' => Http::response([], 500),
        ]);

        $result = $this->module->create($this->service);

        $this->assertFalse($result['success']);
        $this->assertTrue($result['retryable']);
        $this->assertSame('HTTP_500', $result['error_code']);
    }

    // ─────────────────────────── lifecycle ───────────────────────────

    public function test_suspend_shuts_the_instance_down(): void
    {
        $this->withInstance(status: 'running');

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response(['status' => 'running'], 200),
            'api.linode.com/v4/linode/instances/123/shutdown' => Http::response([], 200),
        ]);

        $result = $this->module->suspend($this->service, 'non payment');

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame('suspended', $this->service->refresh()->status);
        $this->assertSame('non payment', $this->service->suspension_reason);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/shutdown'));
    }

    public function test_unsuspend_boots_the_instance(): void
    {
        $this->withInstance(status: 'offline');

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response(['status' => 'offline'], 200),
            'api.linode.com/v4/linode/instances/123/boot' => Http::response([], 200),
        ]);

        $result = $this->module->unsuspend($this->service);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame('active', $this->service->refresh()->status);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/boot'));
    }

    public function test_terminate_deletes_and_404_means_already_gone(): void
    {
        $this->withInstance();

        Http::fake(['api.linode.com/v4/linode/instances/123' => Http::response([], 404)]);

        $result = $this->module->terminate($this->service);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('already deleted', $result['message']);
        $this->assertSame('terminated', $this->service->refresh()->status);
        $this->assertSame([], $this->service->module_data);
    }

    public function test_change_password_is_relayed_to_linode(): void
    {
        $this->withInstance(status: 'offline');

        Http::fake(['api.linode.com/v4/linode/instances/123/password' => Http::response([], 200)]);

        $result = $this->module->changePassword($this->service, 'a-secure-password1');

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame('a-secure-password1', $this->service->refresh()->password);
    }

    public function test_change_package_resizes_to_the_new_package(): void
    {
        $this->withInstance(status: 'running', data: ['linode_type' => 'g6-nanode-1']);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-nanode-1', 'status' => 'running',
                'backups' => ['enabled' => false],
            ], 200),
            'api.linode.com/v4/linode/instances/123/resize' => Http::response([], 200),
        ]);

        $result = $this->module->changePackage($this->service, [
            'config_options' => ['package_name' => 'g6-standard-4'],
        ]);

        $this->assertTrue($result['success'], $result['message']);
        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->method() === 'POST'
                && str_ends_with($request->url(), '/instances/123/resize')
                && ($body['type'] ?? '') === 'g6-standard-4'
                && ($body['migration_type'] ?? '') === 'cold'
                && ($body['allow_auto_disk_resize'] ?? false) === true;
        });
        $this->assertSame('g6-standard-4', $this->service->refresh()->module_data['linode_type']);
    }

    public function test_change_package_enables_backups_without_resizing(): void
    {
        $this->withInstance(status: 'running', data: ['linode_type' => 'g6-standard-2']);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => false],
            ], 200),
            'api.linode.com/v4/linode/instances/123/backups/enable' => Http::response([], 200),
        ]);

        $result = $this->module->changePackage($this->service, [
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_backups' => '1'],
        ]);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertStringContainsString('Backups enabled.', $result['message']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/resize'));
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/backups/enable'));
        $this->assertTrue((bool) $this->service->refresh()->module_data['linode_backups_enabled']);
    }

    public function test_change_package_turns_backups_off_when_the_option_is_removed(): void
    {
        $this->app->instance('request', \Illuminate\Http\Request::create('/admin/services', 'POST', ['linode_confirm_loss' => 1]));
        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_backups_enabled' => true,
        ]);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => true],
            ], 200),
            'api.linode.com/v4/linode/instances/123/backups/cancel' => Http::response([], 200),
        ]);

        $result = $this->module->changePackage($this->service, [
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_backups' => '0'],
        ]);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertStringContainsString('Backups turned off.', $result['message']);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/backups/cancel'));
        $this->assertFalse((bool) $this->service->refresh()->module_data['linode_backups_enabled']);
    }

    public function test_change_package_adds_a_private_ipv4_address_when_bought(): void
    {
        $this->withInstance(status: 'running', data: ['linode_type' => 'g6-standard-2']);

        Http::fake(function ($request) {
            $url = $request->url();
            if ($request->method() === 'POST' && str_ends_with($url, '/instances/123/ips')) {
                return Http::response(['address' => '192.168.130.10', 'type' => 'ipv4', 'public' => false], 200);
            }
            if (str_ends_with($url, '/instances/123/ips')) {
                return Http::response(['ipv4' => ['public' => [], 'private' => []], 'ipv6' => ['ranges' => []]], 200);
            }

            return Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => false],
            ], 200);
        });

        $result = $this->module->changePackage($this->service, [
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_private_ip' => '1'],
        ]);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertStringContainsString('Private IPv4 address added.', $result['message']);
        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->method() === 'POST'
                && str_ends_with($request->url(), '/instances/123/ips')
                && ($body['type'] ?? '') === 'ipv4'
                && ($body['public'] ?? true) === false;
        });
        $this->assertSame('192.168.130.10', $this->service->refresh()->module_data['linode_private_ipv4']);
    }

    public function test_change_package_releases_the_private_ipv4_address_when_given_up(): void
    {
        $this->app->instance('request', \Illuminate\Http\Request::create('/admin/services', 'POST', ['linode_confirm_loss' => 1]));
        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_private_ipv4' => '192.168.130.10',
        ]);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => false],
            ], 200),
            'api.linode.com/v4/linode/instances/123/ips/192.168.130.10' => Http::response([], 200),
        ]);

        $result = $this->module->changePackage($this->service, [
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_private_ip' => '0'],
        ]);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertStringContainsString('Private IPv4 address released.', $result['message']);
        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/instances/123/ips/192.168.130.10'));
        $this->assertSame('', $this->service->refresh()->module_data['linode_private_ipv4']);
    }

    public function test_change_package_refuses_to_cancel_backups_without_acknowledgement(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_backups_enabled' => true,
        ]);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => true],
            ], 200),
        ]);

        $result = $this->module->changePackage($this->service, [
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_backups' => '0'],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('CONFIRM_LOSS', $result['error_code']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/backups/cancel'));
        $this->assertTrue((bool) $this->service->refresh()->module_data['linode_backups_enabled']);
    }

    public function test_change_package_refuses_to_release_the_private_ipv4_without_acknowledgement(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_private_ipv4' => '192.168.130.10',
        ]);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => false],
            ], 200),
        ]);

        $result = $this->module->changePackage($this->service, [
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_private_ip' => '0'],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('CONFIRM_LOSS', $result['error_code']);
        Http::assertNotSent(fn ($request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/instances/123/ips/192.168.130.10'));
        $this->assertSame('192.168.130.10', $this->service->refresh()->module_data['linode_private_ipv4']);
    }

    public function test_the_package_preflight_blocks_a_lossy_move_until_it_is_acknowledged(): void
    {
        $this->withInstance(status: 'running', data: ['linode_backups_enabled' => true]);
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);

        $blocked = $this->module->packageChangeProblems($this->service, $target);
        $this->assertNotEmpty($blocked['problems']);
        $this->assertSame([], $blocked['warnings']);

        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/client/services/'.$this->service->id.'/upgrade',
            'POST',
            ['linode_confirm_loss' => 1]
        ));
        $allowed = $this->module->packageChangeProblems($this->service, $target);

        $this->assertSame([], $allowed['problems']);
        $this->assertNotEmpty($allowed['warnings']);
        // Checked, but not accepted yet: nothing may be remembered until core
        // creates the Upgrade (a later refusal must not leave consent behind).
        $this->assertArrayNotHasKey('linode_loss_consents', $this->service->refresh()->module_data);

        $upgrade = Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'product',
            'rel_id' => $this->service->id,
            'original_value' => (string) $this->service->product_id,
            'new_value' => (string) $target->id,
            'amount' => 5.0,
            'status' => 'pending',
        ]);
        $this->module->recordUpgradeConsent($upgrade);

        $entry = $this->service->refresh()->module_data['linode_loss_consents'][0] ?? null;
        $this->assertIsArray($entry);
        $this->assertSame($upgrade->id, $entry['upgrade_id']);
        $this->assertSame($target->id, $entry['product_id']);
        $this->assertTrue($entry['backups']);
        $this->assertFalse($entry['private_ipv4']);
    }

    public function test_a_refused_request_does_not_replace_a_pending_upgrades_consent(): void
    {
        $this->withInstance(status: 'running', data: ['linode_backups_enabled' => true]);
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);
        $other = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-4'],
        ]);

        $upgrade = Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'product',
            'rel_id' => $this->service->id,
            'original_value' => (string) $this->service->product_id,
            'new_value' => (string) $target->id,
            'amount' => 5.0,
            'status' => 'pending',
        ]);
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/client/services/'.$this->service->id.'/upgrade',
            'POST',
            ['linode_confirm_loss' => 1]
        ));
        $this->module->recordUpgradeConsent($upgrade);
        $accepted = $this->service->refresh()->module_data['linode_loss_consents'];

        // A second request for another package may be refused by core after
        // packageFit() (payable pending upgrade, open renewal, no price).
        // Assessing it must leave the accepted upgrade's consent untouched.
        $this->module->packageChangeProblems($this->service, $other);

        $this->assertSame($accepted, $this->service->refresh()->module_data['linode_loss_consents']);
    }

    public function test_consent_bound_to_a_finished_upgrade_does_not_authorize_a_later_loss(): void
    {
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);

        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_backups_enabled' => true,
            'linode_loss_consents' => [[
                'upgrade_id' => 9001,
                'product_id' => $target->id,
                'backups' => true,
                'private_ipv4' => false,
                'at' => now()->getTimestamp(),
            ]],
        ]);

        // The upgrade that consent belonged to is already completed; a new
        // direct change must not inherit it.
        Upgrade::forceCreate([
            'id' => 9001,
            'client_id' => $this->service->client_id,
            'type' => 'product',
            'rel_id' => $this->service->id,
            'original_value' => (string) $this->service->product_id,
            'new_value' => (string) $target->id,
            'amount' => 5.0,
            'status' => 'completed',
        ]);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => true],
            ], 200),
        ]);

        $result = $this->module->changePackage($this->service, [
            'id' => $target->id,
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_backups' => '0'],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('CONFIRM_LOSS', $result['error_code']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/backups/cancel'));
    }

    public function test_a_legacy_consent_created_long_before_its_upgrade_is_stale(): void
    {
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);

        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_backups_enabled' => true,
            'linode_loss_consent' => [
                'backups' => true,
                'private_ipv4' => false,
                'product_id' => $target->id,
                'at' => now()->subMinutes(5)->getTimestamp(),
            ],
        ]);

        Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'product',
            'rel_id' => $this->service->id,
            'original_value' => (string) $this->service->product_id,
            'new_value' => (string) $target->id,
            'amount' => 5.0,
            'status' => 'pending',
        ]);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => true],
            ], 200),
        ]);

        $result = $this->module->changePackage($this->service, [
            'id' => $target->id,
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_backups' => '0'],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('CONFIRM_LOSS', $result['error_code']);
    }

    public function test_an_unchecked_backups_checkbox_on_the_plan_form_counts_as_a_loss(): void
    {
        $this->withInstance(status: 'running', data: ['linode_backups_enabled' => true]);

        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);
        $group = ConfigOptionGroup::create(['name' => 'Target plan options']);
        $target->configOptionGroups()->attach($group->id);
        $backups = ConfigOption::create([
            'group_id' => $group->id,
            'option_name' => 'linode_backups|Backups',
            'option_type' => 'checkbox',
        ]);
        ConfigOptionSub::create(['config_id' => $backups->id, 'option_name' => '1|Enable backups']);

        // The service already holds the checkbox row, which is what core's
        // carriedSelection() carries for a checkbox.
        $currentGroup = ConfigOptionGroup::create(['name' => 'Current plan options']);
        $this->service->product->configOptionGroups()->attach($currentGroup->id);
        $current = ConfigOption::create([
            'group_id' => $currentGroup->id,
            'option_name' => 'linode_backups|Backups',
            'option_type' => 'checkbox',
        ]);
        $currentSub = ConfigOptionSub::create(['config_id' => $current->id, 'option_name' => '1|Enable backups']);
        ServiceConfigOption::create([
            'service_id' => $this->service->id,
            'config_id' => $current->id,
            'option_id' => $currentSub->id,
            'qty' => 1,
            'unit_price' => 0,
        ]);

        $post = fn (array $options) => \Illuminate\Http\Request::create(
            '/client/services/'.$this->service->id.'/upgrade',
            'POST',
            ['plan_options_shown' => [$target->id => 1], 'plan_options' => [$target->id => $options]]
        );

        // The options block was shown and the checkbox left unchecked: it
        // posts nothing, which must not be read as "keep the current choice".
        $this->app->instance('request', $post([]));
        $this->assertNotEmpty($this->module->packageChangeProblems($this->service, $target)['problems']);

        // Ticking it keeps backups, so it is not a loss.
        $this->app->instance('request', $post([$backups->id => 1]));
        $this->assertSame([], $this->module->packageChangeProblems($this->service, $target)['problems']);

        // A GET has no submitted options form: the present choice carries over.
        $this->app->instance('request', \Illuminate\Http\Request::create('/client/services/'.$this->service->id.'/upgrade', 'GET'));
        $this->assertSame([], $this->module->packageChangeProblems($this->service, $target)['problems']);
    }

    public function test_change_package_uses_the_consent_kept_for_the_paid_upgrade(): void
    {
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);

        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_backups_enabled' => true,
            'linode_loss_consent' => [
                'backups' => true,
                'private_ipv4' => false,
                'product_id' => $target->id,
                'at' => now()->getTimestamp(),
            ],
        ]);

        // The paid upgrade the customer acknowledged is still pending.
        Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'product',
            'rel_id' => $this->service->id,
            'original_value' => (string) $this->service->product_id,
            'new_value' => (string) $target->id,
            'amount' => 5.0,
            'status' => 'pending',
        ]);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => true],
            ], 200),
            'api.linode.com/v4/linode/instances/123/backups/cancel' => Http::response([], 200),
        ]);

        $result = $this->module->changePackage($this->service, [
            'id' => $target->id,
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_backups' => '0'],
        ]);

        $this->assertTrue($result['success'], $result['message']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/backups/cancel'));
        $this->assertArrayNotHasKey('linode_loss_consent', $this->service->refresh()->module_data);
    }

    public function test_a_recent_consent_does_not_authorize_a_direct_change_without_a_pending_upgrade(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_backups_enabled' => true,
            'linode_loss_consent' => [
                'backups' => true,
                'private_ipv4' => false,
                'product_id' => $this->service->product_id,
                'at' => now()->getTimestamp(),
            ],
        ]);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => true],
            ], 200),
        ]);

        $result = $this->module->changePackage($this->service, [
            'id' => $this->service->product_id,
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_backups' => '0'],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('CONFIRM_LOSS', $result['error_code']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/backups/cancel'));
        $this->assertTrue((bool) $this->service->refresh()->module_data['linode_backups_enabled']);
    }

    public function test_change_package_refuses_non_affirmative_acknowledgements(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_backups_enabled' => true,
        ]);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => true],
            ], 200),
            'api.linode.com/v4/linode/instances/123/backups/cancel' => Http::response([], 200),
        ]);

        $payloads = [
            'scalar false string' => 'false',
            'scalar no string' => 'no',
            'scalar false boolean' => false,
            'array false string' => ['backups' => 'false'],
            'array no string' => ['backups' => 'no'],
            'array zero string' => ['backups' => '0'],
            'nested array' => ['backups' => ['1']],
            'empty array' => [],
        ];

        foreach ($payloads as $label => $payload) {
            $this->app->instance('request', \Illuminate\Http\Request::create(
                '/admin/services',
                'POST',
                ['linode_confirm_loss' => $payload]
            ));

            $result = $this->module->changePackage($this->service, [
                'config_options' => ['package_name' => 'g6-standard-2', 'linode_backups' => '0'],
            ]);

            $this->assertFalse($result['success'], $label);
            $this->assertSame('CONFIRM_LOSS', $result['error_code'], $label);
        }

        Http::assertNotSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/backups/cancel'));
        $this->assertTrue((bool) $this->service->refresh()->module_data['linode_backups_enabled']);
    }

    public function test_change_package_accepts_an_affirmative_per_item_acknowledgement(): void
    {
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/admin/services',
            'POST',
            ['linode_confirm_loss' => ['backups' => '1']]
        ));
        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_backups_enabled' => true,
        ]);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => true],
            ], 200),
            'api.linode.com/v4/linode/instances/123/backups/cancel' => Http::response([], 200),
        ]);

        $result = $this->module->changePackage($this->service, [
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_backups' => '0'],
        ]);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertStringContainsString('Backups turned off.', $result['message']);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/backups/cancel'));
    }

    public function test_the_package_preflight_rejects_non_affirmative_acknowledgements(): void
    {
        $this->withInstance(status: 'running', data: ['linode_backups_enabled' => true]);
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);

        $payloads = [
            'scalar false string' => 'false',
            'scalar no string' => 'no',
            'array false string' => ['backups' => 'false'],
            'array no string' => ['backups' => 'no'],
            'nested array' => ['backups' => ['1']],
            'wrong key' => ['private_ipv4' => '1'],
            'empty array' => [],
        ];

        foreach ($payloads as $label => $payload) {
            $this->app->instance('request', \Illuminate\Http\Request::create(
                '/client/services/'.$this->service->id.'/upgrade',
                'POST',
                ['linode_confirm_loss' => $payload]
            ));

            $result = $this->module->packageChangeProblems($this->service, $target);
            $this->assertNotEmpty($result['problems'], $label);
            $this->assertSame([], $result['warnings'], $label);
        }

        $this->assertArrayNotHasKey('linode_loss_consent', $this->service->refresh()->module_data);
    }

    public function test_the_package_preflight_accepts_a_per_item_acknowledgement(): void
    {
        $this->withInstance(status: 'running', data: ['linode_backups_enabled' => true]);
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);

        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/client/services/'.$this->service->id.'/upgrade',
            'POST',
            ['linode_confirm_loss' => ['backups' => '1', 'private_ipv4' => 'false']]
        ));

        $allowed = $this->module->packageChangeProblems($this->service, $target);

        $this->assertSame([], $allowed['problems']);
        $this->assertNotEmpty($allowed['warnings']);

        $upgrade = Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'product',
            'rel_id' => $this->service->id,
            'original_value' => (string) $this->service->product_id,
            'new_value' => (string) $target->id,
            'amount' => 5.0,
            'status' => 'pending',
        ]);
        $this->module->recordUpgradeConsent($upgrade);

        $entry = $this->service->refresh()->module_data['linode_loss_consents'][0] ?? null;
        $this->assertIsArray($entry);
        $this->assertSame($upgrade->id, $entry['upgrade_id']);
        $this->assertTrue($entry['backups']);
    }

    public function test_the_preflight_refuses_a_package_in_another_region_before_invoicing(): void
    {
        $this->withInstance(status: 'running', data: ['linode_region' => 'us-east']);
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_region' => 'us-west'],
        ]);

        $result = $this->module->packageChangeProblems($this->service, $target);

        $this->assertCount(1, $result['problems']);
        $this->assertStringContainsString('Region mismatch', $result['problems'][0]);
        $this->assertStringContainsString('us-west', $result['problems'][0]);
        $this->assertStringContainsString('us-east', $result['problems'][0]);
        $this->assertSame([], $result['warnings']);

        // The matching region is not a problem.
        $target->update(['config_options' => ['package_name' => 'g6-standard-2', 'linode_region' => 'us-east']]);
        $this->assertSame([], $this->module->packageChangeProblems($this->service, $target->refresh())['problems']);
    }

    public function test_the_preflight_checks_the_carried_region_selection(): void
    {
        $this->withInstance(status: 'running', data: ['linode_region' => 'us-east']);
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_region' => 'us-east'],
        ]);
        $group = ConfigOptionGroup::create(['name' => 'Target region']);
        $target->configOptionGroups()->attach($group->id);
        $region = ConfigOption::create([
            'group_id' => $group->id,
            'option_name' => 'linode_region|Region',
            'option_type' => 'dropdown',
        ]);
        ConfigOptionSub::create(['config_id' => $region->id, 'option_name' => 'us-west|Fremont, CA', 'sort_order' => 1]);
        ConfigOptionSub::create(['config_id' => $region->id, 'option_name' => 'eu-west|London, UK', 'sort_order' => 2]);

        // Carried selection has no matching visible choice, so core takes the
        // first sub-option. That would move the instance; refuse before the
        // invoice rather than at changePackage() after payment.
        $result = $this->module->packageChangeProblems($this->service, $target);

        $this->assertNotEmpty($result['problems']);
        $this->assertStringContainsString('Region mismatch', $result['problems'][0]);
        $this->assertStringContainsString('us-west', $result['problems'][0]);
    }

    public function test_the_preflight_checks_the_submitted_region_selection(): void
    {
        $this->withInstance(status: 'running', data: ['linode_region' => 'us-east']);
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_region' => 'us-east'],
        ]);
        $group = ConfigOptionGroup::create(['name' => 'Target region']);
        $target->configOptionGroups()->attach($group->id);
        $region = ConfigOption::create([
            'group_id' => $group->id,
            'option_name' => 'linode_region|Region',
            'option_type' => 'dropdown',
        ]);
        $east = ConfigOptionSub::create(['config_id' => $region->id, 'option_name' => 'us-east|Newark, NJ', 'sort_order' => 1]);
        $west = ConfigOptionSub::create(['config_id' => $region->id, 'option_name' => 'us-west|Fremont, CA', 'sort_order' => 2]);

        $post = fn (int $subId) => \Illuminate\Http\Request::create(
            '/client/services/'.$this->service->id.'/upgrade',
            'POST',
            ['plan_options_shown' => [$target->id => 1], 'plan_options' => [$target->id => [$region->id => $subId]]]
        );

        $this->app->instance('request', $post($west->id));
        $mismatch = $this->module->packageChangeProblems($this->service, $target);
        $this->assertNotEmpty($mismatch['problems']);
        $this->assertStringContainsString('Region mismatch', $mismatch['problems'][0]);

        $this->app->instance('request', $post($east->id));
        $this->assertSame([], $this->module->packageChangeProblems($this->service, $target)['problems']);
    }

    public function test_hidden_plan_options_do_not_count_as_keeping_an_add_on(): void
    {
        $this->withInstance(status: 'running', data: ['linode_backups_enabled' => true]);
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);
        $group = ConfigOptionGroup::create(['name' => 'Hidden target options']);
        $target->configOptionGroups()->attach($group->id);
        $backups = ConfigOption::create([
            'group_id' => $group->id,
            'option_name' => 'linode_backups|Backups',
            'option_type' => 'dropdown',
            'hidden' => true,
        ]);
        $sub = ConfigOptionSub::create(['config_id' => $backups->id, 'option_name' => '1|Enable backups']);

        // Core's groupsFor() drops hidden options, so this posted value never
        // reaches the accepted selection and cannot be used to claim backups
        // stay on.
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/client/services/'.$this->service->id.'/upgrade',
            'POST',
            ['plan_options_shown' => [$target->id => 1], 'plan_options' => [$target->id => [$backups->id => $sub->id]]]
        ));

        $result = $this->module->packageChangeProblems($this->service, $target);

        $this->assertNotEmpty($result['problems']);
        $this->assertStringContainsString('Backups will be turned off', $result['problems'][0]);
    }

    public function test_hidden_sub_options_do_not_count_as_keeping_an_add_on(): void
    {
        $this->withInstance(status: 'running', data: ['linode_backups_enabled' => true]);
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);
        $group = ConfigOptionGroup::create(['name' => 'Target options']);
        $target->configOptionGroups()->attach($group->id);
        $backups = ConfigOption::create([
            'group_id' => $group->id,
            'option_name' => 'linode_backups|Backups',
            'option_type' => 'dropdown',
        ]);
        ConfigOptionSub::create(['config_id' => $backups->id, 'option_name' => '0|No backups', 'sort_order' => 1]);
        $hidden = ConfigOptionSub::create([
            'config_id' => $backups->id,
            'option_name' => '1|Enable backups',
            'sort_order' => 2,
            'hidden' => true,
        ]);

        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/client/services/'.$this->service->id.'/upgrade',
            'POST',
            ['plan_options_shown' => [$target->id => 1], 'plan_options' => [$target->id => [$backups->id => $hidden->id]]]
        ));

        $result = $this->module->packageChangeProblems($this->service, $target);

        $this->assertNotEmpty($result['problems']);
        $this->assertStringContainsString('Backups will be turned off', $result['problems'][0]);
    }

    public function test_a_deferred_same_product_option_loss_uses_the_consent_of_its_accepted_upgrade(): void
    {
        require dirname(__DIR__).'/hooks.php';
        app(\App\Services\Module\ModuleRegistry::class)->registerServer('linode', LinodeModule::class);

        $product = $this->service->product;
        [$backups, $on, $off] = $this->backupsOptionsFor($product);

        ServiceConfigOption::create([
            'service_id' => $this->service->id,
            'config_id' => $backups->id,
            'option_id' => $on->id,
            'qty' => 1,
            'unit_price' => 0,
        ]);

        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_region' => 'us-east',
            'linode_backups_enabled' => true,
        ]);

        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/client/services/'.$this->service->id.'/options',
            'POST',
            ['linode_confirm_loss' => 1]
        ));

        // OptionUpgradeService::request() creates this after validating the
        // selection; the hooked Upgrade::created listener records consent.
        $upgrade = Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'configoptions',
            'rel_id' => $this->service->id,
            'original_value' => json_encode([['option_id' => $backups->id, 'sub_id' => $on->id, 'qty' => 1, 'unit_price' => 0, 'label' => 'Backups: Enable backups']]),
            'new_value' => json_encode(['options' => [
                ['option_id' => $backups->id, 'sub_id' => $off->id, 'qty' => 1, 'unit_price' => 0, 'label' => 'Backups: No backups'],
            ], 'recurring' => 10.0]),
            'amount' => 1.0,
            'status' => 'pending',
        ]);

        $this->assertTrue((bool) ($this->service->refresh()->module_data['linode_loss_consents'][0]['backups'] ?? false));

        // What OptionUpgradeService::apply() does before calling the module:
        // write the accepted selection and mark the upgrade completed. The
        // payment request itself carries no form acknowledgement.
        ServiceConfigOption::where('service_id', $this->service->id)->delete();
        ServiceConfigOption::create([
            'service_id' => $this->service->id,
            'config_id' => $backups->id,
            'option_id' => $off->id,
            'qty' => 1,
            'unit_price' => 0,
        ]);
        $upgrade->update(['status' => 'completed']);
        $this->app->instance('request', \Illuminate\Http\Request::create('/client/invoices/1/pay', 'POST'));

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running', 'region' => 'us-east',
                'backups' => ['enabled' => true],
            ], 200),
            'api.linode.com/v4/linode/instances/123/backups/cancel' => Http::response([], 200),
        ]);

        $result = $this->module->changePackage($this->service->fresh(), $product->toArray());

        $this->assertTrue($result['success'], $result['message']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/backups/cancel'));
        $this->assertSame([], $this->service->refresh()->module_data['linode_loss_consents'] ?? []);
    }

    public function test_a_payment_request_cannot_post_consent_for_a_deferred_same_product_loss(): void
    {
        $product = $this->service->product;
        [$backups, $on, $off] = $this->backupsOptionsFor($product);

        ServiceConfigOption::create([
            'service_id' => $this->service->id,
            'config_id' => $backups->id,
            'option_id' => $on->id,
            'qty' => 1,
            'unit_price' => 0,
        ]);

        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_region' => 'us-east',
            'linode_backups_enabled' => true,
        ]);

        // Simulate a legacy/deferred row that reached the database without
        // acknowledgement (the client POST preflight is tested separately).
        // No consent entry exists.
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/client/services/'.$this->service->id.'/options',
            'GET'
        ));

        $upgrade = Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'configoptions',
            'rel_id' => $this->service->id,
            'original_value' => json_encode([]),
            'new_value' => json_encode(['options' => [
                ['option_id' => $backups->id, 'sub_id' => $off->id, 'qty' => 1, 'unit_price' => 0, 'label' => 'Backups: No backups'],
            ], 'recurring' => 10.0]),
            'amount' => 1.0,
            'status' => 'pending',
        ]);

        ServiceConfigOption::where('service_id', $this->service->id)->delete();
        ServiceConfigOption::create([
            'service_id' => $this->service->id,
            'config_id' => $backups->id,
            'option_id' => $off->id,
            'qty' => 1,
            'unit_price' => 0,
        ]);
        $upgrade->update(['status' => 'completed']);

        // A crafted field on the later payment request must not stand in for
        // the acknowledgement that was never captured.
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/client/invoices/1/pay',
            'POST',
            ['linode_confirm_loss' => 1]
        ));

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running', 'region' => 'us-east',
                'backups' => ['enabled' => true],
            ], 200),
        ]);

        $result = $this->module->changePackage($this->service->fresh(), $product->toArray());

        $this->assertFalse($result['success']);
        $this->assertSame('CONFIRM_LOSS', $result['error_code']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/backups/cancel'));
    }

    public function test_an_unconfirmed_same_product_option_loss_is_refused_before_the_upgrade_is_created(): void
    {
        require dirname(__DIR__).'/hooks.php';
        app(\App\Services\Module\ModuleRegistry::class)->registerServer('linode', LinodeModule::class);

        $product = $this->service->product;
        [$backups, $on, $off] = $this->backupsOptionsFor($product);

        ServiceConfigOption::create([
            'service_id' => $this->service->id,
            'config_id' => $backups->id,
            'option_id' => $on->id,
            'qty' => 1,
            'unit_price' => 0,
        ]);

        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_region' => 'us-east',
            'linode_backups_enabled' => true,
        ]);

        $payload = [
            'client_id' => $this->service->client_id,
            'type' => 'configoptions',
            'rel_id' => $this->service->id,
            'original_value' => json_encode([]),
            'new_value' => json_encode(['options' => [
                ['option_id' => $backups->id, 'sub_id' => $off->id, 'qty' => 1, 'unit_price' => 0, 'label' => 'Add-on: Off'],
            ], 'recurring' => 10.0]),
            'amount' => 1.0,
            'status' => 'pending',
        ];

        foreach ([
            'missing acknowledgement' => [],
            'non-affirmative acknowledgement' => ['linode_confirm_loss' => 'false'],
        ] as $label => $input) {
            $this->app->instance('request', \Illuminate\Http\Request::create(
                '/client/services/'.$this->service->id.'/options',
                'POST',
                $input
            ));

            try {
                Upgrade::create($payload);
                $this->fail('Created a lossy option upgrade with '.$label.'.');
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->assertArrayHasKey('linode_confirm_loss', $e->errors(), $label);
            }

            $this->assertSame(0, Upgrade::where('rel_id', $this->service->id)->count(), $label);
        }
    }

    public function test_the_option_loss_guard_leaves_non_linode_and_non_client_changes_untouched(): void
    {
        require dirname(__DIR__).'/hooks.php';
        app(\App\Services\Module\ModuleRegistry::class)->registerServer('linode', LinodeModule::class);

        // A non-Linode service on the same client options URL is not ours.
        $otherProduct = Product::factory()->create(['server_type' => 'other']);
        $otherService = Service::factory()->create([
            'client_id' => Client::factory()->create()->id,
            'product_id' => $otherProduct->id,
            'status' => 'active',
        ]);
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/client/services/'.$otherService->id.'/options',
            'POST'
        ));
        $otherUpgrade = Upgrade::create([
            'client_id' => $otherService->client_id,
            'type' => 'configoptions',
            'rel_id' => $otherService->id,
            'original_value' => json_encode([]),
            'new_value' => json_encode(['options' => [], 'recurring' => 1.0]),
            'amount' => 1.0,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('upgrades', ['id' => $otherUpgrade->id, 'status' => 'pending']);

        // The same lossy Linode option upgrade created outside the client
        // options POST (admin/API/legacy path) is left to the apply-time gate.
        $product = $this->service->product;
        [$backups, $on, $off] = $this->backupsOptionsFor($product);
        ServiceConfigOption::create([
            'service_id' => $this->service->id,
            'config_id' => $backups->id,
            'option_id' => $on->id,
            'qty' => 1,
            'unit_price' => 0,
        ]);
        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-2',
            'linode_region' => 'us-east',
            'linode_backups_enabled' => true,
        ]);
        $this->app->instance('request', \Illuminate\Http\Request::create('/admin/services', 'POST'));
        $adminUpgrade = Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'configoptions',
            'rel_id' => $this->service->id,
            'original_value' => json_encode([]),
            'new_value' => json_encode(['options' => [
                ['option_id' => $backups->id, 'sub_id' => $off->id, 'qty' => 1, 'unit_price' => 0, 'label' => 'Add-on: Off'],
            ], 'recurring' => 10.0]),
            'amount' => 1.0,
            'status' => 'pending',
        ]);
        $this->assertDatabaseHas('upgrades', ['id' => $adminUpgrade->id, 'status' => 'pending']);
    }

    public function test_a_stored_consent_without_a_positive_consented_product_does_not_authorize_the_change(): void
    {
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => true],
            ], 200),
            'api.linode.com/v4/linode/instances/123/backups/cancel' => Http::response([], 200),
        ]);

        foreach ([
            'missing product_id' => ['backups' => true, 'private_ipv4' => false],
            'zero product_id' => ['backups' => true, 'private_ipv4' => false, 'product_id' => 0],
        ] as $label => $consent) {
            $this->withInstance(status: 'running', data: [
                'linode_type' => 'g6-standard-2',
                'linode_backups_enabled' => true,
                'linode_loss_consent' => $consent + ['at' => now()->getTimestamp()],
            ]);

            Upgrade::create([
                'client_id' => $this->service->client_id,
                'type' => 'product',
                'rel_id' => $this->service->id,
                'original_value' => (string) $this->service->product_id,
                'new_value' => (string) $target->id,
                'amount' => 5.0,
                'status' => 'pending',
            ]);

            $result = $this->module->changePackage($this->service, [
                'id' => $target->id,
                'config_options' => ['package_name' => 'g6-standard-2', 'linode_backups' => '0'],
            ]);

            $this->assertFalse($result['success'], $label);
            $this->assertSame('CONFIRM_LOSS', $result['error_code'], $label);
        }

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/backups/cancel'));
    }

    public function test_malformed_stored_consent_flags_do_not_authorize_the_change(): void
    {
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running',
                'backups' => ['enabled' => true],
            ], 200),
            'api.linode.com/v4/linode/instances/123/backups/cancel' => Http::response([], 200),
        ]);

        foreach (['false', 'no', '1', 1, [1], null] as $flag) {
            $this->withInstance(status: 'running', data: [
                'linode_type' => 'g6-standard-2',
                'linode_backups_enabled' => true,
                'linode_loss_consent' => [
                    'backups' => $flag,
                    'private_ipv4' => false,
                    'product_id' => $target->id,
                    'at' => now()->getTimestamp(),
                ],
            ]);

            Upgrade::create([
                'client_id' => $this->service->client_id,
                'type' => 'product',
                'rel_id' => $this->service->id,
                'original_value' => (string) $this->service->product_id,
                'new_value' => (string) $target->id,
                'amount' => 5.0,
                'status' => 'pending',
            ]);

            $result = $this->module->changePackage($this->service, [
                'id' => $target->id,
                'config_options' => ['package_name' => 'g6-standard-2', 'linode_backups' => '0'],
            ]);

            $this->assertFalse($result['success'], 'Accepted flag '.json_encode($flag).'.');
            $this->assertSame('CONFIRM_LOSS', $result['error_code'], 'Accepted flag '.json_encode($flag).'.');
        }

        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/backups/cancel'));
    }

    public function test_change_package_fails_fast_when_the_instance_cannot_be_read(): void
    {
        $this->withInstance(status: 'running');

        Http::fake(['api.linode.com/v4/linode/instances/123' => Http::response([], 500)]);

        $result = $this->module->changePackage($this->service, [
            'config_options' => ['package_name' => 'g6-standard-4'],
        ]);

        $this->assertFalse($result['success']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/resize'));
    }

    public function test_change_package_refuses_a_region_that_drifted_from_the_instance(): void
    {
        $this->withInstance(status: 'running', data: ['linode_type' => 'g6-standard-2']);

        Http::fake(['api.linode.com/v4/linode/instances/123' => Http::response([
            'id' => 123, 'type' => 'g6-standard-2', 'status' => 'running', 'region' => 'us-east',
            'backups' => ['enabled' => false],
        ], 200)]);

        $result = $this->module->changePackage($this->service, [
            'config_options' => ['package_name' => 'g6-standard-2', 'linode_region' => 'us-west'],
        ]);

        $this->assertFalse($result['success']);
        $this->assertSame('REGION_CHANGE', $result['error_code']);
    }

    public function test_upgrade_option_payloads_fit_the_upgrades_table(): void
    {
        $this->assertSame('text', Schema::getColumnType('upgrades', 'original_value'));
        $this->assertSame('text', Schema::getColumnType('upgrades', 'new_value'));

        $selection = [
            ['option_id' => 2, 'sub_id' => 5, 'qty' => 1, 'unit_price' => 0, 'label' => 'Backups: No backups'],
            ['option_id' => 3, 'sub_id' => 7, 'qty' => 1, 'unit_price' => 0, 'label' => 'Private IPv4: No private IP'],
            ['option_id' => 4, 'sub_id' => 9, 'qty' => 1, 'unit_price' => 0, 'label' => 'Region: Toronto, CA (ca-central)'],
            ['option_id' => 5, 'sub_id' => 24, 'qty' => 1, 'unit_price' => 0, 'label' => 'Operating system: Debian 13'],
        ];
        $chosen = $selection;
        $chosen[0] = ['option_id' => 2, 'sub_id' => 6, 'qty' => 1, 'unit_price' => 3, 'label' => 'Backups: Enable backups'];

        $upgrade = Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'configoptions',
            'rel_id' => $this->service->id,
            'original_value' => json_encode($selection),
            'new_value' => json_encode(['options' => $chosen, 'recurring' => 8.2]),
            'amount' => 3.1,
            'status' => 'pending',
        ]);

        $this->assertDatabaseHas('upgrades', ['id' => $upgrade->id, 'status' => 'pending']);
        $this->assertSame($chosen, json_decode((string) $upgrade->fresh()->new_value, true)['options']);
    }

    public function test_the_upgrade_page_warns_about_lost_add_ons(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_backups_enabled' => true,
            'linode_private_ipv4' => '192.168.130.10',
        ]);

        $warnings = $this->module->optionRemovalWarnings($this->service);

        $this->assertCount(2, $warnings);
        $this->assertStringContainsString('backups', strtolower($warnings[0]));
        $this->assertStringContainsString('deleted', $warnings[0]);
        $this->assertStringContainsString('Private IPv4', $warnings[1]);
        $this->assertStringContainsString('released', $warnings[1]);

        $this->withInstance(status: 'running');
        $this->assertSame([], $this->module->optionRemovalWarnings($this->service));
    }

    // ─────────────────────────── usage ───────────────────────────

    public function test_usage_update_refreshes_specs_and_transfer(): void
    {
        $this->withInstance(status: 'running');

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/transfer')) {
                // Linode: quota in GB, usage in bytes, billable in GB.
                return Http::response(['used' => 2147483648, 'quota' => 2000, 'billable' => 5], 200);
            }

            return Http::response([
                'data' => [[
                    'id' => 123,
                    'label' => 'web01',
                    'status' => 'running',
                    'ipv4' => ['203.0.113.42', '192.168.140.5'],
                    'specs' => ['disk' => 81920, 'memory' => 4096, 'vcpus' => 2, 'transfer' => 4000],
                ]],
                'page' => 1,
                'pages' => 1,
                'results' => 1,
            ], 200);
        });

        $result = $this->module->usageUpdate($this->server);

        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, $result['errors']);

        $this->service->refresh();
        $this->assertSame(81920, $this->service->disk_limit);
        // 2 GiB used, 2000 GB quota, recorded in MB.
        $this->assertSame(2048, $this->service->bw_usage);
        $this->assertSame(2048000, $this->service->bw_limit);
        $this->assertSame('running', $this->service->module_data['linode_status']);
        $this->assertSame('203.0.113.42', $this->service->primaryIp());
        $this->assertSame('192.168.140.5', $this->service->module_data['linode_private_ipv4']);
        // What Linode bills for, in GB over the quota.
        $this->assertSame(5, $this->service->module_data['linode_transfer_billable']);
    }

    public function test_usage_update_clears_a_private_ipv4_linode_no_longer_reports(): void
    {
        $this->withInstance(status: 'running', data: ['linode_private_ipv4' => '192.168.140.5']);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 2000, 'billable' => 0], 200);
            }

            return Http::response([
                'data' => [[
                    'id' => 123,
                    'label' => 'web01',
                    'status' => 'running',
                    'ipv4' => ['203.0.113.42'],
                    'specs' => ['disk' => 81920],
                ]],
                'page' => 1,
                'pages' => 1,
                'results' => 1,
            ], 200);
        });

        $this->module->usageUpdate($this->server);

        // The poll always writes the key, so a removed address cannot linger.
        $this->assertSame('', $this->service->refresh()->module_data['linode_private_ipv4']);
    }

    public function test_usage_update_pages_through_every_instance(): void
    {
        $this->withInstance();

        $page = 0;
        Http::fake(function ($request) use (&$page) {
            $url = $request->url();

            // The usage run also warms the customer card's catalog and its
            // activity/snapshot caches.
            if (str_contains($url, '/regions') || str_contains($url, '/linode/types') || preg_match('#/images(\?|$)#', $url)
                || str_contains($url, '/account/events') || str_ends_with($url, '/backups') || str_contains($url, '/stats')) {
                return Http::response(['data' => [], 'page' => 1, 'pages' => 1, 'results' => 0], 200);
            }

            if (str_contains($url, '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 1000, 'billable' => 0], 200);
            }

            $page++;

            return 1 === $page
                ? Http::response([
                    'data' => [['id' => 100, 'status' => 'running', 'ipv4' => ['203.0.113.1'], 'specs' => ['disk' => 1024]]],
                    'page' => 1, 'pages' => 2, 'results' => 2,
                ], 200)
                : Http::response([
                    'data' => [['id' => 123, 'status' => 'running', 'ipv4' => ['203.0.113.42'], 'specs' => ['disk' => 2048]]],
                    'page' => 2, 'pages' => 2, 'results' => 2,
                ], 200);
        });

        $result = $this->module->usageUpdate($this->server);

        $this->assertSame(1, $result['updated']);
        $this->assertSame(2048, $this->service->refresh()->disk_limit);
        $this->assertSame(2, $page);
    }

    public function test_usage_snapshot_reports_bytes(): void
    {
        $this->withInstance();

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/stats')) {
                // The endpoint's real body; disk I/O and swap are rate series.
                return Http::response([
                    'data' => [
                        'cpu' => [],
                        'io' => ['io' => [[1000, 40], [2000, 12]], 'swap' => [[2000, 3]]],
                        'netv4' => ['in' => [], 'out' => []],
                    ],
                    'title' => '',
                ], 200);
            }

            if (str_contains($request->url(), '/transfer')) {
                return Http::response(['used' => 2147483648, 'quota' => 2000, 'billable' => 0], 200);
            }

            return Http::response([
                'id' => 123,
                'status' => 'running',
                'specs' => ['disk' => 81920, 'memory' => 4096, 'vcpus' => 2],
            ], 200);
        });

        $snapshot = $this->module->snapshot($this->service);

        // Disk I/O and swap are the latest rates, not a fill level, in
        // blocks per minute (blocks/s x 60).
        $this->assertSame(720, $snapshot['disk_io']['used']);
        $this->assertNull($snapshot['disk_io']['limit']);
        $this->assertSame(180, $snapshot['swap']['used']);
        $this->assertSame(2147483648.0, $snapshot['bandwidth']['used']);
        $this->assertSame(2000 * 1073741824, $snapshot['bandwidth']['limit']);
    }

    // ─────────────────────────── power and snapshots ───────────────────────────

    public function test_the_buttons_follow_the_recorded_status(): void
    {
        $this->withInstance(status: 'running');
        $this->assertSame(
            ['serverRefresh', 'serverReboot', 'serverShutdown', 'serverRescue', 'serverSnapshot', 'serverRestore', 'serverRebuild', 'serverRename', 'serverRdns', 'serverPassword', 'serverResetSshHostKey'],
            array_keys($this->module->clientFunctions($this->service)),
        );
        $this->assertSame(
            ['serverShutdown', 'serverReboot', 'serverSnapshot', 'serverRefresh', 'serverResetSshHostKey', 'serverRebaselineTransfer'],
            array_keys($this->module->adminActions($this->service)),
        );

        $this->setInstanceStatus('offline');
        $this->assertSame(
            ['serverRefresh', 'serverBoot', 'serverRescue', 'serverSnapshot', 'serverRestore', 'serverRebuild', 'serverRename', 'serverRdns', 'serverPassword', 'serverResetSshHostKey'],
            array_keys($this->module->clientFunctions($this->service)),
        );

        // A busy (or not yet known) status no longer leaves the card with
        // nothing: refreshing is exactly what a stale "provisioning" needs.
        // The password reset stays offered - a running server is restarted
        // around the change - while the actions that need a settled state wait.
        $this->setInstanceStatus('provisioning');
        $this->assertSame(['serverRefresh', 'serverRename', 'serverRdns', 'serverPassword', 'serverResetSshHostKey'], array_keys($this->module->clientFunctions($this->service)));
    }

    public function test_a_customer_can_boot_a_stopped_instance(): void
    {
        $this->withInstance(status: 'offline');

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response(['status' => 'offline'], 200),
            'api.linode.com/v4/linode/instances/123/boot' => Http::response([], 200),
        ]);

        $result = $this->module->serverBoot($this->service);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame('booting', $this->service->refresh()->module_data['linode_status']);
    }

    public function test_booting_a_running_instance_is_a_no_op(): void
    {
        $this->withInstance(status: 'running');

        Http::fake(['api.linode.com/v4/*' => Http::response(['status' => 'running'], 200)]);

        $result = $this->module->serverBoot($this->service);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('already running', $result['message']);
    }

    public function test_a_snapshot_is_taken_with_a_label(): void
    {
        $this->withInstance(status: 'running');

        Http::fake([
            'api.linode.com/v4/linode/instances/123/backups' => Http::response([], 200),
        ]);

        $result = $this->module->serverSnapshot($this->service);

        $this->assertTrue($result['success'], $result['message']);
        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->method() === 'POST'
                && str_ends_with($request->url(), '/backups')
                && str_starts_with((string) ($body['label'] ?? ''), 'cloud-vps-');
        });
        $this->assertSame(1, ModuleLog::where('module', 'linode')->where('action', 'serverSnapshot')->count());
    }

    public function test_rescue_boots_with_every_disk_attached(): void
    {
        $this->withInstance(status: 'running');

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, '/disks')) {
                return Http::response([
                    'data' => [['id' => 10, 'label' => 'Boot'], ['id' => 11, 'label' => 'root']],
                    'page' => 1, 'pages' => 1, 'results' => 2,
                ], 200);
            }
            if (str_ends_with($url, '/rescue')) {
                return Http::response([], 200);
            }

            return Http::response(['status' => 'running'], 200);
        });

        $result = $this->module->serverRescue($this->service);

        $this->assertTrue($result['success'], $result['message']);
        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->method() === 'POST'
                && str_ends_with($request->url(), '/rescue')
                && ($body['devices']['sda']['disk_id'] ?? 0) === 10
                && ($body['devices']['sdb']['disk_id'] ?? 0) === 11;
        });
        $this->assertSame('booting', $this->service->refresh()->module_data['linode_status']);
        $this->assertTrue($this->service->module_data['linode_rescue_mode']);
    }

    public function test_rescue_mode_explains_how_to_return_to_the_normal_system(): void
    {
        $this->withInstance(status: 'running', data: ['linode_rescue_mode' => true, 'linode_label' => 'web01']);
        $this->seedCardCatalog();

        $overview = $this->renderClient();

        $this->assertStringContainsString('Rescue mode is active', $overview);
        $this->assertStringContainsString('Reboot to normal system', $overview);
        $this->assertStringContainsString('/services/'.$this->service->id.'/module/serverReboot', $overview);
        $this->assertStringContainsString('web console and normal SSH login are unavailable', $overview);
        $this->assertStringNotContainsString('Boot into rescue mode', $overview);

        $console = $this->renderClient('console');
        $this->assertStringContainsString('Web console unavailable in rescue mode', $console);
        $this->assertStringContainsString('class="vps-rescue-console"', $console);
        $this->assertStringContainsString('https://termius.com/', $console);
        $this->assertStringContainsString('PuTTY', $console);
        $this->assertStringNotContainsString('data-shell-url="', $console);

        $settings = $this->renderClient('settings');
        $this->assertStringContainsString('Reboot to normal system', $settings);
        $this->assertStringContainsString('class="vps-rescue-card"', $settings);
        $this->assertStringContainsString('https://termius.com/', $settings);
        $this->assertStringContainsString('PuTTY', $settings);
        $this->assertStringNotContainsString('Boot into rescue mode', $settings);
    }

    public function test_a_rescue_boot_recorded_only_in_the_module_log_is_recognised(): void
    {
        $this->withInstance(status: 'running', data: ['linode_label' => 'web01']);
        $this->seedCardCatalog();

        ModuleLog::create(['module' => 'linode', 'action' => 'create', 'request' => '{}', 'response' => '{"ok":true}', 'service_id' => $this->service->id]);
        ModuleLog::create(['module' => 'linode', 'action' => 'serverRescue', 'request' => '{"devices":["sda"]}', 'response' => '{"ok":true}', 'service_id' => $this->service->id]);
        ModuleLog::create(['module' => 'linode', 'action' => 'serverRefresh', 'request' => '{}', 'response' => '{"ok":true}', 'service_id' => $this->service->id]);

        $overview = $this->renderClient();

        $this->assertStringContainsString('Rescue mode is active', $overview);
        $this->assertStringContainsString('Reboot to normal system', $overview);
        $this->assertStringNotContainsString('Boot into rescue mode', $overview);
        $this->assertTrue($this->service->refresh()->module_data['linode_rescue_mode']);

        $console = $this->renderClient('console');
        $this->assertStringContainsString('Web console unavailable in rescue mode', $console);
    }

    public function test_a_power_action_after_rescue_is_not_treated_as_rescue(): void
    {
        $this->withInstance(status: 'running', data: ['linode_label' => 'web01']);
        $this->seedCardCatalog();

        ModuleLog::create(['module' => 'linode', 'action' => 'serverRescue', 'request' => '{}', 'response' => '{"ok":true}', 'service_id' => $this->service->id]);
        ModuleLog::create(['module' => 'linode', 'action' => 'reboot', 'request' => '{}', 'response' => '{"ok":true}', 'service_id' => $this->service->id]);

        $overview = $this->renderClient();

        $this->assertStringNotContainsString('Rescue mode is active', $overview);
        $this->assertFalse($this->service->refresh()->module_data['linode_rescue_mode']);

        $settings = $this->renderClient('settings');
        $this->assertStringContainsString('Boot into rescue mode', $settings);
    }

    public function test_a_normal_reboot_exits_rescue_mode(): void
    {
        $this->withInstance(status: 'running', data: ['linode_rescue_mode' => true]);

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/reboot')) {
                return Http::response([], 200);
            }

            return Http::response(['status' => 'running'], 200);
        });

        $result = $this->module->serverReboot($this->service);

        $this->assertTrue($result['success'], $result['message']);
        $data = $this->service->refresh()->module_data;
        $this->assertSame('rebooting', $data['linode_status']);
        $this->assertFalse($data['linode_rescue_mode']);
    }

    public function test_rescue_waits_while_the_instance_is_busy(): void
    {
        $this->withInstance(status: 'running');

        Http::fake(['https://api.linode.com/v4/linode/instances/123' => Http::response(['status' => 'rebooting'], 200)]);

        $result = $this->module->serverRescue($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('INSTANCE_BUSY', $result['error_code']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/rescue'));
    }

    // ─────────────────────────── client and staff panels ───────────────────────────

    public function test_the_panels_render_only_for_a_provisioned_service(): void
    {
        $this->assertNull($this->module->clientAreaPanel($this->service));
        $this->assertNull($this->module->adminAreaPanel($this->service));

        $this->withInstance(status: 'running');

        $this->assertNotNull($this->module->clientAreaPanel($this->service));
        $this->assertNotNull($this->module->adminAreaPanel($this->service));
    }

    public function test_the_panels_print_as_markup_on_the_service_pages(): void
    {
        $this->withInstance(status: 'running');

        foreach ([$this->module->clientAreaPanel($this->service), $this->module->adminAreaPanel($this->service)] as $panel) {
            // PNLCS hands the panel to its page as view data and prints it
            // with {{ }}.
            $page = Blade::render('{{ $modulePanel }}', ['modulePanel' => $panel]);

            // A View there is rendered to a string and escaped: the customer
            // read the markup.
            $this->assertNotInstanceOf(Renderable::class, $panel);
            $this->assertStringContainsString('<div', $page);
            $this->assertStringNotContainsString('&lt;div', $page);
        }
    }

    // ─────────────────────────── connection ───────────────────────────

    public function test_test_connection_reports_success_and_failure(): void
    {
        Http::fake(['api.linode.com/v4/account' => Http::sequence()
            ->push(['company' => 'GVPS'], 200)
            ->push(['errors' => [['reason' => 'Invalid Token']]], 401),
        ]);

        $this->assertTrue($this->module->testConnection($this->server));
        $this->assertFalse($this->module->testConnection($this->server));
    }

    public function test_invalid_token_message_is_clear(): void
    {
        Http::fake(['api.linode.com/v4/account' => Http::response(['errors' => []], 401)]);

        $result = (new \Modules\Servers\Linode\LinodeClient('bad-token'))->get('account');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('invalid or expired', $result['error']);
    }

    public function test_an_unexpected_client_error_is_not_leaked_to_the_caller(): void
    {
        Http::fake(fn () => throw new \RuntimeException('internal detail: bearer test-token'));

        $result = (new \Modules\Servers\Linode\LinodeClient('test-token'))->get('account');

        $this->assertFalse($result['ok']);
        $this->assertStringNotContainsString('internal detail', $result['error']);
        $this->assertStringNotContainsString('test-token', $result['error']);
        $this->assertStringContainsString('unexpectedly', $result['error']);
    }

    public function test_a_rate_limit_is_reported_without_an_in_request_retry(): void
    {
        // Even a short Retry-After is returned, never slept on inside the
        // request: the retry queue honours it instead of holding a worker.
        Http::fake([
            'api.linode.com/v4/account' => Http::sequence()
                ->push([], 429, ['Retry-After' => '3'])
                ->push([], 429, ['Retry-After' => '3']),
        ]);

        $result = (new \Modules\Servers\Linode\LinodeClient('test-token'))->get('account');

        $this->assertFalse($result['ok']);
        $this->assertSame(429, $result['status']);
        $this->assertSame(3, $result['retry_after']);
        Http::assertSentCount(1);
    }

    // ─────────────────────────── customer management ───────────────────────────

    public function test_the_customer_page_never_links_to_the_operators_cloud_manager(): void
    {
        $this->withInstance(status: 'running', data: ['linode_label' => 'web01', 'linode_ipv4' => '203.0.113.42']);
        $this->service->update(['status' => 'active']);

        $html = (string) $this->module->clientAreaPanel($this->service);

        // The Linode account is the operator's, not the customer's.
        $this->assertStringNotContainsString('cloud.linode.com', $html);
        $this->assertStringNotContainsString('Open in Linode', $html);

        // The customer's own details, not the API endpoint.
        $this->assertStringContainsString('web01', $html);
        $this->assertStringNotContainsString('api.linode.com', $html);
        $this->assertStringContainsString('203.0.113.42', $this->renderClient('access'));
    }

    public function test_server_information_is_hidden_on_the_customer_page(): void
    {
        // The core panel prints the server record's hostname (the API
        // endpoint) as the customer's hostname; the module card replaces it.
        $this->assertSame(['server_details'], $this->module->servicePageHides());
    }

    public function test_refreshing_resyncs_a_stale_status(): void
    {
        $this->withInstance(status: 'provisioning');

        Http::fake(['https://api.linode.com/v4/linode/instances/123' => Http::response([
            'id' => 123,
            'label' => 'web01',
            'status' => 'running',
            'region' => 'us-east',
            'type' => 'g6-nanode-1',
            'image' => 'linode/ubuntu24.04',
            'ipv4' => ['203.0.113.42'],
            'ipv6' => '2600:3c04::1/128',
            'specs' => ['disk' => 25600, 'memory' => 1024, 'vcpus' => 1],
            'created' => '2026-01-02T03:04:05',
        ], 200)]);

        $result = $this->module->serverRefresh($this->service);

        $this->assertTrue($result['success'], $result['message']);

        $data = $this->service->refresh()->module_data;
        $this->assertSame('running', $data['linode_status']);
        $this->assertSame('web01', $data['linode_label']);
        $this->assertSame('203.0.113.42', $data['vultr_main_ip']);
        $this->assertSame('2026-01-02T03:04:05', $data['linode_created_at']);
        $this->assertSame(25600, $this->service->disk_limit);
    }

    public function test_refreshing_also_renews_the_stored_usage_rows(): void
    {
        $this->withInstance(status: 'running');

        Http::fake([
            'https://api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'status' => 'running', 'ipv4' => ['203.0.113.42'], 'specs' => ['disk' => 25600],
            ], 200),
            'https://api.linode.com/v4/linode/instances/123/transfer' => Http::response(['quota' => 2000, 'used' => 0, 'billable' => 0], 200),
            'https://api.linode.com/v4/linode/instances/123/stats' => Http::response(['data' => [
                'cpu' => [[1000, 42]], 'io' => ['io' => [[1000, 12]], 'swap' => [[1000, 4]]],
            ]], 200),
        ]);

        $result = $this->module->serverRefresh($this->service);

        $this->assertTrue($result['success'], $result['message']);

        // The staff card reads these rows, not the live snapshot: a manual
        // refresh has to update them or it keeps showing the last poll.
        $rows = $this->service->refresh()->usageMetricRows->keyBy('metric_key');
        $this->assertSame(720, (int) $rows['disk_io']->used);
        $this->assertSame(240, (int) $rows['swap']->used);
        $this->assertSame(42, (int) $rows['cpu']->used);
    }

    public function test_renaming_the_instance_follows_an_auto_derived_service_name(): void
    {
        $this->withInstance(status: 'running', data: ['linode_label' => 'web01-example-com']);
        $this->service->update(['domain' => 'web01-example-com']);

        $this->app['request']->merge(['new_hostname' => 'renamed.example.com']);

        Http::fake(['https://api.linode.com/v4/linode/instances/123' => Http::response(['label' => 'renamed.example.com'], 200)]);

        $result = $this->module->serverRename($this->service);

        $this->assertTrue($result['success'], $result['message']);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && ($request->data()['label'] ?? '') === 'renamed.example.com');

        $this->assertSame('renamed.example.com', $this->service->refresh()->module_data['linode_label']);
        // It was the Linode name, so it follows the rename.
        $this->assertSame('renamed.example.com', $this->service->domain);
    }

    public function test_renaming_leaves_a_customer_chosen_domain_alone(): void
    {
        $this->withInstance(status: 'running', data: ['linode_label' => 'linode123']);
        $this->service->update(['domain' => 'myapp.example.net']);

        $this->app['request']->merge(['new_hostname' => 'new-label']);

        Http::fake(['https://api.linode.com/v4/linode/instances/123' => Http::response(['label' => 'new-label'], 200)]);

        $this->assertTrue($this->module->serverRename($this->service)['success']);

        $this->assertSame('new-label', $this->service->refresh()->module_data['linode_label']);
        $this->assertSame('myapp.example.net', $this->service->domain);
    }

    public function test_a_password_reset_shuts_a_running_instance_down_and_starts_it_again(): void
    {
        Sleep::fake();
        $this->withInstance(status: 'running');
        $this->app['request']->merge(['new_password' => 'Sup3rSecret!', 'new_password_confirmation' => 'Sup3rSecret!']);

        $liveCalls = 0;
        Http::fake(function ($request) use (&$liveCalls) {
            $url = $request->url();
            if (str_ends_with($url, '/shutdown') || str_ends_with($url, '/password') || str_ends_with($url, '/boot')) {
                return Http::response([], 200);
            }

            $liveCalls++;

            return Http::response(['status' => $liveCalls === 1 ? 'running' : ($liveCalls === 2 ? 'shutting_down' : 'offline')], 200);
        });

        $result = $this->module->serverPassword($this->service);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame('Sup3rSecret!', $this->service->refresh()->password);
        $this->assertSame('booting', $this->service->module_data['linode_status']);
        $this->assertStringContainsString('restarted and is coming back online', $result['message']);

        // The exact order: shut down, wait until the instance reports
        // offline, reset, start again.
        $order = [];
        Http::assertSent(function ($request) use (&$order) {
            $url = $request->url();
            if (str_ends_with($url, '/shutdown')) {
                $order[] = 'shutdown';
            } elseif (str_ends_with($url, '/password')) {
                $order[] = 'password';
            } elseif (str_ends_with($url, '/boot')) {
                $order[] = 'boot';
            }

            return true;
        });
        $this->assertSame(['shutdown', 'password', 'boot'], $order);
        Sleep::assertSlept(fn ($duration) => $duration->totalSeconds === 2.0, 2);
    }

    public function test_a_password_reset_can_leave_the_instance_powered_off(): void
    {
        Sleep::fake();
        $this->withInstance(status: 'running');
        $this->app['request']->merge([
            'new_password' => 'Sup3rSecret!',
            'new_password_confirmation' => 'Sup3rSecret!',
            'reboot_after' => '0',
        ]);

        $liveCalls = 0;
        Http::fake(function ($request) use (&$liveCalls) {
            $url = $request->url();
            if (str_ends_with($url, '/shutdown') || str_ends_with($url, '/password') || str_ends_with($url, '/boot')) {
                return Http::response([], 200);
            }

            $liveCalls++;

            return Http::response(['status' => $liveCalls === 1 ? 'running' : 'offline'], 200);
        });

        $result = $this->module->serverPassword($this->service);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertStringContainsString('powered off', $result['message']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/boot'));
        $this->assertSame('offline', $this->service->refresh()->module_data['linode_status']);
    }

    public function test_a_password_reset_gives_up_while_the_shutdown_is_still_running(): void
    {
        Sleep::fake();
        $this->withInstance(status: 'running');
        $this->app['request']->merge(['new_password' => 'Sup3rSecret!', 'new_password_confirmation' => 'Sup3rSecret!']);

        $liveCalls = 0;
        Http::fake(function ($request) use (&$liveCalls) {
            $url = $request->url();
            if (str_ends_with($url, '/shutdown') || str_ends_with($url, '/password') || str_ends_with($url, '/boot')) {
                return Http::response([], 200);
            }

            return Http::response(['status' => ++$liveCalls === 1 ? 'running' : 'shutting_down'], 200);
        });

        $result = $this->module->serverPassword($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('INSTANCE_STOPPING', $result['error_code']);
        $this->assertTrue($result['retryable']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/password'));
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/boot'));
        $this->assertSame('shutting_down', $this->service->refresh()->module_data['linode_status']);
        // The reboot is still owed to a retry, even if the instance is
        // already offline by then.
        $this->assertTrue($this->service->module_data['linode_password_reboot_pending']);

        // A retry while it is still shutting down stays retryable instead of
        // becoming a dead INSTANCE_BUSY.
        $retry = $this->module->serverPassword($this->service);
        $this->assertFalse($retry['success']);
        $this->assertSame('INSTANCE_STOPPING', $retry['error_code']);
        $this->assertTrue($retry['retryable']);
    }

    public function test_a_retry_after_a_shutdown_timeout_still_boots_the_instance(): void
    {
        Sleep::fake();
        $this->withInstance(status: 'running');
        $this->app['request']->merge(['new_password' => 'Sup3rSecret!', 'new_password_confirmation' => 'Sup3rSecret!']);

        $offline = false;
        $liveCalls = 0;
        Http::fake(function ($request) use (&$offline, &$liveCalls) {
            $url = $request->url();
            if (str_ends_with($url, '/shutdown') || str_ends_with($url, '/password') || str_ends_with($url, '/boot')) {
                return Http::response([], 200);
            }

            $liveCalls++;

            return Http::response(['status' => $offline ? 'offline' : ($liveCalls === 1 ? 'running' : 'shutting_down')], 200);
        });

        // First submit: shutdown never finishes inside the bounded wait.
        $first = $this->module->serverPassword($this->service);
        $this->assertFalse($first['success']);
        $this->assertSame('INSTANCE_STOPPING', $first['error_code']);

        // Second submit, now that the provider reports the instance offline:
        // the earlier request's reboot intent must still boot it.
        $offline = true;
        $second = $this->module->serverPassword($this->service);

        $this->assertTrue($second['success'], $second['message']);
        $this->assertStringContainsString('restarted', $second['message']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/boot'));
        $this->assertFalse((bool) $this->service->refresh()->module_data['linode_password_reboot_pending']);
        $this->assertSame('booting', $this->service->module_data['linode_status']);
    }

    public function test_a_retry_after_a_shutdown_timeout_honours_the_opt_out(): void
    {
        Sleep::fake();
        $this->withInstance(status: 'running');
        $this->app['request']->merge([
            'new_password' => 'Sup3rSecret!',
            'new_password_confirmation' => 'Sup3rSecret!',
            'reboot_after' => '0',
        ]);

        $offline = false;
        $liveCalls = 0;
        Http::fake(function ($request) use (&$offline, &$liveCalls) {
            $url = $request->url();
            if (str_ends_with($url, '/shutdown') || str_ends_with($url, '/password') || str_ends_with($url, '/boot')) {
                return Http::response([], 200);
            }

            $liveCalls++;

            return Http::response(['status' => $offline ? 'offline' : ($liveCalls === 1 ? 'running' : 'shutting_down')], 200);
        });

        $first = $this->module->serverPassword($this->service);
        $this->assertFalse($first['success']);
        $this->assertFalse((bool) $this->service->refresh()->module_data['linode_password_reboot_pending']);

        // The instance finishes shutting down for the retry, but the customer
        // opted out of the restart, so it stays off.
        $offline = true;
        $second = $this->module->serverPassword($this->service);

        $this->assertTrue($second['success'], $second['message']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/boot'));
        $this->assertSame('offline', $this->service->refresh()->module_data['linode_status']);
    }

    public function test_a_password_reset_waits_while_the_instance_is_busy(): void
    {
        $this->withInstance(status: 'running');
        $this->app['request']->merge(['new_password' => 'Sup3rSecret!', 'new_password_confirmation' => 'Sup3rSecret!']);

        Http::fake(['https://api.linode.com/v4/linode/instances/123' => Http::response(['status' => 'rebooting'], 200)]);

        $result = $this->module->serverPassword($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('INSTANCE_BUSY', $result['error_code']);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/password'));
    }

    public function test_a_password_reset_is_relayed_when_offline(): void
    {
        $this->withInstance(status: 'offline');
        $this->app['request']->merge(['new_password' => 'Sup3rSecret!', 'new_password_confirmation' => 'Sup3rSecret!']);

        Http::fake(function ($request) {
            return str_ends_with($request->url(), '/password')
                ? Http::response([], 200)
                : Http::response(['status' => 'offline'], 200);
        });

        $result = $this->module->serverPassword($this->service);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame('Sup3rSecret!', $this->service->refresh()->password);
    }

    public function test_a_snapshot_says_backups_are_off_instead_of_a_raw_error(): void
    {
        $this->withInstance(status: 'running');

        Http::fake(['https://api.linode.com/v4/linode/instances/123' => Http::response([
            'status' => 'running',
            'backups' => ['enabled' => false],
        ], 200)]);

        $result = $this->module->serverSnapshot($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('BACKUPS_DISABLED', $result['error_code']);
        $this->assertStringContainsString('Backups are not enabled', $result['message']);
    }

    public function test_restoring_uses_the_latest_snapshot(): void
    {
        $this->withInstance(status: 'running');
        $this->service->update(['domain' => 'web01.example.com']);
        $this->app['request']->merge(['confirm' => 'web01.example.com']);

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/backups/55/restore')) {
                return Http::response([], 200);
            }

            if (str_ends_with($request->url(), '/backups')) {
                return Http::response(['snapshot' => ['current' => ['id' => 55, 'created' => '2026-12-01T00:00:00', 'available' => true]]], 200);
            }

            return Http::response([], 200);
        });

        $result = $this->module->serverRestore($this->service);

        $this->assertTrue($result['success'], $result['message']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/backups/55/restore')
            && ($request->data()['linode_id'] ?? 0) === 123
            && ($request->data()['overwrite'] ?? false) === true);
    }

    public function test_a_restore_needs_the_typed_confirmation(): void
    {
        $this->withInstance(status: 'running');
        $this->service->update(['domain' => 'web01.example.com']);
        $this->app['request']->merge(['confirm' => 'wrong']);

        $result = $this->module->serverRestore($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('CONFIRM_MISMATCH', $result['error_code']);
    }

    public function test_a_reinstall_needs_the_typed_confirmation_and_keeps_the_password_private(): void
    {
        $this->withInstance(status: 'running', data: ['linode_image' => 'linode/ubuntu24.04']);
        $this->service->update(['domain' => 'web01.example.com']);

        // A pin from the previous installation must not survive the reinstall.
        $data = $this->service->module_data;
        $data['linode_ssh_host_key'] = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAICQxSgN9O+OCI4aWYgijx4KT4MGKDyY+WAa+/z/WGAAq';
        $this->service->update(['module_data' => $data]);

        // Wrong word: nothing is sent.
        $this->app['request']->merge(['confirm' => 'nope']);
        $result = $this->module->serverRebuild($this->service);
        $this->assertFalse($result['success']);
        $this->assertSame('CONFIRM_MISMATCH', $result['error_code']);
        $this->assertArrayHasKey('linode_ssh_host_key', $this->service->refresh()->module_data);

        $this->app['request']->merge(['confirm' => 'web01.example.com']);
        Http::fake(['https://api.linode.com/v4/linode/instances/123/rebuild' => Http::response([], 200)]);

        $result = $this->module->serverRebuild($this->service);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertNotEmpty($this->service->refresh()->password);
        $this->assertSame('rebuilding', $this->service->module_data['linode_status']);
        $this->assertArrayNotHasKey('linode_ssh_host_key', $this->service->module_data);
        $this->assertStringNotContainsString($this->service->password, $result['message']);
        $messages = app('mailer')->getSymfonyTransport()->messages();
        $this->assertNotEmpty($messages);
        $body = $messages->last()->getOriginalMessage()->getTextBody();
        $this->assertStringContainsString('Reset root password', $body);
        $this->assertStringNotContainsString($this->service->password, $body);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/rebuild')
            && ($request->data()['image'] ?? '') === 'linode/ubuntu24.04'
            && ! empty($request->data()['root_pass']));
    }

    // ─────────────────────────── checkout options ───────────────────────────

    public function test_the_product_page_creates_the_checkout_fields_and_options(): void
    {
        $product = $this->service->product;
        Currency::create(['code' => 'USD', 'prefix' => '$', 'suffix' => '', 'format' => 1, 'rate' => 1, 'is_default' => true]);

        $this->fakeCatalog();

        $this->module->saveProductPanel($product, [
            'linode_section' => '1',
            'order_field_hostname' => '1',
            'order_field_root_password' => '1',
            'order_field_ssh_keys' => '1',
            'order_field_user_data' => '1',
            'order_option_image' => '1',
            'linode_backups_mode' => 'choice',
            'order_backups_price' => '2.50',
            'linode_private_ip_mode' => 'choice',
        ]);

        $fields = CustomField::productFields((int) $product->id)->pluck('field_name')->all();
        foreach (['Hostname', 'Root password', 'SSH public keys', 'Cloud-init user data'] as $name) {
            $this->assertContains($name, $fields);
        }

        $backups = ConfigOption::where('option_name', 'like', 'linode_backups|%')->first();
        $this->assertNotNull($backups);
        $yes = $backups->subs->first(fn ($sub) => str_starts_with((string) $sub->option_name, '1|'));
        $this->assertNotNull($yes);
        // The price is what the operator sells backups for, on every cycle.
        $this->assertSame(2.5, $yes->priceFor('monthly'));
        $this->assertSame(7.5, $yes->priceFor('quarterly'));

        $this->assertNotNull(ConfigOption::where('option_name', 'like', 'linode_private_ip|%')->first());
        $this->assertNotNull(ConfigOption::where('option_name', 'like', 'linode_image|%')->first());

        // All the choices live in one group on the product.
        $this->assertSame(1, ConfigOptionGroup::where('name', 'like', 'Linode order options%')->count());

        // The card shows what already exists.
        $html = $this->module->productPanel($product)->render();
        $this->assertStringContainsString('Customer order form', $html);
        $this->assertStringContainsString('name="order_field_hostname" value="1" checked', $html);
    }

    public function test_unticking_a_checkout_field_removes_it_and_its_answers(): void
    {
        $product = $this->service->product;
        $field = CustomField::create([
            'type' => 'product', 'rel_id' => $product->id, 'field_name' => 'Hostname',
            'field_type' => 'text', 'admin_only' => false, 'required' => false,
        ]);
        CustomFieldValue::create(['field_id' => $field->id, 'rel_id' => $this->service->id, 'value' => 'web01']);

        $this->module->saveProductPanel($product, ['linode_section' => '1']);

        $this->assertFalse(CustomField::productFields((int) $product->id)->where('field_name', 'Hostname')->exists());
        $this->assertDatabaseMissing('custom_field_values', ['field_id' => $field->id]);
    }

    public function test_an_old_prefixed_order_field_is_renamed_to_the_customer_name(): void
    {
        $product = $this->service->product;
        $field = CustomField::create([
            'type' => 'product', 'rel_id' => $product->id, 'field_name' => 'linode_hostname',
            'field_type' => 'text', 'admin_only' => false, 'required' => false,
        ]);

        $this->module->saveProductPanel($product, ['linode_section' => '1', 'order_field_hostname' => '1']);

        $this->assertSame('Hostname', $field->refresh()->field_name);
    }

    public function test_backups_have_one_control_with_three_states(): void
    {
        $product = $this->service->product;
        Currency::create(['code' => 'USD', 'prefix' => '$', 'suffix' => '', 'format' => 1, 'rate' => 1, 'is_default' => true]);
        $this->fakeCatalog();

        // Customer chooses: the option exists, is visible and priced.
        $this->module->saveProductPanel($product, [
            'linode_section' => '1',
            'linode_backups_mode' => 'choice',
            'order_backups_price' => '3.00',
        ]);

        $option = ConfigOption::where('option_name', 'like', 'linode_backups|%')->first();
        $this->assertNotNull($option);
        $this->assertFalse($option->hidden);
        $yes = $option->subs->first(fn ($sub) => str_starts_with((string) $sub->option_name, '1|'));
        $this->assertSame(3.0, $yes?->priceFor('monthly'));

        // On by default: the default applies and the choice is hidden.
        $this->module->saveProductPanel($product, ['linode_section' => '1', 'linode_backups_mode' => 'on']);
        $this->assertSame(1, $product->refresh()->config_options['linode_backups']);
        $this->assertTrue($option->refresh()->hidden);

        // Off: neither.
        $this->module->saveProductPanel($product, ['linode_section' => '1', 'linode_backups_mode' => 'off']);
        $this->assertArrayNotHasKey('linode_backups', $product->refresh()->config_options);
        $this->assertTrue($option->refresh()->hidden);
    }

    public function test_the_product_page_can_offer_and_restrict_regions(): void
    {
        $product = $this->service->product;

        $this->fakeCatalog(regions: ['us-east' => 'Newark, NJ', 'eu-west' => 'London, UK']);

        $this->module->saveProductPanel($product, [
            'linode_section' => '1',
            'order_option_region' => '1',
            'order_regions' => ['us-east', 'eu-west'],
        ]);

        $region = ConfigOption::where('option_name', 'like', 'linode_region|%')->first();
        $this->assertNotNull($region);
        $this->assertSame(
            ['us-east', 'eu-west'],
            $region->subs()->where('hidden', false)->get()->map(fn ($sub) => explode('|', (string) $sub->option_name, 2)[0])->all()
        );

        // Narrowing the list later hides the dropped region; it is not
        // deleted, so services that already bought it keep their record.
        $this->module->saveProductPanel($product, [
            'linode_section' => '1',
            'order_option_region' => '1',
            'order_regions' => ['us-east'],
        ]);

        $this->assertSame(
            ['us-east'],
            $region->fresh()->subs()->where('hidden', false)->get()->map(fn ($sub) => explode('|', (string) $sub->option_name, 2)[0])->all()
        );
        $this->assertSame(2, $region->fresh()->subs()->count());
    }

    public function test_the_store_url_slug_is_edited_from_the_linode_card_and_stays_unique(): void
    {
        $product = $this->service->product;
        $product->update(['slug' => 'vps-1']);

        $this->module->saveProductPanel($product, [
            'linode_section' => '1',
            'product_slug' => 'My Plan URL',
        ]);

        // Sanitized to a URL segment.
        $this->assertSame('my-plan-url', $product->fresh()->slug);

        // A second product cannot take the same segment: it gets a suffix
        // instead of a unique-index error.
        $other = $product->replicate();
        $other->name = 'Other plan';
        $other->slug = 'other-plan';
        $other->save();

        $this->module->saveProductPanel($other, [
            'linode_section' => '1',
            'product_slug' => 'my-plan-url',
        ]);

        $this->assertSame('my-plan-url-2', $other->fresh()->slug);

        // An empty field keeps the current slug.
        $this->module->saveProductPanel($other, ['linode_section' => '1', 'product_slug' => '']);
        $this->assertSame('my-plan-url-2', $other->fresh()->slug);

        // The card shows the field and the URL preview.
        $html = $this->module->productPanel($other)->render();
        $this->assertStringContainsString('name="product_slug"', $html);
        $this->assertStringContainsString('/client/store/configure/my-plan-url-2', $html);
    }

    public function test_inbound_speed_is_saved_as_decimal_gbps_without_reconversion(): void
    {
        $product = $this->service->product;
        $input = ['linode_section' => '1', 'linode_inbound_gbps' => '0.25'];

        $this->assertSame([], $this->module->validateProductPanel($input, $product));
        $this->module->saveProductPanel($product, $input);
        $this->assertSame(0.25, $product->fresh()->config_options['linode_inbound_gbps']);
        $this->assertArrayNotHasKey('linode_inbound_mbps', $product->fresh()->config_options);

        $this->module->saveProductPanel($product, $input);
        $this->assertSame(0.25, $product->fresh()->config_options['linode_inbound_gbps']);
        $this->module->saveProductPanel($product, ['linode_section' => '1', 'linode_inbound_gbps' => '']);
        $this->assertArrayNotHasKey('linode_inbound_gbps', $product->fresh()->config_options);
        $html = $this->module->productPanel($product->fresh())->render();
        $this->assertMatchesRegularExpression('/name="linode_inbound_gbps"[^>]*value=""[^>]*placeholder="40"/', $html);
    }

    public function test_the_region_choice_defaults_to_where_the_plan_can_run(): void
    {
        $product = $this->service->product;

        $this->fakeCatalog(
            regions: ['us-east' => 'Newark, NJ', 'eu-west' => 'London, UK'],
            availability: ['us-east' => true, 'eu-west' => false],
        );

        // Nothing ticked: every region the plan can actually use.
        $this->module->saveProductPanel($product, [
            'linode_section' => '1',
            'order_option_region' => '1',
        ]);

        $region = ConfigOption::where('option_name', 'like', 'linode_region|%')->first();
        $this->assertSame(
            ['us-east'],
            $region->subs()->get()->map(fn ($sub) => explode('|', (string) $sub->option_name, 2)[0])->all()
        );

        // The card tells the admin which regions the plan cannot use, and
        // offers them as checkboxes.
        $html = $this->module->productPanel($product)->render();
        $this->assertStringContainsString('not available for this plan', $html);
        $this->assertStringContainsString('type="checkbox" name="order_regions[]"', $html);
        $this->assertStringContainsString('value="us-east" checked', $html);
    }

    public function test_create_uses_the_customer_order_answers(): void
    {
        $product = $this->service->product;

        $passwordField = CustomField::create([
            'type' => 'product', 'rel_id' => $product->id, 'field_name' => 'linode_root_password',
            'field_type' => 'text', 'admin_only' => false, 'required' => false,
        ]);
        CustomFieldValue::create(['field_id' => $passwordField->id, 'rel_id' => $this->service->id, 'value' => 'CustomerPass123']);

        $keysField = CustomField::create([
            'type' => 'product', 'rel_id' => $product->id, 'field_name' => 'linode_ssh_keys',
            'field_type' => 'textarea', 'admin_only' => false, 'required' => false,
        ]);
        CustomFieldValue::create(['field_id' => $keysField->id, 'rel_id' => $this->service->id, 'value' => 'ssh-ed25519 AAAAC3Nza test@example']);

        $hostnameField = CustomField::create([
            'type' => 'product', 'rel_id' => $product->id, 'field_name' => 'linode_hostname',
            'field_type' => 'text', 'admin_only' => false, 'required' => false,
        ]);
        CustomFieldValue::create(['field_id' => $hostnameField->id, 'rel_id' => $this->service->id, 'value' => 'ordered-host']);

        // What the customer paid for at checkout.
        $group = ConfigOptionGroup::create(['name' => 'Linode choices']);
        foreach (['linode_region' => 'eu-west', 'linode_backups' => '1', 'linode_private_ip' => '1'] as $key => $value) {
            $option = ConfigOption::create(['group_id' => $group->id, 'option_name' => $key.'|Choice', 'option_type' => 'dropdown']);
            $sub = ConfigOptionSub::create(['config_id' => $option->id, 'option_name' => $value.'|Yes']);
            ServiceConfigOption::create([
                'service_id' => $this->service->id, 'config_id' => $option->id,
                'option_id' => $sub->id, 'qty' => 1, 'unit_price' => 0,
            ]);
        }

        Http::fake(['api.linode.com/v4/linode/instances' => Http::response([
            'id' => 77, 'label' => 'ordered-host', 'status' => 'provisioning', 'ipv4' => ['203.0.113.9'],
        ], 200)]);

        $result = $this->module->create($this->service);

        $this->assertTrue($result['success'], $result['message']);

        Http::assertSent(function ($request) {
            $body = $request->data();

            return ($body['root_pass'] ?? '') === 'CustomerPass123'
                && in_array('ssh-ed25519 AAAAC3Nza test@example', $body['authorized_keys'] ?? [], true)
                && ($body['region'] ?? '') === 'eu-west'
                && ($body['backups_enabled'] ?? false) === true
                && ($body['private_ip'] ?? false) === true
                && ($body['label'] ?? '') === 'ordered-host';
        });

        $this->assertSame('CustomerPass123', $this->service->refresh()->password);

        // The plain-text answer is deleted once the password is on the
        // service, encrypted.
        $this->assertDatabaseMissing('custom_field_values', ['field_id' => $passwordField->id, 'rel_id' => $this->service->id]);
    }

    public function test_a_weak_checkout_password_fails_once_and_is_kept_for_the_fix(): void
    {
        $product = $this->service->product;
        $field = CustomField::create([
            'type' => 'product', 'rel_id' => $product->id, 'field_name' => 'linode_root_password',
            'field_type' => 'text', 'admin_only' => false, 'required' => false,
        ]);
        CustomFieldValue::create(['field_id' => $field->id, 'rel_id' => $this->service->id, 'value' => 'short']);

        $result = $this->module->create($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('WEAK_PASSWORD', $result['error_code']);
        $this->assertFalse($result['retryable']);

        // Kept so staff can read what the customer asked for.
        $this->assertDatabaseHas('custom_field_values', ['field_id' => $field->id, 'rel_id' => $this->service->id]);
    }

    public function test_the_reinstall_form_lists_the_catalog_images(): void
    {
        $this->withInstance(status: 'running', data: ['linode_image' => 'linode/ubuntu24.04']);

        $this->fakeCatalog(['linode/ubuntu24.04' => 'Ubuntu 24.04', 'linode/debian12' => 'Debian 12']);
        $this->seedCardCatalog([], ['linode/ubuntu24.04' => 'Ubuntu 24.04', 'linode/debian12' => 'Debian 12']);

        $html = $this->renderClient('reinstall');

        $this->assertStringContainsString('<select name="image"', $html);
        // The provider's image ids are not in the HTML the customer sees.
        $this->assertStringNotContainsString('linode/', $html);
        // OS cards: one per family, the installed image's card active with
        // its version select enabled.
        $this->assertStringContainsString('data-os-picker', $html);
        $this->assertMatchesRegularExpression('/data-os-card="ubuntu"[^>]*data-active="true"/', $html);
        $this->assertMatchesRegularExpression('/data-os-card="debian"(?![^>]*data-active)[^>]*>/', $html);
        $this->assertStringContainsString('data-os="ubuntu"', $html);
        $this->assertStringContainsString('data-os="debian"', $html);
        $this->assertMatchesRegularExpression('/data-os-versions="ubuntu"[^>]*>/', $html);
        $this->assertMatchesRegularExpression('/data-os-versions="debian"[^>]*disabled/', $html);
        $this->assertMatchesRegularExpression('/<option value="i[0-9a-f]+"[^>]*>12<\/option>/', $html);
        // The OS mark is a real logo, not a letter.
        $this->assertMatchesRegularExpression('/vps-os-icon[^>]*>\s*<svg/', $html);
    }

    public function test_the_reinstall_groups_images_by_os_and_sorts_versions_newest_first(): void
    {
        $this->withInstance(status: 'running', data: ['linode_image' => 'linode/ubuntu24.04']);

        $catalog = [
            'linode/ubuntu24.04' => 'Ubuntu 24.04',
            'linode/ubuntu22.04' => 'Ubuntu 22.04',
            'linode/debian12' => 'Debian 12',
        ];
        $this->fakeCatalog($catalog);
        $this->seedCardCatalog([], $catalog);

        $html = $this->renderClient('reinstall');

        // One Ubuntu tile, not one per version.
        $this->assertSame(1, substr_count($html, 'data-os="ubuntu"'));
        // Newest version first.
        $this->assertLessThan(strpos($html, '>22.04<'), strpos($html, '>24.04<'));
    }

    public function test_opensuse_drops_the_leap_word_and_keeps_its_logo(): void
    {
        $this->withInstance(status: 'running', data: ['linode_image' => 'linode/opensuse16.0']);
        $this->seedCardCatalog([], ['linode/opensuse16.0' => 'openSUSE Leap 16.0']);

        $html = $this->renderClient('reinstall');

        $this->assertStringContainsString('>openSUSE<', $html);
        $this->assertStringNotContainsString('openSUSE Leap', $html);
        // The logo still resolves (its key follows the short name).
        $this->assertMatchesRegularExpression('/style="color:#73BA25"\s*>\s*<svg/', $html);
    }

    public function test_store_cards_only_publish_plan_limits_and_offered_regions(): void
    {
        $product = $this->service->product;
        $product->group->update(['hidden' => false]);
        $group = ConfigOptionGroup::create(['name' => 'VPS locations']);
        $product->configOptionGroups()->attach($group->id);
        $region = ConfigOption::create(['group_id' => $group->id, 'option_name' => 'linode_region|Region', 'option_type' => 'dropdown']);
        ConfigOptionSub::create(['config_id' => $region->id, 'option_name' => 'ca-central|Toronto, CA (ca-central)']);
        ConfigOptionSub::create(['config_id' => $region->id, 'option_name' => 'hidden|Unavailable', 'hidden' => true]);
        Http::fake(['*/linode/types*' => Http::response(['data' => [[
            'id' => 'g6-standard-2', 'vcpus' => 2, 'memory' => 4096, 'disk' => 81920,
            'transfer' => 4000, 'network_out' => 4000, 'price' => ['monthly' => 99],
        ]]])]);
        $url = route('client.store.configure', $product, false);
        $cards = \Modules\Servers\Linode\StorePlans::cards();
        $this->assertSame([
            '4 GB RAM', '2 vCPUs', '80 GB SSD storage', '4 TB monthly transfer',
            '40 Gbps inbound', '4 Gbps outbound',
        ], array_column($cards[$url]['rows'], 1));
        $html = view()->file(dirname(__DIR__).'/resources/views/store-plans.blade.php', compact('cards'))->render();
        $this->assertStringContainsString('pn-res', $html);
        $this->assertStringNotContainsString('g6-standard-2', $html);
        $this->assertStringNotContainsString('Unavailable', $html);
        $product->update(['config_options' => ['package_name' => 'g6-standard-2', 'linode_inbound_mbps' => 5000]]);
        $this->assertContains('5 Gbps inbound', array_column(\Modules\Servers\Linode\StorePlans::cards()[$url]['rows'], 1));
        // The one known legacy value was entered as Gbps; every other old
        // value remains Mbps, including fractional-Gbps display values.
        $product->update(['config_options' => ['package_name' => 'g6-standard-2', 'linode_inbound_mbps' => 40]]);
        $this->assertContains('40 Gbps inbound', array_column(\Modules\Servers\Linode\StorePlans::cards()[$url]['rows'], 1));
        $product->update(['config_options' => ['package_name' => 'g6-standard-2', 'linode_inbound_mbps' => 40000]]);
        $this->assertContains('40 Gbps inbound', array_column(\Modules\Servers\Linode\StorePlans::cards()[$url]['rows'], 1));
        $product->update(['config_options' => ['package_name' => 'g6-standard-2', 'linode_inbound_mbps' => 500]]);
        $this->assertContains('0.5 Gbps inbound', array_column(\Modules\Servers\Linode\StorePlans::cards()[$url]['rows'], 1));
        $product->update(['config_options' => ['package_name' => 'g6-standard-2', 'linode_inbound_gbps' => 0.25]]);
        $this->assertContains('0.25 Gbps inbound', array_column(\Modules\Servers\Linode\StorePlans::cards()[$url]['rows'], 1));
        foreach (['linode_backups|Backups', 'linode_private_ip|Private IPv4'] as $key) {
            $feature = ConfigOption::create(['group_id' => $group->id, 'option_name' => $key, 'option_type' => 'dropdown']);
            ConfigOptionSub::create(['config_id' => $feature->id, 'option_name' => '0|Disabled']);
            ConfigOptionSub::create(['config_id' => $feature->id, 'option_name' => '1|Enabled']);
        }
        $rows = \Modules\Servers\Linode\StorePlans::cards()[$url]['rows'];
        $this->assertSame(['Backups', 'Private IPv4'], array_column($rows, 2));
        $this->assertSame(['Disabled', 'Enabled'], array_values($rows[6][1]));
        $html = view()->file(dirname(__DIR__).'/resources/views/store-plans.blade.php', ['cards' => \Modules\Servers\Linode\StorePlans::cards()])->render();
        $this->assertStringNotContainsString('vps_region', $html);
        $this->assertStringNotContainsString('Choose location', $html);
        $this->assertStringNotContainsString('Toronto, CA', $html);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => !$request->hasHeader('Authorization'));
        $product->update(['hidden' => true]);
        $this->assertSame([], \Modules\Servers\Linode\StorePlans::cards());
    }

    public function test_a_failed_store_catalogue_is_not_cached_as_success(): void
    {
        $product = $this->service->product;
        $product->group->update(['hidden' => false]);
        $product->update(['config_options' => ['package_name' => 'g6-standard-2']]);

        Http::fake(['*/linode/types*' => Http::sequence()
            ->push([], 500)
            ->push(['data' => [[
                'id' => 'g6-standard-2', 'vcpus' => 2, 'memory' => 4096, 'disk' => 81920, 'transfer' => 4000,
            ]]], 200),
        ]);

        // The failure is not stored for ten minutes: the next request asks
        // again and gets the real catalogue.
        \Modules\Servers\Linode\StorePlans::cards();
        $cards = \Modules\Servers\Linode\StorePlans::cards();

        $url = route('client.store.configure', $product, false);
        $this->assertContains('4 GB RAM', array_column($cards[$url]['rows'], 1));
    }

    public function test_a_cold_store_catalogue_uses_last_good_specs_while_the_lock_is_held(): void
    {
        $product = $this->service->product;
        $product->group->update(['hidden' => false]);
        $product->update(['config_options' => ['package_name' => 'g6-standard-2']]);

        Cache::put('linode_store_last_specs_v1', ['g6-standard-2' => ['memory' => 4096]], now()->addDays(7));

        $lock = Cache::lock('linode_store_specs_v1_lock', 10);
        $this->assertTrue($lock->get());

        Http::fake();

        try {
            $cards = \Modules\Servers\Linode\StorePlans::cards();
            Http::assertNothingSent();
            $this->assertContains('4 GB RAM', array_column($cards[route('client.store.configure', $product, false)]['rows'], 1));
        } finally {
            $lock->release();
        }
    }

    public function test_checkout_wizard_only_enhances_linodes_on_the_configure_route(): void
    {
        require dirname(__DIR__).'/hooks.php';
        $request = \Illuminate\Http\Request::create('/client/store/configure/example');
        $route = new \Illuminate\Routing\Route('GET', 'client/store/configure/{product}', fn () => '');
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $this->app->instance('request', $request);

        $product = $this->service->product;
        $route->setParameter('product', $product);
        $html = hook_output('ClientAreaHeadOutput');
        $this->assertStringContainsString('Configuration steps', $html);
        $this->assertStringContainsString('linode-os-cards', $html);
        $this->assertStringContainsString('data-linode-region-map', $html);
        // Provider region codes stay internal (mapping/search); clients only
        // see city names in the list, marker controls and announcements.
        $this->assertStringContainsString('data-ln-rm-search', $html);
        $this->assertStringNotContainsString('ln-rm-opt-code', $html);
        $this->assertStringNotContainsString('data-ln-rm-selected-code', $html);
        $this->assertStringNotContainsString('data-region-code', $html);
        $this->assertStringContainsString('stripSummaryCode', $html);
        $this->assertStringContainsString('City or country', $html);
        // Cluster hover labels carry only the count, never a continent name.
        $this->assertStringContainsString("return count + ' locations';", $html);
        $this->assertStringNotContainsString("area + ' \\u00b7 ' + count", $html);
        // The world SVG must be inlined by the view itself. Compiled Blade runs
        // from storage/framework/views, so a __DIR__ asset lookup would omit it
        // and leave the picker without a map.
        $this->assertStringContainsString('<svg class="ln-rm-svg"', $html);
        $this->assertStringContainsString('class="ln-rm-land"', $html);
        $this->assertSame(1, substr_count($html, 'class="ln-rm-land"'));
        // The map view comes after the wizard so it sees the preselected region.
        $this->assertGreaterThan(
            strrpos($html, "form.classList.add('ln-setup')"),
            strpos($html, 'data-linode-region-map')
        );

        $product->server_type = 'other';
        $html = hook_output('ClientAreaHeadOutput');
        $this->assertStringNotContainsString('Configuration steps', $html);
        $this->assertStringNotContainsString('linode-os-cards', $html);
        $this->assertStringNotContainsString('data-linode-region-map', $html);
    }

    public function test_the_upgrade_page_hides_region_and_operating_system_options(): void
    {
        require dirname(__DIR__).'/hooks.php';

        $group = ConfigOptionGroup::create(['name' => 'Upgrade choices']);
        $region = ConfigOption::create(['group_id' => $group->id, 'option_name' => 'linode_region|Region', 'option_type' => 'dropdown']);
        $image = ConfigOption::create(['group_id' => $group->id, 'option_name' => 'linode_image|Operating system', 'option_type' => 'dropdown']);
        $customBackups = ConfigOption::create(['group_id' => $group->id, 'option_name' => 'linode_backups|Add-on A', 'option_type' => 'dropdown']);
        $customPrivate = ConfigOption::create(['group_id' => $group->id, 'option_name' => 'linode_private_ip|Add-on B', 'option_type' => 'dropdown']);

        $this->app->instance('request', \Illuminate\Http\Request::create('/client/services/'.$this->service->id.'/upgrade'));
        $html = hook_output('ClientAreaHeadOutput');

        foreach ([$region->id, $image->id] as $id) {
            $this->assertStringContainsString('#uopt-'.$id, $html);
            $this->assertStringContainsString('#popt-'.$id, $html);
            $this->assertStringContainsString(':has(#uopt-'.$id.')', $html);
            $this->assertStringContainsString(':has(#popt-'.$id.')', $html);
        }

        // The data-loss acknowledgement core has no control for.
        $this->assertStringContainsString('linode_confirm_loss', $html);
        $this->assertStringContainsString('new_product_id', $html);
        // Select-only option forms post config_options through <select>, so
        // the form match must not be limited to <input> controls.
        $this->assertStringContainsString('[name="new_product_id"], [name^="config_options["]', $html);
        // The acknowledgement must be inserted into the owning form (the
        // option form's submit button is a direct child of the form).
        $this->assertStringContainsString('form.insertBefore(label, anchor)', $html);
        $this->assertStringNotContainsString('submit.parentNode.parentNode.insertBefore', $html);
        // Ticking the acknowledgement may only unlock radios blocked by a
        // data loss; a region mismatch stays disabled.
        $this->assertStringContainsString('lossBlocked', $html);
        $this->assertStringContainsString('Region mismatch', $html);
        // Custom-labelled backup/private-IP options are found by their actual
        // option ids in config_options controls, not only by English text.
        $lossIds = ConfigOption::query()
            ->where(fn ($query) => $query
                ->where('option_name', 'like', 'linode_backups|%')
                ->orWhere('option_name', 'like', 'linode_private_ip|%'))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
        $this->assertStringContainsString('var lossOptionIds = '.json_encode($lossIds, JSON_UNESCAPED_SLASHES).';', $html);
        $this->assertStringContainsString('config_options[', $html);
        $this->assertStringContainsString('hasLossControl', $html);
        $this->assertContains((int) $customBackups->id, $lossIds);
        $this->assertContains((int) $customPrivate->id, $lossIds);

        // Only the upgrade page: the ordinary service page is left alone.
        $this->app->instance('request', \Illuminate\Http\Request::create('/client/services/'.$this->service->id));
        $this->assertStringNotContainsString('#uopt-'.$region->id, hook_output('ClientAreaHeadOutput'));
    }

    public function test_the_upgrade_hook_binds_consent_to_the_accepted_upgrade_only(): void
    {
        require dirname(__DIR__).'/hooks.php';
        app(\App\Services\Module\ModuleRegistry::class)->registerServer('linode', LinodeModule::class);

        $this->withInstance(status: 'running', data: ['linode_backups_enabled' => true]);
        $target = Product::factory()->create([
            'server_type' => 'linode',
            'config_options' => ['package_name' => 'g6-standard-2'],
        ]);

        $post = \Illuminate\Http\Request::create(
            '/client/services/'.$this->service->id.'/upgrade',
            'POST',
            ['linode_confirm_loss' => 1]
        );
        $this->app->instance('request', $post);

        $upgrade = Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'product',
            'rel_id' => $this->service->id,
            'original_value' => (string) $this->service->product_id,
            'new_value' => (string) $target->id,
            'amount' => 5.0,
            'status' => 'pending',
        ]);

        $entry = $this->service->refresh()->module_data['linode_loss_consents'][0] ?? null;
        $this->assertIsArray($entry);
        $this->assertSame($upgrade->id, $entry['upgrade_id']);
        $this->assertTrue($entry['backups']);
    }

    public function test_the_admin_service_edit_form_gets_the_linode_loss_acknowledgement_only_for_active_linode_services(): void
    {
        require dirname(__DIR__).'/hooks.php';

        $requestFor = function (string $path, Service $service) {
            $request = \Illuminate\Http\Request::create($path, 'GET');
            $route = new \Illuminate\Routing\Route('GET', 'admin/services/{service}', fn () => '');
            $route->bind($request);
            $route->setParameter('service', $service);
            $request->setRouteResolver(fn () => $route);

            return $request;
        };

        // The setUp service is pending, so admin update() does not call the
        // module's changePackage() path yet.
        $this->app->instance('request', $requestFor('/admin/services/'.$this->service->id, $this->service));
        $this->assertStringNotContainsString('linode_confirm_loss', hook_output('AdminAreaFooterOutput'));

        // Active Linode service with an active server and product: inject the
        // acknowledgement into the edit form only (POST + _method PUT +
        // product_id select).
        $this->service->forceFill(['status' => 'active'])->save();
        $this->service->refresh();
        $this->app->instance('request', $requestFor('/admin/services/'.$this->service->id, $this->service));
        $html = hook_output('AdminAreaFooterOutput');

        $this->assertStringContainsString('linode_confirm_loss', $html);
        $this->assertStringContainsString('select[name="product_id"]', $html);
        $this->assertStringContainsString('input[name="_method"]', $html);
        $this->assertStringContainsString('Only required when this change removes Backups or the Private IPv4 address', $html);
        $this->assertStringContainsString('form.insertBefore(label, submit)', $html);

        // Non-Linode services are untouched.
        $otherProduct = Product::factory()->create(['server_type' => 'custom']);
        $otherServer = Server::factory()->create(['type' => 'custom', 'active' => true, 'disabled' => false]);
        $otherService = Service::factory()->create([
            'client_id' => $this->service->client_id,
            'product_id' => $otherProduct->id,
            'server_id' => $otherServer->id,
            'status' => 'active',
        ]);
        $this->app->instance('request', $requestFor('/admin/services/'.$otherService->id, $otherService));
        $this->assertStringNotContainsString('linode_confirm_loss', hook_output('AdminAreaFooterOutput'));

        // An inactive server is not an active Linode change target either.
        $inactiveServer = Server::factory()->create(['type' => 'linode', 'active' => false, 'disabled' => false]);
        $linodeProduct = Product::factory()->create(['server_type' => 'linode']);
        $inactiveService = Service::factory()->create([
            'client_id' => $this->service->client_id,
            'product_id' => $linodeProduct->id,
            'server_id' => $inactiveServer->id,
            'status' => 'active',
        ]);
        $this->app->instance('request', $requestFor('/admin/services/'.$inactiveService->id, $inactiveService));
        $this->assertStringNotContainsString('linode_confirm_loss', hook_output('AdminAreaFooterOutput'));
    }

    public function test_checkout_wizard_protects_vps_details_and_excludes_domain_purchase_controls(): void
    {
        $html = view()->file(dirname(__DIR__).'/resources/views/checkout-wizard.blade.php')->render();

        $this->assertStringContainsString('[name="domain_option"]', $html);
        $this->assertStringContainsString('control.disabled = true', $html);
        $this->assertStringContainsString("input.type = 'password'", $html);
        $this->assertStringContainsString('aria-pressed', $html);
        $this->assertStringContainsString('SSH public keys', $html);
        $this->assertStringContainsString('Cloud-init user data', $html);
        $this->assertStringContainsString('hostnameValue.textContent', $html);
        $this->assertStringNotContainsString("element('span', '', 'Domain')", $html);
        $this->assertStringNotContainsString('value.textContent = domain', $html);
    }

    public function test_the_checkout_view_shows_order_field_descriptions(): void
    {
        $html = view()->file(
            dirname(__DIR__).'/resources/views/checkout-os-cards.blade.php',
            ['logos' => [], 'fieldHints' => [7 => 'The name given to the instance.']]
        )->render();

        $this->assertStringContainsString('linode-field-hint', $html);
        $this->assertStringContainsString('The name given to the instance.', $html);
    }

    public function test_checkout_os_versions_are_selectable_before_activating_the_card(): void
    {
        $html = view()->file(
            dirname(__DIR__).'/resources/views/checkout-os-cards.blade.php',
            ['logos' => [], 'fieldHints' => []]
        )->render();

        $this->assertStringNotContainsString('.disabled = ! on', $html);
        $this->assertStringContainsString("versions.addEventListener('pointerdown'", $html);
        $this->assertStringContainsString("versions.addEventListener('change', choose)", $html);
        $this->assertStringContainsString('option.selected = version.value === select.value', $html);
        $this->assertStringContainsString('select.value = versions.value', $html);
    }

    public function test_the_checkout_os_source_select_stays_visually_hidden_against_form_and_theme_overrides(): void
    {
        $html = view()->file(
            dirname(__DIR__).'/resources/views/checkout-os-cards.blade.php',
            ['logos' => [], 'fieldHints' => []]
        )->render();

        $this->assertStringContainsString(
            '.linode-os-original{position:absolute!important;width:1px!important;height:1px!important;padding:0!important;margin:-1px!important;overflow:hidden!important;clip:rect(0 0 0 0)!important;clip-path:inset(50%)!important;white-space:nowrap!important;border:0!important}',
            $html
        );
    }

    public function test_without_a_catalog_the_reinstall_offers_only_the_recorded_image(): void
    {
        $this->withInstance(status: 'running', data: ['linode_image' => 'linode/ubuntu24.04']);

        Http::fake(['api.linode.com/v4/*' => Http::response([], 500)]);

        $html = $this->renderClient('reinstall');

        // The recorded image is still selectable (resolved server-side), but
        // its provider id is never in the HTML.
        $this->assertMatchesRegularExpression('/<option value="i[0-9a-f]+" selected>ubuntu24\.04<\/option>/', $html);
        $this->assertStringNotContainsString('linode/ubuntu24.04', $html);
    }

    public function test_a_reinstall_resolves_the_opaque_image_token(): void
    {
        $this->withInstance(status: 'running', data: ['linode_image' => 'linode/ubuntu24.04']);
        $this->service->update(['domain' => 'web01.example.com']);

        $this->fakeCatalog(['linode/ubuntu24.04' => 'Ubuntu 24.04', 'linode/debian12' => 'Debian 12']);
        $this->seedCardCatalog([], ['linode/ubuntu24.04' => 'Ubuntu 24.04', 'linode/debian12' => 'Debian 12']);

        $html = $this->renderClient('reinstall');
        preg_match('/data-os-versions="debian"[^>]*>\s*<option value="(i[0-9a-f]+)"/', $html, $match);
        $this->assertNotEmpty($match[1] ?? '');

        $this->app['request']->merge(['confirm' => 'web01.example.com', 'image' => $match[1]]);
        Http::fake(['https://api.linode.com/v4/linode/instances/123/rebuild' => Http::response([], 200)]);

        $result = $this->module->serverRebuild($this->service);

        $this->assertTrue($result['success'], $result['message']);
        // The customer sees the OS name, never the provider's image id.
        $this->assertStringContainsString('Debian 12', $result['message']);
        $this->assertStringNotContainsString('linode/', $result['message']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/rebuild')
            && ($request->data()['image'] ?? '') === 'linode/debian12');
    }

    public function test_an_unknown_image_token_is_refused(): void
    {
        $this->withInstance(status: 'running', data: ['linode_image' => 'linode/ubuntu24.04']);
        $this->service->update(['domain' => 'web01.example.com']);
        $this->app['request']->merge(['confirm' => 'web01.example.com', 'image' => 'ideadbeefdeadbeef']);

        $result = $this->module->serverRebuild($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('INVALID_IMAGE', $result['error_code']);
    }

    public function test_a_direct_reinstall_image_id_must_be_allowed_by_the_product(): void
    {
        $this->withInstance(status: 'running', data: ['linode_image' => 'linode/ubuntu24.04']);
        $this->service->product->update(['config_options' => [
            'linode_images' => ['linode/ubuntu24.04'],
        ]]);
        $this->app['request']->merge([
            'confirm' => 'web01.example.com',
            'image' => 'private/customer-image',
        ]);

        $result = $this->module->serverRebuild($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('INVALID_IMAGE', $result['error_code']);
        Http::assertNothingSent();
    }

    public function test_the_accounts_private_images_are_never_offered_or_reinstalled(): void
    {
        $this->withInstance(status: 'running', data: ['linode_image' => 'private/customer-image']);
        $this->fakeCatalog([
            'linode/ubuntu24.04' => 'Ubuntu 24.04',
            'private/customer-image' => ['label' => 'someone-elses-disk', 'is_public' => false],
        ]);
        // Even a stale cached catalog that still lists it must not leak it.
        $this->seedCardCatalog([], [
            'linode/ubuntu24.04' => 'Ubuntu 24.04',
            'private/customer-image' => 'someone-elses-disk',
        ]);

        $html = $this->renderClient('reinstall');

        $this->assertStringNotContainsString('someone-elses-disk', $html);
        $this->assertStringNotContainsString('Custom images', $html);

        $this->app['request']->merge([
            'confirm' => 'web01.example.com',
            'image' => 'private/customer-image',
        ]);

        $result = $this->module->serverRebuild($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('INVALID_IMAGE', $result['error_code']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'rebuild'));
    }

    public function test_the_recorded_image_remains_available_when_removed_from_the_allow_list(): void
    {
        $this->withInstance(status: 'running', data: ['linode_image' => 'linode/ubuntu24.04']);
        $this->service->update(['domain' => 'web01.example.com']);
        $this->service->product->update(['config_options' => [
            'linode_images' => ['linode/debian12'],
        ]]);
        $this->app['request']->merge([
            'confirm' => 'web01.example.com',
            'image' => 'linode/ubuntu24.04',
        ]);
        Http::fake(['api.linode.com/v4/linode/instances/123/rebuild' => Http::response([], 200)]);

        $result = $this->module->serverRebuild($this->service);

        $this->assertTrue($result['success'], $result['message']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/rebuild')
            && ($request->data()['image'] ?? '') === 'linode/ubuntu24.04');
    }

    public function test_the_customer_card_carries_the_brand_and_no_provider_text(): void
    {
        $this->server->update(['settings' => array_merge((array) $this->server->settings, ['brand_name' => 'Acme Cloud'])]);
        $this->withInstance(status: 'running', data: [
            'linode_label' => 'web01',
            'linode_ipv4' => '203.0.113.42',
            'linode_region' => 'us-east',
            'linode_type' => 'g6-nanode-1',
            'linode_image' => 'linode/ubuntu24.04',
        ]);

        $this->fakeCatalog(['linode/ubuntu24.04' => 'Ubuntu 24.04'], ['us-east' => 'Newark, NJ']);
        $this->seedCardCatalog(['us-east' => 'Newark, NJ'], ['linode/ubuntu24.04' => 'Ubuntu 24.04']);

        $html = $this->renderClient();

        $this->assertStringContainsString('Acme Cloud server', $html);
        $this->assertStringContainsString('Ubuntu 24.04', $html);
        $this->assertStringContainsString('Newark, NJ', $html);
        // Nothing names the provider, not even a form URL.
        $this->assertDoesNotMatchRegularExpression('/linode/i', $html);

        // The addresses are on the access page, also provider-free.
        $access = $this->renderClient('access');
        $this->assertStringContainsString('203.0.113.42', $access);
        $this->assertDoesNotMatchRegularExpression('/linode/i', $access);
    }

    // ─────────────────────────── operating system curation ───────────────────────────

    public function test_deprecated_and_kubernetes_images_are_not_offered(): void
    {
        $product = $this->service->product;

        $this->fakeCatalog([
            'linode/ubuntu24.04' => 'Ubuntu 24.04',
            'linode/ubuntu20.04' => ['label' => 'Ubuntu 20.04 (deprecated)', 'deprecated' => true],
            'linode/k8s-1-34' => ['label' => 'Kubernetes 1.34.12 on Debian 13'],
            'linode/ubuntu24.04-lke' => ['label' => 'Ubuntu 24.04 for LKE'],
            'private/my-image' => ['label' => 'My own image', 'is_public' => false],
        ]);

        $this->module->saveProductPanel($product, ['linode_section' => '1', 'order_option_image' => '1']);

        $image = ConfigOption::where('option_name', 'like', 'linode_image|%')->first();
        $offered = $image->subs()->pluck('option_name')->map(fn ($name) => explode('|', (string) $name, 2)[0])->all();

        $this->assertContains('linode/ubuntu24.04', $offered);
        // The account's own images are never offered to customers.
        $this->assertNotContains('private/my-image', $offered);
        $this->assertNotContains('linode/ubuntu20.04', $offered);
        $this->assertNotContains('linode/k8s-1-34', $offered);
        $this->assertNotContains('linode/ubuntu24.04-lke', $offered);
    }

    public function test_the_admin_can_restrict_the_operating_systems(): void
    {
        $product = $this->service->product;

        $this->fakeCatalog(['linode/ubuntu24.04' => 'Ubuntu 24.04', 'linode/debian12' => 'Debian 12']);

        $this->module->saveProductPanel($product, [
            'linode_section' => '1',
            'order_images' => ['linode/ubuntu24.04'],
            'order_option_image' => '1',
        ]);

        $image = ConfigOption::where('option_name', 'like', 'linode_image|%')->first();
        $this->assertSame(
            ['linode/ubuntu24.04'],
            $image->subs()->get()->map(fn ($sub) => explode('|', (string) $sub->option_name, 2)[0])->all()
        );

        // The customer's reinstall picker follows the same list.
        $this->withInstance(status: 'running', data: ['linode_image' => 'linode/ubuntu24.04']);
        $this->seedCardCatalog([], ['linode/ubuntu24.04' => 'Ubuntu 24.04', 'linode/debian12' => 'Debian 12']);
        $html = $this->renderClient('reinstall');
        $this->assertStringContainsString('data-os="ubuntu"', $html);
        $this->assertStringContainsString('>24.04<', $html);
        $this->assertStringNotContainsString('data-os="debian"', $html);
    }

    public function test_a_deprecated_allowed_image_is_dropped_when_saving(): void
    {
        $product = $this->service->product;

        $this->fakeCatalog([
            'linode/ubuntu24.04' => 'Ubuntu 24.04',
            'linode/ubuntu20.04' => ['label' => 'Ubuntu 20.04 (deprecated)', 'deprecated' => true],
        ]);

        $this->module->saveProductPanel($product, [
            'linode_section' => '1',
            'order_images' => ['linode/ubuntu24.04', 'linode/ubuntu20.04'],
        ]);

        $this->assertSame(['linode/ubuntu24.04'], $product->refresh()->config_options['linode_images']);
    }

    // ─────────────────────────── instance tag ───────────────────────────

    public function test_the_instance_tag_prefix_is_configurable(): void
    {
        $this->server->update(['settings' => array_merge((array) $this->server->settings, ['tag_prefix' => ' acme '])]);

        Http::fake(['api.linode.com/v4/linode/instances' => Http::response(['id' => 90, 'status' => 'provisioning'], 200)]);

        $this->assertTrue($this->module->create($this->service)['success']);

        Http::assertSent(fn ($request) => ($request->data()['tags'] ?? []) === ['acme-'.$this->service->id]);
    }

    // ─────────────────────────── card details ───────────────────────────

    public function test_the_card_shows_specs_not_the_plan_name_or_price(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_label' => 'web01',
            'linode_ipv4' => '203.0.113.42',
            'linode_image' => 'linode/ubuntu24.04-lke',
            'linode_specs' => ['memory' => 1024, 'vcpus' => 1, 'disk' => 25600],
        ]);

        $this->fakeCatalog(['linode/ubuntu24.04' => 'Ubuntu 24.04 for LKE']);

        $html = (string) $this->module->clientAreaPanel($this->service);

        $this->assertStringContainsString('Specs', $html);
        $this->assertStringContainsString('1 vCPU · 1 GB RAM · 25 GB disk', $html);

        // No plan name, price or managed-service wording.
        $this->assertStringNotContainsString('Nanode', $html);
        $this->assertStringNotContainsString('$5.00', $html);
        $this->assertStringNotContainsString('for LKE', $html);

        // An SSH command the customer can copy, on the access page.
        $access = $this->renderClient('access');
        $this->assertStringContainsString('ssh root@203.0.113.42', $access);
        $this->assertStringContainsString('pnlcsCopy', $access);

        // PNLCS's own grid, not a custom layout.
        $this->assertStringContainsString('sv-g2', $html);
    }

    public function test_the_access_page_shows_the_private_ipv4_when_assigned(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_ipv4' => '203.0.113.42',
            'linode_private_ipv4' => '192.168.130.10',
        ]);

        $access = $this->renderClient('access');

        $this->assertStringContainsString('Private IPv4', $access);
        $this->assertStringContainsString('192.168.130.10', $access);
    }

    public function test_the_access_page_omits_the_private_ipv4_row_when_none_is_assigned(): void
    {
        $this->withInstance(status: 'running', data: ['linode_ipv4' => '203.0.113.42']);

        $access = $this->renderClient('access');

        $this->assertStringNotContainsString('Private IPv4', $access);
    }

    public function test_the_staff_card_shows_the_private_ipv4(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_ipv4' => '203.0.113.42',
            'linode_private_ipv4' => '192.168.130.10',
        ]);

        $html = (string) $this->module->adminAreaPanel($this->service);

        $this->assertStringContainsString('Private IPv4', $html);
        $this->assertStringContainsString('192.168.130.10', $html);
    }

    public function test_the_activity_and_snapshot_details_come_from_the_api(): void
    {
        $this->withInstance(status: 'running');

        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, '/account/events')) {
                return Http::response(['data' => [
                    ['action' => 'linode_boot', 'status' => 'finished', 'created' => '2026-12-10T10:00:00', 'entity' => ['type' => 'linode', 'id' => 123]],
                    ['action' => 'linode_reboot', 'status' => 'failed', 'created' => '2026-12-10T11:00:00', 'entity' => ['type' => 'linode', 'id' => 123]],
                    // Another customer's instance is not shown.
                    ['action' => 'linode_shutdown', 'status' => 'finished', 'created' => '2026-12-10T12:00:00', 'entity' => ['type' => 'linode', 'id' => 999]],
                ], 'page' => 1, 'pages' => 1], 200);
            }

            if (str_ends_with($url, '/backups')) {
                return Http::response([
                    'automatic' => [
                        ['id' => 9, 'type' => 'auto', 'created' => '2026-12-09T03:00:00', 'finished' => '2026-12-09T03:05:00', 'available' => true, 'status' => 'successful'],
                        ['id' => 8, 'type' => 'auto', 'created' => '2026-12-08T03:00:00', 'finished' => '2026-12-08T03:05:00', 'available' => false, 'status' => 'successful'],
                    ],
                    'snapshot' => [
                        'current' => ['id' => 5, 'label' => 'gvps-20261210-1000', 'created' => '2026-12-10T10:00:00', 'available' => true],
                        'in_progress' => null,
                    ],
                ], 200);
            }

            if (str_ends_with($url, '/ips')) {
                return Http::response(['ipv4' => ['public' => []], 'ipv6' => ['ranges' => []]], 200);
            }

            return Http::response(['id' => 123, 'status' => 'running', 'label' => 'web01', 'ipv4' => ['203.0.113.42']], 200);
        });

        // The scheduled refresh warms what the card reads...
        $this->assertTrue($this->module->serverRefresh($this->service)['success']);

        // ...and the card only reads it: the activity is a button, not a call.
        $main = $this->renderClient();
        $this->assertStringContainsString('Recent activity', $main);
        $this->assertStringNotContainsString('Server boot', $main);

        $activity = $this->renderClient('activity');
        $this->assertStringContainsString('Server boot', $activity);
        // A failed action is marked; a finished one is not.
        $this->assertStringContainsString('Server reboot', $activity);
        $this->assertStringContainsString('Failed', $activity);
        // The other instance's shutdown event is not shown.
        $this->assertStringNotContainsString('Server shutdown', $activity);

        $snapshots = $this->renderClient('snapshots');
        // Every backup on file, not only the manual snapshot: automatic
        // ones too (each with its date), the non-restorable one marked.
        $this->assertStringContainsString('gvps-20261210-1000', $snapshots);
        $this->assertStringContainsString('Automatic backup', $snapshots);
        $this->assertStringContainsString('2026-12-09 03:00', $snapshots);
        $this->assertStringContainsString('2026-12-08 03:00', $snapshots);
        $this->assertStringContainsString('not restorable', $snapshots);
        // Only the available backups can be chosen for a restore.
        $this->assertStringContainsString('<option value="9"', $snapshots);
        $this->assertStringContainsString('<option value="5"', $snapshots);
        $this->assertStringNotContainsString('<option value="8"', $snapshots);
    }

    public function test_the_activity_page_opens_with_an_empty_state(): void
    {
        $this->withInstance(status: 'running');

        // Nothing cached yet: the page still opens (it used to bounce back
        // to the overview).
        $activity = $this->renderClient('activity');

        $this->assertStringContainsString('Recent activity', $activity);
        $this->assertStringContainsString('Nothing recorded yet', $activity);
        $this->assertStringContainsString('Back to server', $activity);
    }

    public function test_a_snapshot_freezes_the_card_actions(): void
    {
        $this->withInstance(status: 'running');

        Http::fake(['api.linode.com/v4/linode/instances/123/backups' => Http::response([], 200)]);

        $this->assertTrue($this->module->serverSnapshot($this->service)['success']);

        // Busy until the next refresh reports the real status: only the
        // always-available entries remain.
        $this->assertSame('snapshotting', $this->service->refresh()->module_data['linode_status']);
        $this->assertSame(['serverRefresh', 'serverRename', 'serverRdns', 'serverPassword', 'serverResetSshHostKey'], array_keys($this->module->clientFunctions($this->service)));
    }

    public function test_a_trailing_null_does_not_blank_a_reading(): void
    {
        $this->withInstance();

        Http::fake(function ($request) {
            $url = $request->url();

            if (str_ends_with($url, '/stats')) {
                // The newest points can still be empty while a graph fills.
                return Http::response([
                    'data' => [
                        'cpu' => [[1000, 12.5], [2000, null]],
                        'netv4' => ['in' => [[1000, 8000000], [2000, null]], 'out' => [[2000, 4000000]]],
                        'io' => ['io' => [[1000, 120], [2000, null]], 'swap' => [[1000, 4], [2000, null]]],
                    ],
                ], 200);
            }

            if (str_ends_with($url, '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 1000, 'billable' => 0], 200);
            }

            return Http::response(['id' => 123, 'specs' => ['disk' => 1024]], 200);
        });

        $snapshot = $this->module->snapshot($this->service);

        $this->assertSame(12.5, $snapshot['cpu']['used']);
        $this->assertSame(8000, $snapshot['network_in']['used']);
        $this->assertSame(7200, $snapshot['disk_io']['used']);
        $this->assertSame(240, $snapshot['swap']['used']);
    }

    public function test_the_transfer_summary_warns_as_the_allowance_runs_out(): void
    {
        $this->withInstance(status: 'running');
        $this->service->update(['bw_usage' => 1800, 'bw_limit' => 2000]);

        $html = (string) $this->module->clientAreaPanel($this->service);

        $this->assertStringContainsString('90%', $html);
        $this->assertStringContainsString('Transfer left', $html);
        $this->assertStringContainsString('200 MB', $html);
        $this->assertStringContainsString('only', $html);
    }

    public function test_the_panel_formats_transfer_in_the_same_units_as_the_summary_tile(): void
    {
        $this->withInstance(status: 'running', data: ['linode_specs' => ['transfer' => 2000]]);

        // The same byte values the live usage endpoint reports: KB until a
        // whole MB, then MB, GB and TB, two decimals at most.
        foreach ([
            [92943, '90.76 KB'],
            [1048576, '1 MB'],
            [1073741824, '1 GB'],
            [450971566080, '420 GB'],
            [0, '0 KB'],
        ] as [$bytes, $expected]) {
            ServiceUsageMetric::where('service_id', $this->service->id)->delete();
            ServiceUsageMetric::create([
                'service_id' => $this->service->id,
                'metric_key' => 'bandwidth',
                'label' => 'Monthly transfer',
                'unit' => 'bytes',
                'used' => $bytes,
                'limit' => 450971566080,
            ]);
            $this->service->refresh();

            $html = (string) $this->module->clientAreaPanel($this->service);

            $this->assertStringContainsString('>'.$expected.' of 420 GB', $html);
            // The panel also carries the matching JavaScript formatter.
            $this->assertStringContainsString("['KB', 'MB', 'GB', 'TB', 'PB']", $html);
            $this->assertStringContainsString('Math.floor(value * 100 + 0.5)', $html);
        }
    }

    public function test_the_overview_draws_the_cached_24_hour_graphs(): void
    {
        $this->withInstance(status: 'running');
        Cache::put('linode_stats_123', [
            'cpu' => [5.0, 12.5, 20.0],
            'net_in' => [1.5, 2.0, 0.5],
            'net_out' => [0.5, 1.0, 0.25],
            'io' => [120.0, 80.0, 40.0],
            'points' => 3,
        ], now()->addHours(2));

        $html = $this->renderClient();

        $this->assertStringContainsString('Resource activity', $html);
        $this->assertStringContainsString('CPU usage', $html);
        $this->assertStringContainsString('Network in', $html);
        $this->assertStringContainsString('Disk I/O', $html);
        $this->assertStringContainsString('vps-spark', $html);
        // Graphs are read from the cache: the page never waits on the API.
        Http::assertNothingSent();
    }

    public function test_the_overview_waits_for_readings_before_drawing_graphs(): void
    {
        $this->withInstance(status: 'running');
        Cache::forget('linode_stats_123');

        $html = $this->renderClient();

        $this->assertStringNotContainsString('Resource activity', $html);
        Http::assertNothingSent();
    }

    // ─────────────────────────── reverse DNS ───────────────────────────

    public function test_refreshing_stores_the_ip_metadata(): void
    {
        $this->withInstance(status: 'running');

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/ips')) {
                return Http::response([
                    'ipv4' => ['public' => [[
                        'address' => '203.0.113.42', 'public' => true, 'type' => 'ipv4',
                        'rdns' => 'host.example.com', 'gateway' => '203.0.113.1',
                        'prefix' => 24, 'subnet_mask' => '255.255.255.0',
                    ]], 'private' => []],
                    'ipv6' => ['slaac' => ['address' => '2600:3c04::1', 'public' => true, 'type' => 'ipv6', 'rdns' => null, 'gateway' => 'fe80::1', 'prefix' => 64], 'ranges' => []],
                ], 200);
            }

            return Http::response(['id' => 123, 'status' => 'running', 'label' => 'web01', 'ipv4' => ['203.0.113.42']], 200);
        });

        $this->assertTrue($this->module->serverRefresh($this->service)['success']);

        $ips = $this->service->refresh()->module_data['linode_ips'];
        $this->assertSame('203.0.113.42', $ips[0]['address']);
        $this->assertSame('host.example.com', $ips[0]['rdns']);
        // What is needed to configure the interface.
        $this->assertSame('203.0.113.1', $ips[0]['gateway']);
        $this->assertSame(24, $ips[0]['prefix']);
        $this->assertSame('255.255.255.0', $ips[0]['subnet_mask']);
        $this->assertSame('2600:3c04::1', $ips[1]['address']);
        $this->assertSame('fe80::1', $ips[1]['gateway']);
        $this->assertSame(64, $ips[1]['prefix']);
    }

    public function test_the_access_page_shows_the_gateway_and_mask(): void
    {
        $this->withInstance(status: 'running', data: ['linode_ips' => [
            ['address' => '203.0.113.42', 'type' => 'ipv4', 'public' => true, 'rdns' => '',
             'gateway' => '203.0.113.1', 'prefix' => 24, 'subnet_mask' => '255.255.255.0'],
        ]]);

        $access = $this->renderClient('access');

        $this->assertStringContainsString('/24', $access);
        $this->assertStringContainsString('255.255.255.0', $access);
        $this->assertStringContainsString('gateway 203.0.113.1', $access);
    }

    public function test_the_access_page_omits_the_network_details_before_a_sync(): void
    {
        $this->withInstance(status: 'running', data: ['linode_ipv4' => '203.0.113.42']);

        $access = $this->renderClient('access');

        $this->assertStringContainsString('203.0.113.42', $access);
        $this->assertStringNotContainsString('gateway', $access);
    }

    public function test_rdns_is_set_for_an_owned_address(): void
    {
        $this->withInstance(status: 'running');
        $this->app['request']->merge(['address' => '203.0.113.42', 'rdns' => 'host.example.com']);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/networking/ips/')) {
                return Http::response(['address' => '203.0.113.42', 'rdns' => 'host.example.com'], 200);
            }

            return Http::response([
                'ipv4' => ['public' => [['address' => '203.0.113.42', 'public' => true, 'type' => 'ipv4', 'rdns' => null]]],
                'ipv6' => ['ranges' => []],
            ], 200);
        });

        $result = $this->module->serverRdns($this->service);

        $this->assertTrue($result['success'], $result['message']);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/networking/ips/203.0.113.42')
            && ($request->data()['rdns'] ?? '') === 'host.example.com');

        $this->assertSame('host.example.com', $this->service->refresh()->module_data['linode_ips'][0]['rdns']);
    }

    public function test_rdns_reset_sends_null(): void
    {
        $this->withInstance(status: 'running');
        $this->app['request']->merge(['address' => '203.0.113.42', 'rdns' => '']);

        Http::fake(function ($request) {
            if (str_contains($request->url(), '/networking/ips/')) {
                return Http::response([], 200);
            }

            return Http::response([
                'ipv4' => ['public' => [['address' => '203.0.113.42', 'public' => true, 'type' => 'ipv4', 'rdns' => 'host.example.com']]],
                'ipv6' => ['ranges' => []],
            ], 200);
        });

        $result = $this->module->serverRdns($this->service);

        $this->assertTrue($result['success'], $result['message']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/networking/ips/')
            && array_key_exists('rdns', $request->data())
            && $request->data()['rdns'] === null);
    }

    public function test_rdns_refuses_an_address_the_instance_does_not_own(): void
    {
        $this->withInstance(status: 'running');
        $this->app['request']->merge(['address' => '198.51.100.9', 'rdns' => 'host.example.com']);

        Http::fake(['api.linode.com/v4/linode/instances/123/ips' => Http::response([
            'ipv4' => ['public' => [['address' => '203.0.113.42', 'public' => true, 'type' => 'ipv4']]],
            'ipv6' => ['ranges' => []],
        ], 200)]);

        $result = $this->module->serverRdns($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('NOT_OWNED', $result['error_code']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/networking/ips/'));
    }

    public function test_a_provider_default_rdns_is_not_printed(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_ips' => [['address' => '203.0.113.42', 'type' => 'ipv4', 'public' => true, 'rdns' => '203-0-113-42.ip.linodeusercontent.com']],
        ]);
        $this->service->update(['status' => 'active']);

        $html = $this->renderClient('access');

        $this->assertStringNotContainsString('linodeusercontent', $html);
        $this->assertStringContainsString('default', $html);
    }

    public function test_the_card_opens_each_management_area_as_its_own_tab(): void
    {
        $this->withInstance(status: 'running', data: ['linode_label' => 'web01', 'linode_ipv4' => '203.0.113.42']);

        $html = (string) $this->module->clientAreaPanel($this->service);

        // The overview: server and usage, and a tab for every area.
        foreach (['Cloud VPS server', 'Usage &amp; billing', 'Overview', 'Web console', 'Access &amp; DNS', 'Snapshots &amp; Backups', 'Recent activity', 'Settings'] as $heading) {
            $this->assertStringContainsString($heading, $html);
        }

        // The old manage/launch links are gone.
        $this->assertStringNotContainsString('vps-manage', $html);
        $this->assertStringNotContainsString('vps-launch', $html);

        // PNLCS's transfer metric and stat tiles are folded into the summary.
        $this->assertStringContainsString('vps-summary', $html);
        $this->assertStringContainsString("'m-capacity'", $html);
        $this->assertStringContainsString("'m-counters'", $html);

        // PNLCS's own client-page design: sv-g2 grid of sv-panel cards, the
        // same language as the Panelica hosting panels.
        $this->assertStringContainsString('class="sv-g2"', $html);
        // The headers carry the themed icon chip beside the title.
        $this->assertStringContainsString('<div class="sv-ph vps-ph">', $html);
        $this->assertStringContainsString('vps-chip', $html);

        // Each tab is a real page of its own for deep links and no-JS use.
        foreach (['console', 'access', 'snapshots', 'activity', 'settings'] as $key) {
            $this->assertStringContainsString('vps_section='.$key, $html);
        }

        $access = $this->renderClient('access');
        $this->assertStringContainsString('Access &amp; DNS', $access);
        $this->assertStringContainsString('Back to server', $access);
        $this->assertStringNotContainsString('Usage &amp; billing', $access);
        $this->assertStringNotContainsString('<div class="vps-summary"', $access);

        // The console has its own tab and endpoint.
        $console = $this->renderClient('console');
        $this->assertStringContainsString('Web console', $console);
        $this->assertStringContainsString('data-vps-console', $console);
        $this->assertStringContainsString('/vps/shell', $console);

        // Settings carries the password reset even while the server runs.
        $settings = $this->renderClient('settings');
        $this->assertStringContainsString('name="new_password"', $settings);
        $this->assertStringContainsString('name="reboot_after"', $settings);
        $this->assertStringContainsString('Reset root password', $settings);
        $this->assertStringContainsString('rescue', strtolower($settings));
        $this->assertStringContainsString('data-os-picker', $this->renderClient('reinstall'));
    }

    public function test_the_overview_shows_the_add_on_state_and_the_upgrade_link(): void
    {
        $this->withInstance(status: 'running', data: ['linode_private_ipv4' => '192.168.130.10']);

        $html = $this->renderClient();

        $this->assertStringContainsString('Plan &amp; add-ons', $html);
        $this->assertStringContainsString('Backups', $html);
        $this->assertStringContainsString('Not enabled', $html);
        $this->assertStringContainsString('Assigned · 192.168.130.10', $html);
        $this->assertStringContainsString('/client/services/'.$this->service->id.'/upgrade', $html);
    }

    public function test_the_snapshots_tab_points_to_the_plan_when_backups_are_off(): void
    {
        $this->withInstance(status: 'running', data: ['linode_backups_enabled' => false]);

        $snapshots = $this->renderClient('snapshots');

        $this->assertStringContainsString('Backups are not enabled', $snapshots);
        $this->assertStringContainsString('/client/services/'.$this->service->id.'/upgrade', $snapshots);
        $this->assertStringNotContainsString('Take snapshot', $snapshots);
    }

    public function test_account_on_server_answers_true_false_or_unknown(): void
    {
        // Nothing provisioned: there is no account to look after.
        $this->assertFalse($this->module->accountOnServer($this->service));

        $this->withInstance();

        Http::fake(['https://api.linode.com/v4/linode/instances/123' => Http::sequence()
            ->push(['id' => 123], 200)
            ->push([], 404)
            ->push([], 500),
        ]);

        $this->assertTrue($this->module->accountOnServer($this->service));
        $this->assertFalse($this->module->accountOnServer($this->service));
        // The API could not answer: staff must not be told it is gone.
        $this->assertNull($this->module->accountOnServer($this->service));
    }

    public function test_email_merge_fields_carry_the_server_details(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_label' => 'web01',
            'linode_ipv4' => '203.0.113.42',
            'linode_private_ipv4' => '192.168.130.10',
            'linode_image' => 'linode/ubuntu24.04',
        ]);

        $fields = $this->module->emailMergeFields($this->service);

        $this->assertSame('web01', $fields['linode_hostname']);
        $this->assertSame('203.0.113.42', $fields['linode_ipv4']);
        $this->assertSame('192.168.130.10', $fields['linode_private_ipv4']);
        $this->assertSame('ubuntu24.04', $fields['linode_image']);

        // No private address: the field is left out of the template data.
        $this->withInstance(status: 'running', data: ['linode_label' => 'web01']);
        $this->assertArrayNotHasKey('linode_private_ipv4', $this->module->emailMergeFields($this->service));
    }

    // ─────────────────────────── transfer and usage ───────────────────────────

    public function test_the_live_snapshot_reports_cpu_and_the_plan_transfer(): void
    {
        $this->withInstance();

        Http::fake(function ($request) {
            $url = $request->url();

            if (str_ends_with($url, '/stats')) {
                // The endpoint's real body: the series under a data key.
                return Http::response([
                    'data' => [
                        'cpu' => [[1000, 5.5], [2000, 12.5]],
                        'io' => ['io' => [[2000, 120]], 'swap' => [[2000, 4]]],
                        'netv4' => ['in' => [[2000, 8000000]], 'out' => [[2000, 4000000]]],
                        'netv6' => ['in' => [[2000, 2000000]], 'out' => [[2000, 1000000]]],
                    ],
                    'title' => 'linode.com - test - day (5 min avg)',
                ], 200);
            }

            if (str_ends_with($url, '/transfer')) {
                // A pooled account: no per-instance quota is reported.
                return Http::response(['used' => 0, 'quota' => 0, 'billable' => 0], 200);
            }

            return Http::response(['id' => 123, 'specs' => ['disk' => 1024, 'transfer' => 2000]], 200);
        });

        $snapshot = $this->module->snapshot($this->service);

        // The latest point of the CPU series, as a percentage.
        $this->assertSame(12.5, $snapshot['cpu']['used']);
        $this->assertSame(100, $snapshot['cpu']['limit']);

        // Disk I/O and swap: the latest rates of Linode's counter series,
        // in blocks per minute.
        $this->assertSame(7200, $snapshot['disk_io']['used']);
        $this->assertNull($snapshot['disk_io']['limit']);
        $this->assertSame(240, $snapshot['swap']['used']);

        // Public network throughput, both families, in kbit/s.
        $this->assertSame(10000, $snapshot['network_in']['used']);
        $this->assertSame(5000, $snapshot['network_out']['used']);

        // No per-instance quota: the plan's included transfer is the allowance.
        $this->assertSame(2000 * 1073741824, $snapshot['bandwidth']['limit']);
    }

    public function test_the_live_snapshot_reads_the_nested_series_shape(): void
    {
        $this->withInstance();

        Http::fake(function ($request) {
            $url = $request->url();

            if (str_ends_with($url, '/stats')) {
                // The documented example wraps each [timestamp, reading] pair
                // in its own list; both shapes must give the same reading.
                return Http::response([
                    'data' => [
                        'cpu' => [[[1000, 5.5]], [[2000, 12.5]]],
                        'netv4' => ['in' => [[[2000, 8000000]]], 'out' => [[[2000, 4000000]]]],
                        'netv6' => ['in' => [[[2000, 2000000]]], 'out' => [[[2000, 1000000]]]],
                    ],
                    'title' => 'linode.com - test - day (5 min avg)',
                ], 200);
            }

            if (str_ends_with($url, '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 0, 'billable' => 0], 200);
            }

            return Http::response(['id' => 123, 'specs' => ['disk' => 1024, 'transfer' => 2000]], 200);
        });

        $snapshot = $this->module->snapshot($this->service);

        $this->assertSame(12.5, $snapshot['cpu']['used']);
        $this->assertSame(10000, $snapshot['network_in']['used']);
        $this->assertSame(5000, $snapshot['network_out']['used']);
    }

    public function test_the_live_snapshot_reads_the_unwrapped_schema_shape(): void
    {
        $this->withInstance();

        Http::fake(function ($request) {
            $url = $request->url();

            if (str_ends_with($url, '/stats')) {
                // What the OpenAPI schema describes (no envelope), as opposed
                // to the docs example. Both must give the same reading.
                return Http::response([
                    'cpu' => [[2000, 12.5]],
                    'netv4' => ['in' => [[2000, 8000000]], 'out' => [[2000, 4000000]]],
                    'netv6' => ['in' => [[2000, 2000000]], 'out' => [[2000, 1000000]]],
                    'io' => ['io' => [[2000, 120]], 'swap' => [[2000, 4]]],
                    'title' => 'linode.com - test - day (5 min avg)',
                ], 200);
            }

            if (str_ends_with($url, '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 0, 'billable' => 0], 200);
            }

            return Http::response(['id' => 123, 'specs' => ['disk' => 1024, 'transfer' => 2000]], 200);
        });

        $snapshot = $this->module->snapshot($this->service);

        $this->assertSame(12.5, $snapshot['cpu']['used']);
        $this->assertSame(10000, $snapshot['network_in']['used']);
        $this->assertSame(5000, $snapshot['network_out']['used']);
        $this->assertSame(7200, $snapshot['disk_io']['used']);
    }

    public function test_the_live_usage_payload_is_available(): void
    {
        $this->withInstance();

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/transfer')) {
                return Http::response(['used' => 2147483648, 'quota' => 2000, 'billable' => 0], 200);
            }

            if (str_ends_with($request->url(), '/stats')) {
                return Http::response([
                    'data' => ['cpu' => [[1000, 42]], 'io' => ['io' => [[1000, 7]], 'swap' => [[1000, 0]]]],
                    'title' => 'linode.com - test - day (5 min avg)',
                ], 200);
            }

            return Http::response(['id' => 123, 'specs' => ['disk' => 1024]], 200);
        });

        $payload = $this->module->liveUsage($this->service);

        $this->assertTrue($payload['available']);
        $this->assertSame(['cpu', 'disk_io', 'bandwidth', 'network_in', 'network_out', 'swap'], array_column($payload['metrics'], 'key'));
    }

    public function test_the_product_page_stores_the_egress_rate_split(): void
    {
        $product = $this->service->product;

        $this->module->saveProductPanel($product, [
            'linode_section' => '1',
            'linode_overage_enabled' => '1',
            'linode_egress_cost_gb' => '0.005',
            'linode_egress_markup_gb' => '0.005',
        ]);

        $product->refresh();
        $this->assertSame(1, $product->config_options['linode_overage_enabled']);
        $this->assertSame(0.005, $product->config_options['linode_egress_cost_gb']);
        $this->assertSame(0.005, $product->config_options['linode_egress_markup_gb']);

        // 0.005 must be enterable (step 0.001, not 0.01), and the sum is shown.
        $html = $this->module->productPanel($product)->render();
        $this->assertStringContainsString('step="0.001"', $html);
        $this->assertStringContainsString('name="linode_egress_cost_gb"', $html);
        $this->assertStringContainsString('$0.010', $html);
    }

    public function test_transfer_overage_raises_a_charge_once(): void
    {
        $this->withInstance(status: 'running');
        $this->service->product->update(['config_options' => [
            'package_name' => 'g6-standard-2',
            'linode_overage_enabled' => 1,
            'linode_egress_cost_gb' => 0.005,
            'linode_egress_markup_gb' => 0.005,
        ]]);

        // 1000 GB included, 1600 GB used: 600 GB over at $0.01/GB.
        $this->fakeTransfer(1000, 1600);

        $this->module->usageUpdate($this->server);

        $charge = BillableItem::where('client_id', $this->service->client_id)->first();
        $this->assertNotNull($charge);
        $this->assertEqualsWithDelta(6.0, (float) $charge->amount, 0.01);
        $this->assertStringContainsString('Transfer overage', $charge->description);
        $this->assertStringContainsString($this->service->domain, $charge->description);
        $this->assertStringNotContainsString('Linode', $charge->description);

        // A repeated poll bills nothing again.
        $this->module->usageUpdate($this->server);
        $this->assertSame(1, BillableItem::count());
    }

    public function test_a_small_overage_waits_for_the_threshold_and_is_billed_at_reset(): void
    {
        $this->withInstance(status: 'running');
        $this->service->product->update(['config_options' => [
            'package_name' => 'g6-standard-2',
            'linode_overage_enabled' => 1,
            'linode_egress_cost_gb' => 0.01,
            'linode_egress_markup_gb' => 0,
        ]]);

        $state = ['quota' => 1000, 'used' => 1300];
        Http::fake(function ($request) use (&$state) {
            if (str_contains($request->url(), '/transfer')) {
                return Http::response([
                    'used' => $state['used'] * 1073741824,
                    'quota' => $state['quota'],
                    'billable' => max(0, $state['used'] - $state['quota']),
                ], 200);
            }

            return Http::response([
                'data' => [['id' => 123, 'label' => 'web01', 'status' => 'running', 'ipv4' => ['203.0.113.42'], 'specs' => ['disk' => 1024]]],
                'page' => 1, 'pages' => 1, 'results' => 1,
            ], 200);
        });

        // 300 GB over = $3, below the $5 charge threshold.
        $this->module->usageUpdate($this->server);
        $this->assertSame(0, BillableItem::count());

        // A UTC month boundary alone changes nothing: the provider still
        // reports the same counter, so it is neither reset nor billed.
        $this->travelTo(now('UTC')->addMonthNoOverflow()->startOfMonth()->addHour());
        $this->module->usageUpdate($this->server);
        $this->assertSame(0, BillableItem::count());

        // The provider's counter actually resets: the first low reading is
        // only a candidate, the second confirms it and bills the remainder.
        $state['used'] = 10;
        $this->module->usageUpdate($this->server);
        $this->assertSame(0, BillableItem::count());

        $state['used'] = 20;
        $this->module->usageUpdate($this->server);

        $this->assertEqualsWithDelta(3.0, (float) BillableItem::first()->amount, 0.01);
        $this->assertSame(1, BillableItem::count());
    }

    public function test_fractional_transfer_repeats_raise_one_charge(): void
    {
        $this->withInstance(status: 'running');
        $this->enableTransferOverage(0.01);

        // 1600 GB plus 64 KiB: the reading that a four-decimal GB counter
        // used to round down and then compare against full precision.
        $used = 1600 * 1073741824 + 65536;
        $this->fakeTransferBytes(1000, fn () => $used);

        for ($i = 0; $i < 5; $i++) {
            $this->module->usageUpdate($this->server);
        }

        $this->assertSame(1, BillableItem::count());
        $this->assertEqualsWithDelta(6.0, (float) BillableItem::first()->amount, 0.01);
    }

    public function test_a_utc_month_boundary_does_not_rebill_the_same_counter(): void
    {
        $this->withInstance(status: 'running');
        $this->enableTransferOverage(0.01);
        $this->fakeTransferBytes(1000, fn () => 1600 * 1073741824);

        $this->module->usageUpdate($this->server);
        $this->assertSame(1, BillableItem::count());

        // The provider has not reset its counter yet, so the same bytes must
        // not be charged again just because the UTC month changed.
        $this->travelTo(now('UTC')->addMonthNoOverflow()->startOfMonth()->addHour());
        $this->module->usageUpdate($this->server);

        $this->assertSame(1, BillableItem::count());
    }

    public function test_a_confirmed_provider_reset_bills_the_old_remainder(): void
    {
        $this->withInstance(status: 'running');
        $this->enableTransferOverage(0.10);

        $used = 130 * 1073741824;
        $this->fakeTransferBytes(100, function () use (&$used) {
            return $used;
        });

        // 30 GB over at $0.10 = $3, below the threshold and still pending.
        $this->module->usageUpdate($this->server);
        $this->assertSame(0, BillableItem::count());

        // A real provider reset: two low readings settle the old period.
        $used = 10 * 1073741824;
        $this->module->usageUpdate($this->server);
        $this->assertSame(0, BillableItem::count());

        $used = 20 * 1073741824;
        $this->module->usageUpdate($this->server);

        $this->assertSame(1, BillableItem::count());
        $this->assertEqualsWithDelta(3.0, (float) BillableItem::first()->amount, 0.01);
    }

    public function test_a_new_transfer_period_bills_from_its_own_baseline(): void
    {
        $this->withInstance(status: 'running');
        $this->enableTransferOverage(0.10);

        $used = 200 * 1073741824;
        $this->fakeTransferBytes(100, function () use (&$used) {
            return $used;
        });

        // 100 GB over at $0.10 = $10.
        $this->module->usageUpdate($this->server);
        $this->assertSame(1, BillableItem::count());

        // The next period starts after a real UTC month rollover; both lower
        // readings confirming the reset are observed in the new month.
        $this->travelTo(now('UTC')->addMonthNoOverflow()->startOfMonth()->addHour());
        $used = 10 * 1073741824;
        $this->module->usageUpdate($this->server);
        $used = 20 * 1073741824;
        $this->module->usageUpdate($this->server);

        // Below the old period's 200 GB high-water, but the confirmed new
        // month bills from its own baseline: 50 GB over = $5.
        $used = 150 * 1073741824;
        $this->module->usageUpdate($this->server);

        $this->assertSame(2, BillableItem::count());
        $this->assertEqualsWithDelta(5.0, (float) BillableItem::orderByDesc('id')->first()->amount, 0.01);
    }

    public function test_a_counter_returning_after_a_reset_is_not_billed_twice(): void
    {
        $this->withInstance(status: 'running');
        $this->enableTransferOverage(0.01);

        $used = 1300 * 1073741824;
        $this->fakeTransferBytes(1000, function () use (&$used) {
            return $used;
        });

        $this->module->usageUpdate($this->server);
        $used = 10 * 1073741824;
        $this->module->usageUpdate($this->server);
        $used = 20 * 1073741824;
        $this->module->usageUpdate($this->server);
        $this->assertSame(1, BillableItem::count());

        // The counter comes back to its pre-reset value: the floor absorbs
        // it instead of raising the same charge again.
        $used = 1300 * 1073741824;
        $this->module->usageUpdate($this->server);

        $this->assertSame(1, BillableItem::count());
    }

    public function test_a_rate_change_applies_only_to_new_usage(): void
    {
        $this->withInstance(status: 'running');
        $this->enableTransferOverage(0.01);

        $used = 1500 * 1073741824;
        $this->fakeTransferBytes(1000, function () use (&$used) {
            return $used;
        });

        // 500 GB over at $0.01 = $5, at the threshold.
        $this->module->usageUpdate($this->server);
        $this->assertSame(1, BillableItem::count());

        $this->enableTransferOverage(0.02);

        // The same reading is not re-rated at the new price.
        $this->module->usageUpdate($this->server);
        $this->assertSame(1, BillableItem::count());

        // New bytes are priced at the new rate: 100 GB = $2, still pending.
        $used = 1600 * 1073741824;
        $this->module->usageUpdate($this->server);
        $this->assertSame(1, BillableItem::count());

        // 300 GB more at $0.02 = $6; with the $2 pending it raises $8.
        $used = 1900 * 1073741824;
        $this->module->usageUpdate($this->server);

        $this->assertSame(2, BillableItem::count());
        $this->assertEqualsWithDelta(8.0, (float) BillableItem::orderByDesc('id')->first()->amount, 0.01);
    }

    public function test_no_transfer_charge_when_overage_is_off(): void
    {
        $this->withInstance(status: 'running');
        $this->fakeTransfer(1000, 1600);

        $this->module->usageUpdate($this->server);

        $this->assertSame(0, BillableItem::count());
    }

    public function test_a_failed_overage_charge_does_not_advance_billing_state(): void
    {
        $this->withInstance(status: 'running');
        $this->service->product->update(['config_options' => [
            'package_name' => 'g6-standard-2',
            'linode_overage_enabled' => 1,
            'linode_egress_cost_gb' => 0.01,
            'linode_egress_markup_gb' => 0,
        ]]);

        $shouldFail = true;
        $dispatcher = BillableItem::getEventDispatcher();
        $eventName = 'eloquent.creating: '.BillableItem::class;
        $dispatcher->listen($eventName, function () use (&$shouldFail): void {
            if ($shouldFail) {
                $shouldFail = false;
                throw new \RuntimeException('simulated billable item database failure');
            }
        });
        $this->fakeTransfer(1000, 1600);

        try {
            $failed = $this->module->usageUpdate($this->server);
            $data = (array) $this->service->refresh()->module_data;
            $this->assertSame(1, $failed['errors']);
            $this->assertSame(0, BillableItem::count());
            $this->assertArrayNotHasKey('linode_transfer_seen_bytes', $data);
            $this->assertArrayNotHasKey('linode_transfer_billed_cents', $data);

            $retried = $this->module->usageUpdate($this->server);
            $this->assertSame(0, $retried['errors']);
            $this->assertSame(1, BillableItem::count());
        } finally {
            $dispatcher->forget($eventName);
        }
    }

    public function test_the_customer_panel_does_not_call_linode_on_a_cold_cache(): void
    {
        $this->withInstance(status: 'running', data: ['linode_image' => 'linode/ubuntu24.04']);
        Cache::forget('linode_catalog_'.$this->server->id);
        Cache::forget('linode_events_123');
        Cache::forget('linode_backups_123');

        $html = (string) $this->module->clientAreaPanel($this->service);

        $this->assertStringContainsString('ubuntu24.04', $html);
        Http::assertNothingSent();
    }

    public function test_the_card_can_turn_off_pnlcs_built_in_overage(): void
    {
        $product = $this->service->product;
        $product->update(['overage_enabled' => true, 'overage_bw_rate' => 0.2, 'overage_disk_rate' => 0.1]);

        // The warning offers the switch.
        $html = $this->module->productPanel($product)->render();
        $this->assertStringContainsString('name="disable_core_overage"', $html);

        // Saving without ticking it changes nothing.
        $this->module->saveProductPanel($product, ['linode_section' => '1']);
        $this->assertTrue((bool) $product->refresh()->overage_enabled);

        $this->module->saveProductPanel($product, ['linode_section' => '1', 'disable_core_overage' => '1']);

        $product->refresh();
        $this->assertFalse((bool) $product->overage_enabled);
        $this->assertEquals(0, (float) $product->overage_bw_rate);
        $this->assertEquals(0, (float) $product->overage_disk_rate);
    }

    public function test_the_module_satisfies_the_usage_shim_the_customer_strip_checks(): void
    {
        // The customer strip draws modern tiles only for this 1.x interface;
        // the manifest UsageProvider is still the real declaration.
        $this->assertInstanceOf(\App\Contracts\ModuleUsageInterface::class, $this->module);
        $this->assertSame(['cpu', 'disk_io', 'bandwidth', 'network_in', 'network_out', 'swap'], array_column($this->module->usageMetrics(), 'key'));
    }

    public function test_the_usage_card_shows_transfer_and_overage(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_transfer_billable' => 3,
            'linode_specs' => ['memory' => 1024, 'vcpus' => 1, 'disk' => 25600, 'transfer' => 2000],
        ]);
        $this->service->update(['bw_usage' => 1024, 'bw_limit' => 2048]);

        $html = (string) $this->module->clientAreaPanel($this->service);

        $this->assertStringContainsString('Usage &amp; billing', $html);
        $this->assertStringContainsString('1 GB of 2 GB', $html);
        $this->assertStringContainsString('50%', $html);
        $this->assertStringContainsString('3 GB', $html);
        // What the plan allows, including its transfer.
        $this->assertStringContainsString('1 vCPU · 1 GB RAM · 25 GB disk', $html);
        $this->assertStringContainsString('2000 GB transfer', $html);
    }

    public function test_the_transfer_allowance_is_shown_as_prorated_when_below_the_plan(): void
    {
        $this->withInstance(status: 'running', data: ['linode_specs' => ['transfer' => 1000]]);
        // Linode prorates a mid-month service's pool contribution.
        $this->service->update(['bw_usage' => 0, 'bw_limit' => 676 * 1024]);

        $html = (string) $this->module->clientAreaPanel($this->service);

        $this->assertStringContainsString('Allowance this month', $html);
        $this->assertStringContainsString('prorated', $html);
        $this->assertStringContainsString('676 GB', $html);
        // The plan's full figure is still there.
        $this->assertStringContainsString('1000 GB transfer', $html);
    }

    public function test_a_disabled_region_stays_disabled(): void
    {
        $product = $this->service->product;
        $this->fakeCatalog(regions: ['us-east' => 'Newark, NJ', 'eu-west' => 'London, UK']);

        $this->module->saveProductPanel($product, ['linode_section' => '1', 'order_option_region' => '1', 'order_regions' => ['us-east', 'eu-west']]);
        $this->module->saveProductPanel($product, ['linode_section' => '1', 'order_option_region' => '1', 'order_regions' => ['us-east']]);

        $html = $this->module->productPanel($product)->render();
        $this->assertMatchesRegularExpression('/value="us-east"\s+checked/', $html);
        // A hidden choice must not come back checked: the next save would
        // post it and re-enable it.
        $this->assertDoesNotMatchRegularExpression('/value="eu-west"\s+checked/', $html);

        // An unrelated save with the page as shown keeps it disabled.
        $this->module->saveProductPanel($product, ['linode_section' => '1', 'order_option_region' => '1', 'order_regions' => ['us-east']]);
        $this->assertDoesNotMatchRegularExpression('/value="eu-west"\s+checked/', $this->module->productPanel($product)->render());
    }

    public function test_the_region_list_has_an_accessible_select_all_available_control(): void
    {
        $product = $this->service->product;

        $this->fakeCatalog(
            regions: ['us-east' => 'Newark, NJ', 'eu-west' => 'London, UK', 'ca-central' => 'Toronto, CA'],
            availability: ['us-east' => true, 'eu-west' => false, 'ca-central' => true],
        );

        $this->module->saveProductPanel($product, [
            'linode_section' => '1',
            'order_option_region' => '1',
            'order_regions' => ['us-east', 'ca-central'],
        ]);

        $html = $this->module->productPanel($product)->render();

        // A real button, never a submit control, tied to the checkbox list.
        $this->assertMatchesRegularExpression(
            '/<button[^>]*type="button"[^>]*data-select-all-regions[^>]*aria-controls="linode-order-regions"[^>]*>Select all available<\/button>/',
            $html
        );
        $this->assertStringContainsString('id="linode-order-regions"', $html);

        // Regions the plan cannot host are disabled and explicitly marked
        // unavailable; available regions keep their normal checkbox.
        $this->assertMatchesRegularExpression('/<input[^>]*value="us-east"[^>]*data-region-available="1"/', $html);
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*value="us-east"[^>]*\bdisabled\b/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*value="eu-west"[^>]*\bdisabled\b[^>]*data-region-available="0"/', $html);

        // Select all uses only existing enabled/available region checkboxes
        // and cannot submit the surrounding product form.
        $this->assertStringContainsString('event.preventDefault()', $html);
        $this->assertStringContainsString("if (box.disabled || box.getAttribute('data-region-available') === '0') { return; }", $html);
        $this->assertStringContainsString('box.checked = true;', $html);
        $this->assertStringContainsString("field.disabled = ! on || field.getAttribute('data-region-available') === '0';", $html);

        // Existing restriction/save behavior stays intact: only offered
        // available regions are stored, and the disabled region stays out.
        $region = ConfigOption::where('option_name', 'like', 'linode_region|%')->first();
        $this->assertNotNull($region);
        $this->assertSame(
            ['us-east', 'ca-central'],
            $region->subs()->where('hidden', false)->orderBy('sort_order')->get()->map(fn ($sub) => explode('|', (string) $sub->option_name, 2)[0])->all()
        );
        $this->assertTrue($region->subs()->where('option_name', 'like', 'eu-west|%')->doesntExist());
    }

    public function test_the_live_snapshot_keeps_tiles_when_linode_has_no_data_yet(): void
    {
        $this->withInstance();

        Http::fake(function ($request) {
            $url = $request->url();

            if (str_ends_with($url, '/stats')) {
                // A new instance: no readings for about 15 minutes.
                return Http::response(['data' => ['cpu' => [], 'netv4' => ['in' => [], 'out' => []], 'netv6' => ['in' => [], 'out' => []]], 'title' => ''], 200);
            }

            if (str_ends_with($url, '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 1000, 'billable' => 0], 200);
            }

            return Http::response(['id' => 123, 'specs' => ['disk' => 1024]], 200);
        });

        $snapshot = $this->module->snapshot($this->service);

        // The keys are there with no value: the strip keeps the tiles.
        $this->assertArrayHasKey('cpu', $snapshot);
        $this->assertNull($snapshot['cpu']['used']);
        $this->assertArrayHasKey('network_in', $snapshot);
        $this->assertNull($snapshot['network_in']['used']);
        $this->assertArrayHasKey('network_out', $snapshot);
        $this->assertNull($snapshot['network_out']['used']);
        $this->assertArrayHasKey('disk_io', $snapshot);
        $this->assertNull($snapshot['disk_io']['used']);
        $this->assertArrayHasKey('swap', $snapshot);
        $this->assertNull($snapshot['swap']['used']);
    }

    public function test_the_card_sends_nothing_when_its_cache_is_cold(): void
    {
        $this->withInstance(status: 'running');

        Http::fake();

        $html = (string) $this->module->clientAreaPanel($this->service);

        // Rendering never waits on the provider; the poll warms the cache.
        Http::assertNothingSent();
        $this->assertStringContainsString('Cloud VPS server', $html);
    }

    // ─────────────────────────── hourly sync and activity cache ───────────────────────────

    public function test_a_boot_forgets_what_the_card_reads(): void
    {
        $this->withInstance(status: 'offline');

        Cache::put('linode_events_123', [['action' => 'Old', 'status' => '', 'created' => '']], now()->addHours(2));
        Cache::put('linode_backups_123', ['items' => []], now()->addHours(2));

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response(['status' => 'offline'], 200),
            'api.linode.com/v4/linode/instances/123/boot' => Http::response([], 200),
        ]);

        $this->assertTrue($this->module->serverBoot($this->service)['success']);

        // The next visit to the activity page must not show the old list,
        // and the poll/refresh warms it again.
        $this->assertFalse(Cache::has('linode_events_123'));
        $this->assertFalse(Cache::has('linode_backups_123'));
    }

    public function test_a_snapshot_refreshes_the_record_and_the_activity(): void
    {
        $this->withInstance(status: 'provisioning');

        Http::fake(function ($request) {
            $url = $request->url();

            if (str_ends_with($url, '/stats')) {
                return Http::response(['data' => [
                    'cpu' => [[1000, 5]],
                    'io' => ['io' => [[1000, 12]], 'swap' => [[1000, 0]]],
                    'netv4' => ['in' => [[1000, 8000]], 'out' => [[1000, 4000]]],
                ]], 200);
            }

            if (str_ends_with($url, '/transfer')) {
                return Http::response(['used' => 1073741824, 'quota' => 1000, 'billable' => 0], 200);
            }

            if (str_contains($url, '/account/events')) {
                return Http::response(['data' => [
                    ['action' => 'linode_boot', 'status' => 'finished', 'created' => '2026-12-10T10:00:00', 'entity' => ['type' => 'linode', 'id' => 123]],
                ], 'page' => 1, 'pages' => 1], 200);
            }

            if (str_contains($url, '/regions') || str_contains($url, '/linode/types') || preg_match('#/images(\?|$)#', $url)) {
                return Http::response(['data' => [], 'page' => 1, 'pages' => 1], 200);
            }

            if (str_ends_with($url, '/backups')) {
                return Http::response(['snapshot' => ['current' => null]], 200);
            }

            return Http::response([
                'id' => 123,
                'label' => 'web01',
                'status' => 'running',
                'ipv4' => ['203.0.113.42'],
                'specs' => ['disk' => 81920, 'memory' => 4096, 'vcpus' => 2, 'transfer' => 4000],
            ], 200);
        });

        $snapshot = $this->module->snapshot($this->service);

        // The poller calls snapshot() for a module with a usage provider -
        // it never calls usageUpdate() - so the record and the caches the
        // customer card reads are refreshed here.
        $this->assertSame(720, $snapshot['disk_io']['used']);
        $this->assertSame(0, $snapshot['swap']['used']);

        $this->service->refresh();
        $this->assertSame('running', $this->service->module_data['linode_status']);
        $this->assertSame(81920, $this->service->disk_limit);

        $this->assertTrue(Cache::has('linode_events_123'));
        $events = Cache::get('linode_events_123');
        $this->assertSame('Server boot', $events[0]['action']);
    }

    public function test_the_hourly_bookkeeping_is_not_repeated_on_every_page_view(): void
    {
        $this->withInstance(status: 'running');
        Cache::put('linode_poll_catalog_'.$this->server->id, true, 3300);

        $events = 0;
        Http::fake(function ($request) use (&$events) {
            $url = $request->url();

            if (str_contains($url, '/account/events')) {
                $events++;

                return Http::response(['data' => [], 'page' => 1, 'pages' => 1], 200);
            }
            if (str_ends_with($url, '/backups')) {
                return Http::response([], 200);
            }
            if (str_ends_with($url, '/stats')) {
                return Http::response(['data' => ['cpu' => [], 'io' => ['io' => [], 'swap' => []]]], 200);
            }
            if (str_ends_with($url, '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 1000, 'billable' => 0], 200);
            }
            if (str_contains($url, '/regions') || str_contains($url, '/linode/types') || preg_match('#/images(\?|$)#', $url)) {
                return Http::response(['data' => [], 'page' => 1, 'pages' => 1], 200);
            }

            return Http::response(['id' => 123, 'status' => 'running', 'specs' => ['disk' => 1024]], 200);
        });

        // Two page views in one hour: the second is served by the short
        // live-snapshot cache, and the activity is read from the cache the
        // first call warmed, not fetched again. The catalog is pre-warmed, so
        // the first call sends 3 usage GETs + events + backups.
        $this->module->snapshot($this->service);
        $this->module->snapshot($this->service);
        Http::assertSentCount(5);
        $this->travel(20)->seconds();
        $this->module->snapshot($this->service);

        $this->assertSame(1, $events);
    }

    public function test_a_failed_hourly_refresh_is_not_marked_complete(): void
    {
        $this->withInstance(status: 'running');
        $instanceOk = false;

        Http::fake(function ($request) use (&$instanceOk) {
            $url = $request->url();

            if (str_ends_with($url, '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 1000, 'billable' => 0], 200);
            }
            if (str_ends_with($url, '/stats')) {
                return Http::response(['data' => ['cpu' => []]], 200);
            }
            if (str_ends_with($url, '/instances/123')) {
                return $instanceOk
                    ? Http::response(['id' => 123, 'status' => 'running', 'specs' => ['disk' => 1024]], 200)
                    : Http::response([], 500);
            }

            return Http::response(['data' => [], 'page' => 1, 'pages' => 1], 200);
        });

        $this->module->snapshot($this->service);
        $this->assertFalse(Cache::has('linode_poll_'.$this->service->id));

        // The next poll with a working instance read completes it.
        $instanceOk = true;
        $this->module->snapshot($this->service);
        $this->assertTrue(Cache::has('linode_poll_'.$this->service->id));
    }

    public function test_the_hourly_refresh_does_not_run_twice_when_its_lock_is_held(): void
    {
        $this->withInstance(status: 'running');

        $lock = Cache::lock('linode_poll_'.$this->service->id.'.lock', 60);
        $this->assertTrue($lock->get());

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_ends_with($url, '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 1000, 'billable' => 0], 200);
            }
            if (str_ends_with($url, '/stats')) {
                return Http::response(['data' => ['cpu' => []]], 200);
            }

            return Http::response(['id' => 123, 'status' => 'running', 'specs' => ['disk' => 1024]], 200);
        });

        try {
            $this->module->snapshot($this->service);

            // Only the three usage reads: no events, backups or catalog work.
            Http::assertSentCount(3);
        } finally {
            $lock->release();
        }
    }

    public function test_a_stats_body_without_io_keeps_the_tiles_waiting(): void
    {
        $this->withInstance();

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/stats')) {
                return Http::response(['data' => [
                    'cpu' => [[1000, 5]],
                    'netv4' => ['in' => [], 'out' => []],
                ]], 200);
            }

            if (str_ends_with($request->url(), '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 0, 'billable' => 0], 200);
            }

            return Http::response(['id' => 123, 'status' => 'running', 'specs' => ['disk' => 1024, 'transfer' => 1000]], 200);
        });

        $snapshot = $this->module->snapshot($this->service);

        // The keys are still there (the strip keeps the tiles) with no value.
        $this->assertArrayHasKey('disk_io', $snapshot);
        $this->assertNull($snapshot['disk_io']['used']);
        $this->assertArrayHasKey('swap', $snapshot);
        $this->assertNull($snapshot['swap']['used']);
    }

    public function test_an_idle_swap_reading_is_zero_not_blank(): void
    {
        $this->withInstance();

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/stats')) {
                return Http::response(['data' => [
                    'cpu' => [[1000, 5]],
                    'io' => ['io' => [[1000, 12.5]], 'swap' => [[1000, 0]]],
                    'netv4' => ['in' => [], 'out' => []],
                ]], 200);
            }

            if (str_ends_with($request->url(), '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 0, 'billable' => 0], 200);
            }

            return Http::response(['id' => 123, 'status' => 'running', 'specs' => ['disk' => 1024, 'transfer' => 1000]], 200);
        });

        $snapshot = $this->module->snapshot($this->service);

        // Swap not in use is a real reading of 0, not a missing value.
        $this->assertSame(0, $snapshot['swap']['used']);
        $this->assertSame(750, $snapshot['disk_io']['used']);
    }

    public function test_a_fractional_io_rate_survives_whole_number_storage(): void
    {
        $this->withInstance();

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/stats')) {
                // Sub-1 blocks/s averages (the docs example is 0.19): kept as
                // blocks/s these truncate to 0 in PNLCS's whole-number storage.
                return Http::response(['data' => [
                    'cpu' => [[1000, 5]],
                    'io' => ['io' => [[[1000, 0.19]]], 'swap' => [[[1000, 0.05]]]],
                    'netv4' => ['in' => [], 'out' => []],
                ]], 200);
            }

            if (str_ends_with($request->url(), '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 0, 'billable' => 0], 200);
            }

            return Http::response(['id' => 123, 'status' => 'running', 'specs' => ['disk' => 1024, 'transfer' => 1000]], 200);
        });

        $snapshot = $this->module->snapshot($this->service);

        // 0.19 blocks/s = 11.4 blocks/min -> 11; 0.05 -> 3. Neither is 0.
        $this->assertSame(11, $snapshot['disk_io']['used']);
        $this->assertSame(3, $snapshot['swap']['used']);
    }

    public function test_the_access_page_merges_addresses_and_network_into_one_card(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_ipv4' => '203.0.113.42',
            'linode_ipv6' => '2600:3c04::1/128',
            'linode_private_ipv4' => '192.168.130.10',
            'linode_ips' => [
                ['address' => '203.0.113.42', 'type' => 'ipv4', 'public' => true, 'rdns' => '',
                 'gateway' => '203.0.113.1', 'prefix' => 24, 'subnet_mask' => '255.255.255.0'],
                ['address' => '2600:3c04::1', 'type' => 'ipv6', 'public' => true, 'rdns' => '',
                 'gateway' => 'fe80::1', 'prefix' => 64, 'subnet_mask' => 'ffff:ffff:ffff:ffff::'],
                ['address' => 'fe80::1', 'type' => 'ipv6', 'public' => false, 'rdns' => '',
                 'gateway' => 'fe80::1', 'prefix' => 64, 'subnet_mask' => 'ffff:ffff:ffff:ffff::'],
            ],
        ]);
        $this->service->update(['status' => 'active']);

        $access = $this->renderClient('access');

        // Each address has its own copy button.
        $this->assertStringContainsString('aria-label="Copy primary IPv4 address"', $access);
        $this->assertStringContainsString('aria-label="Copy private IPv4 address"', $access);
        $this->assertStringContainsString('aria-label="Copy SSH command"', $access);

        // One card: the interface details sit beside each address.
        $this->assertStringContainsString('vps-block-title">Addresses &amp; network', $access);
        $this->assertStringNotContainsString('vps-block-title">Network', $access);
        $this->assertStringContainsString('vps-net-h">Prefix / mask', $access);
        $this->assertStringContainsString('gateway 203.0.113.1', $access);
        $this->assertStringContainsString('255.255.255.0', $access);

        // Every address appears once: the record's IPv6 (with /128) and the
        // synced IPv6 are the same address, and the link-local is listed.
        $this->assertSame(1, substr_count($access, 'data-copy="203.0.113.42"'));
        $this->assertSame(1, substr_count($access, 'data-copy="2600:3c04::1"'));
        $this->assertStringContainsString('data-copy="fe80::1"', $access);

        // Reverse DNS is grouped under its own heading.
        $this->assertStringContainsString('vps-block-title">Reverse DNS', $access);
    }

    // ─────────────────────────── package change pending marker ───────────────────────────

    public function test_change_package_failure_keeps_the_pending_marker_and_logs(): void
    {
        $this->withInstance(status: 'running', data: ['linode_type' => 'g6-nanode-1']);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-nanode-1', 'status' => 'running',
                'backups' => ['enabled' => false],
            ], 200),
            'api.linode.com/v4/linode/instances/123/resize' => Http::response([], 200),
            'api.linode.com/v4/linode/instances/123/backups/enable' => Http::response([], 500),
        ]);

        $result = $this->module->changePackage($this->service, [
            'config_options' => ['package_name' => 'g6-standard-4', 'linode_backups' => '1'],
        ]);

        $this->assertFalse($result['success']);
        $data = $this->service->refresh()->module_data;
        $marker = $data['linode_package_change_pending'] ?? null;
        $this->assertIsArray($marker);
        $this->assertSame('g6-standard-4', $marker['target_type']);
        $this->assertTrue($marker['backups_intent']);
        $this->assertContains('resize', $marker['steps']);
        // The completed step was persisted and the failed one is attempted.
        $this->assertSame('g6-standard-4', $data['linode_type']);

        $entry = ModuleLog::where('service_id', $this->service->id)
            ->where('action', 'changePackage')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($entry);
        $this->assertFalse((bool) (json_decode((string) $entry->response, true)['ok'] ?? true));
    }

    public function test_change_package_success_clears_the_pending_marker(): void
    {
        $this->withInstance(status: 'running', data: ['linode_type' => 'g6-nanode-1']);

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-nanode-1', 'status' => 'running',
                'backups' => ['enabled' => false],
            ], 200),
            'api.linode.com/v4/linode/instances/123/resize' => Http::response([], 200),
        ]);

        $result = $this->module->changePackage($this->service, [
            'config_options' => ['package_name' => 'g6-standard-4'],
        ]);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertArrayNotHasKey('linode_package_change_pending', $this->service->refresh()->module_data);
    }

    public function test_a_completed_upgrade_with_a_marker_writes_a_reconciliation_alert(): void
    {
        require dirname(__DIR__).'/hooks.php';
        app(\App\Services\Module\ModuleRegistry::class)->registerServer('linode', LinodeModule::class);

        $this->withInstance(status: 'running', data: [
            'linode_package_change_pending' => ['target_type' => 'g6-standard-4', 'steps' => ['resize']],
        ]);
        $upgrade = Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'product',
            'rel_id' => $this->service->id,
            'original_value' => (string) $this->service->product_id,
            'new_value' => (string) $this->service->product_id,
            'amount' => 5.0,
            'status' => 'pending',
        ]);

        $upgrade->update(['status' => 'completed']);

        $entry = ModuleLog::where('service_id', $this->service->id)
            ->where('action', 'changePackageReconcile')
            ->first();
        $this->assertNotNull($entry);
        $this->assertSame((string) $upgrade->id, (string) (json_decode((string) $entry->request, true)['upgrade_id'] ?? ''));
    }

    public function test_a_completed_upgrade_without_a_marker_is_not_flagged(): void
    {
        require dirname(__DIR__).'/hooks.php';
        app(\App\Services\Module\ModuleRegistry::class)->registerServer('linode', LinodeModule::class);

        $this->withInstance(status: 'running');
        $upgrade = Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'product',
            'rel_id' => $this->service->id,
            'original_value' => (string) $this->service->product_id,
            'new_value' => (string) $this->service->product_id,
            'amount' => 5.0,
            'status' => 'pending',
        ]);

        $upgrade->update(['status' => 'completed']);

        $this->assertSame(0, ModuleLog::where('action', 'changePackageReconcile')->count());
    }

    public function test_completed_upgrade_reconciliation_skips_non_linode_services(): void
    {
        require dirname(__DIR__).'/hooks.php';
        app(\App\Services\Module\ModuleRegistry::class)->registerServer('linode', LinodeModule::class);

        $this->withInstance(status: 'running', data: [
            'linode_package_change_pending' => ['target_type' => 'g6-standard-4'],
        ]);
        $this->service->product->update(['server_type' => 'proxmox']);
        $this->service->server->update(['type' => 'proxmox']);
        $upgrade = Upgrade::create([
            'client_id' => $this->service->client_id,
            'type' => 'product',
            'rel_id' => $this->service->id,
            'original_value' => (string) $this->service->product_id,
            'new_value' => (string) $this->service->product_id,
            'amount' => 5.0,
            'status' => 'pending',
        ]);

        $upgrade->update(['status' => 'completed']);

        $this->assertSame(0, ModuleLog::where('action', 'changePackageReconcile')->count());
    }

    public function test_server_retry_package_change_is_idempotent_when_steps_already_applied(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_type' => 'g6-standard-4',
            'linode_backups_enabled' => true,
            'linode_private_ipv4' => '192.168.130.10',
            'linode_package_change_pending' => [
                'target_type' => 'g6-standard-4',
                'backups_intent' => true,
                'private_ip_intent' => true,
                'image_target' => '',
                'steps' => ['resize', 'backups', 'private_ipv4'],
            ],
        ]);
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/admin/services/'.$this->service->id,
            'POST',
            ['confirm' => 'web01.example.com']
        ));

        Http::fake([
            'api.linode.com/v4/linode/instances/123' => Http::response([
                'id' => 123, 'type' => 'g6-standard-4', 'status' => 'running',
                'backups' => ['enabled' => true], 'image' => 'linode/ubuntu24.04',
            ], 200),
        ]);

        $result = $this->module->serverRetryPackageChange($this->service);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertStringContainsString('Nothing on the server needed changing.', $result['message']);
        Http::assertNotSent(fn ($request) => in_array($request->method(), ['POST', 'DELETE'], true));
        $this->assertArrayNotHasKey('linode_package_change_pending', $this->service->refresh()->module_data);
    }

    public function test_server_retry_package_change_refuses_without_a_marker(): void
    {
        $this->withInstance(status: 'running');
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/admin/services/'.$this->service->id,
            'POST',
            ['confirm' => 'web01.example.com']
        ));

        Http::fake();

        $result = $this->module->serverRetryPackageChange($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('NO_PENDING_CHANGE', $result['error_code']);
        Http::assertNothingSent();
    }

    public function test_server_retry_package_change_needs_the_typed_confirmation(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_package_change_pending' => ['target_type' => 'g6-standard-4'],
        ]);
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/admin/services/'.$this->service->id,
            'POST',
            ['confirm' => 'not-the-hostname']
        ));

        Http::fake();

        $result = $this->module->serverRetryPackageChange($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('CONFIRM_MISMATCH', $result['error_code']);
        Http::assertNothingSent();
    }

    // ─────────────────────────── transfer billing corroboration ───────────────────────────

    public function test_transfer_reset_corroborated_by_a_billable_drop_is_not_flagged(): void
    {
        $this->withInstance(status: 'running');
        $this->enableTransferOverage(0.10);

        $state = ['used' => 1600 * 1073741824, 'billable' => 600];
        $this->fakeTransferState($state);

        $firstMonth = now('UTC')->startOfMonth()->subMonth()->addDays(5);
        $this->travelTo($firstMonth);
        $this->module->usageUpdate($this->server);
        $this->assertSame(1, BillableItem::count());

        // The counter drops but the provider's billable stays put until the
        // confirming reading, whose drop corroborates the inferred reset.
        $this->travelTo($firstMonth->copy()->addMonth()->addDays(2));
        $state['used'] = 10 * 1073741824;
        $this->module->usageUpdate($this->server);
        $state['used'] = 20 * 1073741824;
        $state['billable'] = 0;
        $this->module->usageUpdate($this->server);

        $this->assertSame(0, ModuleLog::where('action', 'transferBillingReconcile')->count());
        $this->assertSame(1, BillableItem::count());
    }

    public function test_transfer_reset_without_a_billable_drop_is_logged_but_not_billed_again(): void
    {
        $this->withInstance(status: 'running');
        $this->enableTransferOverage(0.10);

        $state = ['used' => 1600 * 1073741824, 'billable' => 600];
        $this->fakeTransferState($state);

        $firstMonth = now('UTC')->startOfMonth()->subMonth()->addDays(5);
        $this->travelTo($firstMonth);
        $this->module->usageUpdate($this->server);

        $this->travelTo($firstMonth->copy()->addMonth()->addDays(2));
        $state['used'] = 10 * 1073741824;
        $this->module->usageUpdate($this->server);
        $state['used'] = 20 * 1073741824;
        $this->module->usageUpdate($this->server);

        $entry = ModuleLog::where('action', 'transferBillingReconcile')->first();
        $this->assertNotNull($entry);
        $this->assertSame('billable_does_not_corroborate', (json_decode((string) $entry->response, true)['flag'] ?? ''));
        $this->assertSame(1, BillableItem::count());
    }

    public function test_a_billable_drop_without_a_reset_is_flagged(): void
    {
        $this->withInstance(status: 'running');
        $this->enableTransferOverage(0.10);

        $state = ['used' => 1600 * 1073741824, 'billable' => 600];
        $this->fakeTransferState($state);

        $this->module->usageUpdate($this->server);

        // Same month, low reading: a candidate only, and with the provider's
        // billable dropping ahead of the ledger this is flagged.
        $state['used'] = 10 * 1073741824;
        $state['billable'] = 0;
        $this->module->usageUpdate($this->server);

        $this->assertSame(1, ModuleLog::where('action', 'transferBillingReconcile')->count());
        $this->assertSame(1, BillableItem::count());
    }

    public function test_a_disagreement_is_reported_once_until_the_readings_agree_again(): void
    {
        $this->withInstance(status: 'running');
        $this->enableTransferOverage(0.10);

        $state = ['used' => 1600 * 1073741824, 'billable' => 600];
        $this->fakeTransferState($state);

        $firstMonth = now('UTC')->startOfMonth()->subMonth()->addDays(5);
        $this->travelTo($firstMonth);
        $this->module->usageUpdate($this->server);

        $this->travelTo($firstMonth->copy()->addMonth()->addDays(2));
        $state['used'] = 10 * 1073741824;
        $this->module->usageUpdate($this->server);

        // The confirmed rollover with an unchanged billable reading is the
        // first disagreement: one row, and the one-shot flag is set.
        $this->travelTo($firstMonth->copy()->addMonth()->addDays(4));
        $state['used'] = 20 * 1073741824;
        $this->module->usageUpdate($this->server);
        $this->assertSame(1, ModuleLog::where('action', 'transferBillingReconcile')->count());

        // The next poll still disagrees: the flag throttles the reporting.
        $this->travelTo($firstMonth->copy()->addMonth()->addDays(6));
        $state['used'] = 30 * 1073741824;
        $this->module->usageUpdate($this->server);
        $this->assertSame(1, ModuleLog::where('action', 'transferBillingReconcile')->count());

        // A rise (no drop, no reset) agrees: the flag clears silently.
        $this->travelTo($firstMonth->copy()->addMonth()->addDays(8));
        $state['billable'] = 700;
        $this->module->usageUpdate($this->server);
        $this->assertSame(1, ModuleLog::where('action', 'transferBillingReconcile')->count());
        $data = $this->service->fresh()->module_data;
        $this->assertArrayNotHasKey('linode_transfer_reconcile_flag', is_array($data) ? $data : []);

        // A fresh drop without a reset is a new disagreement: reported once more.
        $this->travelTo($firstMonth->copy()->addMonth()->addDays(10));
        $state['billable'] = 300;
        $this->module->usageUpdate($this->server);
        $this->assertSame(2, ModuleLog::where('action', 'transferBillingReconcile')->count());
    }

    public function test_legacy_rate_recovery_reads_only_this_services_own_charges(): void
    {
        $this->withInstance(status: 'running');
        $this->enableTransferOverage(0.10);
        $label = $this->service->domain ?: '#'.$this->service->id;

        // A sibling service of the same client was billed at a different rate;
        // this service's own charge history says $0.2/GB and wins.
        BillableItem::create([
            'client_id' => $this->service->client_id,
            'description' => 'Transfer overage: 300 GB @ $0.15/GB - otherserver.example.com',
            'amount' => 45,
            'due_date' => now()->toDateString(),
        ]);
        BillableItem::create([
            'client_id' => $this->service->client_id,
            'description' => 'Transfer overage: 50 GB @ $0.2/GB - '.$label,
            'amount' => 10,
            'due_date' => now()->toDateString(),
        ]);
        $this->service->fresh()->update(['module_data' => $this->service->module_data + [
            'linode_transfer_seen_gb' => 1200,
            'linode_transfer_billed_gb' => 0,
        ]]);

        $state = ['used' => 1200 * 1073741824, 'billable' => 200];
        $this->fakeTransferState($state);
        $this->module->usageUpdate($this->server);

        $charged = BillableItem::where('description', 'like', '%@ $0.2/GB%')->exists();
        $this->assertTrue($charged, 'Expected the recovered own-service rate of $0.2/GB to be used.');
        $this->assertSame(0, BillableItem::where('description', 'like', '%@ $0.15/GB%')->where('description', 'like', '%web01.example.com%')->count());
    }

    public function test_legacy_rate_recovery_ignores_a_siblings_charges(): void
    {
        $this->withInstance(status: 'running');
        $this->enableTransferOverage(0.10);
        $label = $this->service->domain ?: '#'.$this->service->id;

        // Only the sibling service's charges exist: no rate can be recovered
        // for this service, so the current product rate applies.
        BillableItem::create([
            'client_id' => $this->service->client_id,
            'description' => 'Transfer overage: 300 GB @ $0.15/GB - otherserver.example.com',
            'amount' => 45,
            'due_date' => now()->toDateString(),
        ]);
        $this->service->fresh()->update(['module_data' => $this->service->module_data + [
            'linode_transfer_seen_gb' => 1200,
            'linode_transfer_billed_gb' => 0,
        ]]);

        $state = ['used' => 1200 * 1073741824, 'billable' => 200];
        $this->fakeTransferState($state);
        $this->module->usageUpdate($this->server);

        $this->assertTrue(BillableItem::where('description', 'like', '%@ $0.1/GB%')->exists(), 'Expected the fallback product rate of $0.1/GB.');
        $this->assertFalse(
            BillableItem::where('description', 'like', '%@ $0.15/GB% - '.$label)->exists(),
            'The sibling rate must not be recovered for this service.'
        );
    }

    // ─────────────────────────── transfer re-baseline ───────────────────────────

    public function test_server_rebaseline_transfer_reanchors_the_ledger(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_transfer_seen_bytes' => 2000 * 1073741824,
            'linode_transfer_pending_cents' => 700,
            'linode_transfer_billed_cents' => 500,
            'linode_transfer_pending_rates' => ['0.1' => 700],
            'linode_transfer_reset_floor_bytes' => 1500 * 1073741824,
            'linode_transfer_reset_candidate_bytes' => 10 * 1073741824,
            'linode_transfer_high_water_month' => '2026-11',
            'linode_transfer_reset_candidate_month' => '2026-12',
        ]);
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/admin/services/'.$this->service->id,
            'POST',
            ['confirm' => 'web01.example.com']
        ));

        Http::fake([
            'api.linode.com/v4/linode/instances/123/transfer' => Http::response([
                'used' => 800 * 1073741824,
                'quota' => 1000,
                'billable' => 0,
            ], 200),
        ]);

        $result = $this->module->serverRebaselineTransfer($this->service);

        $this->assertTrue($result['success'], $result['message']);
        $data = $this->service->refresh()->module_data;
        $this->assertSame(800 * 1073741824, $data['linode_transfer_seen_bytes']);
        $this->assertSame(0, $data['linode_transfer_pending_cents']);
        $this->assertSame(500, $data['linode_transfer_billed_cents']);
        $this->assertArrayNotHasKey('linode_transfer_reset_floor_bytes', $data);
        $this->assertArrayNotHasKey('linode_transfer_reset_candidate_bytes', $data);
        $this->assertArrayNotHasKey('linode_transfer_reset_candidate_month', $data);
        $this->assertArrayNotHasKey('linode_transfer_pending_rates', $data);
        $this->assertSame(now('UTC')->format('Y-m'), $data['linode_transfer_high_water_month']);
        $this->assertNotNull(ModuleLog::where('action', 'serverRebaselineTransfer')->first());
    }

    public function test_server_rebaseline_transfer_uses_module_data_from_the_locked_row(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_transfer_billed_cents' => 500,
        ]);
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/admin/services/'.$this->service->id,
            'POST',
            ['confirm' => 'web01.example.com']
        ));

        // Keep the action's Service instance stale while a different writer
        // updates the persisted ledger before the row is locked.
        $persisted = Service::query()->findOrFail($this->service->id);
        $data = $persisted->module_data;
        $data['linode_transfer_billed_cents'] = 900;
        $persisted->forceFill(['module_data' => $data])->save();

        Http::fake([
            'api.linode.com/v4/linode/instances/123/transfer' => Http::response([
                'used' => 800 * 1073741824,
                'quota' => 1000,
                'billable' => 0,
            ], 200),
        ]);

        $result = $this->module->serverRebaselineTransfer($this->service);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(900, $this->service->fresh()->module_data['linode_transfer_billed_cents']);
    }

    public function test_server_rebaseline_transfer_fails_if_the_service_row_disappears(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_transfer_billed_cents' => 500,
        ]);
        $serviceId = $this->service->id;
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/admin/services/'.$serviceId,
            'POST',
            ['confirm' => 'web01.example.com']
        ));

        Http::fake(function () use ($serviceId) {
            Service::query()->whereKey($serviceId)->delete();

            return Http::response([
                'used' => 800 * 1073741824,
                'quota' => 1000,
                'billable' => 0,
            ], 200);
        });

        $result = $this->module->serverRebaselineTransfer($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('SERVICE_NOT_FOUND', $result['error_code']);
    }

    public function test_server_rebaseline_transfer_refuses_when_the_provider_read_fails(): void
    {
        $this->withInstance(status: 'running', data: [
            'linode_transfer_seen_bytes' => 2000 * 1073741824,
        ]);
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/admin/services/'.$this->service->id,
            'POST',
            ['confirm' => 'web01.example.com']
        ));

        Http::fake([
            'api.linode.com/v4/linode/instances/123/transfer' => Http::response([], 500),
        ]);

        $result = $this->module->serverRebaselineTransfer($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame(2000 * 1073741824, $this->service->refresh()->module_data['linode_transfer_seen_bytes']);
    }

    public function test_server_rebaseline_transfer_needs_the_typed_confirmation(): void
    {
        $this->withInstance(status: 'running');
        $this->app->instance('request', \Illuminate\Http\Request::create(
            '/admin/services/'.$this->service->id,
            'POST',
            ['confirm' => 'not-the-hostname']
        ));

        Http::fake();

        $result = $this->module->serverRebaselineTransfer($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('CONFIRM_MISMATCH', $result['error_code']);
        Http::assertNothingSent();
    }

    // ─────────────────────────── store specs warm ───────────────────────────

    public function test_hourly_warm_populates_the_store_specs_cache(): void
    {
        Cache::forget('linode_store_specs_v1');
        Cache::forget('linode_store_last_specs_v1');

        $this->withInstance(status: 'running');

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, '/linode/types')) {
                return Http::response([
                    'data' => [['id' => 'g6-standard-2', 'vcpus' => 2, 'memory' => 4096, 'disk' => 81920, 'transfer' => 4000]],
                    'page' => 1, 'pages' => 1, 'results' => 1,
                ], 200);
            }
            if (str_ends_with($url, '/transfer')) {
                return Http::response(['used' => 0, 'quota' => 1000, 'billable' => 0], 200);
            }
            if (str_ends_with($url, '/stats')) {
                return Http::response(['data' => ['cpu' => []]], 200);
            }

            return Http::response([
                'data' => [['id' => 123, 'label' => 'web01', 'status' => 'running', 'ipv4' => ['203.0.113.42'], 'specs' => ['disk' => 1024, 'transfer' => 1000]]],
                'page' => 1, 'pages' => 1, 'results' => 1,
            ], 200);
        });

        $this->module->snapshot($this->service);

        $this->assertTrue(Cache::has('linode_store_specs_v1'));
        $specs = Cache::get('linode_store_specs_v1');
        $this->assertSame(4096, $specs['g6-standard-2']['memory']);
    }

    public function test_after_a_warm_a_storefront_catalogue_performs_no_http(): void
    {
        Cache::forget('linode_store_specs_v1');
        Cache::forget('linode_store_last_specs_v1');

        $product = $this->service->product;
        $product->group->update(['hidden' => false]);
        $product->update(['config_options' => ['package_name' => 'g6-standard-2']]);

        Http::fake(['*/linode/types*' => Http::response(['data' => [[
            'id' => 'g6-standard-2', 'vcpus' => 2, 'memory' => 4096, 'disk' => 81920, 'transfer' => 4000,
        ]]])]);

        \Modules\Servers\Linode\StorePlans::warm();
        $this->assertTrue(Cache::has('linode_store_specs_v1'));

        Http::fake();
        $cards = \Modules\Servers\Linode\StorePlans::cards();
        Http::assertNothingSent();
        $this->assertContains('4 GB RAM', array_column($cards[route('client.store.configure', $product, false)]['rows'], 1));
    }

    // ─────────────────────────── helpers ───────────────────────────

    /**
     * The customer panel, optionally as one of its section sub-pages
     * (?vps_section=<key>), which is how the card links them.
     */
    private function renderClient(string $section = ''): string
    {
        $this->app['request']->merge(['vps_section' => $section]);

        return (string) $this->module->clientAreaPanel($this->service);
    }

    /**
     * The catalog the customer card reads (normally warmed by the hourly
     * usage run), so a test does not need a full poll to assert labels.
     *
     * @param  array<string, string>  $regions
     * @param  array<string, string>  $images
     */
    private function seedCardCatalog(array $regions = [], array $images = []): void
    {
        Cache::put('linode_card_catalog_'.$this->server->id, [
            'regions' => $regions,
            'types' => [],
            'images' => $images,
            'all_images' => $images,
        ], now()->addHours(2));
    }

    /**
     * A transfer reading plus the instance listing the usage poll reads.
     */
    private function fakeTransfer(int $quotaGb, int $usedGb): void
    {
        Http::fake(function ($request) use ($quotaGb, $usedGb) {
            if (str_contains($request->url(), '/transfer')) {
                return Http::response([
                    'used' => $usedGb * 1073741824,
                    'quota' => $quotaGb,
                    'billable' => max(0, $usedGb - $quotaGb),
                ], 200);
            }

            return Http::response([
                'data' => [['id' => 123, 'label' => 'web01', 'status' => 'running', 'ipv4' => ['203.0.113.42'], 'specs' => ['disk' => 1024, 'transfer' => $quotaGb]]],
                'page' => 1, 'pages' => 1, 'results' => 1,
            ], 200);
        });
    }

    /** The same, with an exact byte reading that a test can change between polls. */
    private function fakeTransferBytes(int $quotaGb, callable $usedBytes): void
    {
        Http::fake(function ($request) use ($quotaGb, $usedBytes) {
            if (str_contains($request->url(), '/transfer')) {
                $used = (int) $usedBytes();

                return Http::response([
                    'used' => $used,
                    'quota' => $quotaGb,
                    'billable' => max(0, (int) floor($used / 1073741824) - $quotaGb),
                ], 200);
            }

            return Http::response([
                'data' => [['id' => 123, 'label' => 'web01', 'status' => 'running', 'ipv4' => ['203.0.113.42'], 'specs' => ['disk' => 1024, 'transfer' => $quotaGb]]],
                'page' => 1, 'pages' => 1, 'results' => 1,
            ], 200);
        });
    }

    /**
     * A transfer reading whose used bytes and provider-billable GB a test can
     * move independently between polls, plus the instance listing.
     *
     * @param  array{used: int, billable: int}  $state
     */
    private function fakeTransferState(array &$state): void
    {
        Http::fake(function ($request) use (&$state) {
            $url = $request->url();
            if (str_contains($url, '/transfer')) {
                return Http::response([
                    'used' => $state['used'],
                    'quota' => 1000,
                    'billable' => $state['billable'],
                ], 200);
            }
            if (str_ends_with($url, '/stats')) {
                return Http::response(['data' => ['cpu' => []]], 200);
            }

            return Http::response([
                'data' => [['id' => 123, 'label' => 'web01', 'status' => 'running', 'ipv4' => ['203.0.113.42'], 'specs' => ['disk' => 1024, 'transfer' => 1000]]],
                'page' => 1, 'pages' => 1, 'results' => 1,
            ], 200);
        });
    }

    /** Turn the module's own transfer overage on for the service's product. */
    private function enableTransferOverage(float $rateGb): void
    {
        $this->service->product->update(['config_options' => [
            'package_name' => 'g6-standard-2',
            'linode_overage_enabled' => 1,
            'linode_egress_cost_gb' => $rateGb,
            'linode_egress_markup_gb' => 0,
        ]]);
    }

    /**
     * A Linode catalog the module can read: one type, the given regions
     * (id => label) and images, and region availability for the plan the
     * suite's product sells (g6-standard-2).
     *
     * @param  array<string, string|array>  $images
     * @param  array<string, string>  $regions
     * @param  array<string, bool>  $availability
     */
    private function fakeCatalog(array $images = [], array $regions = [], array $availability = []): void
    {
        if ($images === []) {
            $images = ['linode/ubuntu24.04' => 'Ubuntu 24.04'];
        }
        if ($regions === []) {
            $regions = ['us-east' => 'Newark, NJ'];
        }
        if ($availability === []) {
            $availability = ['us-east' => true];
        }

        $visibleImages = [];
        $allImages = [];
        foreach ($images as $id => $rawLabel) {
            $label = is_array($rawLabel) ? (string) ($rawLabel['label'] ?? $id) : (string) $rawLabel;
            $status = is_array($rawLabel) ? (string) ($rawLabel['status'] ?? 'available') : 'available';
            $deprecated = is_array($rawLabel) ? (bool) ($rawLabel['deprecated'] ?? false) : false;
            $isPublic = is_array($rawLabel) ? (bool) ($rawLabel['is_public'] ?? str_starts_with((string) $id, 'linode/')) : str_starts_with((string) $id, 'linode/');
            if ($status === 'available') {
                $allImages[$id] = $label;
                if ($isPublic && ! $deprecated && preg_match('/\b(kubernetes|kube|lke)\b/i', $id.' '.$label) !== 1) {
                    $visibleImages[$id] = $label;
                }
            }
        }
        Cache::put('linode_catalog_'.$this->server->id, [
            'regions' => $regions,
            'types' => ['g6-nanode-1' => 'Nanode 1GB', 'g6-standard-2' => 'Standard 2GB'],
            'images' => $visibleImages,
            'all_images' => $allImages,
        ], now()->addMinutes(5));

        Http::fake(function ($request) use ($images, $regions, $availability) {
            $url = $request->url();

            if (str_contains($url, 'regions/availability')) {
                $rows = [];
                foreach ($availability as $region => $canHost) {
                    $rows[] = ['region' => $region, 'plan' => 'g6-standard-2', 'available' => $canHost];
                }

                return Http::response(['data' => $rows, 'page' => 1, 'pages' => 1, 'results' => count($rows)], 200);
            }

            if (str_contains($url, '/regions')) {
                $rows = [];
                foreach ($regions as $id => $label) {
                    $rows[] = ['id' => $id, 'label' => $label, 'capabilities' => ['Linodes'], 'status' => 'ok'];
                }

                return Http::response(['data' => $rows, 'page' => 1, 'pages' => 1, 'results' => count($rows)], 200);
            }

            if (str_contains($url, '/linode/types')) {
                return Http::response([
                    'data' => [['id' => 'g6-nanode-1', 'label' => 'Nanode 1GB', 'memory' => 1024, 'vcpus' => 1, 'disk' => 25600, 'price' => ['monthly' => 5, 'hourly' => 0.0075]]],
                    'page' => 1, 'pages' => 1, 'results' => 1,
                ], 200);
            }

            $rows = [];
            foreach ($images as $id => $label) {
                $row = ['id' => $id, 'label' => $label, 'status' => 'available'];
                if (is_array($label)) {
                    $row = array_merge($row, $label);
                }
                $rows[] = $row;
            }

            return Http::response(['data' => $rows, 'page' => 1, 'pages' => 1, 'results' => count($rows)], 200);
        });
    }

    /**
     * @return array{0: ConfigOption, 1: ConfigOptionSub, 2: ConfigOptionSub}
     */
    private function backupsOptionsFor(Product $product): array
    {
        $group = ConfigOptionGroup::create(['name' => 'Same-product options']);
        $product->configOptionGroups()->attach($group->id);
        $option = ConfigOption::create([
            'group_id' => $group->id,
            'option_name' => 'linode_backups|Backups',
            'option_type' => 'dropdown',
        ]);
        $on = ConfigOptionSub::create(['config_id' => $option->id, 'option_name' => '1|Enable backups', 'sort_order' => 1]);
        $off = ConfigOptionSub::create(['config_id' => $option->id, 'option_name' => '0|No backups', 'sort_order' => 2]);

        return [$option, $on, $off];
    }

    private function withInstance(int $id = 123, ?string $status = null, array $data = []): void
    {
        $data = array_merge(['linode_id' => $id], $data);
        if ($status !== null) {
            $data['linode_status'] = $status;
        }

        // An instance exists only for a live service; the usage poll and the
        // customer card both key off that.
        $this->service->forceFill(['status' => 'active', 'module_data' => $data])->save();
        $this->service->refresh();
    }

    private function setInstanceStatus(string $status): void
    {
        $data = $this->service->module_data;
        $data['linode_status'] = $status;
        $this->service->forceFill(['module_data' => $data])->save();
        $this->service->refresh();
    }
}
