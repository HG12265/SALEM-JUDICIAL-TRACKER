/**
 * JUDICIAL TRACK — Phase 03 Super Admin Console Interactions
 * Handles collapsible desktop/mobile sidebar, profile dropdown, confirmation modals,
 * dependent organisational dropdowns, expandable org tree, and password generator.
 */
(function () {
    'use strict';

    function initSidebar() {
        var shell = document.getElementById('admin-shell');
        var toggleBtn = document.getElementById('sidebar-toggle-btn');
        var mobileClose = document.getElementById('sidebar-mobile-close');
        var backdrop = document.getElementById('sidebar-backdrop');

        if (!shell || !toggleBtn) {
            return;
        }

        var mobileQuery = window.matchMedia('(max-width: 900px)');
        var storageKey = 'jt_admin_sidebar_collapsed';

        try {
            if (!mobileQuery.matches && window.localStorage.getItem(storageKey) === '1') {
                shell.classList.add('is-collapsed');
                toggleBtn.setAttribute('aria-expanded', 'false');
            }
        } catch (e) {
            // Ignore localStorage failures
        }

        function closeMobileSidebar() {
            shell.classList.remove('is-mobile-open');
            if (backdrop) {
                backdrop.hidden = true;
            }
            if (mobileQuery.matches) {
                toggleBtn.setAttribute('aria-expanded', 'false');
            }
        }

        function openMobileSidebar() {
            shell.classList.add('is-mobile-open');
            if (backdrop) {
                backdrop.hidden = false;
            }
            toggleBtn.setAttribute('aria-expanded', 'true');
        }

        toggleBtn.addEventListener('click', function () {
            if (mobileQuery.matches) {
                if (shell.classList.contains('is-mobile-open')) {
                    closeMobileSidebar();
                } else {
                    openMobileSidebar();
                }
            } else {
                var collapsed = shell.classList.toggle('is-collapsed');
                toggleBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
                try {
                    window.localStorage.setItem(storageKey, collapsed ? '1' : '0');
                } catch (e) {
                    // Ignore
                }
            }
        });

        if (mobileClose) {
            mobileClose.addEventListener('click', closeMobileSidebar);
        }
        if (backdrop) {
            backdrop.addEventListener('click', closeMobileSidebar);
        }

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && shell.classList.contains('is-mobile-open')) {
                closeMobileSidebar();
            }
        });

        if (typeof mobileQuery.addEventListener === 'function') {
            mobileQuery.addEventListener('change', function (e) {
                if (!e.matches) {
                    closeMobileSidebar();
                    toggleBtn.setAttribute('aria-expanded', shell.classList.contains('is-collapsed') ? 'false' : 'true');
                }
            });
        }
    }

    function initProfileMenu() {
        var menu = document.getElementById('profile-menu');
        var trigger = document.getElementById('profile-menu-trigger');
        var dropdown = document.getElementById('profile-menu-dropdown');

        if (!menu || !trigger || !dropdown) {
            return;
        }

        function closeMenu() {
            dropdown.hidden = true;
            trigger.setAttribute('aria-expanded', 'false');
        }

        trigger.addEventListener('click', function () {
            var willOpen = dropdown.hidden;
            dropdown.hidden = !willOpen;
            trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
        });

        document.addEventListener('click', function (event) {
            if (!dropdown.hidden && !menu.contains(event.target)) {
                closeMenu();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !dropdown.hidden) {
                closeMenu();
                trigger.focus();
            }
        });
    }

    function initConfirmDialogs() {
        var modal = document.getElementById('admin-confirm-modal');
        var messageEl = document.getElementById('admin-confirm-message');
        var titleEl = document.getElementById('admin-confirm-title');
        var acceptBtn = document.getElementById('admin-confirm-accept');

        if (!modal || !messageEl || !acceptBtn) {
            return;
        }

        var pendingForm = null;
        var cancelButtons = modal.querySelectorAll('[data-confirm-cancel]');

        function closeModal() {
            modal.hidden = true;
            pendingForm = null;
        }

        document.addEventListener('submit', function (event) {
            var form = event.target;
            if (!form || !form.getAttribute) {
                return;
            }
            var confirmMsg = form.getAttribute('data-confirm');
            if (!confirmMsg || form.getAttribute('data-confirmed') === '1') {
                return;
            }
            event.preventDefault();
            pendingForm = form;
            if (titleEl) {
                titleEl.textContent = form.getAttribute('data-confirm-title') || 'Confirm Administrative Action';
            }
            messageEl.textContent = confirmMsg;
            modal.hidden = false;
            acceptBtn.focus();
        });

        acceptBtn.addEventListener('click', function () {
            if (!pendingForm) {
                closeModal();
                return;
            }
            var targetForm = pendingForm;
            targetForm.setAttribute('data-confirmed', '1');
            closeModal();
            targetForm.submit();
        });

        cancelButtons.forEach(function (btn) {
            btn.addEventListener('click', closeModal);
        });

        modal.addEventListener('click', function (event) {
            if (event.target === modal) {
                closeModal();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && !modal.hidden) {
                closeModal();
            }
        });
    }

    function initOrgTree() {
        var trees = document.querySelectorAll('[data-org-tree]');
        trees.forEach(function (tree) {
            tree.addEventListener('click', function (event) {
                var toggle = event.target.closest('[data-tree-toggle]');
                if (!toggle) {
                    return;
                }
                var targetId = toggle.getAttribute('aria-controls');
                var container = targetId ? document.getElementById(targetId) : null;
                if (!container) {
                    return;
                }
                var expanded = toggle.getAttribute('aria-expanded') === 'true';
                toggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
                container.hidden = expanded;
            });

            var expandAllBtn = document.querySelector('[data-tree-expand-all]');
            var collapseAllBtn = document.querySelector('[data-tree-collapse-all]');

            if (expandAllBtn) {
                expandAllBtn.addEventListener('click', function () {
                    tree.querySelectorAll('[data-tree-toggle]').forEach(function (btn) {
                        var id = btn.getAttribute('aria-controls');
                        var child = id ? document.getElementById(id) : null;
                        btn.setAttribute('aria-expanded', 'true');
                        if (child) {
                            child.hidden = false;
                        }
                    });
                });
            }

            if (collapseAllBtn) {
                collapseAllBtn.addEventListener('click', function () {
                    tree.querySelectorAll('[data-tree-toggle]').forEach(function (btn) {
                        var isRoot = btn.getAttribute('data-tree-root') === '1';
                        var id = btn.getAttribute('aria-controls');
                        var child = id ? document.getElementById(id) : null;
                        btn.setAttribute('aria-expanded', isRoot ? 'true' : 'false');
                        if (child) {
                            child.hidden = !isRoot;
                        }
                    });
                });
            }
        });
    }

    function initSectionTypeToggle() {
        var typeSelect = document.querySelector('[data-section-type-select]');
        var stenoWrap = document.querySelector('[data-steno-field-wrap]');
        if (!typeSelect || !stenoWrap) {
            return;
        }
        function syncSteno() {
            var isSteno = typeSelect.value === 'STENO';
            stenoWrap.hidden = !isSteno;
            var select = stenoWrap.querySelector('select');
            if (select) {
                select.disabled = !isSteno;
                if (!isSteno) {
                    select.value = '';
                }
            }
        }
        typeSelect.addEventListener('change', syncSteno);
        syncSteno();
    }

    /**
     * Dependent dropdown controller for Work Tables and Staff Assignments/User Creation.
     */
    function initDependentOrgForms() {
        var forms = document.querySelectorAll('[data-org-cascade]');
        forms.forEach(function (form) {
            var sectionsData = [];
            var tablesData = [];
            var commonSectionId = form.getAttribute('data-common-section-id') || '';

            try {
                sectionsData = JSON.parse(form.getAttribute('data-sections-json') || '[]');
                tablesData = JSON.parse(form.getAttribute('data-tables-json') || '[]');
            } catch (e) {
                sectionsData = [];
                tablesData = [];
            }

            var mode = form.getAttribute('data-org-cascade'); // 'work-table' | 'assignment'
            var scopeSelect = form.querySelector('[data-org-scope]');
            var roleSelect = form.querySelector('[data-org-role]');
            var courtWrap = form.querySelector('[data-wrap-court]');
            var sectionWrap = form.querySelector('[data-wrap-section]');
            var tableWrap = form.querySelector('[data-wrap-table]');
            var courtSelect = form.querySelector('[data-org-court]');
            var sectionSelect = form.querySelector('[data-org-section]');
            var tableSelect = form.querySelector('[data-org-table]');

            function populateSections(selectedCourtId, keepCurrentValue) {
                if (!sectionSelect) {
                    return;
                }
                var current = keepCurrentValue ? sectionSelect.value : (sectionSelect.getAttribute('data-initial-value') || '');
                sectionSelect.removeAttribute('data-initial-value');

                sectionSelect.innerHTML = '';
                var placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = selectedCourtId ? '-- Select Section --' : '-- Select Court First --';
                sectionSelect.appendChild(placeholder);

                sectionsData.forEach(function (sec) {
                    if (String(sec.court_id) === String(selectedCourtId)) {
                        var opt = document.createElement('option');
                        opt.value = String(sec.id);
                        opt.textContent = sec.section_name + ' (' + sec.section_code + ')';
                        if (String(sec.id) === String(current)) {
                            opt.selected = true;
                        }
                        sectionSelect.appendChild(opt);
                    }
                });
            }

            function populateTables(selectedSectionId, keepCurrentValue) {
                if (!tableSelect) {
                    return;
                }
                var current = keepCurrentValue ? tableSelect.value : (tableSelect.getAttribute('data-initial-value') || '');
                tableSelect.removeAttribute('data-initial-value');

                tableSelect.innerHTML = '';
                var placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = selectedSectionId ? '-- Select Physical Work Table --' : '-- Select Section First --';
                tableSelect.appendChild(placeholder);

                tablesData.forEach(function (tbl) {
                    if (String(tbl.section_id) === String(selectedSectionId)) {
                        var opt = document.createElement('option');
                        opt.value = String(tbl.id);
                        opt.textContent = tbl.table_name + ' (' + tbl.table_code + ')';
                        if (String(tbl.id) === String(current)) {
                            opt.selected = true;
                        }
                        tableSelect.appendChild(opt);
                    }
                });
            }

            function syncWorkTableForm(isInitial) {
                if (!scopeSelect) {
                    return;
                }
                var isCommon = scopeSelect.value === 'common';
                if (courtWrap) {
                    courtWrap.hidden = isCommon;
                }
                if (sectionWrap) {
                    sectionWrap.hidden = isCommon;
                }
                if (courtSelect) {
                    courtSelect.disabled = isCommon;
                    courtSelect.required = !isCommon;
                    if (isCommon) {
                        courtSelect.value = '';
                    }
                }
                if (sectionSelect) {
                    sectionSelect.disabled = isCommon;
                    sectionSelect.required = !isCommon;
                    if (!isCommon && courtSelect) {
                        populateSections(courtSelect.value, !isInitial);
                    }
                }
            }

            function syncAssignmentForm(isInitial) {
                if (!roleSelect) {
                    return;
                }
                var role = roleSelect.value;
                var showCourt = role === 'COURT_ADMIN' || role === 'SECTION_STAFF' || role === 'TABLE_STAFF';
                var showSection = role === 'SECTION_STAFF' || role === 'TABLE_STAFF';
                var showTable = role === 'TABLE_STAFF' || role === 'COMMON_FILING_STAFF';

                if (courtWrap) {
                    courtWrap.hidden = !showCourt;
                }
                if (sectionWrap) {
                    sectionWrap.hidden = !showSection;
                }
                if (tableWrap) {
                    tableWrap.hidden = !showTable;
                }

                if (courtSelect) {
                    courtSelect.disabled = !showCourt;
                    courtSelect.required = showCourt;
                    if (!showCourt) {
                        courtSelect.value = '';
                    }
                }

                if (sectionSelect) {
                    sectionSelect.disabled = !showSection;
                    sectionSelect.required = showSection;
                    if (showSection && courtSelect) {
                        populateSections(courtSelect.value, !isInitial);
                    } else if (!showSection) {
                        sectionSelect.value = '';
                    }
                }

                if (tableSelect) {
                    tableSelect.disabled = !showTable;
                    tableSelect.required = role === 'TABLE_STAFF';
                    if (role === 'COMMON_FILING_STAFF') {
                        populateTables(commonSectionId, !isInitial);
                    } else if (role === 'TABLE_STAFF' && sectionSelect) {
                        populateTables(sectionSelect.value, !isInitial);
                    } else {
                        tableSelect.value = '';
                    }
                }
            }

            if (mode === 'work-table') {
                if (scopeSelect) {
                    scopeSelect.addEventListener('change', function () {
                        syncWorkTableForm(false);
                    });
                }
                if (courtSelect) {
                    courtSelect.addEventListener('change', function () {
                        populateSections(courtSelect.value, false);
                    });
                }
                syncWorkTableForm(true);
            } else if (mode === 'assignment') {
                if (roleSelect) {
                    roleSelect.addEventListener('change', function () {
                        syncAssignmentForm(false);
                    });
                }
                if (courtSelect) {
                    courtSelect.addEventListener('change', function () {
                        populateSections(courtSelect.value, false);
                        if (roleSelect && roleSelect.value === 'TABLE_STAFF' && sectionSelect) {
                            populateTables(sectionSelect.value, false);
                        }
                    });
                }
                if (sectionSelect) {
                    sectionSelect.addEventListener('change', function () {
                        if (roleSelect && roleSelect.value === 'TABLE_STAFF') {
                            populateTables(sectionSelect.value, false);
                        }
                    });
                }
                syncAssignmentForm(true);
            }
        });
    }

    function initPasswordHelpers() {
        document.querySelectorAll('[data-generate-password]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var targetId = btn.getAttribute('data-target');
                var input = targetId ? document.getElementById(targetId) : null;
                if (!input) {
                    return;
                }
                var upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
                var lower = 'abcdefghijkmnopqrstuvwxyz';
                var digits = '23456789';
                var special = '!@#$%^&*_-';
                var all = upper + lower + digits + special;

                function pick(str) {
                    var arr = new Uint32Array(1);
                    window.crypto.getRandomValues(arr);
                    return str.charAt(arr[0] % str.length);
                }

                var chars = [pick(upper), pick(lower), pick(digits), pick(special)];
                for (var i = 4; i < 14; i++) {
                    chars.push(pick(all));
                }
                for (var j = chars.length - 1; j > 0; j--) {
                    var r = new Uint32Array(1);
                    window.crypto.getRandomValues(r);
                    var k = r[0] % (j + 1);
                    var tmp = chars[j];
                    chars[j] = chars[k];
                    chars[k] = tmp;
                }
                input.type = 'text';
                input.value = chars.join('');
            });
        });

        document.querySelectorAll('[data-copy-target]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var targetId = btn.getAttribute('data-copy-target');
                var el = targetId ? document.getElementById(targetId) : null;
                if (!el || !navigator.clipboard) {
                    return;
                }
                var text = el.textContent || el.value || '';
                navigator.clipboard.writeText(text).then(function () {
                    var orig = btn.textContent;
                    btn.textContent = 'Copied';
                    window.setTimeout(function () {
                        btn.textContent = orig;
                    }, 1600);
                }).catch(function () {});
            });
        });
    }

    function initCaseRegistrationForm() {
        var form = document.getElementById('case-register-form');
        if (!form) {
            return;
        }

        var container = document.getElementById('party-rows-container');
        var addBtn = document.getElementById('add-party-row-btn');
        var typeSelect = document.getElementById('reg-case-type');
        var hintEl = document.getElementById('reg-temp-policy-hint');
        var policies = {};

        try {
            policies = JSON.parse(form.getAttribute('data-type-policies') || '{}');
        } catch (e) {
            policies = {};
        }

        function updateRemoveButtons() {
            if (!container) {
                return;
            }
            var rows = container.querySelectorAll('[data-party-row]');
            rows.forEach(function (row, idx) {
                var btn = row.querySelector('[data-remove-party-row]');
                if (btn) {
                    btn.disabled = rows.length <= 1 && idx === 0;
                }
            });
        }

        if (addBtn && container) {
            addBtn.addEventListener('click', function () {
                var row = document.createElement('div');
                row.className = 'party-row';
                row.setAttribute('data-party-row', '');

                var g1 = document.createElement('div');
                g1.className = 'form-group';
                var l1 = document.createElement('label');
                l1.className = 'form-label';
                l1.textContent = 'Party Role *';
                var i1 = document.createElement('input');
                i1.name = 'party_role[]';
                i1.type = 'text';
                i1.className = 'form-control';
                i1.maxLength = 60;
                i1.required = true;
                i1.placeholder = 'e.g. Co-Respondent';
                g1.appendChild(l1);
                g1.appendChild(i1);

                var g2 = document.createElement('div');
                g2.className = 'form-group';
                g2.style.flex = '2 1 260px';
                var l2 = document.createElement('label');
                l2.className = 'form-label';
                l2.textContent = 'Party Name *';
                var i2 = document.createElement('input');
                i2.name = 'party_name[]';
                i2.type = 'text';
                i2.className = 'form-control';
                i2.maxLength = 200;
                i2.required = true;
                i2.placeholder = 'Full name or institutional party title';
                g2.appendChild(l2);
                g2.appendChild(i2);

                var act = document.createElement('div');
                act.className = 'party-row__actions';
                var rem = document.createElement('button');
                rem.type = 'button';
                rem.className = 'btn btn--outline btn--xs';
                rem.setAttribute('data-remove-party-row', '');
                rem.textContent = 'Remove';
                act.appendChild(rem);

                row.appendChild(g1);
                row.appendChild(g2);
                row.appendChild(act);
                container.appendChild(row);
                updateRemoveButtons();
            });

            container.addEventListener('click', function (event) {
                var btn = event.target.closest('[data-remove-party-row]');
                if (!btn || btn.disabled) {
                    return;
                }
                var row = btn.closest('[data-party-row]');
                if (row && container.querySelectorAll('[data-party-row]').length > 1) {
                    row.remove();
                    updateRemoveButtons();
                }
            });
            updateRemoveButtons();
        }

        if (typeSelect && hintEl) {
            typeSelect.addEventListener('change', function () {
                var pol = policies[typeSelect.value];
                if (!pol) {
                    return;
                }
                if (pol.mode === 'MANUAL_ENTRY') {
                    hintEl.textContent = 'Policy: Authorised manual temporary reference entry required.';
                } else {
                    hintEl.textContent = 'Policy: Auto-generated transactionally (' + (pol.prefix || 'TMP') + '/YYYY/000001 — development sequence). Leave blank.';
                }
            });
        }
    }

    function initBatchDocumentRows() {
        var selectAll = document.getElementById('select-all-docs');
        if (selectAll) {
            selectAll.addEventListener('change', function () {
                document.querySelectorAll('.doc-select-cb').forEach(function (cb) {
                    cb.checked = selectAll.checked;
                });
            });
        }

        var container = document.getElementById('batch-doc-rows');
        var addBtn = document.getElementById('add-batch-doc-row-btn');
        if (!container || !addBtn) {
            return;
        }

        addBtn.addEventListener('click', function () {
            var firstRow = container.querySelector('[data-batch-doc-row]');
            if (!firstRow) {
                return;
            }
            var clone = firstRow.cloneNode(true);
            clone.querySelectorAll('input').forEach(function (inp) {
                if (inp.type === 'number') {
                    inp.value = '1';
                } else if (inp.type !== 'hidden') {
                    inp.value = '';
                }
            });
            clone.querySelectorAll('select').forEach(function (sel) {
                sel.selectedIndex = 0;
            });
            container.appendChild(clone);
        });

        container.addEventListener('click', function (event) {
            var rem = event.target.closest('[data-remove-batch-doc]');
            if (!rem) {
                return;
            }
            var row = rem.closest('[data-batch-doc-row]');
            if (row && container.querySelectorAll('[data-batch-doc-row]').length > 1) {
                row.remove();
            }
        });
    }

    function init() {
        initSidebar();
        initProfileMenu();
        initConfirmDialogs();
        initOrgTree();
        initSectionTypeToggle();
        initDependentOrgForms();
        initPasswordHelpers();
        initCaseRegistrationForm();
        initBatchDocumentRows();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
