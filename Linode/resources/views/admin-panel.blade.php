{{-- Staff view of the service's Linode instance: what exists on Linode's side. --}}
@php
    $status = (string) ($data['linode_status'] ?? 'unknown');
    $badge = match (true) {
        $status === 'running' => 'badge-active',
        in_array($status, ['offline', 'stopped', 'shutting_down', 'billing_suspension'], true) => 'badge-suspended',
        in_array($status, ['provisioning', 'booting', 'rebooting', 'migrating', 'rebuilding', 'cloning', 'restoring', 'busy', 'deleting'], true) => 'badge-pending',
        default => 'badge-closed',
    };
    $statusLabel = ucfirst(str_replace('_', ' ', $status));
    $id = (int) ($data['linode_id'] ?? 0);
@endphp

<div class="card" style="margin-bottom:15px;">
    <div class="card-header"><strong>Linode instance</strong> <span class="badge {{ $badge }}" style="margin-left:6px;">{{ $statusLabel }}</span></div>
    <div class="card-body" style="font-size:13px;">
        <table style="width:100%;border-collapse:collapse;">
            <tr><td style="padding:4px 0;color:#777;width:35%;">Instance</td><td style="padding:4px 0;">{{ $data['linode_label'] ?? ('#'.$id) }}</td></tr>
            <tr><td style="padding:4px 0;color:#777;">Instance ID</td><td style="padding:4px 0;font-family:monospace;">{{ $id }}</td></tr>
            <tr><td style="padding:4px 0;color:#777;">Region</td><td style="padding:4px 0;">{{ $data['linode_region'] ?? '—' }}</td></tr>
            <tr><td style="padding:4px 0;color:#777;">Plan</td><td style="padding:4px 0;font-family:monospace;">{{ $data['linode_type'] ?? '—' }}</td></tr>
            <tr><td style="padding:4px 0;color:#777;">Image</td><td style="padding:4px 0;font-family:monospace;">{{ $data['linode_image'] ?? '—' }}</td></tr>
            <tr><td style="padding:4px 0;color:#777;">IPv4</td><td style="padding:4px 0;font-family:monospace;">{{ $data['linode_ipv4'] ?? '—' }}</td></tr>
            @if(!empty($data['linode_ipv6']))
            <tr><td style="padding:4px 0;color:#777;">IPv6</td><td style="padding:4px 0;font-family:monospace;">{{ $data['linode_ipv6'] }}</td></tr>
            @endif
            @if(!empty($data['linode_private_ipv4']))
            <tr><td style="padding:4px 0;color:#777;">Private IPv4</td><td style="padding:4px 0;font-family:monospace;">{{ $data['linode_private_ipv4'] }}</td></tr>
            @endif
            @php $created = $data['linode_created_at'] ?? null; @endphp
            @if($created)
            <tr><td style="padding:4px 0;color:#777;">Created</td><td style="padding:4px 0;">{{ \Illuminate\Support\Carbon::parse($created)->format(config('app.date_format', 'Y-m-d') ?: 'Y-m-d') }}</td></tr>
            @endif
            <tr><td style="padding:4px 0;color:#777;">Cloud Manager</td><td style="padding:4px 0;"><a href="https://cloud.linode.com/linodes/{{ $id }}" target="_blank" rel="noopener" style="color:#337ab7;">open instance &nearr;</a></td></tr>
        </table>
        @if(!empty($data['linode_package_change_pending']))
        <div style="border-top:1px solid #eee;padding:12px 0 4px;font-size:13px;">
            <div style="font-weight:700;margin-bottom:6px;">Pending plan change</div>
            <p style="margin:0 0 8px;color:#777;font-size:12px;">A plan change was interrupted mid-way. Retrying applies only the remaining provider steps; the step logic no-ops when the provider state already matches.</p>
            <form method="POST" action="{{ route('admin.services.module-action', [$service, 'serverRetryPackageChange']) }}" data-linode-confirmation-form style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                @csrf
                <input type="text" name="confirm" placeholder="Type {{ $confirmWord }} to confirm" class="form-control input-sm" style="width:220px;" required>
                <button type="submit" class="btn btn-warning btn-sm">Retry pending plan change</button>
            </form>
        </div>
        @endif
        <div style="border-top:1px solid #eee;padding:12px 0 4px;font-size:13px;">
            <div style="font-weight:700;margin-bottom:6px;">SSH host key</div>
            <p style="margin:0 0 8px;color:#777;font-size:12px;">Clear the saved SSH host key. The next console connection will ask you to confirm the server's key again.</p>
            <form method="POST" action="{{ route('admin.services.module-action', [$service, 'serverResetSshHostKey']) }}" data-linode-confirmation-form style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                @csrf
                <input type="text" name="confirm" placeholder="Type {{ $confirmWord }} to confirm" class="form-control input-sm" style="width:220px;" required>
                <button type="submit" class="btn btn-danger btn-sm">Reset saved SSH host key</button>
            </form>
        </div>
        <div style="border-top:1px solid #eee;padding:12px 0 4px;font-size:13px;">
            <div style="font-weight:700;margin-bottom:6px;">Transfer billing</div>
            <p style="margin:0 0 8px;color:#777;font-size:12px;">Re-anchor the transfer ledger to Linode's current reading, clearing pending balances and reset candidates. Already-billed amounts are kept.</p>
            <form method="POST" action="{{ route('admin.services.module-action', [$service, 'serverRebaselineTransfer']) }}" data-linode-confirmation-form style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                @csrf
                <input type="text" name="confirm" placeholder="Type {{ $confirmWord }} to confirm" class="form-control input-sm" style="width:220px;" required>
                <button type="submit" class="btn btn-warning btn-sm">Re-baseline transfer</button>
            </form>
        </div>
        <p style="margin:10px 0 0;color:#777;font-size:12px;">Status is refreshed by the hourly usage poll or the Refresh status button. Power control and snapshots are the buttons under Module Actions.</p>
        <script>
            (() => {
                document.addEventListener('submit', (event) => {
                    const form = event.target;
                    if (!(form instanceof HTMLFormElement) || form.querySelector('[name="confirm"]')) return;

                    const typedForm = Array.from(document.querySelectorAll('form[data-linode-confirmation-form]'))
                        .find((candidate) => candidate.action === form.action);
                    const confirmation = typedForm?.querySelector('[name="confirm"]');
                    if (!confirmation) return;

                    event.preventDefault();
                    confirmation.focus();
                });
            })();
        </script>
    </div>
</div>
