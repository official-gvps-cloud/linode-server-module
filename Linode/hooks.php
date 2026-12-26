<?php

/**
 * Linode module hooks.
 *
 * The standard server form has no per-type hostname default (the module
 * profile can only steer port and the credential fields), so this fills the
 * Add Server form's hostname with api.linode.com when the operator picks the
 * Linode type — only while the field is still empty, never over a typed one.
 */
add_hook('AdminAreaFooterOutput', 10, function () {
    if (! request()?->is('admin/config/servers') && ! request()?->is('admin/config/servers/*')) {
        return '';
    }

    return <<<'HTML'
<script>
(function () {
    function ready() {
        var form = document.querySelector('form[action$="/servers"]');
        var type = form ? form.querySelector('select[name="type"]') : null;
        var host = form ? form.querySelector('input[name="hostname"]') : null;
        if (!type || !host) { return; }
        function apply() {
            if (type.value === 'linode' && host.value.trim() === '') {
                host.value = 'api.linode.com';
            }
        }
        type.addEventListener('change', apply);
        apply();
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', ready);
    } else {
        ready();
    }
})();
</script>
HTML;
});

/**
 * The admin service edit form changes a product directly through
 * changePackage(), with no upgrade page preflight or consent control. Add the
 * same data-loss acknowledgement to that form when the routed service is a
 * Linode service with an active server and product. Resolved from the route
 * only: this hook never calls the provider API.
 */
add_hook('AdminAreaFooterOutput', 10, function () {
    $request = request();
    if (! $request || ! $request->isMethod('get') || ! $request->is('admin/services/*')) {
        return '';
    }

    $service = $request->route('service');
    if (! $service instanceof \App\Models\Service) {
        if (! is_numeric($service)) {
            return '';
        }
        $service = \App\Models\Service::with(['server', 'product'])->find((int) $service);
        if (! $service instanceof \App\Models\Service) {
            return '';
        }
    }

    $service->loadMissing('server', 'product');
    $server = $service->server;
    $product = $service->product;
    if (! $server || ! $product || ! $server->active || $server->disabled) {
        return '';
    }

    $type = strtolower((string) ($server->type ?: $product->server_type));
    if ($type !== 'linode') {
        return '';
    }

    $status = strtolower((string) $service->status);
    if (! in_array($status, ['active', 'suspended'], true)) {
        return '';
    }

    return <<<'HTML'
<script>
(function () {
    function ready() {
        document.querySelectorAll('form').forEach(function (form) {
            if ((form.getAttribute('method') || '').toLowerCase() !== 'post') { return; }
            var method = form.querySelector('input[name="_method"]');
            if (!method || String(method.value).toUpperCase() !== 'PUT') { return; }
            if (!form.querySelector('select[name="product_id"]')) { return; }
            if (form.querySelector('input[name="linode_confirm_loss"]')) { return; }

            var label = document.createElement('label');
            label.style.cssText = 'display:flex; gap:8px; align-items:flex-start; font-size:13px; margin:12px 0 0;';
            var box = document.createElement('input');
            box.type = 'checkbox';
            box.name = 'linode_confirm_loss';
            box.value = '1';
            box.style.marginTop = '2px';
            var note = document.createElement('span');
            note.textContent = 'Only required when this change removes Backups or the Private IPv4 address. Tick to acknowledge the data loss.';
            label.appendChild(box);
            label.appendChild(note);

            var submit = form.querySelector('button[type="submit"], input[type="submit"]');
            if (submit) { form.insertBefore(label, submit); } else { form.appendChild(label); }
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', ready);
    } else {
        ready();
    }
})();
</script>
HTML;
});

/**
 * Guard and bind data-loss acknowledgements on Upgrades. The creating
 * listener refuses an unacknowledged same-product option loss before core
 * inserts or invoices it; the created listener binds a confirmed
 * acknowledgement to the Upgrade core has just accepted. Registering after
 * creation (rather than recording in packageChangeProblems()) means a
 * request core refuses - pending upgrade, open renewal invoice, no price for
 * the cycle - never replaces another upgrade's consent, and a consent can
 * only authorize the upgrade it was captured for. Same-product option
 * upgrades go through the same events, so an acknowledgement survives
 * deferred payment too.
 */
$linodeRegisterUpgradeConsent = function () {
    /**
     * The same-product option path has no packageChangeProblems() preflight:
     * OptionUpgradeService inserts the Upgrade before the module is asked.
     * Refuse an unacknowledged loss here, before the insert, so core does not
     * commit or invoice it. Scoped to a client POST to .../options and to
     * services actually served by this module.
     */
    \App\Models\Upgrade::creating(function ($upgrade) {
        if ((string) $upgrade->type !== 'configoptions') {
            return;
        }

        $request = request();
        if (! $request || ! $request->isMethod('post') || ! $request->is('client/services/*/options')) {
            return;
        }

        $routeService = $request->route('service');
        if ($routeService !== null) {
            $routeId = $routeService instanceof \App\Models\Service
                ? $routeService->getKey()
                : (is_numeric($routeService) ? (int) $routeService : null);
            if ($routeId !== null && (int) $routeId !== (int) $upgrade->rel_id) {
                return;
            }
        }

        try {
            $service = \App\Models\Service::with('product')->find($upgrade->rel_id);
            if (! $service) {
                return;
            }
            $module = app(\App\Services\ProvisioningService::class)->resolveModule($service);
            if ($module instanceof \Modules\Servers\Linode\LinodeModule) {
                $module->guardOptionUpgradeConsent($upgrade);
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Linode: could not preflight upgrade consent', [
                'service' => $upgrade->rel_id,
                'error' => $e->getMessage(),
            ]);
        }
    });

    \App\Models\Upgrade::created(function ($upgrade) {
        if (! in_array((string) $upgrade->type, ['product', 'configoptions'], true)) {
            return;
        }
        if (! request()?->isMethod('post')) {
            return;
        }

        try {
            $service = \App\Models\Service::with('product')->find($upgrade->rel_id);
            if (! $service) {
                return;
            }
            $module = app(\App\Services\ProvisioningService::class)->resolveModule($service);
            if ($module instanceof \Modules\Servers\Linode\LinodeModule) {
                $module->recordUpgradeConsent($upgrade);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Linode: could not record upgrade consent', [
                'upgrade' => $upgrade->id,
                'error' => $e->getMessage(),
            ]);
        }
    });
};

if (app()->isBooted()) {
    $linodeRegisterUpgradeConsent();
} else {
    app()->booted($linodeRegisterUpgradeConsent);
}
unset($linodeRegisterUpgradeConsent);

/**
 * Reconcile a completed Upgrade against a package change the module could
 * not finish. The updated listener only writes a staff-visible alert when
 * the service still carries a pending marker; it never calls the provider.
 */
$linodeRegisterUpgradeReconcile = function () {
    \App\Models\Upgrade::updated(function ($upgrade) {
        if ((string) $upgrade->status !== 'completed') {
            return;
        }

        try {
            $service = \App\Models\Service::with('product')->find($upgrade->rel_id);
            if (! $service) {
                return;
            }
            $module = app(\App\Services\ProvisioningService::class)->resolveModule($service);
            if ($module instanceof \Modules\Servers\Linode\LinodeModule) {
                $module->reconcilePackageChange($upgrade, $service);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Linode: could not reconcile completed upgrade', [
                'upgrade' => $upgrade->id,
                'error' => $e->getMessage(),
            ]);
        }
    });
};

if (app()->isBooted()) {
    $linodeRegisterUpgradeReconcile();
} else {
    app()->booted($linodeRegisterUpgradeReconcile);
}
unset($linodeRegisterUpgradeReconcile);

/**
 * Region and operating system are not changed from the Upgrade / Downgrade
 * page: the instance resize does not move a server between regions, and the
 * OS is changed by reinstalling from the service page. Both fields are hidden
 * rather than removed, so their current values are still posted, unchanged,
 * with the rest of the options - a missing option reads as giving it up, and
 * the upgrade refuses reductions.
 */
add_hook('ClientAreaHeadOutput', 10, function () {
    if (! request()?->is('client/services/*/upgrade')) {
        return '';
    }

    $ids = \App\Models\ConfigOption::query()
        ->where(fn ($query) => $query
            ->where('option_name', 'like', 'linode_region|%')
            ->orWhere('option_name', 'like', 'linode_image|%'))
        ->pluck('id')
        ->map(fn ($id) => (int) $id)
        ->all();

    // The same option is linked to every plan, so one id covers uopt- and popt-.
    $fields = implode(',', array_map(fn (int $id) => '#uopt-'.$id.',#popt-'.$id, $ids));
    $groups = implode(',', array_map(fn (int $id) => '.form-group:has(#uopt-'.$id.'),.form-group:has(#popt-'.$id.')', $ids));
    $style = $groups !== '' ? "<style>{$groups}{display:none!important}</style>" : '';
    $fieldList = json_encode($fields, JSON_UNESCAPED_SLASHES);

    // Match the actual backup/private-IP option ids in config_options
    // controls, so a custom option label still gets the acknowledgement.
    $lossOptionIds = \App\Models\ConfigOption::query()
        ->where(fn ($query) => $query
            ->where('option_name', 'like', 'linode_backups|%')
            ->orWhere('option_name', 'like', 'linode_private_ip|%'))
        ->orderBy('id')
        ->pluck('id')
        ->map(fn ($id) => (int) $id)
        ->values()
        ->all();
    $lossOptionIdList = json_encode($lossOptionIds, JSON_UNESCAPED_SLASHES);

    return $style.<<<HTML
<script>
(function () {
    var fields = {$fieldList};
    var lossOptionIds = {$lossOptionIdList};
    function hide() {
        if (!fields) { return; }
        document.querySelectorAll(fields).forEach(function (field) {
            var group = field.closest('.form-group');
            if (group) { group.style.display = 'none'; }
        });
    }

    // Core disables every plan radio whose packageChangeProblems() returned
    // problems. Only a product blocked by a data loss (and not also by a
    // region mismatch or any other problem) may be unlocked by ticking the
    // acknowledgement.
    function lossBlocked(radio) {
        var option = radio.closest ? radio.closest('.pn-upgrade-option') : null;
        if (!option) { return false; }
        var alert = option.querySelector('.pn-alert-danger');
        if (!alert) { return false; }
        var text = alert.textContent || '';
        if (text.indexOf('Region mismatch') !== -1) { return false; }
        return text.indexOf('Backups will be turned off') !== -1
            || text.indexOf('Private IPv4 address will be released') !== -1;
    }

    // Only the two upgrade forms this module gates: the plan upgrade form
    // and the same-product option form. The option form may contain only
    // select controls, so match every control name, not just <input>.
    function isUpgradeForm(form) {
        var action = (form.getAttribute('action') || '').split('?')[0];
        if (! /\/services\/\d+\/(upgrade|options)$/.test(action)) { return false; }
        return form.querySelector('[name="new_product_id"], [name^="config_options["]') !== null;
    }

    function hasLossControl(form) {
        for (var i = 0; i < lossOptionIds.length; i++) {
            if (form.querySelector('[name="config_options[' + lossOptionIds[i] + ']"]')) { return true; }
        }
        return false;
    }

    // PNLCS has no acknowledgement control for a package's loss warnings, so
    // this module adds one inside the form that owns the change: checking it
    // enables the plan radios packageChangeProblems() blocked for a data loss
    // and posts linode_confirm_loss with that form.
    function consent() {
        var forms = [];
        document.querySelectorAll('form').forEach(function (form) {
            if (isUpgradeForm(form)) { forms.push(form); }
        });

        forms.forEach(function (form) {
            if (form.querySelector('input[name="linode_confirm_loss"]')) { return; }
            var submit = form.querySelector('button[type="submit"], input[type="submit"]');
            if (!submit) { return; }
            var text = (form.textContent || '').toLowerCase();
            if (!hasLossControl(form) && text.indexOf('backup') === -1 && text.indexOf('private ipv4') === -1) { return; }

            var label = document.createElement('label');
            label.style.cssText = 'display:flex; gap:8px; align-items:flex-start; font-size:12.5px; margin:0 0 12px;';
            var box = document.createElement('input');
            box.type = 'checkbox';
            box.name = 'linode_confirm_loss';
            box.value = '1';
            box.style.marginTop = '2px';
            var note = document.createElement('span');
            note.textContent = 'I understand that this change can permanently delete backups or release the private IPv4 address.';
            label.appendChild(box);
            label.appendChild(note);
            // Stay inside the owning form: before the submit row when the
            // button sits in one, else directly before the button itself.
            var anchor = submit.parentNode === form ? submit : submit.parentNode;
            form.insertBefore(label, anchor);

            var blocked = Array.prototype.slice.call(form.querySelectorAll('input[name="new_product_id"][disabled]'))
                .filter(lossBlocked);
            box.addEventListener('change', function () {
                blocked.forEach(function (radio) { radio.disabled = !box.checked; });
            });
        });
    }

    function ready() { hide(); consent(); }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', ready);
    } else {
        ready();
    }
})();
</script>
HTML;
});


/**
 * The store configure page renders the Linode "Operating system" option as a
 * plain select. This upgrades it to the OS cards in place, client-side, so
 * the core select (and its price logic) keeps working.
 */
add_hook('ClientAreaHeadOutput', 10, function () {
    if (request()?->is('client/store')) {
        $cards = \Modules\Servers\Linode\StorePlans::cards();

        return $cards === [] ? '' : view()->file(__DIR__.'/resources/views/store-plans.blade.php', compact('cards'))->render();
    }

    if (! request()?->is('client/store/configure/*')) {
        return '';
    }

    $logos = __DIR__.'/os-logos.php';

    // The order questions' descriptions are stored on the fields but the core
    // checkout partial does not print them; show them under each control.
    $fieldHints = [];
    $rootPasswordIds = [];
    $product = request()->route('product');
    if (! $product instanceof \App\Models\Product || $product->server_type !== 'linode') {
        return '';
    }
    foreach (\App\Models\CustomField::productFields((int) $product->id)->get() as $field) {
        $description = trim((string) $field->description);
        if ($description !== '') {
            $fieldHints[(int) $field->id] = $description;
        }
        if (in_array($field->field_name, ['Root password', 'linode_root_password'], true)) {
            $rootPasswordIds[] = (int) $field->id;
        }
    }

    // A validation redirect (CartController's withInput()) would otherwise
    // repopulate the root password into the custom-field HTML. The module's
    // view creator on client.partials.custom-fields strips it before that
    // partial's old() call (Blade captures the content section before this
    // head hook runs); this second pass keeps the session clean for any
    // other render that reads the flashed input.
    if ($rootPasswordIds !== [] && app()->bound('session') && session()->has('_old_input')) {
        $oldInput = session()->get('_old_input');
        if (is_array($oldInput) && is_array($oldInput['custom_fields'] ?? null)) {
            foreach ($rootPasswordIds as $id) {
                unset($oldInput['custom_fields'][$id], $oldInput['custom_fields'][(string) $id]);
            }
            session()->put('_old_input', $oldInput);
        }
    }

    return view()->file(__DIR__.'/resources/views/checkout-os-cards.blade.php', [
        'logos' => is_file($logos) ? require $logos : [],
        'fieldHints' => $fieldHints,
    ])->render().view()->file(__DIR__.'/resources/views/checkout-wizard.blade.php')->render()
        .view()->file(__DIR__.'/resources/views/checkout-region-map.blade.php')->render()
        .view()->file(__DIR__.'/resources/views/checkout-root-password.blade.php', [
            'rootPasswordIds' => $rootPasswordIds,
        ])->render();
});
