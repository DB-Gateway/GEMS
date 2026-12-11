

(() => {
    const form = document.getElementById('rfpForm');
    const master = document.getElementById('masterCheckbox');
    let boxes = [];
    const isRegistration = true;
    const currentRequestType = 'LTO Registration Fees';
    const requestTypeLabel = 'Registration RFP';
    let currentAreaRate = JSON.parse('{\u0022area\u0022:\u0022NCR\u0022,\u0022average_sales\u0022:849,\u0022lto_fee\u0022:0,\u0022pnp_fee\u0022:200,\u0022misc_fee\u0022:150,\u0022remarks\u0022:\u0022150 per unit c\\\/o Liaison (not a regular employee)\u0022,\u0022payee\u0022:\u0022LTO NCR Department\u0022,\u0022liaison\u0022:\u0022AUGUSTO CEASAR CRUZ\u0022,\u0022payment_channel\u0022:\u0022LTO Cashier (over the counter) \\u0026 UNIONBANK\u0022,\u0022total\u0022:350}');
    const initialShortPayments = [];
    const initialAccountRows = [];
    let seriesManuallyEdited = true;
    let fromDepartmentManuallyEdited = true;
    let shortPaymentCounter = 0;
    const csrfToken = 'XEaVug1XTxjK2c5uUP85usethZXOw9OyOwhbbQb8';

    const cleanText = value => String(value ?? '').replace(/\bLTMS\b/gi, '').replace(/\s+/g, ' ').trim();
    const setPreviewRfpNumber = text => {
        const el1 = document.getElementById('previewRfpNumber');
        if (el1) el1.textContent = text;
        const el2 = document.getElementById('previewRfpNumberPage2');
        if (el2) el2.textContent = text;
    };

    const formatPreviewDate = isoDate => {
        if (!isoDate || !/^\d{4}-\d{2}-\d{2}$/.test(isoDate)) return 'â€”';
        const [year, month, day] = isoDate.split('-').map(Number);
        const dateObj = new Date(year, month - 1, day);
        if (Number.isNaN(dateObj.getTime())) return isoDate;
        const monthName = dateObj.toLocaleDateString('en-US', { month: 'long' });
        return `${monthName} ${String(day).padStart(2, '0')} ${year}`;
    };

    const numberWords = number => {
        const ones = ['zero','one','two','three','four','five','six','seven','eight','nine','ten','eleven','twelve','thirteen','fourteen','fifteen','sixteen','seventeen','eighteen','nineteen'];
        const tens = ['', '', 'twenty','thirty','forty','fifty','sixty','seventy','eighty','ninety'];
        if (number < 20) return ones[number];
        if (number < 100) return tens[Math.floor(number / 10)] + (number % 10 ? ' ' + ones[number % 10] : '');
        if (number < 1000) return ones[Math.floor(number / 100)] + ' hundred' + (number % 100 ? ' ' + numberWords(number % 100) : '');
        for (const [value, label] of [[1e12,'trillion'],[1e9,'billion'],[1e6,'million'],[1000,'thousand']]) {
            if (number >= value) return numberWords(Math.floor(number / value)) + ' ' + label + (number % value ? ' ' + numberWords(number % value) : '');
        }
    };

    const formatScheduleDate = isoDate => {
        if (!isoDate || !/^\d{4}-\d{2}-\d{2}$/.test(isoDate)) return '';
        const [year, month, day] = isoDate.split('-');
        return `${month}.${day}.${year}`;
    };

    const formatScheduleBatch = isoDate => {
        let monthName = 'OCTOBER';
        let dayNum = '';
        if (isoDate && /^\d{4}-\d{2}-\d{2}$/.test(isoDate)) {
            const [year, month, day] = isoDate.split('-').map(Number);
            const d = new Date(year, month - 1, day);
            monthName = d.toLocaleDateString('en-US', { month: 'long' }).toUpperCase();
            dayNum = String(day);
        }
        return `${monthName} BATCH ${dayNum}`.trim();
    };

    function splitAmountWords(text) {
        if (!text || text.includes('ZERO PESOS AND 00/100') || text.includes('ZERO AND 00/100')) {
            return ['ZERO PESOS', '', '00/100 PESOS ONLY'];
        }
        const clean = text.trim();
        const match = clean.match(/^(.*?)(?:\s+AND\s+)?(\d{1,2}\/100\s+PESOS\s+ONLY)$/i);
        let mainWords = clean;
        let line3 = '00/100 PESOS ONLY';
        if (match) {
            mainWords = match[1].trim();
            line3 = match[2].trim();
        }
        const words = mainWords.split(/\s+/);
        let line1 = '';
        let line2 = '';
        if (words.length <= 4) {
            line1 = mainWords;
            line2 = '';
        } else {
            const mid = Math.ceil(words.length / 2);
            line1 = words.slice(0, mid).join(' ');
            line2 = words.slice(mid).join(' ');
        }
        return [line1, line2, line3];
    }

    let accountRowCount = 0;
    function createAccountRow(data = {}) {
        const tbody = document.getElementById('previewAccountsBody');
        if (!tbody) return;
        const idx = accountRowCount++;
        const tr = document.createElement('tr');
        tr.className = 'rfp-account-row';
        tr.dataset.rowIndex = idx;

        tr.innerHTML = `
            <td style="border-right:1px solid #444;border-bottom:1px solid #444;padding:2px 4px;">
                <input type="text" name="accounts[${idx}][account_no]" class="rfp-account-input account-no-field" form="rfpForm" value="" placeholder="">
            </td>
            <td style="border-right:1px solid #444;border-bottom:1px solid #444;padding:2px 4px;">
                <input type="text" name="accounts[${idx}][description]" class="rfp-account-input account-desc-field" form="rfpForm" value="" placeholder="">
            </td>
            <td style="border-bottom:1px solid #444;padding:2px 4px;">
                <div style="display:flex;align-items:center;gap:3px;">
                    <input type="text" name="accounts[${idx}][amount]" class="rfp-account-input text-right account-amount-field" form="rfpForm" value="" placeholder="">
                    <button type="button" class="no-print sp-row-del-btn" title="Remove row" style="display:${idx >= 6 ? 'inline-block' : 'none'};background:none;border:none;color:#94a3b8;cursor:pointer;font-size:14px;padding:0 2px;line-height:1;">&times;</button>
                </div>
            </td>
        `;

        tbody.appendChild(tr);
        tr.querySelector('.account-no-field').value = data.account_no ?? '';
        tr.querySelector('.account-desc-field').value = data.description ?? '';
        tr.querySelector('.account-amount-field').value = data.amount ?? '';

        const amountInput = tr.querySelector('.account-amount-field');
        if (amountInput) {
            if (data.amount !== undefined) amountInput.dataset.manualOverride = 'true';
            amountInput.addEventListener('input', () => {
                amountInput.dataset.manualOverride = 'true';
            });
        }

        const delBtn = tr.querySelector('.sp-row-del-btn');
        if (delBtn) {
            delBtn.addEventListener('click', () => {
                tr.remove();
            });
        }
    }

    function initAccountRows() {
        const tbody = document.getElementById('previewAccountsBody');
        if (!tbody) return;
        tbody.innerHTML = '';
        accountRowCount = 0;
        const savedRows = Array.isArray(initialAccountRows) ? initialAccountRows : Object.values(initialAccountRows || {});
        for (let i = 0; i < Math.max(6, savedRows.length); i++) {
            createAccountRow(savedRows[i] || {});
        }
    }

    function syncPrimaryAccountAmount(amount) {
        const amountInput = document.querySelector('#previewAccountsBody .account-amount-field');
        if (!amountInput || amountInput.dataset.manualOverride === 'true') return;
        amountInput.value = amount;
    }

    function renderVehicleSchedule(checked) {
        const page2 = document.getElementById('previewPage2');
        const schedBody = document.getElementById('previewScheduleBody');
        if (!page2 || !schedBody) return;

        if (!checked || checked.length === 0) {
            page2.style.display = 'none';
            schedBody.innerHTML = '';
            return;
        }

        page2.style.display = 'block';
        schedBody.innerHTML = '';

        const dateVal = document.getElementById('requestedDate')?.value;
        const schedDate = document.getElementById('previewScheduleDate');
        if (schedDate) schedDate.textContent = formatScheduleDate(dateVal);
        const schedBatch = document.getElementById('previewScheduleBatch');
        if (schedBatch) schedBatch.textContent = formatScheduleBatch(dateVal);

        let totalSum = 0;
        checked.forEach((box, idx) => {
            const amt = Number(box.dataset.amount || 0);
            totalSum += amt;
            const amtFmt = amt.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td style="padding:3px 5px;border:1px solid #666;text-align:center;">${idx + 1}</td>
                <td style="padding:3px 5px;border:1px solid #666;">${box.dataset.branch || ''}</td>
                <td style="padding:3px 5px;border:1px solid #666;"><strong>${box.dataset.customer || ''}</strong></td>
                <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-weight:bold;">${box.dataset.cs || ''}</td>
                <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-size:10px;">${box.dataset.engine || ''}</td>
                <td style="padding:3px 5px;border:1px solid #666;font-family:monospace;font-size:10px;">${box.dataset.chassis || ''}</td>
                <td style="padding:3px 5px;border:1px solid #666;">${box.dataset.model || ''}</td>
                <td style="padding:3px 5px;border:1px solid #666;text-align:right;">${amtFmt}</td>
                <td style="padding:3px 5px;border:1px solid #666;text-align:right;">${amtFmt}</td>
            `;
            schedBody.appendChild(tr);
        });

        const vehicleTotal = totalSum;
        const vehicleNumeric = vehicleTotal.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
        const subLto = document.getElementById('previewScheduleSubtotalLto');
        if (subLto) subLto.textContent = vehicleNumeric;
        const subTot = document.getElementById('previewScheduleSubtotalTotal');
        if (subTot) subTot.textContent = vehicleNumeric;

        const selectedPayee = document.getElementById('checkPayTo')?.value;
        const isRehistro = selectedPayee === 'REHISTRO PH';
        const liaisonRow = document.getElementById('previewScheduleLiaisonRow');
        const liaisonNameSpan = document.getElementById('previewScheduleLiaisonName');
        const sumTot = document.getElementById('previewScheduleSummaryTotal');

        const overallTotal = vehicleTotal;
        const overallNumeric = overallTotal.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});

        if (isRehistro) {
            if (liaisonRow) liaisonRow.style.display = 'none';
        } else {
            if (liaisonRow) {
                liaisonRow.style.display = 'flex';
                let displayOfficer = selectedPayee || '';
                if (selectedPayee === 'Others') {
                    const customOther = document.getElementById('liaisonOfficerOtherInput')?.value?.trim();
                    displayOfficer = customOther || 'Others';
                }
                if (liaisonNameSpan) liaisonNameSpan.textContent = cleanText(displayOfficer);
            }
        }
        if (sumTot) sumTot.textContent = overallNumeric;
    }

    function syncPreviewFields() {
        const selectedBranches = [...new Set(boxes.filter(box => box.checked).map(box => cleanText(box.dataset.branch)).filter(Boolean))];
        const branchInput = document.getElementById('branchName');
        if (branchInput) branchInput.value = selectedBranches.join(', ');
        for (const [inputId, previewId] of [['branchName', 'previewBranch'], ['fromRegionSelect', 'previewArea'], ['toDepartment', 'previewTo']]) {
            const output = document.getElementById(previewId);
            if (output) output.textContent = (document.getElementById(inputId)?.value || '').toUpperCase();
        }
        document.querySelectorAll('[data-rfp-summary]').forEach(output => {
            const input = document.getElementById(output.dataset.rfpSummary);
            let value = input?.value || '';
            if (input?.id === 'checkPayTo' && value === 'Others') value = document.getElementById('liaisonOfficerOtherInput')?.value || 'Others';
            output.textContent = value || '\u2014';
        });
        const dateVal = document.getElementById('requestedDate')?.value;
        const previewDate = document.getElementById('previewDate');
        if (previewDate) {
            previewDate.textContent = formatPreviewDate(dateVal).toUpperCase();
        }

        const seriesVal = document.getElementById('seriesCode')?.value;
        const previewSeries = document.getElementById('previewSeriesCode');
        if (previewSeries) {
            previewSeries.textContent = seriesVal ? seriesVal.toUpperCase() : 'ASSIGNED AUTOMATICALLY ON SAVE';
        }

        const fromVal = document.getElementById('fromDepartment')?.value;
        const previewFrom = document.getElementById('previewFrom');
        if (previewFrom) {
            previewFrom.textContent = fromVal ? fromVal.toUpperCase() : '';
        }

        const selectedPayee = document.getElementById('checkPayTo')?.value;
        const payeeVal = selectedPayee === 'Others' ? document.getElementById('liaisonOfficerOtherInput')?.value.trim() : selectedPayee;
        const previewPayee = document.getElementById('previewPayee');
        if (previewPayee) {
            previewPayee.textContent = payeeVal ? payeeVal.toUpperCase() : 'LAND TRANSPORATION OFFICE';
        }

        const brandVal = cleanText(document.getElementById('brandSelect')?.value) || 'HONDA';
        const checkedCount = boxes.filter(b => b.checked).length;
        const reUnits = document.getElementById('previewReUnits');
        if (reUnits) {
            reUnits.textContent = `${checkedCount} UNITS ${brandVal.toUpperCase()}`;
        }

        const schedDate = document.getElementById('previewScheduleDate');
        if (schedDate) schedDate.textContent = formatScheduleDate(dateVal);
        const schedBatch = document.getElementById('previewScheduleBatch');
        if (schedBatch) schedBatch.textContent = formatScheduleBatch(dateVal);
    }

    function getSelectableUnits() {
        return boxes.map(box => ({
            id: box.value,
            branch: box.dataset.branch || '',
            cs: box.dataset.cs || '',
            engine: box.dataset.engine || '',
            chassis: box.dataset.chassis || '',
            model: box.dataset.model || '',
            customer: box.dataset.customer || '',
            plate: box.dataset.plate || '',
            plateEnding: box.dataset.plateEnding !== undefined ? box.dataset.plateEnding : '',
            amount: Number(box.dataset.amount) || 0,
            lto: Number(box.dataset.lto) || 0,
            checked: box.checked,
            disabled: box.disabled
        }));
    }

    function buildUnitOptionsHtml(selectedId = null) {
        const units = getSelectableUnits();
        if (units.length === 0) {
            return '<option value="">No units available</option>';
        }
        let html = '<option value="">-- Apply to request / select unit --</option>';
        units.forEach(u => {
            const isSel = String(u.id) === String(selectedId) ? 'selected' : '';
            const endingLabel = u.plateEnding !== '' ? ` (Ending: ${u.plateEnding})` : '';
            const plateLabel = u.plate ? ` [${u.plate}]` : '';
            html += `<option value="${u.id}" data-cs="${u.cs}" data-model="${u.model}" data-plate-ending="${u.plateEnding}" data-amount="${u.amount}" data-lto="${u.lto}" ${isSel}>${u.cs} Â· ${u.model}${plateLabel}${endingLabel}</option>`;
        });
        return html;
    }

    function refreshAllCardUnits() {
        document.querySelectorAll('#shortPaymentItemsList .sp-item-card').forEach(card => {
            const unitSelect = card.querySelector('.sp-unit-select');
            if (unitSelect) {
                const currentVal = unitSelect.value;
                unitSelect.innerHTML = buildUnitOptionsHtml(currentVal);
                if (currentVal) unitSelect.value = currentVal;
            }
        });
    }

    function updatePercentageCalculation(card) {
        const pctInput = card.querySelector('.sp-percentage-input');
        const amountInput = card.querySelector('.sp-amount-input');
        const descInput = card.querySelector('.sp-desc-input');
        const calcTag = card.querySelector('.sp-calc-tag');
        const calcDetails = card.querySelector('.sp-calc-details');
        const unitSelect = card.querySelector('.sp-unit-select');

        const rawVal = pctInput.value.replace(/[^0-9.]/g, '');
        const pct = parseFloat(rawVal) || 0;
        let baseTotal = Number(currentAreaRate?.total) || 0;
        let csText = '';
        if (unitSelect && unitSelect.value) {
            const opt = unitSelect.options[unitSelect.selectedIndex];
            if (opt) {
                if (opt.dataset.cs) {
                    csText = ' - CS ' + opt.dataset.cs;
                }
                if (Number(opt.dataset.amount) > 0) {
                    baseTotal = Number(opt.dataset.amount);
                }
            }
        } else {
            const checkedBoxes = boxes.filter(b => b.checked);
            if (checkedBoxes.length === 1 && Number(checkedBoxes[0].dataset.amount) > 0) {
                baseTotal = Number(checkedBoxes[0].dataset.amount);
            }
        }
        const calcAmount = Math.round((pct / 100) * baseTotal * 100) / 100;

        if (pct > 0) {
            calcTag.style.display = 'inline-block';
            calcDetails.textContent = `${pct}% of â‚±${baseTotal.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2})} = â‚±${calcAmount.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2})}`;
            amountInput.value = calcAmount.toFixed(2);
            if (!descInput.dataset.userEdited || descInput.value.startsWith('pay ') || descInput.value.startsWith('Plate Ending')) {
                descInput.value = `pay ${pct}% of registration fee${csText}`;
            }
        } else {
            calcTag.style.display = 'none';
            calcDetails.textContent = '';
            if (rawVal === '') {
                amountInput.value = '';
            }
        }
    }

    function updatePlateEndingCalculation(card) {
        const ruleSelect = card.querySelector('.sp-plate-ending-select');
        const amountInput = card.querySelector('.sp-amount-input');
        const descInput = card.querySelector('.sp-desc-input');
        const unitSelect = card.querySelector('.sp-unit-select');

        let csText = '';
        let unitEnding = null;
        if (unitSelect && unitSelect.value) {
            const opt = unitSelect.options[unitSelect.selectedIndex];
            if (opt) {
                if (opt.dataset.cs) csText = ' - CS ' + opt.dataset.cs;
                if (opt.dataset.plateEnding !== undefined && opt.dataset.plateEnding !== '') {
                    unitEnding = parseInt(opt.dataset.plateEnding, 10);
                }
            }
        }

        if (unitEnding !== null && !card.dataset.ruleManuallyChanged) {
            if (unitEnding === 7 || unitEnding === 8) {
                ruleSelect.value = 'plate ending 8k pesos for 7 and 8';
            } else {
                ruleSelect.value = 'plate ending 5k pesos for 1 to 6, 9 and 0';
            }
        }

        const selectedRule = ruleSelect.value;
        const is8k = selectedRule.includes('8k') || selectedRule.includes('7 and 8');
        const amount = is8k ? 8000.00 : 5000.00;

        amountInput.value = amount.toFixed(2);
        if (!descInput.dataset.userEdited || descInput.value.startsWith('Plate Ending') || descInput.value.startsWith('pay ')) {
            descInput.value = `Plate Ending (${selectedRule})${csText}`;
        }
    }

    function createShortPaymentRow(initial = {}) {
        const list = document.getElementById('shortPaymentItemsList');
        if (!list) return;

        const emptyNotice = list.querySelector('.sp-empty-notice');
        if (emptyNotice) emptyNotice.remove();

        const cardIdx = shortPaymentCounter++;
        const card = document.createElement('div');
        card.className = 'sp-item-card';
        card.dataset.cardIndex = cardIdx;

        const checkedBoxes = boxes.filter(b => b.checked);
        let defaultUnitId = initial.lto_record_id || (checkedBoxes.length === 1 ? checkedBoxes[0].value : (boxes.length === 1 ? boxes[0].value : ''));

        card.innerHTML = `
            <div class="sp-field">
                <label>Unit / Vehicle</label>
                <select name="short_payments[${cardIdx}][lto_record_id]" class="form-control sp-unit-select">
                    ${buildUnitOptionsHtml(defaultUnitId)}
                </select>
            </div>
            <div class="sp-field">
                <label>Item Name / Reason <span style="color:#ef4444">*</span></label>
                <select name="short_payments[${cardIdx}][item_name]" class="form-control sp-item-name-select" required>
                    <option value="">Select reason...</option>
                    <option value="Plate Ending" ${initial.item_name === 'Plate Ending' ? 'selected' : ''}>Plate Ending</option>
                    <option value="Additional Registration Percentage" ${initial.item_name === 'Additional Registration Percentage' ? 'selected' : ''}>Additional Registration Percentage</option>
                </select>
            </div>
            <div class="sp-field sp-config-col">
                <div class="sp-plate-ending-group" style="${initial.item_name === 'Plate Ending' ? '' : 'display:none'}">
                    <label>Plate Ending Rule <span style="color:#ef4444">*</span></label>
                    <select name="short_payments[${cardIdx}][plate_ending_rule]" class="form-control sp-plate-ending-select">
                        <option value="plate ending 5k pesos for 1 to 6, 9 and 0" ${initial.plate_ending_rule === 'plate ending 5k pesos for 1 to 6, 9 and 0' ? 'selected' : ''}>plate ending 5k pesos for 1 to 6, 9 and 0</option>
                        <option value="plate ending 8k pesos for 7 and 8" ${initial.plate_ending_rule === 'plate ending 8k pesos for 7 and 8' ? 'selected' : ''}>plate ending 8k pesos for 7 and 8</option>
                    </select>
                </div>
                <div class="sp-percentage-group" style="${initial.item_name === 'Additional Registration Percentage' ? '' : 'display:none'}">
                    <label>Registration Fee % <span style="color:#ef4444">*</span></label>
                    <div class="sp-pct-wrapper">
                        <input type="text" name="short_payments[${cardIdx}][percentage]" class="form-control sp-percentage-input" placeholder="e.g. 25" style="width:90px" value="${initial.percentage || ''}">
                        <span style="font-weight:700;color:#64748b">%</span>
                    </div>
                    <div class="sp-calc-tag" style="display:none">Calculation: <span class="sp-calc-details"></span></div>
                </div>
                <div class="sp-placeholder-group" style="${initial.item_name ? 'display:none' : ''}">
                    <label>&nbsp;</label>
                    <span style="font-size:12px;color:#94a3b8">Select reason to configure</span>
                </div>
            </div>
            <div class="sp-field">
                <label>Amount (â‚±) <span style="color:#ef4444">*</span></label>
                <input type="number" step="0.01" min="0.01" max="99999999.99" name="short_payments[${cardIdx}][amount]" class="form-control sp-amount-input" placeholder="0.00" value="${initial.amount || ''}" required>
            </div>
            <div class="sp-field" style="display:flex;align-items:flex-end">
                <button type="button" class="sp-remove-btn" title="Remove short payment item">&times;</button>
            </div>
            <div class="sp-desc-row">
                <div class="sp-field">
                    <label>Account Description / Particulars on Receipt <span style="color:#ef4444">*</span></label>
                    <input type="text" name="short_payments[${cardIdx}][item_description]" class="form-control sp-desc-input" maxlength="255" placeholder="Item description / particulars" value="${initial.item_description || ''}" required>
                </div>
            </div>
        `;

        list.appendChild(card);

        const itemSelect = card.querySelector('.sp-item-name-select');
        const plateGroup = card.querySelector('.sp-plate-ending-group');
        const pctGroup = card.querySelector('.sp-percentage-group');
        const placeholderGroup = card.querySelector('.sp-placeholder-group');
        const unitSelect = card.querySelector('.sp-unit-select');
        const ruleSelect = card.querySelector('.sp-plate-ending-select');
        const pctInput = card.querySelector('.sp-percentage-input');
        const amountInput = card.querySelector('.sp-amount-input');
        const descInput = card.querySelector('.sp-desc-input');
        const removeBtn = card.querySelector('.sp-remove-btn');

        if (initial.item_description) {
            descInput.dataset.userEdited = 'true';
        }

        if (defaultUnitId) {
            const targetBox = boxes.find(b => String(b.value) === String(defaultUnitId));
            if (targetBox && !targetBox.checked) {
                targetBox.checked = true;
            }
        }

        itemSelect.addEventListener('change', () => {
            const val = itemSelect.value;
            if (val === 'Plate Ending') {
                plateGroup.style.display = 'block';
                pctGroup.style.display = 'none';
                placeholderGroup.style.display = 'none';
                updatePlateEndingCalculation(card);
            } else if (val === 'Additional Registration Percentage') {
                plateGroup.style.display = 'none';
                pctGroup.style.display = 'block';
                placeholderGroup.style.display = 'none';
                if (!pctInput.value) {
                    pctInput.value = '25';
                }
                updatePercentageCalculation(card);
                pctInput.focus();
            } else {
                plateGroup.style.display = 'none';
                pctGroup.style.display = 'none';
                placeholderGroup.style.display = 'block';
                amountInput.value = '';
                descInput.value = '';
            }
            recalc();
        });

        unitSelect.addEventListener('change', () => {
            const uId = unitSelect.value;
            if (uId) {
                const targetBox = boxes.find(b => String(b.value) === String(uId));
                if (targetBox && !targetBox.checked) {
                    targetBox.checked = true;
                }
            }
            if (itemSelect.value === 'Plate Ending') {
                updatePlateEndingCalculation(card);
            } else if (itemSelect.value === 'Additional Registration Percentage') {
                updatePercentageCalculation(card);
            }
            recalc();
        });

        ruleSelect.addEventListener('change', () => {
            card.dataset.ruleManuallyChanged = 'true';
            updatePlateEndingCalculation(card);
            recalc();
        });

        pctInput.addEventListener('input', () => {
            updatePercentageCalculation(card);
            recalc();
        });

        amountInput.addEventListener('input', recalc);
        descInput.addEventListener('input', () => {
            descInput.dataset.userEdited = 'true';
            recalc();
        });

        removeBtn.addEventListener('click', () => {
            card.remove();
            if (list.querySelectorAll('.sp-item-card').length === 0) {
                list.innerHTML = '<div class="sp-empty-notice">No short payment items added yet. Click "+ Add new short payment" to add plate ending or percentage fees.</div>';
            }
            recalc();
        });

        if (initial.item_name === 'Plate Ending') {
            updatePlateEndingCalculation(card);
        } else if (initial.item_name === 'Additional Registration Percentage') {
            updatePercentageCalculation(card);
        }

        recalc();
    }

    function applyProcessingChannelFees() {
        const applies = document.getElementById('checkPayTo')?.value === 'REHISTRO PH';
        const chip = document.getElementById('rateCardConvenienceCharge');
        if (chip) chip.style.display = applies ? '' : 'none';
        document.querySelectorAll('.unit-checkbox').forEach(box => {
            const baseCents = Math.round(Number(box.dataset.baseAmount) * 100);
            const presetConvenienceCents = Math.round(Number(box.dataset.baseConvenience) * 100);
            const convenienceCents = applies ? presetConvenienceCents : 0;
            const amountCents = baseCents - presetConvenienceCents + convenienceCents;
            box.dataset.convenience = (convenienceCents / 100).toFixed(2);
            box.dataset.amount = (amountCents / 100).toFixed(2);
            const convenienceText = (convenienceCents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            box.dataset.description = box.dataset.description.replace(/(; Convenience )[\d,]+(?:\.\d+)?/, (_, prefix) => prefix + convenienceText);
            box.closest('tr')?.querySelectorAll('[data-unit-fee-amount]').forEach(cell => {
                cell.textContent = 'â‚±' + (amountCents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
            });
        });
    }

    function updateRateCardSummary(checked) {
        const fields = {lto: 'Lto', pnp: 'Pnp', misc: 'Misc', convenience: 'Convenience', service: 'Service'};
        const formatMoney = cents => 'â‚±' + (cents / 100).toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
        const totalEl = document.getElementById('rateCardTotal');
        const labelEl = document.getElementById('rateCardTotalLabel');
        const perUnitEl = document.getElementById('rateCardPerUnit');
        for (const [field, suffix] of Object.entries(fields)) {
            const el = document.getElementById('rateCard' + suffix);
            const cents = (checked || []).reduce((sum, box) => sum + Math.round(Number(box.dataset[field] || 0) * 100), 0);
            if (el) el.textContent = checked?.length ? formatMoney(cents) : '-';
        }
        const amountCents = (checked || []).reduce((sum, box) => sum + Math.round(Number(box.dataset.amount || 0) * 100), 0);
        if (labelEl) labelEl.textContent = checked?.length > 1 ? 'Total selected' : 'Total / unit';
        if (totalEl) totalEl.textContent = checked?.length ? formatMoney(amountCents) : 'Select units';
        if (perUnitEl) perUnitEl.textContent = checked?.length ? 'Full fee breakdown for the selected vehicle(s).' : 'Select vehicles to see their full fee breakdown.';
    }

    function recalc() {
        applyProcessingChannelFees();
        const checked = boxes.filter(box => box.checked);
        syncPreviewFields();
        updateRateCardSummary(checked);
        const spCards = !isRegistration ? [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')] : [];

        if (!isRegistration) {
            let totalCents = 0;
            const previewItems = [];

            // Add custom short payment particulars (Plate Ending, percentage, etc.)
            spCards.forEach(card => {
                const amountInput = card.querySelector('.sp-amount-input');
                const descInput = card.querySelector('.sp-desc-input');
                const unitSelect = card.querySelector('.sp-unit-select');
                const amount = parseFloat(amountInput?.value || 0) || 0;
                const desc = descInput?.value?.trim() || 'Short payment';
                let cs = 'â€”';
                if (unitSelect && unitSelect.value) {
                    const opt = unitSelect.options[unitSelect.selectedIndex];
                    cs = opt?.dataset?.cs || 'â€”';
                }
                if (amount > 0) {
                    totalCents += Math.round(amount * 100);
                    previewItems.push({
                        account: cs,
                        description: desc,
                        amount: amount
                    });
                }
            });

            const formattedNumeric = (totalCents / 100).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
            const formattedTotal = 'â‚±' + formattedNumeric;
            syncPrimaryAccountAmount(formattedNumeric);
            const wordsText = totalCents > 0
                ? (numberWords(Math.floor(totalCents / 100)) + ' and ' + String(totalCents % 100).padStart(2,'0') + '/100 pesos only').toUpperCase()
                : 'ZERO PESOS AND 00/100 ONLY';

            document.getElementById('rfpTotalAmount').textContent = formattedTotal;
            document.getElementById('rfpAmountWords').textContent = wordsText;
            document.getElementById('rfpSelectedCount').textContent = checked.length;

            const [line1, line2, line3] = splitAmountWords(wordsText);
            const l1 = document.getElementById('previewAmountLine1');
            const l2 = document.getElementById('previewAmountLine2');
            const l3 = document.getElementById('previewAmountLine3');
            if (l1) l1.innerHTML = line1 || '&nbsp;';
            if (l2) l2.innerHTML = line2 || '&nbsp;';
            if (l3) l3.innerHTML = line3 || '&nbsp;';

            const pTot = document.getElementById('previewTotalAmount');
            if (pTot) pTot.textContent = formattedNumeric;
            const pTableTot = document.getElementById('previewTableTotal');
            if (pTableTot) pTableTot.textContent = 'P ' + formattedNumeric;

            const brandVal = cleanText(document.getElementById('brandSelect')?.value) || 'HONDA';
            const reUnits = document.getElementById('previewReUnits');
            if (reUnits) {
                reUnits.textContent = `${checked.length} UNITS ${brandVal.toUpperCase()}`;
            }

            renderVehicleSchedule(checked);

            master.checked = boxes.length > 0 && checked.length === boxes.length;
            master.indeterminate = checked.length > 0 && checked.length < boxes.length;
            boxes.forEach(box => box.closest('tr')?.classList.toggle('rfp-selected-row', box.checked));
            document.getElementById('createRfpButton').disabled = totalCents === 0 || checked.length === 0;
            return;
        }

        const vehicleCents = checked.reduce((total, box) => total + Math.round(Number(box.dataset.amount) * 100), 0);
        const totalCents = vehicleCents;

        const formattedNumeric = (totalCents / 100).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
        const formattedTotal = 'â‚±' + formattedNumeric;
        syncPrimaryAccountAmount(formattedNumeric);
        const wordsText = totalCents > 0
            ? (numberWords(Math.floor(totalCents / 100)) + ' and ' + String(totalCents % 100).padStart(2,'0') + '/100 pesos only').toUpperCase()
            : 'ZERO PESOS AND 00/100 ONLY';

        document.getElementById('rfpTotalAmount').textContent = formattedTotal;
        document.getElementById('rfpAmountWords').textContent = wordsText;
        document.getElementById('rfpSelectedCount').textContent = checked.length;

        const [line1, line2, line3] = splitAmountWords(wordsText);
        const l1 = document.getElementById('previewAmountLine1');
        const l2 = document.getElementById('previewAmountLine2');
        const l3 = document.getElementById('previewAmountLine3');
        if (l1) l1.innerHTML = line1 || '&nbsp;';
        if (l2) l2.innerHTML = line2 || '&nbsp;';
        if (l3) l3.innerHTML = line3 || '&nbsp;';

        const pTot = document.getElementById('previewTotalAmount');
        if (pTot) pTot.textContent = formattedNumeric;
        const pTableTot = document.getElementById('previewTableTotal');
        if (pTableTot) pTableTot.textContent = 'P ' + formattedNumeric;

        const brandVal = cleanText(document.getElementById('brandSelect')?.value) || 'HONDA';
        const reUnits = document.getElementById('previewReUnits');
        if (reUnits) {
            reUnits.textContent = `${checked.length} UNITS ${brandVal.toUpperCase()}`;
        }

        renderVehicleSchedule(checked);

        master.checked = boxes.length > 0 && checked.length === boxes.length;
        master.indeterminate = checked.length > 0 && checked.length < boxes.length;
        boxes.forEach(box => box.closest('tr')?.classList.toggle('rfp-selected-row', box.checked));
        document.getElementById('createRfpButton').disabled = checked.length === 0;
    }

    function refreshCheckboxes() {
        boxes = [...document.querySelectorAll('.unit-checkbox')].filter(box => !box.disabled);
        boxes.forEach(box => box.addEventListener('change', recalc));
    }

    master.addEventListener('change', () => {
        boxes.forEach(box => box.checked = master.checked);
        recalc();
    });

    [
        'requestedDate', 'seriesCode', 'toDepartment', 'fromDepartment', 'checkPayTo', 'brandSelect'
    ].forEach(id => {
        const el = document.getElementById(id);
        if (el) {
            el.addEventListener('input', syncPreviewFields);
            el.addEventListener('change', syncPreviewFields);
        }
    });
    document.getElementById('seriesCode').addEventListener('input', () => { seriesManuallyEdited = true; });
    document.getElementById('fromDepartment').addEventListener('change', () => { fromDepartmentManuallyEdited = true; });



    let unitsRequest;
    async function loadUnits() {
        if (unitsRequest) unitsRequest.abort();
        unitsRequest = new AbortController();

        const region = document.getElementById('fromRegionSelect').value;
        const brand = document.getElementById('brandSelect').value;
        const date = document.getElementById('requestedDate').value;

        const tbody = document.getElementById('unitsTableBody');
        tbody.style.opacity = '0.5';

        const url = new URL('http:\/\/127.0.0.1:8006\/rfp\/create');
        url.searchParams.set('type', currentRequestType);
        url.searchParams.set('region', region);
        url.searchParams.set('processing_channel', document.getElementById('checkPayTo').value === 'REHISTRO PH' ? 'Rehistro PH' : 'Gateway Liaison');
        if (brand) url.searchParams.set('brand', brand);
        if (date) url.searchParams.set('requested_date', date);
        const draftToken = form.elements.namedItem('draft_token')?.value;
        if (draftToken) url.searchParams.set('draft', draftToken);
        const sourceRfpId = form.elements.namedItem('source_rfp_id')?.value;
        if (sourceRfpId) url.searchParams.set('source_rfp_id', sourceRfpId);

        window.history.replaceState(null, '', url.toString());

        try {
            const response = await fetch(url.toString(), {
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                signal: unitsRequest.signal
            });

            if (response.ok) {
                const data = await response.json();

                tbody.innerHTML = data.units_html;
                tbody.style.opacity = '1';

                const unitHint = document.getElementById('unitSectionHint');
                if (unitHint) {
                    unitHint.textContent = `${data.eligible_record_count} available unit(s) for ${data.region}${data.brand ? ' Â· ' + data.brand : ''}. Closed units and units already requested remain visible but cannot be selected. Amounts use the selected request type.`;
                }

                master.disabled = data.eligible_record_count === 0;

                if (data.area_rate) {
                    currentAreaRate = data.area_rate;
                    const rateCard = document.getElementById('rateCard');
                    if (rateCard) {
                        rateCard.style.display = '';
                        document.getElementById('rateCardHeading').innerHTML = `<strong>${data.region} Â· 2026 vehicle fees</strong><span class="rfp-hint">Average sales (Janâ€“Jun): ${Number(data.area_rate.average_sales).toLocaleString('en-US')}</span>`;
                        const remarksEl = document.getElementById('rateCardRemarks');
                        if (remarksEl) {
                            remarksEl.textContent = data.area_rate.remarks || '';
                            remarksEl.style.display = data.area_rate.remarks ? '' : 'none';
                        }
                        updateRateCardSummary([]);
                    }

                    document.querySelectorAll('#shortPaymentItemsList .sp-item-card').forEach(card => {
                        if (card.querySelector('.sp-item-name-select')?.value === 'Additional Registration Percentage') {
                            updatePercentageCalculation(card);
                        }
                    });
                }

                const payeeSelect = document.getElementById('checkPayTo');
                if (payeeSelect && data.processors) {
                    const previousPayee = payeeSelect.value;
                    payeeSelect.innerHTML = '';
                    data.processors.forEach(proc => {
                        const opt = document.createElement('option');
                        opt.value = proc;
                        opt.textContent = proc;
                        if (proc === previousPayee) {
                            opt.selected = true;
                        }
                        payeeSelect.appendChild(opt);
                    });
                }

                if (data.area_rate) {
                    const liaisonInput = document.getElementById('liaisonOfficer');
                    if (liaisonInput) liaisonInput.value = data.area_rate.liaison || '';
                    const channelInput = document.getElementById('paymentChannel');
                    if (channelInput) channelInput.value = data.area_rate.payment_channel || '';
                }

                if (!fromDepartmentManuallyEdited) document.getElementById('fromDepartment').value = data.from_department;

                if (data.suggested_series_code && !seriesManuallyEdited) {
                    document.getElementById('seriesCode').value = String(data.suggested_series_code).toUpperCase();
                }
                if (data.suggested_rfp_number) {
                    setPreviewRfpNumber(data.suggested_rfp_number);
                }

                refreshCheckboxes();
                updateProcessingChannelUI();
                syncPreviewFields();
                document.dispatchEvent(new Event('rfp:units-updated'));
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                tbody.style.opacity = '1';
            }
        }
    }
    ['fromRegionSelect', 'brandSelect'].forEach(id => document.getElementById(id).addEventListener('change', loadUnits));

    let seriesRequest;
    async function updateSeries() {
        if (seriesManuallyEdited) return;
        if (seriesRequest) seriesRequest.abort();
        seriesRequest = new AbortController();
        const output = document.getElementById('seriesCode');
        const brand = document.getElementById('brandSelect').value;
        const date = document.getElementById('requestedDate').value;
        if (!brand || !date) return;
        const url = new URL('http:\/\/127.0.0.1:8006\/rfp\/series');
        url.searchParams.set('brand', brand);
        url.searchParams.set('from_region', document.getElementById('fromRegionSelect').value);
        url.searchParams.set('requested_date', date);
        try {
            const response = await fetch(url, {headers:{Accept:'application/json'}, signal:seriesRequest.signal});
            if (response.ok) {
                const data = await response.json();
                if (seriesManuallyEdited) return;
                if (data.request_series_code) output.value = String(data.request_series_code).toUpperCase();
                if (data.rfp_number) {
                    setPreviewRfpNumber(data.rfp_number);
                }
                syncPreviewFields();
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                syncPreviewFields();
            }
        }
    }
    document.getElementById('requestedDate').addEventListener('change', updateSeries);

    const addBtn = document.getElementById('addShortPaymentBtn');
    if (addBtn) addBtn.addEventListener('click', () => createShortPaymentRow());
    const addBottomBtn = document.getElementById('addShortPaymentBottomBtn');
    if (addBottomBtn) addBottomBtn.addEventListener('click', () => createShortPaymentRow());

    form.addEventListener('submit', event => {
        if (!isRegistration) {
            const spCards = [...document.querySelectorAll('#shortPaymentItemsList .sp-item-card')];
            if (spCards.length === 0) {
                event.preventDefault();
                document.dispatchEvent(new Event('rfp:edit-required'));
                alert('Please add at least one short payment item.');
                return;
            }

            spCards.forEach(card => {
                const unitId = card.querySelector('.sp-unit-select')?.value;
                if (unitId) {
                    const targetBox = boxes.find(b => String(b.value) === String(unitId));
                    if (targetBox && !targetBox.checked) {
                        targetBox.checked = true;
                    }
                }
            });

            for (let i = 0; i < spCards.length; i++) {
                const card = spCards[i];
                const itemSelect = card.querySelector('.sp-item-name-select');
                const amountInput = card.querySelector('.sp-amount-input');
                if (!itemSelect.value) {
                    event.preventDefault();
                    document.dispatchEvent(new Event('rfp:edit-required'));
                    alert(`Please select an Item Name / Reason for Short Payment #${i + 1}.`);
                    itemSelect.focus();
                    return;
                }
                if (!(parseFloat(amountInput.value) > 0)) {
                    event.preventDefault();
                    document.dispatchEvent(new Event('rfp:edit-required'));
                    alert(`Please enter a valid amount for Short Payment #${i + 1}.`);
                    amountInput.focus();
                    return;
                }
            }
        }

        if (!boxes.some(box => box.checked)) {
            event.preventDefault();
            document.dispatchEvent(new Event('rfp:edit-required'));
            alert('Please select at least one unit for this payment request.');
            document.getElementById('unitsTableBody').scrollIntoView({behavior:'smooth'});
        }
    });

    const printBtn = document.getElementById('printPreviewButton');
    if (printBtn) {
        printBtn.addEventListener('click', () => {
            window.print();
        });
    }

    refreshCheckboxes();

    const addAccountBtn = document.getElementById('addAccountRowBtn');
    if (addAccountBtn) {
        addAccountBtn.addEventListener('click', () => {
            createAccountRow();
            const lastRow = document.querySelector('#previewAccountsBody tr:last-child');
            if (lastRow) {
                lastRow.querySelector('.account-no-field')?.focus();
            }
        });
    }

    initAccountRows();

    const liaisonOfficerOtherField = document.getElementById('liaisonOfficerOtherField');
    const liaisonOfficerOtherInput = document.getElementById('liaisonOfficerOtherInput');
    const payeeSelect = document.getElementById('checkPayTo');

    function updatePayeeUI() {
        const isOther = payeeSelect.value === 'Others';
        if (liaisonOfficerOtherField) {
            liaisonOfficerOtherField.style.display = isOther ? 'block' : 'none';
        }
        if (liaisonOfficerOtherInput) liaisonOfficerOtherInput.required = isOther;
    }

    function updateProcessingChannelUI() {
        updatePayeeUI();
        applyProcessingChannelFees();
        refreshAllCardUnits();
        document.querySelectorAll('#shortPaymentItemsList .sp-item-card').forEach(card => {
            if (card.querySelector('.sp-item-name-select')?.value === 'Additional Registration Percentage') {
                updatePercentageCalculation(card);
            }
        });
        recalc();
    }

    payeeSelect.addEventListener('change', () => {
        updateProcessingChannelUI();
        syncPreviewFields();
    });
    if (liaisonOfficerOtherInput) liaisonOfficerOtherInput.addEventListener('input', () => {
        syncPreviewFields();
        recalc();
    });
    updateProcessingChannelUI();

    if (!isRegistration) {
        if (Array.isArray(initialShortPayments) && initialShortPayments.length > 0) {
            initialShortPayments.forEach(sp => createShortPaymentRow(sp));
        } else {
            createShortPaymentRow();
        }
    }

    recalc();
    syncPreviewFields();
    if (!document.getElementById('seriesCode').value) updateSeries();
})();


