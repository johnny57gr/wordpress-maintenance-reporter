/* One bounded response at a time. Never accumulate the full backup in browser memory. */
document.addEventListener('DOMContentLoaded', () => {
    'use strict';
    const root = document.getElementById('mr-compatible');
    if (!root) return;
    const el = id => document.getElementById('mr-compatible-' + id);
    el('progress').setAttribute('aria-label', 'Acknowledged file bytes');
    const method = document.getElementById('mr-backup-method');
    const key = 'mr-compatible:' + location.origin + location.pathname;
    let id = localStorage.getItem(key), directory = null, running = false, controller = null, cancelling = false;
    let currentJob = null, diagnostic = null;
    const status = text => { el('status').textContent = text; };
    const stop = message => Object.assign(Error(message), { local: true });
    function showDiagnostic(value) {
        diagnostic = value;
        el('diagnostic').textContent = value ? value.message + ' Code: ' + value.code + ' · Stage: ' + value.stage + ' · ' + (value.recoverable ? 'Recoverable: correct the issue, then continue.' : 'Terminal: this job cannot continue. Keep local parts; clear the job before a new backup.') : 'No failure recorded.';
        if (value && value.check) {
            el('diagnostic').textContent += ' Path: ' + value.path + ' | Check: ' + value.check
                + ' | Expected: ' + JSON.stringify(value.expected) + ' | Observed: ' + JSON.stringify(value.observed);
        }
        if (value) el('diagnostic').closest('details').open = true;
    }
    function controls() {
        const terminal = diagnostic && !diagnostic.recoverable;
        el('resume').disabled = running || cancelling || !id || !!terminal || (currentJob && !currentJob.can_continue);
        el('reduce').disabled = running || cancelling || !!terminal || !currentJob || !currentJob.can_reduce;
        el('start').disabled = running || cancelling || !!id;
    }
    function render(job) {
        currentJob = job;
        el('cache').textContent = 'Cache exclusions for this job: ' + ((job.cache_exclusions || []).map(rule => rule.path + ' (' + rule.kind + ')').join(', ') || 'none') + '.';
        showDiagnostic(job.diagnostic);
        el('resume').textContent = job.phase === 'complete' ? 'Finish backup' : 'Continue backup';
        const mb = bytes => (bytes / 1048576).toFixed(1) + ' MiB';
        status(job.error || ('Stage: ' + job.stage + ' · ' + job.verified_parts + ' verified parts · ' + mb(job.saved_file_bytes) + ' / ' + mb(job.file_bytes)));
        const perFile = job.capture_strategy === 'verified-per-file-v1';
        const interval = job.capture_interval || {};
        el('detail').textContent = job.files + ' files · source checked ' + mb(job.checked_file_bytes) + (perFile ? ' (per-file sealing; ' + job.verified_files + ' files sealed)' : ' (legacy final verification)') + ' · capture UTC ' + (interval.start || 'not started') + ' → ' + (interval.end || 'in progress') + ' · file part limit ' + mb(job.budget) + ' · metadata ' + mb(job.metadata_bytes) + ' / ' + mb(job.metadata_limit) + (directory ? ' · local readback enabled' : ' · automatic downloads: local save remains unverified');
        el('progress').value = job.file_bytes ? job.saved_file_bytes / job.file_bytes * 100 : 0;
        controls();
    }
    const hex = async buffer => Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', buffer)), v => v.toString(16).padStart(2, '0')).join('');
    method.addEventListener('change', () => {
        el('controls').hidden = method.value !== 'compatible';
        const cards = document.querySelector('.mr-backup-grid');
        if (cards) cards.style.display = method.value === 'compatible' ? 'none' : '';
        document.querySelectorAll('.mr-backup-card form').forEach(form => { form.hidden = method.value === 'compatible'; });
    });
    async function call(step, extra = {}, binary = false, maximum = 33816576) {
        const activeController = new AbortController(); controller = activeController;
        const timer = setTimeout(() => activeController.abort(), 90000);
        try {
            const response = await fetch(root.dataset.url, { method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: activeController.signal,
                body: new URLSearchParams({ action: 'mr_compatible', nonce: root.dataset.nonce, step, id: id || '', ...extra }) });
            if (binary && response.ok && (response.headers.get('Content-Type') || '').startsWith('application/zip')) {
                // Refuse oversized bodies even if a proxy removed Content-Length.
                const reader = response.body.getReader(), chunks = []; let size = 0;
                while (true) {
                    const { value, done } = await reader.read(); if (done) break;
                    size += value.byteLength;
                    if (size > maximum) { await reader.cancel(); throw stop('The response exceeded its safety limit. No acknowledgement was sent.'); }
                    chunks.push(value);
                }
                const buffer = new Uint8Array(size); let position = 0;
                for (const chunk of chunks) { buffer.set(chunk, position); position += chunk.byteLength; }
                const hash = await hex(buffer);
                if (hash !== response.headers.get('X-MR-SHA256')) throw stop('Part SHA-256 mismatch; no acknowledgement sent.');
                return { buffer, hash, seq: Number(response.headers.get('X-MR-Sequence')) };
            }
            const result = await response.json();
            if (!response.ok || !result.success) {
                const error = stop((result.data && result.data.message) || 'Request failed.');
                error.diagnostic = result.data && result.data.diagnostic;
                throw error;
            }
            return result.data;
        } finally { clearTimeout(timer); if (controller === activeController) controller = null; }
    }
    function handleStore(mode, value) {
        return new Promise((resolve, reject) => {
            const request = indexedDB.open('mr-compatible-folder', 1);
            request.onupgradeneeded = () => request.result.createObjectStore('folders');
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const db = request.result, tx = db.transaction('folders', mode === 'get' ? 'readonly' : 'readwrite');
                const store = tx.objectStore('folders');
                const action = mode === 'get' ? store.get(key) : mode === 'put' ? store.put(value, key) : store.delete(key);
                let result; action.onsuccess = () => { result = action.result; };
                tx.oncomplete = () => { db.close(); resolve(result); }; tx.onerror = () => { db.close(); reject(tx.error); };
            };
        });
    }
    async function choose(resume) {
        if (!window.showDirectoryPicker) { directory = null; return; }
        if (resume) {
            try { directory = await handleStore('get'); } catch (_) { /* Picker remains available. */ }
            if (directory && await directory.requestPermission({ mode: 'readwrite' }) === 'granted') return;
        }
        directory = await window.showDirectoryPicker({ mode: 'readwrite', id: 'maintenance-reporter-backup' });
        if (!resume) {
            for await (const entry of directory.values()) { throw stop('Choose an empty folder for a new backup. Existing backups will not be overwritten.'); }
        }
        try { await handleStore('put', directory); } catch (_) { /* Explicit picker works without persisted handles. */ }
    }
    async function save(name, buffer, hash) {
        if (directory) {
            const handle = await directory.getFileHandle(name, { create: true });
            const writer = await handle.createWritable();
            try { await writer.write(buffer); await writer.close(); } catch (error) { try { await writer.abort(); } catch (_) {} throw error; }
            const file = await handle.getFile();
            if (file.size !== buffer.byteLength || await hex(await file.arrayBuffer()) !== hash) throw stop('Saved part verification failed.');
        } else {
            const url = URL.createObjectURL(new Blob([buffer], { type: 'application/octet-stream' }));
            const link = document.createElement('a'); link.href = url; link.download = name; document.body.append(link); link.click(); link.remove();
            await new Promise(resolve => setTimeout(resolve, 1500)); URL.revokeObjectURL(url);
        }
    }
    async function verifyExisting() {
        const { parts } = await call('receipts');
        const chosen = Array.from(el('local').files);
        for (const part of parts) {
            if (!running) throw stop('Backup stopped.');
            status('Checking local part ' + part.seq + ' / ' + parts.length);
            const file = directory ? await (await directory.getFileHandle(part.file)).getFile() : chosen.find(f => f.name === part.file);
            if (!file || file.size !== part.bytes || await hex(await file.arrayBuffer()) !== part.sha256) {
                throw stop('Missing or damaged saved part ' + part.file + '. Keep the job; recover the original part or cancel and restart.');
            }
        }
    }
    async function run(resume, reduce = false) {
        if (running || cancelling) return; running = true;
        el('start').disabled = true; el('resume').disabled = true;
        status('Preparing local folder and job checkpoint…');
        el('cancel').disabled = !id;
        try {
            if (!crypto.subtle) throw stop('SHA-256 requires HTTPS or localhost.');
            if (resume) {
                const existing = await call(id ? 'status' : 'owned');
                id = existing.id; localStorage.setItem(key, id); render(existing);
                if (!existing.can_continue) throw Object.assign(stop(existing.error || 'This job cannot continue safely.'), { diagnostic: existing.diagnostic });
            }
            await choose(resume);
            if (!running) return;
            let job = null;
            if (!resume) {
                if (id) throw stop('Resume or cancel the existing job first.');
                job = await call('create', { type: el('type').value }); id = job.id; localStorage.setItem(key, id);
                el('cancel').disabled = false;
            }
            if (!id) { job = await call('owned'); id = job.id; localStorage.setItem(key, id); }
            if (resume) await verifyExisting();
            if (reduce) job = await call('reduce');
            if (!job) job = await call('status');
            while (running) {
                render(job);
                if (job.phase === 'inventory') job = await call('inventory');
                else if (job.phase === 'transfer') {
                    // A persisted part can be acknowledged after a lost response/ACK without re-exporting SQL.
                    if (job.pending) {
                        const name = 'part-' + String(job.pending.seq).padStart(6, '0') + '.zip';
                        let file = null;
                        try { file = directory ? await (await directory.getFileHandle(name)).getFile() : Array.from(el('local').files).find(f => f.name === name); } catch (_) { /* Retry download if the atomic local write did not finish. */ }
                        if (file && file.size === job.pending.bytes && await hex(await file.arrayBuffer()) === job.pending.sha256) {
                            job = await call('ack', { seq: job.pending.seq, sha256: job.pending.sha256 }); continue;
                        }
                    }
                    const part = await call('part', {}, true, !job.sql_done && job.type !== 'files' ? 67371008 : 33816576);
                    const name = 'part-' + String(part.seq).padStart(6, '0') + '.zip';
                    await save(name, part.buffer, part.hash);
                    job = await call('ack', { seq: part.seq, sha256: part.hash });
                } else if (job.phase === 'sealing' || job.phase === 'checking') job = await call('check');
                else if (job.phase === 'complete') {
                    if (directory) await verifyExisting();
                    const manifest = new TextEncoder().encode(JSON.stringify(await call('manifest'), null, 2));
                    const manifestHash = await hex(manifest);
                    await save('backup-manifest.json', manifest, manifestHash);
                    const checksum = new TextEncoder().encode(manifestHash + '  backup-manifest.json\n');
                    await save('backup-manifest.sha256', checksum, await hex(checksum));
                    status('Transfer complete. ' + job.verified_parts + ' verified parts. ' + (directory ? 'Local files saved and read back. ' : 'Fallback save is unverified; check all local downloads. ') + 'Run the offline restore helper to verify completeness and recoverability. Job retained until cancelled or expired.');
                    el('progress').value = 100; break;
                } else throw Object.assign(stop(job.error || 'Job failed; cancel and start again.'), { diagnostic: job.diagnostic });
            }
        } catch (error) {
            const d = error.diagnostic || { code: 'LOCAL_OR_NETWORK', stage: currentJob ? currentJob.stage : 'Recovery', recoverable: true,
                message: error.local ? error.message : 'The local folder or network request could not be completed. Check folder access and the connection, then continue.' };
            showDiagnostic(d);
            status('Stopped: ' + d.message + (d.recoverable ? ' The durable checkpoint will be checked before continuing.' : ' This job cannot continue safely.'));
        }
        finally { running = false; el('cancel').disabled = false; controls(); }
    }
    el('start').addEventListener('click', () => run(false));
    el('resume').addEventListener('click', () => run(true));
    el('reduce').addEventListener('click', () => run(true, true));
    el('cancel').addEventListener('click', async () => {
        if (cancelling) return; cancelling = true;
        running = false; if (controller) controller.abort();
        try {
            if (!id) {
                try { id = (await call('owned')).id; }
                catch (error) { if (!error.diagnostic || error.diagnostic.code !== 'JOB_UNAVAILABLE') throw error; }
            }
            if (id) await call('cancel'); id = null; localStorage.removeItem(key); await handleStore('delete');
            currentJob = null; showDiagnostic(null);
            status('Job cancelled. Server checkpoint removed. Local files remain in your folder; remove them separately.');
        } catch (error) { status('Cancellation not confirmed: ' + error.message + ' Retry when the current request releases its lock.'); }
        finally { cancelling = false; controls(); }
    });
    controls();
    // Read-only discovery also restores terminal/recoverable controls after a page reload.
    call('owned').then(job => {
        if (running || cancelling) return;
        id = job.id; localStorage.setItem(key, id); render(job); el('cancel').disabled = false;
    }).catch(error => {
        if (running || cancelling) return;
        if (error.diagnostic && error.diagnostic.code === 'JOB_UNAVAILABLE') {
            id = null; localStorage.removeItem(key); currentJob = null;
        } else if (error.diagnostic) { showDiagnostic(error.diagnostic); }
        controls();
    });
});
