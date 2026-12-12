(function () {
    'use strict';

    var app = document.getElementById('qr-scanner-app');
    if (!app) {
        return;
    }

    var apiUrl = app.getAttribute('data-api-url') || '../api/qr-lookup.php';
    var csrfToken = app.getAttribute('data-csrf-token') || '';
    var video = document.getElementById('qr-video');
    var placeholder = document.getElementById('qr-placeholder');
    var frame = document.getElementById('qr-scan-frame');
    var canvas = document.getElementById('qr-canvas');
    var ctx = canvas ? canvas.getContext('2d', { willReadFrequently: true }) : null;
    var startBtn = document.getElementById('qr-start-btn');
    var stopBtn = document.getElementById('qr-stop-btn');
    var cameraSelect = document.getElementById('qr-camera-select');
    var fileInput = document.getElementById('qr-file-input');
    var statusEl = document.getElementById('qr-scanner-status');
    var manualForm = document.getElementById('qr-manual-form');
    var manualInput = document.getElementById('qr-query');
    var dynamicResult = document.getElementById('qr-dynamic-result');
    var serverResult = document.getElementById('qr-server-result');

    var activeStream = null;
    var scanTimer = null;
    var detector = null;
    var lastDecodedValue = '';
    var lastDecodedAt = 0;
    var lookupInFlight = false;

    if ('BarcodeDetector' in window) {
        try {
            detector = new window.BarcodeDetector({ formats: ['qr_code'] });
        } catch (e) {
            detector = null;
        }
    }

    function setStatus(kind, text) {
        if (!statusEl) {
            return;
        }
        statusEl.className = 'admin-alert admin-alert--' + (kind === 'error' ? 'error' : (kind === 'success' ? 'success' : 'info'));
        statusEl.textContent = text;
    }

    function createRow(label, value) {
        var wrap = document.createElement('div');
        var lbl = document.createElement('span');
        lbl.className = 'detail-label';
        lbl.textContent = label;
        var val = document.createElement('div');
        val.className = 'detail-value';
        val.textContent = value || '—';
        wrap.appendChild(lbl);
        wrap.appendChild(val);
        return wrap;
    }

    function renderResultPayload(payload) {
        if (!dynamicResult) {
            return;
        }
        if (serverResult) {
            serverResult.hidden = true;
        }
        dynamicResult.hidden = false;
        dynamicResult.innerHTML = '';

        if (!payload.ok) {
            var errBox = document.createElement('div');
            errBox.className = 'admin-alert admin-alert--error';
            errBox.textContent = payload.error || 'Unable to verify QR code.';
            dynamicResult.appendChild(errBox);
            return;
        }

        if (!payload.found) {
            var missBox = document.createElement('div');
            missBox.className = 'admin-alert admin-alert--error';
            missBox.textContent = payload.message || 'No matching record exists within your authorised scope.';
            dynamicResult.appendChild(missBox);
            return;
        }

        var box = document.createElement('div');
        box.className = 'panel-inset';

        var head = document.createElement('div');
        head.style.display = 'flex';
        head.style.justifyContent = 'space-between';
        head.style.gap = '0.5rem';
        head.style.flexWrap = 'wrap';
        head.style.marginBottom = '0.65rem';

        var title = document.createElement('strong');
        var badge = document.createElement('span');
        var grid = document.createElement('div');
        grid.className = 'detail-grid';

        var actions = document.createElement('div');
        actions.style.marginTop = '0.85rem';
        actions.style.display = 'flex';
        actions.style.gap = '0.5rem';
        actions.style.flexWrap = 'wrap';

        var d = payload.data;
        if (payload.record_type === 'DOCUMENT') {
            title.textContent = 'Document Identified: ' + d.document_reference;
            badge.className = 'badge badge--gold';
            badge.textContent = 'DOCUMENT QR';

            grid.appendChild(createRow('Case Number', d.case_number));
            grid.appendChild(createRow('Document Type', d.document_type));
            grid.appendChild(createRow('Document Title', d.document_name));
            grid.appendChild(createRow('Physical Copy & Pages', d.physical_copy_type + ' · ' + d.page_count + 'p'));
            grid.appendChild(createRow('Parent Bundle', d.bundle_reference));
            grid.appendChild(createRow('Last Verified Location', d.last_location));
            grid.appendChild(createRow('Physical Presence', d.physical_presence_status));
            grid.appendChild(createRow('Last Verified', d.last_verified_at));
            if (d.active_movement_ref) {
                grid.appendChild(createRow('Active Movement', d.active_movement_ref));
            }

            var docBtn = document.createElement('a');
            docBtn.className = 'btn btn--primary btn--xs';
            docBtn.href = d.detail_url;
            docBtn.textContent = 'Open Document Detail & History';

            var idxBtn = document.createElement('a');
            idxBtn.className = 'btn btn--outline btn--xs';
            idxBtn.href = d.index_url;
            idxBtn.textContent = 'View Document Index';

            actions.appendChild(docBtn);
            actions.appendChild(idxBtn);
            if (d.movement_url) {
                var mDocBtn = document.createElement('a');
                mDocBtn.className = 'btn btn--outline btn--xs';
                mDocBtn.href = d.movement_url;
                mDocBtn.textContent = 'Inspect Movement';
                actions.appendChild(mDocBtn);
            } else if (d.create_movement_url) {
                var cDocMovBtn = document.createElement('a');
                cDocMovBtn.className = 'btn btn--outline btn--xs';
                cDocMovBtn.href = d.create_movement_url;
                cDocMovBtn.textContent = 'Initiate Document Movement';
                actions.appendChild(cDocMovBtn);
            }
        } else {
            title.textContent = 'Bundle Identified: ' + d.bundle_reference;
            badge.className = 'badge badge--navy';
            badge.textContent = 'CASE BUNDLE QR';

            grid.appendChild(createRow('Case Number', (d.permanent_case_number || d.temporary_case_number) + ' (Temp: ' + d.temporary_case_number + ')'));
            grid.appendChild(createRow('Concerned Court', d.responsible_court));
            grid.appendChild(createRow('Registered Documents', d.registered_document_count + ' indexed / ' + d.declared_document_count + ' declared'));
            grid.appendChild(createRow('Stage & Custody', d.registration_stage + ' · ' + d.custody_status));
            grid.appendChild(createRow('Last Verified Location', d.last_location));
            if (d.intended_destination) {
                grid.appendChild(createRow('In Transit Destination', (d.active_movement_ref ? d.active_movement_ref + ' · ' : '') + d.intended_destination));
            }

            var bIdxBtn = document.createElement('a');
            bIdxBtn.className = 'btn btn--primary btn--xs';
            bIdxBtn.href = d.index_url;
            bIdxBtn.textContent = 'View Document Index';

            var bDetBtn = document.createElement('a');
            bDetBtn.className = 'btn btn--outline btn--xs';
            bDetBtn.href = d.detail_url;
            bDetBtn.textContent = 'Open Case Dossier';

            actions.appendChild(bIdxBtn);
            actions.appendChild(bDetBtn);
            if (d.movement_url) {
                var mBndBtn = document.createElement('a');
                mBndBtn.className = 'btn btn--outline btn--xs';
                mBndBtn.href = d.movement_url;
                mBndBtn.textContent = 'Inspect Active Movement';
                actions.appendChild(mBndBtn);
            } else if (d.create_movement_url) {
                var cBndMovBtn = document.createElement('a');
                cBndMovBtn.className = 'btn btn--outline btn--xs';
                cBndMovBtn.href = d.create_movement_url;
                cBndMovBtn.textContent = 'Initiate Bundle Movement';
                actions.appendChild(cBndMovBtn);
            }
        }

        head.appendChild(title);
        head.appendChild(badge);
        box.appendChild(head);
        box.appendChild(grid);
        box.appendChild(actions);
        dynamicResult.appendChild(box);
    }

    function submitQrLookup(value) {
        var trimmed = (value || '').trim();
        if (!trimmed || lookupInFlight) {
            return;
        }
        var now = Date.now();
        if (trimmed === lastDecodedValue && (now - lastDecodedAt) < 3500) {
            return;
        }
        lastDecodedValue = trimmed;
        lastDecodedAt = now;
        lookupInFlight = true;
        if (manualInput) {
            manualInput.value = trimmed;
        }
        setStatus('info', 'Looking up scanned identifier...');

        fetch(apiUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify({ q: trimmed })
        })
            .then(function (resp) { return resp.json(); })
            .then(function (data) {
                renderResultPayload(data);
                if (data && data.ok && data.found) {
                    setStatus('success', 'Verified ' + data.record_type.toLowerCase() + ' QR (read-only lookup completed).');
                    stopCamera();
                } else {
                    setStatus('error', (data && (data.error || data.message)) || 'No matching record within your scope.');
                }
            })
            .catch(function () {
                setStatus('error', 'Network error while verifying QR code.');
            })
            .finally(function () {
                lookupInFlight = false;
            });
    }

    function decodeImageElementOrCanvas(source, width, height) {
        if (detector) {
            return detector.detect(source).then(function (codes) {
                if (codes && codes.length > 0 && codes[0].rawValue) {
                    return codes[0].rawValue;
                }
                return null;
            }).catch(function () {
                return null;
            });
        }

        if (typeof window.jsQR === 'function' && ctx && canvas) {
            canvas.width = width;
            canvas.height = height;
            ctx.drawImage(source, 0, 0, width, height);
            var imageData = ctx.getImageData(0, 0, width, height);
            var code = window.jsQR(imageData.data, imageData.width, imageData.height, { inversionAttempts: 'dontInvert' });
            return Promise.resolve(code && code.data ? code.data : null);
        }

        return Promise.resolve(null);
    }

    function tickCamera() {
        if (!activeStream || !video || video.readyState < 2) {
            if (activeStream) {
                scanTimer = window.setTimeout(tickCamera, 260);
            }
            return;
        }

        var w = video.videoWidth || 640;
        var h = video.videoHeight || 480;
        decodeImageElementOrCanvas(video, w, h).then(function (decoded) {
            if (decoded) {
                submitQrLookup(decoded);
            }
            if (activeStream) {
                scanTimer = window.setTimeout(tickCamera, 280);
            }
        });
    }

    function stopCamera() {
        if (scanTimer) {
            window.clearTimeout(scanTimer);
            scanTimer = null;
        }
        if (activeStream) {
            activeStream.getTracks().forEach(function (track) {
                track.stop();
            });
            activeStream = null;
        }
        if (video) {
            video.srcObject = null;
            video.hidden = true;
        }
        if (frame) {
            frame.hidden = true;
        }
        if (placeholder) {
            placeholder.hidden = false;
        }
        if (startBtn) {
            startBtn.disabled = false;
        }
        if (stopBtn) {
            stopBtn.disabled = true;
        }
    }

    function populateCameras(selectedId) {
        if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices || !cameraSelect) {
            return;
        }
        navigator.mediaDevices.enumerateDevices().then(function (devices) {
            var cams = devices.filter(function (d) { return d.kind === 'videoinput'; });
            if (cams.length <= 1) {
                cameraSelect.hidden = true;
                return;
            }
            cameraSelect.innerHTML = '';
            cams.forEach(function (cam, i) {
                var opt = document.createElement('option');
                opt.value = cam.deviceId;
                opt.textContent = cam.label || ('Camera ' + (i + 1));
                if (selectedId && cam.deviceId === selectedId) {
                    opt.selected = true;
                }
                cameraSelect.appendChild(opt);
            });
            cameraSelect.hidden = false;
        }).catch(function () {});
    }

    function startCamera(deviceId) {
        stopCamera();
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            setStatus('error', 'Camera API is unavailable. Ensure you are using HTTPS or localhost, or select a local QR image file / enter the reference manually.');
            return;
        }

        var constraints = deviceId
            ? { video: { deviceId: { exact: deviceId } }, audio: false }
            : { video: { facingMode: { ideal: 'environment' } }, audio: false };

        setStatus('info', 'Requesting browser camera permission...');
        navigator.mediaDevices.getUserMedia(constraints)
            .then(function (stream) {
                activeStream = stream;
                video.srcObject = stream;
                video.hidden = false;
                if (placeholder) {
                    placeholder.hidden = true;
                }
                if (frame) {
                    frame.hidden = false;
                }
                if (startBtn) {
                    startBtn.disabled = true;
                }
                if (stopBtn) {
                    stopBtn.disabled = false;
                }
                video.play();
                populateCameras(deviceId);
                setStatus('info', 'Camera active. Hold a Bundle or Document QR inside the frame.');
                scanTimer = window.setTimeout(tickCamera, 320);
            })
            .catch(function (err) {
                stopCamera();
                var reason = err && err.name === 'NotAllowedError'
                    ? 'Camera permission was denied. Allow camera access or use local QR image / manual lookup.'
                    : 'Unable to access device camera. Check hardware or use local QR image / manual lookup.';
                setStatus('error', reason);
            });
    }

    if (startBtn) {
        startBtn.addEventListener('click', function () {
            var chosen = cameraSelect && !cameraSelect.hidden ? cameraSelect.value : '';
            startCamera(chosen || null);
        });
    }

    if (stopBtn) {
        stopBtn.addEventListener('click', function () {
            stopCamera();
            setStatus('info', 'Camera stopped.');
        });
    }

    if (cameraSelect) {
        cameraSelect.addEventListener('change', function () {
            if (activeStream && cameraSelect.value) {
                startCamera(cameraSelect.value);
            }
        });
    }

    if (fileInput) {
        fileInput.addEventListener('change', function () {
            var file = fileInput.files && fileInput.files[0];
            if (!file) {
                return;
            }
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () {
                decodeImageElementOrCanvas(img, img.naturalWidth || img.width, img.naturalHeight || img.height)
                    .then(function (decoded) {
                        URL.revokeObjectURL(url);
                        if (decoded) {
                            lastDecodedValue = '';
                            submitQrLookup(decoded);
                        } else {
                            setStatus('error', 'No readable QR code detected in the selected image.');
                        }
                    });
            };
            img.onerror = function () {
                URL.revokeObjectURL(url);
                setStatus('error', 'Unable to load selected image file.');
            };
            img.src = url;
        });
    }

    if (manualForm) {
        manualForm.addEventListener('submit', function (event) {
            if (window.fetch && manualInput && manualInput.value.trim() !== '') {
                event.preventDefault();
                lastDecodedValue = '';
                submitQrLookup(manualInput.value);
            }
        });
    }

    window.addEventListener('pagehide', stopCamera);
    window.addEventListener('beforeunload', stopCamera);
})();
