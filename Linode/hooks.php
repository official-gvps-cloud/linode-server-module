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
 * The store configure page renders the Linode "Operating system" option as a
 * plain select. This upgrades it to the OS cards in place, client-side, so
 * the core select (and its price logic) keeps working.
 */
add_hook('ClientAreaHeadOutput', 10, function () {
    if (! request()?->is('client/store/configure/*')) {
        return '';
    }

    $logos = __DIR__.'/os-logos.php';

    // The order questions' descriptions are stored on the fields but the core
    // checkout partial does not print them; show them under each control.
    $fieldHints = [];
    $product = request()->route('product');
    if ($product instanceof \App\Models\Product) {
        foreach (\App\Models\CustomField::productFields((int) $product->id)->get() as $field) {
            $description = trim((string) $field->description);
            if ($description !== '') {
                $fieldHints[(int) $field->id] = $description;
            }
        }
    }

    return view()->file(__DIR__.'/resources/views/checkout-os-cards.blade.php', [
        'logos' => is_file($logos) ? require $logos : [],
        'fieldHints' => $fieldHints,
    ])->render();
});
