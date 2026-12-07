<script>
(() => {
    const branch = document.getElementById('branch_id');
    const searchUrl = @json(route('fcp.contacts'));
    const customerUrl = @json(route('fcp.contacts.customers.store'));
    const supplierPhone = document.getElementById('supplier_phone');
    const supplierEmail = document.getElementById('supplier_email');
    const validPhone = value => /^\+[1-9][0-9]{7,14}$/.test(value.trim().replace(/[ ()-]/g, ''));
    const validatePhone = input => input.setCustomValidity(
        !input.value || validPhone(input.value) ? '' : 'Enter a valid supplier phone number with its country code.'
    );
    supplierPhone.addEventListener('input', () => validatePhone(supplierPhone));

    document.querySelectorAll('[data-fcp-contact]').forEach(field => {
        const type = field.dataset.fcpContact;
        const input = field.querySelector('input');
        const id = field.querySelector('[name="client_id"]');
        const panel = field.querySelector('.fcp-contact-results');
        const results = field.querySelector('[data-contact-results]');
        const message = field.querySelector('[data-contact-message]');
        const selection = field.querySelector('[data-contact-selected]');
        const add = field.querySelector('[data-contact-add]');
        const dialog = document.querySelector('[data-contact-dialog="' + type + '"]');
        let chosen = Boolean(id?.value || (type === 'supplier' && input.value && supplierPhone.value));
        let timer;
        let pending;

        const closeResults = () => {
            clearTimeout(timer);
            pending?.abort();
            panel.hidden = true;
        };
        const select = (contact, label) => {
            chosen = true;
            input.value = contact.name;
            if (id) id.value = contact.id;
            if (type === 'supplier') {
                supplierPhone.value = contact.phone ?? '';
                supplierEmail.value = contact.email ?? '';
                validatePhone(supplierPhone);
            }
            selection.textContent = label;
            closeResults();
            input.focus();
        };
        const clearSelection = () => {
            if (chosen && type === 'supplier') {
                supplierPhone.value = '';
                supplierEmail.value = '';
                validatePhone(supplierPhone);
            }
            chosen = false;
            if (id) id.value = '';
            selection.textContent = '';
        };
        const search = () => {
            closeResults();
            const term = input.value.trim();
            if (chosen || term.length < 2 || !branch.value) return;

            results.replaceChildren();
            message.textContent = 'Searching…';
            panel.hidden = false;
            timer = setTimeout(async () => {
                const controller = new AbortController();
                pending = controller;
                try {
                    const url = new URL(searchUrl);
                    url.search = new URLSearchParams({ type, branch_id: branch.value, q: term });
                    const response = await fetch(url, { headers: { Accept: 'application/json' }, signal: controller.signal });
                    if (!response.ok) throw new Error();
                    const contacts = await response.json();
                    if (controller.signal.aborted) return;
                    message.textContent = contacts.length ? '' : (
                        type === 'supplier' ? 'No previous suppliers match this name.'
                            : 'No matching customers in this branch.'
                    );
                    contacts.forEach(contact => {
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'fcp-contact-result';
                        button.textContent = contact.name;
                        const detail = [contact.responsible_mobile || contact.phone, contact.email].filter(Boolean).join(' · ');
                        if (detail) {
                            const meta = document.createElement('small');
                            meta.textContent = detail;
                            button.append(meta);
                        }
                        button.addEventListener('click', () => select(contact, type === 'client' ? 'Customer profile selected' : 'Supplier selected'));
                        results.append(button);
                    });
                } catch {
                    if (!controller.signal.aborted) message.textContent = 'Search is unavailable. Try again in a moment.';
                }
            }, 250);
        };

        input.addEventListener('input', () => { clearSelection(); search(); });
        input.addEventListener('focus', search);
        field.addEventListener('keydown', event => {
            if (panel.hidden) return;
            if (event.key === 'Escape') {
                event.preventDefault();
                input.focus();
                closeResults();
            }
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                const options = [...results.querySelectorAll('button')];
                if (!options.length) return;
                event.preventDefault();
                const current = options.indexOf(document.activeElement);
                const next = event.key === 'ArrowDown' ? Math.min(current + 1, options.length - 1) : current - 1;
                (options[next] || input).focus();
            }
        });
        field.addEventListener('focusout', event => {
            if (!field.contains(event.relatedTarget)) closeResults();
        });
        document.addEventListener('pointerdown', event => {
            if (!field.contains(event.target)) closeResults();
        });
        branch.addEventListener('change', () => {
            if (chosen && type === 'client') input.value = '';
            clearSelection();
            closeResults();
            if (add) add.disabled = !branch.value;
        });

        if (!dialog) return;
        const form = dialog.querySelector('form');
        const cancel = dialog.querySelector('[data-contact-cancel]');
        const submit = form.querySelector('[type="submit"]');
        const error = form.querySelector('[data-contact-error]');
        if (type === 'supplier') form.elements.phone.addEventListener('input', () => validatePhone(form.elements.phone));
        add.disabled = !branch.value;
        add.addEventListener('click', () => {
            closeResults();
            form.reset();
            if (type === 'client') {
                const words = input.value.trim().split(/\s+/);
                form.elements.first_name.value = words.shift() || '';
                form.elements.last_name.value = words.join(' ');
                dialog.querySelector('[data-contact-branch]').textContent = branch.selectedOptions[0].textContent;
                error.hidden = true;
            } else {
                form.elements.name.value = input.value.trim();
                form.elements.phone.value = supplierPhone.value;
                form.elements.email.value = supplierEmail.value;
                validatePhone(form.elements.phone);
            }
            dialog.showModal();
        });
        cancel.addEventListener('click', () => dialog.close());
        dialog.addEventListener('cancel', event => {
            if (submit.disabled) event.preventDefault();
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (type === 'supplier') {
                const name = form.elements.name.value.trim();
                if (!name) {
                    form.elements.name.value = '';
                    form.reportValidity();
                    return;
                }
                validatePhone(form.elements.phone);
                if (!form.reportValidity()) return;
                const phone = form.elements.phone.value.trim().replace(/[ ()-]/g, '');
                dialog.close();
                select({ name, phone, email: form.elements.email.value.trim() }, 'Supplier added to this transaction');
                return;
            }

            const payload = Object.fromEntries(new FormData(form));
            payload.branch_id = branch.value;
            submit.disabled = cancel.disabled = true;
            error.hidden = true;
            try {
                const response = await fetch(customerUrl, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                });
                if (response.status === 419) throw new Error('Your session has expired. Sign in again in another tab and retry.');
                const data = await response.json();
                if (!response.ok) {
                    throw new Error(Object.values(data.errors || {}).flat()[0] || data.message || 'The client could not be saved.');
                }
                dialog.close();
                select(data, 'Customer profile created and selected');
            } catch (failure) {
                error.textContent = failure instanceof SyntaxError ? 'The client could not be saved. Try again.' : failure.message;
                error.hidden = false;
            } finally {
                submit.disabled = cancel.disabled = false;
            }
        });
    });
})();
</script>
