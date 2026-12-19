{{-- GVPS Linode product settings: where it runs and what it ships with.
     The instance plan itself is PNLCS's native Package field above — filled
     from the Linode account by listPackages(). --}}
@php($package = trim((string) ($cfg['package_name'] ?? '')))
<div class="card" data-module-card="linode" style="margin-bottom:15px;display:none;">
    <div class="card-header">
        <strong>Linode</strong>
        <span style="font-size:11px;color:#888;">&mdash; region, OS and options for this product</span>
    </div>
    <div class="card-body">
        <input type="hidden" name="linode_section" value="1">

        <div style="font-size:12px;padding:8px 10px;margin:0 0 12px;border:1px solid #d7e3f4;background:#eef4ff;border-radius:6px;">
            @if($package !== '')
                Plan (from the <strong>Package</strong> field): <strong style="font-family:monospace;">{{ $package }}</strong>
                &mdash; change it in the Package drop-down above.
            @else
                Choose the instance plan in the <strong>Package</strong> field above &mdash; it lists your Linode account's plans live.
                Without one, the server's default instance type is used.
            @endif
        </div>

        @if($catalogError)
            <p style="font-size:12px;color:#9a6700;background:#fff8c5;border:1px solid #eac54f;border-radius:6px;padding:8px 10px;margin:0 0 12px;">
                {{ $catalogError }}
            </p>
        @endif

        <div class="linode-admin-grid" style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:16px 18px;align-items:start;">
            <div class="form-group" style="margin:0;">
                <label class="form-label" style="font-size:11px;">Store URL</label>
                <input type="text" name="product_slug" value="{{ $product->slug }}" class="form-control" style="font-size:12px;" placeholder="vps-1" data-slug-input>
                <div style="font-size:11px;color:#888;margin-top:4px;overflow-wrap:anywhere;line-height:1.5;">
                    Customer-facing URL segment:
                    <span style="font-family:monospace;overflow-wrap:anywhere;" data-slug-preview data-slug-base="{{ url('/client/store/configure') }}">{{ url('/client/store/configure/'.$product->slug) }}</span>
                    &mdash; must be unique; a duplicate gets a numeric suffix. Old links stop working when it changes.
                </div>
            </div>
            <div class="form-group" style="margin:0;">
                <label class="form-label" for="linode-inbound" style="font-size:11px;">Store card: inbound speed (Gbps)</label>
                @php($inboundGbps = \Modules\Servers\Linode\StorePlans::configuredInboundGbps($cfg))
                <input type="number" min="0.001" max="999999999" step="0.001" id="linode-inbound" name="linode_inbound_gbps" value="{{ $inboundGbps ?? '' }}" placeholder="40" class="form-control">
                <div style="font-size:11px;color:#888;margin-top:4px;">Optional display value. Leave blank for the catalogue speed or the default 40 Gbps.</div>
            </div>
            <div class="form-group" style="margin:0;">
                <label class="form-label" style="font-size:11px;">Region</label>
                @if(!empty($regions))
                    @php($saved = (string) ($cfg['linode_region'] ?? ''))
                    <select name="linode_region" class="form-control" style="font-size:12px;">
                        <option value="">&mdash; default from server &mdash;</option>
                        @if($saved !== '' && ! array_key_exists($saved, $regions))
                            <option value="{{ $saved }}" selected>{{ $saved }} (not in the current catalog)</option>
                        @endif
                        @foreach($regions as $id => $label)
                            <option value="{{ $id }}" @selected($saved === $id)>{{ $label }}</option>
                        @endforeach
                    </select>
                @else
                    <input type="text" name="linode_region" value="{{ $cfg['linode_region'] ?? '' }}" class="form-control" style="font-size:12px;" placeholder="us-east">
                @endif
            </div>

            <div class="form-group" style="margin:0;">
                <label class="form-label" style="font-size:11px;">Image (OS)</label>
                @if(!empty($images))
                    @php($saved = (string) ($cfg['linode_image'] ?? ''))
                    <select name="linode_image" class="form-control" style="font-size:12px;">
                        <option value="">&mdash; default from server &mdash;</option>
                        @if($saved !== '' && ! array_key_exists($saved, $images))
                            <option value="{{ $saved }}" selected>{{ $saved }} (not in the current catalog)</option>
                        @endif
                        @foreach($images as $id => $label)
                            <option value="{{ $id }}" @selected($saved === $id)>{{ $label }}</option>
                        @endforeach
                    </select>
                @else
                    <input type="text" name="linode_image" value="{{ $cfg['linode_image'] ?? '' }}" class="form-control" style="font-size:12px;" placeholder="linode/ubuntu24.04">
                @endif
                <div style="font-size:11px;color:#888;margin-top:4px;">Linode image ids use a dot in the version: linode/ubuntu24.04</div>
            </div>

            <div class="form-group" style="margin:0;">
                <label class="form-label" style="font-size:11px;">Firewall ID <span style="color:#888;font-weight:400;">(optional)</span></label>
                <input type="text" name="linode_firewall_id" value="{{ $cfg['linode_firewall_id'] ?? '' }}" class="form-control" style="font-size:12px;" placeholder="12345">
            </div>

            <div class="form-group" style="margin:0;">
                <label class="form-label" style="font-size:11px;">Swap size MB <span style="color:#888;font-weight:400;">(optional)</span></label>
                <input type="number" name="linode_swap_size" value="{{ $cfg['linode_swap_size'] ?? '' }}" class="form-control" style="font-size:12px;" placeholder="512" min="0">
            </div>
        </div>

        <div class="linode-admin-grid" style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px 18px;margin:16px 0 12px;align-items:end;">
            <div class="form-group" style="margin:0;">
                <label class="form-label" style="font-size:11px;">Backups</label>
                <select name="linode_backups_mode" class="form-control" style="font-size:12px;">
                    <option value="off" @selected(($backupsMode ?? 'off') === 'off')>Off</option>
                    <option value="on" @selected(($backupsMode ?? 'off') === 'on')>On by default</option>
                    <option value="choice" @selected(($backupsMode ?? 'off') === 'choice')>Customer chooses at checkout</option>
                </select>
            </div>
            <div class="form-group" style="margin:0;">
                <label class="form-label" style="font-size:11px;">Backups price / month</label>
                <input type="number" step="0.01" min="0" name="order_backups_price" value="{{ number_format((float) ($orderBackupsPrice ?? 0), 2, '.', '') }}" class="form-control" style="font-size:12px;width:100%;">
            </div>
            <div class="form-group" style="margin:0;">
                <label class="form-label" style="font-size:11px;">Private IPv4</label>
                <select name="linode_private_ip_mode" class="form-control" style="font-size:12px;">
                    <option value="off" @selected(($privateIpMode ?? 'off') === 'off')>Off</option>
                    <option value="on" @selected(($privateIpMode ?? 'off') === 'on')>On by default</option>
                    <option value="choice" @selected(($privateIpMode ?? 'off') === 'choice')>Customer chooses at checkout</option>
                </select>
            </div>
        </div>
        <div style="font-size:11px;color:#888;margin:-6px 0 12px;">"Customer chooses" creates the checkout option (the price applies to backups); "On by default" applies it to every order instead. Linode bills backups at about 20% of the instance - set what you sell it for.</div>

        <div style="margin:0 0 12px;padding:10px 12px;border:1px solid #eee;border-radius:6px;">
            <div style="font-size:12px;font-weight:600;margin-bottom:6px;">Transfer overage</div>
            <label style="display:flex;align-items:center;gap:6px;font-size:13px;font-weight:400;cursor:pointer;">
                <input type="checkbox" name="linode_overage_enabled" value="1" @checked(!empty($overageEnabled))>
                Charge the customer for transfer over the plan's allowance
            </label>
            <div style="display:flex;flex-wrap:wrap;gap:12px;margin-top:8px;">
                <div>
                    <div style="font-size:11px;color:#555;">Linode egress cost / GB</div>
                    <input type="number" step="0.001" min="0" name="linode_egress_cost_gb" value="{{ number_format((float) ($egressCostGb ?? 0.005), 3, '.', '') }}" class="form-control" style="font-size:12px;max-width:120px;">
                </div>
                <div>
                    <div style="font-size:11px;color:#555;">Your markup / GB</div>
                    <input type="number" step="0.001" min="0" name="linode_egress_markup_gb" value="{{ number_format((float) ($egressMarkupGb ?? 0), 3, '.', '') }}" class="form-control" style="font-size:12px;max-width:120px;">
                </div>
                <div>
                    <div style="font-size:11px;color:#555;">You charge / GB</div>
                    <div style="font-size:14px;font-weight:600;padding-top:6px;">${{ number_format((float) ($egressCostGb ?? 0) + (float) ($egressMarkupGb ?? 0), 3) }}</div>
                </div>
            </div>
            <div style="font-size:11px;color:#888;margin-top:6px;">Linode bills transfer overage by region - if you offer several, enter the highest cost among them (the region list is above). The module raises a PNLCS charge at this rate once the unbilled overage reaches ${{ number_format(5, 0) }} (the remainder is billed when the monthly allowance resets). PNLCS's own per-MB overage cannot express rates below $0.1024/GB, so it is not used for this.</div>
            @if(!empty($coreOverageEnabled))
            <div style="font-size:11px;color:#b45309;background:#fff8c5;border:1px solid #eac54f;border-radius:6px;padding:8px;margin-top:8px;">
                <div style="font-weight:600;">PNLCS's built-in overage is also enabled on this product{{ !empty($coreOverageRateGb) ? ' ($'.number_format((float) $coreOverageRateGb, 4, '.', '').'/GB recorded)' : '' }} - it bills the same transfer again.</div>
                <label style="display:flex;align-items:center;gap:6px;font-weight:400;cursor:pointer;margin-top:6px;color:#7c4a03;">
                    <input type="checkbox" name="disable_core_overage" value="1"> Turn off PNLCS's built-in overage (save to apply)
                </label>
            </div>
            @endif
        </div>

        <div class="form-group" style="margin-bottom:12px;">
            <label class="form-label" style="font-size:11px;">SSH public keys <span style="color:#888;font-weight:400;">(one per line, optional)</span></label>
            <textarea name="linode_ssh_keys" rows="3" class="form-control" style="font-size:12px;font-family:monospace;" placeholder="ssh-ed25519 AAAA... you@example.com">{{ $cfg['linode_ssh_keys'] ?? '' }}</textarea>
            <div style="font-size:11px;color:#888;margin-top:4px;">When keys are given, they are installed on the instance alongside the generated root password.</div>
        </div>

        <div class="form-group" style="margin-bottom:0;">
            <label class="form-label" style="font-size:11px;">Cloud-init user data <span style="color:#888;font-weight:400;">(optional)</span></label>
            <textarea name="linode_user_data" rows="3" class="form-control" style="font-size:12px;font-family:monospace;" placeholder="#cloud-config&#10;packages:&#10;  - nginx">{{ $cfg['linode_user_data'] ?? '' }}</textarea>
        </div>

        <hr style="margin:16px 0;border:none;border-top:1px solid #eee;">

        <div style="font-size:12px;font-weight:600;margin-bottom:8px;">Customer order form</div>
        <p style="font-size:11px;color:#888;margin:0 0 8px;">
            What the customer can choose when ordering. The fields are asked on the order form and read when the server is built.
        </p>

        <div style="display:flex;flex-wrap:wrap;gap:14px;margin-bottom:10px;">
            @foreach(['hostname' => 'Hostname', 'root_password' => 'Root password', 'ssh_keys' => 'SSH keys', 'user_data' => 'Cloud-init user data'] as $key => $label)
            <label style="display:flex;align-items:center;gap:6px;font-size:13px;font-weight:400;cursor:pointer;">
                <input type="checkbox" name="order_field_{{ $key }}" value="1" @checked(!empty($orderFields[$key]))> {{ $label }}
            </label>
            @endforeach
        </div>

        <div style="display:flex;flex-wrap:wrap;gap:14px;margin-bottom:10px;">
            <label style="display:flex;align-items:center;gap:6px;font-size:13px;font-weight:400;cursor:pointer;">
                <input type="checkbox" name="order_option_region" value="1" @checked(!empty($orderOptions['region']))> Region choice
            </label>
            <label style="display:flex;align-items:center;gap:6px;font-size:13px;font-weight:400;cursor:pointer;">
                <input type="checkbox" name="order_option_image" value="1" @checked(!empty($orderOptions['image']))> Operating system choice
            </label>
        </div>

        <div class="form-group" style="margin-bottom:10px;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">
                <label class="form-label" style="font-size:11px;margin:0;">Regions the customer can choose <span style="color:#888;font-weight:400;">(none selected = every region available for the plan)</span></label>
                @if(!empty($regions))
                <button type="button" data-select-all-regions aria-controls="linode-order-regions" style="font-size:11px;line-height:1.4;padding:2px 8px;border:1px solid #d5dce5;border-radius:4px;background:transparent;color:inherit;cursor:pointer;flex:0 0 auto;">Select all available</button>
                @endif
            </div>
            @if(!empty($regions))
            <div id="linode-order-regions" style="max-height:200px;overflow:auto;border:1px solid #ddd;border-radius:6px;padding:6px 10px;margin-top:4px;">
                @foreach($regions as $regionId => $regionLabel)
                @php($available = $regionAvailability[$regionId] ?? null)
                <label style="display:flex;align-items:center;gap:6px;font-size:12px;font-weight:400;padding:3px 0;cursor:pointer;">
                    <input type="checkbox" name="order_regions[]" value="{{ $regionId }}" @checked(in_array((string) $regionId, (array) ($orderRegions ?? []), true)) @if($available === false) disabled @endif data-region-available="{{ $available === false ? '0' : '1' }}">
                    {{ $regionLabel }}@if($available === false) <span style="color:#b45309;">&mdash; not available for this plan</span>@elseif($available === true) <span style="color:#888;">&mdash; available</span>@endif
                </label>
                @endforeach
            </div>
            @else
            <input type="text" name="order_regions_text" class="form-control" style="font-size:12px;" placeholder="us-east, eu-west (leave empty for all)">
            @endif
        </div>

        <div class="form-group" style="margin-bottom:0;">
            <label class="form-label" style="font-size:11px;">Operating systems the customer can choose <span style="color:#888;font-weight:400;">(none selected = every deployable image; deprecated and Kubernetes images are never listed)</span></label>
            @if(!empty($images))
            <div style="max-height:240px;overflow:auto;border:1px solid #ddd;border-radius:6px;padding:6px 10px;">
                @foreach($images as $imageId => $imageLabel)
                <label style="display:flex;align-items:center;gap:6px;font-size:12px;font-weight:400;padding:3px 0;cursor:pointer;">
                    <input type="checkbox" name="order_images[]" value="{{ $imageId }}" @checked(in_array((string) $imageId, (array) ($orderImages ?? []), true))>
                    {{ $imageLabel }}
                </label>
                @endforeach
            </div>
            @else
            <input type="text" name="order_images_text" class="form-control" style="font-size:12px;" placeholder="linode/ubuntu24.04, ... (leave empty for all)">
            @endif
        </div>
    </div>
</div>

<style>
    @media (max-width: 900px) {
        [data-module-card="linode"] .linode-admin-grid { grid-template-columns: repeat(2, minmax(0, 1fr)) !important; }
    }
    @media (max-width: 560px) {
        [data-module-card="linode"] .linode-admin-grid { grid-template-columns: minmax(0, 1fr) !important; }
    }
</style>

<script>
(function () {
    function ready() {
        var moduleSelect = document.querySelector('select[name="server_type"]');
        var card = document.querySelector('[data-module-card="linode"]');
        if (! moduleSelect || ! card) { return; }
        function apply() {
            var on = moduleSelect.value === 'linode';
            card.style.display = on ? '' : 'none';
            card.querySelectorAll('input,select,textarea').forEach(function (field) {
                field.disabled = ! on || field.getAttribute('data-region-available') === '0';
            });
        }
        moduleSelect.addEventListener('change', apply);
        apply();

        var selectAllRegions = card.querySelector('[data-select-all-regions]');
        if (selectAllRegions) {
            selectAllRegions.addEventListener('click', function (event) {
                event.preventDefault();
                card.querySelectorAll('input[type="checkbox"][name="order_regions[]"]').forEach(function (box) {
                    if (box.disabled || box.getAttribute('data-region-available') === '0') { return; }
                    box.checked = true;
                    box.dispatchEvent(new Event('change', { bubbles: true }));
                });
            });
        }

        var slug = card.querySelector('[data-slug-input]');
        var preview = card.querySelector('[data-slug-preview]');
        if (slug && preview) {
            slug.addEventListener('input', function () {
                var value = slug.value.trim().toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
                preview.textContent = preview.getAttribute('data-slug-base') + '/' + (value || @js($product->slug));
            });
        }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', ready);
    } else {
        ready();
    }
})();
</script>
