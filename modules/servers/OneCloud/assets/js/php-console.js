/* HTTP byte channel for noVNC. Lost exchanges terminate; input is never replayed. */
export default class PhpConsoleChannel {
    constructor(url, token, ticket) {
        const endpoint = new URL(url, document.baseURI);
        if (endpoint.origin !== location.origin || !/^[a-f0-9]{64}$/.test(ticket)) throw new Error('Invalid console endpoint');
        this.url = endpoint.href; this.token = token; this.ticket = ticket;
        this.readyState = 0; this.binaryType = 'arraybuffer'; this.protocol = 'binary'; this.bufferedAmount = 0;
        this.onopen = null; this.onclose = null; this.onmessage = null; this.onerror = null;
        this.code = ''; this.diagnostics = {}; this.sequence = 0; this.queue = []; this.controllers = new Set();
        this.polling = false; this.timer = setTimeout(() => this.start(), 0);
        this.closing = null;
    }

    async post(action, values = {}, timeout = 20000, keepalive = false) {
        const controller = new AbortController(); this.controllers.add(controller);
        const timer = setTimeout(() => controller.abort(), timeout);
        let abort;
        const interrupted = new Promise((_, reject) => {
            abort = () => reject(Object.assign(new Error('Console request interrupted'), {consoleCode: 'console_php_timeout', diagnostics: {stage: 'http_wait'}}));
            controller.signal.addEventListener('abort', abort, {once: true});
        });
        try {
            const response = await Promise.race([interrupted, fetch(this.url, {method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error', keepalive,
                headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest', 'X-OneCloud-Ajax': '1'},
                body: new URLSearchParams({subaction: action, token: this.token(), ticket: this.ticket, ...values}), signal: controller.signal})]);
            if (!response.ok) throw Object.assign(new Error('Console HTTP failure'), {consoleCode: 'console_php_http', diagnostics: {stage: 'http_response', http_status: response.status}});
            let data;
            try { data = await Promise.race([interrupted, response.json()]); }
            catch (error) { if (error.consoleCode) throw error; throw Object.assign(new Error('Invalid console response'), {consoleCode: 'console_php_response', diagnostics: {stage: 'http_response'}}); }
            if (data?.status !== 'success') throw Object.assign(new Error('Console request rejected'), {consoleCode: 'console_php_response', diagnostics: {stage: 'http_response'}});
            return data;
        } catch (error) {
            if (error.consoleCode) throw error;
            throw Object.assign(new Error('Console network failure'), {consoleCode: 'console_php_network', diagnostics: {stage: 'http_wait'}});
        } finally { clearTimeout(timer); controller.signal.removeEventListener('abort', abort); this.controllers.delete(controller); }
    }

    start() {
        if (this.readyState === 3) return;
        // The worker request owns the TCP socket. Exchanges use other PHP workers.
        this.post('ConsoleRun', {}, 330000).then(data => {
            if (this.readyState !== 3) this.fail(data.code || 'console_php_closed', data.diagnostics);
        }).catch(error => this.fail(error.consoleCode || 'console_php_timeout', error.diagnostics));
        this.poll();
    }

    send(data) {
        if (this.readyState !== 1) throw new Error('Console channel is not open');
        const bytes = data instanceof ArrayBuffer ? new Uint8Array(data) : new Uint8Array(data.buffer, data.byteOffset, data.byteLength);
        if (this.bufferedAmount + bytes.length > 2097152) { this.fail('console_php_closed'); return; }
        this.queue.push(bytes.slice()); this.bufferedAmount += bytes.length;
        clearTimeout(this.timer); this.timer = setTimeout(() => this.poll(), 20);
    }

    async poll() {
        if (this.readyState === 3 || this.polling) return;
        this.polling = true;
        try {
            const batch = new Uint8Array(Math.min(this.bufferedAmount, 65536));
            let offset = 0;
            while (offset < batch.length) {
                const part = this.queue[0], take = Math.min(part.length, batch.length - offset);
                batch.set(part.subarray(0, take), offset); offset += take;
                if (take === part.length) this.queue.shift(); else this.queue[0] = part.subarray(take);
            }
            this.bufferedAmount -= batch.length;
            let binary = '';
            for (let i = 0; i < batch.length; i += 8192) binary += String.fromCharCode(...batch.subarray(i, i + 8192));
            const sequence = ++this.sequence;
            const reply = await this.post('ConsoleExchange', {sequence, data: btoa(binary)});
            if (this.readyState === 3) return;
            if (reply.sequence !== sequence || !['pending', 'starting', 'open', 'closed'].includes(reply.state)
                || typeof reply.data !== 'string' || reply.data.length > 2796204) throw new Error('Invalid console response');
            if (reply.state === 'closed') { this.fail(reply.code || 'console_php_closed', reply.diagnostics); return; }
            if (reply.state === 'open' && this.readyState === 0) { this.readyState = 1; this.onopen?.({}); }
            if (reply.data) {
                const decoded = atob(reply.data), bytes = new Uint8Array(decoded.length);
                for (let i = 0; i < decoded.length; i++) bytes[i] = decoded.charCodeAt(i);
                this.onmessage?.({data: bytes.buffer});
            }
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.poll(), this.bufferedAmount ? 20 : reply.data ? 100 : 400);
        } catch (error) { this.fail(error.consoleCode || 'console_php_closed', error.diagnostics); }
        finally { this.polling = false; }
    }

    fail(code, diagnostics = {}) {
        if (this.readyState === 3) return;
        this.code = code;
        this.diagnostics = diagnostics;
        this.close(false);
    }

    close(clean = true) {
        if (this.readyState === 3) return this.closing;
        this.readyState = 3; clearTimeout(this.timer);
        for (const controller of this.controllers) controller.abort();
        this.queue = []; this.bufferedAmount = 0;
        this.closing = this.post('ConsoleClose', {}, 5000, true).catch(() => {});
        this.onclose?.({wasClean: clean, code: clean ? 1000 : 1006, reason: ''});
        return this.closing;
    }
}
