(() => {
    'use strict';
    window.OneCloudImportQueue = class {
        constructor(root) {
            this.root = root;
            this.form = root.querySelector('[data-import-preview]');
            this.panel = root.querySelector('[data-import-progress]');
            this.status = root.querySelector('[data-import-status]');
            this.results = root.querySelector('[data-import-results]');
            this.pause = root.querySelector('[data-import-pause]');
            this.retry = root.querySelector('[data-import-retry]');
            this.retry.addEventListener('click', () => {
                if (this.running || !this.job) return;
                this.retrying = true;
                this.form.requestSubmit();
            });
            this.pause.addEventListener('click', () => {
                this.paused = true;
                this.pause.disabled = true;
                this.status.textContent += ' | Pausing after the current batch...';
            });
            window.addEventListener('beforeunload', event => {
                if (!this.running) return;
                event.preventDefault(); event.returnValue = '';
            });
        }
        reset() {
            this.job = null;
            this.retrying = false; this.retry.hidden = true;
            this.panel.hidden = true;
            this.results.replaceChildren();
            this.form.querySelector('button[type="submit"]').textContent = 'Import / Update Selected Plans & Prices';
        }
        progress() {
            const job = this.job, rows = [...job.results.values()].filter(row => !job.remaining.includes(row.plan));
            const added = rows.filter(row => row.created).length;
            const synced = rows.filter(row => row.state === 'existing_synced' && !row.created).length;
            const attention = rows.filter(row => !['hidden_draft', 'existing_synced'].includes(row.state)).length;
            const bar = this.panel.querySelector('progress'); bar.max = job.total; bar.value = rows.length;
            this.status.textContent = `${rows.length} / ${job.total} processed | ${added} added | ${synced} synced | ${attention} need attention | ${job.remaining.length} remaining`;
        }
        async request(body) {
            const controller = new AbortController(); let timer;
            try {
                return await Promise.race([(async () => {
                    const response = await fetch(this.root.dataset.url, {method: 'POST', credentials: 'same-origin', cache: 'no-store', body, signal: controller.signal});
                    const data = await response.json();
                    if (!response.ok || data.status !== 'success') throw new Error(data.message || 'Import response was not confirmed.');
                    return data;
                })(), new Promise((_, reject) => {
                    timer = setTimeout(() => { controller.abort(); reject(new Error('Import response timed out.')); }, 26000);
                })]);
            } finally { clearTimeout(timer); }
        }
        async run(body) {
            if (this.running) return;
            const notice = this.root.querySelector('[data-admin-notice]');
            if (this.retrying && this.job) {
                this.job.remaining = [...this.job.results.values()].filter(row => ['draft_options_pending', 'existing_options_pending'].includes(row.state)).map(row => row.plan);
                this.job.body.set('retry_pending', '1');
                this.retrying = false;
            }
            if (!this.job || !this.job.remaining.length) {
                const plans = [...new Set(body.getAll('plans[]'))];
                if (!plans.length) { notice.textContent = 'Select at least one plan.'; return; }
                if (plans.some(plan => !body.get(`families[${plan}]`))) { notice.textContent = 'Select a family for every selected plan.'; return; }
                this.job = {body: new URLSearchParams(body), remaining: plans, total: plans.length, results: new Map()};
                this.results.replaceChildren();
            }
            const job = this.job;
            this.running = true; this.paused = false;
            this.retry.hidden = true;
            this.panel.hidden = false; this.pause.hidden = false; this.pause.disabled = false;
            const controls = [...this.form.querySelectorAll('input, select')];
            controls.forEach(control => { control.disabled = true; });
            this.progress();
            try {
                while (job.remaining.length && !this.paused) {
                    const batch = job.remaining.slice(0, 5), request = new URLSearchParams();
                    for (const key of ['preview_token', 'oc_action', 'token']) request.set(key, job.body.get(key));
                    if (job.body.get('retry_pending') === '1') request.set('retry_pending', '1');
                    batch.forEach(plan => { request.append('plans[]', plan); request.set(`families[${plan}]`, job.body.get(`families[${plan}]`)); });
                    const data = await this.request(request);
                    const rows = data.results;
                    if (!Array.isArray(rows) || !rows.length || rows.length > batch.length ||
                        new Set(rows.map(row => row?.plan)).size !== rows.length ||
                        rows.some(row => !row || !batch.includes(row.plan) || typeof row.state !== 'string' || !Number.isInteger(row.product))) {
                        throw new Error('Import batch results could not be verified.');
                    }
                    for (const row of rows) {
                        row.created = job.results.get(row.plan)?.created || ['hidden_draft', 'draft_options_pending'].includes(row.state);
                        job.results.set(row.plan, row);
                        job.remaining = job.remaining.filter(plan => plan !== row.plan);
                        const line = document.createElement('details'), summary = document.createElement('summary'), stages = document.createElement('div');
                        line.className = 'oc-job-result';
                        line.dataset.pending = String(!['hidden_draft', 'existing_synced'].includes(row.state));
                        line.open = line.dataset.pending === 'true';
                        line.dataset.planResult = row.plan;
                        summary.textContent = `Plan ${row.plan} | ${row.product ? '#' + row.product : 'No confirmed product'}: ${row.state}${row.name ? ' | ' + row.name : ''}`;
                        line.append(summary, stages);
                        if (row.warning) { const warning = document.createElement('p'); warning.textContent = row.warning; stages.append(warning); line.open = true; }
                        for (const [key, stage] of Object.entries(row.stages || {})) {
                            const detail = document.createElement('span'); detail.style.display = 'block';
                            detail.textContent = `${({locations: 'Locations', operating_systems: 'Operating systems', ipv4: 'IPv4', name: 'Product name', prices: 'Purchase prices'})[key] || key}: ${stage.status}${stage.option ? ' | option #' + stage.option : ''}${stage.count != null ? ' | ' + stage.count + (key === 'prices' ? ' reviewed prices' : ' available') : ''}${stage.state === 'included' ? ' | Included in plan' : ''}${stage.monthly_toman ? ' | ' + Number(stage.monthly_toman).toLocaleString('en-US') + ' Toman/month' : ''}${stage.message ? ' | ' + stage.message : ''}`;
                            stages.append(detail);
                        }
                        const previous = [...this.results.children].find(child => child.dataset.planResult === row.plan);
                        if (previous) previous.replaceWith(line); else this.results.append(line);
                    }
                    this.progress();
                }
                notice.textContent = job.remaining.length ? 'Import paused. Completed products were retained.' : 'Import finished. Review results below. New products remain hidden drafts.';
            } catch (error) {
                this.progress();
                notice.textContent = `${error instanceof SyntaxError ? 'Invalid import response.' : error.message} Queue paused; no automatic retry was sent. Resume checks existing products before creating missing ones.`;
            } finally {
                this.running = false; this.pause.hidden = true;
                this.retry.hidden = !!job.remaining.length || ![...job.results.values()].some(row => ['draft_options_pending', 'existing_options_pending'].includes(row.state));
                controls.forEach(control => { control.disabled = false; });
                this.form.querySelector('button[type="submit"]').textContent = job.remaining.length ? 'Resume Import' : 'Import / Update Selected Plans & Prices';
            }
        }
    };
})();
