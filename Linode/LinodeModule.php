<?php

namespace Modules\Servers\Linode;

use App\Contracts\ModuleAdminPanelInterface;
use App\Contracts\ModuleCapabilitiesInterface;
use App\Contracts\ModuleClientAreaInterface;
use App\Contracts\ModuleConfigProviderInterface;
use App\Contracts\ModuleManifestInterface;
use App\Contracts\ModuleProductPanelInterface;
use App\Contracts\ModuleUsageInterface;
use App\Contracts\ModuleValidationInterface;
use App\Contracts\UsageProvider;
use App\Models\BillableItem;
use App\Models\ConfigOption;
use App\Models\ConfigOptionGroup;
use App\Models\ConfigOptionLink;
use App\Models\ConfigOptionSub;
use App\Models\Currency;
use App\Models\CustomField;
use App\Models\CustomFieldValue;
use App\Models\ModuleLog;
use App\Models\Pricing;
use App\Models\Product;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceUsageMetric;
use App\Models\Upgrade;
use App\Services\Module\ModuleUsage;
use App\Support\Module\ModuleManifest;
use App\Support\Module\ModuleResult;
use App\Support\Module\ServerFormProfile;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Modules\Servers\AbstractServerModule;

/**
 * Sell and provision Linode (Akamai) compute instances.
 *
 * The API token lives in the server record's encrypted access_hash column
 * (Setup → Servers); the server's own defaults (region, image, instance type,
 * resize migration) are declared on the platform so PNLCS renders and stores
 * them. The plan a product sells is PNLCS's native Package field, filled from
 * listPackages() — so upgrades, downgrades and account import work the way
 * they do for every other module. The instance id and its addresses are kept
 * in services.module_data, so a retried job never buys a second server.
 */
final class LinodeModule extends AbstractServerModule implements
    ModuleAdminPanelInterface,
    ModuleCapabilitiesInterface,
    ModuleClientAreaInterface,
    ModuleConfigProviderInterface,
    ModuleManifestInterface,
    ModuleProductPanelInterface,
    ModuleUsageInterface,
    ModuleValidationInterface,
    UsageProvider
{
    /** Product config keys understood by this module, most specific first. */
    private const REGION_KEYS = ['linode_region', 'region', 'location'];

    private const TYPE_KEYS = ['linode_type', 'type', 'plan'];

    private const IMAGE_KEYS = ['linode_image', 'image', 'os', 'template'];

    /** Linode statuses that count as "the customer can boot it". */
    private const OFFLINE_STATUSES = ['offline', 'stopped', 'billing_suspension'];

    /** Transitional states must not offer conflicting power actions. */
    private const BUSY_STATUSES = ['shutting_down', 'provisioning', 'booting', 'rebooting', 'migrating', 'rebuilding', 'cloning', 'restoring', 'snapshotting', 'busy', 'deleting'];

    /**
     * Checkout custom fields the Linode product page can create: the input
     * key on the product form, the name the customer sees (PNLCS shows the
     * field's own name), and the old provider-prefixed name still read from
     * fields created by earlier versions.
     */
    private const ORDER_FIELDS = [
        'hostname' => ['name' => 'Hostname', 'legacy' => 'linode_hostname', 'type' => 'text', 'hint' => 'The name given to the instance. When empty, the service domain is used.'],
        // PNLCS has no server-side password custom-field type (its partial
        // renders every unknown type as text). Keep the allowed text type; the
        // configure hook masks this field independently of checkout-wizard and
        // strips its old input before the partial renders.
        'root_password' => ['name' => 'Root password', 'legacy' => 'linode_root_password', 'type' => 'text', 'hint' => 'Leave empty to have one generated.'],
        'ssh_keys' => ['name' => 'SSH public keys', 'legacy' => 'linode_ssh_keys', 'type' => 'textarea', 'hint' => 'One key per line.'],
        'user_data' => ['name' => 'Cloud-init user data', 'legacy' => 'linode_user_data', 'type' => 'textarea', 'hint' => 'Advanced: cloud-config run on first boot.'],
    ];

    /** Configurable options the Linode product page can create. */
    private const ORDER_OPTIONS = [
        'region' => ['key' => 'linode_region', 'title' => 'Region'],
        'image' => ['key' => 'linode_image', 'title' => 'Operating system'],
    ];

    /** Pricing columns, with the months each covers. */
    private const PRICE_MONTHS = ['monthly' => 1, 'quarterly' => 3, 'semiannually' => 6, 'annually' => 12, 'biennially' => 24, 'triennially' => 36];

    /** Salt for the opaque image values the customer form posts. */
    private const IMAGE_TOKEN_KEY = 'pnlcs-image-token';

    /** How much unbilled transfer overage (in money) is worth a PNLCS charge. */
    private const OVERAGE_BILL_THRESHOLD = 5.0;

    /**
     * The stats API reports disk and swap I/O in blocks per second, and
     * PNLCS stores usage values as whole numbers: a 5-minute average below
     * one block per second (the docs example is 0.19) truncated to 0. The
     * rate is therefore reported per minute, which keeps a real reading
     * visible, and the tile labels state the unit.
     */
    private const IO_BLOCKS_PER_MINUTE = 60;

    /**
     * How long a root password reset waits for the instance to power off
     * after the module shut it down for the change. Linode applies a root
     * password reset only while the instance is offline; a running instance
     * is stopped for the change and started again afterwards.
     */
    private const PASSWORD_SHUTDOWN_TIMEOUT = 8;

    private const PASSWORD_POLL_SECONDS = 2;

    /**
     * Module log actions that change whether an instance runs in rescue
     * mode. Linode's instance API has no rescue field, so these logs are
     * the only record of rescue sessions started before the stored flag
     * existed.
     */
    private const RESCUE_STATE_ACTIONS = ['create', 'serverRescue', 'reboot', 'shutdown', 'boot', 'serverPasswordShutdown', 'serverPasswordBoot', 'serverRestore', 'serverRebuild', 'suspend', 'unsuspend', 'terminate'];

    /** Merge only the caller's delta. A long provider request may span several other writes. */
    protected function setModuleData(Service $service, array $data): void
    {
        DB::transaction(function () use ($service, $data): void {
            $locked = Service::query()->lockForUpdate()->findOrFail($service->getKey());
            parent::setModuleData($locked, $data);
            $service->module_data = $locked->module_data;
            $service->syncOriginalAttribute('module_data');
        });
    }

    /**
     * Remove keys from module_data under the same lock. Used when a stored
     * fact is no longer true (an SSH pin after a reinstall) rather than
     * overwritten with a sentinel.
     */
    private function forgetModuleData(Service $service, string ...$keys): void
    {
        DB::transaction(function () use ($service, $keys): void {
            $locked = Service::query()->lockForUpdate()->findOrFail($service->getKey());
            $data = is_array($locked->module_data) ? $locked->module_data : [];
            foreach ($keys as $key) {
                unset($data[$key]);
            }
            $locked->forceFill(['module_data' => $data])->save();
            $service->module_data = $data;
            $service->syncOriginalAttribute('module_data');
        });
    }

    public function getModuleName(): string
    {
        return 'linode';
    }

    /**
     * One declaration for the platform: the server form this type uses and
     * the usage metrics the poller reports. The port is 443 — the Linode API
     * is HTTPS on 443, and without this PNLCS pre-fills 8443.
     */
    public function manifest(): ModuleManifest
    {
        // Form labels only — the field itself is unused by this token-only
        // API, and PNLCS's standard server form always shows it.
        $unusedFieldLabel = 'Password';
        $unusedFieldNote = 'Not used by Linode';

        return new ModuleManifest(
            serverForm: new ServerFormProfile(
                username: false,
                nameservers: false,
                hashLabel: 'Linode API Token',
                hashPlaceholder: 'Paste a Linode Personal Access Token',
                passwordLabel: $unusedFieldLabel,
                passwordPlaceholder: $unusedFieldNote,
                hint: 'Create the token in Linode Cloud Manager → API Tokens with <strong>read/write</strong> access to Linodes and read access to Account, then paste it below. The Linode API is reached at <code>api.linode.com</code> on port 443.',
                port: 443,
            ),
            usage: $this,
        );
    }

    public function capabilities(): array
    {
        return ['admin_panel', 'client_area', 'usage_metrics', 'product_card'];
    }

    /**
     * The customer's page must not print the server record's hostname and
     * address: for an API-bought instance they are the vendor's endpoint
     * (api.linode.com), not the customer's machine. The module card shows
     * the instance's own hostname and addresses instead.
     *
     * @return list<string>
     */
    public function servicePageHides(): array
    {
        return ['server_details'];
    }

    /**
     * Required by ServerModuleInterface, but PNLCS never renders or stores
     * it for a server module: the settings below (configSchema) are what the
     * server form shows. Leaving it out is a fatal error at class load.
     *
     * @return array<int, mixed>
     */
    public function getConfigFields(): array
    {
        return [];
    }

    /**
     * Module-level defaults for the server record, stored in
     * servers.settings and read with $server->setting(). Server scope allows
     * no secrets; the API token is declared as a credential instead.
     *
     * @return list<array<string, mixed>>
     */
    public function configSchema(string $scope): array
    {
        if (strtolower(trim($scope)) !== 'server') {
            return [];
        }

        return [
            ['name' => 'default_region', 'label' => 'Default region', 'type' => 'text', 'default' => 'us-east', 'description' => 'Used when the product and the order do not choose one. Example: us-east', 'placeholder' => 'us-east'],
            ['name' => 'default_type', 'label' => 'Default instance type', 'type' => 'text', 'default' => 'g6-nanode-1', 'description' => 'Used when the product has no Package selected. Example: g6-nanode-1', 'placeholder' => 'g6-nanode-1'],
            ['name' => 'default_image', 'label' => 'Default image', 'type' => 'text', 'default' => 'linode/ubuntu24.04', 'description' => 'A Linode image id — the version is separated by a dot (linode/ubuntu24.04), never a dash.', 'placeholder' => 'linode/ubuntu24.04'],
            ['name' => 'migration_type', 'label' => 'Resize migration', 'type' => 'select', 'options' => ['cold' => 'Cold (power off during resize)', 'warm' => 'Warm (live, where the plan allows)'], 'default' => 'cold'],
            ['name' => 'ssh_expected_fingerprint', 'label' => 'Expected SSH host-key fingerprints', 'type' => 'text', 'default' => '', 'description' => 'Optional: SHA-256 fingerprints (SHA256:...) of the host keys the web console may accept, separated by spaces. When set, any other key is refused before login and a matching one is pinned automatically. Leave empty to keep the first-use confirmation flow.', 'placeholder' => 'SHA256:...'],
            ['name' => 'brand_name', 'label' => 'Customer-facing brand', 'type' => 'text', 'default' => '', 'description' => 'Shown to customers instead of the provider name. Leave empty to use your company name.', 'placeholder' => 'Cloud VPS'],
            ['name' => 'tag_prefix', 'label' => 'Instance tag prefix', 'type' => 'text', 'default' => '', 'description' => 'Prefix of the tag put on every instance; the service id is appended. Leave empty to use your brand slug (gvps-42).', 'placeholder' => 'gvps-'],
        ];
    }

    /**
     * The token is the one credential: required before an active server can
     * be saved, stored encrypted in access_hash, never rendered back.
     *
     * @return array<string, mixed>
     */
    public function credentialRequirement(): array
    {
        return [
            'kind' => 'token',
            'required' => true,
            'label' => 'Linode API Token',
            'fields' => [
                ['key' => 'token', 'label' => 'Linode API Token', 'column' => 'access_hash'],
            ],
        ];
    }

    /**
     * Cross-field checks the schema cannot express: image, region and type
     * ids are validated by shape, so a dash-for-dot image id is refused at
     * save time instead of by Linode on a paid order.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $existing
     * @return array<string, string> field => message
     */
    public function validateConfig(string $scope, array $values, array $existing = []): array
    {
        $errors = [];

        foreach (array_intersect_key($values, array_flip(['default_region', 'linode_region', 'region'])) as $value) {
            $value = trim((string) $value);
            if ($value !== '' && preg_match('/^[a-z0-9][a-z0-9-]{1,31}$/', $value) !== 1) {
                $errors['default_region'] = 'The region id looks invalid (example: us-east).';
                break;
            }
        }

        foreach (array_intersect_key($values, array_flip(['default_image', 'linode_image', 'image'])) as $value) {
            $value = trim((string) $value);
            if ($value !== '' && $this->looksLikeImageId($value) === false) {
                $errors['default_image'] = 'The image id looks invalid (example: linode/ubuntu24.04 — note the dot).';
                break;
            }
        }

        foreach (array_intersect_key($values, array_flip(['default_type', 'linode_type', 'type'])) as $value) {
            $value = trim((string) $value);
            if ($value !== '' && preg_match('/^[a-z0-9][a-z0-9.-]{1,63}$/', $value) !== 1) {
                $errors['default_type'] = 'The instance type id looks invalid (example: g6-standard-2).';
                break;
            }
        }

        return $errors;
    }

    /**
     * The plans a Linode account offers, for PNLCS's native Package field.
     *
     * @return array<int, array{id: string, name: string}>
     */
    public function listPackages(Server $server): array
    {
        $catalog = new LinodeCatalog($this->client($server, 15));

        return collect($catalog->types())
            ->map(fn ($type) => [
                'id' => $type['id'],
                'name' => sprintf('%s (%d vCPU, %s RAM, $%s/mo)', $this->withoutProviderName($type['label']), $type['vcpus'], $catalog->memoryLabel($type['memory']), number_format($type['monthly'], 2)),
            ])
            ->values()
            ->all();
    }

    public function testConnection(Server $server): bool
    {
        return $this->client($server)->get('account')['ok'];
    }

    /**
     * Buy an instance for the service.
     *
     * Idempotent: a service that already has a Linode id is never bought twice,
     * which matters because PNLCS retries a failed creation job. A refusal the
     * retry queue cannot fix (a bad image id, a bad region) is marked
     * retryable: false, so it fails once with an alert instead of retrying
     * every five minutes.
     */
    public function create(Service $service): array
    {
        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('No server is configured for this product.', 'NO_SERVER', false);
        }

        $api = $this->client($server);
        if (! $api->configured()) {
            return $this->fail('The server has no API token. Add one under Setup → Servers.', 'NO_TOKEN', false);
        }

        $existing = $this->getModuleData($service);
        if (! empty($existing['linode_id'])) {
            return $this->ok($service, 'Instance already provisioned.', ['linode_id' => (int) $existing['linode_id']]);
        }

        // Once a create request may have reached Linode, never issue another
        // POST until the tagged instance has been reconciled. Linode does not
        // offer an idempotency key for instance creation.
        if (! empty($existing['linode_create_pending'])) {
            return $this->recoverPendingCreate($service, $server, $api);
        }

        $cfg = $this->productConfig($service);
        $opts = $this->serviceOptions($service);
        $order = $this->orderAnswers($service);

        // The plan: the customer's choice, then PNLCS's Package field, then
        // the product's own Linode key, then the server default.
        $type = $this->pick([$opts], self::TYPE_KEYS, '');
        if ($type === '') {
            $type = trim((string) ($this->getRemotePackage($service) ?? ''));
        }
        if ($type === '') {
            $type = $this->pick([$cfg], self::TYPE_KEYS, (string) $server->setting('default_type', 'g6-nanode-1'));
        }

        $region = $this->pick([$opts, $cfg], self::REGION_KEYS, (string) $server->setting('default_region', 'us-east'));
        $image = $this->pick([$opts, $cfg], self::IMAGE_KEYS, (string) $server->setting('default_image', 'linode/ubuntu24.04'));

        if ($region === '' || $type === '' || $image === '') {
            return $this->fail('The product needs a region, instance type (Package) and image.', 'MISSING_PLAN', false);
        }

        // The order form asks for the hostname when the product offers that
        // question. One that was given names the instance; without one no
        // label is sent and Linode names the instance itself, as it does for
        // its own customers.
        $hostname = trim((string) ($order['hostname'] ?? $service->domain));
        // Never let the provider name the instance "linode<id>": the customer
        // sees this name, so it comes from the brand.
        $label = $this->safeLabel($hostname !== '' ? $hostname : $this->brandSlug($server).'-'.$service->id, $server);

        // The root password: the customer's own when they chose one on the
        // order form, otherwise a strong generated one.
        $rootPassword = trim((string) ($order['root_password'] ?? ''));
        if ($rootPassword !== '' && ! $this->passwordLooksValid($rootPassword)) {
            return $this->fail('The root password from the order needs at least 10 characters with letters and numbers.', 'WEAK_PASSWORD', false);
        }
        if ($rootPassword === '') {
            $rootPassword = Str::password(24);
        }

        $payload = [
            'region' => $region,
            'type' => $type,
            'image' => $image,
            'root_pass' => $rootPassword,
            'tags' => [$this->instanceTag($service, $server)],
            'booted' => true,
        ];

        if ($label !== '') {
            $payload['label'] = $label;
        }

        $sshKeys = $this->sshKeys($cfg);
        foreach ($this->sshKeyLines((string) ($order['ssh_keys'] ?? '')) as $line) {
            if (! in_array($line, $sshKeys, true)) {
                $sshKeys[] = $line;
            }
        }
        if ($sshKeys !== []) {
            $payload['authorized_keys'] = $sshKeys;
        }

        $authorizedUsers = $this->authorizedUsers($cfg);
        if ($authorizedUsers !== []) {
            $payload['authorized_users'] = $authorizedUsers;
        }

        // A choice the customer made at checkout wins over the product's
        // default; the option is what they paid for.
        if ($this->optionBool($opts, 'linode_backups', $this->optionBool($cfg, 'linode_backups', false))) {
            $payload['backups_enabled'] = true;
        }
        if ($this->optionBool($opts, 'linode_private_ip', $this->optionBool($cfg, 'linode_private_ip', false))) {
            $payload['private_ip'] = true;
        }

        $userData = trim((string) ($order['user_data'] ?? ''));
        if ($userData === '') {
            $userData = trim((string) ($cfg['linode_user_data'] ?? ''));
        }
        if ($userData !== '') {
            $payload['metadata'] = ['user_data' => base64_encode($userData)];
        }
        if (isset($cfg['linode_firewall_id']) && (string) $cfg['linode_firewall_id'] !== '') {
            $payload['firewall_id'] = (int) $cfg['linode_firewall_id'];
        }
        if (isset($cfg['linode_swap_size']) && (int) $cfg['linode_swap_size'] > 0) {
            $payload['swap_size'] = (int) $cfg['linode_swap_size'];
        }

        // Claim this service under a database row lock. The durable marker is
        // committed before the provider call, so another worker can only
        // reconcile rather than submit a second create request.
        $claimed = DB::transaction(function () use ($service, $rootPassword): bool {
            $locked = Service::query()->whereKey($service->getKey())->lockForUpdate()->first();
            if (! $locked) {
                return false;
            }

            $data = $this->getModuleData($locked);
            if (! empty($data['linode_id']) || ! empty($data['linode_create_pending'])) {
                return false;
            }

            // The service password is encrypted by the model cast and lets a
            // later reconciliation preserve the password sent in this POST.
            $locked->password = $rootPassword;
            $locked->save();
            $this->setModuleData($locked, ['linode_create_pending' => true]);

            return true;
        });

        if (! $claimed) {
            $service->refresh();

            return $this->recoverPendingCreate($service, $server, $api);
        }

        $service->refresh();
        $result = $api->post('linode/instances', $payload);
        if (! $result['ok']) {
            $this->logModule($service, 'create', $this->safeRequest($payload), $result);

            // A connection failure or server error is ambiguous: preserve the
            // marker and let a retry search by tag. Definite client refusals
            // did not create an instance, so they can release the claim.
            if ($result['status'] > 0 && $result['status'] < 500) {
                $this->setModuleData($service, ['linode_create_pending' => false]);
                $service->password = null;
                $service->save();
            }

            return $this->fail(
                'Instance creation failed: '.$result['error'],
                $this->errorCodeFor($result),
                $result['status'] === 0 || $result['status'] >= 500 || $this->isRetryableStatus($result['status']),
                $result['retry_after'] ?? null,
            );
        }

        $instance = is_array($result['data']) ? $result['data'] : [];
        $id = (int) ($instance['id'] ?? 0);
        if ($id <= 0) {
            return $this->fail('The API accepted the request but returned no instance id.', 'NO_INSTANCE_ID', true);
        }

        $specs = (array) ($instance['specs'] ?? []);
        $ipv4 = $this->primaryIpv4($instance);
        // What Linode recorded is the name, whoever chose it.
        $label = (string) ($instance['label'] ?? $label);
        $this->setModuleData($service, [
            'linode_id' => $id,
            'linode_label' => $label,
            'linode_ipv4' => $ipv4,
            // primaryIp() on the staff and client lists reads this core key.
            'vultr_main_ip' => $ipv4 !== '' ? $ipv4 : null,
            'linode_private_ipv4' => $this->privateIpv4($instance),
            'linode_ipv6' => (string) ($instance['ipv6'] ?? ''),
            'linode_region' => (string) ($instance['region'] ?? $region),
            'linode_type' => (string) ($instance['type'] ?? $type),
            'linode_image' => (string) ($instance['image'] ?? $image),
            'linode_status' => (string) ($instance['status'] ?? 'provisioning'),
            'linode_specs' => $specs,
            // Whether the plan includes backups; the customer card uses it to
            // offer snapshots only when they can actually be taken.
            'linode_backups_enabled' => (bool) ($instance['backups']['enabled'] ?? false),
            // Linode's own timestamp beats the moment the module first saw it.
            'linode_created_at' => (string) ($instance['created'] ?? now()->toIso8601String()),
            'linode_create_pending' => false,
        ]);

        $service->status = 'active';
        $service->username = 'root';
        // The services table's encrypted cast column (App\Models\Service).
        $service->password = $rootPassword;
        // A service that arrived without a hostname now carries the name
        // Linode gave its instance, so the lists and the service page have a
        // name to show for it.
        if ($hostname === '' && $label !== '') {
            $service->domain = $label;
        }
        if (! empty($specs['disk'])) {
            $service->disk_limit = (int) $specs['disk'];
        }
        $service->save();

        // The checkout password now lives on the service, encrypted: the
        // plain-text order answer must not linger (or show on the page).
        $this->forgetOrderValue($service, 'root_password');

        $this->logModule($service, 'create', $this->safeRequest($payload), $result);

        $out = $this->ok($service, 'Instance created.', [
            'linode_id' => $id,
            'ipv4' => $ipv4,
            'region' => $region,
            'type' => $type,
            'instance' => $instance,
        ]);
        $this->sendReadyEmail($service, $out);

        return $out;
    }

    /**
     * Shut the instance down. Linode keeps billing a powered-off instance,
     * so suspension only protects the service; terminating frees it.
     */
    public function suspend(Service $service, string $reason = ''): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance id.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('No server is configured.', 'NO_SERVER', false);
        }

        $api = $this->client($server);
        $status = $this->instanceStatus($api, $id);

        if ($status !== null && in_array($status, self::OFFLINE_STATUSES, true)) {
            $service->update(['status' => 'suspended', 'suspension_date' => now(), 'suspension_reason' => $reason]);

            return $this->ok($service, 'Instance is already stopped (suspended).');
        }

        $result = $api->post("linode/instances/{$id}/shutdown");
        $this->logModule($service, 'suspend', [], $result);
        if (! $result['ok']) {
            return $this->fail('Shutdown failed: '.$result['error'], $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
        }

        $service->update(['status' => 'suspended', 'suspension_date' => now(), 'suspension_reason' => $reason]);
        $this->setModuleData($service, ['linode_status' => 'shutting_down', 'linode_rescue_mode' => false]);
        $this->forgetActivity($id);

        return $this->ok($service, 'Instance shut down (suspended).');
    }

    public function unsuspend(Service $service): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance id.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('No server is configured.', 'NO_SERVER', false);
        }

        $api = $this->client($server);
        $status = $this->instanceStatus($api, $id);

        if ($status !== null && in_array($status, ['running', 'booting', 'provisioning', 'rebooting'], true)) {
            $service->update(['status' => 'active', 'suspension_date' => null, 'suspension_reason' => null]);

            return $this->ok($service, 'Instance is already running (unsuspended).');
        }

        $result = $api->post("linode/instances/{$id}/boot");
        $this->logModule($service, 'unsuspend', [], $result);
        if (! $result['ok']) {
            return $this->fail('Boot failed: '.$result['error'], $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
        }

        $service->update(['status' => 'active', 'suspension_date' => null, 'suspension_reason' => null]);
        $this->setModuleData($service, ['linode_status' => 'booting', 'linode_rescue_mode' => false]);
        $this->forgetActivity($id);

        return $this->ok($service, 'Instance booted (unsuspended).');
    }

    public function terminate(Service $service): array
    {
        $id = $this->instanceId($service);

        if ($id === null) {
            // No instance was ever built: leave the server unbound instead of
            // letting getServer() pick one outside provisioning.
            $service->forceFill(['status' => 'terminated', 'termination_date' => now()])->save();

            return $this->ok($service, 'No instance to delete; service marked terminated.');
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('No server is configured.', 'NO_SERVER', false);
        }

        $result = $this->client($server)->delete("linode/instances/{$id}");
        $this->logModule($service, 'terminate', [], $result);

        // A 404 means the instance is already gone: the wanted end state.
        if (! $result['ok'] && $result['status'] !== 404) {
            return $this->fail('Deletion failed: '.$result['error'], $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
        }

        $service->forceFill([
            'status' => 'terminated',
            'termination_date' => now(),
            'module_data' => [],
        ])->save();

        return $this->ok($service, $result['status'] === 404 ? 'Instance was already deleted.' : 'Instance deleted.');
    }

    /**
     * Reset the root password through Linode's password endpoint.
     *
     * A rebuild would also change the password but wipes the disk, so it is
     * deliberately not done automatically: the message points the operator at
     * it instead.
     */
    public function changePassword(Service $service, string $newPassword): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance id.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('No server is configured.', 'NO_SERVER', false);
        }

        if (! $this->passwordLooksValid($newPassword)) {
            return $this->fail('Use at least 10 characters with letters and numbers.', 'WEAK_PASSWORD', false);
        }

        $result = $this->client($server)->post("linode/instances/{$id}/password", ['root_pass' => $newPassword]);
        $this->logModule($service, 'changePassword', [], $result);
        if (! $result['ok']) {
            return $this->fail('Password reset failed: '.$result['error'].' (a rebuild from the image is the only other way, and it wipes the disk)', $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
        }

        $service->password = $newPassword;
        $service->save();

        return $this->ok($service, 'Root password changed.');
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance id.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('No server is configured.', 'NO_SERVER', false);
        }

        $cfg = $newPackage;
        if (is_string($newPackage['config_options'] ?? null)) {
            $decoded = json_decode((string) $newPackage['config_options'], true);
            $cfg = is_array($decoded) ? array_merge($newPackage, $decoded) : $newPackage;
        } elseif (is_array($newPackage['config_options'] ?? null)) {
            $cfg = array_merge($newPackage, $newPackage['config_options']);
        }

        // PNLCS's Package field first, then the product's own Linode keys.
        $type = trim((string) ($cfg['package_name'] ?? ''));
        if ($type === '') {
            $type = $this->pick([$cfg], self::TYPE_KEYS, '');
        }
        if ($type === '') {
            return $this->fail('The new package has no instance type (choose one in the Package field).', 'NO_TYPE', false);
        }

        $migration = (string) $server->setting('migration_type', 'cold');
        $api = $this->client($server);
        $live = $api->get("linode/instances/{$id}");
        if (! $live['ok']) {
            // Everything below is derived from this answer; acting on an empty
            // one would resize or cancel options for the wrong instance.
            return $this->fail('Could not read the instance before changing the package: '.$live['error'], $this->errorCodeFor($live), $this->isRetryableStatus($live['status']), $live['retry_after'] ?? null);
        }

        $options = $this->serviceOptions($service);

        // Region and OS are hidden on the upgrade page, which posts their
        // existing values. If those drifted, refuse a region change (a resize
        // cannot move an instance and the price depends on it).
        $liveRegion = trim((string) ($live['data']['region'] ?? ''));
        $submittedRegion = trim((string) ($options['linode_region'] ?? $cfg['linode_region'] ?? ''));
        if ($liveRegion !== '' && $submittedRegion !== '' && strcasecmp($liveRegion, $submittedRegion) !== 0) {
            return $this->fail('The selected region ('.$submittedRegion.') is not the region this instance runs in ('.$liveRegion.'). Region cannot be changed from an upgrade; refresh the page and keep the current region.', 'REGION_CHANGE', false);
        }

        // Backups and private IPv4 are sold as configurable options. When
        // they change, the instance has to follow. The service's current
        // choices are read after core has written the new selection for an
        // option upgrade, and from the product being moved to for a plan
        // change (the service is still on the old product while the module
        // runs).
        $wantsBackups = $this->optionBool($options, 'linode_backups', $this->optionBool($cfg, 'linode_backups', false));
        $wantsPrivateIp = $this->optionBool($options, 'linode_private_ip', $this->optionBool($cfg, 'linode_private_ip', false));

        $backupsKnown = is_array($live['data']['backups'] ?? null) ? ($live['data']['backups']['enabled'] ?? null) : null;
        $backupsOn = is_bool($backupsKnown)
            ? $backupsKnown
            : (bool) ($this->getModuleData($service)['linode_backups_enabled'] ?? false);
        $privateAddress = trim((string) ($this->getModuleData($service)['linode_private_ipv4'] ?? ''));

        // The acknowledgement was either posted with a direct change in this
        // request, or bound to the accepted Upgrade this change is applying.
        // Once an upgrade exists, a posted field (for example on the later
        // payment request) is not authority: only the consent captured for
        // that upgrade is.
        $consent = $this->storedLossConsent($service, $newPackage);
        $applyingUpgrade = $this->applyingAcceptedUpgrade($service, $newPackage);
        $lossAllowed = fn (string $key): bool => (! $applyingUpgrade && $this->lossConfirmed([$key => true]))
            || ($consent[$key] ?? null) === true;

        // Refuse before any provider mutation: a resize or an enable that
        // already succeeded before the refusal would have to be reconciled.
        $losingBackups = ! $wantsBackups && $backupsOn;
        $losingPrivateIp = ! $wantsPrivateIp && $privateAddress !== '';
        if (($losingBackups && ! $lossAllowed('backups')) || ($losingPrivateIp && ! $lossAllowed('private_ipv4'))) {
            return $this->fail('This change would delete Backups or release the Private IPv4 address. Acknowledge the data loss on the upgrade form first.', 'CONFIRM_LOSS', false);
        }

        // The upgrade page on the same product calls changePackage() for a
        // configurable-option change too: the instance type is unchanged, so
        // only the add-ons the customer bought are applied. Resizing is only
        // sent when the type actually changes (Linode refuses a resize to a
        // plan whose disk is smaller than what the instance already uses, so
        // a no-op resize could block a backups-only change).
        $result = $this->applyPackageSteps($service, $server, $id, $cfg, $options, $live, $api, $migration);
        if ($consent !== []) {
            $this->forgetLossConsent($service, $consent);
        }

        return $result;
    }

    /**
     * Apply the provider mutations of a package change: resize, backups,
     * private IPv4 and the recorded image. Runs after the preflight (region,
     * type, loss consent) has passed. A pending marker is written before the
     * first mutation and updated step by step, so an interrupted change leaves
     * a record that can be inspected and retried; the per-step checks make the
     * method idempotent (a resize is skipped when the type already matches,
     * backups are enabled/disabled only when the state differs, private IPv4
     * only when the address is missing or present).
     */
    private function applyPackageSteps(Service $service, Server $server, int $id, array $cfg, array $options, array $live, LinodeClient $api, string $migration): array
    {
        $currentType = trim((string) ($live['data']['type'] ?? ''));
        $recordedType = trim((string) ($this->getModuleData($service)['linode_type'] ?? ''));
        $type = trim((string) ($cfg['package_name'] ?? '')) ?: $this->pick([$cfg], self::TYPE_KEYS, '');
        $needsResize = $type !== ($currentType !== '' ? $currentType : $recordedType);

        $wantsBackups = $this->optionBool($options, 'linode_backups', $this->optionBool($cfg, 'linode_backups', false));
        $wantsPrivateIp = $this->optionBool($options, 'linode_private_ip', $this->optionBool($cfg, 'linode_private_ip', false));

        $backupsKnown = is_array($live['data']['backups'] ?? null) ? ($live['data']['backups']['enabled'] ?? null) : null;
        $backupsOn = is_bool($backupsKnown)
            ? $backupsKnown
            : (bool) ($this->getModuleData($service)['linode_backups_enabled'] ?? false);
        $privateAddress = trim((string) ($this->getModuleData($service)['linode_private_ipv4'] ?? ''));

        $losingBackups = ! $wantsBackups && $backupsOn;
        $losingPrivateIp = ! $wantsPrivateIp && $privateAddress !== '';
        $notes = [];
        $moduleData = [];

        $liveImage = trim((string) ($live['data']['image'] ?? ''));
        $submittedImage = trim((string) ($options['linode_image'] ?? $cfg['linode_image'] ?? ''));
        if ($liveImage !== '' && $submittedImage !== '' && $submittedImage !== $liveImage) {
            $moduleData['linode_image'] = $liveImage;
        }

        // Write the pending marker before the first provider mutation and keep
        // it in sync as each step completes, so an interruption leaves a
        // record staff can inspect and retry.
        $marker = [
            'target_type' => $type,
            'backups_intent' => $wantsBackups,
            'private_ip_intent' => $wantsPrivateIp,
            'image_target' => $submittedImage,
            'steps' => [],
        ];
        $existingMarker = $this->getModuleData($service)['linode_package_change_pending'] ?? null;
        if (is_array($existingMarker) && is_array($existingMarker['steps'] ?? null)) {
            $marker['steps'] = array_values(array_filter(
                $existingMarker['steps'],
                fn ($step) => is_string($step) && $step !== ''
            ));
        }
        $this->setModuleData($service, ['linode_package_change_pending' => $marker]);

        $persistMarker = function () use ($service, &$marker): void {
            $this->setModuleData($service, ['linode_package_change_pending' => $marker]);
        };
        $recordStep = function (string $step) use (&$marker, $persistMarker): void {
            if (! in_array($step, $marker['steps'], true)) {
                $marker['steps'][] = $step;
                $persistMarker();
            }
        };
        $failedStep = function (string $step, string $errorCode) use ($service, &$marker): void {
            if (! in_array($step, $marker['steps'], true)) {
                $marker['steps'][] = $step;
            }
            $this->setModuleData($service, ['linode_package_change_pending' => $marker]);
            Log::critical('Linode package change left incomplete', [
                'service_id' => $service->id,
                'failed_step' => $step,
                'error_code' => $errorCode,
                'pending' => $marker,
            ]);
        };

        if ($needsResize) {
            $result = $api->post("linode/instances/{$id}/resize", [
                'type' => $type,
                'migration_type' => $migration === 'warm' ? 'warm' : 'cold',
                'allow_auto_disk_resize' => true,
            ]);
            $this->logModule($service, 'changePackage', ['type' => $type], $result);
            if (! $result['ok']) {
                $failedStep('resize', $this->errorCodeFor($result));

                return $this->fail('Resize failed: '.$result['error'], $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
            }

            // Persist each provider change as it happens: a later refusal
            // must not lose the fact that this one already happened.
            $this->setModuleData($service, ['linode_type' => $type]);
            $recordStep('resize');
            $notes[] = 'Instance resize started.';
        }

        if ($wantsBackups && ! $backupsOn) {
            $enable = $api->post("linode/instances/{$id}/backups/enable");
            $this->logModule($service, 'changePackage', ['backups_enabled' => true], $enable);
            if (! $enable['ok']) {
                $failedStep('backups', $this->errorCodeFor($enable));

                return $this->fail(
                    ($notes !== [] ? implode(' ', $notes).' ' : '').'Backups could not be enabled: '.$enable['error'],
                    $this->errorCodeFor($enable),
                    $this->isRetryableStatus($enable['status']),
                    $enable['retry_after'] ?? null,
                );
            }
            $this->setModuleData($service, ['linode_backups_enabled' => true]);
            $recordStep('backups');
            $notes[] = 'Backups enabled.';
        } elseif ($losingBackups) {
            // The customer gave up the backups option: stop the provider
            // billing for it as well. Linode deletes every backup on file.
            $cancel = $api->post("linode/instances/{$id}/backups/cancel");
            $this->logModule($service, 'changePackage', ['backups_enabled' => false], $cancel);
            if (! $cancel['ok']) {
                $failedStep('backups', $this->errorCodeFor($cancel));

                return $this->fail(
                    ($notes !== [] ? implode(' ', $notes).' ' : '').'Backups could not be turned off: '.$cancel['error'],
                    $this->errorCodeFor($cancel),
                    $this->isRetryableStatus($cancel['status']),
                    $cancel['retry_after'] ?? null,
                );
            }
            $this->setModuleData($service, ['linode_backups_enabled' => false]);
            $recordStep('backups');
            $notes[] = 'Backups turned off.';
        }

        if ($wantsPrivateIp) {
            if ($privateAddress === '') {
                $ips = $this->fetchInstanceIps($api, $id);
                if ($ips['ok']) {
                    $existing = collect($ips['ips'])->first(fn ($ip) => $ip['type'] === 'ipv4' && ! $ip['public']);
                    if (is_array($existing)) {
                        $privateAddress = (string) $existing['address'];
                        $this->storeInstanceIps($service, $ips['ips']);
                    }
                }
            }

            if ($privateAddress === '') {
                $allocate = $api->post("linode/instances/{$id}/ips", ['type' => 'ipv4', 'public' => false]);
                $this->logModule($service, 'changePackage', ['private_ipv4' => true], $allocate);
                if (! $allocate['ok']) {
                    $failedStep('private_ipv4', $this->errorCodeFor($allocate));

                    return $this->fail(
                        ($notes !== [] ? implode(' ', $notes).' ' : '').'The private IPv4 address could not be added: '.$allocate['error'],
                        $this->errorCodeFor($allocate),
                        $this->isRetryableStatus($allocate['status']),
                        $allocate['retry_after'] ?? null,
                    );
                }
                $this->setModuleData($service, ['linode_private_ipv4' => (string) ($allocate['data']['address'] ?? '')]);
                $recordStep('private_ipv4');
                $notes[] = 'Private IPv4 address added.';
            }
        } elseif ($losingPrivateIp) {
            $remove = $api->call('DELETE', "linode/instances/{$id}/ips/{$privateAddress}");
            $this->logModule($service, 'changePackage', ['private_ipv4' => false], $remove);
            if (! $remove['ok']) {
                $failedStep('private_ipv4', $this->errorCodeFor($remove));

                return $this->fail(
                    ($notes !== [] ? implode(' ', $notes).' ' : '').'The private IPv4 address could not be released: '.$remove['error'],
                    $this->errorCodeFor($remove),
                    $this->isRetryableStatus($remove['status']),
                    $remove['retry_after'] ?? null,
                );
            }
            $this->setModuleData($service, ['linode_private_ipv4' => '']);
            $stored = $this->getModuleData($service)['linode_ips'] ?? null;
            if (is_array($stored)) {
                $this->storeInstanceIps($service, array_values(array_filter($stored, fn ($ip) => (string) ($ip['address'] ?? '') !== $privateAddress)));
            }
            $recordStep('private_ipv4');
            $notes[] = 'Private IPv4 address released.';
        }

        if ($moduleData !== []) {
            $this->setModuleData($service, $moduleData);
            $recordStep('image');
        }
        if ($needsResize || $notes !== []) {
            $this->forgetActivity($id);
        }

        $this->forgetModuleData($service, 'linode_package_change_pending');

        return $this->ok($service, $notes !== [] ? implode(' ', $notes) : 'Nothing on the server needed changing.');
    }

    /**
     * Staff retry of an interrupted plan change: re-runs the remaining
     * provider steps from the pending marker. The step logic is idempotent,
     * so an already-applied step is a no-op. Refuses when no marker exists.
     */
    public function serverRetryPackageChange(Service $service): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        if (! $this->typedConfirmationMatches($service)) {
            return $this->fail('Type the server name to confirm retrying the pending plan change.', 'CONFIRM_MISMATCH', false);
        }

        $marker = $this->getModuleData($service)['linode_package_change_pending'] ?? null;
        if (! is_array($marker)) {
            return $this->fail('There is no pending plan change to retry.', 'NO_PENDING_CHANGE', false);
        }

        $cfg = [
            'package_name' => (string) ($marker['target_type'] ?? ''),
            'linode_backups' => ! empty($marker['backups_intent']) ? '1' : '0',
            'linode_private_ip' => ! empty($marker['private_ip_intent']) ? '1' : '0',
            'linode_image' => (string) ($marker['image_target'] ?? ''),
        ];

        $migration = (string) $server->setting('migration_type', 'cold');
        $api = $this->client($server);
        $live = $api->get("linode/instances/{$id}");
        if (! $live['ok']) {
            return $this->fail('Could not read the instance before retrying the package change: '.$live['error'], $this->errorCodeFor($live), $this->isRetryableStatus($live['status']), $live['retry_after'] ?? null);
        }

        // Only the stored consent decides what the interrupted change does:
        // the live service options may have been edited since and must not
        // override the marker's backups_intent / private_ip_intent.
        return $this->applyPackageSteps($service, $server, $id, $cfg, [], $live, $api, $migration);
    }

    /**
     * Called from the Upgrade::updated hook when an upgrade for this service
     * transitions to completed while a package change is still marked
     * pending. Writes a staff-visible module-log alert and a warning; it
     * never touches the provider.
     */
    public function reconcilePackageChange(Upgrade $upgrade, Service $service): void
    {
        if (! in_array((string) $upgrade->type, ['product', 'configoptions'], true)) {
            return;
        }
        if (strtolower((string) $upgrade->status) !== 'completed') {
            return;
        }
        if (strtolower((string) $service->product?->server_type) !== 'linode'
            && strtolower((string) $service->server?->type) !== 'linode') {
            return;
        }

        $marker = $this->getModuleData($service)['linode_package_change_pending'] ?? null;
        if (! is_array($marker)) {
            return;
        }

        Log::warning('Linode upgrade completed with a pending package change', [
            'service_id' => $service->id,
            'upgrade_id' => $upgrade->id,
            'pending' => $marker,
        ]);

        try {
            ModuleLog::create([
                'module' => $this->getModuleName(),
                'action' => 'changePackageReconcile',
                'request' => json_encode(['upgrade_id' => (int) $upgrade->id], JSON_UNESCAPED_SLASHES),
                'response' => json_encode(['ok' => false, 'flag' => 'package_change_pending', 'pending' => $marker], JSON_UNESCAPED_SLASHES),
                'service_id' => $service->id,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Linode reconciliation module log failed: '.$e->getMessage());
        }
    }

    /**
     * Staff re-baseline of the transfer ledger: re-anchors the counters to a
     * fresh provider read. Pending balances, floors and candidates are
     * cleared; already-billed history stays untouched. Guarded by typed
     * confirmation and refuses when the provider read fails.
     */
    public function serverRebaselineTransfer(Service $service): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        if (! $this->typedConfirmationMatches($service)) {
            return $this->fail('Type the server name to confirm re-baselining the transfer ledger.', 'CONFIRM_MISMATCH', false);
        }

        $api = $this->client($server);
        $transfer = $api->get("linode/instances/{$id}/transfer");
        $used = (int) ($transfer['data']['used'] ?? -1);
        $this->logModule($service, 'serverRebaselineTransfer', ['used_bytes' => $used], $transfer);
        if (! $transfer['ok']) {
            return $this->fail('Could not read the transfer usage: '.$transfer['error'], $this->errorCodeFor($transfer), $this->isRetryableStatus($transfer['status']), $transfer['retry_after'] ?? null);
        }

        if (! is_numeric($transfer['data']['used'] ?? null) || $used < 0) {
            return $this->fail('The provider returned an unusable transfer reading.', 'INVALID_TRANSFER_READING', false);
        }

        $saved = DB::transaction(function () use ($service, $used): bool {
            $locked = Service::query()->whereKey($service->getKey())->lockForUpdate()->first();
            if (! $locked) {
                return false;
            }

            $data = $this->getModuleData($locked);
            $state = [
                'seen' => $used,
                'pending' => 0,
                'billed' => max(0, (int) ($data['linode_transfer_billed_cents'] ?? 0)),
                'floor' => 0,
                'candidate' => null,
                'pending_rates' => [],
                'high_water_month' => now('UTC')->format('Y-m'),
                'candidate_month' => null,
            ];
            $this->saveTransferState($locked, $data, $state);
            $service->module_data = $locked->module_data;
            $service->syncOriginalAttribute('module_data');

            return true;
        });

        if (! $saved) {
            return $this->fail('The service no longer exists; the transfer ledger was not re-baselined.', 'SERVICE_NOT_FOUND', false);
        }

        return $this->ok($service, 'Transfer billing was re-baselined to the current provider reading.');
    }

    /**
     * Refresh the recorded specs, addresses, transfer quota and status of
     * each service on this server from Linode's own view of the instances.
     */
    public function usageUpdate(Server $server): array
    {
        $api = $this->client($server);
        if (! $api->configured()) {
            return ['updated' => 0, 'errors' => 1];
        }

        $listing = $api->all('linode/instances');
        if (! $listing['ok']) {
            return ['updated' => 0, 'errors' => 1];
        }

        // Refresh values used by the customer panel from this scheduled path,
        // never while an interactive page is rendering.
        $this->warmCardCatalog($server);

        $instances = [];
        foreach ($listing['data'] as $instance) {
            $id = $instance['id'] ?? null;
            if ($id !== null) {
                $instances[(string) $id] = $instance;
            }
        }

        $services = Service::where('server_id', $server->id)
            ->whereIn('status', ['active', 'suspended'])
            ->get();

        $updated = 0;
        $errors = 0;

        foreach ($services as $service) {
            $id = (string) ($this->getModuleData($service)['linode_id'] ?? '');
            $instance = $id !== '' ? ($instances[$id] ?? null) : null;

            if (! $instance) {
                $errors++;

                continue;
            }

            // Specs, addresses, status, label and the disk limit: one place
            // writes what Linode says about the instance.
            $this->syncInstance($service, $instance);

            // The disk tile used to be a bytes capacity metric; services
            // polled before that change keep its row, and the staff strip
            // would show a stale tile forever.
            ServiceUsageMetric::query()
                ->where('service_id', $service->id)
                ->where('metric_key', 'disk')
                ->delete();

            $this->recentActivity($service, $server, true);
            $this->backupsInfo($service, $server, true);
            $this->statsInfo($service, $server, true);

            // This month's transfer, for the bandwidth columns: quota in GB,
            // usage in bytes on Linode's side, MB in the services table.
            $transfer = $api->get("linode/instances/{$id}/transfer");
            if ($transfer['ok']) {
                $quotaGb = (float) ($transfer['data']['quota'] ?? 0);
                if ($quotaGb <= 0) {
                    // A pooled account may report no per-instance quota.
                    $quotaGb = (float) ($instance['specs']['transfer'] ?? 0);
                }
                $usedBytes = (float) ($transfer['data']['used'] ?? 0);

                $attributes = [];
                if ($quotaGb > 0) {
                    $attributes['bw_limit'] = (int) round($quotaGb * 1024);
                }
                $attributes['bw_usage'] = (int) ceil($usedBytes / 1048576);

                $service->update($attributes);

                // What Linode bills for, in GB over the quota: the customer
                // card shows it. Capture the previous poll's reading first so
                // the ledger can corroborate a reset against the provider.
                $billableGb = (int) ($transfer['data']['billable'] ?? 0);
                $previousBillableGb = (int) ($this->getModuleData($service)['linode_transfer_billable'] ?? 0);
                $this->setModuleData($service, ['linode_transfer_billable' => $billableGb]);

                // Our own charge, at the exact per-GB rate (see the helper).
                try {
                    $this->billTransferOverage($service, $transfer['data'], $quotaGb, $previousBillableGb);
                } catch (\Throwable $e) {
                    // The billing transaction rolls back both the charge and
                    // its counters. Report the failed service to the caller
                    // so the next usage run can safely retry it.
                    $errors++;
                    Log::error('Linode transfer overage update failed', ['service_id' => $service->id, 'reason' => $e->getMessage()]);
                }
            }

            $updated++;
        }

        return ['updated' => $updated, 'errors' => $errors];
    }

    /**
     * The instance outlives the billing period; a paid renewal needs no call.
     */
    public function renew(Service $service): array
    {
        return $this->ok($service, 'The instance continues into the new billing period.');
    }

    // ─────────────────────────── usage provider ───────────────────────────

    /**
     * The tiles on the staff and client service pages. Feeding the legacy
     * columns keeps the disk/bandwidth numbers PNLCS already bills with.
     *
     * @return list<array<string, mixed>>
     */
    public function metrics(): array
    {
        return [
            ['key' => 'cpu', 'label' => 'CPU', 'unit' => 'percent', 'icon' => 'fa-microchip', 'icon_client' => 'ri-cpu-line', 'order' => 0],
            // Linode reports disk as an I/O rate and the plan's allocation,
            // never as space in use - so the tile is a counter, and the
            // allowance is listed in the usage card instead. The unit sits in
            // the label because the strip renders a bare number: "12" alone
            // says nothing.
            ['key' => 'disk_io', 'label' => 'Disk I/O (blocks/min)', 'unit' => 'count', 'icon' => 'fa-hard-drive', 'icon_client' => 'ri-hard-drive-2-line', 'order' => 1],
            ['key' => 'bandwidth', 'label' => 'Monthly transfer', 'unit' => 'bytes', 'icon' => 'fa-exchange-alt', 'icon_client' => 'ri-exchange-line', 'order' => 2, 'legacy_used' => 'bw_usage', 'legacy_limit' => 'bw_limit'],
            ['key' => 'network_in', 'label' => 'Network in (kbit/s)', 'unit' => 'count', 'icon' => 'fa-arrow-down', 'icon_client' => 'ri-arrow-down-line', 'order' => 3],
            ['key' => 'network_out', 'label' => 'Network out (kbit/s)', 'unit' => 'count', 'icon' => 'fa-arrow-up', 'icon_client' => 'ri-arrow-up-line', 'order' => 4],
            ['key' => 'swap', 'label' => 'Swap I/O (blocks/min)', 'unit' => 'count', 'icon' => 'fa-memory', 'icon_client' => 'ri-ram-line', 'order' => 5],
        ];
    }

    /**
     * The 1.x shim the customer usage strip still checks (the manifest's
     * UsageProvider is the real declaration). Delegating keeps one source.
     *
     * @return list<array<string, mixed>>
     */
    public function usageMetrics(): array
    {
        return $this->metrics();
    }

    /**
     * @return array<string, array{used: int|float|null, limit?: int|float|null}>
     */
    public function usageSnapshot(Service $service): array
    {
        return $this->snapshot($service);
    }

    /**
     * The customer usage strip asks for this live reading. PNLCS normalises it
     * through the manifest's usage provider; the method exists so the strip is
     * shown for this module at all.
     *
     * @return array<string, mixed>
     */
    public function liveUsage(Service $service): array
    {
        return app(ModuleUsage::class)->livePayload($this, $service);
    }

    /**
     * Current values for one service, in each metric's declared unit. Called
     * by the usage poller and the live-usage endpoint only — never while a
     * page renders.
     *
     * @return array<string, array{used: int|float|null, limit?: int|float|null}>
     */
    public function snapshot(Service $service): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return [];
        }

        $server = $this->getServer($service);
        if (! $server) {
            return [];
        }

        $api = $this->client($server, 15);

        // The live endpoint calls this on every page view and the hourly poll
        // calls it again per service. A very short cache coalesces those
        // bursts, but only once the hourly bookkeeping for this service is
        // done - otherwise the next call must still run it. A short negative
        // cache stops repeated provider calls while every endpoint is failing.
        $cacheKey = 'linode_usage_snapshot_'.$service->id;
        $negativeKey = $cacheKey.'_negative';
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && Cache::has('linode_poll_'.$service->id)) {
            return $cached;
        }
        if (Cache::has($negativeKey)) {
            return [];
        }

        // Parallel page views must not all ask the provider: a non-blocking
        // lock elects one fetcher, and losing requests are served the last
        // known snapshot (or nothing when there is none yet).
        try {
            $lock = Cache::lock('linode_usage_snapshot_'.$service->id.'.lock', 30);
            if (! $lock->get()) {
                return is_array($cached) ? $cached : [];
            }
        } catch (\Throwable) {
            // A cache store without lock support keeps the old best effort.
            $lock = null;
        }

        try {
            $instance = $api->get("linode/instances/{$id}");
            $transfer = $api->get("linode/instances/{$id}/transfer");
            $stats = $api->get("linode/instances/{$id}/stats");

            if (! $instance['ok'] && ! $transfer['ok'] && ! $stats['ok']) {
                // Remember the failure briefly so a burst of page views does
                // not keep hitting the shared provider rate limit.
                Cache::put($negativeKey, true, now()->addSeconds(15));

                return [];
            }

            // The platform's hourly poll calls this method for a module that
            // declares a usage provider - it never calls usageUpdate() then, so
            // the record sync, activity/snapshot warming and transfer billing
            // have to ride along here. The guard keeps the live-usage endpoint
            // (same method, once per page view) from repeating that work.
            $this->refreshHourlyState($service, $server, $instance, $transfer, $stats);

            $specs = $instance['ok'] ? (array) ($instance['data']['specs'] ?? []) : [];
            $snapshot = [];

            // Every declared metric is always returned, with null while Linode has
            // no reading (a new instance reports no stats for ~15 minutes): the
            // customer strip redraws only what it gets, so a missing key removed
            // the tile instead of showing it as waiting.
            // The stats endpoint's body is {data: {cpu, netv4, netv6, io}, title}:
            // the series live one level below the response's own data key. The
            // published schema describes the inner object instead, so an
            // unwrapped body is read too.
            $statsBody = [];
            if ($stats['ok']) {
                $body = (array) $stats['data'];
                $statsBody = is_array($body['data'] ?? null) ? $body['data'] : $body;
            }

            $cpu = null;
            if ($statsBody !== []) {
                // The latest reading of Linode's 24-hour series, in percent.
                $reading = $this->lastReading((array) ($statsBody['cpu'] ?? []));
                if ($reading !== null) {
                    $cpu = round($reading, 1);
                }
            }
            $snapshot['cpu'] = ['used' => $cpu, 'limit' => 100];

            // Public network throughput, both IP versions, in kbit/s. The
            // platform stores whole numbers, so the finer unit is used.
            foreach (['in' => 'network_in', 'out' => 'network_out'] as $direction => $key) {
                $v4 = $this->latestBits($statsBody, 'netv4', $direction);
                $v6 = $this->latestBits($statsBody, 'netv6', $direction);
                $snapshot[$key] = [
                    'used' => $v4 !== null || $v6 !== null ? (int) round(((float) $v4 + (float) $v6) / 1000) : null,
                    'limit' => null,
                ];
            }

            // Disk I/O and swap are rates (blocks per second), not space: the API
            // never says how full a filesystem is, so the tiles are counters and
            // the plan's allowance stands in for usage. The rate is converted to
            // blocks per minute before rounding, because PNLCS stores whole
            // numbers and a sub-1 block/s average would truncate to 0.
            foreach (['io' => 'disk_io', 'swap' => 'swap'] as $series => $key) {
                $rate = $statsBody !== [] ? $this->lastReading((array) ($statsBody['io'][$series] ?? [])) : null;
                $snapshot[$key] = [
                    'used' => $rate !== null ? (int) round($rate * self::IO_BLOCKS_PER_MINUTE) : null,
                    'limit' => null,
                ];
            }

            if ($transfer['ok']) {
                $quotaGb = (float) ($transfer['data']['quota'] ?? 0);
                if ($quotaGb <= 0) {
                    // Some accounts pool transfer and report no per-instance
                    // quota; the plan's included transfer is the allowance.
                    $quotaGb = (float) ($specs['transfer'] ?? 0);
                }

                $snapshot['bandwidth'] = [
                    'used' => (float) ($transfer['data']['used'] ?? 0),
                    // Bytes are whole: the API's quota is GB, so the product is a
                    // float unless it is rounded back to an int.
                    'limit' => $quotaGb > 0 ? (int) round($quotaGb * 1073741824) : null,
                ];
            }

            // Only a real reading is cached: an all-null page would otherwise
            // hide the next successful poll for the cache lifetime.
            if ($instance['ok'] || $transfer['ok'] || $stats['ok']) {
                Cache::put($cacheKey, $snapshot, now()->addSeconds(15));
                Cache::forget($negativeKey);
            }

            return $snapshot;
        } finally {
            $lock?->release();
        }
    }

    /**
     * The record-keeping usageUpdate() does for older platforms, run from the
     * hourly poll through snapshot(): sync what the instance is, warm the
     * activity/snapshot/catalog caches the customer card reads, and bill
     * transfer overage. Guarded to once an hour per service, because the
     * live-usage endpoint calls snapshot() on every page view.
     *
     * @param  array<string, mixed>  $instance
     * @param  array<string, mixed>  $transfer
     * @param  array<string, mixed>  $stats
     */
    private function refreshHourlyState(Service $service, Server $server, array $instance, array $transfer, array $stats): void
    {
        $key = 'linode_poll_'.$service->id;
        if (Cache::has($key)) {
            return;
        }

        // One runner per service: Cache::has() followed by work is not atomic,
        // so two page views could both pass it. The lock is the guard; the
        // marker below is written only after the work completed.
        try {
            $lock = Cache::lock($key.'.lock', 120);
            if (! $lock->get()) {
                return;
            }
        } catch (\Throwable) {
            // A cache store without lock support keeps the old best effort.
            $lock = null;
        }

        $completed = false;

        try {
            if ($instance['ok']) {
                // Status, label, addresses, specs and the disk limit: one
                // place writes what Linode says about the instance.
                $this->syncInstance($service, (array) $instance['data']);

                // The disk tile used to be a bytes capacity metric; services
                // polled before that change keep its row, and the staff strip
                // would show a stale tile forever. usageUpdate() cleaned this
                // up on the legacy poll path; the 1.37 poller reads
                // snapshot(), so the cleanup rides along here.
                ServiceUsageMetric::query()
                    ->where('service_id', $service->id)
                    ->where('metric_key', 'disk')
                    ->delete();
            }

            $this->recentActivity($service, $server, true);
            $this->backupsInfo($service, $server, true);

            $statsId = $this->instanceId($service);
            if ($statsId !== null && $stats['ok']) {
                Cache::put('linode_stats_'.$statsId, $this->parseStats((array) $stats['data']), now()->addHours(2));
            }

            $catalogKey = 'linode_poll_catalog_'.$server->id;
            if (! Cache::has($catalogKey)) {
                $this->warmCardCatalog($server);
                // Warm the storefront plan catalogue on the same hourly path;
                // StorePlans::warm() swallows failures and never throws here.
                \Modules\Servers\Linode\StorePlans::warm();
                Cache::put($catalogKey, true, now()->addMinutes(55));
            }

            $billingOk = true;
            if ($transfer['ok']) {
                $quotaGb = (float) ($transfer['data']['quota'] ?? 0);
                if ($quotaGb <= 0) {
                    // Some accounts pool transfer and report no per-instance
                    // quota; the plan's included transfer is the allowance.
                    $quotaGb = (float) ($instance['data']['specs']['transfer'] ?? 0);
                }

                $billableGb = (int) ($transfer['data']['billable'] ?? 0);
                // The stored billable is the previous poll's reading: capture
                // it before the current one replaces it, so the ledger can
                // corroborate a reset against the provider's own counter.
                $previousBillableGb = (int) ($this->getModuleData($service)['linode_transfer_billable'] ?? 0);
                $this->setModuleData($service, ['linode_transfer_billable' => $billableGb]);

                try {
                    $this->billTransferOverage($service, $transfer['data'], $quotaGb, $previousBillableGb);
                } catch (\Throwable $e) {
                    $billingOk = false;
                    Log::error('Linode transfer overage update failed', ['service_id' => $service->id, 'reason' => $e->getMessage()]);
                }
            }

            // A stats body without the io series leaves both I/O tiles blank;
            // one line here says why instead of the page showing "—" with no
            // trace anywhere.
            if ($stats['ok']) {
                $body = (array) $stats['data'];
                $statsBody = is_array($body['data'] ?? null) ? $body['data'] : $body;
                if (! isset($statsBody['io']) || ! is_array($statsBody['io'])) {
                    Log::warning('Linode stats response has no io series', ['service_id' => $service->id, 'keys' => array_keys($statsBody)]);
                }
            }

            // A failed instance read or a failed charge is retried on the next
            // poll; a successful run is the only thing that gets the marker.
            $completed = $instance['ok'] && $billingOk;
        } catch (\Throwable $e) {
            Log::warning('Linode hourly state refresh failed', ['service_id' => $service->id, 'reason' => $e->getMessage()]);
        } finally {
            if ($completed) {
                Cache::put($key, true, now()->addMinutes(55));
            }
            $lock?->release();
        }
    }

    // ─────────────────────────── staff service page ───────────────────────────

    public function isProvisioned(Service $service): bool
    {
        return $this->instanceId($service) !== null;
    }

    /**
     * Whether the instance still exists on Linode, asked before staff close
     * the service record: true when it is there, false when Linode says it is
     * gone, null when the API cannot answer.
     */
    public function accountOnServer(Service $service): ?bool
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return false;
        }

        $server = $this->getServer($service);
        if (! $server) {
            return null;
        }

        $result = $this->client($server, 15)->get("linode/instances/{$id}");
        if ($result['ok']) {
            return true;
        }

        return $result['status'] === 404 ? false : null;
    }

    /**
     * Extra {fields} for the operator's welcome and service mail templates.
     *
     * @return array<string, string>
     */
    public function emailMergeFields(Service $service): array
    {
        $data = $this->getModuleData($service);

        return array_filter([
            'linode_hostname' => (string) ($data['linode_label'] ?? $service->domain ?? ''),
            'linode_ipv4' => (string) ($data['linode_ipv4'] ?? ''),
            'linode_private_ipv4' => (string) ($data['linode_private_ipv4'] ?? ''),
            'linode_ipv6' => (string) ($data['linode_ipv6'] ?? ''),
            'linode_region' => (string) ($data['linode_region'] ?? ''),
            'linode_image' => $this->imageLabel((string) ($data['linode_image'] ?? '')),
        ], fn ($value) => $value !== '');
    }

    public function adminAreaPanel(Service $service): ?Htmlable
    {
        return $this->panel('admin-panel.blade.php', $service);
    }

    /**
     * Staff buttons, gated on the last recorded instance status so the page
     * never calls the API while rendering.
     *
     * @return array<string, string> method => label
     */
    public function adminActions(?Service $service = null): array
    {
        if (! $service instanceof Service) {
            return [];
        }

        $status = (string) ($this->getModuleData($service)['linode_status'] ?? '');

        $buttons = $this->buttonsForStatus($status);
        $buttons['serverRefresh'] = 'Refresh status';
        $buttons['serverResetSshHostKey'] = 'Reset saved SSH host key';

        $data = $this->getModuleData($service);
        if (is_array($data['linode_package_change_pending'] ?? null)) {
            $buttons['serverRetryPackageChange'] = 'Retry pending plan change';
        }
        $buttons['serverRebaselineTransfer'] = 'Re-baseline transfer';

        return $buttons;
    }

    /**
     * What giving up the service's add-ons on a plan change would lose for
     * good, shown by PNLCS's upgrade page above the plan options.
     *
     * @return list<string>
     */
    public function optionRemovalWarnings(Service $service): array
    {
        $data = $this->getModuleData($service);
        $warnings = [];

        if (! empty($data['linode_backups_enabled'])) {
            $warnings[] = 'If the new plan or options do not include Backups, backups are turned off and all existing backups and snapshots on this server are deleted. This cannot be undone.';
        }

        if (trim((string) ($data['linode_private_ipv4'] ?? '')) !== '') {
            $warnings[] = 'If the new plan or options do not include a Private IPv4 address, that address is released from this server and cannot be recovered.';
        }

        return $warnings;
    }

    /**
     * PNLCS asks this before an upgrade is invoiced (#276). Cancelling backups
     * on Linode deletes every backup on file, and a released private IPv4
     * cannot be recovered, so a move that would lose either is refused until
     * the customer acknowledges it. A plan change also cannot move an
     * instance between regions, so a package whose carried or submitted
     * region differs from the instance's recorded region is refused here -
     * before an invoice exists - as well as in changePackage() against the
     * live instance.
     *
     * The acknowledgement is posted by this module's client hook as
     * linode_confirm_loss. It is bound to the Upgrade core creates for the
     * accepted request by recordUpgradeConsent(), so a request core refuses
     * cannot replace a pending upgrade's consent, and the apply request after
     * payment can only use the consent of its own upgrade.
     *
     * @return array{problems: list<string>, warnings: list<string>}
     */
    public function packageChangeProblems(Service $service, Product $newProduct): array
    {
        $problems = [];
        $warnings = [];

        $regionProblem = $this->packageRegionProblem($service, $newProduct);
        if ($regionProblem !== null) {
            $problems[] = $regionProblem;
        }

        $losses = $this->packageLosses($service, $newProduct);
        if (in_array(true, $losses, true)) {
            $messages = $this->lossMessages($losses);
            if ($this->lossConfirmed($losses)) {
                $warnings = $messages;
            } else {
                $problems = array_merge($problems, $messages);
            }
        }

        return ['problems' => $problems, 'warnings' => $warnings];
    }

    /**
     * Refuse an unacknowledged same-product option upgrade before core
     * inserts it. PNLCS has no packageChangeProblems() preflight on the
     * OptionUpgradeService path, so without this a lossy option change would
     * insert (and invoice) even when the acknowledgement is missing; the
     * module would only refuse later, after core had committed the change.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function guardOptionUpgradeConsent(Upgrade $upgrade): void
    {
        if ((string) $upgrade->type !== 'configoptions') {
            return;
        }

        $context = $this->upgradeConsentContext($upgrade);
        if ($context === null) {
            return;
        }

        [, , $losses] = $context;
        if (! in_array(true, $losses, true) || $this->lossConfirmed($losses)) {
            return;
        }

        throw \Illuminate\Validation\ValidationException::withMessages([
            'linode_confirm_loss' => 'This change would delete Backups or release the Private IPv4 address. Acknowledge the data loss on the upgrade form first.',
        ]);
    }

    /**
     * Bind a posted data-loss acknowledgement to the Upgrade core has just
     * accepted. Called from the Upgrade::created listener in hooks.php, after
     * the request has passed packageChangeProblems()/guardOptionUpgradeConsent()
     * and any other core refusal, so a rejected request never replaces
     * another upgrade's consent. The accepted upgrade's own normalized
     * selection is used to derive the losses, not the raw form, so the
     * recorded consent describes exactly what will be applied after payment.
     */
    public function recordUpgradeConsent(Upgrade $upgrade): void
    {
        $context = $this->upgradeConsentContext($upgrade);
        if ($context === null) {
            return;
        }

        [$service, $product, $losses] = $context;
        if (! in_array(true, $losses, true) || ! $this->lossConfirmed($losses)) {
            return;
        }

        $this->storeLossConsent($service, $upgrade, $product, $losses);
    }

    /**
     * The service, target product and losses described by an Upgrade's own
     * accepted selection. Used by both the pre-insert guard and the consent
     * captured after insert, so both agree on what the change would destroy.
     *
     * @return array{0: Service, 1: Product, 2: array{backups: bool, private_ipv4: bool}}|null
     */
    private function upgradeConsentContext(Upgrade $upgrade): ?array
    {
        $type = (string) $upgrade->type;
        if (! in_array($type, ['product', 'configoptions'], true)) {
            return null;
        }

        $service = Service::with('product')->find($upgrade->rel_id);
        if (! $service || ! $service->product) {
            return null;
        }

        if ($type === 'product') {
            $product = Product::find((int) $upgrade->new_value);
            if (! $product) {
                return null;
            }
            $targetValues = $this->upgradeOptionsValues($upgrade->options);
        } else {
            $product = $service->product;
            $decoded = json_decode((string) $upgrade->new_value, true);
            $targetValues = is_array($decoded) && is_array($decoded['options'] ?? null)
                ? $this->payloadValues($decoded['options'])
                : [];
        }

        return [$service, $product, $this->lossesForTargetValues($service, $product, $targetValues)];
    }

    public function adminServiceFields(Service $service): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function saveAdminServiceFields(Service $service, array $values): void
    {
        // The staff tab needs no extra fields today.
    }

    // ─────────────────────────── client area ───────────────────────────

    public function clientAreaPanel(Service $service): ?Htmlable
    {
        // Customer page rendering is local-only. A cold cache falls back to
        // the service's recorded values while the usage refresh warms it.
        $emptyCatalog = ['regions' => [], 'types' => [], 'images' => [], 'all_images' => []];
        $catalog = $service->server !== null
            ? Cache::get('linode_card_catalog_'.$service->server->id, $emptyCatalog)
            : $emptyCatalog;

        // The image select posts an opaque token, never the provider's id,
        // and offers only the operating systems the product allows.
        // Even a stale cached catalog can never surface the account's own
        // images: the linode/ namespace is the public one.
        $catalogImages = array_filter($catalog['images'], fn ($id) => str_starts_with((string) $id, 'linode/'), ARRAY_FILTER_USE_KEY);
        $allowed = $this->allowedImages($service);
        if ($allowed !== []) {
            $catalogImages = array_intersect_key($catalogImages, array_flip($allowed));
        }

        $images = [];
        foreach ($catalogImages as $id => $label) {
            // Managed-service wording ("for LKE", "Kubernetes ... on") is the
            // provider's, so every label is cleaned, not just the current one.
            $images[$this->imageToken((string) $id)] = $this->imageLabel((string) $id, $catalog['images']);
        }

        $currentImage = (string) ($this->getModuleData($service)['linode_image'] ?? '');
        $currentImageToken = $currentImage !== '' ? $this->imageToken($currentImage) : '';
        // The service's own image stays selectable for recovery, unless it is
        // one of the account's private images: those are never shown to
        // customers (the linode/ namespace is the public one).
        if ($currentImageToken !== '' && ! isset($images[$currentImageToken]) && str_starts_with($currentImage, 'linode/')) {
            $images = [$currentImageToken => $this->imageLabel($currentImage, $catalog['all_images'] ?? [])] + $images;
        }

        // The exact transfer allowance and usage in bytes: the stored usage
        // poll row is authoritative (the same number the live usage endpoint
        // returns), so the panel and the core tile never round differently.
        // Older services without stored rows fall back to the legacy MB
        // columns, exactly as before.
        $bandwidthRow = $service->usageMetricRows()->where('metric_key', 'bandwidth')->first();
        $bandwidth = null;
        if ($bandwidthRow !== null && $bandwidthRow->used !== null) {
            $bandwidth = [
                'used' => (int) $bandwidthRow->used,
                'limit' => $bandwidthRow->limit !== null ? (int) $bandwidthRow->limit : null,
            ];
        }

        $options = $this->serviceOptions($service);
        $addons = [
            'backups' => $this->optionBool($options, 'linode_backups', false),
            'private_ipv4' => $this->optionBool($options, 'linode_private_ip', false),
        ];

        return $this->panel('client-panel.blade.php', $service, [
            'regions' => $catalog['regions'],
            'images' => $images,
            'osLogos' => $this->osLogoMap(),
            'currentImageToken' => $currentImageToken,
            'activity' => $service->server !== null ? $this->recentActivity($service, $service->server) : [],
            'snapshotInfo' => $service->server !== null ? $this->backupsInfo($service, $service->server) : [],
            'stats' => $service->server !== null ? $this->statsInfo($service, $service->server) : [],
            'bandwidth' => $bandwidth,
            'addons' => $addons,
        ]);
    }

    /**
     * Customer buttons. This is also the authorization list for the forms on
     * the customer's card: the core route runs only a function listed here,
     * so it is built from the same specs the card renders.
     *
     * @return array<string, string> method => label
     */
    public function clientFunctions(?Service $service = null): array
    {
        if (! $service instanceof Service) {
            return [];
        }

        return array_map(
            fn (array $spec) => (string) $spec['label'],
            $this->clientActionSpecs($service)
        );
    }

    // ─────────────────────────── customer/staff buttons ───────────────────────────

    public function serverBoot(Service $service): array
    {
        return $this->power($service, 'boot', 'Instance booted.');
    }

    public function serverShutdown(Service $service): array
    {
        return $this->power($service, 'shutdown', 'Instance shut down.');
    }

    public function serverReboot(Service $service): array
    {
        return $this->power($service, 'reboot', 'Instance reboot started.');
    }

    /**
     * Boot the instance into the recovery environment. Linode calls this
     * rescue mode: the instance starts from a small recovery image with the
     * disks attached, so the customer can repair a broken system over SSH
     * with the root password. A normal reboot leaves it again.
     */
    public function serverRescue(Service $service): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $api = $this->client($server);

        $live = $api->get("linode/instances/{$id}");
        if (! $live['ok']) {
            return $this->fail('Could not read the server status: '.$live['error'], $this->errorCodeFor($live), $this->isRetryableStatus($live['status']), $live['retry_after'] ?? null);
        }

        $status = strtolower((string) ($live['data']['status'] ?? ''));
        if ($status !== '' && $status !== 'running' && ! in_array($status, self::OFFLINE_STATUSES, true)) {
            return $this->fail('The server is busy ('.$this->neutralWord($status).'). Wait for the current action to finish and try again.', 'INSTANCE_BUSY', false);
        }

        $disks = $api->all("linode/instances/{$id}/disks");
        if (! $disks['ok']) {
            return $this->fail('Could not read the server disks: '.$disks['error'], 'API_ERROR', true);
        }

        // Rescue attaches the disks in order as sda, sdb, ... (up to seven).
        $devices = [];
        foreach (array_slice((array) $disks['data'], 0, 7) as $index => $disk) {
            $diskId = (int) ($disk['id'] ?? 0);
            if ($diskId <= 0) {
                continue;
            }
            $slot = 'sd'.chr(ord('a') + $index);
            $devices[$slot] = ['disk_id' => $diskId, 'volume_id' => null];
        }

        if ($devices === []) {
            return $this->fail('This server has no disk that can be attached in rescue mode.', 'NO_DISK', false);
        }

        $result = $api->post("linode/instances/{$id}/rescue", ['devices' => $devices]);
        $this->logModule($service, 'serverRescue', ['devices' => array_keys($devices)], $result);
        if (! $result['ok']) {
            return $this->fail('Could not start rescue mode: '.$result['error'], $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
        }

        $this->setModuleData($service, ['linode_status' => 'booting', 'linode_rescue_mode' => true]);
        $this->forgetActivity($id);
        $this->sendRescueEmail($service);

        return $this->ok($service, 'The server is rebooting into rescue mode. Reboot normally from this page or Settings to return to your installed system; the web console and normal SSH login are unavailable while rescue mode is active.');
    }

    /**
     * Linode keeps one manual snapshot per instance: a new one replaces the
     * previous.
     */
    public function serverSnapshot(Service $service): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance to snapshot.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('This service has no instance to snapshot.', 'NO_INSTANCE', false);
        }

        $api = $this->client($server);

        // Snapshots are part of Linode's Backup service: without backups the
        // API's refusal is a raw error a customer cannot act on.
        $instance = $api->get("linode/instances/{$id}");
        if ($instance['ok'] && ($instance['data']['backups']['enabled'] ?? false) === false) {
            return $this->fail('Backups are not enabled for this instance, so a snapshot cannot be taken. Ask support to enable backups.', 'BACKUPS_DISABLED', false);
        }

        $label = $this->brandSlug($server).'-'.now()->format('Ymd-His');
        $result = $api->post("linode/instances/{$id}/backups", ['label' => $label]);
        $this->logModule($service, 'serverSnapshot', ['label' => $label], $result);
        if (! $result['ok']) {
            return $this->fail('Snapshot failed: '.$result['error'], $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
        }

        // Freeze the card's actions until the next refresh reports the real
        // status: a second snapshot or a reboot during one is refused anyway.
        $this->setModuleData($service, ['linode_status' => 'snapshotting']);
        $this->forgetActivity($id);

        return $this->ok($service, 'Snapshot '.$label.' started. It replaces any previous snapshot.');
    }

    /**
     * Re-read the instance from Linode and store what it says. The customer's
     * refresh is the way out of a stale status (the card hides actions while
     * the recorded status is "provisioning"); the usage poll uses it too.
     */
    public function serverRefresh(Service $service): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $api = $this->client($server);

        $result = $api->get("linode/instances/{$id}");
        $this->logModule($service, 'serverRefresh', [], $result);
        if (! $result['ok']) {
            return $this->fail('Could not read the instance: '.$result['error'], $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
        }

        $this->syncInstance($service, (array) $result['data']);

        // The addresses and their reverse DNS come from a second endpoint;
        // the card's rDNS block reads them from the stored list.
        $ips = $this->fetchInstanceIps($api, $id);
        if ($ips['ok']) {
            $this->storeInstanceIps($service, $ips['ips']);
        }

        // Refresh also renews what the card reads: activity, snapshot, graphs.
        $this->recentActivity($service, $server, true);
        $this->backupsInfo($service, $server, true);
        $this->statsInfo($service, $server, true);
        $this->warmCardCatalog($server);

        // The staff usage card reads stored rows, not the live snapshot, so
        // without this a manual refresh kept showing the last poll's values
        // (often an idle server's zeros) until the next hourly run.
        $usage = app(ModuleUsage::class);
        $snapshot = $this->snapshot($service);
        if ($snapshot !== []) {
            $usage->persist($service, $this->metrics(), $snapshot);
        }

        return $this->ok($service, 'Status refreshed: '.((string) ($result['data']['status'] ?? 'unknown')).'.');
    }

    /**
     * Rename the instance (Linode's label). The label is constrained by
     * Linode's naming rules, so the customer's input is cleaned the same way
     * an order's hostname is.
     */
    public function serverRename(Service $service): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $raw = trim((string) request()->input('new_hostname', ''));
        if ($raw === '') {
            return $this->fail('Enter a hostname first.', 'INVALID_LABEL', false);
        }

        $label = $this->safeLabel($raw, $server);
        $old = (string) ($this->getModuleData($service)['linode_label'] ?? '');

        $result = $this->client($server)->call('PUT', "linode/instances/{$id}", ['label' => $label]);
        $this->logModule($service, 'serverRename', ['label' => $label], $result);
        if (! $result['ok']) {
            return $this->fail('Rename failed: '.$result['error'], $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
        }

        $this->setModuleData($service, ['linode_label' => $label]);

        // The service name followed the Linode name when it was auto-derived
        // from it; a domain the customer chose is theirs and is left alone.
        if ($old !== '' && strcasecmp(trim((string) $service->domain), $old) === 0) {
            $service->update(['domain' => $label]);
        }

        return $this->ok($service, 'Hostname changed to '.$label.($label !== $raw ? ' (the hostname was adjusted to the allowed characters).' : '.'));
    }

    /**
     * Reset the root password from the customer's card. Linode only applies a
     * root password reset while the instance is powered off, so that is
     * checked before the API call rather than leaving the customer with a
     * password that was never set.
     */
    public function serverPassword(Service $service): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $password = (string) request()->input('new_password', '');
        $confirmation = (string) request()->input('new_password_confirmation', '');

        if ($password !== $confirmation) {
            return $this->fail('The two passwords do not match.', 'WEAK_PASSWORD', false);
        }

        if (! $this->passwordLooksValid($password)) {
            return $this->fail('Use at least 10 characters with letters and numbers.', 'WEAK_PASSWORD', false);
        }

        $api = $this->client($server);
        $live = $api->get("linode/instances/{$id}");
        if (! $live['ok']) {
            return $this->fail('Could not read the server status: '.$live['error'], $this->errorCodeFor($live), $this->isRetryableStatus($live['status']), $live['retry_after'] ?? null);
        }

        $status = strtolower((string) ($live['data']['status'] ?? ''));
        $offline = in_array($status, ['offline', 'stopped'], true);

        if ($offline) {
            // The provider's answer replaces a stale "shutting_down" left by
            // an earlier attempt that timed out.
            $recorded = (string) ($this->getModuleData($service)['linode_status'] ?? '');
            if ($recorded !== $status) {
                $this->setModuleData($service, ['linode_status' => $status]);
            }
        }

        // Linode only applies a root password reset while the instance is
        // powered off. The customer should not have to juggle a shutdown and
        // a second submit: a running instance is shut down for the change,
        // the reset is relayed once it is offline, and the instance is booted
        // again afterwards unless the customer asked to leave it off.
        $rebootAfter = request()->has('reboot_after') ? request()->boolean('reboot_after') : true;
        $pendingReboot = ! empty($this->getModuleData($service)['linode_password_reboot_pending']);

        if (! $offline && $status !== 'running') {
            if ($status === '') {
                return $this->fail('The server status is not known yet. Refresh the status and try again.', 'INSTANCE_STATUS_UNKNOWN', false);
            }

            if ($status === 'shutting_down' && $pendingReboot) {
                return $this->fail('The server is still shutting down. Submit the new password again to finish; it will be started again afterwards.', 'INSTANCE_STOPPING', true);
            }

            return $this->fail('The server is busy ('.$this->neutralWord($status).'). Wait for the current action to finish and try again.', 'INSTANCE_BUSY', false);
        }

        $wasRunning = ! $offline;

        if ($wasRunning) {
            $shutdown = $api->post("linode/instances/{$id}/shutdown");
            $this->logModule($service, 'serverPasswordShutdown', [], $shutdown);
            if (! $shutdown['ok']) {
                return $this->fail('The server could not be shut down for the password change: '.$shutdown['error'], $this->errorCodeFor($shutdown), $this->isRetryableStatus($shutdown['status']), $shutdown['retry_after'] ?? null);
            }

            // Keep the reboot intent on the service: the submit may time out
            // and be retried in a later request, when the instance is already
            // offline and would otherwise look like it never had to restart.
            $this->setModuleData($service, [
                'linode_status' => 'shutting_down',
                'linode_password_reboot_pending' => $rebootAfter,
            ]);
            $this->forgetActivity($id);

            $waited = 0;
            $becameOffline = false;
            $lastStatus = 'shutting_down';
            while ($waited < self::PASSWORD_SHUTDOWN_TIMEOUT) {
                Sleep::for(self::PASSWORD_POLL_SECONDS)->seconds();
                $waited += self::PASSWORD_POLL_SECONDS;

                $check = $api->get("linode/instances/{$id}");
                if (! $check['ok']) {
                    continue;
                }

                $next = strtolower((string) ($check['data']['status'] ?? ''));
                if ($next !== '') {
                    $lastStatus = $next;
                }
                // shutting_down is still a transition: wait for the instance
                // to actually report offline/stopped before changing the
                // password, or the provider refuses the reset.
                if ($next === 'offline' || $next === 'stopped') {
                    $becameOffline = true;
                    break;
                }
            }

            if (! $becameOffline) {
                // Bounded wait, not a multi-minute request: the pending flag
                // makes the retry finish the job (and start the instance).
                $this->setModuleData($service, ['linode_status' => $lastStatus]);

                return $this->fail('The server is still shutting down. Submit the new password again to finish; it will be started again afterwards.', 'INSTANCE_STOPPING', true);
            }

            $this->setModuleData($service, ['linode_status' => 'offline']);
        }

        $result = $this->changePassword($service, $password);

        // Put the server back online even if the reset was refused, so a
        // failed password change never leaves it powered off. A reboot owed
        // by an earlier attempt is honoured even when this retry found the
        // instance already offline.
        $shouldBoot = $rebootAfter && ($wasRunning || $pendingReboot);

        if (! $shouldBoot && $pendingReboot) {
            $this->setModuleData($service, ['linode_password_reboot_pending' => false]);
        }

        if ($shouldBoot) {
            $boot = $api->post("linode/instances/{$id}/boot");
            $this->logModule($service, 'serverPasswordBoot', [], $boot);

            if ($boot['ok']) {
                $this->setModuleData($service, ['linode_status' => 'booting', 'linode_rescue_mode' => false, 'linode_password_reboot_pending' => false]);
                $this->forgetActivity($id);
            } else {
                $this->setModuleData($service, ['linode_status' => 'offline', 'linode_rescue_mode' => false, 'linode_password_reboot_pending' => false]);

                if ($result['success']) {
                    return $this->ok($service, 'Root password changed. The server could not be started automatically ('.$boot['error'].') - boot it from the panel.');
                }

                return $result;
            }
        }

        if (! $result['success']) {
            return $result;
        }

        if ($wasRunning || $pendingReboot) {
            return $this->ok($service, $rebootAfter
                ? 'Root password changed. The server was restarted and is coming back online.'
                : 'Root password changed. The server remains powered off.');
        }

        return $this->ok($service, 'Root password changed.');
    }

    /**
     * Put the last manual snapshot back on the instance. It overwrites the
     * disks, so the customer types the server name to confirm.
     */
    public function serverRestore(Service $service): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        if (! $this->typedConfirmationMatches($service)) {
            return $this->fail('Type the server name to confirm the restore.', 'CONFIRM_MISMATCH', false);
        }

        $api = $this->client($server);

        $backups = $api->get("linode/instances/{$id}/backups");
        $this->logModule($service, 'serverRestore', [], $backups);
        if (! $backups['ok']) {
            return $this->fail('Could not read the instance backups: '.$backups['error'], $this->errorCodeFor($backups), $this->isRetryableStatus($backups['status']), $backups['retry_after'] ?? null);
        }

        // Every backup on file is restorable, not just the manual snapshot:
        // the list on the page posts the id, and it is checked here against
        // what the API actually has (the form is not the authority).
        $data = (array) $backups['data'];
        $available = [];
        foreach ((array) ($data['automatic'] ?? []) as $backup) {
            if (is_array($backup) && ! empty($backup['id']) && ! empty($backup['available'])) {
                $available[(int) $backup['id']] = (string) ($backup['created'] ?? '');
            }
        }
        $current = $data['snapshot']['current'] ?? null;
        if (is_array($current) && ! empty($current['id']) && ! empty($current['available'])) {
            $available[(int) $current['id']] = (string) ($current['created'] ?? '');
        }

        $requested = (int) request()->input('backup_id', 0);
        if ($requested === 0) {
            // No id: the newest available backup.
            arsort($available);
            $requested = (int) (array_key_first($available) ?? 0);
        }

        if (! isset($available[$requested])) {
            return $this->fail('That backup is not available to restore. Refresh the page and pick one from the list.', 'NO_SNAPSHOT', false);
        }

        $result = $api->post("linode/instances/{$id}/backups/{$requested}/restore", [
            'linode_id' => $id,
            'overwrite' => true,
        ]);
        $this->logModule($service, 'serverRestore', ['backup_id' => $requested], $result);
        if (! $result['ok']) {
            return $this->fail('Restore failed: '.$result['error'], $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
        }

        $this->setModuleData($service, ['linode_status' => 'rebooting', 'linode_rescue_mode' => false]);
        // A restored backup may carry another host key; re-pin on next use.
        $this->forgetModuleData($service, 'linode_ssh_host_key');
        $this->forgetActivity($id);

        return $this->ok($service, 'Backup from '.($available[$requested] ?: 'the selected date').' is being restored. The server reboots when it finishes.');
    }

    /**
     * Wipe the instance and install the image again. Destructive: the
     * customer types the server name to confirm, and the new root password is
     * stored on the service rather than shown or mailed.
     */
    public function serverRebuild(Service $service): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        if (! $this->typedConfirmationMatches($service)) {
            return $this->fail('Type the server name to confirm the reinstall. It erases the disk.', 'CONFIRM_MISMATCH', false);
        }

        $data = $this->getModuleData($service);

        $posted = trim((string) request()->input('image', ''));
        $recorded = (string) ($data['linode_image'] ?? '');
        $allowed = $this->allowedImages($service);
        $candidates = $allowed !== []
            ? $allowed
            : array_keys($this->catalog($server, 5)['images'] ?? []);
        // Keep the currently installed image available for recovery even if
        // an operator has since removed it from the product's choices - but
        // never the account's private images, which customers must not see.
        if ($recorded !== '' && str_starts_with($recorded, 'linode/')) {
            $candidates[] = $recorded;
        }
        // A stale product config must not re-enable a private image either.
        $candidates = array_values(array_unique(array_filter(
            $candidates,
            fn ($id) => str_starts_with((string) $id, 'linode/')
        )));

        if ($posted !== '' && str_contains($posted, '/')) {
            // Direct API callers use provider ids, but the product policy
            // applies to those ids just as it does to rendered form tokens.
            $image = in_array($posted, $candidates, true) ? $posted : '';
        } elseif ($posted !== '') {
            // The form posts an opaque token; resolve it against the images
            // the product allows and the image the service already runs.
            $image = $this->imageFromToken($posted, $candidates) ?? '';
            if ($image === '') {
                return $this->fail('Choose an operating system from the list.', 'INVALID_IMAGE', false);
            }
        } else {
            $image = in_array($recorded, $candidates, true) ? $recorded : '';
        }

        if (! $this->looksLikeImageId($image)) {
            return $this->fail('Choose a valid operating system.', 'INVALID_IMAGE', false);
        }

        $password = (string) request()->input('new_password', '');
        if ($password === '') {
            $password = Str::password(24);
        } elseif (! $this->passwordLooksValid($password)) {
            return $this->fail('Use at least 10 characters with letters and numbers.', 'WEAK_PASSWORD', false);
        }

        $payload = ['image' => $image, 'root_pass' => $password, 'booted' => true];

        $sshKeys = $this->sshKeys($this->productConfig($service));
        if ($sshKeys !== []) {
            $payload['authorized_keys'] = $sshKeys;
        }

        $result = $this->client($server)->post("linode/instances/{$id}/rebuild", $payload);
        $this->logModule($service, 'serverRebuild', $this->safeRequest($payload), $result);
        if (! $result['ok']) {
            return $this->fail('Reinstall failed: '.$result['error'], $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
        }

        $service->password = $password;
        $service->save();
        $this->setModuleData($service, ['linode_status' => 'rebuilding', 'linode_image' => $image, 'linode_rescue_mode' => false]);
        // A reinstall creates a new host key on the instance: the old pin
        // would refuse every later console connection. Forget it and let the
        // first connection after the rebuild pin the new key (TOFU again).
        $this->forgetModuleData($service, 'linode_ssh_host_key');
        $this->forgetActivity($id);

        $this->sendRebuildEmail($service, $image);

        return $this->ok($service, 'Reinstall started on '.$this->imageLabel($image, $this->catalog($server, 5)['images'] ?? []).'. The new root password was saved on the service; use the root password reset on the service page if you need a new one.');
    }

    /**
     * Drop the saved SSH host-key pin. The next console connection runs the
     * first-use confirmation again instead of being refused by a pin that no
     * longer matches (for example after a restore or reinstall done outside
     * this module). Destructive in that the trust decision is reset, so the
     * customer types the server name to confirm.
     */
    public function serverResetSshHostKey(Service $service): array
    {
        if ($this->instanceId($service) === null) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        if (! $this->typedConfirmationMatches($service)) {
            return $this->fail('Type the server name to confirm clearing the saved SSH host key.', 'CONFIRM_MISMATCH', false);
        }

        $this->forgetModuleData($service, 'linode_ssh_host_key');
        // A pending first-use confirmation belongs to the key being replaced.
        Cache::forget('linode_ssh_host_key_confirmation_'.$service->getKey());
        $this->logModule($service, 'serverResetSshHostKey', [], ['ok' => true, 'status' => 200, 'error' => '']);

        return $this->ok($service, 'The saved SSH host key was cleared. The next console connection will ask you to confirm the server\'s key again.');
    }

    /**
     * Set (or reset) the reverse DNS of one of the instance's public IPs.
     *
     * The form is not the authority on which addresses the instance has: the
     * list is re-read from the API before the change.
     */
    public function serverRdns(Service $service): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $address = trim((string) request()->input('address', ''));
        $rdns = trim((string) request()->input('rdns', ''));

        if ($address === '') {
            return $this->fail('Choose an IP address first.', 'NO_ADDRESS', false);
        }

        if ($rdns !== '' && preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $rdns) !== 1) {
            return $this->fail('Enter a valid hostname (for example server.example.com), or leave it empty to reset it.', 'INVALID_RDNS', false);
        }

        $api = $this->client($server);

        $ips = $this->fetchInstanceIps($api, $id);
        if (! $ips['ok']) {
            return $this->fail('Could not read the instance addresses: '.$ips['error'], 'API_ERROR', true);
        }

        $owned = collect($ips['ips'])->firstWhere('address', $address);
        if ($owned === null || ! $owned['public']) {
            return $this->fail('That address does not belong to this instance.', 'NOT_OWNED', false);
        }

        $result = $api->call('PUT', 'networking/ips/'.$address, ['rdns' => $rdns !== '' ? $rdns : null]);
        $this->logModule($service, 'serverRdns', ['address' => $address, 'rdns' => $rdns], $result);
        if (! $result['ok']) {
            return $this->fail('Reverse DNS change failed: '.$result['error'], $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
        }

        // Keep the card's list current without another API call.
        $this->storeInstanceIps($service, array_map(function (array $ip) use ($address, $rdns) {
            if ($ip['address'] === $address) {
                $ip['rdns'] = $rdns;
            }

            return $ip;
        }, $ips['ips']));

        return $this->ok($service, $rdns !== ''
            ? 'Reverse DNS for '.$address.' set to '.$rdns.'.'
            : 'Reverse DNS for '.$address.' reset to the default.');
    }

    // ─────────────────────────── product panel ───────────────────────────

    public function productPanelAppliesTo(string $serverType): bool
    {
        return strtolower(trim($serverType)) === 'linode';
    }

    public function productPanel(Product $product): ?Htmlable
    {
        $cfg = $this->productConfigValues($product);

        $regions = $types = $images = [];
        $catalogError = '';

        $server = Server::query()->where('type', 'linode')->where('active', true)->where('disabled', false)->first();
        if ($server !== null) {
            $catalogData = $this->catalog($server, 10);
            $regions = $catalogData['regions'] ?? [];
            $types = $catalogData['types'] ?? [];
            $images = $catalogData['images'] ?? [];
            if ($regions === [] && $types === [] && $images === []) {
                $catalogError = 'Could not read the Linode catalog. Check the API token on the server record.';
            }
        } else {
            $catalogError = 'No active Linode server yet: save one under Setup → Servers to get live drop-downs. You can still type ids by hand.';
        }

        // What the order form already offers for this product.
        $orderFields = [];
        foreach (self::ORDER_FIELDS as $key => $field) {
            $orderFields[$key] = CustomField::productFields((int) $product->id)
                ->whereIn('field_name', [$field['name'], $field['legacy']])
                ->exists();
        }

        $orderOptions = [];
        foreach (self::ORDER_OPTIONS as $key => $option) {
            $orderOptions[$key] = $this->linkedOption($product, $option['key']) !== null;
        }

        // Backups and private IPv4: one control each. The mode says whether
        // the customer is offered a choice or the product default applies.
        $backupsMode = $this->orderFeatureMode($product, $cfg, 'linode_backups');
        $privateIpMode = $this->orderFeatureMode($product, $cfg, 'linode_private_ip');

        $orderBackupsPrice = 0.0;
        $backupsOption = $this->linkedOption($product, 'linode_backups');
        if ($backupsOption !== null) {
            $sub = $backupsOption->subs->first(fn ($choice) => str_starts_with((string) $choice->option_name, '1|'));
            $orderBackupsPrice = (float) ($sub?->priceFor('monthly') ?? 0.0);
        }

        // The regions already offered at checkout, and what the plan can use.
        // Only visible choices: a region disabled earlier is stored hidden and
        // must not come back checked - a save would then re-enable it.
        $orderRegions = [];
        $linkedRegion = $this->linkedOption($product, 'linode_region');
        if ($linkedRegion !== null) {
            foreach ($linkedRegion->subs->where('hidden', false) as $choice) {
                $orderRegions[] = explode('|', (string) $choice->option_name, 2)[0];
            }
        }
        $regionAvailability = $server !== null ? $this->regionAvailability($server, $this->planTypeFor($product, $server)) : [];

        // Transfer overage: the module bills the exact per-GB rate itself
        // (PNLCS's per-MB overage column cannot hold it); the core flag is
        // read only to warn about double billing.
        $overageEnabled = $this->optionBool($cfg, 'linode_overage_enabled', false);
        $egressCostGb = isset($cfg['linode_egress_cost_gb']) ? (float) $cfg['linode_egress_cost_gb'] : 0.005;
        $egressMarkupGb = isset($cfg['linode_egress_markup_gb']) ? (float) $cfg['linode_egress_markup_gb'] : 0.0;
        $coreOverageEnabled = (bool) $product->overage_enabled;
        $coreOverageRateGb = round((float) $product->overage_bw_rate * 1024, 4);

        // The operating systems already allowed, kept to what is deployable
        // as soon as the catalog can say (deprecated ones disappear).
        $orderImages = array_values(array_filter((array) ($cfg['linode_images'] ?? []), 'is_string'));
        if ($images !== []) {
            $orderImages = array_values(array_intersect($orderImages, array_keys($images)));
        }

        return view()->file(__DIR__.'/resources/views/product-panel.blade.php', [
            'product' => $product,
            'cfg' => $cfg,
            'regions' => $regions,
            'images' => $images,
            'catalogError' => $catalogError,
            'orderFields' => $orderFields,
            'orderOptions' => $orderOptions,
            'orderBackupsPrice' => $orderBackupsPrice,
            'backupsMode' => $backupsMode,
            'privateIpMode' => $privateIpMode,
            'orderRegions' => $orderRegions,
            'orderImages' => $orderImages,
            'regionAvailability' => $regionAvailability,
            'overageEnabled' => $overageEnabled,
            'egressCostGb' => $egressCostGb,
            'egressMarkupGb' => $egressMarkupGb,
            'coreOverageEnabled' => $coreOverageEnabled,
            'coreOverageRateGb' => $coreOverageRateGb,
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    public function validateProductPanel(array $input, ?Product $product = null): array
    {
        if (! isset($input['linode_section'])) {
            return [];
        }

        $errors = [];

        $inbound = trim((string) ($input['linode_inbound_gbps'] ?? ''));
        if ($inbound !== '' && (
            ! is_numeric($inbound)
            || (float) $inbound < 0.001
            || (float) $inbound > 999999999
            || preg_match('/^\d+(?:\.\d{1,3})?$/', $inbound) !== 1
        )) {
            $errors['linode_inbound_gbps'] = 'Enter a positive inbound speed in Gbps or leave it blank.';
        }

        $region = trim((string) ($input['linode_region'] ?? ''));
        if ($region !== '' && ! preg_match('/^[a-z0-9][a-z0-9-]{1,31}$/', $region)) {
            $errors['linode_region'] = 'The region id looks invalid (example: us-east).';
        }

        $type = trim((string) ($input['linode_type'] ?? ''));
        if ($type !== '' && ! preg_match('/^[a-z0-9][a-z0-9.-]{1,63}$/', $type)) {
            $errors['linode_type'] = 'The instance type id looks invalid (example: g6-standard-2).';
        }

        $image = trim((string) ($input['linode_image'] ?? ''));
        if ($image !== '' && ! $this->looksLikeImageId($image)) {
            $errors['linode_image'] = 'The image id looks invalid (example: linode/ubuntu24.04 — note the dot).';
        }

        foreach (preg_split('/[\r\n]+/', (string) ($input['linode_ssh_keys'] ?? '')) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && ! preg_match('/^(ssh|ecdsa|sk)-/', $line)) {
                $errors['linode_ssh_keys'] = 'Every SSH key line must start with ssh-, ecdsa- or sk-.';
                break;
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function saveProductPanel(Product $product, array $input): void
    {
        if (! isset($input['linode_section'])) {
            return;
        }

        $config = $this->productConfigValues($product);

        if (array_key_exists('linode_inbound_gbps', $input)) {
            unset($config['linode_inbound_mbps']);
            unset($config['linode_inbound_gbps']);
            $inbound = trim((string) $input['linode_inbound_gbps']);
            if ($inbound !== '' && is_numeric($inbound) && (float) $inbound > 0) {
                $config['linode_inbound_gbps'] = (float) $inbound;
            }
        }

        foreach (['linode_region', 'linode_type', 'linode_image', 'linode_firewall_id', 'linode_swap_size'] as $key) {
            $value = trim((string) ($input[$key] ?? ''));
            if ($value !== '') {
                $config[$key] = $value;
            } else {
                unset($config[$key]);
            }
        }

        // Backups and private IPv4: "on" is the product default; "chooses"
        // clears it and offers the checkout option instead (saveOrderOptions).
        foreach (['linode_backups' => 'linode_backups_mode', 'linode_private_ip' => 'linode_private_ip_mode'] as $key => $inputKey) {
            if ((string) ($input[$inputKey] ?? 'off') === 'on') {
                $config[$key] = 1;
            } else {
                unset($config[$key]);
            }
        }

        $sshKeys = trim((string) ($input['linode_ssh_keys'] ?? ''));
        if ($sshKeys !== '') {
            $config['linode_ssh_keys'] = $sshKeys;
        } else {
            unset($config['linode_ssh_keys']);
        }

        $userData = trim((string) ($input['linode_user_data'] ?? ''));
        if ($userData !== '') {
            $config['linode_user_data'] = $userData;
        } else {
            unset($config['linode_user_data']);
        }

        $server = Server::query()->where('type', 'linode')->where('active', true)->where('disabled', false)->first();
        $deployable = $server !== null ? array_keys($this->catalog($server, 10)['images'] ?? []) : [];

        // The operating systems the admin allows at checkout and on
        // reinstall. An empty list means every deployable image; deprecated
        // (and Kubernetes/LKE) ids are dropped whenever the catalog is known.
        $chosenImages = array_values(array_filter(array_map('strval', (array) ($input['order_images'] ?? []))));
        if ($chosenImages === []) {
            $chosenImages = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) ($input['order_images_text'] ?? '')) ?: [])));
        }
        if ($deployable !== []) {
            $chosenImages = array_values(array_intersect($chosenImages, $deployable));
        }
        $chosenImages = array_values(array_filter($chosenImages, fn ($id) => $this->looksLikeImageId($id)));

        if ($chosenImages !== []) {
            $config['linode_images'] = $chosenImages;
        } elseif ($deployable !== []) {
            unset($config['linode_images']);
        }
        // With the catalog unreadable and nothing typed, the saved list is
        // kept rather than silently wiped.

        // Transfer overage: PNLCS's own overage column holds a per-MB rate in
        // decimal(10,4), which cannot express a rate like $0.005/GB, so the
        // module bills its exact rate as PNLCS charges (billTransferOverage).
        $egressCostGb = max(0.0, min(100000.0, (float) ($input['linode_egress_cost_gb'] ?? 0)));
        $egressMarkupGb = max(0.0, min(100000.0, (float) ($input['linode_egress_markup_gb'] ?? 0)));
        $config['linode_egress_cost_gb'] = round($egressCostGb, 4);
        $config['linode_egress_markup_gb'] = round($egressMarkupGb, 4);
        $config['linode_overage_enabled'] = filter_var($input['linode_overage_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;

        $product->config_options = $config;

        // The store URL segment: PNLCS derives the slug from the name and has
        // no admin field for it, so it is edited here. Uniqueness is enforced
        // in code because the slug is the order page's route key - a
        // duplicate would resolve to the wrong product.
        $wantedSlug = trim((string) ($input['product_slug'] ?? ''));
        if ($wantedSlug !== '') {
            $base = \Illuminate\Support\Str::slug($wantedSlug);
            if ($base !== '') {
                $slug = $base;
                $suffix = 2;
                while (Product::query()->where('slug', $slug)->where('id', '!=', $product->id)->exists()) {
                    $slug = $base.'-'.$suffix++;
                }
                $product->slug = $slug;
            }
        }

        // PNLCS's built-in overage has no admin screen of its own; this card
        // is the only place to switch it off. It bills the same transfer the
        // module charges for, so leaving it on charges the customer twice.
        if (filter_var($input['disable_core_overage'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $product->overage_enabled = false;
            $product->overage_bw_rate = 0;
            $product->overage_disk_rate = 0;
        }

        $product->save();

        $this->saveOrderFields($product, $input);
        $this->saveOrderOptions($product, $input, $server);
    }

    /**
     * The checkout questions ticked on the product page, as ordinary PNLCS
     * product custom fields. They are named for the customer ("Root
     * password"), and an older provider-prefixed field is renamed to that name
     * when it is found. Unticking removes the question and its answers.
     *
     * @param  array<string, mixed>  $input
     */
    private function saveOrderFields(Product $product, array $input): void
    {
        foreach (self::ORDER_FIELDS as $key => $field) {
            $wanted = filter_var($input['order_field_'.$key] ?? false, FILTER_VALIDATE_BOOLEAN);

            $existing = CustomField::productFields((int) $product->id)
                ->whereIn('field_name', [$field['name'], $field['legacy']])
                ->orderBy('id')
                ->get();

            if ($wanted) {
                if ($existing->isEmpty()) {
                    CustomField::create([
                        'type' => 'product',
                        'rel_id' => $product->id,
                        'field_name' => $field['name'],
                        'field_type' => $field['type'],
                        'description' => $field['hint'],
                        'admin_only' => false,
                        'required' => false,
                        'sort_order' => 100,
                    ]);
                } elseif (! $existing->contains('field_name', $field['name'])) {
                    // The provider-prefixed name created by an earlier version
                    // is the same question; give it the customer-facing name.
                    $existing->first()->update(['field_name' => $field['name']]);
                }

                continue;
            }

            foreach ($existing as $old) {
                CustomFieldValue::where('field_id', $old->id)->delete();
                $old->delete();
            }
        }
    }

    /**
     * The priced choices ticked on the product page, as ordinary PNLCS
     * configurable options. They are created or updated, never deleted: an
     * option already sold to a service must keep working, so removing one is
     * the operator's call under the product's configurable options.
     *
     * @param  array<string, mixed>  $input
     */
    private function saveOrderOptions(Product $product, array $input, ?Server $server = null): void
    {
        $wanted = array_filter(
            self::ORDER_OPTIONS,
            fn (array $option, string $key) => filter_var($input['order_option_'.$key] ?? false, FILTER_VALIDATE_BOOLEAN),
            ARRAY_FILTER_USE_BOTH
        );

        $regionChoices = [];
        if (isset($wanted['region'])) {
            $catalogRegions = $server !== null ? ($this->catalog($server, 10)['regions'] ?? []) : [];

            $chosen = array_values(array_filter(array_map('strval', (array) ($input['order_regions'] ?? []))));
            if ($chosen === []) {
                $chosen = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) ($input['order_regions_text'] ?? '')) ?: [])));
            }

            if ($catalogRegions !== []) {
                $chosen = array_values(array_intersect($chosen, array_keys($catalogRegions)));
                if ($chosen === []) {
                    // Nothing picked: every region the plan can actually use.
                    $availability = $server !== null ? $this->regionAvailability($server, $this->planTypeFor($product, $server)) : [];
                    $chosen = $availability !== [] ? array_keys(array_filter($availability)) : array_keys($catalogRegions);
                }
                foreach ($chosen as $id) {
                    $regionChoices[(string) $id] = ['label' => (string) ($catalogRegions[$id] ?? $id), 'monthly' => 0.0];
                }
            } else {
                foreach ($chosen as $id) {
                    if (preg_match('/^[a-z0-9][a-z0-9-]{1,31}$/', $id) === 1) {
                        $regionChoices[$id] = ['label' => $id, 'monthly' => 0.0];
                    }
                }
            }
        }

        $imageChoices = [];
        if (isset($wanted['image'])) {
            $images = $server !== null ? ($this->catalog($server, 10)['images'] ?? []) : [];
            // The account's own images are never a customer choice.
            $images = array_filter($images, fn ($id) => str_starts_with((string) $id, 'linode/'), ARRAY_FILTER_USE_KEY);
            $allowed = array_values(array_filter((array) ($this->productConfigValues($product)['linode_images'] ?? []), 'is_string'));
            if ($allowed !== []) {
                $images = array_intersect_key($images, array_flip($allowed));
            }
            foreach ($images as $id => $label) {
                $imageChoices[(string) $id] = ['label' => $label, 'monthly' => 0.0];
            }
        }

        $backupsPrice = max(0.0, min(100000.0, (float) ($input['order_backups_price'] ?? 0)));

        foreach ($wanted as $key => $option) {
            $choices = match ($key) {
                'region' => $regionChoices,
                'image' => $imageChoices,
                default => [],
            };

            if ($choices !== []) {
                $this->ensureOrderOption($product, $option['key'], $option['title'], $choices);
            }
        }

        // One control each: when the customer chooses, the option is visible;
        // "on" or "off" hides it and the product default decides.
        $this->saveFeatureOption($product, 'linode_backups', 'Backups', (string) ($input['linode_backups_mode'] ?? 'off'), [
            '0' => ['label' => 'No backups', 'monthly' => 0.0],
            '1' => ['label' => 'Enable backups', 'monthly' => $backupsPrice],
        ]);
        $this->saveFeatureOption($product, 'linode_private_ip', 'Private IPv4', (string) ($input['linode_private_ip_mode'] ?? 'off'), [
            '0' => ['label' => 'No private IP', 'monthly' => 0.0],
            '1' => ['label' => 'Private IPv4', 'monthly' => 0.0],
        ]);
    }

    /**
     * How a feature is sold right now: the customer's choice while the option
     * is offered, the product default when it is on, off otherwise.
     *
     * @param  array<string, mixed>  $cfg
     */
    private function orderFeatureMode(Product $product, array $cfg, string $key): string
    {
        $option = $this->linkedOption($product, $key);
        if ($option !== null && ! $option->hidden) {
            return 'choice';
        }

        return ! empty($cfg[$key]) ? 'on' : 'off';
    }

    /**
     * Apply one feature mode: "chooses" creates the option and shows it,
     * anything else hides it (the product default decides).
     *
     * @param  array<string, array{label: string, monthly: float}>  $choices
     */
    private function saveFeatureOption(Product $product, string $key, string $title, string $mode, array $choices): void
    {
        if ($mode === 'choice') {
            $this->ensureOrderOption($product, $key, $title, $choices);
            $this->linkedOption($product, $key)?->update(['hidden' => false]);

            return;
        }

        // Off or On: the customer is not asked.
        $this->linkedOption($product, $key)?->update(['hidden' => true]);
    }

    /**
     * The checkout option with this key already linked to the product, if any.
     */
    private function linkedOption(Product $product, string $key): ?ConfigOption
    {
        return ConfigOption::query()
            ->whereHas('group.productLinks', fn ($query) => $query->where('product_id', $product->id))
            ->where('option_name', 'like', $key.'|%')
            ->with('subs.pricing')
            ->first();
    }

    /**
     * Create or update one checkout option as an ordinary PNLCS configurable
     * option (what the cart and the service already understand).
     *
     * @param  array<string, array{label: string, monthly: float}>  $choices value => choice
     */
    private function ensureOrderOption(Product $product, string $key, string $title, array $choices): void
    {
        $option = $this->linkedOption($product, $key);

        if ($option === null) {
            // One group per product, however many options are ticked.
            $group = ConfigOptionGroup::query()
                ->whereHas('productLinks', fn ($query) => $query->where('product_id', $product->id))
                ->where('name', 'like', 'Linode order options%')
                ->first();

            if ($group === null) {
                $group = ConfigOptionGroup::create([
                    'name' => mb_substr('Linode order options · '.$product->name, 0, 190),
                    'description' => 'Created by the Linode module: the choices a customer makes when ordering this product.',
                ]);
                ConfigOptionLink::create(['group_id' => $group->id, 'product_id' => $product->id]);
            }

            $option = ConfigOption::create([
                'group_id' => $group->id,
                'option_name' => $key.'|'.$title,
                'option_type' => 'dropdown',
                'sort_order' => ((int) $group->options()->max('sort_order')) + 1,
            ]);
        } else {
            $option->update(['option_name' => $key.'|'.$title]);
        }

        $currencyId = (Currency::getDefault() ?? Currency::query()->orderBy('id')->first())?->id;
        $existing = $option->subs()->get()->keyBy(
            fn (ConfigOptionSub $sub) => explode('|', (string) $sub->option_name, 2)[0]
        );

        $sort = 0;
        foreach ($choices as $value => $choice) {
            $value = (string) $value;

            $sub = $existing->get($value);
            if ($sub === null) {
                $sub = ConfigOptionSub::create([
                    'config_id' => $option->id,
                    'option_name' => $value.'|'.$choice['label'],
                    'sort_order' => $sort,
                ]);
            } else {
                $sub->update(['option_name' => $value.'|'.$choice['label'], 'sort_order' => $sort, 'hidden' => false]);
            }
            $sort++;

            if ($currencyId === null) {
                continue;
            }

            Pricing::updateOrCreate(
                ['type' => ConfigOptionSub::PRICING_TYPE, 'rel_id' => $sub->id, 'currency_id' => $currencyId],
                array_map(fn (int $months) => round($choice['monthly'] * $months, 2), self::PRICE_MONTHS),
            );
        }

        // A choice the admin removed from the list is hidden, not deleted:
        // the cart stops offering it (groupsFor filters hidden sub-options)
        // while services that already bought it keep their record.
        foreach ($existing as $value => $sub) {
            if (! array_key_exists((string) $value, $choices) && ! $sub->hidden) {
                $sub->update(['hidden' => true]);
            }
        }
    }

    // ─────────────────────────── helpers ───────────────────────────

    /**
     * A rendered panel, as HTML.
     *
     * PNLCS hands the panel to the service page as view data and prints it
     * with {{ }}. A View does not survive that: View::gatherData() renders
     * every View it finds among the data into a plain string, which the page
     * then escapes — the customer read the markup. An HtmlString is not
     * Renderable, so it reaches the page as it is.
     */
    private function panel(string $view, Service $service, array $extra = []): ?Htmlable
    {
        $data = $this->getModuleData($service);
        if (empty($data['linode_id'])) {
            return null;
        }

        $data['linode_rescue_mode'] = $this->rescueMode($service, $data);

        return new HtmlString(view()->file(__DIR__.'/resources/views/'.$view, array_merge([
            'service' => $service,
            'data' => $data,
            'actions' => $this->clientActionSpecs($service),
            'confirmWord' => $this->confirmationWord($service),
            'brand' => $this->brandName($service->server),
        ], $extra))->render());
    }

    /**
     * The live Linode catalog (regions, types, images), cached briefly: the
     * product form and the service card both render often, and a live call on
     * every render would make a page wait on Linode.
     *
     * @return array{regions: array<string, string>, types: array<string, string>, images: array<string, string>}
     */
    private function catalog(Server $server, int $timeout = 10): array
    {
        return Cache::remember('linode_catalog_'.$server->id, now()->addMinutes(5), function () use ($server, $timeout) {
            $catalog = new LinodeCatalog($this->client($server, $timeout));

            return [
                'regions' => $catalog->regionOptions(),
                'types' => $catalog->typeOptions(),
                // Only what a customer may deploy: no deprecated or
                // Kubernetes/LKE images.
                'images' => $catalog->deployableImageOptions(),
                // Every label, for naming the image a service already runs.
                'all_images' => collect($catalog->images())->mapWithKeys(fn ($image) => [$image['id'] => $image['label']])->all(),
            ];
        });
    }

    /**
     * Which regions can host a plan, from Linode's own availability data:
     * region id => bool. Cached like the catalog; a failure returns [] so the
     * caller offers every region instead of hiding them all.
     *
     * @return array<string, bool>
     */
    private function regionAvailability(Server $server, string $type): array
    {
        $type = trim($type);
        if ($type === '') {
            return [];
        }

        return Cache::remember('linode_region_availability_'.$server->id.'_'.$type, now()->addMinutes(5), function () use ($server, $type) {
            $listing = $this->client($server, 10)->all('regions/availability');
            if (! $listing['ok']) {
                return [];
            }

            $available = [];
            foreach ($listing['data'] as $row) {
                $region = (string) ($row['region'] ?? '');
                if ($region === '' || (string) ($row['plan'] ?? '') !== $type) {
                    continue;
                }
                $available[$region] = ($available[$region] ?? false) || (bool) ($row['available'] ?? false);
            }

            return $available;
        });
    }

    /** The Linode plan type a product sells: the Package field, else the server default. */
    private function planTypeFor(Product $product, ?Server $server = null): string
    {
        $type = trim((string) ($this->productConfigValues($product)['package_name'] ?? ''));
        if ($type !== '') {
            return $type;
        }

        return $server !== null ? (string) $server->setting('default_type', 'g6-nanode-1') : '';
    }

    /**
     * The name customers see: the server's brand setting, then the shop's
     * company name, then a neutral fallback. Staff pages keep "Linode".
     */
    private function brandName(?Server $server = null): string
    {
        $configured = trim((string) ($server?->setting('brand_name', '') ?? ''));
        if ($configured !== '') {
            return $configured;
        }

        $company = function_exists('company_name') ? trim(company_name()) : '';

        return $company !== '' ? $company : 'Cloud VPS';
    }

    /** The brand as a hostname-safe slug: "GVPS Cloud" -> "gvps-cloud". */
    private function brandSlug(?Server $server = null): string
    {
        $slug = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $this->brandName($server)) ?? '');

        return trim($slug, '-') ?: 'vps';
    }

    /** A provider label without the provider's name ("Linode 4 GB" -> "4 GB"). */
    private function withoutProviderName(string $label): string
    {
        return trim(preg_replace('/^Linode\s+/i', '', $label) ?? $label);
    }

    /**
     * The tag an instance carries: the configured prefix (or the brand slug)
     * and the service id, cleaned to what a Linode tag allows.
     */
    private function instanceTag(Service $service, Server $server): string
    {
        $prefix = trim((string) $server->setting('tag_prefix', ''));
        if ($prefix === '') {
            $prefix = $this->brandSlug($server).'-';
        }

        $prefix = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $prefix), '-_.');
        $suffix = '-'.$service->id;
        $prefix = mb_substr($prefix, 0, max(0, 100 - mb_strlen($suffix)));
        $tag = $prefix.$suffix;

        return mb_strlen($tag) < 3 ? 'srv'.$tag : $tag;
    }

    /**
     * Recover an instance after a create request had an ambiguous outcome.
     * Absence from the listing is not proof that Linode did not accept the
     * request, so keep the service pending and never submit a second POST.
     *
     * @return array<string, mixed>
     */
    private function recoverPendingCreate(Service $service, Server $server, LinodeClient $api): array
    {
        $tag = $this->instanceTag($service, $server);
        $tagFilter = json_encode(['tags' => ['+contains' => $tag]]);
        $listing = $api->all('linode/instances', [], 500, 25, ['X-Filter' => $tagFilter ?: '{}']);
        if (! $listing['ok']) {
            return $this->fail('Instance creation is awaiting reconciliation; the provider instance list could not be read. The request will be checked again.', 'CREATE_RECONCILIATION_PENDING', true);
        }

        $matches = array_values(array_filter(
            $listing['data'],
            fn ($instance) => in_array($tag, (array) ($instance['tags'] ?? []), true)
        ));

        if ($matches === []) {
            return $this->fail('Instance creation is awaiting reconciliation. No second create request was sent; the tagged instance will be checked again.', 'CREATE_RECONCILIATION_PENDING', true);
        }

        if (count($matches) > 1) {
            Log::critical('Multiple Linode instances match a pending service create', ['service_id' => $service->id, 'tag' => $tag, 'instance_ids' => array_column($matches, 'id')]);

            return $this->fail('More than one provider instance matches this service. Staff review is required before provisioning can continue.', 'DUPLICATE_INSTANCE_MATCH', false);
        }

        $instance = $matches[0];
        $id = (int) ($instance['id'] ?? 0);
        if ($id <= 0) {
            return $this->fail('The matching provider instance has no usable id. Staff review is required.', 'NO_INSTANCE_ID', false);
        }

        $specs = (array) ($instance['specs'] ?? []);
        $ipv4 = $this->primaryIpv4($instance);
        $label = (string) ($instance['label'] ?? $service->domain);
        $hostname = trim((string) ($this->orderAnswers($service)['hostname'] ?? $service->domain));
        $this->setModuleData($service, [
            'linode_id' => $id,
            'linode_label' => $label,
            'linode_ipv4' => $ipv4,
            'vultr_main_ip' => $ipv4 !== '' ? $ipv4 : null,
            'linode_private_ipv4' => $this->privateIpv4($instance),
            'linode_ipv6' => (string) ($instance['ipv6'] ?? ''),
            'linode_region' => (string) ($instance['region'] ?? ''),
            'linode_type' => (string) ($instance['type'] ?? ''),
            'linode_image' => (string) ($instance['image'] ?? ''),
            'linode_status' => (string) ($instance['status'] ?? 'provisioning'),
            'linode_specs' => $specs,
            'linode_created_at' => (string) ($instance['created'] ?? now()->toIso8601String()),
            'linode_create_pending' => false,
        ]);

        $service->status = 'active';
        $service->username = 'root';
        if ($hostname === '' && $label !== '') {
            $service->domain = $label;
        }
        if (! empty($specs['disk'])) {
            $service->disk_limit = (int) $specs['disk'];
        }
        $service->save();
        $this->forgetOrderValue($service, 'root_password');

        $out = $this->ok($service, 'Instance creation was reconciled.', [
            'linode_id' => $id,
            'ipv4' => $ipv4,
            'region' => (string) ($instance['region'] ?? ''),
            'type' => (string) ($instance['type'] ?? ''),
            'instance' => $instance,
        ]);
        $this->sendReadyEmail($service, $out);

        return $out;
    }

    /**
     * Keep the customer card's catalog labels alive between the hourly runs
     * (the admin form's own catalog cache is only five minutes).
     */
    private function warmCardCatalog(Server $server): void
    {
        Cache::put('linode_card_catalog_'.$server->id, $this->catalog($server, 5), now()->addHours(2));
    }

    private function client(Server $server, int $timeout = 60): LinodeClient
    {
        return new LinodeClient((string) ($server->access_hash ?? ''), LinodeClient::BASE_URL, $timeout);
    }

    private function instanceId(Service $service): ?int
    {
        $id = $this->getModuleData($service)['linode_id'] ?? null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    private function instanceStatus(LinodeClient $api, int $id): ?string
    {
        $result = $api->get("linode/instances/{$id}");

        return $result['ok'] ? (string) ($result['data']['status'] ?? '') : null;
    }

    /**
     * Power control shared by the staff buttons, the customer buttons and
     * PNLCS's own suspend/unsuspend.
     */
    private function power(Service $service, string $action, string $successMessage): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $server = $this->getServer($service);
        if (! $server) {
            return $this->fail('This service has no instance.', 'NO_INSTANCE', false);
        }

        $api = $this->client($server);
        $status = $this->instanceStatus($api, $id);

        if ($status === 'shutting_down') {
            return $this->fail('Shutdown is still in progress. Refresh the status before trying again.', 'INSTANCE_BUSY', true);
        }
        if ($action === 'boot' && $status !== null && ! in_array($status, self::OFFLINE_STATUSES, true)) {
            return $this->ok($service, 'The instance is already running.');
        }
        if (in_array($action, ['shutdown', 'reboot'], true) && $status !== null && ! in_array($status, ['running', 'booting', 'rebooting', 'busy'], true)) {
            return $this->ok($service, 'The instance is not running.');
        }

        $result = $api->post("linode/instances/{$id}/{$action}");
        $this->logModule($service, $action, [], $result);
        if (! $result['ok']) {
            return $this->fail(ucfirst($action).' failed: '.$result['error'], $this->errorCodeFor($result), $this->isRetryableStatus($result['status']), $result['retry_after'] ?? null);
        }

        // The action is what the customer just did: the next visit to the
        // activity page must not show the hour-old list.
        $this->forgetActivity($id);

        $this->setModuleData($service, ['linode_status' => $action === 'boot' ? 'booting' : ($action === 'reboot' ? 'rebooting' : 'shutting_down'), 'linode_rescue_mode' => false]);

        return $this->ok($service, $successMessage);
    }

    /**
     * The buttons an instance with the given recorded status is offered.
     *
     * @return array<string, string> method => label
     */
    private function buttonsForStatus(string $status): array
    {
        if ($status === '' || in_array($status, self::BUSY_STATUSES, true)) {
            return [];
        }

        $buttons = [];

        if (in_array($status, self::OFFLINE_STATUSES, true)) {
            $buttons['serverBoot'] = 'Boot instance';
        } else {
            $buttons['serverShutdown'] = 'Shut down';
            $buttons['serverReboot'] = 'Reboot';
        }

        $buttons['serverSnapshot'] = 'Take snapshot';

        return $buttons;
    }

    /**
     * What the customer's card offers for this instance right now, keyed by
     * module function. One source for the rendered forms and for
     * clientFunctions(), so the page cannot show a form the route refuses
     * (or hide one it would run).
     *
     * @return array<string, array{label: string, style?: string, confirm?: string, typed?: bool, form?: bool}>
     */
    private function clientActionSpecs(Service $service): array
    {
        // Only a provisioned service has an instance for these actions; an
        // unprovisioned one must not let getServer() bind it to a server.
        if ($this->instanceId($service) === null) {
            return [];
        }

        $data = $this->getModuleData($service);
        $status = (string) ($data['linode_status'] ?? '');
        $busy = $status === '' || in_array($status, self::BUSY_STATUSES, true);
        $offline = in_array($status, self::OFFLINE_STATUSES, true);
        $rescue = $this->rescueMode($service, $data);

        // Backups are a paid option: snapshots and restores are only offered
        // when the recorded instance answer says backups are enabled. An
        // older record without the key keeps the previous behaviour (the API
        // check in serverSnapshot still refuses a disabled instance).
        $backupsKnown = array_key_exists('linode_backups_enabled', $data);
        $backupsOn = ! $backupsKnown || (bool) $data['linode_backups_enabled'];

        $specs = [];

        // A stale "provisioning" used to leave the card with no buttons at
        // all; refreshing is the way out of that state.
        $specs['serverRefresh'] = ['label' => 'Refresh status'];

        if (! $busy) {
            if ($offline) {
                $specs['serverBoot'] = ['label' => $rescue ? 'Boot to normal system' : 'Boot instance', 'confirm' => $rescue ? 'Boot this server back into its installed system? Rescue mode will end.' : 'Boot this instance now?'];
            } else {
                $specs['serverReboot'] = $rescue
                    ? ['label' => 'Reboot to normal system', 'confirm' => 'Reboot this server back into its installed system? Rescue mode will end.']
                    : ['label' => 'Reboot', 'confirm' => 'Reboot this instance now?'];
                $specs['serverShutdown'] = ['label' => 'Shut down', 'style' => 'danger', 'confirm' => 'Shut this instance down? You can boot it again from this page.'];
            }

            if (! $rescue) {
                $specs['serverRescue'] = ['label' => 'Boot into rescue mode', 'style' => 'danger', 'confirm' => 'Boot this server into rescue mode? It restarts into a recovery environment; reboot normally to return to your installed system.'];
            }

            if ($backupsOn) {
                $specs['serverSnapshot'] = ['label' => 'Take snapshot', 'confirm' => 'Take a backup snapshot now? It replaces the previous snapshot.'];
                $specs['serverRestore'] = ['label' => 'Restore latest snapshot', 'style' => 'danger', 'typed' => true];
            }

            $specs['serverRebuild'] = ['label' => 'Reinstall', 'style' => 'danger', 'typed' => true];
        }

        $specs['serverRename'] = ['label' => 'Change hostname', 'form' => true];
        $specs['serverRdns'] = ['label' => 'Reverse DNS', 'form' => true];

        // Always offered: a running instance is shut down and started again
        // around the reset, so the customer is not forced to power it off
        // and hunt for the form again.
        $specs['serverPassword'] = ['label' => 'Reset root password', 'form' => true];

        // The console pin is a trust decision; clearing it is destructive in
        // the sense that the next connection is asked to confirm again.
        $specs['serverResetSshHostKey'] = ['label' => 'Reset saved SSH host key', 'style' => 'danger', 'typed' => true];

        return $specs;
    }

    /**
     * Whether the instance is running in rescue mode. Linode's instance API
     * never reports rescue state, so the module stores it whenever a rescue
     * starts or a normal power action clears it. A rescue boot started before
     * that flag existed has no key yet; the module log still shows whether
     * rescue was the last action that changed the instance's boot state, and
     * the flag is recorded from it the first time the service is read.
     *
     * @param  array<string, mixed>  $data
     */
    private function rescueMode(Service $service, array $data): bool
    {
        if (array_key_exists('linode_rescue_mode', $data)) {
            return ! empty($data['linode_rescue_mode']);
        }

        $rescue = $this->rescueIsLastStateAction($service);
        $this->setModuleData($service, ['linode_rescue_mode' => $rescue]);

        return $rescue;
    }

    private function rescueIsLastStateAction(Service $service): bool
    {
        try {
            $action = ModuleLog::where('module', $this->getModuleName())
                ->where('service_id', $service->id)
                ->whereIn('action', self::RESCUE_STATE_ACTIONS)
                ->orderByDesc('id')
                ->cursor()
                ->first(fn ($entry) => (json_decode((string) $entry->response, true)['ok'] ?? false) === true)
                ?->action;
        } catch (\Throwable $e) {
            return false;
        }

        return $action === 'serverRescue';
    }

    /**
     * What Linode says about the instance, written onto the service: status,
     * label, addresses, specs, region, type, image, created. The usage poll
     * and the customer's refresh both come through here so the fields cannot
     * drift.
     */
    private function syncInstance(Service $service, array $instance): void
    {
        $specs = (array) ($instance['specs'] ?? []);
        $ipv4 = $this->primaryIpv4($instance);

        $data = [
            'linode_status' => (string) ($instance['status'] ?? ''),
            'linode_label' => (string) ($instance['label'] ?? ''),
            'linode_ipv4' => $ipv4,
            // primaryIp() on the staff and client lists reads this core key.
            'vultr_main_ip' => $ipv4 !== '' ? $ipv4 : null,
            // Always written: an address Linode removed must not linger.
            'linode_private_ipv4' => $this->privateIpv4($instance),
            'linode_ipv6' => (string) ($instance['ipv6'] ?? ''),
            'linode_specs' => $specs,
        ];

        if (in_array(strtolower((string) ($instance['status'] ?? '')), self::OFFLINE_STATUSES, true)) {
            $data['linode_rescue_mode'] = false;
        }

        foreach (['region' => 'linode_region', 'type' => 'linode_type', 'image' => 'linode_image', 'created' => 'linode_created_at'] as $key => $field) {
            $value = (string) ($instance[$key] ?? '');
            if ($value !== '') {
                $data[$field] = $value;
            }
        }

        // Present on every instance response; only overwritten when the API
        // actually reports it, so a partial response never hides backups.
        if (is_array($instance['backups'] ?? null) && array_key_exists('enabled', $instance['backups'])) {
            $data['linode_backups_enabled'] = (bool) $instance['backups']['enabled'];
        }

        $this->setModuleData($service, $data);

        $attributes = [];
        if (! empty($specs['disk'])) {
            $attributes['disk_limit'] = (int) $specs['disk'];
        }

        // A service that never had a hostname takes the instance's name.
        $label = (string) ($instance['label'] ?? '');
        if (trim((string) $service->domain) === '' && $label !== '') {
            $attributes['domain'] = $label;
        }

        if ($attributes !== []) {
            $service->update($attributes);
        }
    }

    /** The latest bits/s reading of one stats series, or null when absent. */
    private function latestBits(array $stats, string $family, string $direction): ?float
    {
        return $this->lastReading((array) ($stats[$family][$direction] ?? []));
    }

    /**
     * The latest reading of a stats series, or null when it has none.
     *
     * Linode documents the series as [timestamp, reading] pairs; the docs'
     * example wraps each pair in one more list. One extra nesting level is
     * unwrapped so either shape is read. The newest points can be null while
     * a graph is still filling, so the series is read backwards to the last
     * numeric reading - taking the very last point blanked the tile.
     *
     * @param  array<int, mixed>  $series
     */
    private function lastReading(array $series): ?float
    {
        foreach (array_reverse($series) as $point) {
            if (! is_array($point)) {
                continue;
            }

            if (isset($point[0]) && is_array($point[0])) {
                $point = end($point);
            }

            if (is_array($point) && isset($point[1]) && is_numeric($point[1])) {
                return (float) $point[1];
            }
        }

        return null;
    }

    /**
     * The instance's addresses with their reverse DNS, as the API reports
     * them.
     *
     * @return array{ok: bool, ips: array<int, array{address: string, type: string, public: bool, rdns: string}>, error: string}
     */
    private function fetchInstanceIps(LinodeClient $api, int $id): array
    {
        $result = $api->get("linode/instances/{$id}/ips");
        if (! $result['ok']) {
            return ['ok' => false, 'ips' => [], 'error' => $result['error']];
        }

        $data = (array) $result['data'];
        $ips = [];

        $collect = function ($entries) use (&$ips) {
            // slaac and link_local are single entries, the rest are lists.
            if (is_array($entries) && isset($entries['address'])) {
                $entries = [$entries];
            }

            foreach ((array) $entries as $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                $address = trim((string) ($entry['address'] ?? ''));
                if ($address === '') {
                    continue;
                }

                $ips[$address] = [
                    'address' => $address,
                    'type' => (string) ($entry['type'] ?? ''),
                    'public' => (bool) ($entry['public'] ?? true),
                    'rdns' => trim((string) ($entry['rdns'] ?? '')),
                    // What the customer needs to configure the interface.
                    'gateway' => trim((string) ($entry['gateway'] ?? '')),
                    'prefix' => isset($entry['prefix']) && is_numeric($entry['prefix']) ? (int) $entry['prefix'] : null,
                    'subnet_mask' => trim((string) ($entry['subnet_mask'] ?? '')),
                ];
            }
        };

        $collect($data['ipv4']['public'] ?? []);
        $collect($data['ipv4']['private'] ?? []);
        $collect($data['ipv6']['slaac'] ?? null);
        $collect($data['ipv6']['link_local'] ?? null);
        $collect($data['ipv6']['ranges'] ?? []);

        return ['ok' => true, 'ips' => array_values($ips), 'error' => ''];
    }

    /** @param  array<int, array>  $ips */
    private function storeInstanceIps(Service $service, array $ips): void
    {
        $this->setModuleData($service, ['linode_ips' => array_values($ips)]);
    }

    /**
     * The instance's last events, as neutral rows. The account events endpoint
     * takes its filter in a header, so the first page is read and filtered
     * here; two minutes of cache keeps a page view from being an API call.
     *
     * @return list<array{action: string, status: string, created: string}>
     */
    private function recentActivity(Service $service, Server $server, bool $refresh = false): array
    {
        $id = $this->instanceId($service);
        if ($id === null) {
            return [];
        }

        $key = 'linode_events_'.$id;
        if (! $refresh) {
            $rows = Cache::get($key, []);

            return is_array($rows) ? $rows : [];
        }

        // Cache::remember returns the stored entry without running the
        // closure, so a refresh has to drop the key first or it read stale
        // rows for the full two hours.
        Cache::forget($key);

        $rows = Cache::remember($key, now()->addHours(2), function () use ($server, $id) {
            $result = $this->client($server, 10)->get('account/events', ['page_size' => 100]);
            if (! $result['ok']) {
                return [];
            }

            $out = [];
            foreach ((array) ($result['data']['data'] ?? []) as $event) {
                $entity = (array) ($event['entity'] ?? []);
                if ((string) ($entity['type'] ?? '') !== 'linode' || (int) ($entity['id'] ?? 0) !== $id) {
                    continue;
                }

                $out[] = [
                    'action' => $this->neutralWord((string) ($event['action'] ?? '')),
                    'status' => $this->neutralWord((string) ($event['status'] ?? '')),
                    'created' => (string) ($event['created'] ?? ''),
                ];
                if (count($out) >= 8) {
                    break;
                }
            }

            return $out;
        });

        return is_array($rows) ? $rows : [];
    }

    /**
     * Drop what the card reads after an action that changes it. The next
     * page view shows the empty state until the poll or a refresh warms the
     * keys again, which is cheaper than waiting on the API inside boot,
     * snapshot and restore.
     */
    private function forgetActivity(int $id): void
    {
        Cache::forget('linode_events_'.$id);
        Cache::forget('linode_backups_'.$id);
        Cache::forget('linode_stats_'.$id);
    }

    /**
     * The 24-hour CPU, network and disk activity series for the overview
     * graphs. Read from the cache only on page views (like activity and
     * backups); the hourly poll and the customer's refresh warm it.
     *
     * @return array{cpu: list<float>, net_in: list<float>, net_out: list<float>, io: list<float>, points: int}
     */
    private function statsInfo(Service $service, Server $server, bool $refresh = false): array
    {
        $empty = ['cpu' => [], 'net_in' => [], 'net_out' => [], 'io' => [], 'points' => 0];

        $id = $this->instanceId($service);
        if ($id === null) {
            return $empty;
        }

        $key = 'linode_stats_'.$id;
        if (! $refresh) {
            $cached = Cache::get($key, $empty);

            return is_array($cached) ? $cached + $empty : $empty;
        }

        Cache::forget($key);

        $info = Cache::remember($key, now()->addHours(2), function () use ($server, $id) {
            $result = $this->client($server, 10)->get("linode/instances/{$id}/stats");
            if (! $result['ok']) {
                return ['cpu' => [], 'net_in' => [], 'net_out' => [], 'io' => [], 'points' => 0];
            }

            return $this->parseStats((array) $result['data']);
        });

        return is_array($info) ? $info + $empty : $empty;
    }

    /**
     * Turn a stats response body into the thinned series the overview graphs
     * draw. Network values are summed across IPv4/IPv6 and reported in Mbit/s.
     *
     * @param  array<string, mixed>  $body
     * @return array{cpu: list<float>, net_in: list<float>, net_out: list<float>, io: list<float>, points: int}
     */
    private function parseStats(array $body): array
    {
        $empty = ['cpu' => [], 'net_in' => [], 'net_out' => [], 'io' => [], 'points' => 0];
        $series = is_array($body['data'] ?? null) ? $body['data'] : $body;
        if ($series === []) {
            return $empty;
        }

        $extract = function ($raw) {
            $points = [];
            foreach ((array) $raw as $point) {
                if (! is_array($point)) {
                    continue;
                }
                if (isset($point[0]) && is_array($point[0])) {
                    $point = end($point);
                }
                if (is_array($point) && isset($point[1]) && is_numeric($point[1])) {
                    $points[] = max(0.0, (float) $point[1]);
                } else {
                    $points[] = 0.0;
                }
            }

            // The API returns a point every couple of minutes; thin to a
            // readable sparkline (about 60 samples) without losing shape.
            $count = count($points);
            if ($count > 60) {
                $step = (int) ceil($count / 60);
                $out = [];
                for ($i = 0; $i < $count; $i += $step) {
                    $slice = array_slice($points, $i, $step);
                    $out[] = count($slice) > 0 ? max($slice) : 0.0;
                }

                return $out;
            }

            return $points;
        };

        $sum = function (array $a, array $b): array {
            $n = max(count($a), count($b));
            $out = [];
            for ($i = 0; $i < $n; $i++) {
                $out[] = (float) ($a[$i] ?? 0) + (float) ($b[$i] ?? 0);
            }

            return $out;
        };

        $cpu = $extract($series['cpu'] ?? []);
        $in = $sum($extract($series['netv4']['in'] ?? []), $extract($series['netv6']['in'] ?? []));
        $out = $sum($extract($series['netv4']['out'] ?? []), $extract($series['netv6']['out'] ?? []));

        return [
            'cpu' => array_map(fn ($v) => round($v, 1), $cpu),
            // bits/s -> Mbit/s
            'net_in' => array_map(fn ($v) => round($v / 1_000_000, 2), $in),
            'net_out' => array_map(fn ($v) => round($v / 1_000_000, 2), $out),
            // blocks/s
            'io' => array_map(fn ($v) => round($v, 1), $extract($series['io']['io'] ?? [])),
            'points' => count($cpu),
        ];
    }

    /**
     * The backups on file for the instance - automatic and manual - for the
     * snapshots panel. Cached like the activity; an empty structure when
     * backups are off or the call fails.
     *
     * @return array{current_id: int|null, in_progress: bool, items: list<array{id: int, label: string, type: string, created: string, available: bool}>}
     */
    private function backupsInfo(Service $service, Server $server, bool $refresh = false): array
    {
        $empty = ['current_id' => null, 'in_progress' => false, 'items' => []];

        $id = $this->instanceId($service);
        if ($id === null) {
            return $empty;
        }

        $key = 'linode_backups_'.$id;
        if (! $refresh) {
            $cached = Cache::get($key, $empty);

            return is_array($cached) ? $cached + $empty : $empty;
        }

        // Same as the activity cache: a refresh must drop the stored entry,
        // because Cache::remember would otherwise return it untouched.
        Cache::forget($key);

        $info = Cache::remember($key, now()->addHours(2), function () use ($server, $id) {
            $result = $this->client($server, 10)->get("linode/instances/{$id}/backups");
            if (! $result['ok']) {
                return ['current_id' => null, 'in_progress' => false, 'items' => []];
            }

            $data = (array) $result['data'];
            $items = [];

            $add = function ($backup, string $type) use (&$items) {
                if (! is_array($backup) || empty($backup['id'])) {
                    return;
                }

                $items[] = [
                    'id' => (int) $backup['id'],
                    'label' => (string) ($backup['label'] ?? ''),
                    'type' => $type,
                    'created' => (string) ($backup['created'] ?? ''),
                    'available' => (bool) ($backup['available'] ?? false),
                ];
            };

            foreach ((array) ($data['automatic'] ?? []) as $backup) {
                $add($backup, 'auto');
            }
            $add($data['snapshot']['current'] ?? null, 'manual');

            // Newest first; the manual snapshot is what "restore latest" means.
            usort($items, fn ($a, $b) => strcmp($b['created'], $a['created']));

            return [
                'current_id' => (int) ($data['snapshot']['current']['id'] ?? 0) ?: null,
                'in_progress' => ! empty($data['snapshot']['in_progress']),
                'items' => $items,
            ];
        });

        return is_array($info) ? $info + $empty : $empty;
    }

    /**
     * A provider word made neutral: "linode_boot" -> "Boot". The customer
     * never sees the upstream provider in their own activity.
     */
    private function neutralWord(string $raw): string
    {
        $label = str_replace('_', ' ', $raw);
        $label = preg_replace('/\b(?:linode|akamai)\b/i', 'server', $label) ?? $label;
        $label = trim(preg_replace('/\s+/', ' ', $label) ?? $label);

        return $label === '' ? '' : ucfirst($label);
    }

    /**
     * The per-GB price the customer is charged for transfer overage: what
     * Linode charges for the region plus the operator's markup.
     */
    private function egressRateGb(Service $service): float
    {
        $cfg = $this->productConfig($service);

        return max(0.0, (float) ($cfg['linode_egress_cost_gb'] ?? 0))
            + max(0.0, (float) ($cfg['linode_egress_markup_gb'] ?? 0));
    }

    /**
     * Raise PNLCS charges for transfer over the plan's allowance.
     *
     * PNLCS's own overage stores a per-MB rate in decimal(10,4): $0.1024/GB is
     * the smallest it can charge, and the line rounds to cents. The module
     * therefore bills the exact per-GB rate itself as ordinary BillableItem
     * charges.
     *
     * Linode's transfer endpoint returns the current monthly counter (used
     * bytes), its quota and billable GB, but no period id or timestamp.
     * /transfer/{year}/{month} is a rolling 30-day view of the current month,
     * not a stable period, so it is not used. The exact reset time is unknown.
     *
     * A ledger epoch therefore starts only when both pieces of evidence agree:
     * a counter drop is confirmed by a second lower reading, and the UTC month
     * of the high-water observation is older than the month of the two low
     * readings. The calendar alone never resets anything, and a stale,
     * unchanged reading never advances the stored observation month, because
     * that would destroy the evidence for a later genuine reset. This fixes
     * the old lifetime floor: after a real month rollover and two low samples,
     * the new period is billed from zero even when it stays below the old
     * high-water, so consecutive quiet months are no longer absorbed forever.
     *
     * A drop that starts in the old month and confirms after the boundary is
     * ambiguous, as is a legacy ledger with no observation month: both keep
     * the conservative old-high-water floor. The old high-water is also kept
     * as a floor for same-month drops, so a returning counter - gradually or
     * in one step - is absorbed rather than billed twice. Rate changes apply
     * only to newly consumed overage; already computed cents stay in per-rate
     * buckets so a mixed-rate charge is described accurately, and pending
     * buckets are settled or carried across a period transition without being
     * re-rated.
     */
    private function billTransferOverage(Service $service, array $transfer, float $quotaGb, int $previousBillableGb = 0): void
    {
        DB::transaction(function () use ($service, $transfer, $quotaGb, $previousBillableGb): void {
            // Serialize polls for this service. The billable item and the
            // updated counters commit together, so a failed insert remains
            // eligible for a later retry and concurrent polls cannot double
            // charge the same usage interval.
            $locked = Service::query()->whereKey($service->getKey())->lockForUpdate()->first();
            if (! $locked) {
                throw new \RuntimeException('Service disappeared during transfer overage billing.');
            }

            $cfg = $this->productConfig($locked);
            if ($quotaGb <= 0 || ! $this->optionBool($cfg, 'linode_overage_enabled', false)) {
                return;
            }

            $rateGb = $this->egressRateGb($locked);
            if ($rateGb <= 0) {
                return;
            }

            if (! is_numeric($transfer['used'] ?? null) || $transfer['used'] < 0) {
                return;
            }

            $used = (int) $transfer['used'];
            $quotaBytes = (int) round($quotaGb * 1073741824);
            $data = $this->getModuleData($locked);

            $decision = $this->transferBillingDecision(
                $data,
                $used,
                $quotaBytes,
                $rateGb,
                now('UTC')->format('Y-m'),
                $locked
            );

            $this->reconcileTransferResetEvidence($locked, $transfer, $previousBillableGb, $decision, $data);

            foreach ($decision['charges'] as $charge) {
                $this->raiseOverageCharge($locked, $charge['cents'], $rateGb, $charge['rates']);
            }

            $this->saveTransferState($locked, $data, $decision['state']);
        });
    }

    /**
     * Cross-check the ledger's inferred reset against the provider's billable
     * GB reading: a billable drop supports a reset, and a ledger reset with
     * an unchanged or rising billable reading (or a drop with no reset) is a
     * disagreement. This only logs and flags; it never changes what is billed.
     * The disagreement is reported once, when it first appears, through the
     * one-shot flag this method keeps in the ledger data — an hourly poll
     * while the same disagreement persists adds no new rows, and readings
     * agreeing again clear the flag silently so a renewed disagreement is
     * reported once more.
     *
     * @param  array<string, mixed>  $transfer
     * @param  array<string, mixed>  $decision
     * @param  array<string, mixed>  $data Ledger module_data, modified by reference (the flag is persisted with the state afterwards).
     */
    private function reconcileTransferResetEvidence(Service $service, array $transfer, int $previousBillableGb, array $decision, array &$data): void
    {
        $billableNow = (int) ($transfer['billable'] ?? 0);
        if ($previousBillableGb <= 0 && $billableNow <= 0) {
            return;
        }

        $resetInferred = (bool) ($decision['reset_inferred'] ?? false);
        $dropped = $billableNow < $previousBillableGb;
        $disagrees = ($resetInferred && ! $dropped) || (! $resetInferred && $dropped);

        if (! $disagrees) {
            if (! empty($data['linode_transfer_reconcile_flag'])) {
                unset($data['linode_transfer_reconcile_flag']);
            }

            return;
        }

        if (! empty($data['linode_transfer_reconcile_flag'])) {
            // The same disagreement is still standing; it was reported when it
            // first appeared and stays flagged until the readings agree again.
            return;
        }

        $data['linode_transfer_reconcile_flag'] = true;

        Log::warning('Linode transfer ledger and provider billable disagree', [
            'service_id' => $service->id,
            'reset_inferred' => $resetInferred,
            'billable_previous' => $previousBillableGb,
            'billable_now' => $billableNow,
        ]);

        try {
            ModuleLog::create([
                'module' => $this->getModuleName(),
                'action' => 'transferBillingReconcile',
                'request' => json_encode([
                    'reset_inferred' => $resetInferred,
                    'billable_previous' => $previousBillableGb,
                    'billable_now' => $billableNow,
                ], JSON_UNESCAPED_SLASHES),
                'response' => json_encode(['ok' => false, 'flag' => 'billable_does_not_corroborate'], JSON_UNESCAPED_SLASHES),
                'service_id' => $service->id,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Linode transfer reconciliation module log failed: '.$e->getMessage());
        }
    }

    /**
     * Pure state transition for one transfer reading. Returns the next ledger
     * state and the charges justified by the threshold or a confirmed reset,
     * each with its per-rate breakdown.
     *
     * @param  array<string, mixed>  $data
     * @return array{state: array{seen: int|null, pending: int, billed: int, floor: int, candidate: int|null, pending_rates: array<string, int>, high_water_month: string|null, candidate_month: string|null}, charges: list<array{cents: int, rates: array<string, int>}>, reset_inferred: bool}
     */
    private function transferBillingDecision(array $data, int $used, int $quotaBytes, float $rateGb, string $utcMonth, ?Service $service = null): array
    {
        [$seen, $pending, $billed, $rateCents] = $this->legacyTransferState($data, $quotaBytes, $rateGb, $service);
        $floor = max(0, (int) ($data['linode_transfer_reset_floor_bytes'] ?? 0));
        $candidate = array_key_exists('linode_transfer_reset_candidate_bytes', $data)
            ? (int) $data['linode_transfer_reset_candidate_bytes']
            : null;
        $currentMonth = $this->normalizeTransferMonth($utcMonth) ?? $utcMonth;
        $highWaterMonth = $this->normalizeTransferMonth($data['linode_transfer_high_water_month'] ?? null);
        $candidateMonth = $this->normalizeTransferMonth($data['linode_transfer_reset_candidate_month'] ?? null);
        $threshold = (int) round(self::OVERAGE_BILL_THRESHOLD * 100);
        $charges = [];

        if ($seen !== null && $highWaterMonth === null) {
            // A legacy ledger has no observation month. Anchor it to the
            // current month rather than inventing an older one, so the next
            // reset still needs a calendar change plus two fresh low samples.
            $highWaterMonth = $currentMonth;
        }

        if ($seen !== null && $used < $seen) {
            // A drop alone is not proof of a new period: a rounding artifact
            // or a provider glitch drops too, and resetting on it would let
            // the same bytes be charged again. Wait for a second low reading.
            if ($candidate === null) {
                return [
                    'state' => [
                        'seen' => $seen,
                        'pending' => $pending,
                        'billed' => $billed,
                        'floor' => $floor,
                        'candidate' => $used,
                        'pending_rates' => $rateCents,
                        'high_water_month' => $highWaterMonth,
                        'candidate_month' => $currentMonth,
                    ],
                    'charges' => [],
                    'reset_inferred' => false,
                ];
            }

            // Two lower readings confirm a drop. It is a genuine new monthly
            // period only when the high-water observation is from an older UTC
            // month AND both low samples were observed in the current month.
            // A drop that began before the boundary, or a legacy candidate
            // with no month, stays conservative.
            $newMonthlyPeriod = $highWaterMonth !== null
                && $currentMonth > $highWaterMonth
                && $candidateMonth === $currentMonth;

            // Settle the old period's pending remainder with its own rate
            // buckets before the transition; nothing already computed is
            // re-rated.
            if ($pending > 0) {
                $charges[] = ['cents' => $pending, 'rates' => $rateCents];
                $billed += $pending;
            }
            $pending = 0;
            $rateCents = [];

            if (! $newMonthlyPeriod) {
                // Same month, a pre-boundary drop, or unknown legacy evidence:
                // keep the old high-water as a floor. A recovery toward it is
                // absorbed instead of rebilled.
                return [
                    'state' => [
                        'seen' => $used,
                        'pending' => 0,
                        'billed' => $billed,
                        'floor' => max($floor, $seen),
                        'candidate' => null,
                        'pending_rates' => [],
                        'high_water_month' => $highWaterMonth,
                        'candidate_month' => null,
                    ],
                    'charges' => $charges,
                    'reset_inferred' => false,
                ];
            }

            // Genuine month rollover: the new period starts from zero. Price
            // any overage already present in the confirming reading - it can
            // be below the old floor and still be genuine new usage - and
            // carry the new per-rate bucket forward.
            $newCents = max(0, $this->overageCents($used, $quotaBytes, $rateGb));
            if ($newCents > 0) {
                $pending = $newCents;
                $rateCents = $this->addPendingRateCents([], $rateGb, $newCents);
            }
            if ($pending >= $threshold) {
                $charges[] = ['cents' => $pending, 'rates' => $rateCents];
                $billed += $pending;
                $pending = 0;
                $rateCents = [];
            }

            return [
                'state' => [
                    'seen' => $used,
                    'pending' => $pending,
                    'billed' => $billed,
                    'floor' => 0,
                    'candidate' => null,
                    'pending_rates' => $rateCents,
                    'high_water_month' => $currentMonth,
                    'candidate_month' => null,
                ],
                'charges' => $charges,
                'reset_inferred' => true,
            ];
        }

        $candidate = null;
        $candidateMonth = null;

        if ($floor > 0) {
            if ($used <= $floor) {
                // The counter is recovering toward (or is back at) the old
                // high-water, possibly in small steps. Those bytes were
                // already billed in the previous epoch, so absorb them and
                // preserve both the floor and any pending balance. Only a
                // reading above the floor proves genuine new usage. A stale or
                // lower reading must not advance the high-water month.
                $seen = max($seen ?? 0, $used);
                if ($pending >= $threshold && $pending > 0) {
                    $charges[] = ['cents' => $pending, 'rates' => $rateCents];
                    $billed += $pending;
                    $pending = 0;
                    $rateCents = [];
                }

                return [
                    'state' => [
                        'seen' => $seen,
                        'pending' => $pending,
                        'billed' => $billed,
                        'floor' => $floor,
                        'candidate' => null,
                        'pending_rates' => $rateCents,
                        'high_water_month' => $highWaterMonth,
                        'candidate_month' => null,
                    ],
                    'charges' => $charges,
                    'reset_inferred' => false,
                ];
            }

            // Genuine excess above the old high-water: bill only the portion
            // above the floor. Bytes up to the floor were already accounted
            // for, and existing pending balances stay due.
            $newCents = max(
                0,
                $this->overageCents($used, $quotaBytes, $rateGb)
                    - $this->overageCents($floor, $quotaBytes, $rateGb)
            );
            if ($newCents > 0) {
                $pending += $newCents;
                $rateCents = $this->addPendingRateCents($rateCents, $rateGb, $newCents);
            }
            $seen = $used;
            $floor = 0;
            $highWaterMonth = $currentMonth;
        } else {
            $seen ??= 0;
            $highWaterMonth ??= $currentMonth;

            if ($used > $seen) {
                // Only the newly consumed overage is priced, at the rate in
                // effect now; pending cents from an earlier rate stay as they
                // were computed. This is a new high-water observation, so the
                // stored evidence month advances; an unchanged reading does
                // not.
                $newCents = max(
                    0,
                    $this->overageCents($used, $quotaBytes, $rateGb)
                        - $this->overageCents($seen, $quotaBytes, $rateGb)
                );
                if ($newCents > 0) {
                    $pending += $newCents;
                    $rateCents = $this->addPendingRateCents($rateCents, $rateGb, $newCents);
                }
                $seen = $used;
                $highWaterMonth = $currentMonth;
            }
        }

        if ($pending >= $threshold) {
            $charges[] = ['cents' => $pending, 'rates' => $rateCents];
            $billed += $pending;
            $pending = 0;
            $rateCents = [];
        }

        return [
            'state' => [
                'seen' => $seen,
                'pending' => $pending,
                'billed' => $billed,
                'floor' => $floor,
                'candidate' => null,
                'pending_rates' => $rateCents,
                'high_water_month' => $highWaterMonth,
                'candidate_month' => null,
            ],
            'charges' => $charges,
            'reset_inferred' => false,
        ];
    }

    /**
     * A stored UTC month is evidence, never a reset trigger on its own.
     */
    private function normalizeTransferMonth(mixed $month): ?string
    {
        if (! is_string($month)) {
            return null;
        }

        $month = trim($month);

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? $month : null;
    }

    /**
     * The current billing counters, migrating the four-decimal GB state an
     * earlier version wrote. Legacy period keys are ignored: they were a
     * guess, and the high-water mark plus a confirmed reset replaces them.
     * Unbilled legacy overage is reconstructed from seen GB minus billed GB
     * and the quota, rather than trusting a stale due-cents total.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: int|null, 1: int, 2: int, 3: array<string, int>} [seen bytes, pending cents, billed cents, pending cents by rate]
     */
    private function legacyTransferState(array $data, int $quotaBytes, float $rateGb, ?Service $service = null): array
    {
        if (array_key_exists('linode_transfer_seen_bytes', $data)) {
            $billed = max(0, (int) ($data['linode_transfer_billed_cents'] ?? 0));
            $pending = array_key_exists('linode_transfer_pending_cents', $data)
                ? max(0, (int) $data['linode_transfer_pending_cents'])
                // The previous state kept what was due but not yet charged.
                : max(0, (int) ($data['linode_transfer_due_cents'] ?? 0) - $billed);
            $rateCents = $this->cleanPendingRates($data['linode_transfer_pending_rates'] ?? null);

            if ($pending > 0 && (int) array_sum($rateCents) !== $pending) {
                $knownRate = (float) ($data['linode_transfer_rate'] ?? $rateGb);
                $rateCents = $this->addPendingRateCents([], $knownRate > 0 ? $knownRate : $rateGb, $pending);
            }

            return [(int) $data['linode_transfer_seen_bytes'], $pending, $billed, $pending > 0 ? $rateCents : []];
        }

        if (! array_key_exists('linode_transfer_seen_gb', $data)) {
            return [null, 0, 0, []];
        }

        $legacyRate = (float) ($data['linode_transfer_rate'] ?? 0);
        if ($legacyRate <= 0) {
            $legacyRate = $this->legacyOverageRateFromCharges($service, $rateGb);
        }
        if ($legacyRate <= 0) {
            $legacyRate = $rateGb;
        }

        $seenGb = max(0.0, (float) $data['linode_transfer_seen_gb']);
        $billedGb = max(0.0, (float) ($data['linode_transfer_billed_gb'] ?? 0));
        $quotaGb = $quotaBytes / 1073741824;
        $overageGb = max(0.0, $seenGb - $quotaGb);
        $pendingGb = max(0.0, $overageGb - $billedGb);

        $pending = (int) round($pendingGb * $legacyRate * 100);
        $billed = array_key_exists('linode_transfer_billed_cents', $data)
            ? max(0, (int) $data['linode_transfer_billed_cents'])
            : max(0, (int) round($billedGb * $legacyRate * 100));
        $rateCents = $pending > 0 ? $this->addPendingRateCents([], $legacyRate, $pending) : [];

        return [
            (int) round($seenGb * 1073741824),
            $pending,
            $billed,
            $rateCents,
        ];
    }

    /**
     * Recover a legacy per-GB overage rate from past transfer-overage charge
     * descriptions when the old ledger did not store one. Only used when every
     * matching row agrees on one rate; mixed or disagreeing descriptions keep
     * the current-rate fallback with a warning.
     */
    private function legacyOverageRateFromCharges(?Service $service, float $fallback): float
    {
        if ($service === null) {
            return $fallback;
        }

        try {
            $descriptions = BillableItem::query()
                ->where('client_id', $service->client_id)
                ->where('description', 'like', '%Transfer overage%')
                ->orderBy('id')
                ->pluck('description')
                ->map(fn ($value) => (string) $value)
                // Charges carry no service column; their description ends with
                // the label the charge was raised for, so keep only this
                // service's own rows. A sibling service on another rate must
                // not set the rate recovered for this one, and a renamed
                // server simply loses its history and falls back to the
                // current rate, which is the documented safe behavior.
                ->filter(fn ($value) => $this->descriptionCarriesServiceLabel($value, $service))
                ->all();
        } catch (\Throwable $e) {
            Log::warning('Linode legacy transfer rate lookup failed', ['service_id' => $service->id, 'reason' => $e->getMessage()]);

            return $fallback;
        }

        return $this->parseOverageRateFromDescriptions($descriptions, $fallback);
    }

    /**
     * Whether an overage charge description was raised for this service: it
     * ends with "- <label>", the label being the domain (or "#<id>") the
     * charge was raised with.
     */
    private function descriptionCarriesServiceLabel(string $description, Service $service): bool
    {
        $label = strtolower(trim($service->domain ?: '#'.$service->id));
        if ($label === '') {
            return false;
        }

        return str_ends_with(strtolower(trim($description)), '- '.$label);
    }

    /**
     * The single rate all given overage charge descriptions agree on, or the
     * fallback when there are no rates or they disagree. Parsed from the
     * compact `@ $<number>/GB` form the charge descriptions use.
     *
     * @param  list<string>  $descriptions
     */
    private function parseOverageRateFromDescriptions(array $descriptions, float $fallback): float
    {
        $rates = [];
        foreach ($descriptions as $description) {
            // A mixed-rate description carries more than one rate; all of
            // them are collected so a mixed row makes the set disagree.
            if (preg_match_all('/@ \$([0-9]+(?:\.[0-9]+)?)\/GB/', $description, $matches) > 0) {
                foreach ($matches[1] as $token) {
                    $rate = (float) $token;
                    if ($rate > 0) {
                        $rates[] = $rate;
                    }
                }
            }
        }

        if ($rates === []) {
            return $fallback;
        }

        $unique = array_values(array_unique($rates));
        if (count($unique) !== 1) {
            try {
                Log::warning('Linode legacy transfer charges disagree on the rate', ['rates' => $unique]);
            } catch (\Throwable) {
                // Outside an application context (DB-free tests) log only.
            }

            return $fallback;
        }

        return $unique[0];
    }

    /**
     * Build the module_data array for a ledger state and drop the legacy keys
     * it replaces. Pure so the migration and state round-trip are testable
     * without a database.
     *
     * @param  array<string, mixed>  $data
     * @param  array{seen: int|null, pending: int, billed: int, floor: int, candidate: int|null, pending_rates: array<string, int>, high_water_month?: string|null, candidate_month?: string|null}  $state
     * @return array<string, mixed>
     */
    private function transferStateData(array $data, array $state): array
    {
        unset(
            $data['linode_transfer_seen_gb'],
            $data['linode_transfer_billed_gb'],
            $data['linode_transfer_period'],
            $data['linode_transfer_rate'],
            $data['linode_transfer_due_cents'],
        );

        if ($state['seen'] === null) {
            unset($data['linode_transfer_seen_bytes']);
        } else {
            $data['linode_transfer_seen_bytes'] = $state['seen'];
        }
        $data['linode_transfer_pending_cents'] = $state['pending'];
        $data['linode_transfer_billed_cents'] = $state['billed'];

        if ($state['floor'] > 0) {
            $data['linode_transfer_reset_floor_bytes'] = $state['floor'];
        } else {
            unset($data['linode_transfer_reset_floor_bytes']);
        }

        if ($state['candidate'] !== null) {
            $data['linode_transfer_reset_candidate_bytes'] = $state['candidate'];
        } else {
            unset($data['linode_transfer_reset_candidate_bytes']);
        }

        $highWaterMonth = $this->normalizeTransferMonth($state['high_water_month'] ?? null);
        if ($state['seen'] !== null && $highWaterMonth !== null) {
            $data['linode_transfer_high_water_month'] = $highWaterMonth;
        } else {
            unset($data['linode_transfer_high_water_month']);
        }

        $candidateMonth = $this->normalizeTransferMonth($state['candidate_month'] ?? null);
        if ($state['candidate'] !== null && $candidateMonth !== null) {
            $data['linode_transfer_reset_candidate_month'] = $candidateMonth;
        } else {
            unset($data['linode_transfer_reset_candidate_month']);
        }

        if ($state['pending'] > 0 && $state['pending_rates'] !== []) {
            $data['linode_transfer_pending_rates'] = $state['pending_rates'];
        } else {
            unset($data['linode_transfer_pending_rates']);
        }

        return $data;
    }

    /**
     * Persist the counters (including UTC-month evidence) and drop the
     * guessed-period/rate keys they replace. Called while the service row is
     * locked.
     *
     * @param  array<string, mixed>  $data
     * @param  array{seen: int|null, pending: int, billed: int, floor: int, candidate: int|null, pending_rates: array<string, int>, high_water_month?: string|null, candidate_month?: string|null}  $state
     */
    private function saveTransferState(Service $service, array $data, array $state): void
    {
        $service->forceFill(['module_data' => $this->transferStateData($data, $state)])->save();
    }

    /** Overage in cents for a byte reading, at one rate. */
    private function overageCents(int $usedBytes, int $quotaBytes, float $rateGb): int
    {
        $overGb = max(0, $usedBytes - $quotaBytes) / 1073741824;

        return (int) round($overGb * $rateGb * 100);
    }

    /**
     * A normalized array key for a per-GB rate.
     */
    private function transferRateKey(float $rateGb): string
    {
        return rtrim(rtrim(number_format($rateGb, 6, '.', ''), '0'), '.');
    }

    /**
     * @param  array<string, int>  $rateCents
     * @return array<string, int>
     */
    private function addPendingRateCents(array $rateCents, float $rateGb, int $cents): array
    {
        if ($cents <= 0 || $rateGb <= 0) {
            return $rateCents;
        }

        $key = $this->transferRateKey($rateGb);
        $rateCents[$key] = ($rateCents[$key] ?? 0) + $cents;

        return $rateCents;
    }

    /**
     * @return array<string, int>
     */
    private function cleanPendingRates(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $rates = [];
        foreach ($raw as $rate => $cents) {
            if (! is_numeric($rate) || (float) $rate <= 0) {
                continue;
            }
            $rates = $this->addPendingRateCents($rates, (float) $rate, max(0, (int) $cents));
        }

        return $rates;
    }

    private function raiseOverageCharge(Service $service, int $cents, float $rateGb, array $rateCents = []): void
    {
        if ($cents <= 0 || $rateGb <= 0) {
            return;
        }

        BillableItem::create([
            'client_id' => $service->client_id,
            'description' => $this->overageChargeDescription(
                $cents,
                $rateGb,
                $rateCents,
                $service->domain ?: '#'.$service->id
            ),
            'amount' => $cents / 100,
            'due_date' => now()->toDateString(),
        ]);
    }

    /**
     * Describe a charge from its actual per-rate buckets. A mixed-rate charge
     * lists each rate's own GB amount instead of inventing one GB figure at
     * the current rate.
     *
     * @param  array<string, int>  $rateCents
     */
    private function overageChargeDescription(int $cents, float $rateGb, array $rateCents, string $label): string
    {
        $buckets = [];
        foreach ($rateCents as $rate => $bucketCents) {
            $rate = (float) $rate;
            $bucketCents = (int) $bucketCents;
            if ($rate <= 0 || $bucketCents <= 0) {
                continue;
            }
            $key = $this->transferRateKey($rate);
            if (! isset($buckets[$key])) {
                $buckets[$key] = ['rate' => $rate, 'cents' => 0];
            }
            $buckets[$key]['cents'] += $bucketCents;
        }

        if ($buckets === [] || (int) array_sum(array_column($buckets, 'cents')) !== $cents) {
            $buckets = [$this->transferRateKey($rateGb) => ['rate' => $rateGb, 'cents' => $cents]];
        }

        if (count($buckets) === 1) {
            $bucket = reset($buckets);
            $gb = ($bucket['cents'] / 100) / $bucket['rate'];

            return sprintf(
                'Transfer overage: %s GB @ $%s/GB - %s',
                $this->formatTransferNumber($gb, 2),
                $this->formatTransferNumber($bucket['rate'], 6),
                $label
            );
        }

        $parts = [];
        foreach ($buckets as $bucket) {
            $gb = ($bucket['cents'] / 100) / $bucket['rate'];
            $parts[] = sprintf(
                '%s GB @ $%s/GB',
                $this->formatTransferNumber($gb, 2),
                $this->formatTransferNumber($bucket['rate'], 6)
            );
        }

        return sprintf(
            'Transfer overage: $%s across mixed rates (%s) - %s',
            number_format($cents / 100, 2, '.', ''),
            implode(' + ', $parts),
            $label
        );
    }

    private function formatTransferNumber(float $value, int $decimals): string
    {
        return rtrim(rtrim(number_format($value, $decimals, '.', ''), '0'), '.');
    }

    /**
     * Whether the customer typed the server name into a destructive form's
     * confirmation field. The same rule the platform's VPS panel uses.
     */
    private function typedConfirmationMatches(Service $service): bool
    {
        $expected = $this->confirmationWord($service);

        return strcasecmp(trim((string) request()->input('confirm', '')), $expected) === 0;
    }

    /** The word a customer types to confirm a destructive action. */
    private function confirmationWord(Service $service): string
    {
        $word = trim((string) $service->domain);
        if ($word === '') {
            $word = (string) ($this->getModuleData($service)['linode_label'] ?? '');
        }

        return $word !== '' ? $word : 'service-'.$service->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function productConfig(Service $service): array
    {
        $raw = $service->product?->config_options;
        $cfg = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($cfg) ? $cfg : [];
    }

    /** The operating systems the product allows, or [] for all of them. */
    private function allowedImages(Service $service): array
    {
        $raw = $this->productConfig($service)['linode_images'] ?? [];
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter($raw, fn ($id) => is_string($id) && $this->looksLikeImageId($id)));
    }

    /**
     * @return array<string, mixed>
     */
    private function productConfigValues(Product $product): array
    {
        $raw = $product->config_options;
        $cfg = is_string($raw) ? json_decode($raw, true) : $raw;

        return is_array($cfg) ? $cfg : [];
    }

    /**
     * The customer's answers in the order form, keyed by option key.
     *
     * @return array<string, mixed>
     */
    private function serviceOptions(Service $service): array
    {
        $chosen = [];

        foreach ($service->configOptions()->with('option', 'sub')->get() as $row) {
            $key = strtolower(trim(explode('|', (string) $row->option?->option_name, 2)[0]));
            if ($key === '') {
                continue;
            }

            if ($row->option?->isQuantity()) {
                $chosen[$key] = (int) $row->qty;
            } else {
                $chosen[$key] = trim(explode('|', (string) $row->sub?->option_name, 2)[0]);
            }
        }

        return $chosen;
    }

    /**
     * The customer's present add-on choices that a move onto the product
     * would destroy, from what is actually recorded (not a fresh API call:
     * a preflight must not spend provider quota).
     *
     * @return array{backups: bool, private_ipv4: bool}
     */
    private function packageLosses(Service $service, Product $newProduct): array
    {
        $data = $this->getModuleData($service);
        $current = $this->serviceOptions($service);

        $hasBackups = ! empty($data['linode_backups_enabled'])
            || $this->optionBool($current, 'linode_backups', false);
        $hasPrivateIp = trim((string) ($data['linode_private_ipv4'] ?? '')) !== ''
            || $this->optionBool($current, 'linode_private_ip', false);

        $target = $this->productConfigValues($newProduct);
        $chosen = $this->chosenPlanOptions($newProduct);
        // Whether the customer submitted this product's options form. On a
        // GET (the page before a choice is made) an absent option keeps the
        // present value; on a submitted form an unchecked checkbox posts
        // nothing, so its absence is an explicit opt-out, not a carry-over.
        $submitted = $this->planOptionsSubmitted($newProduct);

        // A choice posted on the form wins; otherwise an option the new
        // product still offers carries the value core's carriedSelection()
        // would take (not necessarily the present value); only a product
        // without the option falls back to its own default.
        $kept = function (string $key, bool $now) use ($target, $chosen, $newProduct, $submitted, $service): bool {
            if (array_key_exists($key, $chosen)) {
                return $this->optionBool($chosen, $key, false);
            }
            if ($submitted && $this->productHasOption($newProduct, $key)) {
                return false;
            }
            if ($this->productHasOption($newProduct, $key)) {
                return $this->carriedLossValue($service, $newProduct, $key, $now);
            }

            return $this->optionBool($target, $key, false);
        };

        return [
            'backups' => $hasBackups && ! $kept('linode_backups', $hasBackups),
            'private_ipv4' => $hasPrivateIp && ! $kept('linode_private_ip', $hasPrivateIp),
        ];
    }

    /**
     * A region the target package would run the instance in that is not the
     * region the instance is recorded in. Uses only carried/submitted plan
     * options and product settings, so an invoice is never raised for a move
     * changePackage() must refuse. The live instance is checked again at
     * apply time.
     */
    private function packageRegionProblem(Service $service, Product $newProduct): ?string
    {
        $data = $this->getModuleData($service);
        $current = trim((string) ($data['linode_region'] ?? ''));
        if ($current === '') {
            $current = trim((string) ($this->serviceOptions($service)['linode_region'] ?? ''));
        }
        if ($current === '') {
            return null;
        }

        $target = $this->targetRegion($service, $newProduct);
        if ($target === '' || strcasecmp($target, $current) === 0) {
            return null;
        }

        return 'Region mismatch: this package would run the server in '.$target.'. A plan change cannot move an instance between regions. Choose a package sold in '.$current.' or contact support.';
    }

    private function targetRegion(Service $service, Product $newProduct): string
    {
        $fallback = trim((string) ($this->productConfigValues($newProduct)['linode_region'] ?? ''));
        if (! $this->productHasOption($newProduct, 'linode_region')) {
            return $fallback;
        }

        $chosen = $this->chosenPlanOptions($newProduct);
        if (array_key_exists('linode_region', $chosen)) {
            return trim((string) $chosen['linode_region']);
        }
        if ($this->planOptionsSubmitted($newProduct)) {
            // No submitted value: core refuses a required choice, or ignores
            // an option with no sub-options; the package fallback matches
            // both without pretending a region was selected.
            return $fallback;
        }

        $carried = $this->carriedOptionValue($service, $newProduct, 'linode_region');

        return $carried !== '' ? $carried : $fallback;
    }

    /**
     * The value core's carriedSelection() gives an option of the target
     * product: the same sub-option name the service has now, else its first
     * visible sub-option. Hidden options and sub-options are ignored exactly
     * as core's groupsFor() ignores them.
     */
    private function carriedOptionValue(Service $service, Product $product, string $key): string
    {
        $option = $this->visibleOption($product, $key);
        if (! $option instanceof ConfigOption) {
            return '';
        }

        $sub = $this->carriedSub($service, $option, $key);
        if (! $sub instanceof ConfigOptionSub) {
            return '';
        }

        return trim(explode('|', (string) $sub->option_name, 2)[0]);
    }

    /** The carried add-on boolean for a key the target product offers. */
    private function carriedLossValue(Service $service, Product $product, string $key, bool $now): bool
    {
        $option = $this->visibleOption($product, $key);
        if (! $option instanceof ConfigOption) {
            return $now;
        }

        // Core carries a checkbox only when the service already has a row
        // for it; an unchecked/absent option stays absent.
        if ($option->isCheckbox()) {
            return $this->serviceOptionRow($service, $option, $key) !== null;
        }

        $sub = $this->carriedSub($service, $option, $key);
        if (! $sub instanceof ConfigOptionSub) {
            return false;
        }

        $value = trim(explode('|', (string) $sub->option_name, 2)[0]);

        return $this->optionBool([$key => $value], $key, false);
    }

    private function visibleOption(Product $product, string $key): ?ConfigOption
    {
        return ConfigOption::query()
            ->where('hidden', false)
            ->where('option_name', 'like', $key.'|%')
            ->whereHas('group.productLinks', fn ($query) => $query->where('product_id', $product->id))
            ->with(['subs' => fn ($query) => $query->where('hidden', false)])
            ->first();
    }

    private function serviceOptionRow(Service $service, ConfigOption $option, string $key): mixed
    {
        $rows = $service->configOptions()->with('option', 'sub')->get();

        return $rows->firstWhere('config_id', $option->id)
            ?? $rows->first(fn ($r) => $this->optionKey($r->option?->option_name) === $key);
    }

    private function carriedSub(Service $service, ConfigOption $option, string $key): ?ConfigOptionSub
    {
        $row = $this->serviceOptionRow($service, $option, $key);
        $subs = $option->subs->sortBy('sort_order')->values();
        $sub = null;
        if ($row) {
            $sub = $subs->firstWhere('id', (int) $row->option_id)
                ?? ($row->sub ? $subs->first(fn ($s) => $s->option_name === $row->sub->option_name) : null);
        }

        return $sub ?? $subs->first();
    }

    /**
     * @param  array{backups: bool, private_ipv4: bool}  $losses
     * @return list<string>
     */
    private function lossMessages(array $losses): array
    {
        $messages = [];

        if ($losses['backups'] ?? false) {
            $messages[] = 'Backups will be turned off and every backup and snapshot on file will be deleted. This cannot be undone.';
        }

        if ($losses['private_ipv4'] ?? false) {
            $messages[] = 'The Private IPv4 address will be released and cannot be recovered.';
        }

        return $messages;
    }

    /**
     * Whether the request explicitly acknowledges each loss. A plain
     * linode_confirm_loss=1 accepts all of them; an array acknowledges them
     * one by one. Every lost item needs an affirmative scalar of its own:
     * "false", "no" or a nested array is not consent.
     *
     * @param  array{backups: bool, private_ipv4: bool}  $losses
     */
    private function lossConfirmed(array $losses): bool
    {
        $raw = request()->input('linode_confirm_loss');

        if (is_array($raw)) {
            foreach ($losses as $key => $lost) {
                if ($lost && (! array_key_exists($key, $raw) || ! $this->affirmativeFlag($raw[$key]))) {
                    return false;
                }
            }

            return true;
        }

        return $this->affirmativeFlag($raw);
    }

    /**
     * One acknowledgement value, accepted only when the scalar form of
     * linode_confirm_loss would accept it. empty() and truthiness would
     * count "false", "no" and non-empty arrays as consent.
     */
    private function affirmativeFlag(mixed $value): bool
    {
        return is_scalar($value) && filter_var($value, FILTER_VALIDATE_BOOLEAN) === true;
    }

    /**
     * The losses a change to an accepted upgrade's selection would destroy.
     *
     * @param  array<string, mixed>  $targetValues
     * @return array{backups: bool, private_ipv4: bool}
     */
    private function lossesForTargetValues(Service $service, Product $product, array $targetValues): array
    {
        $data = $this->getModuleData($service);
        $current = $this->serviceOptions($service);

        $hasBackups = ! empty($data['linode_backups_enabled'])
            || $this->optionBool($current, 'linode_backups', false);
        $hasPrivateIp = trim((string) ($data['linode_private_ipv4'] ?? '')) !== ''
            || $this->optionBool($current, 'linode_private_ip', false);

        $cfg = $this->productConfigValues($product);
        $kept = function (string $key, bool $now) use ($product, $targetValues, $cfg): bool {
            if (array_key_exists($key, $targetValues)) {
                return $this->optionBool($targetValues, $key, false);
            }
            if ($this->productHasOption($product, $key)) {
                return false;
            }

            return $this->optionBool($cfg, $key, false);
        };

        return [
            'backups' => $hasBackups && ! $kept('linode_backups', $hasBackups),
            'private_ipv4' => $hasPrivateIp && ! $kept('linode_private_ip', $hasPrivateIp),
        ];
    }

    /**
     * Values selected by an accepted product Upgrade's stored options map
     * (option id => sub-option id or quantity).
     *
     * @return array<string, string>
     */
    private function upgradeOptionsValues(mixed $raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        if (! is_array($decoded)) {
            return [];
        }

        $values = [];
        foreach ($decoded as $optionId => $value) {
            $option = ConfigOption::find((int) $optionId);
            if (! $option instanceof ConfigOption || ! is_scalar($value)) {
                continue;
            }
            $key = $this->optionKey($option->option_name);
            if ($key === '') {
                continue;
            }
            if ($option->isQuantity()) {
                $values[$key] = (string) (int) $value;
            } elseif ($option->isCheckbox()) {
                $values[$key] = ((int) $value > 0) ? '1' : '0';
            } else {
                $sub = ConfigOptionSub::find((int) $value);
                if ($sub instanceof ConfigOptionSub && (int) $sub->config_id === (int) $option->id) {
                    $values[$key] = trim(explode('|', (string) $sub->option_name, 2)[0]);
                }
            }
        }

        return $values;
    }

    /**
     * Values selected by a configoptions Upgrade's stored cart payload.
     *
     * @param  array<int, mixed>  $payload
     * @return array<string, string>
     */
    private function payloadValues(array $payload): array
    {
        $values = [];
        foreach ($payload as $row) {
            if (! is_array($row)) {
                continue;
            }
            $optionId = (int) ($row['option_id'] ?? 0);
            $option = ConfigOption::find($optionId);
            if (! $option instanceof ConfigOption) {
                continue;
            }
            $key = $this->optionKey($option->option_name);
            if ($key === '') {
                continue;
            }
            if ($option->isQuantity()) {
                $values[$key] = (string) (int) ($row['qty'] ?? 0);
            } elseif ($option->isCheckbox()) {
                $values[$key] = '1';
            } else {
                $sub = ConfigOptionSub::find((int) ($row['sub_id'] ?? 0));
                if ($sub instanceof ConfigOptionSub && (int) $sub->config_id === $optionId) {
                    $values[$key] = trim(explode('|', (string) $sub->option_name, 2)[0]);
                }
            }
        }

        return $values;
    }

    /**
     * Store an acknowledgement bound to the accepted Upgrade and its own loss
     * set. Several entries may exist (for example a pending product upgrade
     * and a same-product option upgrade), so one never overwrites another.
     *
     * @param  array{backups: bool, private_ipv4: bool}  $losses
     */
    private function storeLossConsent(Service $service, Upgrade $upgrade, Product $product, array $losses): void
    {
        $entry = [
            'upgrade_id' => (int) $upgrade->id,
            'product_id' => (int) $product->id,
            'backups' => (bool) ($losses['backups'] ?? false),
            'private_ipv4' => (bool) ($losses['private_ipv4'] ?? false),
            'at' => now()->getTimestamp(),
        ];

        $existing = $this->getModuleData($service)['linode_loss_consents'] ?? [];
        $list = [];
        if (is_array($existing)) {
            foreach ($existing as $candidate) {
                if (is_array($candidate) && ($candidate['upgrade_id'] ?? null) !== $entry['upgrade_id']) {
                    $list[] = $candidate;
                }
            }
        }
        $list[] = $entry;

        $this->setModuleData($service, ['linode_loss_consents' => array_slice($list, -10)]);
    }

    /**
     * All consent records on a service, including a legacy single record
     * written before consents were bound to their Upgrade.
     *
     * @return list<array<string, mixed>>
     */
    private function lossConsentEntries(Service $service): array
    {
        $data = $this->getModuleData($service);
        $entries = [];

        $list = $data['linode_loss_consents'] ?? null;
        if (is_array($list)) {
            foreach ($list as $entry) {
                if (is_array($entry)) {
                    $entries[] = $entry;
                }
            }
        }

        $legacy = $data['linode_loss_consent'] ?? null;
        if (is_array($legacy) && array_key_exists('product_id', $legacy)) {
            $entries[] = $legacy;
        }

        return $entries;
    }

    /**
     * The stored acknowledgement, when it is bound to an Upgrade for this
     * target that has not finished applying.
     *
     * A recent timestamp alone is not authority, and a direct admin or API
     * change is not authorized by a pending upgrade's consent. New records
     * carry the Upgrade id they were created for; the legacy single record
     * only binds to a pending product Upgrade created in the same request
     * (within a small clock window of its timestamp).
     *
     * @param  array<string, mixed>  $newPackage
     * @return array<string, mixed>
     */
    private function storedLossConsent(Service $service, array $newPackage): array
    {
        $productId = $newPackage['id'] ?? 0;
        if (! is_int($productId) || $productId <= 0) {
            return [];
        }

        foreach ($this->lossConsentEntries($service) as $consent) {
            $consentedProduct = $consent['product_id'] ?? 0;
            if (! is_int($consentedProduct) || $consentedProduct <= 0 || $productId !== $consentedProduct) {
                continue;
            }

            // Only real booleans may authorize a loss; a hand-edited or
            // legacy string/array flag fails closed.
            foreach (['backups', 'private_ipv4'] as $key) {
                if (! is_bool($consent[$key] ?? null)) {
                    continue 2;
                }
            }

            if ($this->consentMatchesUpgrade($service, $productId, $consent)) {
                return $consent;
            }
        }

        return [];
    }

    private function consentMatchesUpgrade(Service $service, int $productId, array $consent): bool
    {
        if (array_key_exists('upgrade_id', $consent)) {
            $upgradeId = $consent['upgrade_id'];
            if (! is_int($upgradeId) || $upgradeId <= 0) {
                return false;
            }
            $upgrade = Upgrade::find($upgradeId);
            if (! $upgrade || (int) $upgrade->rel_id !== (int) $service->id) {
                return false;
            }
            if ($upgrade->type === 'product') {
                return $upgrade->status === 'pending'
                    && (string) $upgrade->new_value === (string) $productId;
            }
            if ($upgrade->type === 'configoptions') {
                if ($upgrade->status !== 'completed' || (int) $service->product_id !== $productId) {
                    return false;
                }

                // Only the latest accepted option change may use consent; a
                // newer option upgrade supersedes an older acknowledgement.
                $latest = Upgrade::query()
                    ->where('type', 'configoptions')
                    ->where('rel_id', $service->id)
                    ->where('status', 'completed')
                    ->max('id');

                return (int) $latest === (int) $upgrade->id
                    && $this->completedOptionUpgradeMatches($service, $upgrade);
            }

            return false;
        }

        if (! is_int($consent['at'] ?? null)) {
            return false;
        }
        $at = $consent['at'];

        return Upgrade::query()
            ->where('type', 'product')
            ->where('rel_id', $service->id)
            ->where('status', 'pending')
            ->where('new_value', (string) $productId)
            ->get()
            ->contains(function (Upgrade $upgrade) use ($at): bool {
                $created = $upgrade->created_at?->getTimestamp();

                return $created !== null && $created >= $at - 5 && $created <= $at + 30;
            });
    }

    /**
     * A completed configoptions Upgrade is only the change being applied
     * while its accepted selection is still what the service holds; an old
     * acknowledgement cannot authorize a later unrelated option change.
     */
    private function completedOptionUpgradeMatches(Service $service, Upgrade $upgrade): bool
    {
        $new = json_decode((string) $upgrade->new_value, true);
        if (! is_array($new) || ! is_array($new['options'] ?? null)) {
            return false;
        }

        $target = $this->payloadValues($new['options']);
        $current = $this->serviceOptions($service);
        foreach (['linode_backups', 'linode_private_ip'] as $key) {
            $then = array_key_exists($key, $target) && $this->optionBool($target, $key, false);
            $now = array_key_exists($key, $current) && $this->optionBool($current, $key, false);
            if ($then !== $now) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether changePackage() is applying an Upgrade core already accepted,
     * so a posted linode_confirm_loss on the later request (e.g. payment) is
     * not treated as fresh consent.
     *
     * @param  array<string, mixed>  $newPackage
     */
    private function applyingAcceptedUpgrade(Service $service, array $newPackage): bool
    {
        $targetId = $newPackage['id'] ?? 0;
        if (! is_int($targetId) || $targetId <= 0) {
            return false;
        }

        if (Upgrade::query()
            ->where('type', 'product')
            ->where('rel_id', $service->id)
            ->where('status', 'pending')
            ->where('new_value', (string) $targetId)
            ->exists()) {
            return true;
        }

        if ((int) $service->product_id !== $targetId) {
            return false;
        }

        // OptionUpgradeService marks its Upgrade completed before it asks the
        // module, so match the latest completed change whose selection the
        // service now holds. No time window: a deferred invoice may be paid
        // days later, and the accepted selection is the binding fact.
        $latest = Upgrade::query()
            ->where('type', 'configoptions')
            ->where('rel_id', $service->id)
            ->where('status', 'completed')
            ->orderByDesc('id')
            ->first();

        return $latest instanceof Upgrade && $this->completedOptionUpgradeMatches($service, $latest);
    }

    private function forgetLossConsent(Service $service, array $consent): void
    {
        if (! array_key_exists('upgrade_id', $consent)) {
            $this->forgetModuleData($service, 'linode_loss_consent');

            return;
        }

        $existing = $this->getModuleData($service)['linode_loss_consents'] ?? [];
        if (! is_array($existing)) {
            return;
        }

        $kept = array_values(array_filter(
            $existing,
            fn ($entry) => ! is_array($entry) || ($entry['upgrade_id'] ?? null) !== $consent['upgrade_id']
        ));
        if (count($kept) !== count($existing)) {
            $this->setModuleData($service, ['linode_loss_consents' => $kept]);
        }
    }

    /**
     * The option values the customer picked on the upgrade form, keyed by
     * option key (the part before "|" in the option name). Only options and
     * sub-options the product actually offers to customers are read: hidden
     * rows are ignored exactly as core's ConfigOptionService::groupsFor()
     * ignores them.
     *
     * @return array<string, string>
     */
    private function chosenPlanOptions(Product $product): array
    {
        $raw = request()->input('plan_options.'.$product->id);
        if (! is_array($raw)) {
            return [];
        }

        $chosen = [];

        // A checkbox posts "1" under its option id, not a sub id, so it is
        // read from the option itself. An unchecked one posts nothing; the
        // caller tells that from "not shown" with planOptionsSubmitted().
        $options = ConfigOption::query()
            ->whereIn('id', array_map('intval', array_keys($raw)))
            ->where('hidden', false)
            ->whereHas('group.productLinks', fn ($query) => $query->where('product_id', $product->id))
            ->get()
            ->keyBy('id');

        foreach ($raw as $optionId => $value) {
            $option = $options->get((int) $optionId);
            if (! $option instanceof ConfigOption) {
                continue;
            }

            $key = $this->optionKey($option->option_name);
            if ($key === '') {
                continue;
            }

            if ($option->isCheckbox()) {
                $on = is_scalar($value) && $this->optionBool([$key => $value], $key, false);
                $chosen[$key] = $on ? '1' : '0';

                continue;
            }

            if (! is_scalar($value) || (int) $value <= 0 || array_key_exists($key, $chosen)) {
                continue;
            }

            $sub = ConfigOptionSub::query()
                ->where('id', (int) $value)
                ->where('config_id', $option->id)
                ->where('hidden', false)
                ->first();
            if (! $sub instanceof ConfigOptionSub) {
                continue;
            }

            $chosen[$key] = trim(explode('|', (string) $sub->option_name, 2)[0]);
        }

        return $chosen;
    }

    /**
     * Whether core showed this product's option block and the customer
     * submitted it. plan_options_shown[<product id>] is a hidden field
     * inside the block, enabled together with its controls when the package
     * is picked, so its presence separates a submitted form from a GET.
     */
    private function planOptionsSubmitted(Product $product): bool
    {
        return request()->isMethod('post') && request()->has('plan_options_shown.'.$product->id);
    }

    /** Whether the product links a visible option with this key. */
    private function productHasOption(Product $product, string $key): bool
    {
        return ConfigOption::query()
            ->where('hidden', false)
            ->where('option_name', 'like', $key.'|%')
            ->whereHas('group.productLinks', fn ($query) => $query->where('product_id', $product->id))
            ->exists();
    }

    private function optionKey(?string $name): string
    {
        return strtolower(trim(explode('|', (string) $name, 2)[0]));
    }

    /**
     * The first non-empty value among the sources, for each key in order.
     *
     * @param  array<int, array<string, mixed>>  $sources
     * @param  array<int, string>  $keys
     */
    private function pick(array $sources, array $keys, string $default): string
    {
        foreach ($sources as $source) {
            foreach ($keys as $key) {
                $value = trim((string) ($source[$key] ?? ''));
                if ($value !== '') {
                    return $value;
                }
            }
        }

        return $default;
    }

    /**
     * @return array<int, string>
     */
    private function sshKeys(array $cfg): array
    {
        return $this->sshKeyLines((string) ($cfg['linode_ssh_keys'] ?? ''));
    }

    /**
     * @return array<int, string>
     */
    private function sshKeyLines(string $raw): array
    {
        if ($raw === '') {
            return [];
        }

        return collect(preg_split('/[\r\n]+/', $raw) ?: [])
            ->map(fn ($line) => trim($line))
            ->filter(fn ($line) => (bool) preg_match('/^(ssh|ecdsa|sk)-/', $line))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function authorizedUsers(array $cfg): array
    {
        $raw = (string) ($cfg['linode_authorized_users'] ?? '');
        if ($raw === '') {
            return [];
        }

        return collect(preg_split('/[\r\n,]+/', $raw) ?: [])
            ->map(fn ($user) => trim($user))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * A yes/no answer from a product or order-option map. An absent key is
     * the caller's default; "0", "no" and "off" are a real no.
     */
    private function optionBool(array $source, string $key, bool $default): bool
    {
        if (! array_key_exists($key, $source)) {
            return $default;
        }

        $raw = $source[$key];
        if (is_bool($raw)) {
            return $raw;
        }

        $raw = strtolower(trim((string) $raw));
        if ($raw === '') {
            return $default;
        }

        return in_array($raw, ['1', 'yes', 'on', 'true', 'enabled', 'enable'], true);
    }

    /**
     * The product's order-form answers for this service, keyed by the input
     * name (hostname, root_password, ssh_keys, user_data). Both the current
     * human field names and the older provider-prefixed ones are read.
     *
     * @return array<string, string>
     */
    private function orderAnswers(Service $service): array
    {
        if (! $service->product_id) {
            return [];
        }

        $map = [];
        foreach (self::ORDER_FIELDS as $key => $field) {
            $map[$field['name']] = ['key' => $key, 'legacy' => false];
            $map[$field['legacy']] = ['key' => $key, 'legacy' => true];
        }

        $answers = [];

        foreach (CustomField::productFields((int) $service->product_id)->where('admin_only', false)->get() as $field) {
            $entry = $map[$field->field_name] ?? null;
            if ($entry === null) {
                continue;
            }

            $value = trim((string) $field->valueFor($service->id));
            if ($value === '') {
                continue;
            }

            // The current name wins over a legacy duplicate.
            if ($entry['legacy'] && isset($answers[$entry['key']])) {
                continue;
            }

            $answers[$entry['key']] = $value;
        }

        return $answers;
    }

    /** Delete a checkout answer once the module has used it. */
    private function forgetOrderValue(Service $service, string $key): void
    {
        if (! $service->product_id) {
            return;
        }

        $field = self::ORDER_FIELDS[$key] ?? null;
        if ($field === null) {
            return;
        }

        $ids = CustomField::productFields((int) $service->product_id)
            ->whereIn('field_name', [$field['name'], $field['legacy']])
            ->pluck('id');

        if ($ids->isNotEmpty()) {
            CustomFieldValue::whereIn('field_id', $ids)->where('rel_id', $service->id)->delete();
        }
    }

    /** Linode scores password strength itself; this is the part it always wants. */
    private function passwordLooksValid(string $password): bool
    {
        return mb_strlen($password) >= 10
            && preg_match('/[A-Za-z]/', $password) === 1
            && preg_match('/\d/', $password) === 1;
    }

    /**
     * An opaque form value for an image id: the provider's id stays out of
     * the HTML the customer can inspect.
     */
    private function imageToken(string $imageId): string
    {
        return 'i'.substr(hash_hmac('sha256', $imageId, self::IMAGE_TOKEN_KEY), 0, 16);
    }

    /**
     * The image id behind a posted token, or null when it matches nothing.
     *
     * @param  array<int, string>  $candidates
     */
    private function imageFromToken(string $token, array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (hash_equals($this->imageToken((string) $candidate), $token)) {
                return (string) $candidate;
            }
        }

        return null;
    }

    /** What a customer calls an image: the catalog label, else the name part of the id. */
    private function imageLabel(string $imageId, array $images = []): string
    {
        $label = (string) ($images[$imageId] ?? '');
        if ($label === '') {
            $label = \Illuminate\Support\Str::after($imageId, '/') ?: $imageId;
        }

        // Managed-service wording ("for LKE", "Kubernetes ... on") is the
        // provider's, not the customer's.
        $label = preg_replace('/\s+for\s+LKE\b/i', '', $label) ?? $label;

        return preg_replace('/^Kubernetes\s+\S+\s+on\s+/i', '', $label) ?? $label;
    }

    /**
     * Real OS logos for the reinstall picker, keyed by family name.
     *
     * @return array<string, array{color: string, path: string}>
     */
    private function osLogoMap(): array
    {
        return require __DIR__.'/os-logos.php';
    }

    private function primaryIpv4(array $instance): string
    {
        $addresses = array_values(array_filter((array) ($instance['ipv4'] ?? []), 'is_string'));

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && ! $this->isPrivateIp($address)) {
                return $address;
            }
        }

        return (string) ($addresses[0] ?? '');
    }

    /** The instance's private IPv4, when Linode assigned one. */
    private function privateIpv4(array $instance): string
    {
        foreach ((array) ($instance['ipv4'] ?? []) as $address) {
            if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $this->isPrivateIp($address)) {
                return $address;
            }
        }

        return '';
    }

    private function isPrivateIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    /**
     * A Linode label: 3-64 chars, starts with a letter, ends with a letter or
     * digit, and never two of -, _ or . in a row.
     */
    private function safeLabel(string $raw, ?Server $server = null): string
    {
        $label = preg_replace('/[^A-Za-z0-9_.-]+/', '-', $raw) ?? '';
        $label = preg_replace('/([-_.])\1+/', '$1', $label) ?? '';
        $label = trim($label, '-_.');

        if ($label === '' || preg_match('/^[A-Za-z]/', $label) !== 1) {
            // Linode rejects labels that do not begin with a letter.
            $label = 'srv-'.$label;
        }

        // A cut can leave a separator at the end.
        $label = rtrim(mb_substr($label, 0, 64), '-_.');

        return mb_strlen($label) < 3 ? $this->brandSlug($server).'-'.$label : $label;
    }

    /**
     * Whether the string can be a Linode image id: a namespace, a slash and
     * a name — linode/ubuntu24.04 or private/my-image. A dash where the dot
     * belongs is not caught here (only Linode knows its names), but the
     * missing-slash mistake is.
     */
    private function looksLikeImageId(string $id): bool
    {
        return preg_match('#^[a-z0-9][a-z0-9._-]{0,62}/[a-z0-9][a-z0-9._-]{0,126}$#i', $id) === 1;
    }

    /**
     * A stable error code for the retry queue, from Linode's errors[] (each
     * carries a field when the refusal is about one input).
     */
    private function errorCodeFor(array $result): string
    {
        $status = (int) ($result['status'] ?? 0);

        if ($status === 429) {
            return 'RATE_LIMIT';
        }
        if ($status === 0) {
            return 'UNREACHABLE';
        }

        $field = '';
        foreach ((array) ($result['errors'] ?? []) as $error) {
            $candidate = trim((string) ($error['field'] ?? ''));
            if ($candidate !== '') {
                $field = $candidate;
                break;
            }
        }

        if ($field === 'image') {
            return 'INVALID_IMAGE';
        }
        if ($field === 'region') {
            return 'INVALID_REGION';
        }
        if ($field === 'type') {
            return 'INVALID_TYPE';
        }
        if ($field === 'label') {
            return 'INVALID_LABEL';
        }
        if ($field === 'root_pass') {
            return 'WEAK_PASSWORD';
        }

        return 'HTTP_'.$status;
    }

    /**
     * Only genuine maybes are worth retrying: Linode down, rate limited, or
     * its own server error. A refusal about the payload (bad image, bad
     * region) will not change on the next try.
     */
    private function isRetryableStatus(int $status): bool
    {
        return $status === 0 || $status === 429 || $status >= 500;
    }

    /**
     * The request as it may be logged: the generated secret and the keys
     * are left out.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function safeRequest(array $payload): array
    {
        unset($payload['root_pass'], $payload['authorized_keys'], $payload['authorized_users']);

        if (isset($payload['metadata']['user_data'])) {
            $payload['metadata']['user_data'] = '(redacted)';
        }

        return $payload;
    }

    /**
     * One row in Setup → Logs → Module for every API action, so staff can
     * see what the module did without reading log files. Logging must never
     * break the action.
     */
    private function logModule(Service $service, string $action, array $request, array $result): void
    {
        try {
            ModuleLog::create([
                'module' => $this->getModuleName(),
                'action' => $action,
                'request' => json_encode($request, JSON_UNESCAPED_SLASHES),
                'response' => json_encode([
                    'ok' => (bool) ($result['ok'] ?? false),
                    'status' => $result['status'] ?? 0,
                    'error' => mb_substr((string) ($result['error'] ?? ''), 0, 500),
                ], JSON_UNESCAPED_SLASHES),
                'service_id' => $service->id,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Linode module log failed: '.$e->getMessage());
        }
    }

    /**
     * The customer's own "your VPS is ready" mail. PNLCS's welcome email
     * cannot name the instance's addresses (it prints the API host as the
     * panel URL), so this one carries the details that matter for a VPS.
     */
    private function sendReadyEmail(Service $service, array $result): void
    {
        try {
            $email = $service->client?->email;
            if (! $email) {
                return;
            }

            $data = $result['data'] ?? [];
            $data['ipv6'] = (string) ($this->getModuleData($service)['linode_ipv6'] ?? '');
            $data['label'] = (string) ($this->getModuleData($service)['linode_label'] ?? '');
            $data['image'] = (string) ($this->getModuleData($service)['linode_image'] ?? '');
            $data['service_url'] = route('client.services.show', $service);

            $brand = $this->brandName($service->server);

            $lines = [
                'Your '.$brand.' server is ready!',
                '',
                'Server:    '.($service->domain ?: ($data['label'] ?: '#'.($data['linode_id'] ?? ''))),
                'Plan:      '.($service->product?->name ?? ($data['type'] ?? '')),
                'Region:    '.($data['region'] ?? ''),
                'Image:     '.$this->imageLabel($data['image']),
                'IPv4:      '.($data['ipv4'] ?: 'being assigned'),
                'IPv6:      '.($data['ipv6'] ?: '—'),
                '',
                'Root user: root',
                'Root password: use the "Reset root password" action on your service page if you do not have it.',
                '',
                'Manage your server: '.$data['service_url'],
                '',
                'Your server details are also on your service page.',
            ];

            Mail::raw(implode("\n", $lines), function ($mail) use ($email, $service, $brand) {
                $mail->to($email)->subject('Your '.$brand.' server is ready — '.($service->domain ?: '#'.$service->id));
            });
        } catch (\Throwable $e) {
            Log::warning('Linode ready email could not be sent: '.$e->getMessage());
        }
    }

    /**
     * A reinstall's root password is stored on the service, never mailed:
     * mail is retained and forwarded, and the module log keeps the message.
     * The customer can set a new one from the service page.
     */
    private function sendRebuildEmail(Service $service, string $image): void
    {
        try {
            $email = $service->client?->email;
            if (! $email) {
                return;
            }

            $brand = $this->brandName($service->server);

            $lines = [
                'Your '.$brand.' server has been reinstalled.',
                '',
                'Server:    '.($service->domain ?: '#'.$service->id),
                'Image:     '.$this->imageLabel($image),
                '',
                'Root user: root',
                'The new root password is saved on the service. Use "Reset root password" on your service page if you need a new one.',
                '',
                'Manage your server: '.route('client.services.show', $service),
                '',
                'Your server details are also on your service page.',
            ];

            Mail::raw(implode("\n", $lines), function ($mail) use ($email, $service, $brand) {
                $mail->to($email)->subject('Your '.$brand.' server was reinstalled — '.($service->domain ?: '#'.$service->id));
            });
        } catch (\Throwable $e) {
            Log::warning('Linode reinstall email could not be sent: '.$e->getMessage());
        }
    }

    /**
     * Tell the client how to leave rescue mode: a normal reboot returns to
     * their installed system, while normal SSH/console access stays
     * unavailable in the recovery environment.
     */
    private function sendRescueEmail(Service $service): void
    {
        try {
            $email = $service->client?->email;
            if (! $email) {
                return;
            }

            $data = $this->getModuleData($service);
            $brand = $this->brandName($service->server);
            $hostname = trim((string) ($data['linode_label'] ?? ''));
            $server = $service->domain ?: ($hostname !== '' ? $hostname : '#'.$service->id);
            $manage = route('client.services.show', $service).'?vps_section=settings#vps-tabs';

            $lines = [
                'Your '.$brand.' server is now running in rescue mode.',
                '',
                'Server:    '.$server,
                '',
                'Rescue mode boots a recovery environment instead of your installed system. The web console and normal SSH login to your installed system are unavailable while rescue mode is active. You can still connect to the rescue environment from your computer with an SSH client such as Termius (https://termius.com/) or PuTTY, using root and your root password. Your disks and data stay attached.',
                '',
                'To return to your installed system:',
                '1. Open your service page: '.$manage,
                '2. Choose "Reboot to normal system" (it is also the button in the rescue banner on your service page).',
                '',
                'A normal reboot leaves rescue mode and starts your installed system again.',
            ];

            Mail::raw(implode("\n", $lines), function ($mail) use ($email, $service, $brand) {
                $mail->to($email)->subject('Your '.$brand.' server is in rescue mode — '.($service->domain ?: '#'.$service->id));
            });
        } catch (\Throwable $e) {
            Log::warning('Linode rescue email could not be sent: '.$e->getMessage());
        }
    }

    /**
     * A success, logged under the action that produced it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function ok(Service $service, string $message, array $data = []): array
    {
        $out = $this->buildResult(true, $message, $data);
        $this->logAction($service, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? 'action', $out);

        return $out;
    }

    /**
     * A failure, in the shape the retry queue reads: retryable false fails
     * once and raises one alert instead of trying again all day, true is
     * tried again, and the error code names the refusal.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fail(string $message, string $errorCode, bool $retryable, ?int $retryAfter = null, array $data = []): array
    {
        return ModuleResult::failure($message, $data, $retryable, $retryAfter, $errorCode !== '' ? $errorCode : null)->toArray();
    }
}
