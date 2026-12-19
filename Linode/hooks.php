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

    if ($ids === []) {
        return '';
    }

    // The same option is linked to every plan, so one id covers uopt- and popt-.
    $fields = implode(',', array_map(fn (int $id) => '#uopt-'.$id.',#popt-'.$id, $ids));
    $groups = implode(',', array_map(fn (int $id) => '.form-group:has(#uopt-'.$id.'),.form-group:has(#popt-'.$id.')', $ids));

    return <<<HTML
<style>{$groups}{display:none!important}</style>
<script>
(function () {
    function hide() {
        document.querySelectorAll('{$fields}').forEach(function (field) {
            var group = field.closest('.form-group');
            if (group) { group.style.display = 'none'; }
        });
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', hide);
    } else {
        hide();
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
    $product = request()->route('product');
    if (! $product instanceof \App\Models\Product || $product->server_type !== 'linode') {
        return '';
    }
    foreach (\App\Models\CustomField::productFields((int) $product->id)->get() as $field) {
        $description = trim((string) $field->description);
        if ($description !== '') {
            $fieldHints[(int) $field->id] = $description;
        }
    }

    return view()->file(__DIR__.'/resources/views/checkout-os-cards.blade.php', [
        'logos' => is_file($logos) ? require $logos : [],
        'fieldHints' => $fieldHints,
    ])->render().view()->file(__DIR__.'/resources/views/checkout-wizard.blade.php')->render()
        .view()->file(__DIR__.'/resources/views/checkout-region-map.blade.php')->render();
});
