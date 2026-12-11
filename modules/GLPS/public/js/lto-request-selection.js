(() => {
    document.querySelectorAll('form[data-request-selection]').forEach(form => {
        const boxes = [...form.querySelectorAll('[data-record-select]')].filter(box => !box.disabled);
        const master = form.querySelector('[data-select-all]');
        const count = form.querySelector('[data-selection-count]');
        const submit = form.querySelector('[data-proceed-request]');
        const message = form.querySelector('[data-selection-message]');
        const normalize = value => (value || '').trim().replace(/\s+/g, ' ').toUpperCase();
        const groupFor = box => normalize(box.dataset.brand) + '|' + normalize(box.dataset.area);
        const showMessage = text => {
            if (message) {
                message.textContent = text;
                message.hidden = !text;
            }
        };

        function refresh() {
            const checked = boxes.filter(box => box.checked);
            const group = checked.length ? groupFor(checked[0]) : null;
            const matching = group ? boxes.filter(box => groupFor(box) === group) : boxes;
            if (count) count.textContent = checked.length;
            if (submit) submit.disabled = checked.length === 0;
            if (master) {
                master.disabled = boxes.length === 0;
                master.checked = matching.length > 0 && checked.length === matching.length;
                master.indeterminate = checked.length > 0 && checked.length < matching.length;
            }
            boxes.forEach(box => box.closest('tr')?.classList.toggle('rfp-selected-row', box.checked));
        }

        boxes.forEach(box => box.addEventListener('change', () => {
            const first = boxes.find(other => other !== box && other.checked);
            if (box.checked && first && groupFor(first) !== groupFor(box)) {
                box.checked = false;
                showMessage('Choose units from the same brand and area for one RFP. Clear the current selection to choose another group.');
            } else {
                showMessage('');
            }
            refresh();
        }));

        master?.addEventListener('change', () => {
            if (!master.checked) {
                boxes.forEach(box => { box.checked = false; });
                showMessage('');
            } else {
                const first = boxes.find(box => box.checked) || boxes[0];
                const group = first ? groupFor(first) : null;
                boxes.forEach(box => { box.checked = groupFor(box) === group; });
                const hasOtherGroups = boxes.some(box => groupFor(box) !== group);
                showMessage(hasOtherGroups
                    ? 'Selected all available units on this page for ' + first.dataset.brand + ' / ' + first.dataset.area + '. Other brands and areas need a separate RFP.'
                    : '');
            }
            refresh();
        });

        form.addEventListener('submit', event => {
            const checked = boxes.filter(box => box.checked);
            if (!checked.length || checked.some(box => groupFor(box) !== groupFor(checked[0]))) {
                event.preventDefault();
                showMessage('Select at least one available unit from the same brand and area.');
            }
        });
        refresh();
    });
})();
