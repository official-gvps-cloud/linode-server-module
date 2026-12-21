const test = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

const panel = readFileSync(join(__dirname, '..', 'resources', 'views', 'admin-panel.blade.php'), 'utf8');
const actions = [
    'serverResetSshHostKey',
    'serverRebaselineTransfer',
    'serverRetryPackageChange',
];

test('staff typed-confirm actions have dedicated forms', () => {
    for (const action of actions) {
        assert.ok(panel.includes(`[$service, '${action}']`), `missing typed form for ${action}`);
    }
    assert.equal((panel.match(/<form\b[^>]*data-linode-confirmation-form/g) || []).length, actions.length);
    assert.equal((panel.match(/<input type="text" name="confirm"/g) || []).length, actions.length);
});

test('generic submissions focus a typed field only for the exact matching action', () => {
    const script = panel.match(/<script>\s*([\s\S]*?)\s*<\/script>/)?.[1];
    assert.ok(script, 'missing progressive-enhancement script');

    class MockForm {
        constructor(action, confirmation = null) {
            this.action = action;
            this.confirmation = confirmation;
        }

        querySelector(selector) {
            return selector === '[name="confirm"]' ? this.confirmation : null;
        }
    }

    const fields = actions.map(() => ({ focused: false, focus() { this.focused = true; } }));
    const typedForms = actions.map((action, index) => new MockForm(
        `https://panel.test/admin/services/42/module-action/${action}`,
        fields[index],
    ));
    const document = {
        addEventListener(type, handler) {
            assert.equal(type, 'submit');
            this.submitHandler = handler;
        },
        querySelectorAll(selector) {
            assert.equal(selector, 'form[data-linode-confirmation-form]');
            return typedForms;
        },
    };

    runInNewContext(script, { document, HTMLFormElement: MockForm });
    const submit = (form) => {
        let prevented = false;
        document.submitHandler({
            target: form,
            preventDefault() { prevented = true; },
        });
        return prevented;
    };

    for (const [index, typedForm] of typedForms.entries()) {
        assert.equal(submit(new MockForm(typedForm.action)), true);
        assert.equal(fields[index].focused, true);
    }

    const sshReset = typedForms[0];
    assert.equal(submit(new MockForm(`${sshReset.action}?other=1`)), false);
    assert.equal(submit(new MockForm(sshReset.action, fields[0])), false);
});
