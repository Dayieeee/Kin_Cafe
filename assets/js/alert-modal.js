(function (root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.KinAlertModal = factory();
    }
}(typeof self !== 'undefined' ? self : this, function () {
    let active = null;

    function getFocusable(rootEl) {
        if (!rootEl) return [];
        const selectors = [
            'a[href]',
            'button:not([disabled])',
            'input:not([disabled])',
            'select:not([disabled])',
            'textarea:not([disabled])',
            '[tabindex]:not([tabindex="-1"])'
        ].join(',');
        return Array.from(rootEl.querySelectorAll(selectors))
            .filter(el => !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length));
    }

    function close(result) {
        if (!active) return;
        const { overlay, resolve, lastFocus, keyHandler } = active;
        document.removeEventListener('keydown', keyHandler, true);
        overlay.classList.remove('kc-open');
        setTimeout(() => {
            if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
            if (lastFocus && typeof lastFocus.focus === 'function') lastFocus.focus();
            active = null;
            resolve(result);
        }, 200);
    }

    function show(opts) {
        if (active) {
            close(false);
        }

        const title = String(opts && opts.title ? opts.title : 'Notice');
        const message = String(opts && opts.message ? opts.message : '');
        const confirmText = String(opts && opts.confirmText ? opts.confirmText : 'OK');
        const cancelText = String(opts && opts.cancelText ? opts.cancelText : 'Cancel');
        const mode = (opts && opts.mode) === 'confirm' ? 'confirm' : 'alert';

        const overlay = document.createElement('div');
        overlay.className = 'kc-alert-overlay';
        overlay.setAttribute('data-kc-alert', '1');

        const dialog = document.createElement('div');
        dialog.className = 'kc-alert-dialog';
        dialog.setAttribute('role', 'alertdialog');
        dialog.setAttribute('aria-modal', 'true');
        dialog.setAttribute('tabindex', '-1');

        const titleId = 'kc_alert_title_' + Math.random().toString(16).slice(2);
        const bodyId = 'kc_alert_body_' + Math.random().toString(16).slice(2);
        dialog.setAttribute('aria-labelledby', titleId);
        dialog.setAttribute('aria-describedby', bodyId);

        const header = document.createElement('div');
        header.className = 'kc-alert-header d-flex justify-content-between align-items-center';
        const h = document.createElement('div');
        h.id = titleId;
        h.textContent = title;
        const x = document.createElement('button');
        x.type = 'button';
        x.className = 'kc-alert-close';
        x.setAttribute('aria-label', 'Close dialog');
        x.textContent = '×';
        header.appendChild(h);
        header.appendChild(x);

        const body = document.createElement('div');
        body.className = 'kc-alert-body';
        body.id = bodyId;
        body.textContent = message;

        const footer = document.createElement('div');
        footer.className = 'kc-alert-footer';
        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'btn btn-outline-secondary kc-alert-btn';
        cancelBtn.textContent = cancelText;
        const okBtn = document.createElement('button');
        okBtn.type = 'button';
        okBtn.className = 'btn btn-primary kc-alert-btn';
        okBtn.textContent = confirmText;

        if (mode === 'confirm') {
            footer.appendChild(cancelBtn);
        }
        footer.appendChild(okBtn);

        dialog.appendChild(header);
        dialog.appendChild(body);
        dialog.appendChild(footer);
        overlay.appendChild(dialog);

        const lastFocus = document.activeElement;
        const keyHandler = (e) => {
            if (!active) return;
            if (e.key === 'Escape') {
                e.preventDefault();
                close(false);
                return;
            }
            if (e.key === 'Tab') {
                const focusables = getFocusable(dialog);
                if (!focusables.length) {
                    e.preventDefault();
                    dialog.focus();
                    return;
                }
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                if (e.shiftKey) {
                    if (document.activeElement === first || document.activeElement === dialog) {
                        e.preventDefault();
                        last.focus();
                    }
                } else {
                    if (document.activeElement === last) {
                        e.preventDefault();
                        first.focus();
                    }
                }
            }
            if (e.key === 'Enter' && document.activeElement === okBtn) {
                e.preventDefault();
                close(true);
            }
        };

        return new Promise((resolve) => {
            active = { overlay, resolve, lastFocus, keyHandler };
            document.body.appendChild(overlay);
            document.addEventListener('keydown', keyHandler, true);
            x.addEventListener('click', () => close(false));
            overlay.addEventListener('click', (ev) => {
                if (ev.target === overlay) {
                    close(false);
                }
            });
            cancelBtn.addEventListener('click', () => close(false));
            okBtn.addEventListener('click', () => close(true));

            requestAnimationFrame(() => {
                overlay.classList.add('kc-open');
                okBtn.focus();
            });
        });
    }

    function escapeText(str) {
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    function dangerVerify(opts) {
        if (active) {
            close(false);
        }

        const title = String(opts && opts.title ? opts.title : '⚠️ Critical Action');
        const headline = String(opts && opts.headline ? opts.headline : 'THIS PROCESS CANNOT BE UNDONE');
        const message = String(opts && opts.message ? opts.message : 'This action is irreversible and will delete all data.');
        const checkboxLabel = String(opts && opts.checkboxLabel ? opts.checkboxLabel : 'I understand that this action cannot be undone and will permanently delete all data.');
        const keyword = String(opts && opts.keyword ? opts.keyword : 'DELETE').trim().toUpperCase();
        const confirmText = String(opts && opts.confirmText ? opts.confirmText : 'Permanently Delete');
        const cancelText = String(opts && opts.cancelText ? opts.cancelText : 'Cancel');

        const overlay = document.createElement('div');
        overlay.className = 'kc-alert-overlay kc-alert-danger-overlay';
        overlay.setAttribute('data-kc-alert', 'danger');

        const dialog = document.createElement('div');
        dialog.className = 'kc-alert-dialog kc-alert-dialog-danger';
        dialog.setAttribute('role', 'alertdialog');
        dialog.setAttribute('aria-modal', 'true');
        dialog.setAttribute('tabindex', '-1');

        const titleId = 'kc_danger_title_' + Math.random().toString(16).slice(2);
        dialog.setAttribute('aria-labelledby', titleId);

        const header = document.createElement('div');
        header.className = 'kc-alert-header d-flex justify-content-between align-items-center';
        const h = document.createElement('div');
        h.id = titleId;
        h.textContent = title;
        const x = document.createElement('button');
        x.type = 'button';
        x.className = 'kc-alert-close';
        x.setAttribute('aria-label', 'Close dialog');
        x.textContent = '×';
        header.appendChild(h);
        header.appendChild(x);

        const body = document.createElement('div');
        body.className = 'kc-alert-body';

        // Warning Flash Banner
        const banner = document.createElement('div');
        banner.className = 'kc-danger-banner';
        banner.innerHTML = `
            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" aria-hidden="true">
                <path d="M12 9v4m0 4h.01M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z" stroke="#ef4444" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <span>${escapeText(headline)}</span>
        `;
        body.appendChild(banner);

        // Description text
        const desc = document.createElement('p');
        desc.className = 'kc-danger-message';
        desc.textContent = message;
        body.appendChild(desc);

        // Checkbox verification
        const checkWrap = document.createElement('label');
        checkWrap.className = 'kc-danger-checkbox-label';
        const checkInput = document.createElement('input');
        checkInput.type = 'checkbox';
        checkInput.className = 'kc-danger-check';
        const checkSpan = document.createElement('span');
        checkSpan.textContent = checkboxLabel;
        checkWrap.appendChild(checkInput);
        checkWrap.appendChild(checkSpan);
        body.appendChild(checkWrap);

        // Type keyword verification
        const inputWrap = document.createElement('div');
        inputWrap.className = 'kc-danger-input-wrap';
        const inputLabel = document.createElement('label');
        inputLabel.innerHTML = `Type <strong style="color:#ef4444;">${escapeText(keyword)}</strong> below to unlock:`;
        const textInput = document.createElement('input');
        textInput.type = 'text';
        textInput.className = 'form-control kc-danger-input';
        textInput.placeholder = `Type ${keyword} here`;
        textInput.autocomplete = 'off';
        textInput.spellcheck = false;
        inputWrap.appendChild(inputLabel);
        inputWrap.appendChild(textInput);
        body.appendChild(inputWrap);

        const footer = document.createElement('div');
        footer.className = 'kc-alert-footer';
        const cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'btn btn-outline-secondary kc-alert-btn';
        cancelBtn.textContent = cancelText;

        const confirmBtn = document.createElement('button');
        confirmBtn.type = 'button';
        confirmBtn.className = 'btn btn-danger kc-alert-btn kc-danger-confirm-btn';
        confirmBtn.textContent = confirmText;
        confirmBtn.disabled = true;

        footer.appendChild(cancelBtn);
        footer.appendChild(confirmBtn);

        dialog.appendChild(header);
        dialog.appendChild(body);
        dialog.appendChild(footer);
        overlay.appendChild(dialog);

        function validateInputs() {
            const isChecked = checkInput.checked;
            const textMatch = textInput.value.trim().toUpperCase() === keyword;
            if (isChecked && textMatch) {
                confirmBtn.disabled = false;
                confirmBtn.classList.add('is-unlocked');
            } else {
                confirmBtn.disabled = true;
                confirmBtn.classList.remove('is-unlocked');
            }
        }

        checkInput.addEventListener('change', validateInputs);
        textInput.addEventListener('input', validateInputs);

        const lastFocus = document.activeElement;
        const keyHandler = (e) => {
            if (!active) return;
            if (e.key === 'Escape') {
                e.preventDefault();
                close(false);
                return;
            }
            if (e.key === 'Tab') {
                const focusables = getFocusable(dialog);
                if (!focusables.length) {
                    e.preventDefault();
                    dialog.focus();
                    return;
                }
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                if (e.shiftKey) {
                    if (document.activeElement === first || document.activeElement === dialog) {
                        e.preventDefault();
                        last.focus();
                    }
                } else {
                    if (document.activeElement === last) {
                        e.preventDefault();
                        first.focus();
                    }
                }
            }
            if (e.key === 'Enter' && !confirmBtn.disabled && (document.activeElement === textInput || document.activeElement === confirmBtn)) {
                e.preventDefault();
                confirmBtn.disabled = true;
                confirmBtn.textContent = 'Deleting...';
                close(true);
            }
        };

        return new Promise((resolve) => {
            active = { overlay, resolve, lastFocus, keyHandler };
            document.body.appendChild(overlay);
            document.addEventListener('keydown', keyHandler, true);
            x.addEventListener('click', () => close(false));
            overlay.addEventListener('click', (ev) => {
                if (ev.target === overlay) {
                    close(false);
                }
            });
            cancelBtn.addEventListener('click', () => close(false));
            confirmBtn.addEventListener('click', () => {
                if (confirmBtn.disabled) return;
                confirmBtn.disabled = true;
                confirmBtn.textContent = 'Deleting...';
                close(true);
            });

            requestAnimationFrame(() => {
                overlay.classList.add('kc-open');
                textInput.focus();
            });
        });
    }

    function alert(message, title = 'Notice', confirmText = 'OK') {
        return show({ mode: 'alert', title, message, confirmText });
    }

    function confirm(message, title = 'Confirm', confirmText = 'OK', cancelText = 'Cancel') {
        return show({ mode: 'confirm', title, message, confirmText, cancelText });
    }

    return { show, alert, confirm, dangerVerify };
}));

