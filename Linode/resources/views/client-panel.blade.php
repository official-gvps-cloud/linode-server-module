{{-- The customer's instance, in PNLCS's own client-page design (the sv-*
     classes the service page defines), so it sits in the page like the
     Panelica hosting panels do. --}}
@php
    $status = (string) ($data['linode_status'] ?? 'unknown');
    $badge = match (true) {
        $status === 'running' => 'badge-active',
        in_array($status, ['offline', 'stopped', 'shutting_down', 'billing_suspension'], true) => 'badge-suspended',
        in_array($status, ['provisioning', 'booting', 'rebooting', 'migrating', 'rebuilding', 'cloning', 'restoring', 'busy', 'deleting'], true) => 'badge-pending',
        default => 'badge-closed',
    };
    $statusLabel = ucfirst(str_replace('_', ' ', $status));
    $specs = (array) ($data['linode_specs'] ?? []);
    $memory = (int) ($specs['memory'] ?? 0);
    $disk = (int) ($specs['disk'] ?? 0);
    $vcpus = (int) ($specs['vcpus'] ?? 0);
    $planTransferGb = (int) ($specs['transfer'] ?? 0);
    $id = (int) ($data['linode_id'] ?? 0);
    $actions = (array) ($actions ?? []);
    $hostname = (string) ($data['linode_label'] ?? '');
    if ($hostname === '') {
        $hostname = (string) ($service->domain ?? '');
    }
    $ipv4 = (string) ($data['linode_ipv4'] ?? '');
    $privateIpv4 = (string) ($data['linode_private_ipv4'] ?? '');
    $canManage = strtolower((string) $service->status) === 'active';

    $brand = trim((string) ($brand ?? '')) ?: 'Cloud VPS';
    $regions = (array) ($regions ?? []);
    $images = (array) ($images ?? []);
    $osLogos = (array) ($osLogos ?? []);
    $activity = (array) ($activity ?? []);
    $snapshotInfo = (array) ($snapshotInfo ?? []);

    // A section is a whole page of its own: the service page reloads with
    // ?vps_section=<key> and only that panel is drawn. Modules cannot add
    // client routes, so this is how a module offers sub-pages.
    $sections = ['access' => 'Access & DNS', 'controls' => 'Controls', 'snapshots' => 'Snapshots', 'reinstall' => 'Reinstall', 'activity' => 'Recent activity'];
    $requested = (string) request()->input('vps_section', '');
    $section = array_key_exists($requested, $sections) ? $requested : '';
    $panelUrl = fn (string $key = '') => route('client.services.show', $service).($key !== '' ? '?vps_section='.$key : '').'#vps-panel';

    $currentImage = (string) ($data['linode_image'] ?? '');
    $currentImageToken = (string) ($currentImageToken ?? '');
    $imageLabel = (string) ($images[$currentImageToken] ?? '');

    // The reinstall picker: catalog images grouped by OS family, newest
    // version first. Custom disk images ("host - OS Disk") get their own
    // family instead of being parsed as an OS.
    $imageGroups = [];
    foreach ($images as $imageToken => $imageOptionLabel) {
        $label = (string) $imageOptionLabel;
        if (str_contains($label, ' - ')) {
            $family = 'Custom images';
            $version = $label;
        } elseif (preg_match('/^(.+?)\s+(\d.*)$/', $label, $parts) === 1) {
            $family = trim($parts[1]);
            $version = trim($parts[2]);
        } else {
            $family = $label;
            $version = '';
        }
        $key = mb_strtolower(str_ireplace('openSUSE Leap', 'openSUSE', $family));
        $family = str_ireplace('openSUSE Leap', 'openSUSE', $family);
        $imageGroups[$key]['label'] = $family;
        $imageGroups[$key]['versions'][(string) $imageToken] = $version;
    }
    ksort($imageGroups);
    foreach ($imageGroups as &$group) {
        uasort($group['versions'], fn ($a, $b) => version_compare((string) $b, (string) $a));
    }
    unset($group);
    $activeFamily = array_key_first($imageGroups);
    foreach ($imageGroups as $key => $group) {
        if (isset($group['versions'][$currentImageToken])) {
            $activeFamily = $key;
            break;
        }
    }

    $regionLabel = (string) ($regions[$data['linode_region'] ?? ''] ?? ($data['linode_region'] ?? ''));

    // The specs only: the plan's name and price are the provider's, not
    // something the customer bought from us.
    $specLine = [];
    if ($vcpus > 0) { $specLine[] = $vcpus.' vCPU'; }
    if ($memory > 0) { $specLine[] = ($memory >= 1024 ? rtrim(rtrim(number_format($memory / 1024, 1, '.', ''), '0'), '.') . ' GB' : $memory . ' MB').' RAM'; }
    if ($disk > 0) { $specLine[] = ($disk >= 1024 ? round($disk / 1024) . ' GB' : $disk . ' MB').' disk'; }
    $specLine = implode(' · ', $specLine);

    $sshCommand = $ipv4 !== '' ? 'ssh root@'.$ipv4 : ($hostname !== '' ? 'ssh root@'.$hostname : '');

    // Transfer against the allowance Linode reports for this month. It is
    // prorated for a service that was not active the whole month, so it can
    // be below the plan's included transfer.
    $bwUsedMb = (int) ($service->bw_usage ?? 0);
    $bwLimitMb = (int) ($service->bw_limit ?? 0);
    $bwPercent = $bwLimitMb > 0 ? (int) round($bwUsedMb / $bwLimitMb * 100) : null;
    $bwBar = $bwPercent === null ? 0 : min(100, $bwPercent);
    $formatMb = function (int $mb): string {
        return $mb >= 1024
            ? rtrim(rtrim(number_format($mb / 1024, 2, '.', ''), '0'), '.').' GB'
            : $mb.' MB';
    };
    $bwRemainingMb = $bwLimitMb > 0 ? max(0, $bwLimitMb - $bwUsedMb) : null;
    $bwProrated = $bwLimitMb > 0 && $planTransferGb > 0 && $bwLimitMb < $planTransferGb * 1024;
    $bwColor = $bwPercent !== null && $bwPercent >= 90 ? '#dc2626' : (($bwPercent !== null && $bwPercent >= 80) ? '#d97706' : '#2563eb');
    $bwWarn = '';
    if ($bwPercent !== null) {
        if ($bwPercent >= 100) {
            $bwWarn = 'You have used your full monthly transfer allowance. Further transfer is charged at the overage rate.';
        } elseif ($bwPercent >= 90) {
            $bwWarn = 'You are at '.$bwPercent.'% of your transfer allowance - only '.$formatMb((int) $bwRemainingMb).' left.';
        } elseif ($bwPercent >= 80) {
            $bwWarn = 'You are at '.$bwPercent.'% of your transfer allowance.';
        }
    }
    $billableGb = (int) ($data['linode_transfer_billable'] ?? 0);

    // Addresses the rDNS forms can act on: the last synced list, else the
    // primary addresses the module recorded.
    $ipRows = [];
    foreach ((array) ($data['linode_ips'] ?? []) as $ip) {
        if (is_array($ip) && !empty($ip['address']) && ($ip['public'] ?? true)) {
            $ipRows[] = $ip;
        }
    }
    if ($ipRows === []) {
        if ($ipv4 !== '') {
            $ipRows[] = ['address' => $ipv4, 'type' => 'ipv4', 'public' => true, 'rdns' => ''];
        }
        $ipv6 = trim(explode('/', (string) ($data['linode_ipv6'] ?? ''))[0]);
        if ($ipv6 !== '') {
            $ipRows[] = ['address' => $ipv6, 'type' => 'ipv6', 'public' => true, 'rdns' => ''];
        }
    }
    $ipRows = array_slice($ipRows, 0, 8);

    // The provider's default reverse DNS names the upstream network; show it
    // as "default" rather than printing it.
    $isDefaultRdns = function (string $rdns): bool {
        $rdns = strtolower(trim($rdns));

        return $rdns !== '' && (str_ends_with($rdns, 'linodeusercontent.com') || str_ends_with($rdns, 'members.linode.com'));
    };

    // Access & DNS: every address once, with the interface details when the
    // synced IP list has them. The addresses recorded on the service fill
    // the gaps, so the same IP is never listed twice.
    $accessRows = [];
    $seenAddresses = [];
    $bareAddress = fn ($address): string => trim(explode('/', (string) $address)[0]);
    $ipv6Bare = $bareAddress($data['linode_ipv6'] ?? '');
    $collectAddress = function (string $address, array $network = []) use (&$accessRows, &$seenAddresses, $bareAddress, $ipv4, $privateIpv4, $ipv6Bare): void {
        $bare = $bareAddress($address);
        if ($bare === '' || isset($seenAddresses[$bare])) {
            return;
        }
        $seenAddresses[$bare] = true;
        $type = (string) ($network['type'] ?? (str_contains($bare, ':') ? 'ipv6' : 'ipv4'));
        $label = match (true) {
            $bare === $ipv4 => 'Primary IPv4',
            $privateIpv4 !== '' && $bare === $privateIpv4 => 'Private IPv4',
            $ipv6Bare !== '' && $bare === $ipv6Bare => 'IPv6',
            $type === 'ipv6' && str_starts_with(strtolower($bare), 'fe80') => 'IPv6 link-local',
            $type === 'ipv6' => 'IPv6',
            ($network['public'] ?? true) === false => 'Private IPv4',
            default => 'IPv4',
        };
        $accessRows[] = array_merge($network, ['address' => $bare, 'label' => $label]);
    };
    foreach ((array) ($data['linode_ips'] ?? []) as $ip) {
        if (is_array($ip)) {
            $collectAddress((string) ($ip['address'] ?? ''), $ip);
        }
    }
    $collectAddress($ipv4);
    $collectAddress((string) ($data['linode_ipv6'] ?? ''));
    $collectAddress($privateIpv4);
    $accessCopyLabel = fn (string $label): string => match ($label) {
        'Primary IPv4' => 'primary IPv4',
        'Private IPv4' => 'private IPv4',
        default => $label,
    };
@endphp

<style>
    .vps-server{height:100%}
    .vps-side{display:flex;flex-direction:column;gap:20px;min-width:0}
    .vps-summary{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr);gap:16px;margin:22px 0}
    .vps-summary:empty{display:none}
    .vps-summary > *{margin:0}
    .vps-summary #m-counters{grid-template-columns:repeat(3,minmax(0,1fr))}
    .vps-summary #m-capacity .sv-metric{height:100%}
    .vps-launch{display:flex;flex-wrap:wrap;gap:10px}
    .vps-launch a{flex:0 1 auto}
    .vps-rdns{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:8px}
    .vps-rdns .sv-code{flex:0 1 auto;min-width:0;max-width:100%;overflow-wrap:anywhere}
    .vps-rdns .form-control{flex:1 1 140px;min-width:120px;width:auto}
    .vps-body{padding:14px 20px 16px}
    .vps-body .form-control{width:auto}
    .vps-actions{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px}
    /* Subpages render one bare card per section; the core stacks its own
       cards after it with no spacing, so the card carries the page's gap. */
    #vps-panel > .sv-panel{margin-bottom:22px}
    .vps-chip{width:30px;height:30px;border-radius:9px;display:inline-flex;align-items:center;justify-content:center;font-size:15px;flex:0 0 auto}
    .vps-ph{display:flex;align-items:center;gap:10px}
    /* Access & DNS: labelled blocks, a real column layout for the interface
       details, and copy buttons beside each address. */
    .vps-block{padding:14px 20px 12px;border-top:1px solid var(--border)}
    .sv-ph + .vps-block{border-top:none}
    .vps-block-title{font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:2px}
    .vps-copy{padding:2px 10px;font-size:12px;line-height:1.4}
    .vps-net-addr{display:flex;align-items:center;flex-wrap:wrap;gap:4px 8px}
    .vps-net-label{font-size:10.5px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px}
    .vps-net{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(0,.8fr) minmax(0,1fr);border:1px solid var(--border);border-radius:10px;overflow:hidden;margin:10px 0 2px}
    .vps-net>div{padding:8px 12px;border-bottom:1px solid var(--border);font-size:12.5px;font-weight:600;min-width:0;overflow-wrap:anywhere}
    .vps-net>div:nth-last-child(-n+3){border-bottom:none}
    .vps-net-h{background:var(--bg);font-size:10.5px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px}
    .vps-ssh{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:10px 0 2px}
    .vps-ssh .sv-code{overflow-wrap:anywhere}
    .vps-rdns-addr{flex:0 1 auto;min-width:0;overflow-wrap:anywhere}
    .vps-badge{font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:.4px;background:var(--bg);border:1px solid var(--border);color:var(--muted);padding:2px 8px;border-radius:999px}
    .vps-os-picker{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px;flex-basis:100%;margin:2px 0 4px}
    .vps-os-card{display:flex;flex-direction:column;gap:6px;min-width:0;padding:8px 10px;border:1px solid var(--border);border-radius:12px}
    .vps-os-card[data-active="true"]{border-color:#ef4444;box-shadow:inset 0 0 0 1px #ef4444}
    .vps-os{display:flex;align-items:center;gap:8px;min-width:0;padding:0;border:0;background:transparent;font-weight:700;font-size:12.5px;color:inherit;cursor:pointer;text-align:left}
    .vps-os-dot{width:14px;height:14px;flex:0 0 auto;border-radius:50%;border:2px solid var(--border)}
    .vps-os[aria-pressed="true"] .vps-os-dot{border-color:#ef4444;box-shadow:inset 0 0 0 3px #ef4444}
    .vps-os-icon{width:24px;height:24px;flex:0 0 auto;border-radius:7px;display:inline-flex;align-items:center;justify-content:center;font-weight:800;background:var(--bg);border:1px solid var(--border)}
    .vps-os-icon svg{display:block;width:15px;height:15px}
    .vps-os-name{min-width:0;overflow-wrap:anywhere}
    .vps-os-versions{width:100%;max-width:none;margin:0;height:auto;padding:4px 8px;font-size:12px}
    @media (max-width: 700px){.vps-net{grid-template-columns:1fr}.vps-net-h{display:none}}
    @media (max-width: 900px){.vps-server{height:auto}.vps-summary{grid-template-columns:1fr}}
</style>

<div id="vps-panel">

@if($section !== '')
<a href="{{ $panelUrl() }}" class="btn btn-default btn-sm" style="margin-bottom:14px;">&larr; Back to server</a>
@endif

@if($section === '')
<div class="sv-panel vps-manage">
    <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(100,116,139,.14);color:#64748b"><i class="ri-layout-grid-line"></i></span>Manage</div>
    <div class="vps-body">
        <div class="vps-launch">
            @foreach($sections as $key => $label)
            <a href="{{ $panelUrl($key) }}" class="btn btn-default btn-sm">{{ $label }}</a>
            @endforeach
        </div>
        @if($sections === [])
        <p class="text-muted text-sm" style="margin:0;">Nothing to manage yet.</p>
        @endif
    </div>
</div>

<div class="sv-g2">

    {{-- Server: what it is, full height beside the rest. --}}
    <div class="sv-panel vps-server">
        <div class="sv-ph vps-ph">
            <span class="vps-chip" style="background:rgba(59,130,246,.14);color:#3b82f6"><i class="ri-server-line"></i></span>
            <span>{{ $brand }} server</span>
            <span class="badge {{ $badge }}" style="margin-left:auto;">{{ $statusLabel }}</span>
        </div>
        <ul class="sv-dl">
            <li><span class="k">Hostname</span><span class="v">{{ $hostname !== '' ? $hostname : '#'.$id }}</span></li>
            <li><span class="k">Instance ID</span><span class="v"><span class="sv-code">{{ $id }}</span></span></li>
            <li><span class="k">Username</span><span class="v"><span class="sv-code">{{ $service->username ?: 'root' }}</span></span></li>
            <li><span class="k">Region</span><span class="v">{{ $regionLabel !== '' ? $regionLabel : '—' }}</span></li>
            <li><span class="k">Image</span><span class="v">{{ $imageLabel !== '' ? $imageLabel : '—' }}</span></li>
            @if($specLine !== '')
            <li><span class="k">Specs</span><span class="v">{{ $specLine }}</span></li>
            @endif
            @if($planTransferGb > 0)
            <li><span class="k">Transfer included</span><span class="v">{{ $planTransferGb }} GB / month</span></li>
            @endif
            @if(!empty($data['linode_created_at']))
            <li><span class="k">Created</span><span class="v">{{ \Illuminate\Support\Carbon::parse($data['linode_created_at'])->format(config('app.date_format', 'Y-m-d') ?: 'Y-m-d') }}</span></li>
            @endif
        </ul>
    </div>

    {{-- Usage figures beside the server card. --}}
    <div class="vps-side">

        <div class="sv-panel">
            <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(16,185,129,.14);color:#10b981"><i class="ri-exchange-line"></i></span>Usage &amp; billing</div>
            <ul class="sv-dl">
                <li><span class="k">Transfer used</span><span class="v">{{ $bwUsedMb > 0 || $bwLimitMb > 0 ? $formatMb($bwUsedMb) : '—' }}@if($bwLimitMb > 0) of {{ $formatMb($bwLimitMb) }}@endif</span></li>
                @if($bwProrated)
                <li><span class="k">Allowance this month</span><span class="v">{{ $formatMb($bwLimitMb) }} <small>(prorated)</small></span></li>
                @endif
                @if($bwRemainingMb !== null)
                <li><span class="k">Transfer left</span><span class="v">{{ $formatMb((int) $bwRemainingMb) }}</span></li>
                @endif
                @if($billableGb > 0)
                <li><span class="k">Over the included transfer</span><span class="v">{{ $billableGb }} GB</span></li>
                @endif
                <li><span class="k">Plan allows</span><span class="v">{{ $specLine !== '' ? $specLine : '—' }}@if($planTransferGb > 0) · {{ $planTransferGb }} GB transfer @endif</span></li>
            </ul>
            <div class="vps-body">
                @if($bwPercent !== null)
                <div style="display:flex;justify-content:space-between;font-size:12px;color:var(--muted);margin-bottom:4px;"><span>Transfer this month</span><span>{{ $bwPercent }}%</span></div>
                <div style="height:8px;border-radius:99px;background:var(--border);overflow:hidden;">
                    <div style="height:100%;width:{{ $bwBar }}%;background:{{ $bwColor }};"></div>
                </div>
                @endif
                @if($bwWarn !== '')
                <p class="text-sm" style="margin:10px 0 0;color:{{ $bwColor }};font-weight:600;">{{ $bwWarn }}</p>
                @endif
                <p class="text-muted text-sm" style="margin:10px 0 0;">Transfer figures come from the last hourly poll, which also feeds billing; the stat tiles load live each time this page opens. A newly created server has no readings for about 15 minutes, so they wait until then. The API reports disk activity as an I/O rate, not space in use, so the plan's disk allowance is listed under Plan allows rather than drawn as a fill level. Swap I/O at 0 means the server is not using swap - the API reports swap activity, not how much swap is in use. A mid-month server gets a prorated transfer allowance.</p>
            </div>
        </div>
    </div>
</div>

<div class="vps-summary" aria-label="Usage summary"></div>

@else

{{-- One section, as its own page. --}}
@if($section === 'access')
<div class="sv-panel">
    <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(99,102,241,.13);color:#6366f1"><i class="ri-global-line"></i></span>Access &amp; DNS</div>

    {{-- Every address once: the address itself (copyable), its prefix/mask
         and its gateway. The synced IP list carries the interface details;
         the addresses recorded on the service fill the gaps. --}}
    <div class="vps-block">
        <div class="vps-block-title">Addresses &amp; network</div>
        <div class="vps-net">
            <div class="vps-net-h">Address</div>
            <div class="vps-net-h">Prefix / mask</div>
            <div class="vps-net-h">Gateway</div>
            @foreach($accessRows as $ip)
            <div class="vps-net-addr">
                <span class="vps-net-label">{{ $ip['label'] }}</span>
                <span class="sv-code">{{ $ip['address'] }}</span>
                <button type="button" class="btn btn-default btn-sm vps-copy" data-copy="{{ $ip['address'] }}" onclick="pnlcsCopy(this)" aria-label="Copy {{ $accessCopyLabel($ip['label']) }} address">Copy</button>
            </div>
            <div>
                @if(!empty($ip['prefix']))
                <span class="sv-code">/{{ (int) $ip['prefix'] }}</span>
                @elseif(!empty($ip['subnet_mask']))
                <span class="sv-code">{{ $ip['subnet_mask'] }}</span>
                @else
                <span class="text-muted">—</span>
                @endif
                @if(!empty($ip['subnet_mask']) && !empty($ip['prefix']))
                <small class="text-muted" style="display:block;margin-top:2px;">{{ $ip['subnet_mask'] }}</small>
                @endif
            </div>
            <div>
                @if(!empty($ip['gateway']))
                <span class="sv-code">gateway {{ $ip['gateway'] }}</span>
                @else
                <span class="text-muted">—</span>
                @endif
            </div>
            @endforeach
            @if($accessRows === [])
            <div class="vps-net-addr"><span class="sv-code">pending</span></div>
            <div><span class="text-muted">—</span></div>
            <div><span class="text-muted">—</span></div>
            @endif
        </div>
    </div>

    {{-- One command to get in, kept apart from the addresses. --}}
    @if($sshCommand !== '')
    <div class="vps-block">
        <div class="vps-block-title">SSH</div>
        <div class="vps-ssh">
            <span class="sv-code">{{ $sshCommand }}</span>
            <button type="button" class="btn btn-default btn-sm vps-copy" data-copy="{{ $sshCommand }}" onclick="pnlcsCopy(this)" aria-label="Copy SSH command">Copy</button>
        </div>
    </div>
    @endif

    {{-- Reverse DNS: one row per public address, with its current state. --}}
    @if(isset($actions['serverRdns']) && $ipRows !== [])
    <div class="vps-block">
        <div class="vps-block-title">Reverse DNS</div>
        @foreach($ipRows as $ip)
        @php($currentRdns = (string) ($ip['rdns'] ?? ''))
        <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverRdns']) }}" class="vps-rdns">
            @csrf
            <input type="hidden" name="address" value="{{ $ip['address'] }}">
            <span class="sv-code vps-rdns-addr">{{ $ip['address'] }}</span>
            <input type="text" name="rdns" value="{{ $isDefaultRdns($currentRdns) ? '' : $currentRdns }}" placeholder="hostname.example.com" class="form-control" aria-label="Reverse DNS for {{ $ip['address'] }}">
            <button type="submit" class="btn btn-default btn-sm">Save</button>
            @if($isDefaultRdns($currentRdns))
            <span class="vps-badge">default</span>
            @endif
        </form>
        @endforeach
        <p class="text-muted text-sm" style="margin:0;">Forward DNS must already point at the address. Leave the field empty to reset to the default.</p>
    </div>
    @endif
</div>
@endif

@if($section === 'controls')
<div class="sv-panel">
    <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(245,158,11,.14);color:#f59e0b"><i class="ri-settings-3-line"></i></span>Controls</div>
    <div class="vps-body">
        @if($canManage && $actions !== [])
        <div class="vps-actions">
            @if(isset($actions['serverBoot']))
            <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverBoot']) }}" onsubmit="return pnConfirm(event, @js($actions['serverBoot']['confirm']))">
                @csrf
                <button type="submit" class="btn btn-default btn-sm">Boot instance</button>
            </form>
            @endif
            @if(isset($actions['serverReboot']))
            <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverReboot']) }}" onsubmit="return pnConfirm(event, @js($actions['serverReboot']['confirm']))">
                @csrf
                <button type="submit" class="btn btn-default btn-sm">Reboot</button>
            </form>
            @endif
            @if(isset($actions['serverShutdown']))
            <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverShutdown']) }}" onsubmit="return pnConfirm(event, @js($actions['serverShutdown']['confirm']))">
                @csrf
                <button type="submit" class="btn btn-danger btn-sm">Shut down</button>
            </form>
            @endif
            @if(isset($actions['serverRefresh']))
            <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverRefresh']) }}">
                @csrf
                <button type="submit" class="btn btn-default btn-sm">Refresh status</button>
            </form>
            @endif
        </div>

        @if(isset($actions['serverRename']))
        <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverRename']) }}" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:10px;">
            @csrf
            <label for="server-hostname" class="text-muted text-sm" style="margin:0;">Hostname</label>
            <input id="server-hostname" type="text" name="new_hostname" value="{{ $hostname }}" maxlength="64" class="form-control" style="max-width:260px;" required>
            <button type="submit" class="btn btn-default btn-sm">Save</button>
        </form>
        @endif

        @if(isset($actions['serverPassword']))
        <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverPassword']) }}" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
            @csrf
            <input type="password" name="new_password" minlength="10" autocomplete="new-password" placeholder="New root password" class="form-control" style="max-width:220px;" required>
            <input type="password" name="new_password_confirmation" minlength="10" autocomplete="new-password" placeholder="Repeat password" class="form-control" style="max-width:220px;" required>
            <button type="submit" class="btn btn-default btn-sm">Reset root password</button>
        </form>
        @endif
        @else
        <p class="text-muted text-sm" style="margin:0;">Management actions are available while the service is active.</p>
        @endif

        <p class="text-muted text-sm" style="margin:12px 0 0;">The instance keeps billing while it is powered off.</p>
    </div>
</div>
@endif

@if($section === 'snapshots')
<div class="sv-panel">
    <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(100,116,139,.14);color:#64748b"><i class="ri-archive-2-line"></i></span>Snapshots</div>
    @php($backupItems = (array) ($snapshotInfo['items'] ?? []))
    @if(!empty($snapshotInfo['in_progress']))
    <ul class="sv-dl">
        <li><span class="k">In progress</span><span class="v">A backup or snapshot is being written - actions wait until it finishes.</span></li>
    </ul>
    @endif
    @if($backupItems !== [])
    <ul class="sv-dl">
        @foreach($backupItems as $item)
        <li>
            <span class="k">
                {{ ($item['type'] ?? '') === 'manual' ? 'Manual snapshot' : 'Automatic backup' }}
                @if(!empty($item['label']))<small style="color:var(--muted);">· {{ $item['label'] }}</small>@endif
            </span>
            <span class="v">
                {{ !empty($item['created']) ? \Illuminate\Support\Carbon::parse($item['created'])->format('Y-m-d H:i') : '' }}
                @unless(!empty($item['available']))
                <small style="color:var(--muted);">not restorable</small>
                @endunless
            </span>
        </li>
        @endforeach
    </ul>
    @else
    <ul class="sv-dl">
        <li><span class="k">Backups on file</span><span class="v">None yet</span></li>
    </ul>
    @endif
    <div class="vps-body">
        @if($canManage && $actions !== [])
        @if(isset($actions['serverSnapshot']))
        <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverSnapshot']) }}" onsubmit="return pnConfirm(event, @js($actions['serverSnapshot']['confirm']))" style="margin-bottom:10px;">
            @csrf
            <button type="submit" class="btn btn-default btn-sm">Take snapshot</button>
        </form>
        @endif

        @php($restorable = array_values(array_filter($backupItems, fn ($item) => !empty($item['available']))))
        @if(isset($actions['serverRestore']) && $restorable !== [])
        <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverRestore']) }}" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
            @csrf
            <span class="text-muted text-sm" style="flex-basis:100%;">Restore a backup over the disk. Everything written since it was taken is lost.</span>
            <select name="backup_id" class="form-control" style="max-width:260px;" aria-label="Backup to restore">
                @foreach($restorable as $item)
                <option value="{{ (int) $item['id'] }}">{{ ($item['type'] ?? '') === 'manual' ? 'Manual snapshot' : 'Automatic backup' }} · {{ !empty($item['created']) ? \Illuminate\Support\Carbon::parse($item['created'])->format('Y-m-d H:i') : '' }}</option>
                @endforeach
            </select>
            <input type="text" name="confirm" placeholder="Type {{ $confirmWord }} to confirm" class="form-control" style="max-width:260px;" required>
            <button type="submit" class="btn btn-danger btn-sm">Restore backup</button>
        </form>
        @endif
        @endif

        <p class="text-muted text-sm" style="margin:10px 0 0;">One manual snapshot is kept per instance; a new one replaces the previous. Automatic backups (when enabled on the plan) appear here too.</p>
    </div>
</div>
@endif

@if($section === 'reinstall')
<div class="sv-panel">
    <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(239,68,68,.12);color:#ef4444"><i class="ri-fire-line"></i></span>Reinstall</div>
    <div class="vps-body">
        @if($canManage && isset($actions['serverRebuild']))
        <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverRebuild']) }}" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
            @csrf
            <span class="text-muted text-sm" style="flex-basis:100%;">Erase the disk and install the image again. This cannot be undone.</span>
            @if($images !== [])
            {{-- One card per OS family: the row picks the family and holds
                 its version dropdown. Only the active family is enabled, so
                 one image is submitted. --}}
            <div class="vps-os-picker" data-os-picker>
                @foreach($imageGroups as $key => $group)
                <div class="vps-os-card" data-os-card="{{ $key }}" @if($key === $activeFamily) data-active="true" @endif>
                    <button type="button" class="vps-os" data-os="{{ $key }}" aria-pressed="{{ $key === $activeFamily ? 'true' : 'false' }}">
                        <span class="vps-os-dot" aria-hidden="true"></span>
                        @php($osLogo = $osLogos[$key] ?? null)
                        <span class="vps-os-icon" aria-hidden="true" @if($osLogo) style="color:{{ $osLogo['color'] }}" @endif>
                            @if($osLogo)
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor" aria-hidden="true"><path d="{{ $osLogo['path'] }}"/></svg>
                            @elseif($key === 'custom images')
                            <i class="ri-hard-drive-2-line"></i>
                            @else
                            {{ mb_substr($group['label'], 0, 1) }}
                            @endif
                        </span>
                        <span class="vps-os-name">{{ $group['label'] }}</span>
                    </button>
                    <select name="image" class="form-control vps-os-versions" data-os-versions="{{ $key }}" aria-label="{{ $group['label'] }} version" @disabled($key !== $activeFamily)>
                        @foreach($group['versions'] as $imageToken => $versionLabel)
                        <option value="{{ $imageToken }}" @selected($currentImageToken === (string) $imageToken)>{{ $versionLabel !== '' ? $versionLabel : $group['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                @endforeach
            </div>
            @endif
            <input type="password" name="new_password" minlength="10" autocomplete="new-password" placeholder="New root password (blank = generated + emailed)" class="form-control" style="max-width:320px;">
            <input type="text" name="confirm" placeholder="Type {{ $confirmWord }} to confirm" class="form-control" style="max-width:260px;" required>
            <button type="submit" class="btn btn-danger btn-sm">Reinstall server</button>
        </form>
        @else
        <p class="text-muted text-sm" style="margin:0;">Actions are available while the service is active.</p>
        @endif
    </div>
</div>
@endif

@if($section === 'activity')
<div class="sv-panel">
    <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(139,92,246,.13);color:#8b5cf6"><i class="ri-history-line"></i></span>Recent activity</div>
    <ul class="sv-dl">
        @forelse($activity as $event)
        <li>
            <span class="k">{{ !empty($event['created']) ? \Illuminate\Support\Carbon::parse($event['created'])->diffForHumans() : '' }}</span>
            <span class="v">{{ $event['action'] }}@if(($event['status'] ?? '') !== '' && $event['status'] !== 'Finished') <small style="color:var(--muted);font-weight:600;">· {{ $event['status'] }}</small>@endif</span>
        </li>
        @empty
        <li><span class="k">Recent activity</span><span class="v">Nothing recorded yet - it is refreshed hourly</span></li>
        @endforelse
    </ul>
</div>
@endif

@endif
</div>

<script>
function pnlcsCopy(button) {
    var text = button.getAttribute('data-copy') || '';
    function done(ok) {
        button.textContent = ok ? 'Copied' : 'Copy failed';
        setTimeout(function () { button.textContent = 'Copy'; }, 1500);
    }
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); });
        return;
    }
    var field = document.createElement('textarea');
    field.value = text;
    document.body.appendChild(field);
    field.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    document.body.removeChild(field);
    done(ok);
}
// The transfer metric and stat tiles are PNLCS's own blocks; fold them into
// the panel's summary row. No-op on sub-pages (no summary) or if their ids
// change - the core layout then stays as it is.
(function () {
    var summary = document.querySelector('#vps-panel .vps-summary');
    if (!summary) { return; }
    ['m-capacity', 'm-counters'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) { summary.appendChild(el); }
    });
})();
// Reinstall: the OS-type cloud drives one version select per family.
document.querySelectorAll('[data-os-picker]').forEach(function (picker) {
    var buttons = picker.querySelectorAll('[data-os]');
    var selects = picker.querySelectorAll('[data-os-versions]');
    var cards = picker.querySelectorAll('[data-os-card]');
    function activate(key) {
        buttons.forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-os') === key ? 'true' : 'false'); });
        cards.forEach(function (c) { c.setAttribute('data-active', c.getAttribute('data-os-card') === key ? 'true' : 'false'); });
        selects.forEach(function (s) {
            s.disabled = s.getAttribute('data-os-versions') !== key;
        });
    }
    buttons.forEach(function (b) {
        b.addEventListener('click', function () { activate(b.getAttribute('data-os')); });
    });
});
</script>