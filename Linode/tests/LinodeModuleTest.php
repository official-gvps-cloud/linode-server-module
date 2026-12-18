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
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Servers\Linode\LinodeModule;

/**
 * Runs inside a PNLCS install:
 *
 *   cd modules/Servers/Linode
 *   ../../../../vendor/bin/phpunit -c phpunit.xml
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
        $this->withInstance();

        Http::fake([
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
                || str_contains($url, '/account/events') || str_ends_with($url, '/backups')) {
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
            ['serverRefresh', 'serverReboot', 'serverShutdown', 'serverSnapshot', 'serverRestore', 'serverRebuild', 'serverRename', 'serverRdns'],
            array_keys($this->module->clientFunctions($this->service)),
        );
        $this->assertSame(
            ['serverShutdown', 'serverReboot', 'serverSnapshot', 'serverRefresh'],
            array_keys($this->module->adminActions($this->service)),
        );

        $this->setInstanceStatus('offline');
        $this->assertSame(
            ['serverRefresh', 'serverBoot', 'serverSnapshot', 'serverRestore', 'serverRebuild', 'serverRename', 'serverRdns', 'serverPassword'],
            array_keys($this->module->clientFunctions($this->service)),
        );

        // A busy (or not yet known) status no longer leaves the card with
        // nothing: refreshing is exactly what a stale "provisioning" needs.
        $this->setInstanceStatus('provisioning');
        $this->assertSame(['serverRefresh', 'serverRename', 'serverRdns'], array_keys($this->module->clientFunctions($this->service)));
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

    public function test_rate_limit_is_retried_once_and_reports_the_wait(): void
    {
        Http::fake([
            'api.linode.com/v4/account' => Http::sequence()
                ->push([], 429, ['Retry-After' => '7'])
                ->push([], 429, ['Retry-After' => '7']),
        ]);

        $result = (new \Modules\Servers\Linode\LinodeClient('test-token'))->get('account');

        $this->assertFalse($result['ok']);
        $this->assertSame(429, $result['status']);
        $this->assertSame(7, $result['retry_after']);
        Http::assertSentCount(2);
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

    public function test_a_password_reset_needs_the_instance_powered_off(): void
    {
        $this->withInstance(status: 'running');
        $this->app['request']->merge(['new_password' => 'Sup3rSecret!', 'new_password_confirmation' => 'Sup3rSecret!']);

        Http::fake(['https://api.linode.com/v4/linode/instances/123' => Http::response(['status' => 'running'], 200)]);

        $result = $this->module->serverPassword($this->service);

        $this->assertFalse($result['success']);
        $this->assertSame('INSTANCE_RUNNING', $result['error_code']);
        $this->assertStringContainsString('Shut the instance down', $result['message']);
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

    public function test_a_reinstall_needs_the_typed_confirmation_and_mails_the_new_password(): void
    {
        $this->withInstance(status: 'running', data: ['linode_image' => 'linode/ubuntu24.04']);
        $this->service->update(['domain' => 'web01.example.com']);

        // Wrong word: nothing is sent.
        $this->app['request']->merge(['confirm' => 'nope']);
        $result = $this->module->serverRebuild($this->service);
        $this->assertFalse($result['success']);
        $this->assertSame('CONFIRM_MISMATCH', $result['error_code']);

        $this->app['request']->merge(['confirm' => 'web01.example.com']);
        Http::fake(['https://api.linode.com/v4/linode/instances/123/rebuild' => Http::response([], 200)]);

        $result = $this->module->serverRebuild($this->service);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertNotEmpty($this->service->refresh()->password);
        $this->assertSame('rebuilding', $this->service->module_data['linode_status']);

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

    public function test_the_checkout_view_shows_order_field_descriptions(): void
    {
        $html = view()->file(
            dirname(__DIR__).'/resources/views/checkout-os-cards.blade.php',
            ['logos' => [], 'fieldHints' => [7 => 'The name given to the instance.']]
        )->render();

        $this->assertStringContainsString('linode-field-hint', $html);
        $this->assertStringContainsString('The name given to the instance.', $html);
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
        $this->assertSame(['serverRefresh', 'serverRename', 'serverRdns'], array_keys($this->module->clientFunctions($this->service)));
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

    public function test_the_card_is_broken_into_separate_cards(): void
    {
        $this->withInstance(status: 'running', data: ['linode_label' => 'web01', 'linode_ipv4' => '203.0.113.42']);

        $html = (string) $this->module->clientAreaPanel($this->service);

        // The main page: server and usage, and a button for each section.
        foreach (['Cloud VPS server', 'Usage &amp; billing', 'Manage', 'Access &amp; DNS', 'Controls', 'Snapshots', 'Reinstall'] as $heading) {
            $this->assertStringContainsString($heading, $html);
        }

        // Manage leads the panel, above the server and usage cards.
        $this->assertStringContainsString('vps-manage', $html);
        $this->assertLessThan(strpos($html, 'Usage &amp; billing'), strpos($html, 'vps-manage'));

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

        // Each button opens that section as its own page, with a way back.
        foreach (['access', 'controls', 'snapshots', 'reinstall'] as $key) {
            $this->assertStringContainsString('vps_section='.$key, $html);
        }

        $access = $this->renderClient('access');
        $this->assertStringContainsString('Access &amp; DNS', $access);
        $this->assertStringContainsString('Back to server', $access);
        $this->assertStringNotContainsString('Usage &amp; billing', $access);
        $this->assertStringNotContainsString('<div class="vps-summary"', $access);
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

        // The allowance resets: the old period's remainder is billed.
        $state['used'] = 10;
        $this->module->usageUpdate($this->server);

        $this->assertEqualsWithDelta(3.0, (float) BillableItem::first()->amount, 0.01);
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
            $this->assertArrayNotHasKey('linode_transfer_seen_gb', $data);
            $this->assertArrayNotHasKey('linode_transfer_billed_gb', $data);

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

        // Two page views in one hour: the activity is read from the cache
        // the first call warmed, not fetched again.
        $this->module->snapshot($this->service);
        $this->module->snapshot($this->service);

        $this->assertSame(1, $events);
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
