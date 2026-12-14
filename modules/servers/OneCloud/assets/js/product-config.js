(function () {
    'use strict';
    document.querySelectorAll('.onecloud-product-options').forEach(root => {
        if (root.dataset.ready) return;
        root.dataset.ready = '1';
        const select = root.querySelector('select'), button = root.querySelector('[data-refresh-plans]'), status = root.querySelector('[data-plan-result]');
        let busy = false;
        async function load() {
            if (busy || button.disabled) return;
            busy = true;
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            status.className = 'text-muted';
            status.textContent = 'Loading plans...';
            const controller = new AbortController();
            let timer;
            try {
                const token = document.querySelector('input[name="token"]')?.value || window.csrfToken;
                if (!token || typeof token !== 'string') throw new Error('The session token is missing. Reload the product editor.');
                const request = async () => {
                    const response = await fetch('../modules/servers/OneCloud/getAjax.php', {
                        method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                        body: new URLSearchParams({subaction: 'productPlans', productid: root.dataset.productId, version: root.dataset.version, token})
                    });
                    const data = await response.json();
                    if (!response.ok || data.status !== 'success') throw new Error(data.message || 'Plans could not be loaded. Try again.');
                    return data;
                };
                const data = await Promise.race([request(), new Promise((_, reject) => {
                    timer = setTimeout(() => { controller.abort(); reject(new Error('Loading timed out. The selected plan has been preserved. Try again.')); }, 18000);
                })]);
                if (!Array.isArray(data.plans) || !data.plans.length || data.plans.some(plan => !plan || typeof plan.id !== 'string' || !plan.id || typeof plan.label !== 'string')) {
                    throw new Error('No valid plans were returned. The selected plan has been preserved.');
                }
                // Read after the request: the administrator may have changed their draft while it was loading.
                const selected = select.value, oldLabel = select.selectedOptions[0]?.textContent || selected;
                const options = [new Option('Select a plan', ''), ...data.plans.map(plan => new Option(plan.label, plan.id))];
                const missing = selected && !data.plans.some(plan => plan.id === selected);
                if (missing) options.push(new Option(oldLabel, selected));
                select.replaceChildren(...options);
                select.value = selected;
                status.className = missing ? 'text-warning' : 'text-success';
                status.textContent = missing ? 'The selected plan is not currently available from this account. Your selection has been preserved.' : 'Plans updated.';
            } catch (error) {
                status.className = 'text-danger';
                status.textContent = error instanceof SyntaxError ? 'An invalid response was received. The selected plan has been preserved. Try again.' : (error.message || 'Plans could not be loaded. Try again.');
            } finally {
                clearTimeout(timer);
                busy = false;
                button.disabled = false;
                button.removeAttribute('aria-busy');
            }
        }
        button.addEventListener('click', load);
        select.addEventListener('change', () => {
            if (!busy) { status.textContent = ''; status.className = ''; }
        });
        if (root.dataset.autoload === '1') load();
    });
})();
