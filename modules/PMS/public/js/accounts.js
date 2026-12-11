document.addEventListener('DOMContentLoaded', () => {
    const role = document.querySelector('[data-user-role]');
    const dealer = document.querySelector('[data-user-dealer]');
    const dealerBrand = document.querySelector('[data-user-dealer-brand]');
    const dealerField = document.querySelector('[data-dealer-field]');
    const branchField = document.querySelector('[data-branch-field]');
    const areaField = document.querySelector('[data-area-field]');
    const dealerInformation = document.querySelector('[data-dealer-information]');
    const dealerEditLink = document.querySelector('[data-dealer-edit-link]');
    const setDealerText = (field, value) => {
        const element = document.querySelector(`[data-dealer-info-${field}]`);
        if (element) element.textContent = value || '—';
    };
    const updateDealerInformation = () => {
        if (!dealer || !dealerInformation) return;
        const option = dealer.selectedOptions[0];
        const hasDealer = role?.value === 'dealer' && Boolean(option?.value);
        dealerInformation.hidden = !hasDealer;
        if (!hasDealer) return;

        setDealerText('name', option.dataset.dealerName);
        setDealerText('brand', option.dataset.dealerBrand);
        setDealerText('city', option.dataset.dealerCity);
        setDealerText('area', option.dataset.dealerArea);
        setDealerText('address', option.dataset.dealerAddress);
        setDealerText('contact', option.dataset.dealerContact);

        if (dealerEditLink) {
            const mayEditDealer = dealer.dataset.userEditing === 'true' && Boolean(option.dataset.dealerEditUrl);
            dealerEditLink.hidden = !mayEditDealer;
            if (mayEditDealer) dealerEditLink.href = option.dataset.dealerEditUrl;
        }
    };
    const filterBranches = () => {
        if (!dealer) return;
        const selectedBrand = dealerBrand?.value || '';
        for (const option of dealer.options) {
            if (!option.value) continue;
            const matches = !selectedBrand || option.dataset.dealerBrand === selectedBrand;
            option.hidden = !matches;
            option.disabled = !matches;
        }
        const selectedBranch = dealer.selectedOptions[0];
        if (selectedBranch?.value && selectedBranch.disabled) dealer.value = '';
        updateDealerInformation();
    };
    const presetPassword = document.querySelector('[data-preset-password]');
    const rolePasswords = {
        admin: 'GatewayAdmin@2026',
        pm_manager: 'GatewayManager@2026',
        pm_admin: 'GatewayPMAdmin@2026',
        dial_a: 'GatewayDialA@2026',
        dealer: 'GatewayDealer@2026'
    };
    const updatePresetPassword = () => {
        if (!presetPassword || !role) return;
        presetPassword.textContent = rolePasswords[role.value] || 'Gateway@2026';
    };
    const updateBranchRequirement = () => {
        if (!role || !dealer) return;
        const isDealer = role.value === 'dealer';
        dealer.required = isDealer;
        if (dealerBrand) dealerBrand.required = isDealer;
        if (dealerField) dealerField.hidden = !isDealer;
        if (branchField) branchField.hidden = !isDealer;
        if (areaField) areaField.hidden = role.value !== 'pm_manager';
        const dealerMarker = document.querySelector('[data-dealer-required]');
        const branchMarker = document.querySelector('[data-branch-required]');
        if (dealerMarker) dealerMarker.hidden = !isDealer;
        if (branchMarker) branchMarker.hidden = !dealer.required;
        filterBranches();
        updatePresetPassword();
    };
    role?.addEventListener('change', updateBranchRequirement);
    dealerBrand?.addEventListener('change', filterBranches);
    dealer?.addEventListener('change', updateDealerInformation);
    updateBranchRequirement();

    const accountForm = role?.form;
    const draftNotice = accountForm?.querySelector('[data-account-draft-notice]');
    accountForm?.addEventListener('pms:draft-restored', () => {
        if (draftNotice) draftNotice.hidden = false;
        updateBranchRequirement();
    });
    accountForm?.querySelector('[data-account-discard-draft]')?.addEventListener('click', () => {
        accountForm.reset();
        try {
            const saved = JSON.parse(accountForm.dataset.accountSavedValues || '{}');
            for (const [name, value] of Object.entries(saved)) {
                const field = accountForm.elements.namedItem(name);
                if (field) field.value = value ?? '';
            }
        } catch (_) { /* The form's default values remain usable. */ }
        if (draftNotice) draftNotice.hidden = true;
        updateBranchRequirement();
    });

    const passwordDialog = document.querySelector('[data-first-login-dialog]');
    if (passwordDialog && typeof passwordDialog.showModal === 'function') {
        passwordDialog.removeAttribute('open');
        passwordDialog.showModal();
        passwordDialog.addEventListener('cancel', (event) => event.preventDefault());
    }
});
