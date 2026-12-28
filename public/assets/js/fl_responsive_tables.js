/**
 * public/assets/js/fl_responsive_tables.js
 * Global Automatic Mobile Responsive Table-to-Card Engine for KNHRE (.fl-table)
 * Transforms data tables into zero-clipping Executive Mobile Cards on screens < 768px
 * while keeping Tablet/Desktop (>= 768px) and Print layouts 100% native.
 * DOM-safe: moves existing childNodes without innerHTML so inputs & event listeners stay intact.
 * Zero Unicode Emojis / Zero Unicode Arrows.
 */
(function () {
    'use strict';

    if (window.FlResponsiveTables) {
        return;
    }

    var isMutating = false;
    var ACTION_RE = /^(จัดการ|การจัดการ|จัดการใบงาน|ดำเนินการ|คำสั่ง|ลบ|action|actions)$/i;
    var RESP_SHOW_RE = /\b(sm|md|lg|xl|2xl):(block|flex|grid|table)\b/;

    function cleanHeaderText(th) {
        if (!th) return '';
        if (th.querySelector('input[type="checkbox"], input[type="radio"]') && th.textContent.trim() === '') {
            return '';
        }
        return String(th.textContent || '').replace(/\s+/g, ' ').trim();
    }

    function isInsideDesktopOnlyWrapper(el) {
        var cur = el ? el.parentElement : null;
        while (cur && cur !== document.body) {
            if (cur.classList && cur.classList.contains('hidden') && RESP_SHOW_RE.test(cur.className || '')) {
                return true;
            }
            cur = cur.parentElement;
        }
        return false;
    }

    function shouldSkipTable(table) {
        if (!table || !table.classList || !table.classList.contains('fl-table')) return true;
        if (table.classList.contains('rcv-grid-table')) return true;
        if (table.hasAttribute('data-no-mob-cards') || table.closest('[data-no-mob-cards]')) return true;
        if (isInsideDesktopOnlyWrapper(table)) return true;
        return false;
    }

    function extractHeaderLabels(table) {
        var thead = table.tHead;
        if (!thead || !thead.rows || !thead.rows.length) {
            return [];
        }
        var grid = [];
        var rows = thead.rows;
        for (var r = 0; r < rows.length; r++) {
            if (!grid[r]) grid[r] = [];
            var cells = rows[r].cells;
            var colCursor = 0;
            for (var c = 0; c < cells.length; c++) {
                while (grid[r][colCursor] !== undefined) {
                    colCursor++;
                }
                var cell = cells[c];
                var rs = Math.max(1, cell.rowSpan || 1);
                var cs = Math.max(1, cell.colSpan || 1);
                var txt = cleanHeaderText(cell);
                for (var dr = 0; dr < rs; dr++) {
                    if (!grid[r + dr]) grid[r + dr] = [];
                    for (var dc = 0; dc < cs; dc++) {
                        grid[r + dr][colCursor + dc] = txt;
                    }
                }
                colCursor += cs;
            }
        }
        var lastRow = grid[grid.length - 1] || [];
        var labels = [];
        for (var i = 0; i < lastRow.length; i++) {
            var val = lastRow[i] || '';
            if (!val && grid.length > 1) {
                for (var k = grid.length - 2; k >= 0; k--) {
                    if (grid[k] && grid[k][i]) {
                        val = grid[k][i];
                        break;
                    }
                }
            }
            labels.push(val);
        }
        return labels;
    }

    function hasDirectValWrapper(td) {
        for (var i = 0; i < td.children.length; i++) {
            if (td.children[i].classList && td.children[i].classList.contains('fl-mob-val')) {
                return true;
            }
        }
        return false;
    }

    function isCheckboxOnlyCell(td, headerLabel) {
        if (headerLabel !== '') return false;
        var inputs = td.querySelectorAll('input');
        if (inputs.length !== 1) return false;
        var t = (inputs[0].getAttribute('type') || '').toLowerCase();
        if (t !== 'checkbox' && t !== 'radio') return false;
        return String(td.textContent || '').trim() === '';
    }

    function isActionCell(td, headerLabel, isLastCell) {
        if (ACTION_RE.test(headerLabel)) return true;
        if (!isLastCell) return false;
        if (headerLabel === '' && td.querySelector('button, a.cc-btn, a.fl-iconbtn, form')) {
            return true;
        }
        return false;
    }

    function wrapCellChildren(td) {
        if (hasDirectValWrapper(td)) return;
        var valDiv = document.createElement('div');
        valDiv.className = 'fl-mob-val';
        while (td.firstChild) {
            valDiv.appendChild(td.firstChild);
        }
        td.appendChild(valDiv);
    }

    function enhanceRow(tr, headers, isFoot) {
        if (!tr || !tr.cells) return;
        var cells = tr.cells;
        if (!cells.length) return;

        // Single spanning empty-state row (e.g. <td colspan="8"><div class="fl-empty">...</div></td>)
        if (!isFoot && cells.length === 1 && ((cells[0].colSpan || 1) > 1 || cells[0].querySelector('.fl-empty'))) {
            tr.classList.add('fl-mob-empty-row');
            cells[0].classList.add('fl-mob-full-cell');
            tr.dataset.flMobRow = '1';
            return;
        }

        if (isFoot) {
            tr.classList.add('fl-mob-foot-row');
        }

        var logicalCol = 0;
        for (var i = 0; i < cells.length; i++) {
            var td = cells[i];
            var span = Math.max(1, td.colSpan || 1);
            if (td.tagName === 'TD' && td.dataset.flMobCell !== '1') {
                var lbl = headers[logicalCol] || '';
                var isLast = (i === cells.length - 1);

                if (isFoot && span > 1 && i === 0) {
                    td.classList.add('fl-mob-foot-heading');
                    wrapCellChildren(td);
                } else if (isFoot && String(td.textContent || '').trim() === '' && !td.querySelector('input, select, textarea, button, a')) {
                    td.classList.add('fl-mob-empty-cell');
                } else if (isCheckboxOnlyCell(td, lbl)) {
                    td.classList.add('fl-mob-check-cell');
                    td.setAttribute('data-label', 'เลือกรายการ');
                    wrapCellChildren(td);
                } else if (isActionCell(td, lbl, isLast)) {
                    td.classList.add('fl-mob-actions-cell');
                    if (lbl !== '') {
                        td.setAttribute('data-label', lbl);
                    }
                    wrapCellChildren(td);
                } else {
                    if (lbl !== '') {
                        td.setAttribute('data-label', lbl);
                    } else {
                        td.classList.add('fl-mob-nolabel-cell');
                    }
                    wrapCellChildren(td);
                }
                td.dataset.flMobCell = '1';
            }
            logicalCol += span;
        }
        tr.dataset.flMobRow = '1';
    }

    function enhanceTable(table) {
        if (shouldSkipTable(table)) return;

        isMutating = true;
        try {
            var headers = extractHeaderLabels(table);
            if (!headers.length) return;

            table.classList.add('fl-mob-cards');
            var wrap = table.closest('.fl-table-wrap');
            if (wrap) {
                wrap.classList.add('fl-mob-cards-wrap');
            }

            var bodies = table.tBodies;
            for (var b = 0; b < bodies.length; b++) {
                var bRows = bodies[b].rows;
                for (var r = 0; r < bRows.length; r++) {
                    enhanceRow(bRows[r], headers, false);
                }
            }

            if (table.tFoot && table.tFoot.rows) {
                var fRows = table.tFoot.rows;
                for (var f = 0; f < fRows.length; f++) {
                    enhanceRow(fRows[f], headers, true);
                }
            }
        } finally {
            isMutating = false;
        }
    }

    function scanAll(root) {
        if (!root) root = document;
        if (root.nodeType === 1) {
            if (root.tagName === 'TABLE') {
                enhanceTable(root);
                return;
            }
            var parentTable = root.closest ? root.closest('table.fl-table') : null;
            if (parentTable) {
                enhanceTable(parentTable);
                return;
            }
        }
        if (!root.querySelectorAll) return;
        var tables = root.querySelectorAll('table.fl-table');
        for (var i = 0; i < tables.length; i++) {
            enhanceTable(tables[i]);
        }
    }

    function init() {
        scanAll(document);
        if (typeof MutationObserver !== 'undefined' && document.body) {
            var obs = new MutationObserver(function (mutations) {
                if (isMutating) return;
                for (var i = 0; i < mutations.length; i++) {
                    var m = mutations[i];
                    if (m.target && m.target.classList && m.target.classList.contains('fl-mob-val')) {
                        continue;
                    }
                    var added = m.addedNodes;
                    for (var j = 0; j < added.length; j++) {
                        var node = added[j];
                        if (node && node.nodeType === 1) {
                            if (node.classList && node.classList.contains('fl-mob-val')) continue;
                            scanAll(node);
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

    window.FlResponsiveTables = {
        enhanceTable: enhanceTable,
        scan: scanAll
    };
})();
