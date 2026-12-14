(() => {
    'use strict';
    document.querySelectorAll('.oc-admin').forEach(root => {
        if (root.dataset.ready) return;
        root.dataset.ready = '1';
        const actionIcons = {stockSync: 'refresh-cw', diagnoseService: 'search', scan: 'refresh-cw', testAccount: 'refresh-cw', importPreview: 'search', importApply: 'download', providerList: 'refresh-cw', previewMapping: 'arrow-right-left', reconcile: 'shield-check', productLoad: 'search', productOptions: 'refresh-cw', pricePreview: 'search'};
        root.querySelectorAll('[data-admin-action], form[data-admin-form] button[type="submit"]').forEach(button => {
            const action = button.dataset.adminAction || button.dataset.formAction || button.closest('form')?.dataset.adminForm;
            if (button.type === 'submit' && !button.dataset.formAction) button.classList.add('oc-primary');
            if (button.querySelector('.oc-icon')) return;
            const icon = root.querySelector('[data-admin-icons]')?.content.querySelector(`[data-icon="${actionIcons[action] || 'save'}"] svg`);
            if (icon) button.prepend(icon.cloneNode(true));
        });
        const message = root.querySelector('[data-admin-notice]');
        const accountForm = root.querySelector('[data-admin-form="saveAccount"]');
        const accounts = accountForm ? JSON.parse(root.querySelector('[data-accounts]').textContent) : {};
        if (accountForm) {
            const editor = root.querySelector('[data-account-editor]');
            const openAccount = id => {
                if (pending) return;
                editor.hidden = false;
                accountForm.elements.account_id.value = id;
                accountForm.elements.account_id.dispatchEvent(new Event('change'));
                root.querySelector('[data-account-editor-title]').textContent = id ? 'Edit Account' : 'New Account';
                accountForm.scrollIntoView({block: 'center', behavior: 'smooth'});
                accountForm.elements.name.focus({preventScroll: true});
            };
            root.querySelector('[data-new-account]').addEventListener('click', () => openAccount(''));
            root.querySelector('[data-close-account]').addEventListener('click', () => {
                if (pending) return;
                editor.hidden = true;
                accountForm.querySelectorAll('input[type="password"]').forEach(input => { input.value = ''; });
                root.querySelector('[data-new-account]').focus();
            });
            root.querySelectorAll('[data-edit-account]').forEach(button => button.addEventListener('click', () => {
                openAccount(button.dataset.editAccount);
            }));
            accountForm.querySelector('[name="account_id"]').addEventListener('change', event => {
                const record = accounts[event.target.value] || {};
                accountForm.elements.name.value = record.name || '';
                choose(accountForm.elements.project, [{id: '000-000', label: 'Main project (default) | 000-000'}], record.project || '000-000');
                accountForm.elements.active.checked = record.active !== false;
                accountForm.querySelectorAll('input[type="password"]').forEach(input => { input.value = ''; });
                catalogRequests.get(accountForm)?.abort();
                catalogRequests.delete(accountForm);
                const refresh = accountForm.querySelector('[data-project-catalog]');
                refresh.disabled = false; refresh.removeAttribute('aria-busy');
                accountForm.querySelector('button[type="submit"]').disabled = false;
                accountForm.querySelector('[data-catalog-status]').textContent = '';
            });
        }
        let pending = false;
        function choose(select, items, selected) {
            select.replaceChildren();
            items.forEach(item => select.add(new Option(item.label, item.id)));
            if (selected && !items.some(item => item.id === String(selected))) select.add(new Option(`${selected} (saved)`, selected));
            select.value = selected || '';
        }
        const productForm = root.querySelector('[data-admin-form="productSave"]');
        root.querySelector('[data-close-product]')?.addEventListener('click', () => {
            if (pending) return;
            productForm.hidden = true;
            root.querySelector(`[data-edit-product="${productForm.elements.productid.value}"]`)?.focus();
        });
        root.querySelectorAll('[data-edit-product]').forEach(button => button.addEventListener('click', () => {
            if (pending) return;
            root.querySelector('[data-product-editor-title]').textContent = `${button.dataset.productName} - Plan Mapping`;
            send('productLoad', new URLSearchParams({productid: button.dataset.editProduct}), button);
        }));
        const defaultsForm = root.querySelector('[data-admin-form="saveProductDefaults"]');
        const optionForm = root.querySelector('[data-admin-form="productOptions"]');
        const catalogRequests = new WeakMap();
        async function loadCatalog(form, kind = 'plans') {
            if (!form) return;
            const account = form.elements.account?.value ?? form.elements.account_id?.value;
            const button = form.querySelector('[data-product-catalog], [data-project-catalog]');
            const status = form.querySelector('[data-catalog-status]');
            catalogRequests.get(form)?.abort();
            const controller = new AbortController(); catalogRequests.set(form, controller);
            const submit = form.querySelector('button[type="submit"]');
            if (!account) {
                catalogRequests.delete(form); button.disabled = false; button.removeAttribute('aria-busy'); if (submit) submit.disabled = false;
                status.textContent = 'Save the account before loading projects.'; return;
            }
            button.disabled = true; button.setAttribute('aria-busy', 'true');
            if (submit) submit.disabled = true;
            status.textContent = 'Loading catalog...';
            let timer;
            const current = () => catalogRequests.get(form) === controller && account === (form.elements.account?.value ?? form.elements.account_id?.value);
            try {
                const request = async () => {
                    const response = await fetch(root.dataset.url, {method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                        body: new URLSearchParams({oc_action: 'catalog', kind, account, token: root.dataset.token})});
                    const data = await response.json();
                    if (!response.ok || data.status !== 'success' || data.account !== account) throw new Error(data.message || 'Catalog unavailable. Previous choices were preserved.');
                    return data;
                };
                const data = await Promise.race([request(), new Promise((_, reject) => {
                    timer = setTimeout(() => { controller.abort(); reject(new Error('Catalog timed out. Previous choices were preserved. Refresh to retry.')); }, 22000);
                })]);
                if (!current()) return;
                const valid = rows => Array.isArray(rows) && rows.every(row => row && typeof row.id === 'string' && typeof row.label === 'string');
                if (kind !== 'projects' && valid(data.plan_choices) && data.plan_choices.length) {
                    choose(form.elements.plan, [{id: '', label: 'Select plan'}, ...data.plan_choices], form.elements.plan.value);
                }
                if (form.elements.project && valid(data.project_choices) && data.project_choices.length) choose(form.elements.project, data.project_choices, form.elements.project.value || '000-000');
                status.textContent = (data.warnings || []).join(' ') || 'Catalog updated.';
            } catch (error) {
                if (current()) status.textContent = error instanceof SyntaxError ? 'Invalid catalog response. Refresh to retry.' : error.message;
            } finally {
                clearTimeout(timer);
                if (current()) { catalogRequests.delete(form); button.disabled = false; button.removeAttribute('aria-busy'); if (submit) submit.disabled = false; }
            }
        }
        function optionKind() {
            if (!optionForm) return;
            const kind = optionForm.elements.kind.value;
            for (const option of optionForm.elements.option_id.options) option.hidden = !!option.dataset.kind && option.dataset.kind !== kind;
            optionForm.elements.option_id.value = optionForm.dataset[kind === 'location' ? 'location' : 'os'] || '';
            optionForm.querySelector('[value="locations"]').disabled = kind !== 'location';
        }
        optionForm?.elements.kind.addEventListener('change', optionKind); optionKind();
        root.querySelector('[data-product-catalog]')?.addEventListener('click', () => loadCatalog(productForm));
        productForm?.elements.account.addEventListener('change', () => {
            choose(productForm.elements.plan, [{id: '', label: 'Select plan'}], '');
            loadCatalog(productForm);
        });
        const importForm = root.querySelector('[data-admin-form="importPreview"]');
        const importQueue = importForm && typeof window.OneCloudImportQueue === 'function' ? new window.OneCloudImportQueue(root) : null;
        for (const form of [defaultsForm, accountForm].filter(Boolean)) {
            form.querySelector('[data-project-catalog]')?.addEventListener('click', () => loadCatalog(form, 'projects'));
        }
        root.querySelector('[data-invoice-filter]')?.addEventListener('change', () => { root.querySelector('[data-provider-page]').value = '1'; });
        async function send(action, body, button) {
            if (pending) return;
            pending = true; button.disabled = true; button.setAttribute('aria-busy', 'true'); message.textContent = 'Loading...';
            if (action === 'pricePreview') root.querySelector('[data-price-preview]').hidden = true;
            if (action === 'importPreview') root.querySelector('[data-import-preview]').hidden = true;
            body.set('oc_action', action); body.set('token', root.dataset.token);
            if (action === 'providerList' && root.querySelector('[data-invoice-filter]')) {
                body.set('invoice_status', root.querySelector('[data-invoice-filter]').value);
                body.set('page', root.querySelector('[data-provider-page]').value);
            }
            const controller = new AbortController(); let timer;
            try {
                if (action === 'importApply') {
                    if (!importQueue) throw new Error('The import script did not load. Refresh the page before importing. No request was sent.');
                    await importQueue.run(body); return;
                }
                let data;
                const bulkResults = root.querySelector(action === 'stockSync' ? '[data-stock-results]' : '[data-option-results]');
                if (['bulkOptions', 'stockSync', 'syncSharedOs'].includes(action)) bulkResults.replaceChildren();
                if (action === 'stockSync') root.querySelector('[data-stock-details]').open = true;
                do {
                    timer = setTimeout(() => controller.abort(), 26000);
                    const response = await fetch(root.dataset.url, {method: 'POST', credentials: 'same-origin', cache: 'no-store', body, signal: controller.signal});
                    data = await response.json();
                    clearTimeout(timer);
                    if (!response.ok || data.status !== 'success') throw new Error(data.message || 'The operation did not complete. Previous data was preserved.');
                    if (!['bulkOptions', 'stockSync', 'syncSharedOs'].includes(action)) break;
                    for (const item of data.option_results || []) {
                        const line = document.createElement('p');
                        line.textContent = `${item.product ? '#' + item.product : 'Account ' + (item.account_name || item.account)}: ${item.state}${item.option ? ' - option #' + item.option : ''}${item.monthly_toman ? ' - ' + Number(item.monthly_toman).toLocaleString('en-US') + ' Toman/month' : ''}${item.warning ? ' - ' + item.warning : ''}`;
                        bulkResults.append(line);
                    }
                    if (data.next_cursor == null) break;
                    const cursor = Number(data.next_cursor);
                    if (!Number.isSafeInteger(cursor) || cursor <= Number(body.get('cursor') || 0)) throw new Error('Batch cursor did not advance. Completed results are shown below.');
                    body.set('cursor', cursor);
                    if (action === 'syncSharedOs') body.set('job_token', data.job_token);
                } while (true);
                message.textContent = data.message || 'Completed.';
                if (data.saved) message.textContent = 'Product settings saved. Existing VM bindings were preserved.';
                if (data.defaults_version && defaultsForm) defaultsForm.elements.version.value = data.defaults_version;
                if (data.product_settings && productForm) {
                    const record = data.product_settings; productForm.hidden = false;
                    ['productid', 'version', 'account'].forEach(key => { productForm.elements[key].value = record[key]; });
                    choose(productForm.elements.plan, [], record.plan);
                    if (optionForm) { optionForm.elements.productid.value = record.productid; optionForm.dataset.os = record.os_option; optionForm.dataset.location = record.location_option; optionKind(); }
                    void loadCatalog(productForm);
                    productForm.scrollIntoView({block: 'center', behavior: 'smooth'});
                }
                if (data.mapping) { const preview = root.querySelector('[data-mapping-preview]'); preview.textContent = JSON.stringify(data.mapping, null, 2); preview.style.whiteSpace = 'pre-wrap'; preview.style.overflowWrap = 'anywhere'; }
                if (data.provider_data !== undefined) {
                    const target = root.querySelector('[data-provider-records]'); target.replaceChildren();
                    const object = data.provider_data;
                    const entries = Array.isArray(object) ? object.map((value, key) => [key, value]) : Object.entries(object || {});
                    if (!entries.length) target.textContent = 'No records returned for this account and filter.';
                    entries.slice(0, 200).forEach(([key, value]) => {
                        const details = document.createElement('details'), summary = document.createElement('summary'), pre = document.createElement('pre');
                        summary.textContent = typeof value === 'object' && value ? [value.name || value.id || value.uuid || key, value.status, value.creation_date || value.date, value.balance].filter(v => v != null).join(' | ') : key;
                        pre.textContent = JSON.stringify(value, null, 2); pre.style.whiteSpace = 'pre-wrap'; pre.style.overflowWrap = 'anywhere'; details.append(summary, pre); target.append(details);
                    });
                    const paging = root.querySelector('[data-provider-pagination]');
                    if (paging && data.pagination) { paging.textContent = `Page ${data.pagination.page} of ${data.pagination.pages} | ${data.pagination.total} records`; root.querySelector('[data-provider-page]').value = data.pagination.page; }
                }
                if (data.preview) {
                    importQueue?.reset();
                    const preview = root.querySelector('[data-import-preview]'); preview.hidden = false;
                    preview.querySelector('[name="preview_token"]').value = data.preview.token;
                    const items = preview.querySelector('[data-import-items]'); items.replaceChildren();
                    const allLabel = document.createElement('label'), all = document.createElement('input');
                    all.type = 'checkbox'; allLabel.className = 'oc-check'; allLabel.append(all, ` Select all ${data.preview.items.length} plans`); items.append(allLabel);
                    all.addEventListener('change', () => items.querySelectorAll('[name="plans[]"]').forEach(input => { input.checked = all.checked; }));
                    items.onchange = () => {
                        const choices = [...items.querySelectorAll('[name="plans[]"]')];
                        all.checked = choices.every(input => input.checked); all.indeterminate = !all.checked && choices.some(input => input.checked);
                    };
                    data.preview.items.forEach(item => {
                        const row = document.createElement('div'), label = document.createElement('label'), input = document.createElement('input');
                        row.className = 'oc-import-row'; label.className = 'oc-check';
                        input.type = 'checkbox'; input.name = 'plans[]'; input.value = item.plan; input.style.width = 'auto';
                        const family = document.createElement('select'); family.name = `families[${item.plan}]`; family.setAttribute('aria-label', `Family for plan ${item.plan}`);
                        family.add(new Option('Select family', ''));
                        Object.entries(JSON.parse(root.querySelector('[data-import-families]').textContent)).forEach(([value, name]) => {
                            if (Object.hasOwn(data.preview.groups, value)) family.add(new Option(name, value));
                        });
                        family.value = item.family || '';
                        const existing = item.existing_products || [];
                        const details = document.createElement('div'), title = document.createElement('strong'), price = document.createElement('div');
                        const provider = document.createElement('div'); provider.textContent = `Provider: ${item.label || item.provider_name || item.name}`;
                        const updateName = () => { title.textContent = item.name_choices?.[family.value] || item.name || 'Select family'; };
                        family.addEventListener('change', updateName); updateName();
                        price.textContent = `Cost ${item.cost} USD | ${existing.length ? 'Sync existing #' + existing.join(', #') + (data.preview.update_prices ? ' | New base: ' + item.price + ' Toman/month' : ' (prices unchanged)') : 'New draft: ' + item.price + ' Toman/month'}`;
                        if (existing.length && data.preview.rename_existing) price.textContent += ` | Current name: ${Object.values(item.existing_names || {}).join(', ')}`;
                        if (item.ipv4) price.textContent += item.ipv4.state === 'included' ? ' | IPv4 included' : item.ipv4.monthly_toman ? ` | Optional IPv4: ${Number(item.ipv4.monthly_toman).toLocaleString('en-US')} Toman/month (selected by default, removable)` : ' | IPv4 setup pending: provider addon/cost unverified';
                        details.append(title, provider, price); label.append(input, details); row.append(label, family);
                        if (data.preview.update_prices && existing.length) {
                            const review = document.createElement('details'), summary = document.createElement('summary');
                            summary.textContent = item.price_error ? `Repricing pending: ${item.price_error}` : `Server & IPv4: ${(item.price_rows || []).length} reviewed prices`;
                            review.append(summary);
                            (item.price_rows || []).forEach(p => {
                                const line = document.createElement('div');
                                line.textContent = `${p.type === 'configoptions' ? 'IPv4' : 'Server'} ${p.cycle}: ${p.old} → ${p.new}`;
                                review.append(line);
                            });
                            if (item.price_error) review.open = true;
                            details.append(review);
                        }
                        items.append(row);
                    });
                }
                if (data.price_preview) {
                    const preview = root.querySelector('[data-price-preview]'); preview.hidden = false;
                    preview.querySelector('[name="preview_token"]').value = data.price_preview.token;
                    const items = preview.querySelector('[data-price-items]'); items.replaceChildren();
                    const allLabel = document.createElement('label'), all = document.createElement('input'); all.type = 'checkbox'; allLabel.className = 'oc-check'; allLabel.append(all, ' Select all previewed prices'); items.append(allLabel);
                    all.addEventListener('change', () => items.querySelectorAll('[name="prices[]"]').forEach(input => { input.checked = all.checked; }));
                    data.price_preview.items.forEach(item => {
                        const label = document.createElement('label'), input = document.createElement('input'); input.type = 'checkbox'; input.name = 'prices[]'; input.value = item.key; label.className = 'oc-check';
                        label.append(input, document.createTextNode(` #${item.product} ${item.name} | ${item.cycle} | ${item.old} to ${item.new} Toman`)); items.append(label);
                    });
                }
                if (action === 'priceApply') root.querySelector('[data-price-preview]').hidden = true;
                const defaultSelect = root.querySelector('[name="default_account"]');
                if (action === 'saveProvisioningDefault' && defaultSelect) defaultSelect.value = data.default_account;
                if (data.deleted_account && accountForm) {
                    delete accounts[data.deleted_account];
                    const resetEditor = accountForm.elements.account_id.value === data.deleted_account;
                    Array.from(accountForm.elements.account_id.options).find(option => option.value === data.deleted_account)?.remove();
                    if (defaultSelect) Array.from(defaultSelect.options).find(option => option.value === data.deleted_account)?.remove();
                    if (resetEditor) {
                        accountForm.elements.account_id.value = '';
                        accountForm.elements.account_id.dispatchEvent(new Event('change'));
                    }
                    root.querySelectorAll('[data-account-row]').forEach(row => {
                        if (row.dataset.accountRow === data.deleted_account) {
                            const cell = document.createElement('td'); cell.colSpan = 4; cell.textContent = 'Account removed'; row.replaceChildren(cell);
                        }
                    });
                }
                if (action === 'saveAccount' && accountForm && data.id) {
                    const record = data.account_record;
                    if (record) {
                        accounts[data.id] = record;
                        accountForm.elements.name.value = record.name;
                        accountForm.elements.active.checked = record.active;
                        choose(accountForm.elements.project, [], record.project);
                    }
                    let option = Array.from(accountForm.elements.account_id.options).find(option => option.value === data.id);
                    if (!option) { option = new Option(accountForm.elements.name.value, data.id); accountForm.elements.account_id.add(option); }
                    option.textContent = record?.name || accountForm.elements.name.value;
                    if (defaultSelect && record) {
                        let choice = Array.from(defaultSelect.options).find(option => option.value === data.id);
                        if (!choice) { choice = new Option(record.name, data.id); defaultSelect.add(choice); }
                        choice.textContent = record.name; choice.disabled = !record.active;
                    }
                    root.querySelectorAll('[data-account-row]').forEach(row => {
                        if (row.dataset.accountRow === data.id) {
                            row.querySelector('strong').textContent = record.name;
                            const badge = row.querySelector('.oc-badge'); badge.textContent = record.active ? 'Active' : 'Inactive for provisioning';
                            badge.dataset.tone = record.active ? 'success' : '';
                        }
                    });
                    accountForm.elements.account_id.value = data.id;
                }
                if (data.results && root.querySelector('[data-import-results]')) root.querySelector('[data-import-results]').textContent = data.results.map(item => `#${item.product}: ${item.state}${item.warning ? ' - ' + item.warning : ''}`).join(' | ');
                root.querySelectorAll('input[type="password"]').forEach(input => { input.value = ''; });
                if (['scan', 'saveAccount', 'deleteAccount', 'reconcile', 'productOptions', 'importApply', 'createSharedOs'].includes(action)) {
                    const link = document.createElement('a'); link.href = location.href; link.textContent = ' Refresh view'; message.append(link);
                }
            } catch (error) { message.textContent = error.name === 'AbortError' ? 'Request timed out. No automatic retry was sent.' : error.message; }
            finally { clearTimeout(timer); pending = false; button.disabled = !!button.form && catalogRequests.has(button.form); button.removeAttribute('aria-busy'); }
        }
        root.querySelectorAll('[data-admin-action]').forEach(button => button.addEventListener('click', () => {
            const body = new URLSearchParams({account: button.dataset.account});
            if (button.dataset.adminAction === 'deleteAccount') {
                if (!window.confirm('Delete this unused, inactive local account? Provider VMs will not be deleted. Accounts used by products or services cannot be removed.')) return;
                body.set('confirmation', 'DELETE');
            }
            send(button.dataset.adminAction, body, button);
        }));
        root.querySelectorAll('[data-admin-form]:not([data-admin-form="diagnoseService"])').forEach(form => form.addEventListener('submit', event => {
            event.preventDefault(); const button = event.submitter || form.querySelector('[type="submit"]'), body = new URLSearchParams(new FormData(form));
            if (button.name) body.set(button.name, button.value);
            send(button.dataset.formAction || form.dataset.adminForm, body, button);
        }));
        const selected = root.querySelector('[data-admin-form="productLoad"]');
        if (selected?.elements.productid.value) selected.requestSubmit();
        root.querySelectorAll('[data-local-table]').forEach(table => {
            const rows = Array.from(table.tBodies[0].rows);
            const labels = {showRows: 'Rows per page', search: 'Search loaded records', pagination: 'Pagination', first: 'First page', previous: 'Previous page', next: 'Next page', last: 'Last page', recordsRange: '{start}-{end} of {total} records'};
            const controls = new window.OneCloudTableControls(root, table.parentElement, labels, draw, 25);
            const empty = table.tBodies[0].insertRow(), emptyCell = empty.insertCell(); emptyCell.colSpan = table.tHead.rows[0].cells.length; emptyCell.className = 'oc-empty';
            const filters = [];
            const filterRow = document.createElement('div'); filterRow.className = 'oc-form'; table.parentElement.before(filterRow);
            Array.from(table.tHead.rows[0].cells).forEach((cell, index) => {
                if (!['Status', 'State', 'Location', 'Project'].includes(cell.textContent)) return;
                const values = Array.from(new Set(rows.map(row => row.cells[index]?.textContent || ''))).filter(Boolean).sort();
                if (values.length < 2) return;
                const label = document.createElement('label'), select = document.createElement('select');
                select.setAttribute('aria-label', cell.textContent);
                label.append(document.createTextNode(cell.textContent), select); select.add(new Option('All', ''));
                values.forEach(value => select.add(new Option(value, value)));
                filters.push([index, select]); filterRow.append(label); select.addEventListener('change', () => { controls.page = 0; draw(); });
            });
            filterRow.hidden = !filters.length;
            function draw() {
                const filtered = rows.filter(row => row.textContent.toLowerCase().includes(controls.search.value.toLowerCase()) && filters.every(([index, select]) => !select.value || row.cells[index]?.textContent === select.value));
                const {start, end} = controls.range(filtered.length);
                rows.forEach(row => { row.hidden = true; }); filtered.slice(start, end).forEach(row => { row.hidden = false; });
                empty.hidden = filtered.length > 0; emptyCell.textContent = rows.length ? 'No matching records.' : 'No records available.';
            }
            draw();
        });
    });
})();

document.querySelectorAll('[data-os-policy]').forEach(field => {
    const mode = field.querySelector('[name="os_mode"]');
    const x86 = field.querySelector('[name="os_x86_only"]');
    const choices = [...field.querySelectorAll('[data-os-choice]')];
    function update() {
        choices.forEach(choice => {
            const eligible = !x86.checked || choice.dataset.arch === 'x86' ||
                (field.dataset.strictArch !== '1' && choice.dataset.arch === 'unknown');
            choice.disabled = !eligible;
            if (!eligible) choice.checked = false;
            else if (mode.value === 'all') choice.checked = true;
        });
    }
    mode.addEventListener('change', update);
    x86.addEventListener('change', update);
    choices.forEach(choice => choice.addEventListener('change', () => { mode.value = 'selected'; }));
    update();
});
