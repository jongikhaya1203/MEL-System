/**
 * Serial-number scanning with the device camera, shared by BDM asset capture and audit.
 * Uses the browser's native BarcodeDetector where available (Android Chrome / Edge) and
 * falls back to ZXing (assets/vendor/zxing.min.js) elsewhere (iPhone Safari, Firefox).
 * The camera needs HTTPS (or localhost).
 *
 *   SerialScan.attach({ button, cancel, video, hint, onFound: function (text) { ... } });
 */
window.SerialScan = (function () {
    var FORMATS = ['code_128', 'code_39', 'code_93', 'ean_13', 'ean_8', 'upc_a', 'itf', 'qr_code', 'data_matrix'];

    function attach(o) {
        var stream = null, timer = null, zx = null;

        function stop() {
            if (timer) { clearInterval(timer); timer = null; }
            if (zx) { try { zx.reset(); } catch (e) {} zx = null; }
            if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; }
            o.video.style.display = 'none';
            o.cancel.style.display = 'none';
        }
        function found(text) {
            stop();
            if (navigator.vibrate) { navigator.vibrate(80); }
            o.onFound(String(text).trim());
        }
        function fail(msg) {
            stop();
            o.hint.textContent = msg + ' — type the serial number instead.';
        }

        o.button.addEventListener('click', function () {
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                o.hint.textContent = 'The camera is not available here (on a phone, open the page over HTTPS) — type the serial number instead.';
                return;
            }
            o.video.style.display = 'block';
            o.cancel.style.display = 'inline-block';
            o.hint.textContent = 'Point the camera at the barcode or QR code…';
            if ('BarcodeDetector' in window) {
                navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).then(function (s) {
                    stream = s;
                    o.video.srcObject = s;
                    o.video.play();
                    var det = new BarcodeDetector({ formats: FORMATS });
                    timer = setInterval(function () {
                        det.detect(o.video).then(function (codes) {
                            if (codes.length && codes[0].rawValue) { found(codes[0].rawValue); }
                        }).catch(function () {});
                    }, 300);
                }).catch(function (err) { fail('Could not open the camera: ' + err.message); });
            } else if (window.ZXing && ZXing.BrowserMultiFormatReader) {
                zx = new ZXing.BrowserMultiFormatReader();
                zx.decodeFromConstraints({ video: { facingMode: 'environment' } }, o.video, function (result) {
                    if (result) { found(result.getText()); }
                }).catch(function (err) { fail('Could not open the camera: ' + (err.message || err)); });
            } else {
                fail('Scanning is not supported in this browser');
            }
        });
        o.cancel.addEventListener('click', stop);
        return { stop: stop };
    }

    return { attach: attach };
})();
