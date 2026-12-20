/*
 * Payment screenshot / expense bill upload (docs/ONLINE_PAYMENT_PROOF_SPEC.md).
 *
 * Any element  .proof-box[data-type][data-id][data-csrf]  gets live Camera /
 * Gallery buttons. The picture is shrunk in the browser to about 100 KB (JPEG)
 * and sent to proof_upload.php; the server re-checks it (real image, <= 300 KB).
 *
 * data-mode="form" (the Post expense form): nothing is uploaded here. The shrunk
 * picture goes into the form's hidden input name="proof_data" and is saved with
 * the expense in the same transaction.
 *
 * Plain ES5-ish on purpose: no build step, runs on the desk PCs' older browsers.
 */
(function () {
    'use strict';

    var TARGET = 110 * 1024;     // aim for ~100 KB
    var HARD   = 290 * 1024;     // server refuses above 300 KB
    var MAX_SIDE = 1400;

    function loadImage(file) {
        return new Promise(function (resolve, reject) {
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () { URL.revokeObjectURL(url); resolve(img); };
            img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('not an image')); };
            img.src = url;
        });
    }

    function toBlob(canvas, q) {
        return new Promise(function (resolve) { canvas.toBlob(resolve, 'image/jpeg', q); });
    }

    // Shrink: scale the long side to MAX_SIDE, then step quality and size down
    // until the JPEG is near TARGET. Screenshots stay readable at q 0.6.
    function shrink(file) {
        return loadImage(file).then(function (img) {
            var scale = Math.min(1, MAX_SIDE / Math.max(img.naturalWidth, img.naturalHeight));
            var qualities = [0.72, 0.62, 0.52, 0.42];

            function attempt(sc, qi) {
                var c = document.createElement('canvas');
                c.width = Math.max(1, Math.round(img.naturalWidth * sc));
                c.height = Math.max(1, Math.round(img.naturalHeight * sc));
                var ctx = c.getContext('2d');
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, c.width, c.height);
                ctx.drawImage(img, 0, 0, c.width, c.height);
                return toBlob(c, qualities[qi]).then(function (blob) {
                    if (!blob) { throw new Error('could not encode'); }
                    if (blob.size <= TARGET) { return blob; }
                    if (qi + 1 < qualities.length) { return attempt(sc, qi + 1); }
                    if (sc > 0.35) { return attempt(sc * 0.8, 1); }
                    if (blob.size <= HARD) { return blob; }
                    throw new Error('too large');
                });
            }
            return attempt(scale, 0);
        });
    }

    function blobToDataUrl(blob) {
        return new Promise(function (resolve) {
            var r = new FileReader();
            r.onload = function () { resolve(r.result); };
            r.readAsDataURL(blob);
        });
    }

    function setMsg(box, text, kind) {
        var m = box.querySelector('[data-proof-msg]');
        if (!m) { return; }
        m.textContent = text;
        m.className = 'proof-msg' + (kind ? ' ' + kind : '');
    }

    function busy(box, on) {
        var btns = box.querySelectorAll('button');
        for (var i = 0; i < btns.length; i++) { btns[i].disabled = on; }
    }

    function handleFile(box, file) {
        if (!file) { return; }
        busy(box, true);
        setMsg(box, 'Shrinking the picture…', '');
        shrink(file).then(function (blob) {
            if (box.getAttribute('data-mode') === 'form') {
                return blobToDataUrl(blob).then(function (dataUrl) {
                    var input = box.querySelector('input[name="proof_data"]');
                    input.value = dataUrl;
                    var prev = box.querySelector('[data-proof-preview]');
                    if (prev) { prev.src = dataUrl; prev.hidden = false; }
                    var nb = box.querySelector('input[name="no_bill"]');
                    if (nb) { nb.checked = false; }
                    setMsg(box, 'Bill attached (' + Math.round(blob.size / 1024) + ' KB). It is saved when you post the expense.', 'ok');
                    busy(box, false);
                });
            }
            var fd = new FormData();
            fd.append('type', box.getAttribute('data-type'));
            fd.append('id', box.getAttribute('data-id'));
            fd.append('csrf', box.getAttribute('data-csrf'));
            fd.append('picture', blob, 'proof.jpg');
            setMsg(box, 'Uploading…', '');
            return fetch('proof_upload.php', { method: 'POST', body: fd, credentials: 'same-origin',
                                               headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (!res.ok) { setMsg(box, res.message || 'Upload failed.', 'bad'); busy(box, false); return; }
                    var done = box.querySelector('[data-proof-done]');
                    var ask = box.querySelector('[data-proof-ask]');
                    if (done && ask) {
                        ask.hidden = true;
                        done.hidden = false;
                        var img = done.querySelector('img');
                        if (img && res.image) { img.src = res.image; }
                        var t = done.querySelector('[data-proof-time]');
                        if (t) { t.textContent = res.time || ''; }
                    }
                    box.classList.add('is-done');
                    setMsg(box, res.same ? ('This picture was already used on ' + res.same + '. Saved anyway; the admin will see it.') : '',
                           res.same ? 'warn' : '');
                    if (box.getAttribute('data-reload') === '1') { window.location.reload(); }
                });
        }).catch(function () {
            setMsg(box, 'That file could not be read as a picture. Try a screenshot (JPEG or PNG).', 'bad');
            busy(box, false);
        });
    }

    function wire(box) {
        if (box.getAttribute('data-wired')) { return; }
        box.setAttribute('data-wired', '1');
        var cam = box.querySelector('input[data-proof-file="camera"]');
        var gal = box.querySelector('input[data-proof-file="gallery"]');
        box.addEventListener('click', function (e) {
            var b = e.target.closest('[data-proof-pick]');
            if (!b) { return; }
            e.preventDefault();
            (b.getAttribute('data-proof-pick') === 'camera' ? cam : gal).click();
        });
        [cam, gal].forEach(function (inp) {
            if (!inp) { return; }
            inp.addEventListener('change', function () { handleFile(box, inp.files[0]); inp.value = ''; });
        });
        var nb = box.querySelector('input[name="no_bill"]');
        if (nb) {
            nb.addEventListener('change', function () {
                if (!nb.checked) { return; }
                var input = box.querySelector('input[name="proof_data"]');
                if (input) { input.value = ''; }
                var prev = box.querySelector('[data-proof-preview]');
                if (prev) { prev.hidden = true; }
                setMsg(box, 'Marked "No bill". The approver will see that.', '');
            });
        }
    }

    function init() {
        var boxes = document.querySelectorAll('.proof-box');
        for (var i = 0; i < boxes.length; i++) { wire(boxes[i]); }
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
    window.proofUploadInit = init;
})();
