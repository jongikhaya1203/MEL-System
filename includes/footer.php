<?php if ($user): ?>
        </main>
<?php else: ?>
</main>
<?php endif; ?>
<footer class="sitefooter">
    <div class="container">&copy; <?= date('Y') ?> <?= e(get_site_settings($pdo)['footer_text'] ?? ($siteSettings['site_name'] ?? APP_NAME)) ?></div>
</footer>
<?php if ($user): ?>
    </div>
</div>
<?php endif; ?>
<script>
/* Forms marked data-busy="message" (long imports): after a valid submit, the
   submit buttons are disabled, a "processing" panel is shown and any further
   submit is ignored, so a slow upload can't be started twice.
   Forms that also have data-progress="<status url>" show a progress bar: the
   file is sent in the background so the upload percentage can be shown, then
   the server's progress (rows read of the total, then each later stage) is
   polled from that url until the result page arrives. */
(function () {
    function fmtMB(b) { return (b / 1048576).toFixed(1) + ' MB'; }
    function fmtN(n) { return Number(n).toLocaleString(); }
    function fmtTime(s) { s = Math.max(0, Math.round(s)); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); }

    function buildPanel(form, withBar) {
        var f = form.querySelector('input[type=file]');
        var file = f && f.files && f.files[0] ? f.files[0] : null;
        var panel = document.createElement('div');
        panel.className = 'busy-overlay';
        panel.innerHTML = '<div class="busy-box" role="status" aria-live="polite">'
            + (withBar ? '' : '<span class="busy-spin" aria-hidden="true"></span>')
            + '<strong class="busy-title"></strong>'
            + (withBar ? '<div class="busy-step"></div><div class="busy-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100"><span></span></div>'
                + '<div class="busy-figures"><span class="busy-pct"></span><span class="busy-detail"></span></div>' : '')
            + '<p class="busy-msg"></p><p class="hint">Keep this page open and don\'t click Import again. The results open by themselves when it\'s done.</p>'
            + '<p class="hint busy-time">Elapsed 0:00</p></div>';
        panel.querySelector('.busy-title').textContent = (withBar ? 'Importing ' : 'Processing ') + (file ? file.name + ' (' + fmtMB(file.size) + ')' : 'your file') + '…';
        panel.querySelector('.busy-msg').textContent = form.getAttribute('data-busy');
        document.body.appendChild(panel);
        var start = Date.now(), t = panel.querySelector('.busy-time');
        panel.timer = setInterval(function () {
            t.textContent = 'Elapsed ' + fmtTime((Date.now() - start) / 1000) + (panel.eta ? ' · ' + panel.eta : '');
        }, 1000);
        return panel;
    }

    /* pct: 0-100, or null for "working, amount unknown" (an animated bar). */
    function setBar(panel, step, pct, detail) {
        var bar = panel.querySelector('.busy-bar'), fill = bar.querySelector('span');
        panel.querySelector('.busy-step').textContent = step;
        bar.classList.toggle('is-indeterminate', pct === null);
        if (pct === null) {
            bar.removeAttribute('aria-valuenow');
            panel.querySelector('.busy-pct').textContent = '';
        } else {
            pct = Math.max(0, Math.min(100, pct));
            fill.style.width = pct + '%';
            bar.setAttribute('aria-valuenow', Math.round(pct));
            panel.querySelector('.busy-pct').textContent = Math.floor(pct) + '%';
        }
        panel.querySelector('.busy-detail').textContent = detail || '';
    }

    function sendWithProgress(form, submitter, panel) {
        var token = Array.from(crypto.getRandomValues(new Uint8Array(16)), function (b) { return b.toString(16).padStart(2, '0'); }).join('');
        var data = new FormData(form);
        if (submitter && submitter.name) { data.append(submitter.name, submitter.value); }
        data.append('progress_token', token);
        var url = form.action || location.href, poll = null, rowsSeen = null;

        function pollOnce() {
            fetch(form.getAttribute('data-progress') + '?token=' + token, { credentials: 'same-origin', cache: 'no-store' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (p) {
                    if (!p || !p.stage) { return; }
                    if (p.total && p.done !== null && /^Reading/.test(p.stage)) {
                        // Rows read of the estimated total; time left from the rate so far.
                        var now = Date.now();
                        rowsSeen = rowsSeen || { at: now, done: p.done };
                        var rate = (p.done - rowsSeen.done) / Math.max(1, (now - rowsSeen.at) / 1000);
                        panel.eta = rate > 0 && p.done < p.total ? 'about ' + fmtTime((p.total - p.done) / rate) + ' left for this step' : '';
                        setBar(panel, 'Step 2 of 3 · ' + p.stage, p.done / p.total * 100, fmtN(p.done) + ' of about ' + fmtN(p.total) + ' rows');
                    } else if (/^Reading/.test(p.stage)) {
                        setBar(panel, 'Step 2 of 3 · ' + p.stage, null, p.done ? fmtN(p.done) + ' rows so far' : '');
                    } else {
                        panel.eta = '';
                        setBar(panel, 'Step 3 of 3 · ' + p.stage, /^Done/.test(p.stage) ? 100 : null, p.done ? fmtN(p.done) + ' rows' : '');
                    }
                })
                .catch(function () {});
        }

        var xhr = new XMLHttpRequest();
        xhr.open('POST', url);
        xhr.upload.onprogress = function (e) {
            if (e.lengthComputable) { setBar(panel, 'Step 1 of 3 · Uploading the file', e.loaded / e.total * 100, fmtMB(e.loaded) + ' of ' + fmtMB(e.total)); }
        };
        xhr.upload.onload = function () {
            setBar(panel, 'Step 2 of 3 · Reading and checking rows', null, 'Starting…');
            poll = setInterval(pollOnce, 1000);
        };
        xhr.onload = function () {
            clearInterval(poll);
            clearInterval(panel.timer);
            setBar(panel, 'Done — opening the results', 100, '');
            // Show the page the server answered with (the results, or the form with a message), at its own address.
            if (xhr.responseURL && xhr.responseURL !== location.href) { history.replaceState(null, '', xhr.responseURL); }
            document.open();
            document.write(xhr.responseText);
            document.close();
        };
        xhr.onerror = function () {
            clearInterval(poll);
            setBar(panel, 'The connection to the server was lost', null, '');
            panel.querySelector('.busy-msg').textContent = 'The import may still be running on the server. Wait a few minutes, then reload this page and check the list of imported files before importing again.';
        };
        xhr.send(data);
    }

    document.querySelectorAll('form[data-busy]').forEach(function (form) {
        var sent = false;
        form.addEventListener('submit', function (ev) {
            if (ev.defaultPrevented) { return; }
            if (sent) { ev.preventDefault(); return; }
            var max = parseInt(form.getAttribute('data-max-bytes') || '0', 10), f = form.querySelector('input[type=file]');
            if (max && f && f.files && f.files[0] && f.files[0].size > max) {
                ev.preventDefault();
                alert('This file is ' + fmtMB(f.files[0].size) + '; the limit is ' + Math.floor(max / 1048576)
                    + ' MB. Split it into smaller files, or save it as CSV (usually much smaller), and try again.');
                return;
            }
            sent = true;
            var withBar = form.hasAttribute('data-progress') && window.FormData && window.crypto && crypto.getRandomValues;
            if (withBar) { ev.preventDefault(); }
            form.querySelectorAll('button[type=submit], input[type=submit]').forEach(function (b) {
                b.disabled = true;
                if (b.tagName === 'BUTTON') { b.textContent = 'Processing…'; }
            });
            var panel = buildPanel(form, withBar);
            if (withBar) {
                setBar(panel, 'Step 1 of 3 · Uploading the file', 0, '');
                sendWithProgress(form, ev.submitter, panel);
            }
        });
    });
})();
</script>
</body>
</html>
