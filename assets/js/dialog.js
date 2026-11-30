/* ============================================================
 *  Shared custom dialog (modal) — replaces native confirm()/prompt().
 *
 *  Зависимости: классы .modal-overlay/.modal/.modal-header/.modal-title/
 *  .modal-close/.btn/.btn-primary/.btn-secondary/.btn-danger (assets/css/style.css).
 *
 *  API:
 *    customDialog({ mode:'confirm', title, message, okText, okClass, cancelText })
 *      → Promise<boolean>   (true — OK, false — Отмена/Esc/клик мимо)
 *    customDialog({ mode:'prompt', title, message, placeholder, value, okText, okClass })
 *      → Promise<string|null>
 *
 *  Load BEFORE admin.js / player.js на страницах, где нужны диалоги.
 * ============================================================ */
(function () {
    'use strict';
    if (window.customDialog) return; // уже определён — не переопределяем

    window.customDialog = function customDialog(opts) {
        opts = opts || {};
        return new Promise(function (resolve) {
            const overlay = document.createElement('div');
            overlay.className = 'modal-overlay';
            const modal = document.createElement('div');
            modal.className = 'modal';
            modal.style.cssText = 'min-width:0;width:min(420px,92vw);box-sizing:border-box;padding:24px;';

            const header = document.createElement('div');
            header.className = 'modal-header';
            const titleEl = document.createElement('h3');
            titleEl.className = 'modal-title';
            titleEl.textContent = opts.title || '';
            const closeBtn = document.createElement('button');
            closeBtn.type = 'button';
            closeBtn.className = 'modal-close';
            closeBtn.setAttribute('aria-label', 'Закрыть');
            closeBtn.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><path d="M19 6.41L17.59 5 12 10.59 6.41 5 5 6.41 10.59 12 5 17.59 6.41 19 12 13.41 17.59 19 19 17.59 13.41 12z"/></svg>';
            header.appendChild(titleEl);
            header.appendChild(closeBtn);

            const body = document.createElement('div');
            if (opts.message) {
                const msg = document.createElement('div');
                msg.style.cssText = 'color:var(--text-secondary);line-height:1.5;margin-bottom:14px;white-space:pre-line;';
                msg.textContent = opts.message;
                body.appendChild(msg);
            }
            let input = null;
            if (opts.mode === 'prompt') {
                input = document.createElement('input');
                input.type = 'text';
                input.placeholder = opts.placeholder || '';
                input.value = opts.value || '';
                input.style.cssText = 'width:100%;box-sizing:border-box;padding:10px 12px;border-radius:var(--border-radius);background:var(--bg-card);border:1px solid var(--border-color);color:var(--text-primary);font-size:14px;margin-bottom:16px;outline:none;';
                body.appendChild(input);
            }

            const footer = document.createElement('div');
            footer.style.cssText = 'display:flex;gap:10px;justify-content:flex-end;';
            const cancelBtn = document.createElement('button');
            cancelBtn.type = 'button';
            cancelBtn.className = 'btn btn-secondary';
            cancelBtn.textContent = opts.cancelText || 'Отмена';
            const okBtn = document.createElement('button');
            okBtn.type = 'button';
            okBtn.className = 'btn ' + (opts.okClass || 'btn-primary');
            okBtn.textContent = opts.okText || 'OK';
            footer.appendChild(cancelBtn);
            footer.appendChild(okBtn);

            modal.appendChild(header);
            modal.appendChild(body);
            modal.appendChild(footer);
            overlay.appendChild(modal);
            document.body.appendChild(overlay);

            let done = false;
            function close(result) {
                if (done) return;
                done = true;
                overlay.classList.remove('active');
                document.removeEventListener('keydown', onKey);
                setTimeout(() => overlay.remove(), 220);
                resolve(result);
            }
            function submit() {
                const v = input ? input.value.trim() : '';
                if (opts.mode === 'prompt' && !v) {
                    input.focus();
                    input.style.borderColor = 'var(--accent)';
                    return;
                }
                close(opts.mode === 'prompt' ? v : true);
            }
            function onKey(e) {
                if (e.key === 'Escape') { e.preventDefault(); close(opts.mode === 'prompt' ? null : false); }
                else if (e.key === 'Enter' && opts.mode === 'prompt') { e.preventDefault(); submit(); }
                else if (e.key === 'Tab') {
                    // P2-fix: focus trap — Tab/Shift-Tab циклит фокус внутри модалки.
                    const focusable = [closeBtn, input, cancelBtn, okBtn].filter(Boolean);
                    if (focusable.length < 2) return;
                    const first = focusable[0], last = focusable[focusable.length - 1];
                    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
                }
            }
            okBtn.addEventListener('click', submit);
            cancelBtn.addEventListener('click', () => close(opts.mode === 'prompt' ? null : false));
            closeBtn.addEventListener('click', () => close(opts.mode === 'prompt' ? null : false));
            overlay.addEventListener('click', e => { if (e.target === overlay) close(opts.mode === 'prompt' ? null : false); });
            document.addEventListener('keydown', onKey);

            // Для деструктивных confirm (okClass=btn-danger) фокус на «Отмена» —
            // случайный Enter не удалит данные. Иначе фокус на OK.
            const focusCancel = (opts.mode !== 'prompt') && /btn-danger/.test(opts.okClass || '');
            requestAnimationFrame(() => {
                overlay.classList.add('active');
                if (input) { input.focus(); input.select(); }
                else if (focusCancel) cancelBtn.focus();
                else okBtn.focus();
            });
        });
    };
})();
