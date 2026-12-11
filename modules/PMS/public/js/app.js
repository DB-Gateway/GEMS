document.addEventListener('DOMContentLoaded', () => {
    // Share password visibility controls across forms and authorization dialogs.
    const passwordControls = new WeakMap();
    const passwordSelector = 'input[type="password"], input[data-password-input]';
    let passwordId = 0;

    const syncPasswordControl = (input) => {
        const toggle = passwordControls.get(input);
        if (!toggle) return;
        const visible = input.type === 'text';
        const label = input.labels?.[0]?.textContent.replace(/\*/g, '').trim().toLowerCase() || 'password';
        toggle.setAttribute('aria-label', `${visible ? 'Hide' : 'Show'} ${label}`);
        toggle.setAttribute('title', `${visible ? 'Hide' : 'Show'} ${label}`);
        toggle.setAttribute('aria-pressed', String(visible));
        toggle.disabled = input.disabled;
        toggle.querySelector('.password-eye--show').hidden = visible;
        toggle.querySelector('.password-eye--hide').hidden = !visible;
    };
    const maskPasswords = (root) => {
        root.querySelectorAll(passwordSelector).forEach((input) => {
            if (input.type !== 'password') input.type = 'password';
            syncPasswordControl(input);
        });
    };
    const enhancePassword = (input) => {
        if (!input.isConnected || passwordControls.has(input)) return;
        // Revealing a password must never make it eligible for saved form drafts.
        input.setAttribute('data-password-input', '');
        input.setAttribute('data-no-draft', '');
        if (!input.id) {
            let id;
            do { id = `pms-password-${++passwordId}`; } while (document.getElementById(id));
            input.id = id;
        }

        let wrapper = input.parentElement;
        if (!wrapper.matches('.login-field, .password-field')) {
            const focused = document.activeElement === input;
            wrapper = document.createElement('div');
            wrapper.className = 'password-field';
            input.before(wrapper);
            wrapper.append(input);
            if (focused) input.focus({ preventScroll: true });
        }
        let toggle = wrapper.querySelector('[data-password-toggle]');
        if (!toggle) {
            toggle = document.createElement('button');
            toggle.className = 'password-toggle';
            toggle.type = 'button';
            toggle.setAttribute('data-password-toggle', '');
            toggle.innerHTML = '<svg class="password-eye password-eye--show" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M2.5 12s3.5-5 9.5-5 9.5 5 9.5 5-3.5 5-9.5 5-9.5-5-9.5-5Z"/><circle cx="12" cy="12" r="2.5"/></svg>'
                + '<svg class="password-eye password-eye--hide" viewBox="0 0 24 24" aria-hidden="true" focusable="false" hidden><path d="m4 4 16 16M10.6 7.1A11 11 0 0 1 12 7c6 0 9.5 5 9.5 5a15 15 0 0 1-3 3.2M7.2 8.5A15 15 0 0 0 2.5 12s3.5 5 9.5 5c.9 0 1.8-.1 2.6-.3M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>';
            wrapper.append(toggle);
        }
        toggle.setAttribute('aria-controls', input.id);
        passwordControls.set(input, toggle);
        syncPasswordControl(input);
        toggle.addEventListener('click', () => {
            if (input.disabled) return;
            input.type = input.type === 'password' ? 'text' : 'password';
            syncPasswordControl(input);
        });
    };
    const enhancePasswords = (root) => {
        if (root.matches?.(passwordSelector)) enhancePassword(root);
        root.querySelectorAll(passwordSelector).forEach(enhancePassword);
    };
    enhancePasswords(document);
    new MutationObserver((records) => {
        records.forEach((record) => {
            if (record.type === 'childList') {
                record.addedNodes.forEach((node) => {
                    if (node.nodeType === Node.ELEMENT_NODE) enhancePasswords(node);
                });
            } else if (['hidden', 'style', 'open'].includes(record.attributeName)) {
                // Each opening/closing of a password dialog starts masked again.
                maskPasswords(record.target);
            } else if (record.target.matches(passwordSelector)) {
                enhancePassword(record.target);
                syncPasswordControl(record.target);
            }
        });
    }).observe(document.body, {
        childList: true, subtree: true, attributes: true,
        attributeFilter: ['type', 'disabled', 'hidden', 'style', 'open'],
    });
    document.addEventListener('reset', (event) => maskPasswords(event.target));
    window.addEventListener('pageshow', () => maskPasswords(document));

    const profileToggle = document.querySelector('[data-profile-toggle]');
    const profileMenu = document.querySelector('[data-profile-menu]');

    profileToggle?.addEventListener('click', (event) => {
        event.stopPropagation();
        const open = profileMenu.classList.toggle('open');
        profileToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    });

    document.addEventListener('click', (event) => {
        if (profileMenu && !profileMenu.contains(event.target)) {
            profileMenu.classList.remove('open');
            profileToggle?.setAttribute('aria-expanded', 'false');
        }
    });

    // Responsive Sidebar Controller (Desktop toggle & Mobile off-canvas drawer)
    const sidebar = document.querySelector('#sidebar');
    const SIDEBAR_STORAGE_KEY = 'pms_sidebar_collapsed';
    const isMobileBreakpoint = () => window.innerWidth <= 780;

    const updateToggleState = (isCollapsed) => {
        document.querySelectorAll('[data-sidebar-toggle]').forEach((toggle) => {
            const isOpen = isMobileBreakpoint()
                ? document.body.classList.contains('sidebar-mobile-open')
                : !isCollapsed;
            const label = isMobileBreakpoint()
                ? (isOpen ? 'Close sidebar' : 'Open sidebar')
                : (isCollapsed ? 'Expand sidebar' : 'Collapse sidebar');
            toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            toggle.setAttribute('aria-label', label);
            toggle.setAttribute('title', label);
            toggle.setAttribute('aria-controls', 'sidebar');
        });
    };

    const initSidebarState = () => {
        if (!isMobileBreakpoint()) {
            const shouldCollapse = localStorage.getItem(SIDEBAR_STORAGE_KEY) === '1';
            document.body.classList.toggle('sidebar-collapsed', shouldCollapse);
            document.documentElement.classList.toggle('sidebar-collapsed', shouldCollapse);
            updateToggleState(shouldCollapse);
        } else {
            document.body.classList.remove('sidebar-collapsed');
            document.documentElement.classList.remove('sidebar-collapsed');
            updateToggleState(false);
        }
    };

    const toggleSidebar = () => {
        if (isMobileBreakpoint()) {
            const isOpening = !document.body.classList.contains('sidebar-mobile-open');
            document.body.classList.toggle('sidebar-mobile-open', isOpening);
            sidebar?.classList.toggle('open', isOpening);
            updateToggleState(false);
        } else {
            const isCollapsed = !document.body.classList.contains('sidebar-collapsed');
            document.body.classList.toggle('sidebar-collapsed', isCollapsed);
            document.documentElement.classList.toggle('sidebar-collapsed', isCollapsed);
            try {
                localStorage.setItem(SIDEBAR_STORAGE_KEY, isCollapsed ? '1' : '0');
            } catch (e) {}
            updateToggleState(isCollapsed);
        }
    };

    const closeMobileSidebar = () => {
        if (isMobileBreakpoint() && document.body.classList.contains('sidebar-mobile-open')) {
            document.body.classList.remove('sidebar-mobile-open');
            sidebar?.classList.remove('open');
            updateToggleState(false);
        }
    };

    document.querySelectorAll('[data-sidebar-toggle]').forEach((toggle) => {
        toggle.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            toggleSidebar();
        });
    });

    // Close mobile drawer when clicking navigation links on mobile
    sidebar?.querySelectorAll('.nav-link, .logout-link').forEach((link) => {
        link.addEventListener('click', () => {
            if (isMobileBreakpoint()) {
                closeMobileSidebar();
            }
        });
    });

    // Close mobile drawer when Escape key is pressed
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            closeMobileSidebar();
        }
    });

    // Handle responsive window resize
    let sidebarResizeTimer;
    window.addEventListener('resize', () => {
        clearTimeout(sidebarResizeTimer);
        sidebarResizeTimer = setTimeout(() => {
            initSidebarState();
            if (!isMobileBreakpoint()) {
                document.body.classList.remove('sidebar-mobile-open');
                sidebar?.classList.remove('open');
            }
        }, 120);
    });

    initSidebarState();

    document.querySelectorAll('[data-file-input]').forEach((fileInput) => {
        if (document.querySelector('script[src*="attachment-preview.js"]')) return;
        const fileLabel = fileInput.closest('.file-drop')?.querySelector('[data-file-label]');
        const fileList = fileInput.closest('.form-field')?.querySelector('[data-file-list]');
        const maxFiles = Number(fileInput.dataset.maxFiles || 5);
        const emptyLabel = fileLabel?.textContent || 'Choose files';
        fileInput.addEventListener('change', () => {
            const files = Array.from(fileInput.files || []);
            const count = files.length;
            if (fileLabel) {
                fileLabel.textContent = count ? `${count} file${count === 1 ? '' : 's'} selected` : emptyLabel;
            }
            if (fileList) {
                fileList.replaceChildren();
                files.forEach((file) => {
                    const size = file.size >= 1048576
                        ? `${(file.size / 1048576).toFixed(1)} MB`
                        : `${Math.max(1, Math.round(file.size / 1024))} KB`;
                    const item = document.createElement('li');
                    const name = document.createElement('span');
                    const fileSize = document.createElement('small');
                    name.textContent = file.name;
                    fileSize.textContent = size;
                    item.append(name, fileSize);
                    fileList.append(item);
                });
            }
        });
    });

    document.querySelectorAll('[data-representative-group]').forEach((group) => {
        const list = group.querySelector('[data-representative-list]');
        const addButton = group.querySelector('[data-add-representative]');
        const maximum = Number(group.dataset.maxRepresentatives || 10);
        const inputName = group.dataset.inputName;
        const inputId = group.dataset.inputId || 'representative';

        const updateRepresentativeControls = () => {
            const rows = Array.from(list?.querySelectorAll('[data-representative-row]') || []);
            rows.forEach((row, index) => {
                const input = row.querySelector('input');
                const removeButton = row.querySelector('[data-remove-representative]');
                if (input) input.id = `${inputId}_${index + 1}`;
                if (removeButton) removeButton.disabled = rows.length === 1;
            });
            if (addButton) addButton.disabled = rows.length >= maximum;
        };

        addButton?.addEventListener('click', () => {
            const rowCount = list?.querySelectorAll('[data-representative-row]').length || 0;
            if (!list || !inputName || rowCount >= maximum) return;

            const row = document.createElement('div');
            row.className = 'representative-row';
            row.dataset.representativeRow = '';

            const input = document.createElement('input');
            input.type = 'text';
            input.name = inputName;
            input.placeholder = 'Enter representative name';
            input.maxLength = 255;
            input.required = true;
            input.pattern = '.*\\S+.*';
            input.title = 'Please enter a representative name.';

            const removeButton = document.createElement('button');
            removeButton.className = 'representative-remove';
            removeButton.type = 'button';
            removeButton.dataset.removeRepresentative = '';
            removeButton.setAttribute('aria-label', 'Remove representative');
            removeButton.textContent = 'Remove';

            row.append(input, removeButton);
            list.append(row);
            updateRepresentativeControls();
            input.focus();
        });

        list?.addEventListener('click', (event) => {
            const removeButton = event.target.closest('[data-remove-representative]');
            const rows = list.querySelectorAll('[data-representative-row]');
            if (!removeButton || rows.length === 1) return;
            removeButton.closest('[data-representative-row]')?.remove();
            updateRepresentativeControls();
        });

        updateRepresentativeControls();
    });

    const requestType = document.querySelector('#request_type');
    const remarkSuggestion = document.querySelector('[data-remark-suggestion]');
    const remarkText = document.querySelector('[data-remark-text]');
    const requestDescription = document.querySelector('[data-request-description]');

    const updateRemarkSuggestion = () => {
        const suggestion = requestType?.selectedOptions[0]?.dataset.suggestion || '';
        if (remarkSuggestion && remarkText) {
            remarkSuggestion.hidden = !suggestion;
            remarkText.textContent = suggestion;
        }
    };

    requestType?.addEventListener('change', updateRemarkSuggestion);
    updateRemarkSuggestion();

    const priority = document.querySelector('#priority');
    const priorityHelp = document.querySelector('[data-priority-help]');
    const updatePriorityHelp = () => {
        if (!priorityHelp) return;
        priorityHelp.textContent = priority?.value === 'urgent'
            ? 'Urgent is for immediate operational disruption, productivity impact, or safety risk.'
            : 'Regular requests may be scheduled accordingly.';
    };
    priority?.addEventListener('change', updatePriorityHelp);
    updatePriorityHelp();

    // =========================================================================
    // Universal Button Loading & Double-Click / Double-Submission Prevention
    // =========================================================================
    let lastClickedSubmitButton = null;

    document.addEventListener('click', (event) => {
        const btn = event.target.closest('button, input[type="submit"]');
        if (btn) {
            lastClickedSubmitButton = btn;
        }
    }, true);

    const getButtonLoadingText = (btn) => {
        if (btn.dataset.loadingText) {
            return btn.dataset.loadingText;
        }

        const text = (btn.innerText || btn.textContent || '').trim().replace(/\s+/g, ' ');
        const lower = text.toLowerCase();

        if (lower === 'submit request' || lower === 'submit requests') return 'Submitting Request…';
        if (lower.startsWith('submit') && lower.includes('schedule')) return 'Submitting Schedule…';
        if (lower === 'sign in' || lower === 'log in') return 'Signing in…';
        if (lower === 'sign out' || lower === 'log out') return 'Signing out…';
        if (lower.startsWith('change password')) return 'Changing Password…';
        if (lower.startsWith('reset password')) return 'Resetting Password…';
        if (lower.startsWith('reset all request') || lower.startsWith('reset request')) return 'Resetting Requests…';
        if (lower === 'save profile') return 'Saving Profile…';
        if (lower === 'save schedule') return 'Saving Schedule…';
        if (lower === 'save changes' || lower === 'save') return 'Saving…';
        if (lower.startsWith('save')) return text.replace(/^Save/i, 'Saving') + '…';
        if (lower === 'inspection completed') return 'Completing Inspection…';
        if (lower === 'work completed') return 'Completing Work Order…';
        if (lower === 'service report completed') return 'Completing Service Report…';
        if (lower.includes('confirm inspection schedule')) return 'Confirming Schedule…';
        if (lower.includes('confirm work schedule')) return 'Confirming Schedule…';
        if (lower === 'confirm' || lower === 'confirming') return 'Confirming…';
        if (lower === 'continue') return 'Continuing…';
        if (lower === 'assign') return 'Assigning…';
        if (lower === 'proceed') return 'Proceeding…';
        if (lower.includes('undo assigned')) return 'Undoing Assigned…';
        if (lower.startsWith('undo')) return text.replace(/^Undo/i, 'Undoing') + '…';
        if (lower.includes('delete')) return 'Deleting…';
        if (lower.includes('import')) return 'Importing…';
        if (lower.includes('export')) return 'Exporting…';
        if (lower === 'filter') return 'Filtering…';
        if (lower === 'search') return 'Searching…';
        if (lower.includes('download pdf')) return 'Generating PDF…';

        if (/^submit/i.test(text)) return text.replace(/^submit/i, 'Submitting') + '…';
        if (/^update/i.test(text)) return text.replace(/^update/i, 'Updating') + '…';
        if (/^create/i.test(text)) return text.replace(/^create/i, 'Creating') + '…';
        if (/^add/i.test(text)) return text.replace(/^add/i, 'Adding') + '…';
        if (/ing$/i.test(text)) return text + '…';

        if (text.length > 0 && text.length <= 25) {
            return text + '…';
        }

        return 'Please wait…';
    };

    const restoreButtonState = (btn) => {
        if (!btn) return;
        btn.disabled = false;
        btn.classList.remove('is-submitting');
        if (btn.dataset.originalHtml) {
            btn.innerHTML = btn.dataset.originalHtml;
            delete btn.dataset.originalHtml;
        }
    };

    const applyButtonLoading = (btn) => {
        if (!btn || btn.disabled || btn.classList.contains('is-submitting')) return;
        if (!btn.dataset.originalHtml) {
            btn.dataset.originalHtml = btn.innerHTML;
        }
        const loadingText = getButtonLoadingText(btn);
        btn.disabled = true;
        btn.classList.add('is-submitting');
        btn.innerHTML = `<span class="btn-spinner" aria-hidden="true"></span><span>${loadingText}</span>`;
    };

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;

        // Exempt forms that manage their own specialized AJAX submission cycle
        if (form.id === 'pmConfirmationForm') {
            return;
        }

        // Prevent double submit if already in-flight
        if (form.dataset.submitting === 'true') {
            event.preventDefault();
            event.stopPropagation();
            return false;
        }

        // Check HTML5 validity
        if (form.checkValidity && !form.checkValidity()) {
            return;
        }

        // Do not lock forms that are intercepted to open confirmation modals
        const isModalTrigger = form.matches('[data-pm-confirm-form]')
            || (form.matches('[data-admin-password-form]') && !form.querySelector('[data-admin-password-field]')?.value)
            || (form.matches('[data-delete-user]') && form.dataset.confirmed !== 'true');

        if (isModalTrigger || event.defaultPrevented) {
            return;
        }

        // Find the submit button
        const submitBtn = event.submitter
            || (lastClickedSubmitButton && form.contains(lastClickedSubmitButton) ? lastClickedSubmitButton : null)
            || form.querySelector('#submit-request-btn, [data-submit-btn], button[type="submit"], input[type="submit"], .sign-in-button, button.button-primary, button:not([type="button"]):not([type="reset"])');

        if (submitBtn) {
            if (submitBtn.disabled || submitBtn.classList.contains('is-submitting')) {
                event.preventDefault();
                event.stopPropagation();
                return false;
            }

            form.dataset.submitting = 'true';
            applyButtonLoading(submitBtn);

            const cancelOrSecondary = form.querySelectorAll('.form-actions a.button, .form-actions a.button-light, a.button-light, button[type="button"], button:not([type="submit"]):not(.is-submitting)');
            cancelOrSecondary.forEach((el) => {
                el.style.pointerEvents = 'none';
                el.style.opacity = '0.6';
            });
        }
    });

    const clearActionPasswords = () => {
        document.querySelectorAll('[data-admin-password-field], #adminPasswordInput').forEach((field) => {
            field.value = '';
        });
    };
    window.addEventListener('pagehide', clearActionPasswords);
    window.addEventListener('pageshow', clearActionPasswords);

    window.addEventListener('pageshow', (event) => {
        document.querySelectorAll('form[data-submitting="true"]').forEach((form) => {
            form.dataset.submitting = 'false';
        });

        document.querySelectorAll('.is-submitting').forEach((btn) => {
            restoreButtonState(btn);
        });

        document.querySelectorAll('a.button, a.button-light, button').forEach((el) => {
            el.style.pointerEvents = '';
            el.style.opacity = '';
        });
    });

    const resetForm = document.querySelector('[data-reset-form]');
    const resetConfirmation = document.querySelector('[data-reset-confirmation]');
    const resetButton = document.querySelector('[data-reset-button]');

    const updateResetButton = () => {
        if (resetButton && resetConfirmation) {
            resetButton.disabled = resetConfirmation.value !== 'RESET REQUESTS';
        }
    };

    resetConfirmation?.addEventListener('input', updateResetButton);
    updateResetButton();

    resetForm?.addEventListener('submit', (event) => {
        if (resetConfirmation?.value !== 'RESET REQUESTS') {
            event.preventDefault();
        }
    });

    document.querySelectorAll('[data-date-period-selector]').forEach((selector) => {
        const form = selector.closest('form');
        const controls = Array.from(form?.querySelectorAll('[data-date-period-control]') || []);

        const syncDatePeriod = () => {
            const selectedPeriod = selector.value;

            controls.forEach((control) => {
                const isSelected = control.dataset.datePeriodControl === selectedPeriod;
                control.hidden = !isSelected;
                control.setAttribute('aria-hidden', isSelected ? 'false' : 'true');

                control.querySelectorAll('[data-date-period-input]').forEach((input) => {
                    input.disabled = !isSelected;
                });
            });

            selector.closest('.rfg-field')?.classList.toggle('is-active', Boolean(selectedPeriod));
        };

        selector.addEventListener('change', syncDatePeriod);
        syncDatePeriod();
    });

    // Universal Cascading Dependent Dropdowns for Branch, Area, and Brand
    document.querySelectorAll('[data-cascading-filter-form]').forEach((form) => {
        const matrixEl = form.querySelector('[data-cascading-matrix]') || form.closest('section, main, body')?.querySelector('[data-cascading-matrix]');
        if (!matrixEl) return;

        let matrix = [];
        try {
            matrix = JSON.parse(matrixEl.textContent || '[]');
        } catch (e) {
            console.error('Failed to parse cascading matrix data', e);
            return;
        }

        const branchSelect = form.querySelector('[data-cascading="branch"]') || form.querySelector('select[name="branch"], select[name="city"]');
        const areaSelect = form.querySelector('[data-cascading="combined-area"]') || form.querySelector('[data-cascading="area"]') || form.querySelector('select[name="area"]');
        const brandSelect = form.querySelector('[data-cascading="brand"]') || form.querySelector('select[name="brand"]');

        if (!branchSelect && !areaSelect && !brandSelect) return;

        const isCombinedArea = !!form.querySelector('[data-cascading="combined-area"]') || (!branchSelect && !!areaSelect);

        if (isCombinedArea) {
            const populateCombinedArea = (selectEl, availableRows, currentVal) => {
                if (!selectEl) return;
                const frag = document.createDocumentFragment();

                const defaultOpt = document.createElement('option');
                defaultOpt.value = '';
                defaultOpt.textContent = selectEl.dataset.defaultLabel || 'All Areas';
                frag.appendChild(defaultOpt);

                const areasMap = {};
                availableRows.forEach((row) => {
                    const area = row.area;
                    const city = row.city || row.branch;
                    if (!area) return;
                    if (!areasMap[area]) {
                        areasMap[area] = new Set();
                    }
                    if (city) {
                        areasMap[area].add(city);
                    }
                });

                const sortedAreas = Object.keys(areasMap).sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));
                let hasCurrentVal = false;

                sortedAreas.forEach((area) => {
                    const optgroup = document.createElement('optgroup');
                    optgroup.label = area;

                    const areaOpt = document.createElement('option');
                    areaOpt.value = area;
                    areaOpt.textContent = area + ' (All)';
                    if (area === currentVal) {
                        areaOpt.selected = true;
                        hasCurrentVal = true;
                    }
                    optgroup.appendChild(areaOpt);

                    const sortedCities = Array.from(areasMap[area]).sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));
                    sortedCities.forEach((city) => {
                        const opt = document.createElement('option');
                        const combinedVal = city + ' - ' + area;
                        opt.value = combinedVal;
                        opt.textContent = combinedVal;
                        if (combinedVal === currentVal) {
                            opt.selected = true;
                            hasCurrentVal = true;
                        }
                        optgroup.appendChild(opt);
                    });

                    frag.appendChild(optgroup);
                });

                selectEl.innerHTML = '';
                selectEl.appendChild(frag);

                if (currentVal && !hasCurrentVal) {
                    selectEl.value = '';
                } else {
                    selectEl.value = currentVal;
                }
            };

            const populateBrands = (selectEl, validBrands, currentVal) => {
                if (!selectEl) return;
                const frag = document.createDocumentFragment();

                const defaultOpt = document.createElement('option');
                defaultOpt.value = '';
                defaultOpt.textContent = selectEl.dataset.defaultLabel || 'All Dealers';
                frag.appendChild(defaultOpt);

                let hasCurrentVal = false;
                validBrands.forEach((brand) => {
                    const opt = document.createElement('option');
                    opt.value = brand;
                    opt.textContent = brand;
                    if (brand === currentVal) {
                        opt.selected = true;
                        hasCurrentVal = true;
                    }
                    frag.appendChild(opt);
                });

                selectEl.innerHTML = '';
                selectEl.appendChild(frag);

                if (currentVal && !hasCurrentVal) {
                    selectEl.value = '';
                } else {
                    selectEl.value = currentVal;
                }
            };

            const syncCombinedDropdowns = (changedField) => {
                let areaVal = areaSelect ? areaSelect.value : '';
                let brandVal = brandSelect ? brandSelect.value : '';

                let selectedCity = '';
                let selectedArea = '';
                if (areaVal.includes(' - ')) {
                    const parts = areaVal.split(' - ');
                    selectedCity = parts[0].trim();
                    selectedArea = parts[1].trim();
                } else if (areaVal) {
                    selectedArea = areaVal.trim();
                }

                const hiddenCity = form.querySelector('input[type="hidden"][name="city"]');
                if (hiddenCity) {
                    hiddenCity.value = selectedCity;
                }

                if (changedField === 'brand') {
                    if (brandVal && (selectedArea || selectedCity)) {
                        const valid = matrix.some((row) => {
                            const matchBrand = row.brand === brandVal;
                            const matchArea = !selectedArea || row.area === selectedArea;
                            const matchCity = !selectedCity || (row.city || row.branch) === selectedCity;
                            return matchBrand && matchArea && matchCity;
                        });
                        if (!valid) {
                            areaVal = '';
                            selectedCity = '';
                            selectedArea = '';
                            if (areaSelect) areaSelect.value = '';
                        }
                    }
                } else if (changedField === 'area') {
                    if (brandVal && (selectedArea || selectedCity)) {
                        const valid = matrix.some((row) => {
                            const matchBrand = row.brand === brandVal;
                            const matchArea = !selectedArea || row.area === selectedArea;
                            const matchCity = !selectedCity || (row.city || row.branch) === selectedCity;
                            return matchBrand && matchArea && matchCity;
                        });
                        if (!valid) {
                            brandVal = '';
                            if (brandSelect) brandSelect.value = '';
                        }
                    }
                }

                const rowsForArea = brandVal
                    ? matrix.filter((row) => row.brand === brandVal)
                    : matrix;
                populateCombinedArea(areaSelect, rowsForArea, areaVal);

                const availableBrands = {};
                matrix.forEach((row) => {
                    const matchArea = !selectedArea || row.area === selectedArea;
                    const matchCity = !selectedCity || (row.city || row.branch) === selectedCity;
                    if (matchArea && matchCity && row.brand) {
                        availableBrands[row.brand] = true;
                    }
                });
                const sortedBrands = Object.keys(availableBrands).sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));
                populateBrands(brandSelect, sortedBrands, brandVal);
            };

            areaSelect?.addEventListener('change', () => syncCombinedDropdowns('area'));
            brandSelect?.addEventListener('change', () => syncCombinedDropdowns('brand'));

            syncCombinedDropdowns(null);
            return;
        }

        const populateSelect = (selectEl, validOptions, defaultLabel) => {
            if (!selectEl) return;
            const currentVal = selectEl.value;
            const frag = document.createDocumentFragment();

            const defaultOpt = document.createElement('option');
            defaultOpt.value = '';
            defaultOpt.textContent = defaultLabel || selectEl.dataset.defaultLabel || 'All';
            frag.appendChild(defaultOpt);

            validOptions.forEach((optVal) => {
                const opt = document.createElement('option');
                opt.value = optVal;
                opt.textContent = optVal;
                if (optVal === currentVal) {
                    opt.selected = true;
                }
                frag.appendChild(opt);
            });

            selectEl.innerHTML = '';
            selectEl.appendChild(frag);

            if (currentVal && !validOptions.includes(currentVal)) {
                selectEl.value = '';
            } else {
                selectEl.value = currentVal;
            }
        };

        const syncDropdowns = (changedField) => {
            let branchVal = branchSelect ? branchSelect.value : '';
            let areaVal = areaSelect ? areaSelect.value : '';
            let brandVal = brandSelect ? brandSelect.value : '';

            // Verify compatibility with changed dropdown
            if (changedField === 'branch') {
                if (branchVal && areaVal) {
                    const areaValid = matrix.some((row) => (row.city || row.branch) === branchVal && row.area === areaVal);
                    if (!areaValid) {
                        areaVal = '';
                        if (areaSelect) areaSelect.value = '';
                    }
                }
                if (branchVal && brandVal) {
                    const brandValid = matrix.some((row) => (row.city || row.branch) === branchVal && row.brand === brandVal);
                    if (!brandValid) {
                        brandVal = '';
                        if (brandSelect) brandSelect.value = '';
                    }
                }
            } else if (changedField === 'area') {
                if (areaVal && branchVal) {
                    const branchValid = matrix.some((row) => row.area === areaVal && (row.city || row.branch) === branchVal);
                    if (!branchValid) {
                        branchVal = '';
                        if (branchSelect) branchSelect.value = '';
                    }
                }
                if (areaVal && brandVal) {
                    const brandValid = matrix.some((row) => row.area === areaVal && row.brand === brandVal);
                    if (!brandValid) {
                        brandVal = '';
                        if (brandSelect) brandSelect.value = '';
                    }
                }
            } else if (changedField === 'brand') {
                if (brandVal && branchVal) {
                    const branchValid = matrix.some((row) => row.brand === brandVal && (row.city || row.branch) === branchVal);
                    if (!branchValid) {
                        branchVal = '';
                        if (branchSelect) branchSelect.value = '';
                    }
                }
                if (brandVal && areaVal) {
                    const areaValid = matrix.some((row) => row.brand === brandVal && row.area === areaVal);
                    if (!areaValid) {
                        areaVal = '';
                        if (areaSelect) areaSelect.value = '';
                    }
                }
            }

            branchVal = branchSelect ? branchSelect.value : '';
            areaVal = areaSelect ? areaSelect.value : '';
            brandVal = brandSelect ? brandSelect.value : '';

            const availableBranches = {};
            const availableAreas = {};
            const availableBrands = {};

            matrix.forEach((row) => {
                const rowBranch = row.city || row.branch;
                const matchBranch = !branchVal || rowBranch === branchVal;
                const matchArea = !areaVal || row.area === areaVal;
                const matchBrand = !brandVal || row.brand === brandVal;

                if (matchArea && matchBrand && rowBranch) {
                    availableBranches[rowBranch] = true;
                }
                if (matchBranch && matchBrand && row.area) {
                    availableAreas[row.area] = true;
                }
                if (matchBranch && matchArea && row.brand) {
                    availableBrands[row.brand] = true;
                }
            });

            const sortedBranches = Object.keys(availableBranches).sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));
            const sortedAreas = Object.keys(availableAreas).sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));
            const sortedBrands = Object.keys(availableBrands).sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));

            if (branchSelect) populateSelect(branchSelect, sortedBranches, branchSelect.dataset.defaultLabel || 'All branches');
            if (areaSelect) populateSelect(areaSelect, sortedAreas, areaSelect.dataset.defaultLabel || 'All areas');
            if (brandSelect) populateSelect(brandSelect, sortedBrands, brandSelect.dataset.defaultLabel || 'All brands');
        };

        branchSelect?.addEventListener('change', () => syncDropdowns('branch'));
        areaSelect?.addEventListener('change', () => syncDropdowns('area'));
        brandSelect?.addEventListener('change', () => syncDropdowns('brand'));

        syncDropdowns(null);
    });

    // Quick Filtering via Dashboard Stats (Reports & Requests pages)
    const quickFilterForm = document.querySelector('#report-filter-form') || document.querySelector('#requests-filter-form');
    if (quickFilterForm) {
        document.querySelectorAll('[data-report-quick-filter]').forEach((btn) => {
            btn.addEventListener('click', (event) => {
                if (event.ctrlKey || event.metaKey || event.button === 1) return;
                if (quickFilterForm.dataset.submitting === 'true') return;

                event.preventDefault();

                const targetStage = btn.dataset.quickStage ?? '';
                const targetStatus = btn.dataset.quickStatus ?? '';
                const targetAckType = btn.dataset.quickAckType ?? '';
                const isCurrentlyActive = btn.dataset.isActive === '1';

                const isReports = quickFilterForm.id === 'report-filter-form';
                const stageSelect = quickFilterForm.querySelector('#stage') || quickFilterForm.querySelector('#request-filter-stage') || quickFilterForm.querySelector('[name="stage"]');
                const statusSelect = quickFilterForm.querySelector('#status') || quickFilterForm.querySelector('#request-filter-status') || quickFilterForm.querySelector('[name="status"]');
                const ackTypeSelect = quickFilterForm.querySelector('#ack_type') || quickFilterForm.querySelector('#request-filter-ack-type') || quickFilterForm.querySelector('[name="ack_type"]');

                if (isCurrentlyActive) {
                    if (stageSelect) stageSelect.value = '';
                    if (statusSelect) statusSelect.value = isReports ? 'all' : '';
                    if (ackTypeSelect) ackTypeSelect.value = '';
                } else {
                    if (ackTypeSelect) ackTypeSelect.value = targetAckType;
                    if (!isReports && targetStatus === 'not_acknowledged') {
                        if (stageSelect) stageSelect.value = 'not_acknowledged';
                        if (statusSelect) statusSelect.value = '';
                    } else {
                        if (stageSelect) stageSelect.value = targetStage;
                        if (statusSelect) statusSelect.value = (targetStatus === 'all' && !isReports) ? '' : targetStatus;
                    }
                }

                stageSelect?.closest('.rfg-field, .filter-field')?.classList.toggle('is-active', Boolean(stageSelect?.value && stageSelect?.value !== 'all'));
                statusSelect?.closest('.rfg-field, .filter-field')?.classList.toggle('is-active', Boolean(statusSelect?.value && statusSelect?.value !== 'all'));

                if (quickFilterForm.requestSubmit) {
                    quickFilterForm.requestSubmit();
                } else {
                    quickFilterForm.submit();
                }
            });
        });

        const clearQuickFilterBtn = document.querySelector('[data-clear-quick-filter]');
        clearQuickFilterBtn?.addEventListener('click', (event) => {
            if (event.ctrlKey || event.metaKey || event.button === 1) return;
            if (quickFilterForm.dataset.submitting === 'true') return;
            event.preventDefault();

            const isReports = quickFilterForm.id === 'report-filter-form';
            const stageSelect = quickFilterForm.querySelector('#stage') || quickFilterForm.querySelector('#request-filter-stage') || quickFilterForm.querySelector('[name="stage"]');
            const statusSelect = quickFilterForm.querySelector('#status') || quickFilterForm.querySelector('#request-filter-status') || quickFilterForm.querySelector('[name="status"]');
            const ackTypeSelect = quickFilterForm.querySelector('#ack_type') || quickFilterForm.querySelector('#request-filter-ack-type') || quickFilterForm.querySelector('[name="ack_type"]');

            if (stageSelect) stageSelect.value = '';
            if (statusSelect) statusSelect.value = isReports ? 'all' : '';
            if (ackTypeSelect) ackTypeSelect.value = '';

            if (quickFilterForm.requestSubmit) {
                quickFilterForm.requestSubmit();
            } else {
                quickFilterForm.submit();
            }
        });

        const stageSelect = quickFilterForm.querySelector('#stage') || quickFilterForm.querySelector('#request-filter-stage');
        const statusSelect = quickFilterForm.querySelector('#status') || quickFilterForm.querySelector('#request-filter-status');

        stageSelect?.addEventListener('change', () => {
            stageSelect.closest('.rfg-field, .filter-field')?.classList.toggle('is-active', Boolean(stageSelect.value && stageSelect.value !== 'all'));
        });

        statusSelect?.addEventListener('change', () => {
            statusSelect.closest('.rfg-field, .filter-field')?.classList.toggle('is-active', Boolean(statusSelect.value && statusSelect.value !== 'all'));
        });
    }

    // Dynamic active state toggling for all filter-bar fields (Requests, Dealers)
    document.querySelectorAll('.filter-bar .filter-field').forEach((field) => {
        const control = field.querySelector('input, select');
        if (!control) return;

        const updateActive = () => {
            const val = control.value?.trim() ?? '';
            const isActive = val !== '' && val !== 'all';
            field.classList.toggle('is-active', isActive);

            const form = field.closest('form');
            if (form) {
                const resetBtn = form.querySelector('a.button-light');
                if (resetBtn) {
                    const anyActive = Array.from(form.querySelectorAll('.filter-field.is-active')).length > 0;
                    resetBtn.classList.toggle('has-active', anyActive);
                }
            }
        };

        control.addEventListener('change', updateActive);
        control.addEventListener('input', updateActive);
    });

    // Dynamic active state toggling for all report-filter-grid fields
    document.querySelectorAll('.report-filter-grid .rfg-field').forEach((field) => {
        const control = field.querySelector('input, select');
        if (!control) return;

        const updateActive = () => {
            const val = control.value?.trim() ?? '';
            const isActive = val !== '' && val !== 'all';
            field.classList.toggle('is-active', isActive);
        };

        control.addEventListener('change', updateActive);
        control.addEventListener('input', updateActive);
    });
});
