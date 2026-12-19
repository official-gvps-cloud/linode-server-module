{{-- PNLCS renders the Linode "Operating system" configurable option as a
     plain select on the store configure page. This upgrades it to the same
     OS cards the service panel uses without touching core: the select stays
     in the form (hidden, still enabled) so the posted value and the price
     logic are unchanged. --}}
<style>
    .linode-os-original{position:absolute!important;width:1px!important;height:1px!important;padding:0!important;margin:-1px!important;overflow:hidden!important;clip:rect(0 0 0 0)!important;clip-path:inset(50%)!important;white-space:nowrap!important;border:0!important}
    .linode-os-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px;margin-top:6px}
    .linode-os-card{display:flex;flex-direction:column;gap:6px;min-width:0;padding:8px 10px;border:1px solid var(--border,#e2e8f0);border-radius:12px}
    .linode-os-card[data-active="true"]{border-color:#ef4444;box-shadow:inset 0 0 0 1px #ef4444}
    .linode-os{display:flex;align-items:center;gap:8px;min-width:0;padding:0;border:0;background:transparent;font-weight:700;font-size:12.5px;color:inherit;cursor:pointer;text-align:left}
    .linode-os-dot{width:14px;height:14px;flex:0 0 auto;border-radius:50%;border:2px solid var(--border,#cbd5e1)}
    .linode-os[aria-pressed="true"] .linode-os-dot{border-color:#ef4444;box-shadow:inset 0 0 0 3px #ef4444}
    .linode-os-icon{width:24px;height:24px;flex:0 0 auto;border-radius:7px;display:inline-flex;align-items:center;justify-content:center;font-weight:800;background:var(--bg,#f8fafc);border:1px solid var(--border,#e2e8f0)}
    .linode-os-icon svg{display:block;width:15px;height:15px}
    .linode-os-name{min-width:0;overflow-wrap:anywhere}
    .linode-os-versions{width:100%;height:auto;padding:4px 8px;font-size:12px}
    .linode-field-hint{margin-top:4px;font-size:12px;color:var(--muted,#64748b)}
</style>
<script>
(function () {
    var logos = @js($logos);
    var fieldHints = @js($fieldHints);

    function svgIcon(logo) {
        var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('fill', 'currentColor');
        svg.setAttribute('aria-hidden', 'true');
        var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        path.setAttribute('d', logo.path);
        svg.appendChild(path);

        return svg;
    }

    function ready() {
        // The order questions' own descriptions, under each control. This
        // runs on DOM ready: the fields are further down the page than the
        // head where the script is printed.
        Object.keys(fieldHints).forEach(function (id) {
            var input = document.getElementById('custom_field_' + id);
            if (! input || ! fieldHints[id]) { return; }
            var hint = document.createElement('div');
            hint.className = 'linode-field-hint';
            hint.textContent = fieldHints[id];
            var group = input.closest('.form-group') || input.parentNode;
            group.appendChild(hint);
        });

        var select = document.querySelector('select.config-option[data-name="Operating system"]');
        if (! select || select.dataset.linodeOsCards) {
            return;
        }
        select.dataset.linodeOsCards = '1';

        var groups = {};
        Array.prototype.forEach.call(select.options, function (option) {
            var text = (option.textContent || '').trim();
            var match = /^(.*?)\s+(\d.*)$/.exec(text);
            var family = match ? match[1] : text;
            family = family.replace(/^openSUSE Leap$/i, 'openSUSE');
            var version = match ? match[2] : text;
            var key = family.toLowerCase();
            if (! groups[key]) { groups[key] = { label: family, versions: [] }; }
            groups[key].versions.push({ value: option.value, label: version });
        });

        var keys = Object.keys(groups);
        if (keys.length === 0) {
            return;
        }
        var activeKey = keys[0];
        keys.forEach(function (key) {
            if (groups[key].versions.some(function (version) { return version.value === select.value; })) {
                activeKey = key;
            }
        });

        var picker = document.createElement('div');
        picker.className = 'linode-os-cards';
        var cards = {};

        function activate(key) {
            keys.forEach(function (other) {
                var on = other === key;
                cards[other].setAttribute('data-active', on ? 'true' : 'false');
                cards[other].querySelector('.linode-os').setAttribute('aria-pressed', on ? 'true' : 'false');
            });
        }

        keys.forEach(function (key) {
            var group = groups[key];
            var card = document.createElement('div');
            card.className = 'linode-os-card';

            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'linode-os';
            button.setAttribute('aria-pressed', 'false');

            var dot = document.createElement('span');
            dot.className = 'linode-os-dot';
            dot.setAttribute('aria-hidden', 'true');
            button.appendChild(dot);

            var icon = document.createElement('span');
            icon.className = 'linode-os-icon';
            icon.setAttribute('aria-hidden', 'true');
            if (logos[key]) {
                icon.style.color = logos[key].color;
                icon.appendChild(svgIcon(logos[key]));
            } else {
                icon.textContent = group.label.charAt(0);
            }
            button.appendChild(icon);

            var name = document.createElement('span');
            name.className = 'linode-os-name';
            name.textContent = group.label;
            button.appendChild(name);

            var versions = document.createElement('select');
            versions.className = 'form-control linode-os-versions';
            versions.setAttribute('aria-label', group.label + ' version');
            group.versions.forEach(function (version) {
                var option = document.createElement('option');
                option.value = version.value;
                option.textContent = version.label;
                option.selected = version.value === select.value;
                versions.appendChild(option);
            });

            // Picking a card selects its version; changing a version selects
            // its card. Either way the hidden core select is updated and its
            // change event fired, so the order price follows.
            function choose() {
                if (select.value === versions.value && card.dataset.active === 'true') return;
                activate(key);
                select.value = versions.value;
                select.dispatchEvent(new Event('change', { bubbles: true }));
            }
            button.addEventListener('click', choose);
            // Opening a dropdown also selects its card, even for a single
            // version or when choosing the already displayed version.
            versions.addEventListener('pointerdown', function (event) {
                if (event.button === 0) choose();
            });
            versions.addEventListener('click', choose);
            versions.addEventListener('change', choose);

            card.appendChild(button);
            card.appendChild(versions);
            picker.appendChild(card);
            cards[key] = card;
        });

        select.classList.add('linode-os-original');
        select.parentNode.insertBefore(picker, select.nextSibling);
        activate(activeKey);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', ready);
    } else {
        ready();
    }
})();
</script>
