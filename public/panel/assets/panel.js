/* Panel behaviour - vanilla JS only.
   Chart colors come from the validated dark palette (see assets/style.css):
   blue #3987e5 (downloads), green #008300 (known bots), yellow #c98500
   (suspicious), red #e66767 (404s) on the #1a1a19 card surface. */
(function () {
    'use strict';

    var page = document.body.dataset.page || '';

    // ---- clipboard copy buttons -------------------------------------------
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-copy]');
        if (!btn) return;
        navigator.clipboard.writeText(btn.dataset.copy).then(function () {
            var old = btn.textContent;
            btn.textContent = 'Copied';
            setTimeout(function () { btn.textContent = old; }, 1200);
        });
    });

    // ---- storage: selects that save on change (per-file link lifetime) -------
    document.addEventListener('change', function (e) {
        var el = e.target.closest('[data-autosubmit]');
        if (el && el.form) el.form.submit();
    });

    // ---- storage: rename modal + delete confirmation -------------------------
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-rename-name]');
        if (!btn) return;
        var name = btn.dataset.renameName;
        document.getElementById('rename-name').value = name;
        var input = document.getElementById('rename-new-name');
        input.value = name;
        var modalEl = document.getElementById('rename-modal');
        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.show();
        modalEl.addEventListener('shown.bs.modal', function () {
            input.focus();
            input.select();
        }, { once: true });
    });

    document.addEventListener('submit', function (e) {
        var form = e.target.closest('[data-confirm]');
        if (form && !window.confirm(form.dataset.confirm)) {
            e.preventDefault();
        }
    });

    // ---- sortable table columns ---------------------------------------------
    // <table data-sortable> + <th data-sort> (value taken from that column's
    // td[data-value], falling back to its text). Click toggles desc/asc,
    // starting with desc (high to low).
    document.querySelectorAll('table[data-sortable]').forEach(function (table) {
        var headers = table.querySelectorAll('th[data-sort]');
        headers.forEach(function (th) {
            th.addEventListener('click', function () {
                var dir = th.dataset.dir === 'desc' ? 'asc' : 'desc';
                headers.forEach(function (h) { delete h.dataset.dir; });
                th.dataset.dir = dir;

                var idx = Array.prototype.indexOf.call(th.parentNode.children, th);
                var tbody = table.tBodies[0];
                var rows = Array.prototype.slice.call(tbody.rows);
                rows.sort(function (a, b) {
                    var cellA = a.cells[idx], cellB = b.cells[idx];
                    var av = parseFloat((cellA.dataset.value ?? cellA.textContent).replace(/,/g, '')) || 0;
                    var bv = parseFloat((cellB.dataset.value ?? cellB.textContent).replace(/,/g, '')) || 0;
                    return dir === 'desc' ? bv - av : av - bv;
                });
                rows.forEach(function (r) { tbody.appendChild(r); });
            });
        });
    });

    // ---- live visitors: refresh every 5 seconds ---------------------------
    if (page === 'live') {
        var tbody = document.getElementById('live-rows');
        var visitorTbody = document.getElementById('live-visitor-rows');
        var updated = document.getElementById('live-updated');

        var cell = function (tr, text, cls) {
            var td = document.createElement('td');
            if (cls) td.className = cls;
            td.textContent = text;
            tr.appendChild(td);
            return td;
        };

        var render = function (data) {
            tbody.textContent = '';
            if (!data.rows.length) {
                var tr = document.createElement('tr');
                var td = cell(tr, 'No active downloads.', 'text-center text-secondary py-4');
                td.colSpan = 5;
                tbody.appendChild(tr);
            }
            var errorBox = document.getElementById('live-error');
            if (errorBox) {
                errorBox.textContent = data.error || '';
                errorBox.classList.toggle('d-none', !data.error);
            }

            data.rows.forEach(function (r) {
                var tr = document.createElement('tr');
                cell(tr, r.started + ' (' + r.ago + ')', 'text-nowrap');
                var fileTd = document.createElement('td');
                var fileSpan = document.createElement('span');
                fileSpan.className = 'd-inline-block text-truncate mw-path';
                fileSpan.textContent = r.file;
                fileTd.appendChild(fileSpan);
                tr.appendChild(fileTd);
                cell(tr, r.ip, 'text-nowrap');

                if (data.progress) {
                    // Progress measured on the download server (bytes the client confirmed).
                    var pTd = document.createElement('td');
                    var bar = document.createElement('div');
                    bar.className = 'progress';
                    bar.style.height = '6px';
                    var inner = document.createElement('div');
                    inner.className = 'progress-bar bg-primary';
                    inner.style.width = (r.percent || 0) + '%';
                    bar.appendChild(inner);
                    var info = document.createElement('div');
                    info.className = 'small text-secondary mt-1';
                    info.textContent = (r.percent !== null ? r.percent + '% - ' : '') + r.done + ' of ' + r.size
                        + (r.segments > 1 ? ' - ' + r.segments + ' connections' : '');
                    pTd.appendChild(bar);
                    pTd.appendChild(info);
                    tr.appendChild(pTd);
                    var sTd = cell(tr, r.speed + ' ', 'text-nowrap');
                    var mbit = document.createElement('span');
                    mbit.className = 'text-secondary small';
                    mbit.textContent = '(' + r.mbit + ')';
                    sTd.appendChild(mbit);
                } else {
                    cell(tr, r.size, 'text-nowrap');
                    var td = document.createElement('td');
                    var badge = document.createElement('span');
                    badge.className = 'badge text-bg-warning';
                    badge.textContent = 'In progress';
                    td.appendChild(badge);
                    tr.appendChild(td);
                }
                tbody.appendChild(tr);
            });

            if (visitorTbody) {
                visitorTbody.textContent = '';
                if (!data.visitors.length) {
                    var vtr = document.createElement('tr');
                    var vtd = cell(vtr, 'Nobody has the home page or a 404 page open.', 'text-center text-secondary py-4');
                    vtd.colSpan = 4;
                    visitorTbody.appendChild(vtr);
                }
                data.visitors.forEach(function (v) {
                    var vtr = document.createElement('tr');
                    cell(vtr, v.since + ' (' + v.ago + ')', 'text-nowrap');

                    var pathTd = document.createElement('td');
                    var pathSpan = document.createElement('span');
                    pathSpan.className = 'd-inline-block text-truncate mw-path';
                    pathSpan.textContent = v.path;
                    pathTd.appendChild(pathSpan);
                    vtr.appendChild(pathTd);

                    cell(vtr, v.ip, 'text-nowrap');

                    var uaTd = document.createElement('td');
                    var uaSpan = document.createElement('span');
                    uaSpan.className = 'd-inline-block text-truncate ua';
                    uaSpan.title = v.ua;
                    uaSpan.textContent = v.ua;
                    uaTd.appendChild(uaSpan);
                    vtr.appendChild(uaTd);

                    visitorTbody.appendChild(vtr);
                });
            }

            if (updated) updated.textContent = '- updated ' + data.updated;
        };

        var refresh = function () {
            fetch('api.php?action=live')
                .then(function (r) { return r.json(); })
                .then(render)
                .catch(function () { /* keep the last table on network errors */ });
        };
        // Every 2 s when the download server measures progress, else every 5 s.
        var liveTable = tbody.closest('table');
        setInterval(refresh, liveTable && liveTable.dataset.progress === '1' ? 2000 : 5000);
        refresh();
    }

    // ---- upload: multi-file AJAX upload with a progress bar per file --------
    if (page === 'upload') {
        var form = document.getElementById('upload-form');
        if (form) {
            var fileInput = document.getElementById('file');
            var overwrite = document.getElementById('overwrite');
            var submitBtn = document.getElementById('upload-submit');
            var list = document.getElementById('upload-progress-list');
            var csrf = form.querySelector('[name="csrf"]').value;
            // Files above this size are split into pieces client-side (see upload.php,
            // which sizes this to fit under both the Cloudflare 100 MB request cap and
            // this server's PHP limits) and reassembled server-side once all arrive.
            var chunkSize = parseInt(fileInput.dataset.chunkSize, 10) || (45 * 1024 * 1024);

            var makeUploadId = function () {
                return Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
            };

            var setRowState = function (row, cls, text) {
                row.querySelector('.upload-status').textContent = text;
                row.querySelector('.progress-bar').classList.remove(
                    'bg-primary', 'bg-success', 'bg-danger'
                );
                row.querySelector('.progress-bar').classList.add(cls);
            };

            var buildRow = function (file) {
                var row = document.createElement('div');
                row.className = 'upload-row mb-2';

                var head = document.createElement('div');
                head.className = 'd-flex justify-content-between small mb-1';

                var nameEl = document.createElement('span');
                nameEl.className = 'text-truncate mw-path';
                nameEl.textContent = file.name;

                var statusEl = document.createElement('span');
                statusEl.className = 'upload-status text-secondary text-nowrap ms-2';
                statusEl.textContent = 'Waiting…';

                head.appendChild(nameEl);
                head.appendChild(statusEl);

                var bar = document.createElement('div');
                bar.className = 'progress';
                bar.style.height = '6px';
                var barInner = document.createElement('div');
                barInner.className = 'progress-bar bg-primary';
                barInner.setAttribute('role', 'progressbar');
                barInner.style.width = '0%';
                bar.appendChild(barInner);

                row.appendChild(head);
                row.appendChild(bar);
                list.appendChild(row);
                return row;
            };

            var uploadWhole = function (file, allowOverwrite, row) {
                return new Promise(function (resolve) {
                    var xhr = new XMLHttpRequest();
                    xhr.open('POST', 'upload.php', true);
                    xhr.upload.addEventListener('progress', function (e) {
                        if (!e.lengthComputable) return;
                        var pct = Math.round((e.loaded / e.total) * 100);
                        row.querySelector('.progress-bar').style.width = pct + '%';
                        setRowState(row, 'bg-primary', pct + '%');
                    });
                    xhr.onload = function () {
                        var data = null;
                        try { data = JSON.parse(xhr.responseText); } catch (err) { /* ignore */ }
                        if (data && data.success) {
                            row.querySelector('.progress-bar').style.width = '100%';
                            setRowState(row, 'bg-success', 'Done (' + data.size + ')');
                        } else {
                            setRowState(row, 'bg-danger', (data && data.error) || 'Upload failed');
                        }
                        resolve();
                    };
                    xhr.onerror = function () {
                        setRowState(row, 'bg-danger', 'Network error');
                        resolve();
                    };

                    var fd = new FormData();
                    fd.append('csrf', csrf);
                    fd.append('ajax', '1');
                    fd.append('overwrite', allowOverwrite ? '1' : '0');
                    fd.append('file', file);
                    xhr.send(fd);
                });
            };

            // Sends one chunk per request so no single request body ever
            // approaches the Cloudflare 100 MB limit, however large the file is.
            var uploadChunked = function (file, allowOverwrite, row) {
                var id = makeUploadId();
                var totalChunks = Math.ceil(file.size / chunkSize);
                var uploadedBytes = 0;

                var sendChunk = function (index) {
                    return new Promise(function (resolve, reject) {
                        var start = index * chunkSize;
                        var end = Math.min(start + chunkSize, file.size);
                        var blob = file.slice(start, end);

                        var xhr = new XMLHttpRequest();
                        xhr.open('POST', 'upload.php', true);
                        xhr.upload.addEventListener('progress', function (e) {
                            if (!e.lengthComputable) return;
                            var pct = Math.round(((uploadedBytes + e.loaded) / file.size) * 100);
                            row.querySelector('.progress-bar').style.width = pct + '%';
                            setRowState(row, 'bg-primary', pct + '%');
                        });
                        xhr.onload = function () {
                            var data = null;
                            try { data = JSON.parse(xhr.responseText); } catch (err) { /* ignore */ }
                            if (!data || !data.success) {
                                reject((data && data.error) || 'Upload failed');
                                return;
                            }
                            uploadedBytes += (end - start);
                            resolve(data);
                        };
                        xhr.onerror = function () { reject('Network error'); };

                        var fd = new FormData();
                        fd.append('csrf', csrf);
                        fd.append('ajax', '1');
                        fd.append('chunked', '1');
                        fd.append('upload_id', id);
                        fd.append('chunk_index', String(index));
                        fd.append('total_chunks', String(totalChunks));
                        fd.append('filename', file.name);
                        fd.append('overwrite', allowOverwrite ? '1' : '0');
                        fd.append('chunk', blob, file.name);
                        xhr.send(fd);
                    });
                };

                var sendNext = function (index) {
                    return sendChunk(index).then(function (data) {
                        if (index === totalChunks - 1) {
                            row.querySelector('.progress-bar').style.width = '100%';
                            setRowState(row, 'bg-success', 'Done (' + data.size + ')');
                            return;
                        }
                        return sendNext(index + 1);
                    });
                };

                return sendNext(0).catch(function (err) {
                    setRowState(row, 'bg-danger', err || 'Upload failed');
                });
            };

            // ---- download-node mode: the browser sends the file straight to
            // the download server. api.php hands out a signed ticket for the
            // file, the chunks go to the node, then api.php registers it.
            var nodeMode = fileInput.dataset.node === '1';
            var ttlSelect = document.getElementById('link_ttl');

            var postApi = function (action, fields) {
                var fd = new FormData();
                fd.append('csrf', csrf);
                Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
                return fetch('api.php?action=' + action, { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .catch(function () { return { success: false, error: 'Panel request failed' }; });
            };

            var uploadToNode = function (file, allowOverwrite, row) {
                var ttl = ttlSelect ? ttlSelect.value : '';
                var bar = row.querySelector('.progress-bar');
                var ticket;

                var sendChunk = function (index, attempt) {
                    var size = ticket.chunk_size;
                    var start = index * size;
                    var end = Math.min(start + size, file.size);
                    var total = Math.max(1, Math.ceil(file.size / size));

                    return new Promise(function (resolve, reject) {
                        var xhr = new XMLHttpRequest();
                        xhr.open('POST', ticket.url, true);
                        xhr.upload.addEventListener('progress', function (e) {
                            if (!e.lengthComputable || !file.size) return;
                            var pct = Math.min(100, Math.round(((start + e.loaded * (end - start) / e.total) / file.size) * 100));
                            bar.style.width = pct + '%';
                            setRowState(row, 'bg-primary', pct + '%' + (attempt > 1 ? ' (retry ' + (attempt - 1) + ')' : ''));
                        });
                        xhr.onload = function () {
                            var data = null;
                            try { data = JSON.parse(xhr.responseText); } catch (err) { /* ignore */ }
                            if (data && data.success) {
                                resolve(data);
                            } else if (data) {
                                reject({ fatal: true, msg: data.error || 'Upload failed' });
                            } else {
                                reject({ fatal: false, msg: 'Upload failed (HTTP ' + xhr.status + ')' });
                            }
                        };
                        // The node drops refused requests without a reply, which
                        // also lands here; retrying a chunk is always safe.
                        xhr.onerror = function () { reject({ fatal: false, msg: 'Network error' }); };

                        var fd = new FormData();
                        fd.append('ticket', ticket.ticket);
                        fd.append('chunk_index', String(index));
                        fd.append('total_chunks', String(total));
                        fd.append('chunk', file.slice(start, end), 'chunk');
                        xhr.send(fd);
                    }).then(function () {
                        return index < total - 1 ? sendChunk(index + 1, 1) : null;
                    }, function (err) {
                        if (err.fatal || attempt >= 3) throw err.msg;
                        setRowState(row, 'bg-primary', 'Retrying…');
                        return new Promise(function (r) { setTimeout(r, 2000 * attempt); })
                            .then(function () { return sendChunk(index, attempt + 1); });
                    });
                };

                return postApi('upload_ticket', {
                    name: file.name,
                    size: String(file.size),
                    overwrite: allowOverwrite ? '1' : '0'
                }).then(function (t) {
                    if (!t.success) throw (t.error || 'Could not start the upload');
                    ticket = t;
                    return sendChunk(0, 1);
                }).then(function () {
                    setRowState(row, 'bg-primary', 'Finishing…');
                    return postApi('upload_done', { name: ticket.name, link_ttl: ttl });
                }).then(function (d) {
                    if (!d.success) throw (d.error || 'Upload failed');
                    bar.style.width = '100%';
                    setRowState(row, 'bg-success', 'Done (' + d.size + ')');
                }).catch(function (err) {
                    setRowState(row, 'bg-danger', typeof err === 'string' ? err : 'Upload failed');
                });
            };

            var uploadFile = function (file, allowOverwrite) {
                var row = buildRow(file);
                if (nodeMode) {
                    return uploadToNode(file, allowOverwrite, row);
                }
                return file.size > chunkSize
                    ? uploadChunked(file, allowOverwrite, row)
                    : uploadWhole(file, allowOverwrite, row);
            };

            var skipRow = function (file) {
                var row = buildRow(file);
                setRowState(row, 'bg-secondary', 'Skipped (already exists)');
                row.querySelector('.progress-bar').style.width = '100%';
            };

            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var files = Array.prototype.slice.call(fileInput.files);
                if (!files.length) return;

                list.textContent = '';
                list.classList.remove('d-none');
                fileInput.disabled = true;
                submitBtn.disabled = true;

                var checkExisting = overwrite.checked
                    ? Promise.resolve(files.map(function () { return false; }))
                    : Promise.all(files.map(function (file) {
                        return fetch('api.php?action=file_exists&name=' + encodeURIComponent(file.name))
                            .then(function (r) { return r.json(); })
                            .then(function (data) { return !!data.exists; })
                            .catch(function () { return false; });
                    }));

                checkExisting.then(function (existsFlags) {
                    var existingNames = files.filter(function (f, i) { return existsFlags[i]; })
                        .map(function (f) { return f.name; });

                    var overwriteExisting = overwrite.checked;
                    if (existingNames.length && !overwrite.checked) {
                        overwriteExisting = window.confirm(
                            'These files already exist:\n' + existingNames.join('\n') +
                            '\n\nOverwrite them? (Cancel skips them, other files still upload)'
                        );
                    }

                    var uploads = files.map(function (file, i) {
                        if (existsFlags[i] && !overwriteExisting) {
                            skipRow(file);
                            return Promise.resolve();
                        }
                        return uploadFile(file, existsFlags[i] ? overwriteExisting : overwrite.checked);
                    });

                    Promise.all(uploads).then(function () {
                        fileInput.disabled = false;
                        submitBtn.disabled = false;
                        fileInput.value = '';
                        setTimeout(function () { window.location.reload(); }, 900);
                    });
                });
            });
        }
    }

    // ---- statistics charts --------------------------------------------------
    if (page === 'statistics' && window.Chart) {
        var C = {
            blue: '#3987e5',
            green: '#008300',
            yellow: '#c98500',
            red: '#e66767',
            ink: '#c3c2b7',
            muted: '#898781',
            grid: '#2c2c2a'
        };

        Chart.defaults.color = C.muted;
        Chart.defaults.borderColor = C.grid;
        Chart.defaults.font.family = 'system-ui, -apple-system, "Segoe UI", sans-serif';
        Chart.defaults.animation = false;

        var baseOptions = function () {
            return {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { maxRotation: 0, autoSkip: true, maxTicksLimit: 10 }
                    },
                    y: {
                        beginAtZero: true,
                        grid: { color: C.grid },
                        border: { display: false },
                        ticks: { precision: 0 }
                    }
                }
            };
        };

        var barChart = function (id, labels, data, label, color) {
            new Chart(document.getElementById(id), {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [{
                        label: label,
                        data: data,
                        backgroundColor: color,
                        borderRadius: 4,
                        maxBarThickness: 18,
                        categoryPercentage: 0.8,
                        barPercentage: 0.9
                    }]
                },
                options: baseOptions()
            });
        };

        var hbarChart = function (id, labels, data, label, color) {
            var options = baseOptions();
            options.indexAxis = 'y';
            options.scales = {
                x: {
                    beginAtZero: true,
                    grid: { color: C.grid },
                    border: { display: false },
                    ticks: { precision: 0 }
                },
                y: { grid: { display: false } }
            };
            new Chart(document.getElementById(id), {
                type: 'bar',
                data: {
                    labels: labels,
                    datasets: [{
                        label: label,
                        data: data,
                        backgroundColor: color,
                        borderRadius: 4,
                        maxBarThickness: 16,
                        categoryPercentage: 0.8,
                        barPercentage: 0.9
                    }]
                },
                options: options
            });
        };

        // Direct series labels at the line ends (ink color, not series color),
        // with a small nudge when the two ends would collide.
        var endLabels = {
            id: 'endLabels',
            afterDatasetsDraw: function (chart) {
                var ctx = chart.ctx;
                var ends = [];
                chart.data.datasets.forEach(function (ds, i) {
                    var meta = chart.getDatasetMeta(i);
                    var last = meta.data[meta.data.length - 1];
                    if (last) ends.push({ x: last.x, y: last.y, label: ds.label });
                });
                if (ends.length === 2 && Math.abs(ends[0].y - ends[1].y) < 14) {
                    var top = ends[0].y <= ends[1].y ? 0 : 1;
                    ends[top].y -= 7;
                    ends[1 - top].y += 7;
                }
                ctx.save();
                ctx.font = '12px system-ui, sans-serif';
                ctx.fillStyle = C.ink;
                ctx.textAlign = 'left';
                ctx.textBaseline = 'middle';
                ends.forEach(function (p) { ctx.fillText(p.label, p.x + 8, p.y); });
                ctx.restore();
            }
        };

        var botChart = function (id, bots) {
            var options = baseOptions();
            options.plugins.legend = {
                display: true,
                labels: { usePointStyle: true, boxWidth: 8, color: C.ink }
            };
            options.interaction = { mode: 'index', intersect: false };
            options.layout = { padding: { right: 84 } };
            new Chart(document.getElementById(id), {
                type: 'line',
                data: {
                    labels: bots.labels,
                    datasets: [
                        {
                            label: 'Known bots',
                            data: bots.known,
                            borderColor: C.green,
                            backgroundColor: C.green,
                            pointStyle: 'circle',
                            borderWidth: 2,
                            pointRadius: 2.5,
                            pointHoverRadius: 5,
                            pointHitRadius: 12
                        },
                        {
                            label: 'Suspicious',
                            data: bots.suspicious,
                            borderColor: C.yellow,
                            backgroundColor: C.yellow,
                            pointStyle: 'rect',
                            borderWidth: 2,
                            pointRadius: 2.5,
                            pointHoverRadius: 5,
                            pointHitRadius: 12
                        }
                    ]
                },
                options: options,
                plugins: [endLabels]
            });
        };

        fetch('api.php?action=charts')
            .then(function (r) { return r.json(); })
            .then(function (d) {
                barChart('chart-daily', d.daily.labels, d.daily.counts, 'Downloads', C.blue);
                barChart('chart-monthly', d.monthly.labels, d.monthly.counts, 'Downloads', C.blue);
                hbarChart('chart-top-files', d.topFiles.labels, d.topFiles.counts, 'Downloads', C.blue);
                hbarChart('chart-top-ips', d.topIps.labels, d.topIps.counts, 'Downloads', C.blue);
                barChart('chart-404', d.notFound.labels, d.notFound.counts, '404 requests', C.red);
                botChart('chart-bots', d.bots);
            });
    }
})();
