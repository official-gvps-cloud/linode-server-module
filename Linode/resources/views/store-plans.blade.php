<script>
document.addEventListener('DOMContentLoaded', function () {
    const cards = @js($cards);
    const currency = @js(display_currency_affixes());
    document.querySelectorAll('.pn-product-card a[href]').forEach(link => {
        const plan = cards[link.pathname];
        const card = link.closest('.pn-product-card');
        if (!plan || card.querySelector('.pn-res')) return;
        const list = document.createElement('ul');
        list.className = 'pn-res';
        const price = card.querySelector('.pn-product-price')?.firstChild;
        function updateCard() {
            const url = new URL(link.href);
            let total = plan.base;
            for (const picker of list.querySelectorAll('select')) {
                if (picker.value) url.searchParams.set(picker.dataset.param, picker.value);
                else url.searchParams.delete(picker.dataset.param);
                total += plan.prices[picker.value] || 0;
            }
            link.href = url.href;
            if (plan.base !== null && price?.nodeType === Node.TEXT_NODE) {
                const [whole, fraction] = total.toFixed(2).split('.');
                price.textContent = currency.prefix + whole.replace(/\B(?=(\d{3})+(?!\d))/g, currency.thousands)
                    + currency.decimal + fraction + currency.suffix + ' ';
            }
        }
        for (const [icon, value, feature] of plan.rows) {
            const item = document.createElement('li');
            const symbol = document.createElement('i');
            symbol.className = icon;
            symbol.setAttribute('aria-hidden', 'true');
            item.append(symbol);
            if (typeof value === 'string') {
                item.append(value);
            } else {
                const picker = document.createElement('select');
                picker.className = 'form-control';
                picker.style.cssText = 'min-width:0;flex:1;font-size:inherit';
                picker.setAttribute('aria-label', feature);
                picker.dataset.param = feature === 'Backups' ? 'vps_backups' : 'vps_private_ip';
                for (const [id, label] of Object.entries(value)) picker.add(new Option(label, id));
                item.append(picker);
            }
            list.append(item);
        }
        const spacer = link.previousElementSibling;
        if (spacer?.matches('div:empty')) spacer.replaceWith(list);
        else link.before(list);
        list.addEventListener('change', updateCard);
        window.addEventListener('pageshow', updateCard);
        updateCard();
    });
});
</script>
