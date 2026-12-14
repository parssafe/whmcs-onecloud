(() => {
    'use strict';
    document.querySelectorAll('[data-admin-form="diagnoseService"]').forEach(form => {
        if (form.dataset.diagnosticReady) return;
        const root = form.closest('.oc-admin');
        const result = root.querySelector('[data-diagnostic-result]');
        const report = root.querySelector('[data-diagnostic-report]');
        const status = root.querySelector('[data-diagnostic-status]');
        const copyStatus = root.querySelector('[data-diagnostic-copy-status]');
        const button = form.querySelector('[type="submit"]');
        const nativeButton = form.querySelector('[data-diagnostic-native]');
        if (!result || !report || !status || !copyStatus || !button) return;
        form.dataset.diagnosticReady = '1';
        let pending = false;
        const localConsole = {
            bridge_origin_valid: form.dataset.bridgeOriginValid === '1',
            bridge_secret_valid: form.dataset.bridgeSecretValid === '1',
            whmcs_https: form.dataset.whmcsHttps === '1',
            selected_transport: form.dataset.consoleTransport || 'unknown',
            php_network_crypto_available: form.dataset.phpConsoleAvailable === '1',
            host_concurrency_and_outbound_tcp: 'not_tested'
        };
        function show(data, message, failed = false) {
            report.value = JSON.stringify(data, null, 2);
            report.scrollTop = 0;
            report.scrollLeft = 0;
            result.hidden = false;
            status.textContent = message;
            status.classList.toggle('oc-error', failed);
            copyStatus.textContent = '';
            if (nativeButton) nativeButton.hidden = !failed;
        }
        root.querySelector('[data-copy-diagnostic]')?.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(report.value);
                copyStatus.textContent = 'Copied.';
            } catch (_) {
                report.focus();
                report.select();
                copyStatus.textContent = 'Clipboard unavailable. Report selected.';
            }
        });
        form.addEventListener('submit', async event => {
            event.stopImmediatePropagation();
            if (event.submitter === nativeButton && !pending) return;
            event.preventDefault();
            if (pending) return;
            pending = true;
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            const started = Date.now();
            const scope = ['network', 'console'].includes(form.elements.scope.value) ? form.elements.scope.value : 'unknown';
            const context = {build: form.dataset.build, checked_at_utc: new Date().toISOString(), scope,
                ...(scope === 'console' ? {local_console: localConsole} : {}),
                failed_stage: 'admin_request', http_code: null, redirected: false, body_format: 'not_received'};
            const fail = outcome => ({...context, elapsed_ms: Date.now() - started, outcome});
            show(fail('request_in_progress'), 'Running read-only check...');
            let timer;
            let controller;
            try {
                controller = new AbortController();
                const body = new URLSearchParams(new FormData(form));
                body.delete('diagnostic_display');
                body.set('oc_action', 'diagnoseService');
                body.set('token', root.dataset.token);
                const request = async () => {
                    const response = await fetch(form.action, {method: 'POST', credentials: 'same-origin', cache: 'no-store',
                        headers: {Accept: 'application/json'}, body, signal: controller.signal});
                    context.http_code = response.status;
                    context.redirected = response.redirected;
                    context.failed_stage = 'admin_response';
                    const text = await response.text();
                    context.body_format = text.trim() ? 'invalid_json' : 'empty';
                    let data;
                    try { data = JSON.parse(text); context.body_format = 'json'; } catch (_) { /* Only safe classifications enter the report. */ }
                    const valid = data && !Array.isArray(data) && typeof data === 'object'
                        && ['success', 'error'].includes(data.status) && data.diagnostic
                        && typeof data.diagnostic === 'object' && !Array.isArray(data.diagnostic)
                        && typeof data.diagnostic.build === 'string' && typeof data.diagnostic.outcome === 'string'
                        && data.diagnostic.scope === scope;
                    if (valid && !response.redirected) return {report: data.diagnostic, failed: !response.ok || data.status !== 'success'};
                    const outcome = response.redirected ? 'redirected_response' : !response.ok ? 'http_error'
                        : context.body_format === 'empty' ? 'empty_response' : context.body_format === 'invalid_json' ? 'invalid_json' : 'missing_diagnostic';
                    return {report: fail(outcome), failed: true};
                };
                // The deadline also covers a stalled response body or a transport that ignores abort.
                const value = await Promise.race([request(), new Promise((_, reject) => {
                    timer = setTimeout(() => { controller.abort(); reject(new Error('diagnostic_timeout')); }, 26000);
                })]);
                const outcome = value.report.outcome;
                let message = value.failed ? 'Diagnostic incomplete. The failure report is below. Run the check again to retry.'
                    : 'Diagnostic report received. No service changes were made.';
                if (outcome === 'console_response_received_not_connected') {
                    message = 'VNC response received; a browser console connection has not been established.';
                } else if (['diagnostic_failed', 'vm_information_unavailable', 'console_read_failed'].includes(outcome)) {
                    message = 'Some checks could not finish. Completed checks and the failure stage are shown below.';
                }
                if (value.failed && [401, 403].includes(context.http_code)) {
                    message = 'Access denied. Refresh Settings and sign in again if needed, then run the check.';
                } else if (outcome === 'redirected_response') {
                    message = 'The request was redirected. Refresh Settings and sign in again, then run the check.';
                }
                show(value.report, message, value.failed);
            } catch (error) {
                const timeout = error?.message === 'diagnostic_timeout' || controller?.signal.aborted;
                show(fail(timeout ? 'timeout' : 'request_failed'), timeout
                    ? 'The check timed out. No automatic retry was sent. Run the check again to retry.'
                    : 'The diagnostic request failed. No automatic retry was sent. Run the check again to retry.', true);
            } finally {
                clearTimeout(timer);
                pending = false;
                button.disabled = false;
                button.removeAttribute('aria-busy');
            }
        });
    });
})();
