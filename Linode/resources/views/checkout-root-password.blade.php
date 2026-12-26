{{-- Mask the root-password custom field on its own, independently of the
     checkout wizard: the wizard returns early on themes or forms it does not
     recognise, and without JavaScript the field must still not be shown in
     clear text. The hook already removed the repopulated value. --}}
@if($rootPasswordIds !== [])
<style>
@foreach($rootPasswordIds as $id)
#custom_field_{{ $id }}{-webkit-text-security:disc}
@endforeach
</style>
<script>
(function () {
    var ids = @json($rootPasswordIds);
    function mask() {
        ids.forEach(function (id) {
            var input = document.getElementById('custom_field_' + id);
            if (input && input.tagName === 'INPUT' && input.type !== 'password') {
                input.type = 'password';
                input.autocomplete = 'new-password';
            }
        });
    }
    mask();
    if (window.MutationObserver && document.documentElement) {
        new MutationObserver(mask).observe(document.documentElement, {childList: true, subtree: true});
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', mask);
    }
})();
</script>
@endif
