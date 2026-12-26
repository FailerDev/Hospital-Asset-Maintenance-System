/**
 * public/assets/js/fl_thai_date.js
 * Thai Buddhist Era Date Input (วว/ดด/ปปปป พ.ศ. + Thai Calendar Popover)
 * Ported from FL-CLAIM (thai_date.ts + FlDateInput.vue) for KNHRE.
 * Zero Unicode Emojis — uses Font Awesome icons and FL-CLAIM kit.css tokens only.
 */
(function () {
    'use strict';

    if (window.FlThaiDate) {
        return;
    }

    var BE_OFFSET = 543;

    var THAI_MONTHS_FULL = [
        'มกราคม',
        'กุมภาพันธ์',
        'มีนาคม',
        'เมษายน',
        'พฤษภาคม',
        'มิถุนายน',
        'กรกฎาคม',
        'สิงหาคม',
        'กันยายน',
        'ตุลาคม',
        'พฤศจิกายน',
        'ธันวาคม'
    ];

    var THAI_MONTHS_SHORT = [
        'ม.ค.',
        'ก.พ.',
        'มี.ค.',
        'เม.ย.',
        'พ.ค.',
        'มิ.ย.',
        'ก.ค.',
        'ส.ค.',
        'ก.ย.',
        'ต.ค.',
        'พ.ย.',
        'ธ.ค.'
    ];

    var THAI_WEEKDAYS_SHORT = ['อา', 'จ', 'อ', 'พ', 'พฤ', 'ศ', 'ส'];

    var ISO_RE = /^(\d{4})-(\d{2})-(\d{2})$/;
    var HAS_POPOVER_API = typeof HTMLElement !== 'undefined' && 'showPopover' in HTMLElement.prototype;

    var nativeInputValDesc = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');
    var nativeDisabledDesc = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'disabled');
    var nativeReadOnlyDesc = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'readOnly');

    function pad2(n) {
        return String(n).padStart(2, '0');
    }

    function isValidYmd(yearAD, month, day) {
        if (!Number.isInteger(yearAD) || !Number.isInteger(month) || !Number.isInteger(day)) {
            return false;
        }
        if (yearAD < 1900 || yearAD > 2499 || month < 1 || month > 12 || day < 1 || day > 31) {
            return false;
        }
        var dt = new Date(Date.UTC(yearAD, month - 1, day));
        return dt.getUTCFullYear() === yearAD && dt.getUTCMonth() === (month - 1) && dt.getUTCDate() === day;
    }

    function toIsoYmd(yearAD, month, day) {
        return String(yearAD).padStart(4, '0') + '-' + pad2(month) + '-' + pad2(day);
    }

    function isIsoDate(value) {
        if (!value || typeof value !== 'string') return false;
        var m = ISO_RE.exec(value.trim());
        if (!m) return false;
        return isValidYmd(Number(m[1]), Number(m[2]), Number(m[3]));
    }

    function isoToThaiDisplay(iso) {
        if (!isIsoDate(iso)) return '';
        var s = iso.trim();
        var yearBE = Number(s.slice(0, 4)) + BE_OFFSET;
        return s.slice(8, 10) + '/' + s.slice(5, 7) + '/' + yearBE;
    }

    function formatTypingThaiDate(raw) {
        if (!raw) return '';
        var normalized = String(raw).replace(/[-.]/g, '/');
        if (normalized.indexOf('/') !== -1) {
            var parts = normalized.split('/').slice(0, 3);
            var d = (parts[0] || '').replace(/\D/g, '').slice(0, 2);
            var m = (parts[1] || '').replace(/\D/g, '').slice(0, 2);
            if (parts.length === 2) return d + '/' + m;
            var y = (parts[2] || '').replace(/\D/g, '').slice(0, 4);
            return d + '/' + m + '/' + y;
        }
        var digits = normalized.replace(/\D/g, '').slice(0, 8);
        if (digits.length <= 2) return digits;
        if (digits.length <= 4) return digits.slice(0, 2) + '/' + digits.slice(2);
        return digits.slice(0, 2) + '/' + digits.slice(2, 4) + '/' + digits.slice(4);
    }

    function resolveYearToAD(rawYear, referenceYearBE) {
        var num = Number(rawYear);
        if (!Number.isInteger(num)) return null;
        if (rawYear.length === 2) {
            var refBE = referenceYearBE || (new Date().getFullYear() + BE_OFFSET);
            var century = Math.floor(refBE / 100) * 100;
            var yearBE = century + num;
            if (yearBE - refBE > 20) yearBE -= 100;
            return yearBE - BE_OFFSET;
        }
        if (rawYear.length === 4) {
            if (num >= 2400 && num <= 2999) return num - BE_OFFSET;
            if (num >= 1900 && num <= 2399) return num;
        }
        return null;
    }

    function parseThaiDateInput(raw, referenceYearBE) {
        var s = String(raw || '').trim();
        if (!s) return '';

        var isoMatch = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(s);
        if (isoMatch) {
            var yRaw = Number(isoMatch[1]);
            var yIso = yRaw >= 2400 ? (yRaw - BE_OFFSET) : yRaw;
            var mIso = Number(isoMatch[2]);
            var dIso = Number(isoMatch[3]);
            return isValidYmd(yIso, mIso, dIso) ? toIsoYmd(yIso, mIso, dIso) : null;
        }

        var compactMatch = /^(\d{2})(\d{2})(\d{4})$/.exec(s);
        if (compactMatch) {
            var dc = Number(compactMatch[1]);
            var mc = Number(compactMatch[2]);
            var yc = resolveYearToAD(compactMatch[3], referenceYearBE);
            return yc !== null && isValidYmd(yc, mc, dc) ? toIsoYmd(yc, mc, dc) : null;
        }

        var sepMatch = /^(\d{1,2})[/\-.](\d{1,2})[/\-.](\d{2}|\d{4})$/.exec(s);
        if (sepMatch) {
            var ds = Number(sepMatch[1]);
            var ms = Number(sepMatch[2]);
            var ys = resolveYearToAD(sepMatch[3], referenceYearBE);
            return ys !== null && isValidYmd(ys, ms, ds) ? toIsoYmd(ys, ms, ds) : null;
        }

        return null;
    }

    function isIsoInRange(iso, min, max) {
        if (!isIsoDate(iso)) return false;
        if (min && isIsoDate(min) && iso < min) return false;
        if (max && isIsoDate(max) && iso > max) return false;
        return true;
    }

    function todayIsoLocal(now) {
        var d = now || new Date();
        return toIsoYmd(d.getFullYear(), d.getMonth() + 1, d.getDate());
    }

    function buildCalendarGrid(yearAD, month, opts) {
        var o = opts || {};
        var today = o.today || todayIsoLocal();
        var selected = (o.selected && isIsoDate(o.selected)) ? o.selected : null;
        var firstWeekday = new Date(Date.UTC(yearAD, month - 1, 1)).getUTCDay();
        var startDayOffset = 1 - firstWeekday;
        var cells = [];

        for (var i = 0; i < 42; i++) {
            var dt = new Date(Date.UTC(yearAD, month - 1, startDayOffset + i));
            var y = dt.getUTCFullYear();
            var m = dt.getUTCMonth() + 1;
            var day = dt.getUTCDate();
            var iso = toIsoYmd(y, m, day);
            cells.push({
                iso: iso,
                day: day,
                inMonth: y === yearAD && m === month,
                isToday: iso === today,
                isSelected: iso === selected,
                disabled: !isIsoInRange(iso, o.min, o.max)
            });
        }
        return cells;
    }

    function buildYearRange(centerYearBE) {
        var start = Math.floor(centerYearBE / 12) * 12;
        var out = [];
        for (var i = 0; i < 12; i++) {
            out.push(start + i);
        }
        return out;
    }

    // =========================================================================
    // Shared Top-Layer Thai Calendar Popover Controller
    // =========================================================================
    var popEl = null;
    var activeCtrl = null;
    var viewMode = 'day'; // 'day' | 'month' | 'year'
    var viewYearAD = new Date().getFullYear();
    var viewMonth = new Date().getMonth() + 1;
    var yearPageAnchorBE = viewYearAD + BE_OFFSET;

    function ensurePopoverEl() {
        if (popEl) return popEl;
        popEl = document.createElement('div');
        popEl.className = 'fl-date-pop pm-th';
        popEl.setAttribute('role', 'dialog');
        popEl.setAttribute('aria-label', 'เลือกวันที่ (พ.ศ.)');
        popEl.hidden = true;
        if (HAS_POPOVER_API) {
            popEl.setAttribute('popover', 'manual');
        }
        popEl.addEventListener('mousedown', function (e) {
            e.preventDefault();
        });
        popEl.addEventListener('click', onPopoverClick);
        return popEl;
    }

    function mountPopoverForAnchor(anchor) {
        var el = ensurePopoverEl();
        var host = document.body;
        if (!HAS_POPOVER_API && anchor && typeof anchor.closest === 'function') {
            var openDlg = anchor.closest('dialog[open]');
            if (openDlg) host = openDlg;
        }
        if (el.parentNode !== host) {
            host.appendChild(el);
        }
        return el;
    }

    function renderPopover() {
        if (!popEl || !activeCtrl) return;
        var selectedIso = activeCtrl.getIso() || '';
        var minIso = activeCtrl.getMin();
        var maxIso = activeCtrl.getMax();
        var isRequired = activeCtrl.isRequired();
        var today = todayIsoLocal();
        var canToday = isIsoInRange(today, minIso, maxIso);
        var viewYearBE = viewYearAD + BE_OFFSET;

        var titleHtml = '';
        if (viewMode === 'year') {
            var yrRange = buildYearRange(yearPageAnchorBE);
            titleHtml = '<span class="fl-date-title-btn is-active">พ.ศ. ' + yrRange[0] + ' - ' + yrRange[yrRange.length - 1] + '</span>';
        } else {
            titleHtml = '<button type="button" class="fl-date-title-btn' + (viewMode === 'month' ? ' is-active' : '') + '" data-fl-act="toggle-month">'
                + THAI_MONTHS_FULL[viewMonth - 1]
                + '</button>'
                + '<button type="button" class="fl-date-title-btn" data-fl-act="toggle-year">'
                + viewYearBE
                + '</button>';
        }

        var bodyHtml = '';
        if (viewMode === 'day') {
            bodyHtml += '<div class="fl-date-wk" aria-hidden="true">'
                + THAI_WEEKDAYS_SHORT.map(function (w) { return '<span>' + w + '</span>'; }).join('')
                + '</div>';
            var cells = buildCalendarGrid(viewYearAD, viewMonth, {
                selected: selectedIso,
                today: today,
                min: minIso,
                max: maxIso
            });
            bodyHtml += '<div class="fl-date-grid" role="grid">'
                + cells.map(function (c) {
                    var cls = 'fl-date-cell'
                        + (!c.inMonth ? ' is-out' : '')
                        + (c.isToday ? ' is-today' : '')
                        + (c.isSelected ? ' is-selected' : '');
                    return '<button type="button" class="' + cls + '" data-fl-act="pick-day" data-iso="' + c.iso + '"'
                        + (c.disabled ? ' disabled' : '')
                        + ' aria-pressed="' + (c.isSelected ? 'true' : 'false') + '">'
                        + c.day + '</button>';
                }).join('')
                + '</div>';
        } else if (viewMode === 'month') {
            bodyHtml += '<div class="fl-date-grid-pick">'
                + THAI_MONTHS_SHORT.map(function (lbl, idx) {
                    var mNum = idx + 1;
                    var cls = 'fl-date-cell fl-date-cell-pick' + (viewMonth === mNum ? ' is-selected' : '');
                    return '<button type="button" class="' + cls + '" data-fl-act="pick-month" data-month="' + mNum + '">' + lbl + '</button>';
                }).join('')
                + '</div>';
        } else {
            var years = buildYearRange(yearPageAnchorBE);
            bodyHtml += '<div class="fl-date-grid-pick">'
                + years.map(function (yBE) {
                    var cls = 'fl-date-cell fl-date-cell-pick' + (viewYearBE === yBE ? ' is-selected' : '');
                    return '<button type="button" class="' + cls + '" data-fl-act="pick-year" data-year-be="' + yBE + '">' + yBE + '</button>';
                }).join('')
                + '</div>';
        }

        var footHtml = '<div class="fl-date-foot">'
            + '<button type="button" class="fl-date-act" data-fl-act="today"' + (!canToday ? ' disabled' : '') + '>วันนี้</button>'
            + (!isRequired ? '<button type="button" class="fl-date-act fl-date-act-clear" data-fl-act="clear">ล้าง</button>' : '<span></span>')
            + '</div>';

        popEl.innerHTML = ''
            + '<div class="fl-date-head">'
                + '<button type="button" class="fl-date-nav" aria-label="ก่อนหน้า" data-fl-act="prev"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></button>'
                + '<div class="fl-date-title">' + titleHtml + '</div>'
                + '<button type="button" class="fl-date-nav" aria-label="ถัดไป" data-fl-act="next"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></button>'
            + '</div>'
            + bodyHtml
            + footHtml;
    }

    function positionPopover() {
        if (!popEl || popEl.hidden || !activeCtrl) return;
        var anchor = activeCtrl.anchorEl;
        if (!anchor || !document.body.contains(anchor)) {
            closePopover();
            return;
        }
        var rect = anchor.getBoundingClientRect();
        if ((rect.width === 0 && rect.height === 0) || rect.bottom < 0 || rect.top > window.innerHeight) {
            closePopover();
            return;
        }
        var popRect = popEl.getBoundingClientRect();
        var popW = popRect.width || 280;
        var popH = popRect.height || 310;
        var gap = 6;
        var vw = window.innerWidth || document.documentElement.clientWidth || 1024;
        var vh = window.innerHeight || document.documentElement.clientHeight || 768;

        var left = rect.left;
        if (left + popW > vw - 8) left = Math.max(8, vw - popW - 8);
        if (left < 8) left = 8;

        var top = rect.bottom + gap;
        if (top + popH > vh - 8 && (rect.top - gap - popH) >= 8) {
            top = rect.top - gap - popH;
        } else if (top + popH > vh - 8) {
            top = Math.max(8, vh - popH - 8);
        }

        popEl.style.left = Math.round(left) + 'px';
        popEl.style.top  = Math.round(top) + 'px';
    }

    function onPopoverClick(e) {
        var btn = e.target.closest('[data-fl-act]');
        if (!btn || !activeCtrl) return;
        e.preventDefault();
        e.stopPropagation();

        var act = btn.getAttribute('data-fl-act');
        if (act === 'prev') {
            if (viewMode === 'year') {
                yearPageAnchorBE -= 12;
            } else if (viewMode === 'month') {
                viewYearAD -= 1;
                yearPageAnchorBE = viewYearAD + BE_OFFSET;
            } else {
                if (viewMonth === 1) { viewMonth = 12; viewYearAD -= 1; }
                else { viewMonth -= 1; }
                yearPageAnchorBE = viewYearAD + BE_OFFSET;
            }
            renderPopover();
            positionPopover();
        } else if (act === 'next') {
            if (viewMode === 'year') {
                yearPageAnchorBE += 12;
            } else if (viewMode === 'month') {
                viewYearAD += 1;
                yearPageAnchorBE = viewYearAD + BE_OFFSET;
            } else {
                if (viewMonth === 12) { viewMonth = 1; viewYearAD += 1; }
                else { viewMonth += 1; }
                yearPageAnchorBE = viewYearAD + BE_OFFSET;
            }
            renderPopover();
            positionPopover();
        } else if (act === 'toggle-month') {
            viewMode = (viewMode === 'month') ? 'day' : 'month';
            renderPopover();
            positionPopover();
        } else if (act === 'toggle-year') {
            yearPageAnchorBE = viewYearAD + BE_OFFSET;
            viewMode = (viewMode === 'year') ? 'day' : 'year';
            renderPopover();
            positionPopover();
        } else if (act === 'pick-month') {
            viewMonth = Number(btn.getAttribute('data-month'));
            viewMode = 'day';
            renderPopover();
            positionPopover();
        } else if (act === 'pick-year') {
            var yBE = Number(btn.getAttribute('data-year-be'));
            viewYearAD = yBE - BE_OFFSET;
            yearPageAnchorBE = yBE;
            viewMode = 'month';
            renderPopover();
            positionPopover();
        } else if (act === 'pick-day') {
            var iso = btn.getAttribute('data-iso') || '';
            if (!isIsoInRange(iso, activeCtrl.getMin(), activeCtrl.getMax())) return;
            var ctrl = activeCtrl;
            ctrl.onPickIso(iso);
            closePopover();
            if (ctrl.textInput) ctrl.textInput.focus();
        } else if (act === 'today') {
            var td = todayIsoLocal();
            if (!isIsoInRange(td, activeCtrl.getMin(), activeCtrl.getMax())) return;
            var ctrlT = activeCtrl;
            ctrlT.onPickIso(td);
            closePopover();
            if (ctrlT.textInput) ctrlT.textInput.focus();
        } else if (act === 'clear') {
            if (activeCtrl.isRequired()) return;
            var ctrlC = activeCtrl;
            ctrlC.onPickIso('');
            closePopover();
            if (ctrlC.textInput) ctrlC.textInput.focus();
        }
    }

    function onGlobalPointerDown(e) {
        if (!activeCtrl || !popEl || popEl.hidden) return;
        var t = e.target;
        if (popEl.contains(t)) return;
        if (activeCtrl.anchorEl && activeCtrl.anchorEl.contains(t)) return;
        if (activeCtrl.origId) {
            var lbl = t && t.closest ? t.closest('label[for]') : null;
            if (lbl && lbl.getAttribute('for') === activeCtrl.origId) return;
        }
        if (typeof activeCtrl.onOutsideClose === 'function') {
            activeCtrl.onOutsideClose();
        }
        closePopover();
    }

    function onGlobalScroll(e) {
        if (!activeCtrl || !popEl || popEl.hidden) return;
        if (e.target === popEl || (e.target && popEl.contains && popEl.contains(e.target))) return;
        positionPopover();
    }

    function onGlobalKeydown(e) {
        if (e.key === 'Escape' && activeCtrl && popEl && !popEl.hidden) {
            e.preventDefault();
            e.stopPropagation();
            var inp = activeCtrl.textInput;
            closePopover();
            if (inp) inp.focus();
        }
    }

    function openPopoverFor(ctrl) {
        if (!ctrl || !ctrl.canInteract()) return;
        if (activeCtrl && activeCtrl !== ctrl) {
            if (typeof activeCtrl.onOutsideClose === 'function') {
                activeCtrl.onOutsideClose();
            }
            closePopover();
        }
        activeCtrl = ctrl;
        var baseIso = ctrl.getIso();
        if (!isIsoDate(baseIso)) baseIso = todayIsoLocal();
        viewYearAD = Number(baseIso.slice(0, 4));
        viewMonth  = Number(baseIso.slice(5, 7));
        yearPageAnchorBE = viewYearAD + BE_OFFSET;
        viewMode = 'day';

        var el = mountPopoverForAnchor(ctrl.anchorEl);
        el.hidden = false;
        if (HAS_POPOVER_API && typeof el.showPopover === 'function') {
            try { el.showPopover(); } catch (err) {}
        }
        if (ctrl.anchorEl) ctrl.anchorEl.classList.add('is-open');
        if (ctrl.textInput) ctrl.textInput.setAttribute('aria-expanded', 'true');

        renderPopover();
        positionPopover();

        document.addEventListener('pointerdown', onGlobalPointerDown, true);
        window.addEventListener('scroll', onGlobalScroll, true);
        window.addEventListener('resize', positionPopover);
        window.addEventListener('keydown', onGlobalKeydown, true);
    }

    function closePopover() {
        if (!popEl) return;
        document.removeEventListener('pointerdown', onGlobalPointerDown, true);
        window.removeEventListener('scroll', onGlobalScroll, true);
        window.removeEventListener('resize', positionPopover);
        window.removeEventListener('keydown', onGlobalKeydown, true);

        if (HAS_POPOVER_API && typeof popEl.hidePopover === 'function') {
            try { popEl.hidePopover(); } catch (err) {}
        }
        popEl.hidden = true;
        if (activeCtrl) {
            if (activeCtrl.anchorEl) activeCtrl.anchorEl.classList.remove('is-open');
            if (activeCtrl.textInput) activeCtrl.textInput.setAttribute('aria-expanded', 'false');
            activeCtrl = null;
        }
    }

    function syncActiveCalendarPreview(iso) {
        if (!activeCtrl || !popEl || popEl.hidden || !isIsoDate(iso)) return;
        viewYearAD = Number(iso.slice(0, 4));
        viewMonth  = Number(iso.slice(5, 7));
        yearPageAnchorBE = viewYearAD + BE_OFFSET;
        renderPopover();
    }

    // =========================================================================
    // Progressive Enhancement for <input type="date">
    // =========================================================================
    function getRawHiddenVal(el) {
        return nativeInputValDesc ? nativeInputValDesc.get.call(el) : el.getAttribute('value') || '';
    }

    function setRawHiddenVal(el, v) {
        if (nativeInputValDesc) {
            nativeInputValDesc.set.call(el, v);
        } else {
            el.setAttribute('value', v);
        }
    }

    function normalizeIncomingValue(v) {
        var s = String(v === null || v === undefined ? '' : v).trim();
        if (!s) return '';
        if (isIsoDate(s)) return s;
        var parsed = parseThaiDateInput(s);
        return parsed || '';
    }

    function enhanceDateInput(origInput) {
        if (!origInput || origInput.nodeType !== 1 || origInput.tagName !== 'INPUT') return null;
        if (origInput._flDateInstance) return origInput._flDateInstance;
        if (origInput._flDateEnhancing) return null;
        origInput._flDateEnhancing = true;
        try {
            return enhanceDateInputInner(origInput);
        } finally {
            origInput._flDateEnhancing = false;
        }
    }

    function enhanceDateInputInner(origInput) {
        if (origInput.dataset.flDateSkip === '1') return null;
        if (origInput.classList.contains('sr-only') || origInput.classList.contains('hidden')) return null;

        // กรณีโคลนแถวที่มี .fl-date ติดมาแล้ว ให้คืนสภาพก่อนผูก instance ใหม่
        var existingWrapper = origInput.closest('.fl-date');
        if (existingWrapper && origInput.dataset.flDateEnhanced === '1' && !origInput._flDateInstance) {
            var oldText = existingWrapper.querySelector('.fl-date-in');
            var oldBtn  = existingWrapper.querySelector('.fl-date-btn');
            if (oldText) oldText.remove();
            if (oldBtn) oldBtn.remove();
        } else if (origInput.dataset.flDateEnhanced === '1') {
            return null;
        }

        var initRaw = normalizeIncomingValue(getRawHiddenVal(origInput) || origInput.getAttribute('value') || '');
        var initRequired = origInput.hasAttribute('required') || origInput.required;
        var initDisabled = origInput.hasAttribute('disabled') || origInput.disabled;
        var initReadOnly = origInput.hasAttribute('readonly') || origInput.readOnly;
        var initPlaceholder = origInput.getAttribute('placeholder') || 'วว/ดด/ปปปป';
        var initTitle = origInput.getAttribute('title') || '';
        var initAriaLabel = origInput.getAttribute('aria-label') || '';

        var wrapper = existingWrapper;
        if (!wrapper) {
            wrapper = document.createElement('span');
            var origClasses = (origInput.className || '').trim();
            wrapper.className = ('fl-date ' + origClasses).trim();
            var inlineStyle = origInput.getAttribute('style');
            if (inlineStyle) {
                wrapper.setAttribute('style', inlineStyle);
                origInput.removeAttribute('style');
            }
            if (initTitle) {
                wrapper.setAttribute('title', initTitle);
            }
            origInput.parentNode.insertBefore(wrapper, origInput);
        }

        // แปลง input เดิมเป็น hidden เพื่อคง id, name, FormData และ PHP $_POST เป็น ISO YYYY-MM-DD 100%
        origInput.dataset.flDateEnhanced = '1';
        origInput.dataset.flRequired = initRequired ? '1' : '0';
        origInput.removeAttribute('required');
        origInput.className = '';
        origInput.type = 'hidden';
        setRawHiddenVal(origInput, initRaw);

        var textInput = document.createElement('input');
        textInput.type = 'text';
        textInput.className = 'fl-date-in pm-num';
        textInput.setAttribute('inputmode', 'numeric');
        textInput.setAttribute('autocomplete', 'off');
        textInput.setAttribute('maxlength', '10');
        textInput.setAttribute('placeholder', initPlaceholder);
        textInput.setAttribute('aria-haspopup', 'dialog');
        textInput.setAttribute('aria-expanded', 'false');
        if (initAriaLabel) textInput.setAttribute('aria-label', initAriaLabel);
        textInput.value = isoToThaiDisplay(initRaw);

        var btnEl = document.createElement('button');
        btnEl.type = 'button';
        btnEl.className = 'fl-date-btn';
        btnEl.tabIndex = -1;
        btnEl.setAttribute('aria-label', 'เปิดปฏิทิน พ.ศ.');
        btnEl.innerHTML = '<i class="fa-solid fa-calendar-days" aria-hidden="true"></i>';

        wrapper.appendChild(textInput);
        wrapper.appendChild(btnEl);
        wrapper.appendChild(origInput);

        var internalSync = false;

        function getMin() { return origInput.getAttribute('min') || null; }
        function getMax() { return origInput.getAttribute('max') || null; }
        function isReq()  { return origInput.dataset.flRequired === '1'; }
        function isDis()  { return nativeDisabledDesc ? nativeDisabledDesc.get.call(origInput) : origInput.hasAttribute('disabled'); }
        function isRo()   { return nativeReadOnlyDesc ? nativeReadOnlyDesc.get.call(origInput) : origInput.hasAttribute('readonly'); }
        function canInteract() { return !isDis() && !isRo(); }

        function syncStates() {
            var dis = isDis();
            var ro  = isRo();
            var req = isReq();
            wrapper.classList.toggle('is-disabled', dis);
            textInput.disabled = dis;
            textInput.readOnly = ro;
            textInput.required = req && !dis;
            btnEl.disabled = dis || ro;
        }
        syncStates();

        function commitIso(nextIso, fireEvents) {
            var prevIso = getRawHiddenVal(origInput);
            internalSync = true;
            setRawHiddenVal(origInput, nextIso);
            internalSync = false;
            textInput.value = isoToThaiDisplay(nextIso);

            if (fireEvents !== false && nextIso !== prevIso) {
                origInput.dispatchEvent(new Event('input', { bubbles: true }));
                origInput.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }

        function commitTypedText() {
            var raw = textInput.value.trim();
            var curIso = getRawHiddenVal(origInput);
            if (!raw) {
                if (isReq() && isIsoDate(curIso)) {
                    textInput.value = isoToThaiDisplay(curIso);
                    return;
                }
                commitIso('', true);
                return;
            }
            var parsed = parseThaiDateInput(raw);
            if (parsed && isIsoInRange(parsed, getMin(), getMax())) {
                commitIso(parsed, true);
                return;
            }
            textInput.value = isoToThaiDisplay(curIso);
        }

        var ctrl = {
            anchorEl: wrapper,
            textInput: textInput,
            origInput: origInput,
            origId: origInput.id || '',
            getIso: function () { return getRawHiddenVal(origInput); },
            getMin: getMin,
            getMax: getMax,
            isRequired: isReq,
            canInteract: canInteract,
            onPickIso: function (iso) { commitIso(iso, true); },
            onOutsideClose: commitTypedText
        };

        // ดัก origInput.value / .disabled / .readOnly ให้ซิงก์กับช่องแสดงผล พ.ศ. ทันทีที่โค้ด JS ภายนอกแก้ไขค่า
        try {
            Object.defineProperty(origInput, 'value', {
                configurable: true,
                get: function () {
                    return getRawHiddenVal(origInput);
                },
                set: function (v) {
                    var nextIso = normalizeIncomingValue(v);
                    internalSync = true;
                    setRawHiddenVal(origInput, nextIso);
                    internalSync = false;
                    textInput.value = isoToThaiDisplay(nextIso);
                    if (activeCtrl === ctrl) {
                        syncActiveCalendarPreview(nextIso);
                    }
                }
            });
            if (nativeDisabledDesc) {
                Object.defineProperty(origInput, 'disabled', {
                    configurable: true,
                    get: function () { return nativeDisabledDesc.get.call(origInput); },
                    set: function (v) {
                        nativeDisabledDesc.set.call(origInput, !!v);
                        syncStates();
                    }
                });
            }
            if (nativeReadOnlyDesc) {
                Object.defineProperty(origInput, 'readOnly', {
                    configurable: true,
                    get: function () { return nativeReadOnlyDesc.get.call(origInput); },
                    set: function (v) {
                        nativeReadOnlyDesc.set.call(origInput, !!v);
                        syncStates();
                    }
                });
            }
        } catch (err) {}

        var attrObs = new MutationObserver(function (mutations) {
            if (internalSync) return;
            mutations.forEach(function (m) {
                if (m.attributeName === 'required') {
                    if (origInput.hasAttribute('required')) {
                        origInput.dataset.flRequired = '1';
                        internalSync = true;
                        origInput.removeAttribute('required');
                        internalSync = false;
                    }
                    syncStates();
                } else if (m.attributeName === 'disabled' || m.attributeName === 'readonly') {
                    syncStates();
                } else if (m.attributeName === 'min' || m.attributeName === 'max') {
                    if (activeCtrl === ctrl) renderPopover();
                } else if (m.attributeName === 'value') {
                    var attrVal = normalizeIncomingValue(origInput.getAttribute('value') || '');
                    // hidden input สะท้อน attribute เป็นค่าจริงอยู่แล้ว: ห้ามเขียนกลับ (กัน MutationObserver วนไม่จบ)
                    if (attrVal !== getRawHiddenVal(origInput)) {
                        internalSync = true;
                        setRawHiddenVal(origInput, attrVal);
                        internalSync = false;
                    }
                    var wantText = isoToThaiDisplay(attrVal);
                    if (textInput.value !== wantText) textInput.value = wantText;
                }
            });
        });
        attrObs.observe(origInput, { attributes: true, attributeFilter: ['disabled', 'readonly', 'required', 'min', 'max', 'value'] });

        textInput.addEventListener('input', function () {
            var formatted = formatTypingThaiDate(textInput.value);
            if (textInput.value !== formatted) {
                textInput.value = formatted;
            }
            var parsed = parseThaiDateInput(formatted);
            if (parsed && isIsoInRange(parsed, getMin(), getMax())) {
                if (activeCtrl === ctrl) {
                    syncActiveCalendarPreview(parsed);
                }
            }
        });

        textInput.addEventListener('paste', function (e) {
            var clip = (e.clipboardData || window.clipboardData);
            var txt = clip ? clip.getData('text') : '';
            var parsed = parseThaiDateInput(txt);
            if (parsed && isIsoInRange(parsed, getMin(), getMax())) {
                e.preventDefault();
                commitIso(parsed, true);
                if (activeCtrl === ctrl) syncActiveCalendarPreview(parsed);
            }
        });

        textInput.addEventListener('keydown', function (e) {
            if (!canInteract()) return;
            if (e.key === 'Enter') {
                commitTypedText();
                if (activeCtrl === ctrl) {
                    e.preventDefault();
                    closePopover();
                }
                return;
            }
            if (e.key === 'ArrowDown' && activeCtrl !== ctrl) {
                e.preventDefault();
                openPopoverFor(ctrl);
            }
        });

        textInput.addEventListener('blur', function (e) {
            var next = e.relatedTarget;
            if (next && (wrapper.contains(next) || (popEl && popEl.contains(next)))) return;
            commitTypedText();
            if (activeCtrl === ctrl && (!popEl || !popEl.matches || !popEl.matches(':hover'))) {
                closePopover();
            }
        });

        textInput.addEventListener('click', function () {
            if (!canInteract()) return;
            if (activeCtrl !== ctrl) {
                openPopoverFor(ctrl);
            }
        });

        btnEl.addEventListener('mousedown', function (e) {
            e.preventDefault();
        });

        btnEl.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (!canInteract()) return;
            if (activeCtrl === ctrl) {
                closePopover();
            } else {
                textInput.focus();
                openPopoverFor(ctrl);
            }
        });

        if (origInput.form && !origInput.form._flDateResetBound) {
            origInput.form._flDateResetBound = true;
            origInput.form.addEventListener('reset', function () {
                var f = this;
                setTimeout(function () {
                    f.querySelectorAll('input[data-fl-date-enhanced="1"]').forEach(function (inp) {
                        var defVal = normalizeIncomingValue(inp.defaultValue || inp.getAttribute('value') || '');
                        inp.value = defVal;
                    });
                }, 0);
            });
        }

        origInput._flDateInstance = ctrl;
        return ctrl;
    }

    function enhanceAll(root) {
        var scope = root && root.querySelectorAll ? root : document;
        if (root && root.nodeType === 1 && root.tagName === 'INPUT' && root.getAttribute('type') === 'date') {
            enhanceDateInput(root);
        }
        scope.querySelectorAll('input[type="date"]').forEach(enhanceDateInput);
        // ซ่อมแซมกรณีโคลน .fl-date มาจากแม่แบบ HTML
        scope.querySelectorAll('.fl-date input[data-fl-date-enhanced="1"]').forEach(function (inp) {
            if (!inp._flDateInstance) {
                enhanceDateInput(inp);
            }
        });
    }

    /**
     * ผูกปฏิทิน พ.ศ. เข้ากับช่องกรอกวันที่แบบกำหนดเอง (เช่น ช่องวันหมดอายุใน receive.php ที่รองรับ ดด/ปป วันสิ้นเดือนด้วย)
     */
    function attachCustomPicker(textInput, triggerBtn, opts) {
        if (!textInput || !triggerBtn) return null;
        var o = opts || {};
        var anchor = o.anchorEl || textInput.closest('.fl-date') || textInput;

        var ctrl = {
            anchorEl: anchor,
            textInput: textInput,
            origInput: null,
            origId: textInput.id || '',
            getIso: function () { return typeof o.getIso === 'function' ? (o.getIso() || '') : ''; },
            getMin: function () { return typeof o.getMin === 'function' ? o.getMin() : (o.min || null); },
            getMax: function () { return typeof o.getMax === 'function' ? o.getMax() : (o.max || null); },
            isRequired: function () { return typeof o.isRequired === 'function' ? !!o.isRequired() : !!textInput.required; },
            canInteract: function () { return !textInput.disabled && !textInput.readOnly; },
            onPickIso: function (iso) {
                if (typeof o.onPickIso === 'function') {
                    o.onPickIso(iso, isoToThaiDisplay(iso));
                } else {
                    textInput.value = isoToThaiDisplay(iso);
                    textInput.dispatchEvent(new Event('change', { bubbles: true }));
                }
            },
            onOutsideClose: function () {
                if (typeof o.onOutsideClose === 'function') o.onOutsideClose();
            }
        };

        triggerBtn.addEventListener('mousedown', function (e) { e.preventDefault(); });
        triggerBtn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (!ctrl.canInteract()) return;
            if (activeCtrl === ctrl) {
                closePopover();
            } else {
                textInput.focus();
                openPopoverFor(ctrl);
            }
        });

        textInput.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown' && activeCtrl !== ctrl && ctrl.canInteract()) {
                e.preventDefault();
                openPopoverFor(ctrl);
            }
        });

        return ctrl;
    }

    // คลิก <label for="..."> ให้โฟกัสช่องแสดงผล พ.ศ. ของ input ที่ถูกแปลงเป็น hidden แล้ว
    document.addEventListener('click', function (e) {
        var lbl = e.target && e.target.closest ? e.target.closest('label[for]') : null;
        if (!lbl) return;
        var forId = lbl.getAttribute('for');
        if (!forId) return;
        var target = document.getElementById(forId);
        if (target && target._flDateInstance && target._flDateInstance.textInput) {
            e.preventDefault();
            var inst = target._flDateInstance;
            if (inst.canInteract()) {
                inst.textInput.focus();
                openPopoverFor(inst);
            }
        }
    });

    // เริ่มทำงานทันที + เฝ้าดู DOM ที่เพิ่มเข้ามาแบบ dynamic
    function boot() {
        enhanceAll(document.body || document);
        if (document.body && typeof MutationObserver !== 'undefined') {
            var domObs = new MutationObserver(function (mutations) {
                mutations.forEach(function (m) {
                    m.addedNodes.forEach(function (node) {
                        if (node.nodeType === 1) {
                            enhanceAll(node);
                        }
                    });
                });
            });
            domObs.observe(document.body, { childList: true, subtree: true });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }

    window.FlThaiDate = {
        BE_OFFSET: BE_OFFSET,
        THAI_MONTHS_FULL: THAI_MONTHS_FULL,
        THAI_MONTHS_SHORT: THAI_MONTHS_SHORT,
        THAI_WEEKDAYS_SHORT: THAI_WEEKDAYS_SHORT,
        isIsoDate: isIsoDate,
        isoToThaiDisplay: isoToThaiDisplay,
        formatTypingThaiDate: formatTypingThaiDate,
        parseThaiDateInput: parseThaiDateInput,
        isIsoInRange: isIsoInRange,
        todayIsoLocal: todayIsoLocal,
        buildCalendarGrid: buildCalendarGrid,
        buildYearRange: buildYearRange,
        enhance: enhanceDateInput,
        enhanceAll: enhanceAll,
        attachCustomPicker: attachCustomPicker,
        attachCustomExpiry: attachCustomPicker,
        closePopover: closePopover
    };
})();
