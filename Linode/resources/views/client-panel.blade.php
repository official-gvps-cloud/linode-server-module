{{-- The customer's instance: a tabbed server dashboard in PNLCS's own
     client-page design (the sv-* classes the service page defines), so it
     sits in the page like the Panelica hosting panels do. --}}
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
    $rescueMode = !empty($data['linode_rescue_mode']);

    $brand = trim((string) ($brand ?? '')) ?: 'Cloud VPS';
    $regions = (array) ($regions ?? []);
    $images = (array) ($images ?? []);
    $osLogos = (array) ($osLogos ?? []);
    $activity = (array) ($activity ?? []);
    $snapshotInfo = (array) ($snapshotInfo ?? []);
    $stats = (array) ($stats ?? []);
    $statsPoints = (int) ($stats['points'] ?? 0);
    $addons = (array) ($addons ?? ['backups' => false, 'private_ipv4' => false]);
    $bandwidth = is_array($bandwidth ?? null) ? $bandwidth : null;

    // Tabs are whole pages of their own: the service page reloads with
    // ?vps_section=<key> and only that tab is drawn. The web console posts to
    // its own module route; the other sections stay query-string pages so
    // they need no route each. The old section names stay as aliases so
    // existing links keep working.
    $tabs = [
        'overview' => 'Overview',
        'console' => 'Web console',
        'access' => 'Access & DNS',
        'snapshots' => 'Snapshots & Backups',
        'activity' => 'Recent activity',
        'settings' => 'Settings',
    ];
    $tabAliases = ['controls' => 'settings', 'reinstall' => 'settings', 'backups' => 'snapshots'];
    $requested = strtolower(trim((string) request()->input('vps_section', '')));
    $requested = $tabAliases[$requested] ?? $requested;
    $activeTab = array_key_exists($requested, $tabs) ? $requested : 'overview';
    $panelUrl = fn (string $key = 'overview') => route('client.services.show', $service)
        .($key === 'overview' ? '' : '?vps_section='.$key).'#vps-tabs';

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

    // The transfer allowance and usage in bytes. The stored usage poll is the
    // authoritative reading (the same number the live usage endpoint returns),
    // so the values here and in the summary tile never round differently.
    // Services without a stored row fall back to the legacy MB columns.
    $bwUsedBytes = null;
    $bwLimitBytes = null;
    if ($bandwidth !== null && array_key_exists('used', $bandwidth) && $bandwidth['used'] !== null) {
        $bwUsedBytes = max(0, (int) $bandwidth['used']);
        $bwLimitBytes = ($bandwidth['limit'] ?? null) !== null ? max(0, (int) $bandwidth['limit']) : null;
    } else {
        $bwUsedMb = (int) ($service->bw_usage ?? 0);
        $bwLimitMb = (int) ($service->bw_limit ?? 0);
        if ($bwUsedMb > 0 || $bwLimitMb > 0) {
            $bwUsedBytes = $bwUsedMb * 1048576;
            $bwLimitBytes = $bwLimitMb > 0 ? $bwLimitMb * 1048576 : null;
        }
    }

    // One shared byte formatter, KB up to PB: every 1024 units changes the
    // unit, two decimals at most, the same integer rounding the panel's
    // JavaScript uses so both render identically. 0 is "0 KB", not "0 B".
    $formatBytes = function (?int $bytes): string {
        if ($bytes === null) {
            return '—';
        }
        $units = ['KB', 'MB', 'GB', 'TB', 'PB'];
        $value = max(0, $bytes) / 1024;
        $index = 0;
        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            $index++;
        }
        $hundredths = (int) floor($value * 100 + 0.5);
        if ($hundredths <= 0) {
            return '0 KB';
        }
        $whole = intdiv($hundredths, 100);
        $fraction = $hundredths % 100;
        $number = (string) $whole;
        if ($fraction > 0) {
            $number .= '.'.rtrim(str_pad((string) $fraction, 2, '0', STR_PAD_LEFT), '0');
        }

        return $number.' '.$units[$index];
    };

    $bwUsedText = $bwUsedBytes !== null ? $formatBytes($bwUsedBytes) : '—';
    $bwLimitText = $bwLimitBytes !== null && $bwLimitBytes > 0 ? $formatBytes($bwLimitBytes) : '';
    $bwPercent = ($bwUsedBytes !== null && $bwLimitBytes !== null && $bwLimitBytes > 0)
        ? (int) round($bwUsedBytes / $bwLimitBytes * 100)
        : null;
    $bwBar = $bwPercent === null ? 0 : min(100, $bwPercent);
    $bwRemainingBytes = ($bwUsedBytes !== null && $bwLimitBytes !== null) ? max(0, $bwLimitBytes - $bwUsedBytes) : null;
    $bwProrated = $bwLimitBytes !== null && $bwLimitBytes > 0 && $planTransferGb > 0 && $bwLimitBytes < $planTransferGb * 1073741824;
    $bwColor = $bwPercent !== null && $bwPercent >= 90 ? '#dc2626' : (($bwPercent !== null && $bwPercent >= 80) ? '#d97706' : '#2563eb');
    $bwWarn = '';
    if ($bwPercent !== null) {
        if ($bwPercent >= 100) {
            $bwWarn = 'You have used your full monthly transfer allowance. Further transfer is charged at the overage rate.';
        } elseif ($bwPercent >= 90) {
            $bwWarn = 'You are at '.$bwPercent.'% of your transfer allowance - only '.$formatBytes($bwRemainingBytes).' left.';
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

    // The 24-hour usage graphs, drawn from the last cached stats reading.
    $sparkline = function (array $values, string $color): string {
        $values = array_values(array_filter(array_map('floatval', $values), fn ($value) => is_finite($value)));
        $count = count($values);
        if ($count < 2) {
            return '';
        }
        $max = max($values);
        if ($max <= 0) {
            $max = 1.0;
        }
        $width = 240;
        $height = 44;
        $pad = 3.0;
        $points = [];
        foreach ($values as $index => $value) {
            $x = $pad + ($index / ($count - 1)) * ($width - 2 * $pad);
            $y = $height - $pad - ($value / $max) * ($height - 2 * $pad);
            $points[] = round($x, 1).','.round($y, 1);
        }

        return '<svg class="vps-spark" viewBox="0 0 '.$width.' '.$height.'" preserveAspectRatio="none" aria-hidden="true">'
            .'<polyline fill="none" stroke="'.$color.'" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" points="'
            .htmlspecialchars(implode(' ', $points), ENT_QUOTES, 'UTF-8').'"/></svg>';
    };
    $graphs = [];
    if ($statsPoints > 0) {
        $series = [
            ['title' => 'CPU usage', 'unit' => '%', 'values' => (array) ($stats['cpu'] ?? []), 'color' => '#6366f1'],
            ['title' => 'Network in', 'unit' => 'Mbit/s', 'values' => (array) ($stats['net_in'] ?? []), 'color' => '#0ea5e9'],
            ['title' => 'Network out', 'unit' => 'Mbit/s', 'values' => (array) ($stats['net_out'] ?? []), 'color' => '#10b981'],
            ['title' => 'Disk I/O', 'unit' => 'blocks/s', 'values' => (array) ($stats['io'] ?? []), 'color' => '#f59e0b'],
        ];
        foreach ($series as $line) {
            if ($line['values'] === []) {
                continue;
            }
            $last = end($line['values']);
            $graphs[] = [
                'title' => $line['title'],
                'value' => is_numeric($last) ? number_format((float) $last, 1).' '.$line['unit'] : '',
                'svg' => $sparkline($line['values'], $line['color']),
            ];
        }
    }

    $backupItems = (array) ($snapshotInfo['items'] ?? []);
    $restorable = array_values(array_filter($backupItems, fn ($item) => !empty($item['available'])));
    $backupsEnabled = array_key_exists('linode_backups_enabled', $data)
        ? (bool) $data['linode_backups_enabled']
        : !empty($addons['backups']);
    $backupsDisabled = array_key_exists('linode_backups_enabled', $data) && empty($data['linode_backups_enabled']);
@endphp

<style>
    #m-capacity,
    #m-counters{display:none!important}
    /* Every service-panel button uses the same compact cloud size. */
    .cz-client #vps-panel .btn,
    .cz-client #vps-panel a.btn,
    .cz-client #vps-panel button.btn{box-sizing:border-box!important;align-self:center!important;min-height:34px!important;height:auto!important;padding:6px 12px!important;border-radius:7px!important;font-size:12.5px!important;line-height:1.3!important;font-weight:600!important}
    .cz-client #vps-panel .btn.vps-copy{min-height:28px!important;padding:3px 10px!important;border-radius:6px!important;font-size:12px!important;line-height:1.25!important}
    .vps-cloud-head{overflow:hidden}
    .vps-cloud-top{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,420px);gap:20px;align-items:center;padding:16px 20px}
    .vps-cloud-intro{min-width:0}
    .vps-cloud-head .sv-ph.vps-ph{padding:0;margin:0;border:0;min-width:0;flex-wrap:wrap}
    .vps-cloud-title-wrap{display:flex;flex-direction:column;gap:2px;min-width:0}
    .vps-cloud-kind{font-size:11px;line-height:1.3;font-weight:800;letter-spacing:.5px;text-transform:uppercase;color:var(--muted)}
    .vps-cloud-title{margin:0;color:var(--text);font-size:20px;line-height:1.25;font-weight:800;overflow-wrap:anywhere}
    .vps-cloud-head .badge{margin-left:auto;flex:0 0 auto}
    .vps-cloud-subtitle{display:flex;flex-wrap:wrap;gap:4px 7px;margin:7px 0 0 40px;color:var(--muted);font-size:12px;line-height:1.45}
    .vps-cloud-subtitle span+span:before{content:"·";margin-right:7px;color:var(--muted)}
    .vps-cloud-actions{display:flex;justify-content:flex-end;min-width:0}
    .vps-summary{display:none!important}
    .vps-facts{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));padding:0 20px 16px}
    .vps-fact{min-width:0;padding:10px 12px;border-top:1px solid var(--border)}
    .vps-fact:not(:nth-child(4n+1)){border-left:1px solid var(--border)}
    .vps-fact-label{display:block;margin:0 0 3px;color:var(--muted);font-size:10px;font-weight:800;letter-spacing:.45px;text-transform:uppercase}
    .vps-fact-value{display:block;min-width:0;color:var(--text);font-size:12.5px;font-weight:650;overflow-wrap:anywhere}
    .vps-cloud-grid{grid-column:1/-1;display:grid;grid-template-columns:minmax(0,1.35fr) minmax(0,1fr);gap:16px;min-width:0}
    .vps-cloud-grid>.sv-panel{min-width:0}
    /* Tabs */
    .cz-client #vps-panel .vps-tabs{display:flex;flex-wrap:wrap;align-items:flex-end;gap:0 4px;max-width:100%;margin:0 0 16px;border-bottom:1px solid var(--border)}
    .cz-client #vps-panel .vps-tab{display:inline-flex;align-items:center;justify-content:center;height:32px;min-height:32px;box-sizing:border-box;margin-bottom:-1px;padding:4px 10px;border:0;border-bottom:2px solid transparent;border-radius:7px 7px 0 0;font-size:12px;line-height:20px;font-weight:600;color:var(--muted);text-decoration:none;white-space:nowrap;background:transparent}
    .cz-client #vps-panel .vps-tab:hover{color:var(--text);background:var(--bg);border-bottom-color:transparent}
    .cz-client #vps-panel .vps-tab.is-active{border-bottom-color:var(--primary);color:var(--primary);font-weight:700;background:transparent}
    .cz-client #vps-panel .vps-tab.is-active:hover{border-bottom-color:var(--primary);color:var(--primary);background:transparent}
    .vps-rdns{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:8px}
    .vps-rdns .sv-code{flex:0 1 auto;min-width:0;max-width:100%;overflow-wrap:anywhere}
    .vps-rdns .form-control{flex:1 1 140px;min-width:120px;width:auto}
    .vps-body{padding:14px 20px 16px}
    .vps-body .form-control{width:auto}
    .vps-body .btn{flex:0 1 auto}
    .vps-actions{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;width:min(100%,420px)}
    .vps-actions > form,.vps-actions > a{display:flex;margin:0;min-width:0}
    .vps-actions > :last-child:nth-child(odd){grid-column:1/-1}
    .vps-actions .btn{display:flex;flex:1 1 auto;align-items:center;justify-content:center;width:100%;height:100%;min-height:36px;min-width:0;box-sizing:border-box;white-space:nowrap;text-align:center}
    /* Subpages render one bare card per tab; the core stacks its own
       cards after it with no spacing, so the card carries the page's gap. */
    #vps-panel:not([data-vps-active="overview"]) > .sv-panel{margin-bottom:22px}
    #vps-panel .vps-back{display:inline-flex;align-items:center;gap:6px;margin-bottom:10px;color:var(--muted)}
    #vps-panel .vps-back:hover{color:var(--primary)}
    #vps-panel > a.vps-back.btn-default{height:32px!important;min-height:32px!important;box-sizing:border-box!important;padding:5px 10px!important;border:1px solid var(--border)!important;border-radius:8px!important;background:transparent!important;color:var(--muted)!important;font-size:12.5px!important;line-height:20px!important;font-weight:600!important;box-shadow:none!important}
    #vps-panel > a.vps-back.btn-default:hover{background:var(--card)!important;color:var(--primary)!important;border-color:var(--border)!important}
    .vps-chip{width:30px;height:30px;border-radius:9px;display:inline-flex;align-items:center;justify-content:center;font-size:15px;flex:0 0 auto}
    .vps-ph{display:flex;align-items:center;gap:10px}
    /* Access & DNS: labelled blocks, a real column layout for the interface
       details, and copy buttons beside each address. */
    .vps-block{padding:14px 20px 12px;border-top:1px solid var(--border)}
    .sv-ph + .vps-block,.vps-block:first-child{border-top:none}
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
    .vps-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .vps-check{display:inline-flex;align-items:center;gap:6px;font-size:12.5px;color:var(--muted);font-weight:600}
    /* Transfer meter */
    .vps-meter{display:flex;justify-content:space-between;font-size:12px;color:var(--muted);margin:0 0 4px}
    .vps-meter-bar{height:8px;border-radius:99px;background:var(--border);overflow:hidden}
    .vps-meter-fill{height:100%;transition:width .4s ease}
    .vps-bw-warn{margin:10px 0 0;font-weight:600;font-size:13px}
    /* 24-hour usage graphs */
    .vps-graphs{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;padding:14px 20px 16px}
    .vps-graph{border:1px solid var(--border);border-radius:12px;padding:10px 12px;min-width:0}
    .vps-graph-head{display:flex;justify-content:space-between;gap:8px;font-size:11px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px}
    .vps-spark{display:block;width:100%;height:44px}
    .vps-graph-empty{font-size:12px;color:var(--muted)}
    /* Console */
    .vps-term{background:#0b1220;color:#e2e8f0;border-radius:12px;padding:12px 14px;font-family:ui-monospace,Menlo,monospace;font-size:12.5px;line-height:1.5;display:flex;flex-direction:column;gap:8px;min-height:190px}
    .vps-term-out{flex:1;overflow:auto;max-height:340px;display:flex;flex-direction:column;gap:2px}
    .vps-term-line{white-space:pre-wrap;overflow-wrap:anywhere}
    .vps-term-muted{color:#94a3b8}
    .vps-term-error{color:#fca5a5}
    .vps-term-cmd{color:#93c5fd}
    .vps-term-form{display:flex;align-items:center;gap:8px;border-top:1px solid rgba(148,163,184,.25);padding-top:8px}
    .vps-term-hostkey{display:flex;flex-direction:column;gap:6px;padding:8px 10px;border:1px solid rgba(245,158,11,.45);border-radius:8px;background:rgba(245,158,11,.08)}
    .vps-term-hostkey[hidden]{display:none}
    #vps-panel .vps-term-hostkey .btn{display:inline-flex!important;align-items:center!important;justify-content:center!important;width:auto!important;height:30px!important;min-height:30px!important;box-sizing:border-box!important;align-self:flex-start!important;padding:4px 12px!important;border-radius:7px!important;font-size:12.5px!important;line-height:19px!important;font-weight:600!important;box-shadow:none!important}
    .vps-term-hostkey .vps-term-hostkey-fp{overflow-wrap:anywhere}
    #vps-panel .vps-term-form > .btn-default{display:inline-flex!important;align-items:center!important;justify-content:center!important;width:auto!important;height:33px!important;min-height:33px!important;box-sizing:border-box!important;flex:0 0 auto!important;padding:6px 12px!important;border-radius:7px!important;font-size:12.5px!important;line-height:19px!important;font-weight:600!important;box-shadow:none!important}
    .vps-term-prompt{color:#4ade80;flex:0 0 auto}
    .vps-term-input{flex:1;min-width:0;background:transparent;border:0;outline:0;color:inherit;font:inherit;padding:2px 0}
    .vps-term-input::placeholder{color:#64748b}
    .vps-rescue-banner{display:flex;flex-wrap:wrap;align-items:center;gap:10px 16px;margin:0 0 16px;padding:12px 14px;border:1px solid rgba(245,158,11,.45);border-radius:12px;background:rgba(245,158,11,.10);color:var(--text)}
    .vps-rescue-copy{display:flex;flex-direction:column;gap:2px;min-width:0;flex:1 1 280px}
    .vps-rescue-copy strong{font-size:13px;color:var(--text)}
    .vps-rescue-copy span{font-size:12.5px;line-height:1.45;color:var(--muted)}
    .vps-rescue-banner form{margin:0}
    .vps-rescue-console{padding:14px 16px;border:1px solid rgba(245,158,11,.45);border-radius:12px;background:rgba(245,158,11,.08)}
    .vps-rescue-console strong{display:block;margin:0 0 4px;font-size:13px;color:var(--text)}
    .vps-rescue-console p{margin:0;color:var(--muted);font-size:12.5px;line-height:1.5}
    .vps-rescue-console p + p{margin-top:6px}
    .vps-rescue-console a{color:var(--primary);text-decoration:underline}
    .vps-rescue-card{display:flex;flex-direction:column;gap:10px;margin-top:8px;padding:14px 16px;border:1px solid rgba(245,158,11,.45);border-radius:12px;background:rgba(245,158,11,.08)}
    .vps-rescue-top{display:flex;flex-wrap:wrap;align-items:center;gap:10px 14px}
    .vps-rescue-icon{width:32px;height:32px;flex:0 0 auto;display:inline-flex;align-items:center;justify-content:center;border-radius:9px;background:rgba(245,158,11,.18);color:#d97706;font-size:16px}
    .vps-rescue-card .vps-rescue-copy{display:flex;flex-direction:column;gap:2px;flex:1 1 260px}
    .vps-rescue-card .vps-rescue-copy strong{font-size:13px;color:var(--text)}
    .vps-rescue-card .vps-rescue-copy span{font-size:12.5px;line-height:1.45;color:var(--muted)}
    .vps-rescue-card form{margin:0}
    .vps-rescue-card .btn{white-space:nowrap}
    .vps-rescue-note{margin:0;color:var(--muted);font-size:12.5px;line-height:1.5}
    .vps-rescue-ssh{display:flex;align-items:flex-start;gap:10px;padding-top:10px;border-top:1px solid rgba(245,158,11,.28)}
    .vps-rescue-ssh-icon{width:26px;height:26px;flex:0 0 auto;display:inline-flex;align-items:center;justify-content:center;border-radius:8px;background:rgba(148,163,184,.14);color:var(--muted);font-size:14px}
    .vps-rescue-ssh p{margin:0;color:var(--muted);font-size:12.5px;line-height:1.5}
    .vps-rescue-ssh a{color:var(--primary);font-weight:700;text-decoration:underline}
    /* Billing rows moved from the core details list into the service hero. */
    .sv-hero .vps-hero-billing{display:flex;flex-wrap:wrap;align-items:center;gap:8px 14px;margin-left:auto}
    .sv-hero .vps-hero-billing ul{display:flex;flex-wrap:wrap;align-items:center;gap:8px 14px;list-style:none;margin:0;padding:0}
    .sv-hero .vps-hero-billing li{display:flex;align-items:center;gap:7px;margin:0;padding:0;border:0;color:#fff;font-size:12.5px}
    .sv-hero .vps-hero-billing .k{color:rgba(255,255,255,.72);font-size:10.5px;font-weight:800;letter-spacing:.45px;text-transform:uppercase}
    .sv-hero .vps-hero-billing .v{display:inline-flex;align-items:center;gap:7px;color:#fff;font-weight:700;font-size:12.5px}
    .sv-hero .vps-hero-billing form{display:inline-flex;margin:0}
    .sv-hero .vps-hero-billing .btn{display:inline-flex!important;align-items:center!important;justify-content:center!important;min-height:28px!important;height:28px!important;padding:3px 10px!important;border:1px solid rgba(255,255,255,.32)!important;border-radius:7px!important;background:rgba(255,255,255,.14)!important;color:#fff!important;font-size:12px!important;font-weight:600!important;line-height:1.2!important;box-shadow:none!important;white-space:nowrap!important}
    .sv-hero .vps-hero-billing .btn:hover{background:rgba(255,255,255,.24)!important;border-color:rgba(255,255,255,.5)!important;color:#fff!important}
    .sv-hero .vps-hero-billing .sv-toggle{display:inline-flex!important;align-items:center!important;gap:6px!important;min-height:28px!important;height:28px!important;padding:3px 10px!important;border:1px solid rgba(255,255,255,.30)!important;border-radius:999px!important;background:rgba(255,255,255,.10)!important;color:#fff!important;font-size:12px!important;font-weight:700!important;line-height:1.2!important;cursor:pointer!important}
    .sv-hero .vps-hero-billing .sv-toggle:hover{background:rgba(255,255,255,.2)!important}
    .sv-hero .vps-hero-billing .sv-toggle[style*="10b981"]{background:rgba(74,222,128,.16)!important;border-color:rgba(74,222,128,.55)!important;color:#dcfce7!important}
    .sv-hero .vps-hero-billing .sv-toggle > span{flex:0 0 auto;background:rgba(255,255,255,.55)!important}
    .sv-hero .vps-hero-billing .sv-toggle[style*="10b981"] > span{background:#4ade80!important}
    @media (max-width: 700px){.sv-hero .vps-hero-billing{margin-left:0;width:100%}}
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
    @media (max-width: 900px){
        .vps-cloud-top{grid-template-columns:minmax(0,1fr);gap:14px}
        .vps-cloud-actions{justify-content:flex-start}
        .vps-cloud-grid{grid-template-columns:minmax(0,1fr)}
        .vps-facts{grid-template-columns:repeat(2,minmax(0,1fr))}
        .vps-fact:not(:nth-child(4n+1)){border-left:0}
        .vps-fact:not(:nth-child(2n+1)){border-left:1px solid var(--border)}
    }
    @media (max-width: 700px){.vps-net{grid-template-columns:1fr}.vps-net-h{display:none}}
    @media (max-width: 520px){
        .vps-cloud-top{padding:14px}
        .vps-facts{padding:0 14px 12px}
        .vps-fact{padding:9px 8px}
        .vps-cloud-subtitle{margin-left:0}
        .vps-actions{width:100%}
        .vps-actions .btn{white-space:normal}
        .vps-rescue-top form{flex:1 1 100%}
        .vps-rescue-top form .btn{width:100%;justify-content:center}
    }
</style>

<div id="vps-panel" data-vps-active="{{ $activeTab }}" data-vps-url="{{ route('client.services.show', $service) }}">

@if($activeTab !== 'overview')
<a href="{{ $panelUrl('overview') }}" class="btn btn-default btn-sm vps-back">&larr; Back to server</a>
@endif

<nav id="vps-tabs" class="vps-tabs" aria-label="Server sections">
    @foreach($tabs as $key => $label)
    <a href="{{ $panelUrl($key) }}" class="vps-tab @if($key === $activeTab) is-active @endif" data-vps-tab="{{ $key }}" @if($key === $activeTab) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>

@if($rescueMode)
<div class="vps-rescue-banner" role="status">
    <div class="vps-rescue-copy">
        <strong>Rescue mode is active</strong>
        <span>This server is booted into the recovery environment instead of your installed system. The web console and normal SSH login are unavailable until it returns to normal. Reboot normally to exit rescue mode; your disks stay intact.</span>
    </div>
    @if($canManage && isset($actions['serverReboot']))
    <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverReboot']) }}" onsubmit="return pnConfirm(event, @js($actions['serverReboot']['confirm']))">
        @csrf
        <button type="submit" class="btn btn-default btn-sm">Reboot to normal system</button>
    </form>
    @endif
</div>
@endif

@if($activeTab === 'overview')

<div class="sv-panel vps-cloud-head">
    <div class="vps-cloud-top">
        <div class="vps-cloud-intro">
            <div class="sv-ph vps-ph">
                <span class="vps-chip" style="background:rgba(59,130,246,.14);color:#3b82f6"><i class="ri-server-line"></i></span>
                <span class="vps-cloud-title-wrap">
                    <span class="vps-cloud-kind">{{ $brand }} server</span>
                    <h1 class="vps-cloud-title">{{ $hostname !== '' ? $hostname : $brand.' server' }}</h1>
                </span>
                <span class="badge {{ $badge }}">{{ $statusLabel }}</span>
            </div>
            <p class="vps-cloud-subtitle">
                <span>{{ $regionLabel !== '' ? $regionLabel : 'Region pending' }}</span>
                @if($imageLabel !== '')<span>{{ $imageLabel }}</span>@endif
                @if($specLine !== '')<span>{{ $specLine }}</span>@endif
            </p>
        </div>
        @if($canManage && ($actions !== []))
        <div class="vps-cloud-actions">
            <div class="vps-actions">
                @if(isset($actions['serverBoot']))
                <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverBoot']) }}" onsubmit="return pnConfirm(event, @js($actions['serverBoot']['confirm']))">
                    @csrf
                    <button type="submit" class="btn btn-default btn-sm">{{ $actions['serverBoot']['label'] }}</button>
                </form>
                @endif
                @if(isset($actions['serverReboot']))
                <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverReboot']) }}" onsubmit="return pnConfirm(event, @js($actions['serverReboot']['confirm']))">
                    @csrf
                    <button type="submit" class="btn btn-default btn-sm">{{ $actions['serverReboot']['label'] }}</button>
                </form>
                @endif
                @if(isset($actions['serverShutdown']))
                <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverShutdown']) }}" onsubmit="return pnConfirm(event, @js($actions['serverShutdown']['confirm']))">
                    @csrf
                    <button type="submit" class="btn btn-danger btn-sm">{{ $actions['serverShutdown']['label'] }}</button>
                </form>
                @endif
                @if(isset($actions['serverRefresh']))
                <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverRefresh']) }}">
                    @csrf
                    <button type="submit" class="btn btn-default btn-sm">{{ $actions['serverRefresh']['label'] }}</button>
                </form>
                @endif
                @if(isset($actions['serverPassword']))
                <a href="{{ route('client.services.show', $service) }}?vps_section=settings#vps-password" class="btn btn-default btn-sm vps-password-shortcut">Reset root password</a>
                @endif
            </div>
        </div>
        @endif
    </div>

    <div class="vps-facts">
        <div class="vps-fact"><span class="vps-fact-label">Hostname</span><span class="vps-fact-value">{{ $hostname !== '' ? $hostname : '#'.$id }}</span></div>
        <div class="vps-fact"><span class="vps-fact-label">Instance ID</span><span class="vps-fact-value"><span class="sv-code">{{ $id }}</span></span></div>
        <div class="vps-fact"><span class="vps-fact-label">Username</span><span class="vps-fact-value"><span class="sv-code">{{ $service->username ?: 'root' }}</span></span></div>
        <div class="vps-fact"><span class="vps-fact-label">Region</span><span class="vps-fact-value">{{ $regionLabel !== '' ? $regionLabel : '—' }}</span></div>
        <div class="vps-fact"><span class="vps-fact-label">Image</span><span class="vps-fact-value">{{ $imageLabel !== '' ? $imageLabel : '—' }}</span></div>
        @if($specLine !== '')
        <div class="vps-fact"><span class="vps-fact-label">Specs</span><span class="vps-fact-value">{{ $specLine }}</span></div>
        @endif
        @if($planTransferGb > 0)
        <div class="vps-fact"><span class="vps-fact-label">Transfer included</span><span class="vps-fact-value">{{ $planTransferGb }} GB / month</span></div>
        @endif
        @if(!empty($data['linode_created_at']))
        <div class="vps-fact"><span class="vps-fact-label">Created</span><span class="vps-fact-value">{{ \Illuminate\Support\Carbon::parse($data['linode_created_at'])->format(config('app.date_format', 'Y-m-d') ?: 'Y-m-d') }}</span></div>
        @endif
    </div>
</div>

<div class="vps-summary" aria-label="Usage summary"></div>

@if($graphs !== [])
<div class="sv-panel">
    <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(14,165,233,.14);color:#0ea5e9"><i class="ri-line-chart-line"></i></span>Resource activity</div>
    <div class="vps-graphs">
        @foreach($graphs as $graph)
        <div class="vps-graph">
            <div class="vps-graph-head"><span>{{ $graph['title'] }}</span><span>{{ $graph['value'] }}</span></div>
            @if($graph['svg'] !== '')
            {!! $graph['svg'] !!}
            @else
            <div class="vps-graph-empty">Not enough readings yet.</div>
            @endif
        </div>
        @endforeach
    </div>
    <p class="text-muted text-sm" style="margin:0;padding:0 20px 16px;">The last 24 hours, from the hourly reading. Maximum values are shown for each sample.</p>
</div>
@endif

<div class="sv-g2">
    <div class="sv-g2 vps-cloud-grid">
        <div class="sv-panel">
            <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(16,185,129,.14);color:#10b981"><i class="ri-exchange-line"></i></span>Usage &amp; billing</div>
            <ul class="sv-dl">
                <li><span class="k">Transfer used</span><span class="v" data-vps-transfer-used>{{ $bwUsedText }}@if($bwLimitText !== '') of {{ $bwLimitText }}@endif</span></li>
                @if($bwProrated)
                <li><span class="k">Allowance this month</span><span class="v">{{ $bwLimitText }} <small>(prorated)</small></span></li>
                @endif
                @if($bwRemainingBytes !== null)
                <li><span class="k">Transfer left</span><span class="v" data-vps-transfer-left>{{ $formatBytes($bwRemainingBytes) }}</span></li>
                @endif
                @if($billableGb > 0)
                <li><span class="k">Over the included transfer</span><span class="v">{{ $billableGb }} GB</span></li>
                @endif
                <li><span class="k">Plan allows</span><span class="v">{{ $specLine !== '' ? $specLine : '—' }}@if($planTransferGb > 0) · {{ $planTransferGb }} GB transfer @endif</span></li>
            </ul>
            <div class="vps-body">
                @if($bwPercent !== null)
                <div class="vps-meter"><span>Transfer this month</span><span data-vps-transfer-percent>{{ $bwPercent }}%</span></div>
                <div class="vps-meter-bar"><div class="vps-meter-fill" data-vps-transfer-bar style="width:{{ $bwBar }}%;background:{{ $bwColor }};"></div></div>
                @endif
                <p class="vps-bw-warn" data-vps-transfer-warn @if($bwWarn === '') hidden @endif style="color:{{ $bwColor }};">{{ $bwWarn }}</p>
                <p class="text-muted text-sm" style="margin:10px 0 0;">The figures are refreshed live when this page opens and update as the reading changes. Billing uses the same numbers. A mid-month server gets a prorated transfer allowance.</p>
            </div>
        </div>
        <div class="sv-panel">
            <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(139,92,246,.13);color:#8b5cf6"><i class="ri-arrow-up-down-line"></i></span>Plan &amp; add-ons</div>
            <ul class="sv-dl">
                <li><span class="k">Backups</span><span class="v">{{ $backupsEnabled ? 'Enabled' : 'Not enabled' }}</span></li>
                <li><span class="k">Private IPv4</span><span class="v">{{ $privateIpv4 !== '' ? 'Assigned · '.$privateIpv4 : 'Not assigned' }}</span></li>
            </ul>
            <div class="vps-body">
                <a href="{{ route('client.services.upgrade', $service) }}" class="btn btn-default btn-sm">Change plan / add-ons</a>
                <p class="text-muted text-sm" style="margin:8px 0 0;">Backups and a private IPv4 address are plan options; changing them on the plan page is applied to the server automatically. A plan change may restart the server.</p>
            </div>
        </div>
    </div>
</div>

@endif

@if($activeTab === 'console')
<div class="sv-panel">
    <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(15,23,42,.12);color:#334155"><i class="ri-terminal-box-line"></i></span>Web console</div>
    <div class="vps-body">
        @if($rescueMode)
        <div class="vps-rescue-console">
            <strong>Web console unavailable in rescue mode</strong>
            <p>This server is running the recovery environment, so the web console cannot connect to your installed system. Use “Reboot to normal system” above or in Settings to return to your installed system, then open the console again. Your disks stay intact.</p>
            <p>To keep working in rescue mode, connect from your computer with an SSH client such as <a href="https://termius.com/" target="_blank" rel="noopener">Termius</a> (recommended) or PuTTY, using <strong>root</strong> and your root password.</p>
        </div>
        @elseif($canManage)
        <div class="vps-term" data-vps-console data-shell-url="{{ route('client.services.vps.shell', $service) }}" data-token="{{ csrf_token() }}">
            <div class="vps-term-out" data-vps-console-out aria-live="polite">
                <div class="vps-term-line vps-term-muted vps-term-placeholder">Not connected yet. Type a command and press Enter, or press Connect.</div>
            </div>
            <div class="vps-term-hostkey" data-vps-console-hostkey hidden>
                <div class="vps-term-line vps-term-error">This server's SSH host key has not been seen before. Confirm the fingerprint to trust this server for future connections.</div>
                <div class="vps-term-line vps-term-muted">Fingerprint (SHA-256): <strong class="vps-term-hostkey-fp" data-vps-console-fingerprint></strong></div>
                <button type="button" class="btn btn-default btn-sm" data-vps-console-confirm>Confirm and connect</button>
            </div>
            <form class="vps-term-form" data-vps-console-form>
                <span class="vps-term-prompt" data-vps-console-prompt>$</span>
                <input type="text" class="vps-term-input" data-vps-console-input autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="Type a command and press Enter" aria-label="Console command">
                <button type="button" class="btn btn-default btn-sm" data-vps-console-connect>Connect</button>
            </form>
        </div>
        <p class="text-muted text-sm" style="margin:10px 0 0;">Commands run one at a time as the server's root user. Working-directory changes are kept while this page stays open. Full-screen interactive programs are not supported.</p>
        @else
        <p class="text-muted text-sm" style="margin:0;">The console is available while the service is active.</p>
        @endif
    </div>
</div>
@endif

@if($activeTab === 'access')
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

@if($activeTab === 'snapshots')
<div class="sv-panel">
    <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(100,116,139,.14);color:#64748b"><i class="ri-archive-2-line"></i></span>Snapshots &amp; Backups</div>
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
        @if($canManage && isset($actions['serverSnapshot']))
        <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverSnapshot']) }}" onsubmit="return pnConfirm(event, @js($actions['serverSnapshot']['confirm']))" style="margin-bottom:10px;">
            @csrf
            <button type="submit" class="btn btn-default btn-sm">Take snapshot</button>
        </form>
        @endif

        @if($canManage && isset($actions['serverRestore']) && $restorable !== [])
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

        @if($backupsDisabled && !isset($actions['serverSnapshot']))
        <p class="text-muted text-sm" style="margin:10px 0 0;">Backups are not enabled for this server. Add them on the plan page and snapshots become available here. <a href="{{ route('client.services.upgrade', $service) }}" style="font-weight:700;">Change plan / add-ons</a></p>
        @else
        <p class="text-muted text-sm" style="margin:10px 0 0;">One manual snapshot is kept per instance; a new one replaces the previous. Automatic backups (when enabled on the plan) appear here too.</p>
        @endif
    </div>
</div>
@endif

@if($activeTab === 'activity')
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

@if($activeTab === 'settings')
<div class="sv-panel">
    <div class="sv-ph vps-ph"><span class="vps-chip" style="background:rgba(245,158,11,.14);color:#f59e0b"><i class="ri-settings-3-line"></i></span>Settings</div>

    @if($canManage && $actions !== [])
        @if(isset($actions['serverRename']))
        <div class="vps-block">
            <div class="vps-block-title">Hostname</div>
            <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverRename']) }}" class="vps-row">
                @csrf
                <input type="text" name="new_hostname" value="{{ $hostname }}" maxlength="64" class="form-control" style="max-width:260px;" aria-label="New hostname" required>
                <button type="submit" class="btn btn-default btn-sm">Save</button>
            </form>
            <p class="text-muted text-sm" style="margin:8px 0 0;">The name the server answers to; it may adjust to the allowed characters.</p>
        </div>
        @endif

        @if(isset($actions['serverPassword']))
        <div class="vps-block vps-password" id="vps-password">
            <div class="vps-block-title">Root password</div>
            <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverPassword']) }}" class="vps-row vps-password-form">
                @csrf
                <input type="password" name="new_password" minlength="10" autocomplete="new-password" placeholder="New root password" class="form-control" required>
                <input type="password" name="new_password_confirmation" minlength="10" autocomplete="new-password" placeholder="Repeat password" class="form-control" required>
                <label class="vps-check"><input type="hidden" name="reboot_after" value="0"><input type="checkbox" name="reboot_after" value="1" checked> If it was running, restart it after the reset</label>
                <button type="submit" class="btn btn-default btn-sm">Reset root password</button>
            </form>
            <p class="vps-password-warning" role="note">A password reset requires the server to be off, so a running server is shut down automatically. If the box is checked, only a server that was running will restart when the reset is done (this can take up to a minute); a server that was already off stays off. Untick the box to leave a running server off.</p>
        </div>
        @endif

        @if($rescueMode)
        <div class="vps-block">
            <div class="vps-block-title">Rescue mode</div>
            <div class="vps-rescue-card">
                <div class="vps-rescue-top">
                    <span class="vps-rescue-icon" aria-hidden="true"><i class="ri-lifebuoy-line"></i></span>
                    <div class="vps-rescue-copy">
                        <strong>Rescue mode is active</strong>
                        <span>The server is running the recovery environment instead of your installed system. Your disks stay attached and unchanged.</span>
                    </div>
                    @if($canManage && isset($actions['serverReboot']))
                    <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverReboot']) }}" onsubmit="return pnConfirm(event, @js($actions['serverReboot']['confirm']))">
                        @csrf
                        <button type="submit" class="btn btn-default btn-sm">Reboot to normal system</button>
                    </form>
                    @endif
                </div>
                @if($canManage && isset($actions['serverReboot']))
                <p class="vps-rescue-note">Rebooting leaves the recovery environment and boots your installed system again. Wait for that boot to finish before opening the web console.</p>
                @else
                <p class="vps-rescue-note">The server is booted into the recovery environment. Wait a moment for the boot to finish, then refresh this page and reboot to return to your installed system.</p>
                @endif
                <div class="vps-rescue-ssh">
                    <span class="vps-rescue-ssh-icon" aria-hidden="true"><i class="ri-terminal-box-line"></i></span>
                    <p>You can still reach the rescue environment over SSH as <strong>root</strong> with your root password, for example with <a href="https://termius.com/" target="_blank" rel="noopener">Termius</a> (recommended) or PuTTY. Normal SSH login to your installed system stays unavailable until rescue mode ends.</p>
                </div>
            </div>
        </div>
        @elseif(isset($actions['serverRescue']))
        <div class="vps-block">
            <div class="vps-block-title">Rescue mode</div>
            <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverRescue']) }}" class="vps-row" onsubmit="return pnConfirm(event, @js($actions['serverRescue']['confirm']))">
                @csrf
                <button type="submit" class="btn btn-danger btn-sm">Boot into rescue mode</button>
                <span class="text-muted text-sm" style="flex:1 1 220px;">Starts a recovery environment with the disks attached. A normal reboot returns to the installed system.</span>
            </form>
        </div>
        @endif

        @if(isset($actions['serverResetSshHostKey']))
        <div class="vps-block">
            <div class="vps-block-title">SSH host key</div>
            <form method="POST" action="{{ route('client.services.module-function', [$service, 'serverResetSshHostKey']) }}" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
                @csrf
                <span class="text-muted text-sm" style="flex-basis:100%;">Clear the saved SSH host key of this server. The next console connection will ask you to confirm the server's key before connecting.</span>
                <input type="text" name="confirm" placeholder="Type {{ $confirmWord }} to confirm" class="form-control" style="max-width:260px;" required>
                <button type="submit" class="btn btn-danger btn-sm">Reset saved SSH host key</button>
            </form>
        </div>
        @endif

        @if(isset($actions['serverRebuild']))
        <div class="vps-block">
            <div class="vps-block-title">Reinstall</div>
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
                <input type="password" name="new_password" minlength="10" autocomplete="new-password" placeholder="New root password (blank = generated and saved on the service; reset from the service page)" class="form-control" style="max-width:320px;">
                <input type="text" name="confirm" placeholder="Type {{ $confirmWord }} to confirm" class="form-control" style="max-width:260px;" required>
                <button type="submit" class="btn btn-danger btn-sm">Reinstall server</button>
            </form>
        </div>
        @endif

        <div class="vps-block">
            <p class="text-muted text-sm" style="margin:0;">The instance keeps billing while it is powered off.</p>
        </div>
    @else
    <div class="vps-body">
        <p class="text-muted text-sm" style="margin:0;">Management actions are available while the service is active.</p>
    </div>
    @endif
</div>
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
// A hash like #vps-console deep-links to a tab even without a query.
(function () {
    var panel = document.getElementById('vps-panel');
    if (!panel) { return; }
    var match = /^#vps-([a-z]+)$/.exec(window.location.hash || '');
    if (!match) { return; }
    var aliases = { controls: 'settings', reinstall: 'settings', backups: 'snapshots' };
    var key = aliases[match[1]] || match[1];
    if (key === panel.getAttribute('data-vps-active')) { return; }
    if (['overview', 'console', 'access', 'snapshots', 'activity', 'settings'].indexOf(key) === -1) { return; }
    window.location.replace(panel.getAttribute('data-vps-url') + '?vps_section=' + key + '#vps-tabs');
})();
// Keep the live monthly transfer metric in the overview summary. On other
// tabs hide both core resource blocks; leave counters in the DOM for updates.
(function () {
    var capacity = document.getElementById('m-capacity');
    var counters = document.getElementById('m-counters');
    if (capacity) { capacity.style.setProperty('display', 'none', 'important'); }
    if (counters) { counters.style.setProperty('display', 'none', 'important'); }
})();
// Move the renewal date / Renew now and Auto Renew rows out of the core
// details list and into the hero, where billing belongs on a cloud header.
// The module panel renders before that details list, so wait for the page.
(function () {
    function moveBilling() {
        var hero = document.querySelector('.sv-hero .sv-hero-in');
        if (!hero) { return; }
        var rows = document.querySelectorAll('.sv-g2 .sv-panel .sv-dl li');
        if (!rows.length) { return; }
        var renewRow = null;
        var autoRenewRow = null;
        Array.prototype.forEach.call(rows, function (row) {
            var form = row.querySelector('form[action]');
            if (!form) { return; }
            var action = form.getAttribute('action') || '';
            if (/\/renew(?:[\/?#]|$)/.test(action)) { renewRow = row; }
            if (/\/autorenew(?:[\/?#]|$)/.test(action)) { autoRenewRow = row; }
        });
        if (!renewRow && !autoRenewRow) { return; }
        var wrap = document.createElement('div');
        wrap.className = 'vps-hero-billing';
        wrap.setAttribute('aria-label', 'Billing');
        var list = document.createElement('ul');
        if (renewRow) { list.appendChild(renewRow); }
        if (autoRenewRow) { list.appendChild(autoRenewRow); }
        wrap.appendChild(list);
        var actions = hero.querySelector('.sv-hact');
        if (actions) { actions.appendChild(wrap); } else { hero.appendChild(wrap); }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', moveBilling);
    } else {
        moveBilling();
    }
})();
// Transfer figures: one formatter for the panel and PNLCS's own summary tile
// (the core one has no TB step), fed by the same bytes the usage endpoint
// returns. The panel taps that response and rewrites the tile so both show
// the exact same reading.
(function () {
    var panel = document.getElementById('vps-panel');
    if (!panel) { return; }
    var units = ['KB', 'MB', 'GB', 'TB', 'PB'];
    function formatBytes(bytes) {
        var value = Math.max(0, Number(bytes) || 0) / 1024;
        var index = 0;
        while (value >= 1024 && index < units.length - 1) { value /= 1024; index++; }
        var hundredths = Math.floor(value * 100 + 0.5);
        if (hundredths === 0) { return '0 KB'; }
        var whole = Math.floor(hundredths / 100);
        var fraction = hundredths % 100;
        var number = String(whole);
        if (fraction > 0) {
            var digits = String(fraction);
            while (digits.length < 2) { digits = '0' + digits; }
            while (digits.charAt(digits.length - 1) === '0') { digits = digits.slice(0, -1); }
            number += '.' + digits;
        }
        return number + ' ' + units[index];
    }
    window.vpsFormatBytes = formatBytes;

    var used = @json($bwUsedBytes);
    var limit = @json($bwLimitBytes);

    function meterColor(pct) { return pct >= 90 ? '#dc2626' : (pct >= 80 ? '#d97706' : '#2563eb'); }
    function rewriteCoreTile() {
        var host = document.getElementById('m-capacity');
        if (!host) { return; }
        var tiles = host.querySelectorAll('.sv-metric');
        for (var i = 0; i < tiles.length; i++) {
            var label = tiles[i].querySelector('.sv-mlabel');
            if (!label) { continue; }
            var text = (label.textContent || '').toLowerCase();
            if (text.indexOf('transfer') === -1 && text.indexOf('bandwidth') === -1) { continue; }
            var value = tiles[i].querySelector('.sv-mval');
            if (!value) { continue; }
            var desired = (used != null ? formatBytes(used) : '-') +
                ((limit != null && limit > 0) ? ' / ' + formatBytes(limit) : '');
            if (value.textContent === desired) { continue; }
            while (value.firstChild) { value.removeChild(value.firstChild); }
            value.appendChild(document.createTextNode(used != null ? formatBytes(used) : '-'));
            if (limit != null && limit > 0) {
                var small = document.createElement('small');
                small.textContent = ' / ' + formatBytes(limit);
                value.appendChild(small);
            }
            var fill = tiles[i].querySelector('.sv-mfill');
            var pct = (used != null && limit != null && limit > 0) ? Math.min(100, Math.max(0, used / limit * 100)) : 0;
            if (fill) { fill.style.width = pct + '%'; fill.style.background = meterColor(pct); }
        }
    }
    function transferWarning(pct, remaining) {
        if (pct == null) { return ''; }
        if (pct >= 100) { return 'You have used your full monthly transfer allowance. Further transfer is charged at the overage rate.'; }
        if (pct >= 90) { return 'You are at ' + pct + '% of your transfer allowance - only ' + formatBytes(remaining) + ' left.'; }
        if (pct >= 80) { return 'You are at ' + pct + '% of your transfer allowance.'; }
        return '';
    }
    function applyTransfer() {
        var pct = (used != null && limit != null && limit > 0) ? Math.floor((used / limit) * 100 + 0.5) : null;
        var usedText = document.querySelector('[data-vps-transfer-used]');
        if (usedText) {
            usedText.textContent = (used != null ? formatBytes(used) : '—') + ((limit != null && limit > 0) ? ' of ' + formatBytes(limit) : '');
        }
        var left = document.querySelector('[data-vps-transfer-left]');
        if (left && used != null && limit != null) { left.textContent = formatBytes(Math.max(0, limit - used)); }
        var percent = document.querySelector('[data-vps-transfer-percent]');
        if (percent && pct != null) { percent.textContent = pct + '%'; }
        var bar = document.querySelector('[data-vps-transfer-bar]');
        if (bar && pct != null) { bar.style.width = Math.min(100, Math.max(0, pct)) + '%'; bar.style.background = meterColor(pct); }
        var warn = document.querySelector('[data-vps-transfer-warn]');
        if (warn) {
            var text = transferWarning(pct, used != null && limit != null ? Math.max(0, limit - used) : 0);
            warn.textContent = text;
            warn.hidden = text === '';
            if (pct != null) { warn.style.color = meterColor(pct); }
        }
        rewriteCoreTile();
    }
    var originalFetch = window.fetch;
    if (typeof originalFetch === 'function') {
        window.fetch = function (input, init) {
            var promise = originalFetch.apply(this, arguments);
            var url = '';
            try { url = typeof input === 'string' ? input : (input && input.url) || ''; } catch (e) { url = ''; }
            if (!/\/usage(\?|$)/.test(url)) { return promise; }
            promise.then(function (response) {
                try {
                    response.clone().json().then(function (u) {
                        if (!u || !u.available || !u.metrics) { return; }
                        u.metrics.forEach(function (metric) {
                            if (metric.key !== 'bandwidth' || metric.unit !== 'bytes') { return; }
                            used = metric.used == null ? null : Number(metric.used);
                            limit = metric.limit == null ? null : Number(metric.limit);
                            applyTransfer();
                        });
                    }).catch(function () {});
                } catch (e) {}
            }).catch(function () {});
            return promise;
        };
    }
    var capacity = document.getElementById('m-capacity');
    if (capacity && typeof MutationObserver === 'function') {
        new MutationObserver(function () { rewriteCoreTile(); }).observe(capacity, { childList: true, subtree: true, characterData: true });
    }
    applyTransfer();
})();
// Web console: lazily signs in with an empty command, then runs one command
// per request over the module's own endpoint.
(function () {
    var root = document.querySelector('[data-vps-console]');
    if (!root) { return; }
    var out = root.querySelector('[data-vps-console-out]');
    var form = root.querySelector('[data-vps-console-form]');
    var input = root.querySelector('[data-vps-console-input]');
    var promptLine = root.querySelector('[data-vps-console-prompt]');
    var connectButton = root.querySelector('[data-vps-console-connect]');
    var hostkey = root.querySelector('[data-vps-console-hostkey]');
    var fingerprintEl = root.querySelector('[data-vps-console-fingerprint]');
    var confirmButton = root.querySelector('[data-vps-console-confirm]');
    var url = root.getAttribute('data-shell-url');
    var meta = document.querySelector('meta[name="csrf-token"]');
    var token = root.getAttribute('data-token') || (meta && meta.getAttribute('content')) || '';
    var cwd = '/root';
    var prompt = '$ ';
    var connected = false;
    var busy = false;
    var pendingCommand = null;
    function write(text, cls) {
        var line = document.createElement('div');
        line.className = 'vps-term-line' + (cls ? ' ' + cls : '');
        line.textContent = text;
        out.appendChild(line);
        out.scrollTop = out.scrollHeight;
    }
    function dropPlaceholder() {
        var first = out.querySelector('.vps-term-placeholder');
        if (first && first.parentNode) { first.parentNode.removeChild(first); }
    }
    function setPrompt(value) {
        prompt = value || '$ ';
        if (promptLine) { promptLine.textContent = prompt; }
    }
    function showHostkey(fingerprint) {
        if (fingerprintEl) { fingerprintEl.textContent = fingerprint || ''; }
        if (hostkey) { hostkey.hidden = false; }
    }
    function hideHostkey() {
        if (hostkey) { hostkey.hidden = true; }
    }
    function request(command, confirmKey) {
        var body = { command: command, cwd: cwd };
        if (confirmKey) { body.confirm_host_key = true; }
        return window.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': token
            },
            body: JSON.stringify(body)
        }).then(function (response) {
            return response.json().catch(function () { return null; });
        }).then(function (data) {
            return data || { ok: false, message: 'The session may have expired. Reload the page and try again.', output: '', cwd: cwd, prompt: prompt, exit_code: null };
        });
    }
    function connect() {
        if (connected) { return Promise.resolve(true); }
        if (busy) { return Promise.resolve(false); }
        busy = true;
        if (connectButton) { connectButton.disabled = true; }
        return request('').then(function (data) {
            busy = false;
            if (data && data.ok) {
                connected = true;
                dropPlaceholder();
                write(data.message || 'Connected.', 'vps-term-muted');
                if (data.cwd) { cwd = data.cwd; }
                setPrompt(data.prompt || prompt);
                if (connectButton) { connectButton.textContent = 'Connected'; connectButton.disabled = true; }
                if (input) { input.focus(); }
                return true;
            }
            if (data && data.confirmation_required) {
                // First use: the server's key is untrusted, so the customer
                // must confirm the fingerprint before it is pinned.
                showHostkey(data.fingerprint || '');
                if (connectButton) { connectButton.disabled = false; }
                return false;
            }
            if (connectButton) { connectButton.disabled = false; }
            write((data && data.message) || 'The console could not connect.', 'vps-term-error');
            return false;
        }).catch(function () {
            busy = false;
            if (connectButton) { connectButton.disabled = false; }
            write('The console could not be reached. Check your connection and try again.', 'vps-term-error');
            return false;
        });
    }
    function confirmHostKey() {
        if (busy) { return Promise.resolve(false); }
        busy = true;
        if (confirmButton) { confirmButton.disabled = true; }
        return request('', true).then(function (data) {
            busy = false;
            if (confirmButton) { confirmButton.disabled = false; }
            if (data && data.ok) {
                connected = true;
                hideHostkey();
                dropPlaceholder();
                write(data.message || 'Connected.', 'vps-term-muted');
                if (data.cwd) { cwd = data.cwd; }
                setPrompt(data.prompt || prompt);
                if (connectButton) { connectButton.textContent = 'Connected'; connectButton.disabled = true; }
                var pending = pendingCommand;
                pendingCommand = null;
                if (input) { input.focus(); }
                if (pending) { run(pending); }
                return true;
            }
            write((data && data.message) || 'The connection could not be confirmed.', 'vps-term-error');
            return false;
        }).catch(function () {
            busy = false;
            if (confirmButton) { confirmButton.disabled = false; }
            write('The console could not be reached. Check your connection and try again.', 'vps-term-error');
            return false;
        });
    }
    function run(command) {
        if (busy) { return Promise.resolve(); }
        busy = true;
        if (input) { input.disabled = true; }
        return request(command).then(function (data) {
            if (data && data.ok) {
                if (data.output) { write(data.output.replace(/\n$/, '')); }
                if (data.cwd) { cwd = data.cwd; }
                setPrompt(data.prompt || prompt);
            } else {
                write((data && data.message) || 'The command could not be run.', 'vps-term-error');
            }
        }).catch(function () {
            write('The console could not be reached. Check your connection and try again.', 'vps-term-error');
        }).then(function () {
            busy = false;
            if (input) { input.disabled = false; input.focus(); }
        });
    }
    if (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var command = input ? input.value : '';
            if (!command.trim() || busy) { return; }
            if (input) { input.value = ''; }
            write(prompt + command, 'vps-term-cmd');
            dropPlaceholder();
            if (!connected) {
                pendingCommand = command;
                connect().then(function (ok) {
                    if (ok) {
                        pendingCommand = null;
                        run(command);
                    } else if (input) {
                        input.value = command;
                    }
                });
            } else {
                run(command);
            }
        });
    }
    if (connectButton) {
        connectButton.addEventListener('click', function () { connect(); });
    }
    if (confirmButton) {
        confirmButton.addEventListener('click', function () { confirmHostKey(); });
    }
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
