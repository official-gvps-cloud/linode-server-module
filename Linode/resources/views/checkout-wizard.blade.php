{{-- Enhance the existing PNLCS form. Keep every named input and the pricing
     summary in place so the server and other checkout hooks see the same form. --}}
<style>
    .ln-setup {
        --ln-accent:var(--cz-link,var(--primary,#246bb2));
        --ln-line:var(--cz-line,var(--border,#d5dce5));
        --ln-soft:var(--cz-primary-soft,var(--bg,#edf5ff));
    }
    .ln-setup [data-ln-hidden] {display:none!important}
    .ln-steps {scroll-margin-top:90px}
    .ln-setup .config-layout > div {min-width:0;overflow-wrap:anywhere}
    .ln-setup .config-layout .pn-card {padding:0!important}
    .ln-setup .config-layout .pn-card-header {margin:0!important;padding:14px 18px!important;font-weight:600}
    .ln-setup .config-layout .pn-card-body {padding:18px!important}
    .ln-steps {display:flex;align-items:center;margin:0 0 20px;padding:14px 20px;gap:14px;border:1px solid var(--ln-line);border-radius:14px;background:var(--cz-card,var(--card,transparent))}
    .ln-steps button,.ln-back {display:flex;align-items:center;gap:9px;border:0;background:none;color:inherit;font:inherit;font-weight:600;cursor:pointer;padding:4px}
    .ln-steps button:disabled {cursor:default;color:var(--cz-muted,var(--muted,inherit))}
    .ln-steps button:not(:disabled),.ln-back {color:var(--ln-accent)}
    .ln-steps span {display:grid;place-items:center;width:30px;height:30px;border-radius:50%;border:1px solid var(--ln-line);font-size:14px}
    .ln-steps button:not(:disabled) span {background:var(--ln-soft);border-color:currentColor}
    .ln-steps [aria-current] span {outline:2px solid currentColor;outline-offset:2px}
    .ln-steps i {flex:1;height:1px;background:var(--ln-line)}
    .ln-actions {display:flex;gap:12px;align-items:center;margin-top:16px}
    .ln-actions .btn {margin-inline-start:auto}
    .ln-setup .order-summary {align-self:start}
    .ln-setup .summary-row {gap:12px;border-color:var(--ln-line)}
    .ln-setup .summary-row span:last-child {text-align:end;min-width:0}
    .ln-setup .cycle-options {grid-template-columns:repeat(auto-fit,minmax(min(145px,100%),1fr))}
    .ln-setup .cycle-option {border-radius:10px;border-color:var(--ln-line)}
    .ln-setup .cycle-option:is(.selected,:hover) {background:var(--ln-soft);border-color:var(--ln-accent)}
    .ln-setup .cycle-price {color:var(--ln-accent)}
    .ln-setup .ln-choice-grid {display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px;margin:16px 0}
    .ln-setup .ln-choice-grid > .form-group {min-width:0;margin:0!important;padding:13px 14px 14px;border:1px solid var(--ln-line);border-radius:12px;background:var(--cz-card,var(--card,transparent));transition:border-color .15s,box-shadow .15s}
    .ln-setup .ln-choice-grid > .form-group:focus-within {border-color:var(--ln-accent);box-shadow:0 0 0 3px var(--ln-soft)}
    .ln-setup .ln-choice-grid .form-label {display:block;margin:0 0 8px;font-size:12px;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:var(--cz-muted,var(--muted,#667085))}
    .ln-setup .ln-choice-grid .form-control {width:100%;margin:0}
    .ln-setup .ln-detail-grid {display:grid;grid-template-columns:repeat(auto-fit,minmax(min(235px,100%),1fr));gap:18px}
    .ln-setup .ln-detail-grid > .form-group {min-width:0;margin:0}
    .ln-setup .ln-detail-grid > .form-group:has(textarea) {grid-column:1/-1!important}
    .ln-setup .ln-field-hint {display:block;margin-top:6px;color:var(--cz-muted,var(--muted,#667085));font-size:12px;line-height:1.5}
    .ln-setup .ln-password-control {display:flex;gap:8px;align-items:center}
    .ln-setup .ln-password-control input {flex:1;min-width:0}
    .ln-setup .cycle-label {color:inherit}
    .ln-setup .linode-os-cards {grid-template-columns:repeat(auto-fit,minmax(min(180px,100%),1fr))}
    .ln-setup .cycle-option input[type=radio] {display:block;position:absolute;clip-path:inset(50%);width:1px;height:1px}
    .ln-setup .cycle-option:focus-within,.ln-setup button:focus-visible {outline:2px solid var(--ln-accent);outline-offset:3px}
    .ln-setup .linode-os-card[data-active=true],.ln-setup .linode-os[aria-pressed=true] .linode-os-dot {border-color:var(--ln-accent);box-shadow:inset 0 0 0 1px var(--ln-accent);background:var(--ln-soft)}
    .ln-setup .linode-os[aria-pressed=true] .linode-os-dot {box-shadow:inset 0 0 0 3px var(--ln-accent)}
    .ln-setup .config-layout.ln-review {display:block;max-width:640px;margin:auto}
    .ln-review .order-summary {position:static}
    @media(max-width:600px) {
        .ln-steps {padding:10px 6px;gap:2px;font-size:12px}
        .ln-steps button {flex-direction:column;gap:6px}
        .ln-steps i {margin-bottom:22px}
        .ln-setup .config-layout {grid-template-columns:minmax(0,1fr)}
    }
    @media(max-width:560px) {
        .ln-setup .ln-choice-grid {grid-template-columns:minmax(0,1fr)}
    }
</style>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('configForm');
    const layout = form?.querySelector(':scope > .config-layout');
    const fields = layout?.firstElementChild;
    const summary = layout?.querySelector(':scope > .order-summary');
    const submit = summary?.querySelector('button[type="submit"]');
    const cards = Array.from(fields?.children || []);
    if (!submit || fields === summary || !cards.length || form.classList.contains('ln-setup')
        || !cards.every(card => card.matches('.pn-card'))) return;

    const setup = cards.filter(card => card.querySelector('.cycle-options,.config-option,[name="addons[]"]'));
    if (!setup.length) return;
    // Only accept existing, visible choices from this product. A
    // validation redirect must keep the visitor's most recent form values.
    const params = new URLSearchParams(location.search);
    if (!@js(session()->hasOldInput('config_options'))) {
        for (const [param, name] of Object.entries({vps_region:'Region',vps_backups:'Backups',vps_private_ip:'Private IPv4'})) {
            const value = params.get(param);
            const select = fields.querySelector(`select.config-option[data-name="${name}"]`);
            if (!value || !select || !Array.from(select.options).some(o => !o.disabled && o.value === value)) continue;
            select.value = value;
            select.dispatchEvent(new Event('change', {bubbles:true}));
        }
    }
    // Linode orders never include a registrar flow. Hide its panel and exclude
    // its controls without touching the VPS hostname/custom fields or other layouts.
    const domainPanel = cards.find(card => card.querySelector('[name="domain_option"]') && card.querySelector('#domainInput'));
    if (domainPanel) {
        if (setup.includes(domainPanel) || domainPanel.querySelector('[name^="custom_fields["]')) return;
        domainPanel.setAttribute('data-ln-hidden', '');
        domainPanel.querySelectorAll('input,select,textarea,button').forEach(control => {
            control.disabled = true;
        });
    }
    const details = cards.filter(card => !setup.includes(card) && card !== domainPanel);
    const steps = [{label:'Configure', cards:setup}];
    if (details.length) steps.push({label:'Details', cards:details});
    steps.push({label:'Review', cards:[]});
    const last = steps.length - 1;
    let current = 0;

    function element(tag, className, text) {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = text || '';
        if (tag === 'button') node.type = 'button';
        return node;
    }
    const nav = element('nav', 'ln-steps');
    nav.setAttribute('aria-label', 'Configuration steps');
    steps.forEach((step, index) => {
        if (index) nav.append(element('i', ''));
        step.button = element('button', '', step.label);
        step.number = element('span', '');
        step.number.setAttribute('aria-hidden', 'true');
        step.button.prepend(step.number);
        step.button.addEventListener('click', () => show(index));
        nav.append(step.button);
    });
    const actions = element('div', 'ln-actions');
    const back = element('button', 'ln-back', '← Back');
    const next = element('button', 'btn btn-primary');
    actions.append(back, next);
    fields.append(actions);
    layout.before(nav);
    form.classList.add('ln-setup');

    // Improve existing native custom-field controls in place; their names,
    // native validation and submitted values remain untouched.
    const customInputs = fields.querySelectorAll('input[name^="custom_fields["],textarea[name^="custom_fields["],select[name^="custom_fields["]');
    const fieldCopy = [
        {terms:['hostname','linode_hostname'], label:'Hostname', hint:'Give your server a name, such as web-01.', fallback:'Leave blank to generate one.'},
        {terms:['root password','linode_root_password'], label:'Root password', hint:'Use at least 10 characters with letters and numbers.', fallback:'Leave blank to generate one.'},
        {terms:['ssh public keys','linode_ssh_keys'], label:'SSH public keys', hint:'Paste one public key per line. Never paste a private key.'},
        {terms:['cloud-init user data','linode_user_data'], label:'Cloud-init user data', hint:'Cloud-config or a script to run when your server first starts.'}
    ];
    const hostnameInputs = [];
    customInputs.forEach(input => {
        const wrap = input.closest('.form-group,.form-row,.mb-3') || input.parentElement;
        if (!wrap) return;
        const label = wrap.querySelector('label');
        const identity = label?.textContent.replace(/\s*\*$/, '').trim().toLowerCase();
        const copy = fieldCopy.find(item => item.terms.includes(identity));
        if (!copy) return;
        if (copy.terms[0] === 'hostname') {
            if (identity === 'hostname') hostnameInputs.unshift(input);
            else hostnameInputs.push(input);
        }
        label.textContent = copy.label + (input.required ? ' *' : ' (optional)');
        wrap.closest('.form-grid-2')?.classList.add('ln-detail-grid');
        const header = wrap.closest('.pn-card')?.querySelector('.pn-card-header');
        if (header) header.textContent = 'Server details';
        const hint = wrap.querySelector('.linode-field-hint') || element('small', '');
        hint.className = 'ln-field-hint';
        hint.textContent = copy.hint + (!input.required && copy.fallback ? ' ' + copy.fallback : '');
        if (input.id) hint.id = input.id + '-hint';
        if (input.id) input.setAttribute('aria-describedby', [input.getAttribute('aria-describedby'), hint.id].filter(Boolean).join(' '));
        input.after(hint);
        if (copy.terms[0] === 'root password') {
            input.type = 'password';
            input.autocomplete = 'new-password';
            if (!input.pattern) {
                input.pattern = '(?=.*[A-Za-z])(?=.*[0-9]).{10,}';
                input.title = copy.hint;
            }
            const row = element('div', 'ln-password-control', '');
            input.parentNode.insertBefore(row, input);
            row.append(input);
            const toggle = element('button', 'btn btn-secondary', 'Show');
            toggle.setAttribute('aria-label', 'Show root password');
            toggle.setAttribute('aria-pressed', 'false');
            toggle.addEventListener('click', () => {
                const showPassword = input.type === 'password';
                input.type = showPassword ? 'text' : 'password';
                toggle.textContent = showPassword ? 'Hide' : 'Show';
                toggle.setAttribute('aria-label', (showPassword ? 'Hide' : 'Show') + ' root password');
                toggle.setAttribute('aria-pressed', String(showPassword));
            });
            row.append(toggle);
        }
    });
    // Region (the map) comes first, then the two add-on choices side by side,
    // and the operating system stays below them. Native fields are only moved.
    const regionGroup = fields.querySelector('select.config-option[data-name="Region"]')?.closest('.form-group');
    const addonGroups = ['Backups', 'Private IPv4']
        .map(name => fields.querySelector(`select.config-option[data-name="${name}"]`)?.closest('.form-group'))
        .filter(Boolean);
    const optionsBody = regionGroup?.parentElement || addonGroups[0]?.parentElement;
    if (optionsBody) {
        if (regionGroup) optionsBody.insertBefore(regionGroup, optionsBody.firstElementChild);
        const choices = element('div', 'ln-choice-grid');
        addonGroups.forEach(group => choices.append(group));
        if (choices.children.length) {
            if (regionGroup) regionGroup.after(choices);
            else optionsBody.prepend(choices);
        }
    }

    const hostnameReview = element('div', 'summary-row');
    hostnameReview.append(element('span', '', 'Server hostname'));
    const hostnameValue = element('span', '');
    hostnameReview.append(hostnameValue);
    const domainRow = summary.querySelector('#summaryDomainRow');
    domainRow?.setAttribute('data-ln-hidden', '');
    (domainRow || summary.querySelector('#summaryExtras'))?.after(hostnameReview);

    function show(index, focus = true) {
        current = index;
        const review = index === last;
        steps.forEach((step, i) => {
            step.cards.forEach(card => card.toggleAttribute('data-ln-hidden', i !== index));
            step.button.disabled = i > index;
            step.number.textContent = i < index ? '✓' : String(i + 1);
            if (i === index) step.button.setAttribute('aria-current', 'step');
            else step.button.removeAttribute('aria-current');
        });
        fields.toggleAttribute('data-ln-hidden', review);
        layout.classList.toggle('ln-review', review);
        submit.toggleAttribute('data-ln-hidden', !review);
        back.toggleAttribute('data-ln-hidden', index === 0);
        if (review) submit.before(back);
        else {
            actions.prepend(back);
            next.textContent = (index + 1 === last ? 'Review order' : 'Continue') + ' →';
        }
        hostnameValue.textContent = hostnameInputs.map(input => input.value.trim()).find(Boolean) || 'Automatic';
        hostnameReview.toggleAttribute('data-ln-hidden', !review || !hostnameInputs.length);
        if (focus) {
            steps[index].button.focus({preventScroll:true});
            if (nav.getBoundingClientRect().top < 80) nav.scrollIntoView({block:'start'});
        }
    }
    function advance() {
        for (const card of steps[current].cards) {
            for (const field of card.querySelectorAll('input,textarea,select')) {
                if (!field.reportValidity()) return;
            }
        }
        show(current + 1);
    }
    back.addEventListener('click', () => show(current - 1));
    next.addEventListener('click', advance);
    form.addEventListener('keydown', event => {
        if (current < last && event.key === 'Enter' && !event.isComposing &&
            event.target.matches('input:not([type=button],[type=submit])')) {
            event.preventDefault();
            advance();
        }
    });
    form.addEventListener('submit', event => {
        if (current < last) {
            event.preventDefault();
            advance();
        }
    });
    // A final native validation failure must reveal the control before focus.
    form.addEventListener('invalid', event => {
        const index = steps.findIndex(step => step.cards.some(card => card.contains(event.target)));
        if (index >= 0 && index !== current &&
            event.target === form.querySelector('input:invalid,select:invalid,textarea:invalid')) show(index, false);
    }, true);
    const error = steps.findIndex(step => step.cards.some(card => card.querySelector('.is-invalid,.text-danger.text-sm,[aria-invalid=true]')));
    show(Math.max(0, error), false);
});
</script>
