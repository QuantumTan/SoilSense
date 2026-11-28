import { copyTextToClipboard, registerSubmitLock, showToast } from './ui-helpers';

export function initSettingsPage(root = document) {
    const getById = (id) => (root.getElementById ? root.getElementById(id) : root.querySelector(`#${id}`));
    const settingsNav = getById('settingsNav');
    if (!settingsNav || settingsNav.dataset.settingsBound === '1') return;
    settingsNav.dataset.settingsBound = '1';

    const navButtons = Array.from(settingsNav.querySelectorAll('button[data-tab]'));
    const tabPanels = root.querySelectorAll('.tab-panel');

    function switchTab(tabName) {
        navButtons.forEach((btn) => {
            const isActive = btn.getAttribute('data-tab') === tabName;
            btn.classList.toggle('active', isActive);
            btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });

        tabPanels.forEach((panel) => {
            panel.hidden = panel.id !== `panel-${tabName}`;
        });

        try {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', tabName);
            window.history.replaceState({}, '', url);
        } catch {
            // Ignore history failures in non-browser contexts
        }
    }

    navButtons.forEach((btn, idx) => {
        btn.addEventListener('click', function onTabClick() {
            switchTab(this.getAttribute('data-tab'));
        });
        btn.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowDown' || e.key === 'ArrowRight') {
                e.preventDefault();
                const next = navButtons[(idx + 1) % navButtons.length];
                next.click();
                next.focus();
            } else if (e.key === 'ArrowUp' || e.key === 'ArrowLeft') {
                e.preventDefault();
                const prev = navButtons[(idx - 1 + navButtons.length) % navButtons.length];
                prev.click();
                prev.focus();
            }
        });
    });

    const avatarFileInput = getById('avatarFileInput');
    const avatarPreviewContainer = getById('avatarPreviewContainer');
    const changeAvatarBtn = getById('changeAvatarBtn');

    if (changeAvatarBtn && avatarFileInput) {
        changeAvatarBtn.addEventListener('click', () => avatarFileInput.click());
    }

    if (avatarFileInput && avatarPreviewContainer) {
        avatarFileInput.addEventListener('change', (e) => {
            const file = e.target.files?.[0];
            if (!file) return;
            const reader = new FileReader();
            reader.onload = (event) => {
                const dataUrl = event.target?.result;
                if (typeof dataUrl === 'string' && dataUrl.startsWith('data:image/')) {
                    const img = document.createElement('img');
                    img.src = dataUrl;
                    img.alt = 'Profile avatar preview';
                    img.className = 'avatar large avatar-img';
                    img.id = 'avatarPreviewImg';
                    avatarPreviewContainer.replaceChildren(img);
                }
            };
            reader.readAsDataURL(file);
        });
    }

    const inputName = getById('inputName');
    const inputRole = getById('inputRole');
    const displayUserName = getById('displayUserName');
    const displayUserRole = getById('displayUserRole');

    if (inputName && displayUserName) {
        inputName.addEventListener('input', function onNameInput() {
            displayUserName.textContent = this.value || 'User Name';
        });
    }
    if (inputRole && displayUserRole) {
        inputRole.addEventListener('change', function onRoleChange() {
            displayUserRole.textContent = this.value;
        });
    }

    const copyBtn = getById('copyUrlBtn');
    const endpointInput = getById('apiEndpointUrl');
    if (copyBtn && endpointInput) {
        copyBtn.addEventListener('click', async () => {
            const copied = await copyTextToClipboard(endpointInput.value, endpointInput);
            const label = copyBtn.querySelector('span');
            if (copied) {
                if (label) {
                    label.textContent = 'Copied!';
                    window.setTimeout(() => {
                        label.textContent = 'Copy URL';
                    }, 1800);
                }
                if (window.SoilSenseUI) {
                    window.SoilSenseUI.toast('Ingestion endpoint URL copied to clipboard.', 'success');
                } else {
                    showToast('Ingestion endpoint URL copied to clipboard.', 'success');
                }
            } else if (window.SoilSenseUI) {
                window.SoilSenseUI.toast('Clipboard access blocked. Select and copy the endpoint URL manually.', 'error');
            } else {
                showToast('Clipboard access blocked. Select and copy the endpoint URL manually.', 'error');
            }
        });
    }

    root.querySelectorAll('.settings-form form').forEach((form) => {
        const submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn) {
            registerSubmitLock(form, submitBtn, 'Saving...');
        }
    });
}
