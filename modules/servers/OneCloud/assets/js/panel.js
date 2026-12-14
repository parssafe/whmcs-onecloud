/* BEGIN GENERATED SHARED SERVICE UI */
(() => {
    'use strict';
    if (window.WhmcsProviderUiV1?.revision === 3) return;
    const knownOs = ['almalinux','centos','debian','fedora','rocky','ubuntu','windows','freebsd','archlinux','opensuse','cpanel','docker','gitlab','jitsi','lamp','nextcloud','noneos','openvpn','scientific','suse','webuzo','wordpress'];
    const osIcon = family => knownOs.find(os => String(family).toLowerCase().replace(/[^a-z]/g, '').includes(os)) || 'other';
    function numeric(value) {
        const bdi = document.createElement('bdi'); bdi.dir = 'ltr'; bdi.textContent = value; return bdi;
    }
    function meter(root, name, percent) {
        const resource = root.querySelector(`[data-resource="${name}"]`);
        if (!resource) return;
        const bar = resource.querySelector('progress'), line = resource.querySelector('.oc-resource-line');
        if (!bar) return;
        const valid = Number.isFinite(percent) && percent >= 0;
        bar.hidden = !valid; if (line) line.hidden = valid;
        if (valid) { bar.value = Math.min(100, percent); bar.setAttribute('aria-valuetext', percent.toLocaleString(undefined, {maximumFractionDigits: 1}) + '%'); }
        else { bar.removeAttribute('value'); bar.removeAttribute('aria-valuetext'); }
    }
    function metrics(root, values, labels) {
        ['cpu','ram','disk'].forEach(key => {
            const value = values?.[key], valid = value?.status === 'verified' && Number.isFinite(value.percent) && value.percent >= 0 && value.percent <= 100;
            meter(root, key, valid ? value.percent : null);
            const note = root.querySelector(`[data-resource-note="${key}"]`);
            if (!note) return;
            if (valid) {
                let amount = `${value.percent.toLocaleString(undefined, {maximumFractionDigits:1})}%`;
                if (value.unit !== '%' && Number.isFinite(value.used) && Number.isFinite(value.total)) amount += ` (${value.used.toLocaleString()} / ${value.total.toLocaleString()} ${value.unit})`;
                note.replaceChildren(`${labels.usage}: `, numeric(amount));
            } else note.textContent = labels.allocated;
            note.title = value?.fetchedAt ? `${labels.received}: ${new Date(value.fetchedAt * 1000).toLocaleString()}` : '';
        });
    }
    function families(target, values, asset, selected, choose) {
        target.replaceChildren();
        values.forEach(family => {
            const button = document.createElement('button'), img = document.createElement('img'), label = document.createElement('span');
            button.type = 'button'; button.dataset.family = family; button.setAttribute('aria-pressed', String(selected === family));
            img.src = asset + osIcon(family) + '.svg'; img.alt = ''; img.width = img.height = 32; label.textContent = family;
            img.onerror = () => { img.onerror = null; img.src = asset + 'other.svg'; };
            button.append(img, label); button.addEventListener('click', () => choose(family)); target.append(button);
        });
    }
    function pollMetrics(root, fetchMetrics, labels) {
        let timer, job, last = 0;
        async function refresh(force = false) {
            if (job || document.hidden || (!force && Date.now() - last < 60000)) return job;
            job = (async () => {
                try { const reply = await fetchMetrics(); metrics(root, reply.metrics, labels); }
                catch (_) { metrics(root, {}, labels); }
                finally { last = Date.now(); job = null; }
            })();
            return job;
        }
        function schedule() { clearTimeout(timer); if (!document.hidden) timer = setTimeout(async () => { if (root.isConnected) { await refresh(); schedule(); } }, 60000); }
        document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); schedule(); });
        refresh(); schedule(); return refresh;
    }
    window.WhmcsProviderUiV1 = Object.freeze({revision:3, numeric, meter, metrics, families, osIcon, pollMetrics});
})();
/* END GENERATED SHARED SERVICE UI */
(() => {
    'use strict';
    function initialize() {
    document.querySelectorAll('.oc-panel:not(.oc-admin)').forEach((root, panelIndex) => {
        if (root.dataset.ready) return;
        root.dataset.ready = '1';
        // Keep panel validation and values out of the enclosing WHMCS service form.
        const controlForm = document.createElement('form');
        controlForm.id = root.dataset.controlForm;
        controlForm.hidden = true;
        controlForm.addEventListener('submit', event => event.preventDefault());
        document.body.append(controlForm);
        root.addEventListener('keydown', event => {
            if (event.key === 'Enter' && event.target.matches('input')) event.preventDefault();
        });
        const config = JSON.parse(root.querySelector('.oc-config').textContent);
        const L = config.labels;
        const find = selector => root.querySelector(selector);
        const all = selector => Array.from(root.querySelectorAll(selector));
        const pending = new Map();
        const controllers = new Set();
        const safeReads = new Set(['PanelStatus', 'Traffic', 'getIPs', 'RdnsGet', 'getInstancelogs', 'getTemplates', 'SshList']);
        const requestKey = (action, values = {}) => action + ':' + JSON.stringify(Object.entries(values).sort(([a], [b]) => a.localeCompare(b)));
        const loaded = new Set();
        const networkParts = new Set();
        const ptrRecords = new Map();
        const tabNotices = new Map();
        const tabActivity = new Map();
        function tabBusy(tab, change) {
            const count = Math.max(0, (tabActivity.get(tab) || 0) + change);
            tabActivity.set(tab, count);
            const button = find(`[data-tab="${tab}"]`), view = find(`[data-view="${tab}"]`);
            if (count) button?.setAttribute('aria-busy', 'true'); else button?.removeAttribute('aria-busy');
            view?.setAttribute('aria-busy', String(count > 0));
            find('[data-loading]').hidden = !(tabActivity.get(currentTab) > 0);
        }
        let networkJob = null, networkLoadedAt = 0, networkEpoch = 0, retryHandler = null, retryBusy = false, hostnameDirty = false;
        let state = {}, timer, failures = 0, secretTimer, secretEpoch = 0, templates = [], ipv6Present = null;
        const powerActions = new Set(['AjaxStart', 'AjaxStop', 'AjaxPowerOff', 'AjaxRestart']);
        let powerWatch = null;
        const powerMessage = name => name === 'AjaxStart' ? L.powerStarting : name === 'AjaxRestart' ? L.powerRestarting : L.powerStopping;
        const powerWaiting = () => powerWatch && ['sending', 'waiting'].includes(powerWatch.phase);
        function observePower(snapshot) {
            if (!powerWatch || powerWatch.phase === 'sending' || ['stale', 'local', 'missing'].includes(snapshot.cache)) return;
            const op = snapshot.operation;
            if (op?.id === powerWatch.id && op.state === 'rejected') {
                powerWatch = null; notice(L.powerRejected, 'error', 'power'); return;
            }
            if (['starting', 'stopping', 'offline'].includes(snapshot.state)) powerWatch.transition = true;
            const reached = powerWatch.name === 'AjaxRestart'
                ? snapshot.state === 'online' && (powerWatch.transition || (op?.id === powerWatch.id && op.stage === 'completed'))
                : snapshot.state === (powerWatch.name === 'AjaxStart' ? 'online' : 'offline');
            if (reached && !snapshot.operationPending) {
                const message = powerWatch.name === 'AjaxRestart' ? L.powerRestarted : snapshot.state === 'online' ? L.powerStarted : L.powerStopped;
                powerWatch = null; notice(message, 'success', 'power');
            } else if (Date.now() >= powerWatch.until) powerWatch.phase = 'timeout';
        }
        function showPower() {
            if (!powerWatch) return;
            notice(powerWatch.phase === 'sending' ? L.powerSending : powerWatch.phase === 'timeout' ? L.powerUnconfirmed : powerMessage(powerWatch.name),
                'warning', 'power', powerWatch.phase === 'timeout' ? refresh : null);
        }
        let currentTab = 'overview', bootDirty = false, stateEpoch = 0;
        let rfb = null, consoleChannel = null, connecting = false, consoleTimer, consoleEpoch = 0;
        let consoleClosing = Promise.resolve();
        let consoleMode = 'online', externalEpoch = 0, externalTimer, externalMaskTimer;
        const consoleMessage = code => ({console_php_unavailable: L.consolePhpUnavailable, console_php_timeout: L.consolePhpTimeout,
            console_php_connect: L.consolePhpConnect, console_php_busy: L.consolePhpBusy, console_php_expired: L.consolePhpExpired,
            console_php_closed: L.consolePhpClosed, console_tcp_refused: L.consoleTcpRefused, console_tcp_timeout: L.consoleTcpTimeout,
            console_tcp_denied: L.consoleTcpDenied, console_tcp_unreachable: L.consoleTcpUnreachable, console_tcp_init: L.consoleTcpInit,
            console_php_http: L.consolePhpHttp, console_php_response: L.consolePhpResponse, console_php_network: L.consolePhpNetwork,
            console_rfb_timeout: L.consoleRfbTimeout}[code] || L.consoleUnavailable);
        let templateJob = null, templatesBusy = false, rebuildUnknown = false, rebuildPriorId = '', rebuildWarning = '', noticeOperation = null;
        const text = value => value === null || value === undefined || value === '' ? '—' : String(value);
        const notice = (message, tone = 'warning', source = '', retry = null, operation = null) => {
            if (source === 'status' && retryHandler && find('[data-notice]').dataset.source !== 'status'
                && !(noticeOperation?.id === state.operation?.id && state.operation?.action === 'Rebuild')) return;
            const el = find('[data-notice]'); find('[data-notice-message]').textContent = message;
            el.hidden = !message; el.dataset.tone = tone; el.dataset.source = source;
            noticeOperation = operation;
            retryHandler = retry; find('[data-notice-retry]').hidden = !retry;
        };
        const attemptNotice = (attempt, message, tone = 'warning') => notice(message, tone, 'operation', () => retryAction(attempt),
            {id: attempt.values.request_id, priorId: attempt.priorId, action: attempt.name === 'AjaxPassChange' ? 'ChangePassword' : attempt.name});
        function tabNotice(tab, message, retry = null) {
            if (message) tabNotices.set(tab, {message, retry}); else tabNotices.delete(tab);
            const source = find('[data-notice]').dataset.source;
            if (!message && source && source !== 'tab:' + tab) return;
            if (tab !== currentTab || find('[data-notice]').dataset.source === 'operation' || powerWaiting()) return;
            notice(message, 'error', 'tab:' + tab, retry);
        }
        const numberFormat = new Intl.NumberFormat('en-US', {maximumFractionDigits: 2});
        const format = value => Number.isFinite(value) ? numberFormat.format(value) : text(null);
        const amount = value => Number.isFinite(value) ? format(value) + ' GB' : text(null);
        function copyButton(value) {
            const button = document.createElement('button'); button.type = 'button'; button.className = 'oc-icon-button oc-copy';
            button.title = L.copy; button.setAttribute('aria-label', L.copy); button.dataset.copyValue = value;
            button.append(find('[data-copy-icon]').content.cloneNode(true)); return button;
        }
        function updateControls() {
            const known = !['stale', 'local', 'missing'].includes(state.cache);
            const ready = config.active && !!config.vmId && known && ['online', 'offline'].includes(state.state) && !state.installing && !state.operationPending && !rebuildUnknown && !mutating && !retryBusy && !powerWaiting();
            const editHostname = find('[data-hostname-edit]'); if (editHostname) editHostname.disabled = !ready;
            all('[data-action]').forEach(button => {
                const action = button.dataset.action;
                let allowed = ready;
                if (action === 'AjaxStart') allowed &&= known && state.state === 'offline';
                if (['AjaxRestart', 'AjaxStop', 'AjaxPowerOff'].includes(action)) allowed &&= known && state.state === 'online';
                if (action === 'Rebuild') allowed &&= !templatesBusy && templates.some(t => String(t.TemplateID) === find('[name="LinuxOS"]').value);
                if (action === 'Ipv6Enable') allowed &&= ipv6Present === false;
                if (['RdnsEdit', 'RdnsDelete'].includes(action)) allowed &&= networkParts.has('ptr') && ptrRecords.has(find('[name="record_id"]').value);
                if (action === 'IsoMount') allowed &&= !!find('[name="isoimg"]')?.value;
                if (action === 'IsoUnmount') allowed &&= !!state.iso;
                if (action === 'AjaxpaeOn') allowed &&= state.pae !== true;
                if (action === 'AjaxpaeOff') allowed &&= state.pae !== false;
                if (action === 'Ajaxcda') allowed &&= state.bootorder !== 'cda';
                if (action === 'Ajaxdca') allowed &&= state.bootorder !== 'dca';
                if (button.hasAttribute('data-boot-apply')) allowed &&= ['cda', 'dca'].includes(find('[name="bootorder"]').value);
                button.disabled = !allowed;
            });
            const boot = find('[name="bootorder"]'); if (boot) boot.disabled = !ready;
            const pae = find('[data-pae-toggle]');
            if (pae) {
                pae.checked = state.pae === true;
                pae.disabled = !ready || typeof state.pae !== 'boolean';
                find('[data-pae-state]').textContent = typeof state.pae === 'boolean' ? state.pae ? L.on : L.off : L.unknown;
            }
            const start = find('[data-action="AjaxStart"]'); if (start) start.hidden = state.state === 'online';
            all('[data-family], [name="LinuxOS"]').forEach(control => { control.disabled = templatesBusy || mutating || state.operationPending || rebuildUnknown; });
        }
        function resourceValue(name, value, unit = '') {
            const target = find(`[data-resource="${name}"] strong`); if (!target) return;
            const bdi = document.createElement('bdi'); bdi.dir = 'ltr'; bdi.textContent = text(value);
            target.replaceChildren(bdi);
            if (unit && value !== '' && value !== null && value !== undefined) { const label = document.createElement('em'); label.textContent = unit; bdi.append(label); }
        }
        function resourceBar(name, percent) { window.WhmcsProviderUiV1.meter(root, name, percent); }
        function renderTraffic(summary = {}) {
            const limited = summary.mode === 'limited', unlimited = summary.mode === 'unlimited';
            const resource = find('[data-resource="quota"]'); resource.dataset.level = summary.level || 'normal'; resource.dataset.mode = summary.mode || 'unknown';
            resourceValue('quota', unlimited ? '\u221e' : limited ? `${format(summary.used)} / ${format(summary.quota)}` : null, limited ? 'GB' : '');
            const note = find('[data-resource-note="quota"]');
            note.classList.toggle('oc-quota-detail', limited);
            note.textContent = unlimited ? L.unlimited : limited ? '' : L.unknownQuota;
            if (limited) {
                const remaining = document.createElement('span'), bdi = document.createElement('bdi');
                remaining.textContent = L.left + ': '; bdi.dir = 'ltr'; bdi.textContent = amount(summary.remaining); remaining.append(bdi); note.append(remaining);
                if (Number.isFinite(summary.percent)) { const percent = document.createElement('bdi'); percent.dir = 'ltr'; percent.className = 'oc-usage-percent'; percent.textContent = format(summary.percent) + '%'; note.append(percent); }
            }
            resourceBar('quota', limited ? summary.percent : null);
            const target = find('[data-traffic-summary]'); target.replaceChildren();
            const metrics = [[unlimited ? L.unlimited : L.billingQuota, unlimited ? '\u221e' : limited ? amount(summary.quota) : L.unknownQuota], [L.used, amount(summary.used)], [L.in, amount(summary.in)], [L.out, amount(summary.out)]];
            if (limited) metrics.push([L.left, amount(summary.remaining)], [L.usage, Number.isFinite(summary.percent) ? format(summary.percent) + '%' : text(null)]);
            metrics.forEach(([label, value]) => { const group = document.createElement('div'), small = document.createElement('small'), strong = document.createElement('strong'), bdi = document.createElement('bdi'); small.textContent = label; bdi.dir = value === L.unknownQuota ? 'auto' : 'ltr'; bdi.textContent = value; strong.append(bdi); group.append(small, strong); target.append(group); });
            if (limited && ['near', 'exceeded'].includes(summary.level)) { const warning = document.createElement('p'); warning.className = 'oc-warning oc-traffic-alert'; warning.textContent = summary.level === 'near' ? L.nearQuota : L.quotaExceeded; target.append(warning); }
            find('[data-traffic-policy]').textContent = unlimited ? L.unlimitedPolicy : limited ? L.billingPeriod : L.unknownPolicy;
        }
        const token = () => window.csrfToken || window.WHMCS?.csrfToken || document.querySelector('input[name="token"]')?.value || '';
        async function request(action, values = {}) {
            const key = requestKey(action, values);
            if (pending.has(key)) return pending.get(key);
            const controller = new AbortController();
            const read = safeReads.has(action);
            let sent = false;
            const failureText = read ? L.readFailed : L.failed;
            controllers.add(controller);
            const timeout = setTimeout(() => controller.abort(), ['Rebuild', 'AjaxPassChange'].includes(action) ? 40000 : action === 'getTemplates' ? 25000 : 20000);
            const promise = Promise.resolve().then(async () => {
                try {
                    const csrf = token();
                    if (!csrf) throw new Error(failureText);
                    for (let attempt = 0; attempt < 2; attempt++) {
                        try {
                            sent = true;
                            let abort;
                            const interrupted = new Promise((_, reject) => {
                                abort = () => reject(new DOMException('Request timed out', 'AbortError'));
                                controller.signal.addEventListener('abort', abort, {once: true});
                                if (controller.signal.aborted) abort();
                            });
                            let response, data;
                            try {
                                // Bound both fetch and body parsing, including host scripts that wrap fetch.
                                response = await Promise.race([interrupted, fetch(config.url, {method: 'POST', credentials: 'same-origin', cache: 'no-store',
                                    headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest', 'X-OneCloud-Ajax': '1'},
                                    body: new URLSearchParams({subaction: action, token: csrf, ...values}), signal: controller.signal})]);
                                if (response.ok) {
                                    try { data = await Promise.race([interrupted, response.json()]); }
                                    catch (error) { if (controller.signal.aborted) throw error; const invalid = new Error(failureText); invalid.transient = true; throw invalid; }
                                }
                            } finally { controller.signal.removeEventListener('abort', abort); }
                            if (!response.ok) {
                                const error = new Error(`${failureText} (HTTP ${response.status})`);
                                error.transient = [500, 502, 503, 504].includes(response.status) && !response.headers.get('Retry-After');
                                throw error;
                            }
                            if (!data || typeof data !== 'object' || Array.isArray(data)
                                || (!data.status && !Array.isArray(data.data))) throw new Error(failureText);
                            if (data.status && !['success', 'warning', 'empty'].includes(data.status)) {
                                const error = new Error(config.admin ? data.message || failureText : action === 'AjaxVncInfo' ? (data.code === 'console_configuration' ? L.consoleNotConfigured : consoleMessage(data.code)) : failureText);
                                error.code = data.code; error.operation = data.operation; error.moduleResponse = true;
                                error.retryAfter = Number.isFinite(data.retryAfter) ? data.retryAfter : 0;
                                throw error;
                            }
                            return data;
                        } catch (error) {
                            if (attempt || !safeReads.has(action) || controller.signal.aborted || !(error.transient || error instanceof TypeError)) throw error;
                            await new Promise(resolve => setTimeout(resolve, 300 + Math.random() * 200));
                        }
                    }
                } catch (error) {
                    const result = error.name === 'AbortError' ? new Error(read ? L.readFailed : L.timeout)
                        : error instanceof TypeError ? new Error(read ? L.readFailed : L.connectionFailed) : error;
                    result.sent = sent;
                    throw result;
                } finally { clearTimeout(timeout); controllers.delete(controller); pending.delete(key); }
            });
            pending.set(key, promise);
            return promise;
        }
        function showSecret(password) {
            clearTimeout(secretTimer);
            const input = find('.oc-secret input');
            if (!input) return;
            input.value = typeof password === 'string' ? password : '';
            input.type = 'text';
            find('.oc-secret').hidden = !input.value;
            find('.oc-mask').hidden = !!input.value;
            find('[data-hide-secret]').hidden = !input.value;
            find('[data-reveal]').hidden = !!input.value;
            find('[data-copy="password"]').disabled = !input.value;
            secretTimer = setTimeout(hideSecret, 30000);
        }
        function hideSecret() {
            secretEpoch++; clearTimeout(secretTimer);
            const input = find('.oc-secret input');
            if (input) { input.value = ''; input.type = 'password'; find('.oc-secret').hidden = true; find('.oc-mask').hidden = false; find('[data-hide-secret]').hidden = true; find('[data-reveal]').hidden = false; find('[data-copy="password"]').disabled = true; }
        }
        function renderState(snapshot) {
            if (!snapshot || typeof snapshot !== 'object' || Array.isArray(snapshot) || typeof snapshot.state !== 'string') throw new Error(L.readFailed);
            const previous = state.operation;
            if (previous && ['stale', 'local', 'missing'].includes(snapshot.cache)) {
                snapshot = {...snapshot, operation: previous, operationPending: state.operationPending};
            }
            state = snapshot;
            const op = snapshot.operation;
            if (!['stale', 'local', 'missing'].includes(snapshot.cache) && op?.action === 'OperationRecovery') {
                rebuildUnknown = false; rebuildWarning = ''; renderRebuild(null);
            }
            if (!['stale', 'local', 'missing'].includes(snapshot.cache) && op?.id) {
                if (noticeOperation && ((op.id !== noticeOperation.id && op.id !== noticeOperation.priorId)
                    || (op.id === noticeOperation.id && op.action !== noticeOperation.action)
                    || (!snapshot.operationPending && (op.state === 'rejected' || (op.action === 'Rebuild' && op.stage === 'completed'))))) {
                    notice('');
                }
                if (previous?.action === 'Rebuild' && op.action !== 'Rebuild') {
                    rebuildUnknown = false; rebuildWarning = ''; renderRebuild(null);
                }
            }
            observePower(snapshot);
            const hostnameInput = find('[data-form="hostname"] [name="hostname"]');
            if (hostnameInput && !hostnameDirty) hostnameInput.value = snapshot.hostname || '';
            if (snapshot.operation?.action === 'Rebuild' && snapshot.operation.state
                && (!rebuildUnknown || (snapshot.operation.id && snapshot.operation.id !== rebuildPriorId))) {
                rebuildUnknown = ['sending', 'running', 'uncertain'].includes(snapshot.operation.state);
                renderRebuild(snapshot.operation);
            }
            const values = {...snapshot,
                state: L[snapshot.state] || L.unknown, cache: L[snapshot.cache] || L.unknown,
                billingState: L[snapshot.billingState] || L.unknown,
                bandSuspend: snapshot.bandSuspend === null ? L.unknown : snapshot.bandSuspend ? L.on : L.off};
            all('[data-field]').forEach(el => { if (Object.hasOwn(values, el.dataset.field)) el.textContent = text(values[el.dataset.field]); });
            const ipv6Header = find('[data-ipv6-header]');
            if (ipv6Header) ipv6Header.hidden = !snapshot.ipv6 || snapshot.ipv6 === snapshot.ip;
            [['cpu', L.cores], ['ram', 'MB'], ['disk', 'GB']].forEach(([name, unit]) => {
                resourceValue(name, snapshot[name], unit);
                const percent = snapshot.resourceUsage?.[name];
                resourceBar(name, Number.isFinite(percent) && percent >= 0 && percent <= 100 ? percent : null);
                const note = find(`[data-resource-note="${name}"]`);
                if (Number.isFinite(percent) && percent >= 0 && percent <= 100) note.replaceChildren(`${L.usage}: `, window.WhmcsProviderUiV1.numeric(`${format(percent)}%`));
                else note.textContent = L.allocated;
            });
            find('[data-resource-note="location"]').textContent = '';
            find('[data-resource="nic"]').hidden = !snapshot.nic;
            renderTraffic(snapshot.traffic);
            const boot = find('[name="bootorder"]');
            if (boot && !bootDirty) { boot.value = ['cda', 'dca'].includes(snapshot.bootorder) ? snapshot.bootorder : ''; find('[data-boot-apply]').dataset.action = boot.value === 'cda' ? 'Ajaxcda' : 'Ajaxdca'; }
            updateControls();
            find('[data-field="state"]').dataset.state = snapshot.state;
            [['.oc-os', snapshot.osImage], ['.oc-flag', snapshot.flag]].forEach(([selector, url]) => {
                const img = find(selector);
                img.hidden = !url;
                if (url && img.getAttribute('src') !== url) img.src = url;
                img.onerror = () => { img.hidden = true; };
            });
            const installation = find('[data-installation]'), progress = installation.querySelector('progress');
            installation.hidden = !snapshot.installing;
            const percentage = Number.isFinite(snapshot.progress) && snapshot.progress >= 0 && snapshot.progress <= 100 ? snapshot.progress : null;
            progress.hidden = percentage === null;
            if (percentage !== null) progress.value = percentage;
            find('[data-install-percent]').textContent = percentage === null ? '' : format(percentage) + '%';
            const iso = find('[name="isoimg"]');
            if (iso && Array.isArray(snapshot.isos)) {
                const selected = iso.value;
                iso.replaceChildren(new Option(L.select, ''));
                snapshot.isos.forEach(item => {
                    const value = typeof item === 'string' ? item : item?.id || item?.name;
                    if (value) iso.add(new Option(typeof item === 'string' ? item : item.name || value, value));
                });
                iso.value = selected;
                updateControls();
            }
            const pendingAction = snapshot.operation?.action === 'ChangePassword' ? 'AjaxPassChange' : snapshot.operation?.action;
            const pendingButton = all('[data-action]').find(button => button.dataset.action === pendingAction);
            const recover = pendingButton && /^[a-f0-9]{24,64}$/.test(snapshot.operation?.id || '')
                ? () => retryAction({name: pendingAction, button: pendingButton, values: {request_id: snapshot.operation.id}, priorId: '', checkOnly: true}) : null;
            if (snapshot.operation?.action === 'OperationRecovery') { hideSecret(); notice(L.waitRecovered, 'warning', 'status'); }
            else if (snapshot.operationPending && snapshot.operation?.reviewRequired) notice(L.rebuildReviewRequired, 'warning', 'status', recover);
            else if (snapshot.operationPending && powerActions.has(snapshot.operation?.action)) notice(powerMessage(snapshot.operation.action), 'warning', 'status', recover);
            else if (snapshot.operationPending && snapshot.operation?.action === 'Rebuild' && snapshot.operation?.stage === 'accepted') notice(L.rebuildAccepted, 'warning', 'status', recover);
            else if (snapshot.operationPending && snapshot.operation?.action === 'Rebuild' && snapshot.operation?.stage === 'installing') notice(L.rebuildInstalling, 'warning', 'status', recover);
            else if (snapshot.operationPending) notice(L.operationReview, 'warning', 'status', recover);
            else if (snapshot.message) notice(snapshot.message, 'warning', 'status');
            else if (find('[data-notice]').dataset.source === 'status') notice('');
            showPower();
        }
        async function refresh() {
            if (!config.vmId || document.hidden || pending.has(requestKey('PanelStatus'))) return;
            clearTimeout(timer);
            const epoch = stateEpoch;
            const button = find('[data-refresh]'); button.setAttribute('aria-busy', 'true');
            try {
                const data = await request('PanelStatus');
                if (epoch !== stateEpoch) return;
                if (data.snapshot) { renderState(data.snapshot); failures = ['stale', 'local'].includes(data.snapshot.cache) || data.snapshot.state === 'api_error' ? failures + 1 : 0; }
                else { throw new Error(L.readFailed); }
            } catch (error) { if (epoch !== stateEpoch) return; failures++; hideSecret(); notice(error instanceof TypeError ? L.readFailed : error.message || L.readFailed, 'error', 'status', refresh); state.cache = 'stale'; state.state = 'api_error'; find('[data-field="state"]').textContent = L.api_error; find('[data-field="state"]').dataset.state = 'api_error'; find('[data-field="cache"]').textContent = L.stale; updateControls(); }
            finally {
                button.removeAttribute('aria-busy');
                const cooldown = Number.isFinite(state.retryAfter) && state.retryAfter > 0 ? Math.min(300, state.retryAfter) * 1000 : Math.min(300000, 30000 * 2 ** failures);
                timer = setTimeout(refresh, failures ? cooldown + Math.random() * 1000 : state.operation?.reviewRequired ? 90000 : powerWaiting() && Date.now() < powerWatch.until ? 5000 : state.operation?.stage === 'accepted' ? 15000 : state.installing ? 30000 : 90000);
            }
        }
        function table(name, headers, rows, htmlEncoded = false) {
            const target = find(`[data-table="${name}"]`);
            if (!target) return;
            target.replaceChildren();
            const decode = value => {
                if (!htmlEncoded) return text(value);
                const decoder = document.createElement('textarea');
                decoder.innerHTML = String(value);
                return decoder.value;
            };
            const values = (Array.isArray(rows) ? rows : []).filter(Array.isArray).map(row => row.map(decode));
            const scroll = document.createElement('div'); scroll.className = 'oc-table-scroll'; target.append(scroll);
            const controls = new window.OneCloudTableControls(root, scroll, L, draw);
            function draw() {
                const query = controls.search.value.toLocaleLowerCase();
                const filtered = values.filter(row => row.join(' ').toLocaleLowerCase().includes(query));
                const {start, end} = controls.range(filtered.length);
                const t = document.createElement('table'), head = t.createTHead().insertRow(), body = t.createTBody();
                headers.forEach(label => { const th = document.createElement('th'); th.scope = 'col'; th.textContent = label; head.append(th); });
                filtered.slice(start, end).forEach(row => {
                    const tr = body.insertRow();
                    headers.forEach((_, i) => {
                        const cell = tr.insertCell();
                        if ((name === 'network' && i === 0) || (name === 'rdns' && i === 1)) {
                            const group = document.createElement('div'), bdi = document.createElement('bdi'); group.className = 'oc-inline-value'; bdi.textContent = text(row[i]); group.append(bdi, copyButton(row[i])); cell.append(group);
                            if (row[i] === state.ip) { const badge = document.createElement('span'); badge.className = 'oc-badge'; badge.dataset.tone = 'success'; badge.textContent = L.mainIp; cell.append(badge); }
                        } else if (name === 'ssh' && i === 3) {
                            const details = document.createElement('details'), summary = document.createElement('summary'), code = document.createElement('code'); summary.textContent = L.publicKey; code.className = 'oc-key-value'; code.dir = 'ltr'; code.textContent = row[i]; details.append(summary, code, copyButton(row[i])); cell.append(details);
                        } else if (name === 'ssh' && i === 2) { const badge = document.createElement('span'); badge.className = 'oc-badge'; badge.textContent = L[row[i]] || L.unknown; cell.append(badge);
                        } else { const bdi = document.createElement('bdi'); bdi.textContent = text(row[i]); if ((name === 'traffic' && i === 0) || (name === 'logs' && i === 1)) { bdi.className = 'oc-date-value'; bdi.dir = 'ltr'; } cell.append(bdi); }
                    });
                });
                if (!filtered.length) { const cell = body.insertRow().insertCell(); cell.colSpan = headers.length; cell.className = 'oc-empty'; cell.textContent = values.length ? L.noMatches : name === 'ssh' ? L.sshEmpty : L.empty; }
                scroll.replaceChildren(t);
            }
            draw();
        }
        function chart(rows) {
            const canvas = find('.oc-chart'), context = canvas.getContext('2d');
            const valid = rows.filter(row => Number.isFinite(row.total));
            canvas.hidden = !valid.length;
            if (!valid.length) { context.clearRect(0, 0, canvas.width, canvas.height); return; }
            const width = Math.max(240, canvas.clientWidth), height = 220, ratio = window.devicePixelRatio || 1;
            canvas.width = width * ratio; canvas.height = height * ratio; context.scale(ratio, ratio);
            context.direction = 'ltr'; context.textAlign = 'left';
            context.clearRect(0, 0, width, height);
            const max = Math.max(1, ...valid.map(row => row.total));
            const colors = getComputedStyle(root);
            context.strokeStyle = colors.getPropertyValue('--oc-line'); context.beginPath(); context.moveTo(38, 15); context.lineTo(38, 190); context.lineTo(width - 10, 190); context.stroke();
            context.fillStyle = colors.getPropertyValue('--oc-muted'); context.font = '11px sans-serif'; context.fillText(`${max.toFixed(1)} GB`, 40, 12);
            const space = (width - 60) / rows.length;
            context.fillStyle = colors.getPropertyValue('--oc-accent');
            rows.forEach((row, i) => { if (Number.isFinite(row.total)) { const h = row.total / max * 150; context.fillRect(45 + i * space, 190 - h, Math.max(1, space * .6), h); } });
            context.fillStyle = colors.getPropertyValue('--oc-muted'); context.fillText(rows[0]?.date || '', 40, 210);
            if (rows.length > 1) { context.textAlign = 'right'; context.fillText(rows[rows.length - 1]?.date || '', width - 12, 210); }
        }
        let trafficRows = [], trafficSequence = 0;
        async function loadTraffic() {
            const sequence = ++trafficSequence;
            const from = find('[name="from"]').value, to = find('[name="to"]').value;
            tabBusy('traffic', 1); tabNotice('traffic', '');
            try {
                if (!from || !to || from > to) throw new Error(L.invalidPeriod);
                const data = await request('Traffic', {from, to});
                if (sequence !== trafficSequence) return false;
                if (!data.traffic || !Array.isArray(data.traffic.rows)) throw new Error(L.readFailed);
                const t = data.traffic; trafficRows = t.rows; chart(t.rows);
                table('traffic', [L.date, L.in + ' GB', L.out + ' GB', L.total + ' GB'], t.rows.map(row => [row.date, row.in, row.out, row.total]));
                renderTraffic(t.summary);
                if (data.cache === 'stale') { loaded.delete('traffic'); tabNotice('traffic', L.staleNotice, loadTraffic); return false; }
                loaded.add('traffic'); tabNotice('traffic', ''); return true;
            } catch (error) {
                // An older failed range must not replace the result or notice of a newer request.
                if (sequence === trafficSequence) { loaded.delete('traffic'); tabNotice('traffic', error.message || L.readFailed, loadTraffic); }
                return false;
            } finally { tabBusy('traffic', -1); }
        }
        function setPeriod(period) {
            const end = new Date(), start = new Date();
            if (period === 'weekly') start.setDate(start.getDate() - 6);
            if (period === 'monthly') start.setDate(1);
            const date = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
            find('[name="from"]').value = date(start); find('[name="to"]').value = date(end);
            all('[data-period]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.period === period)));
        }
        function versions() {
            const family = find('[name="family"]').value, select = find('[name="LinuxOS"]'); select.replaceChildren(new Option(L.select, ''));
            templates.filter(t => (t.TemplatePrefix || t.TemplateName) === family).forEach(t => select.add(new Option(t.TemplateName, t.TemplateID)));
            all('[data-family]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.family === family)));
            updateControls();
        }
        function families() {
            const selectedFamily = find('[name="family"]').value, selectedVersion = find('[name="LinuxOS"]').value;
            const target = find('.oc-os-families'); target.replaceChildren();
            const options = Array.from(new Set(templates.map(t => t.TemplatePrefix || t.TemplateName)));
            const select = find('[name="family"]'); select.replaceChildren(new Option(L.select, ''));
            options.forEach(family => select.add(new Option(family, family)));
            window.WhmcsProviderUiV1.families(target, options, config.asset + 'img/', selectedFamily, family => { select.value = family; versions(); });
            if (!options.length) { target.classList.add('oc-empty'); target.textContent = L.empty; } else target.classList.remove('oc-empty');
            if (options.includes(selectedFamily)) select.value = selectedFamily;
            versions();
            if (templates.some(t => String(t.TemplateID) === selectedVersion && (t.TemplatePrefix || t.TemplateName) === select.value)) find('[name="LinuxOS"]').value = selectedVersion;
            updateControls();
        }
        function renderRebuild(operation, fallback = '') {
            if (operation && operation.action !== 'Rebuild') return;
            const message = operation?.reviewRequired ? L.rebuildReviewRequired : operation?.state === 'rejected' ? L.rebuildRejected
                : operation?.stage === 'completed' ? L.rebuildCompleted : operation?.stage === 'installing' ? L.rebuildInstalling
                : operation?.stage === 'accepted' ? L.rebuildAccepted : ['sending', 'uncertain'].includes(operation?.state) ? L.rebuildUncertain
                : operation?.state === 'rejected' ? L.rebuildRejected : fallback;
            const target = find('[data-rebuild-status]'); target.textContent = [message, rebuildWarning].filter(Boolean).join(' '); target.hidden = !target.textContent;
        }
        function loadTemplates() {
            if (templateJob) return templateJob;
            templateJob = Promise.resolve().then(async () => {
                templatesBusy = true; updateControls();
                const status = find('[data-templates-status]'), retry = find('[data-templates-retry]');
                status.hidden = false; status.dataset.state = 'loading'; status.textContent = L.templatesLoading;
                retry.hidden = true; retry.disabled = true;
                try {
                    for (let attempt = 0; attempt < 2; attempt++) {
                        try {
                            const data = await request('getTemplates');
                            if (!Array.isArray(data.templates) || data.templates.some(t => !t || typeof t !== 'object' || !t.TemplateID || typeof t.TemplateName !== 'string')) throw new Error(L.templatesFailed);
                            templates = data.templates; families();
                            status.dataset.state = templates.length ? 'ready' : 'empty';
                            status.textContent = !templates.length ? L.templatesEmpty : data.cache === 'stale' ? L.templatesStale : '';
                            status.hidden = !status.textContent;
                            if (data.cache !== 'stale' && templates.length) loaded.add('reinstall');
                            return;
                        } catch (error) {
                            if (attempt || error.code !== 'templates_unavailable' || error.retryAfter <= 0 || error.retryAfter > 10 || document.hidden) throw error;
                            status.textContent = L.templatesRetrying;
                            await new Promise(resolve => setTimeout(resolve, error.retryAfter * 1000 + 150));
                            if (document.hidden || currentTab !== 'reinstall') throw error;
                        }
                    }
                } catch (_) {
                    status.dataset.state = 'error'; status.textContent = L.templatesFailed; status.hidden = false;
                    loaded.delete('reinstall');
                } finally {
                    templatesBusy = false; templateJob = null; retry.disabled = false;
                    retry.hidden = !['error', 'empty'].includes(status.dataset.state) && status.textContent !== L.templatesStale;
                    updateControls();
                }
            });
            return templateJob;
        }
        function networkNotice(part, message) {
            const target = find(`[data-network-notice="${part}"]`);
            target.hidden = !message;
            target.querySelector('span').textContent = message;
        }
        function renderPtr(complete) {
            const rows = Array.from(ptrRecords.values());
            if (rows.length) table('rdns', [L.ip, L.hostname], rows.map(r => [r.ip, r.hostname]));
            else {
                const empty = document.createElement('p'); empty.className = 'oc-empty';
                empty.textContent = complete ? L.rdnsEmpty : '';
                empty.hidden = !complete;
                find('[data-table="rdns"]').replaceChildren(empty);
            }
            const select = find('[name="record_id"]'), selected = select.value;
            select.replaceChildren(new Option(L.select, ''));
            rows.forEach(record => select.add(new Option(record.ip + ' | ' + record.hostname, record.id)));
            select.value = selected;
        }
        function loadNetwork(only = '') {
            if (networkJob) return networkJob;
            const epoch = networkEpoch;
            networkJob = Promise.resolve().then(async () => {
                await Promise.all(['ips', 'ptr'].map(async part => {
                    if ((only && only !== part) || networkParts.has(part)) return;
                    const target = find(`[data-table="${part === 'ips' ? 'network' : 'rdns'}"]`);
                    const retry = find(`[data-network-retry="${part}"]`);
                    networkNotice(part, ''); retry.disabled = true; target.setAttribute('aria-busy', 'true');
                    try {
                        if (part === 'ips') {
                            const ips = await request('getIPs');
                            if (epoch !== networkEpoch) return;
                            if (!Array.isArray(ips.data) || ips.data.some(row => !Array.isArray(row))) throw new Error(L.ipsFailed);
                            table('network', [L.ip, L.ipType, L.gateway, L.netmask], ips.data.map(row => [row[0], String(row[0]).includes(':') ? 'IPv6' : 'IPv4', row[1], row[2]]), true);
                            ipv6Present = ips.cache !== 'stale' && ips.data.length ? ips.data.some(row => String(row[0]).includes(':')) : null;
                            if (ips.cache === 'stale') throw new Error(L.ipsFailed);
                        } else {
                            const ptr = await request('RdnsGet');
                            if (epoch !== networkEpoch) return;
                            if (!Array.isArray(ptr.records) || ptr.records.some(r => !r || typeof r.ip !== 'string' || r.id !== r.ip || typeof r.hostname !== 'string')) throw new Error(L.rdnsFailed);
                            const complete = !ptr.partial && !['stale', 'local', 'missing'].includes(ptr.cache);
                            if (complete) ptrRecords.clear();
                            else if (Array.isArray(ptr.resolved_ips)) ptr.resolved_ips.forEach(ip => ptrRecords.delete(ip));
                            if (Array.isArray(ptr.addresses) && !['stale', 'local', 'missing'].includes(ptr.cache)) {
                                for (const ip of ptrRecords.keys()) if (!ptr.addresses.includes(ip)) ptrRecords.delete(ip);
                            }
                            ptr.records.forEach(record => ptrRecords.set(record.ip, record));
                            renderPtr(complete);
                            if (!complete) {
                                const reason = (ptr.failures || []).includes('response_format') ? L.rdnsFormat : (ptr.failures || []).includes('authorization') ? L.rdnsAuthorization : L.rdnsFailed;
                                const error = new Error(reason); error.ptrReason = reason; throw error;
                            }
                        }
                        networkParts.add(part);
                    } catch (error) {
                        if (epoch !== networkEpoch) return;
                        if (part === 'ptr') renderPtr(false);
                        networkNotice(part, part === 'ips' ? L.ipsFailed : error.ptrReason || L.rdnsFailed);
                    } finally {
                        retry.disabled = false; target.removeAttribute('aria-busy'); updateControls();
                    }
                }));
                // Preserve partial results and avoid refetching on every tab switch.
                if (epoch !== networkEpoch) return;
                loaded.add('network'); networkLoadedAt = Date.now();
                tabNotice('network', '');
            }).finally(() => { networkJob = null; }).then(() => epoch !== networkEpoch ? loadNetwork() : undefined);
            return networkJob;
        }
        function invalidateTabs() { loaded.clear(); networkParts.clear(); networkLoadedAt = 0; networkEpoch++; }
        async function retryTab(tab) {
            loaded.delete(tab);
            tabBusy(tab, 1);
            try { await load(tab); }
            catch (error) { tabNotice(tab, error.message || L.readFailed, () => retryTab(tab)); }
            finally { tabBusy(tab, -1); }
        }
        async function load(tab) {
            if (tab === 'network' && Date.now() - networkLoadedAt > 60000) { loaded.delete(tab); networkParts.clear(); }
            if (loaded.has(tab)) return;
            let cache = 'live';
            if (tab === 'network') {
                await loadNetwork(); return;
            } else if (tab === 'logs') { const data = await request('getInstancelogs'); table('logs', [L.event, L.time], data.data || [], true);
                cache = data.cache;
            } else if (tab === 'traffic') { if (!await loadTraffic()) return;
            } else if (tab === 'ssh') { const data = await request('SshList'); table('ssh', [L.keyName, 'SHA256', L.state, L.publicKey], (data.keys || []).map(key => [key.name, key.fingerprint, key.state, key.publicKey]));
            } else if (tab === 'reinstall') {
                await loadTemplates(); return;
            }
            if (cache === 'stale') tabNotice(tab, L.staleNotice, () => retryTab(tab)); else { loaded.add(tab); tabNotice(tab, ''); }
        }
        async function selectTab(button) {
            currentTab = button.dataset.tab;
            if ((find('[data-notice]').dataset.source || '').startsWith('tab:')) notice('');
            const priorNotice = tabNotices.get(currentTab);
            if (priorNotice) tabNotice(currentTab, priorNotice.message, priorNotice.retry);
            all('[data-tab]').forEach(b => { b.setAttribute('aria-selected', String(b === button)); b.tabIndex = b === button ? 0 : -1; });
            all('[data-view]').forEach(view => { view.hidden = view.dataset.view !== currentTab; });
            if (currentTab !== 'overview') hideSecret();
            const selected = currentTab;
            const loading = !loaded.has(selected) && !['overview', 'reinstall'].includes(selected);
            tabBusy(selected, loading ? 1 : 0);
            try { await load(selected); } catch (e) { tabNotice(selected, e.message || L.readFailed, () => retryTab(selected)); }
            finally { tabBusy(selected, loading ? -1 : 0); }
        }
        function confirm(action) {
            const dialog = find('.oc-dialog'), input = find('.oc-confirm-label input');
            const warnings = {Rebuild: L.erase, AjaxPassChange: L.passwordWarning, AjaxStop: L.shutdownWarning, AjaxRestart: L.restartWarning, AjaxPowerOff: L.danger, RescueEnable: L.danger, RescueDisable: L.danger};
            find('[data-confirm-message]').textContent = warnings[action] || L.changeWarning;
            find('.oc-confirm-label').hidden = true; input.value = '';
            const yes = find('[data-confirm]'), cancel = find('[data-cancel]'); yes.disabled = false;
            yes.textContent = action === 'Rebuild' ? (root.dir === 'rtl' ? 'تأیید می‌کنم' : 'I confirm') : L.continue;
            dialog.showModal();
            return new Promise(resolve => {
                const cleanup = value => { dialog.close(); yes.removeEventListener('click', accept); cancel.removeEventListener('click', reject); dialog.removeEventListener('cancel', reject); input.removeEventListener('input', validate); resolve(value); };
                const accept = () => cleanup(action === 'Rebuild' ? 'yes' : true);
                const reject = event => { event?.preventDefault(); cleanup(false); };
                const validate = () => { yes.disabled = input.value !== config.vmId; };
                yes.addEventListener('click', accept); cancel.addEventListener('click', reject); dialog.addEventListener('cancel', reject); input.addEventListener('input', validate);
            });
        }
        let mutating = false;
        function hostnameSaved(hostname) {
            state.hostname = hostname;
            all('[data-field="hostname"]').forEach(el => { el.textContent = hostname; });
            const input = find('[data-form="hostname"] [name="hostname"]'); if (input) input.value = hostname;
            hostnameDirty = false; closeHostname();
        }
        async function retryAction(attempt) {
            attemptNotice(attempt, L.retryChecking);
            try {
                if (attempt.name === 'SshAdd') { await action(attempt.button, attempt); return; }
                const data = await request('RetryOperation', {request_id: attempt.values.request_id, prior_id: attempt.priorId, retry_action: attempt.name});
                if (data.operation) { state.operation = data.operation; if (attempt.name === 'Rebuild') renderRebuild(data.operation); }
                if (data.resolution === 'retry') {
                    rebuildUnknown = false; state.operationPending = false;
                    if (attempt.checkOnly) { await refresh(); notice(L.retrySuperseded); }
                    else await action(attempt.button, attempt);
                } else if (data.resolution === 'applied') {
                    rebuildUnknown = false; state.operationPending = false;
                    invalidateTabs(); await refresh();
                    if (data.hostname) hostnameSaved(data.hostname);
                    notice(data.hostname ? L.hostnameSaved : L.retryApplied, 'success');
                } else if (data.resolution === 'sync_pending') {
                    if (data.hostname) hostnameSaved(data.hostname);
                    attemptNotice(attempt, L.hostnameSyncPending);
                } else if (data.resolution === 'superseded') {
                    await refresh(); notice(L.retrySuperseded);
                } else {
                    await refresh();
                    if (state.operation?.id === attempt.values.request_id && !state.operationPending
                        && (state.operation.state === 'rejected' || ['OperationReview', 'OperationRecovery'].includes(state.operation.action)
                            || (state.operation.action === 'Rebuild' && state.operation.stage === 'completed'))) return;
                    const message = state.operation?.reviewRequired ? L.rebuildReviewRequired : powerActions.has(data.operation?.action) ? powerMessage(data.operation.action)
                        : data.operation?.action === 'Rebuild' && data.operation?.stage === 'installing' ? L.rebuildInstalling
                        : data.operation?.action === 'Rebuild' && data.operation?.stage === 'accepted' ? L.rebuildAccepted : L.retryUnknown;
                    attemptNotice(attempt, message);
                }
            } catch (error) { attemptNotice(attempt, error.message || L.readFailed, 'error'); }
        }
        async function action(button, retry = null) {
            if (mutating || !config.active || (!retry && (button.disabled || retryBusy))) return;
            const name = retry?.name || button.dataset.action;
            let attempt = retry;
            mutating = true;
            find('.oc-more')?.removeAttribute('open');
            updateControls();
            try {
                const confirmation = name === 'AjaxStart' ? true : await confirm(name);
                if (!confirmation) return;
                button.disabled = true; button.setAttribute('aria-busy', 'true'); hideSecret();
                if (powerActions.has(name)) { powerWatch = {name, phase: 'sending', until: Date.now() + 120000}; showPower(); }
                const statusRead = pending.get(requestKey('PanelStatus'));
                if (statusRead) await statusRead.catch(() => {});
                stateEpoch++;
                const values = retry ? {...retry.values} : {};
                if (!retry) {
                if (name === 'Rebuild') { values.LinuxOS = find('[name="LinuxOS"]').value; values.confirmation = confirmation; }
                if (name === 'IsoMount') values.isoimg = find('[name="isoimg"]').value;
                if (name === 'RescueEnable') values.rescue_password = find('[name="rescue_password"]').value;
                if (name === 'SshAdd') { values.name = find('[name="key_name"]').value; values.public_key = find('[name="public_key"]').value; }
                if (name === 'HostChange') values.hostname = button.closest('[data-form]').querySelector('[name="hostname"]').value.trim().toLowerCase();
                if (name === 'RdnsAdd') { values.ip = find('[data-form="rdns"] [name="ip"]').value; values.hostname = find('[data-form="rdns"] [name="hostname"]').value; }
                if (['RdnsEdit', 'RdnsDelete'].includes(name)) { values.record_id = find('[name="record_id"]').value; values.hostname = find('[name="ptr_hostname"]').value; }
                values.request_id = Array.from(crypto.getRandomValues(new Uint8Array(16)), value => value.toString(16).padStart(2, '0')).join('');
                }
                if (name === 'HostChange' && (values.hostname.length > 253 || !values.hostname.split('.').every(label => /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(label)))) {
                    notice(L.hostnameInvalid, 'error'); return;
                }
                if (name === 'RescueEnable' && (!values.rescue_password || values.rescue_password.length < 12 || values.rescue_password.length > 128 || /[\x00-\x1F\x7F]/.test(values.rescue_password))) {
                    notice(L.rescuePasswordInvalid, 'error'); return;
                }
                attempt = {button, name, values, priorId: retry?.priorId ?? state.operation?.id ?? ''};
                if (!powerActions.has(name)) { powerWatch = null; notice(''); }
                else { powerWatch.id = values.request_id; showPower(); }
                if (name === 'Rebuild') { rebuildPriorId = state.operation?.id || ''; rebuildWarning = ''; }
                let data;
                try { data = await request(name, values); }
                finally {
                    if (name === 'RescueEnable') {
                        const field = find('[name="rescue_password"]');
                        if (field.value === values.rescue_password) field.value = '';
                        delete values.rescue_password;
                        attempt.checkOnly = true;
                    }
                }
                if (data.status === 'empty') { powerWatch = null; notice(L.empty); return; }
                notice(name === 'SshAdd' ? L.sshNotice : data.status === 'warning' ? L.operationReview : L.operationAccepted, data.status === 'warning' ? 'warning' : 'success');
                if (powerActions.has(name)) {
                    powerWatch.phase = 'waiting'; powerWatch.until = Date.now() + 120000;
                    if (data.operation) state.operation = data.operation;
                    showPower();
                }
                if (name === 'Rebuild') {
                    const operation = data.operation || {action: 'Rebuild', state: 'success', stage: 'accepted'};
                    rebuildWarning = data.status === 'warning' ? L.rebuildCredentialWarning : '';
                    state.operation = operation; state.operationPending = true;
                    renderRebuild(operation); notice(L.rebuildAccepted, 'warning');
                }
                if (data.password) showSecret(data.password);
                if (name === 'HostChange' && data.hostname) hostnameSaved(data.hostname);
                if (['Ajaxcda', 'Ajaxdca'].includes(name)) bootDirty = false;
                invalidateTabs(); await refresh();
                if (name === 'HostChange') {
                    if (data.hostname) hostnameSaved(data.hostname);
                    notice(data.status === 'warning' ? L.hostnameSyncPending : L.hostnameSaved, data.status === 'warning' ? 'warning' : 'success', 'operation', data.status === 'warning' ? () => retryAction(attempt) : null);
                }
                // Follow-up read failures cannot change an already accepted mutation into a failure.
                if (state.state !== 'api_error' && name !== 'Rebuild') await load(currentTab).catch(() => {});
            } catch (e) {
                if (powerActions.has(name)) {
                    powerWatch = null;
                    if (e.sent && (!e.moduleResponse || ['sending', 'uncertain', 'running'].includes(e.operation?.state))) state.operationPending = true;
                }
                if (name === 'Rebuild') {
                    rebuildUnknown = !!e.sent && !e.moduleResponse;
                    if (e.operation && ['sending', 'uncertain'].includes(e.operation.state)) rebuildUnknown = true;
                    if (e.operation && ['accepted', 'installing'].includes(e.operation.stage)) state.operationPending = true;
                    const current = e.operation?.action === 'Rebuild' && e.operation.stage !== 'completed' ? e.operation : null;
                    renderRebuild(current, rebuildUnknown ? L.rebuildUncertain : L.rebuildNotSent);
                    if (attempt) attemptNotice(attempt, find('[data-rebuild-status]').textContent);
                    else notice(find('[data-rebuild-status]').textContent, 'warning');
                    if (rebuildUnknown) await refresh();
                } else if (attempt) attemptNotice(attempt, e.message || L.failed, 'error');
                else notice(e.message || L.failed, 'error');
            } finally { button.removeAttribute('aria-busy'); mutating = false; updateControls(); }
        }
        function closeHostname() {
            const editor = find('[data-form="hostname-inline"]'); if (!editor) return;
            editor.hidden = true; find('.oc-hostname-heading').hidden = false;
        }
        find('[data-hostname-edit]')?.addEventListener('click', () => {
            const editor = find('[data-form="hostname-inline"]'), input = editor.querySelector('input');
            input.value = state.hostname || ''; editor.hidden = false; find('.oc-hostname-heading').hidden = true; input.focus(); input.select();
        });
        find('[data-hostname-cancel]')?.addEventListener('click', closeHostname);
        find('[data-form="hostname-inline"] input')?.addEventListener('keydown', event => {
            if (event.key === 'Escape') { event.preventDefault(); closeHostname(); }
            if (event.key === 'Enter') { event.preventDefault(); action(find('[data-form="hostname-inline"] [data-action]')); }
        });
        find('[data-form="hostname"] input')?.addEventListener('input', () => { hostnameDirty = true; });
        find('[data-notice-retry]').addEventListener('click', async () => {
            if (retryBusy || mutating || !retryHandler) return;
            const handler = retryHandler, button = find('[data-notice-retry]');
            retryBusy = true; button.disabled = true; button.setAttribute('aria-busy', 'true'); updateControls();
            try { await handler(); } finally { retryBusy = false; button.disabled = false; button.removeAttribute('aria-busy'); updateControls(); }
        });
        all('[data-action]').forEach(button => button.addEventListener('click', () => action(button)));
        find('[name="bootorder"]')?.addEventListener('change', event => { bootDirty = true; find('[data-boot-apply]').dataset.action = event.target.value === 'cda' ? 'Ajaxcda' : 'Ajaxdca'; updateControls(); });
        find('[data-pae-toggle]')?.addEventListener('change', event => { const toggle = event.target; toggle.dataset.action = toggle.checked ? 'AjaxpaeOn' : 'AjaxpaeOff'; action(toggle); });
        function consoleDiagnostic(code, details = {}) {
            const box = find('[data-console-diagnostic]'); if (!box) return;
            box.replaceChildren(); box.hidden = !code;
            if (!code) return;
            const report = {code: /^console_[a-z_]{1,40}$/.test(code) ? code : 'console_php_closed'};
            if (['worker_start', 'worker_heartbeat', 'tcp_connect', 'http_wait', 'http_response', 'rfb_handshake'].includes(details?.stage)) report.stage = details.stage;
            for (const [key, limit] of [['errno', 65535], ['attempts', 3], ['elapsed_ms', 60000], ['http_status', 599]]) {
                if (Number.isInteger(details?.[key]) && details[key] >= 0 && details[key] <= limit) report[key] = details[key];
            }
            const summary = Object.entries(report).map(([key, value]) => key + '=' + value).join(' | ');
            const output = document.createElement('code'); output.dir = 'ltr'; output.textContent = summary;
            box.append(output, copyButton(summary));
        }
        function maskExternalSecret() {
            clearTimeout(externalMaskTimer);
            const input = find('[data-console-value="password"]'); if (!input) return;
            input.type = 'password';
            find('[data-console-secret="reveal"]').hidden = false;
            find('[data-console-secret="hide"]').hidden = true;
        }
        function clearExternalDetails() {
            externalEpoch++; clearTimeout(externalTimer); maskExternalSecret();
            all('[data-console-value]').forEach(input => { input.value = ''; });
            all('[data-console-copy], [data-console-secret]').forEach(button => { button.disabled = true; });
            const details = find('[data-console-details]'); if (details) details.hidden = true;
            const status = find('[data-console-details-status]'); if (status) { status.textContent = ''; status.hidden = true; delete status.dataset.error; }
            const button = find('[data-console-details-load]');
            if (button) { button.disabled = false; button.removeAttribute('aria-busy'); button.querySelector('span').textContent = L.consoleDirectLoad; }
        }
        async function loadExternalDetails() {
            if (!config.active || !config.vmId || consoleMode !== 'direct' || !find('.oc-console')?.open) return;
            clearExternalDetails();
            const epoch = externalEpoch, button = find('[data-console-details-load]'), status = find('[data-console-details-status]');
            const current = () => epoch === externalEpoch && consoleMode === 'direct' && find('.oc-console').open && !document.hidden;
            button.disabled = true; button.setAttribute('aria-busy', 'true'); status.hidden = false; status.textContent = L.loading;
            try {
                await consoleClosing;
                if (!current()) return;
                const data = await request('ConsoleExternal');
                if (!current()) return;
                if (data.status !== 'success' || typeof data.host !== 'string' || !data.host || data.host.length > 45
                    || !Number.isInteger(data.port) || data.port < 1 || data.port > 65535
                    || typeof data.password !== 'string' || !data.password || data.password.length > 4096) throw new Error();
                for (const field of ['host', 'port', 'password']) find(`[data-console-value="${field}"]`).value = data[field];
                all('[data-console-copy], [data-console-secret]').forEach(control => { control.disabled = false; });
                find('[data-console-details]').hidden = false; status.hidden = true;
                button.querySelector('span').textContent = L.refresh;
                externalTimer = setTimeout(clearExternalDetails, 120000);
            } catch (_) {
                if (!current()) return;
                status.textContent = L.consoleDirectFailed; status.dataset.error = 'true'; status.hidden = false;
                button.querySelector('span').textContent = L.retry;
            } finally {
                if (current()) { button.disabled = false; button.removeAttribute('aria-busy'); }
            }
        }
        function selectConsoleMode(mode) {
            if (!config.active || !config.vmId || !['online', 'direct'].includes(mode)) return;
            const panel = find('.oc-console'); if (!panel) return;
            consoleMode = mode; clearExternalDetails();
            all('[data-console-mode]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.consoleMode === mode)));
            all('[data-console-view]').forEach(view => { view.hidden = view.dataset.consoleView !== mode; });
            find('[data-console-state]').hidden = mode !== 'online';
            if (!panel.open) panel.showModal();
            if (mode === 'online') void connectConsole();
            else { disconnectConsole(); void loadExternalDetails(); }
        }
        async function connectConsole() {
            if (connecting) return;
            const panel = find('.oc-console');
            if (!config.active || !config.vmId || !panel) return;
            if (!panel.open) panel.showModal();
            disconnectConsole();
            consoleDiagnostic('');
            const epoch = consoleEpoch;
            connecting = true;
            find('[data-console-reconnect]').disabled = true;
            find('[data-console-state]').textContent = L.connecting;
            consoleTimer = setTimeout(() => {
                if (epoch !== consoleEpoch) return;
                const code = consoleChannel ? (consoleChannel.readyState === 1 ? 'console_rfb_timeout' : 'console_php_timeout') : '';
                disconnectConsole(); find('[data-console-state]').textContent = code ? consoleMessage(code) : L.consoleUnavailable;
                consoleDiagnostic(code, {stage: code === 'console_rfb_timeout' ? 'rfb_handshake' : 'worker_start'});
            }, 60000);
            try {
                await consoleClosing;
                if (epoch !== consoleEpoch || !panel.open) return;
                const data = await request('AjaxVncInfo');
                if (epoch !== consoleEpoch || !panel.open) return;
                if (typeof data.ticket !== 'string' || (data.transport !== 'php' && typeof data.url !== 'string')) throw new Error(L.consoleUnavailable);
                const {default: RFB} = await import(new URL(config.asset + 'vendor/novnc/core/rfb.js', document.baseURI).href);
                if (epoch !== consoleEpoch || !panel.open) return;
                if (data.transport === 'php') {
                    const {default: PhpConsoleChannel} = await import(new URL(config.asset + 'js/php-console.js?v=1.0-final', document.baseURI).href);
                    if (epoch !== consoleEpoch || !panel.open) return;
                    if (typeof data.password !== 'string' || !data.password) throw new Error(L.consoleUnavailable);
                    consoleChannel = new PhpConsoleChannel(config.url, token, data.ticket);
                    rfb = new RFB(find('.oc-console-screen'), consoleChannel, {credentials: {password: data.password}, shared: true});
                    data.password = '';
                } else {
                    rfb = new RFB(find('.oc-console-screen'), data.url, {wsProtocols: ['binary', 'oc.' + data.ticket]});
                }
                rfb.scaleViewport = true;
                rfb.addEventListener('connect', () => {
                    if (epoch !== consoleEpoch) return;
                    clearTimeout(consoleTimer); connecting = false; find('[data-console-reconnect]').disabled = false;
                    find('[data-console-state]').textContent = L.connected; find('[data-console-cad]').disabled = false;
                });
                rfb.addEventListener('disconnect', event => {
                    if (epoch !== consoleEpoch) return;
                    const message = consoleChannel?.code ? consoleMessage(consoleChannel.code) : event.detail.clean ? L.disconnect : L.consoleUnavailable;
                    const code = consoleChannel?.code, diagnostics = consoleChannel?.diagnostics;
                    disconnectConsole(); find('[data-console-state]').textContent = message;
                    consoleDiagnostic(code, diagnostics);
                });
                rfb.addEventListener('credentialsrequired', () => { if (epoch === consoleEpoch) { disconnectConsole(); find('[data-console-state]').textContent = L.consoleUnavailable; } });
            } catch (e) {
                if (epoch !== consoleEpoch) return;
                disconnectConsole(); find('[data-console-state]').textContent = e.message || L.consoleUnavailable;
            }
        }
        function disconnectConsole() {
            consoleEpoch++; clearTimeout(consoleTimer); connecting = false;
            const connection = rfb; rfb = null; connection?.disconnect();
            const channel = consoleChannel; consoleChannel = null;
            if (channel) consoleClosing = Promise.resolve(channel.close());
            find('[data-console-reconnect]')?.removeAttribute('disabled');
            const cad = find('[data-console-cad]'); if (cad) cad.disabled = true;
            const stateLabel = find('[data-console-state]'); if (stateLabel) stateLabel.textContent = L.disconnect;
        }
        function closeConsole() {
            clearExternalDetails(); disconnectConsole(); find('.oc-console')?.close();
        }
        find('[data-console-open]')?.addEventListener('click', () => selectConsoleMode('online'));
        all('[data-console-mode]').forEach(button => button.addEventListener('click', () => {
            if (button.dataset.consoleMode !== consoleMode) selectConsoleMode(button.dataset.consoleMode);
        }));
        find('[data-console-details-load]')?.addEventListener('click', loadExternalDetails);
        all('[data-console-secret]').forEach(button => button.addEventListener('click', () => {
            maskExternalSecret();
            if (button.dataset.consoleSecret === 'reveal') {
                find('[data-console-value="password"]').type = 'text'; button.hidden = true;
                find('[data-console-secret="hide"]').hidden = false;
                externalMaskTimer = setTimeout(maskExternalSecret, 30000);
            }
        }));
        find('[data-console-reconnect]')?.addEventListener('click', connectConsole);
        find('[data-console-disconnect]')?.addEventListener('click', disconnectConsole);
        find('[data-console-close]')?.addEventListener('click', closeConsole);
        find('.oc-console')?.addEventListener('cancel', event => { event.preventDefault(); closeConsole(); });
        find('.oc-console')?.addEventListener('close', () => {
            if (!find('.oc-console')?.open) { clearExternalDetails(); disconnectConsole(); }
        });
        find('[data-console-cad]')?.addEventListener('click', () => rfb?.sendCtrlAltDel());
        const fullscreen = find('[data-console-fullscreen]');
        if (fullscreen) {
            fullscreen.hidden = !document.fullscreenEnabled;
            const viewport = find('[data-console-view="online"]');
            fullscreen.addEventListener('click', async () => {
                try { if (document.fullscreenElement === viewport) await document.exitFullscreen(); else await viewport.requestFullscreen(); }
                catch (_) { find('[data-console-state]').textContent = L.failed; }
            });
            document.addEventListener('fullscreenchange', () => fullscreen.setAttribute('aria-pressed', String(document.fullscreenElement === viewport)));
        }
        all('[data-tab]').forEach(button => {
            const id = 'onecloud-panel-' + panelIndex + '-' + button.dataset.tab;
            const view = find(`[data-view="${button.dataset.tab}"]`);
            button.id = id + '-tab'; button.setAttribute('aria-controls', id);
            if (view) { view.id = id; view.setAttribute('aria-labelledby', button.id); view.tabIndex = 0; }
            button.addEventListener('click', () => selectTab(button));
            button.addEventListener('keydown', event => {
                if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
                event.preventDefault(); const tabs = all('[data-tab]'); const index = tabs.indexOf(button);
                const direction = L.dir === 'rtl' ? -1 : 1;
                const next = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + (event.key === 'ArrowRight' ? direction : -direction) + tabs.length) % tabs.length;
                tabs[next].focus(); selectTab(tabs[next]);
            });
        });
        all('[data-period]').forEach(button => button.addEventListener('click', () => { setPeriod(button.dataset.period); void loadTraffic(); }));
        find('[data-traffic]').addEventListener('click', () => { all('[data-period]').forEach(button => button.setAttribute('aria-pressed', 'false')); void loadTraffic(); });
        find('[name="family"]').addEventListener('change', versions);
        find('[data-templates-retry]').addEventListener('click', () => { loaded.delete('reinstall'); void loadTemplates(); });
        all('[data-network-retry]').forEach(button => button.addEventListener('click', () => {
            const part = button.dataset.networkRetry;
            void loadNetwork(part).catch(() => networkNotice(part, part === 'ips' ? L.ipsFailed : L.rdnsFailed));
        }));
        find('[name="record_id"]').addEventListener('change', updateControls);
        find('[name="isoimg"]')?.addEventListener('change', updateControls);
        find('[name="LinuxOS"]').addEventListener('change', updateControls);
        find('[data-hide-secret]')?.addEventListener('click', hideSecret);
        find('[data-refresh]').addEventListener('click', async () => { invalidateTabs(); await refresh(); if (state.state === 'api_error') return; const tab = currentTab; try { await load(tab); } catch (e) { tabNotice(tab, e.message || L.readFailed, () => retryTab(tab)); } });
        find('[data-reveal]')?.addEventListener('click', async event => {
            const button = event.currentTarget; button.disabled = true; button.setAttribute('aria-busy', 'true');
            const epoch = ++secretEpoch;
            try {
                const data = await request('RevealPassword');
                if (epoch !== secretEpoch || document.hidden || currentTab !== 'overview') return;
                showSecret(data.password); notice(data.password ? L.deliveryPassword : L.empty);
            } catch (e) { if (epoch === secretEpoch && !document.hidden && currentTab === 'overview') notice(e.message); }
            finally { button.disabled = false; button.removeAttribute('aria-busy'); }
        });
        root.addEventListener('click', async event => {
            const button = event.target.closest('[data-copy], [data-copy-value], [data-console-copy]'); if (!button || !root.contains(button) || button.disabled) return;
            const external = ['host', 'port', 'password'].includes(button.dataset.consoleCopy) ? button.dataset.consoleCopy : '';
            const value = external ? find(`[data-console-value="${external}"]`).value : button.dataset.copyValue || (button.dataset.copy === 'password' ? find('.oc-secret input').value : state[button.dataset.copy]);
            try { if (value) { await navigator.clipboard.writeText(value); button.dataset.copied = L.copied; button.setAttribute('aria-label', L.copied); setTimeout(() => { delete button.dataset.copied; button.setAttribute('aria-label', L.copy); }, 1800); } } catch (_) { notice(L.failed, 'error'); }
        });
        document.addEventListener('click', event => { if (!event.target.closest('.oc-more')) find('.oc-more')?.removeAttribute('open'); });
        root.addEventListener('keydown', event => { if (event.key === 'Escape') find('.oc-more')?.removeAttribute('open'); });
        document.addEventListener('visibilitychange', () => { clearTimeout(timer); if (document.hidden) { hideSecret(); clearExternalDetails(); } else refresh(); });
        window.addEventListener('pagehide', () => { clearTimeout(timer); controllers.forEach(controller => controller.abort()); hideSecret(); clearExternalDetails(); disconnectConsole(); });
        new ResizeObserver(() => { if (currentTab === 'traffic') chart(trafficRows); }).observe(root);
        setPeriod('monthly');
        updateControls();
        if (!config.vmId || !config.active) { const consoleButton = find('[data-console-open]'); if (consoleButton) consoleButton.disabled = true; }
        if (config.vmId) refresh(); else notice(L.vmMissing);
    });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialize, {once:true}); else initialize();
})();
