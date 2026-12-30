/**
 * public/assets/js/fl_file_picker.js
 * FL-CLAIM Thai Drag-and-Drop File Picker (Ported from FlFilePicker.vue for KNHRE)
 * Upgrades native <input type="file"> across all pages to a Thai drag-and-drop picker
 * while keeping the native input mounted for required validation and multipart submission.
 * Zero Unicode Emojis — uses Font Awesome icons and FL-CLAIM kit.css tokens only.
 */
(function () {
    'use strict';

    if (window.FlFilePicker) {
        return;
    }

    var nativeValueDesc = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');
    var nativeDisabledDesc = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'disabled');

    function formatSize(bytes) {
        var n = Number(bytes || 0);
        if (n < 1024 * 1024) {
            return Math.max(1, Math.round(n / 1024)) + ' KB';
        }
        return (n / (1024 * 1024)).toFixed(1) + ' MB';
    }

    function formatAcceptHint(acceptRaw) {
        var raw = String(acceptRaw || '').trim();
        if (!raw) return '';
        var tokens = raw.split(',');
        var seen = Object.create(null);
        var out = [];

        function pushToken(label) {
            if (!label || seen[label]) return;
            seen[label] = true;
            out.push(label);
        }

        for (var i = 0; i < tokens.length; i++) {
            var t = tokens[i].trim().toLowerCase();
            if (!t) continue;
            if (t === 'image/jpeg' || t === '.jpg' || t === '.jpeg') pushToken('JPG');
            else if (t === 'image/png' || t === '.png') pushToken('PNG');
            else if (t === 'image/webp' || t === '.webp') pushToken('WEBP');
            else if (t === 'image/gif' || t === '.gif') pushToken('GIF');
            else if (t === 'image/*') pushToken('รูปภาพ');
            else if (t === 'application/pdf' || t === '.pdf') pushToken('PDF');
            else if (t === 'text/csv' || t === '.csv') pushToken('CSV');
            else if (t === '.doc' || t === '.docx' || t.indexOf('word') !== -1) pushToken('DOCX');
            else if (t === '.xls' || t === '.xlsx' || t.indexOf('excel') !== -1 || t.indexOf('spreadsheet') !== -1) pushToken('XLSX');
            else if (t.charAt(0) === '.') pushToken(t.slice(1).toUpperCase());
        }

        if (!out.length) return '';
        if (out.length > 5) {
            return out.slice(0, 4).join(', ') + ' +' + (out.length - 4);
        }
        return out.join(', ');
    }

    function shouldSkip(input) {
        if (!input || input.tagName !== 'INPUT') return true;
        if ((input.getAttribute('type') || '').toLowerCase() !== 'file') return true;
        if (input.dataset.flFileEnhanced === '1') return true;
        if (input.dataset.flFileSkip === '1') return true;
        if (input.hidden || input.classList.contains('sr-only') || input.classList.contains('hidden')) return true;
        if (input.classList.contains('swal2-file')) return true;
        if (input.style && (input.style.display === 'none' || input.style.visibility === 'hidden')) return true;
        if (input.closest('.ffp')) return true;
        return false;
    }

    function enhanceFileInput(input) {
        if (shouldSkip(input)) return;
        if (!input.parentNode) return;

        input.dataset.flFileEnhanced = '1';

        var wrapper = document.createElement('div');
        wrapper.className = 'ffp';

        var tile = document.createElement('span');
        tile.className = 'ffp-tile';
        tile.setAttribute('aria-hidden', 'true');
        var tileIcon = document.createElement('i');
        tileIcon.className = 'fa-solid fa-cloud-arrow-up';
        tile.appendChild(tileIcon);

        var body = document.createElement('div');
        body.className = 'ffp-body ffp-pick';

        var clearBtn = document.createElement('button');
        clearBtn.type = 'button';
        clearBtn.className = 'ffp-x';
        clearBtn.setAttribute('aria-label', 'ล้างไฟล์ที่เลือก');
        clearBtn.setAttribute('title', 'ล้างไฟล์ที่เลือก');
        clearBtn.hidden = true;
        var clearIcon = document.createElement('i');
        clearIcon.className = 'fa-solid fa-xmark';
        clearBtn.appendChild(clearIcon);

        // Place wrapper right before input using ChildNode.before, then move input inside wrapper
        input.before(wrapper);
        input.classList.add('ffp-native-input');
        wrapper.appendChild(tile);
        wrapper.appendChild(body);
        wrapper.appendChild(clearBtn);
        wrapper.appendChild(input);

        var customLabel = input.getAttribute('data-fl-file-label') || 'เลือกไฟล์';

        function syncUI() {
            var isDisabled = !!input.disabled;
            var fileList = input.files ? Array.prototype.slice.call(input.files) : [];
            var hasFiles = fileList.length > 0;
            var isMultiple = !!input.multiple;

            wrapper.classList.toggle('ffp-off', isDisabled);
            wrapper.classList.toggle('ffp-has', hasFiles);
            clearBtn.disabled = isDisabled;
            clearBtn.hidden = !hasFiles;

            body.textContent = '';

            if (hasFiles) {
                tileIcon.className = 'fa-solid fa-file-circle-check';
                body.className = 'ffp-body ffp-body-selected';

                var nameEl = document.createElement('b');
                nameEl.className = 'ffp-name';
                var fullTitle = fileList.map(function (f) { return f.name; }).join(', ');
                nameEl.title = fullTitle;
                nameEl.textContent = (isMultiple && fileList.length > 1)
                    ? (fileList.length + ' ไฟล์ (' + fileList[0].name + ')')
                    : fileList[0].name;

                var totalBytes = 0;
                for (var i = 0; i < fileList.length; i++) {
                    totalBytes += Number(fileList[i].size || 0);
                }

                var metaEl = document.createElement('small');
                metaEl.className = 'ffp-meta';
                metaEl.appendChild(document.createTextNode(formatSize(totalBytes) + ' · '));
                var changeSpan = document.createElement('span');
                changeSpan.className = 'ffp-link';
                changeSpan.textContent = 'เปลี่ยนไฟล์';
                metaEl.appendChild(changeSpan);

                body.appendChild(nameEl);
                body.appendChild(metaEl);
            } else {
                tileIcon.className = 'fa-solid fa-cloud-arrow-up';
                body.className = 'ffp-body ffp-pick';

                var promptEl = document.createElement('span');
                promptEl.className = 'ffp-prompt';
                var boldEl = document.createElement('b');
                boldEl.textContent = customLabel;
                var orEl = document.createElement('span');
                orEl.className = 'ffp-or';
                orEl.textContent = ' หรือลากวาง';
                promptEl.appendChild(boldEl);
                promptEl.appendChild(orEl);
                body.appendChild(promptEl);

                var hintText = input.getAttribute('data-fl-file-hint') || formatAcceptHint(input.getAttribute('accept'));
                if (hintText) {
                    var hintEl = document.createElement('small');
                    hintEl.className = 'ffp-hint';
                    hintEl.textContent = hintText;
                    body.appendChild(hintEl);
                }
            }
        }

        // Open native file dialog when clicking anywhere on .ffp (except native input itself or clear button)
        wrapper.addEventListener('click', function (e) {
            if (e.target === input) return;
            if (e.target && e.target.closest && e.target.closest('.ffp-x')) return;
            if (input.disabled) return;
            input.click();
        });

        // Clear selected file(s)
        clearBtn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (input.disabled) return;
            if (nativeValueDesc && nativeValueDesc.set) {
                nativeValueDesc.set.call(input, '');
            } else {
                input.value = '';
            }
            if (input.files && input.files.length > 0 && typeof DataTransfer !== 'undefined') {
                try { input.files = new DataTransfer().files; } catch (err) {}
            }
            syncUI();
            input.dispatchEvent(new Event('change', { bubbles: true }));
        });

        // Drag & Drop support
        wrapper.addEventListener('dragenter', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (!input.disabled) wrapper.classList.add('ffp-over');
        });

        wrapper.addEventListener('dragover', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (input.disabled) return;
            if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy';
            wrapper.classList.add('ffp-over');
        });

        wrapper.addEventListener('dragleave', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (e.relatedTarget && wrapper.contains(e.relatedTarget)) return;
            wrapper.classList.remove('ffp-over');
        });

        wrapper.addEventListener('drop', function (e) {
            e.preventDefault();
            e.stopPropagation();
            wrapper.classList.remove('ffp-over');
            if (input.disabled) return;
            var dropped = e.dataTransfer && e.dataTransfer.files;
            if (!dropped || !dropped.length || typeof DataTransfer === 'undefined') return;
            try {
                var dt = new DataTransfer();
                var count = input.multiple ? dropped.length : 1;
                for (var i = 0; i < count; i++) {
                    dt.items.add(dropped[i]);
                }
                input.files = dt.files;
                syncUI();
                input.dispatchEvent(new Event('change', { bubbles: true }));
            } catch (err) {}
        });

        input.addEventListener('change', syncUI);

        // Sync programmatic input.value = '' (e.g. openRepairDrawer or size validation guards)
        if (nativeValueDesc && nativeValueDesc.get && nativeValueDesc.set) {
            try {
                Object.defineProperty(input, 'value', {
                    configurable: true,
                    enumerable: true,
                    get: function () {
                        return nativeValueDesc.get.call(this);
                    },
                    set: function (v) {
                        nativeValueDesc.set.call(this, v);
                        syncUI();
                    }
                });
            } catch (err) {}
        }

        // Sync programmatic input.disabled = true/false
        if (nativeDisabledDesc && nativeDisabledDesc.get && nativeDisabledDesc.set) {
            try {
                Object.defineProperty(input, 'disabled', {
                    configurable: true,
                    enumerable: true,
                    get: function () {
                        return nativeDisabledDesc.get.call(this);
                    },
                    set: function (v) {
                        nativeDisabledDesc.set.call(this, v);
                        syncUI();
                    }
                });
            } catch (err) {}
        }

        input._flFileSync = syncUI;
        syncUI();
    }

    function scanAndEnhance(root) {
        var scope = root && root.querySelectorAll ? root : document;
        if (root && root.nodeType === 1 && root.tagName === 'INPUT') {
            enhanceFileInput(root);
        }
        var list = scope.querySelectorAll('input[type="file"]');
        for (var i = 0; i < list.length; i++) {
            enhanceFileInput(list[i]);
        }
    }

    // Sync on form.reset()
    document.addEventListener('reset', function (e) {
        var form = e.target;
        if (!form || !form.querySelectorAll) return;
        setTimeout(function () {
            var inputs = form.querySelectorAll('input[type="file"][data-fl-file-enhanced="1"]');
            for (var i = 0; i < inputs.length; i++) {
                if (typeof inputs[i]._flFileSync === 'function') {
                    inputs[i]._flFileSync();
                }
            }
        }, 0);
    }, true);

    function init() {
        scanAndEnhance(document);
        if (typeof MutationObserver !== 'undefined' && document.body) {
            var obs = new MutationObserver(function (mutations) {
                for (var i = 0; i < mutations.length; i++) {
                    var added = mutations[i].addedNodes;
                    for (var j = 0; j < added.length; j++) {
                        var node = added[j];
                        if (node && node.nodeType === 1) {
                            scanAndEnhance(node);
                        }
                    }
                }
            });
            obs.observe(document.body, { childList: true, subtree: true });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    window.FlFilePicker = {
        enhance: enhanceFileInput,
        scan: scanAndEnhance
    };
})();
