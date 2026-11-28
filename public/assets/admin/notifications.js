document.querySelectorAll('[data-submit-once]').forEach(form => {
    form.addEventListener('submit', event => {
        if (form.dataset.submitting === '1') { event.preventDefault(); return; }
        form.dataset.submitting = '1';
        form.querySelectorAll('button[type="submit"], button:not([type])').forEach(button => { button.disabled = true; });
    });
});