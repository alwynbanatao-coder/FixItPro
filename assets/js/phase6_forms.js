/**
 * FixItPro — Shared Form Submission Guard & Bfcache Reset (Phase 6)
 */
(function () {
  const reveal = element => {
    for (let current = element; current; current = current.parentElement) {
      if (current instanceof HTMLDetailsElement) current.open = true;
    }
  };
  document.addEventListener('invalid', event => reveal(event.target), true);
  document.addEventListener('click', event => {
    const link = event.target.closest?.('a[href^="#"]');
    if (!link) return;
    try { reveal(document.getElementById(decodeURIComponent(link.hash.slice(1)))); } catch {}
  });
  if (location.hash) { try { reveal(document.getElementById(decodeURIComponent(location.hash.slice(1)))); } catch {} }
  document.addEventListener('submit', function (e) {
    const form = e.target;
    if (!(form instanceof HTMLFormElement)) return;
    if (form.method && form.method.toUpperCase() !== 'POST') return;
    // Page handlers own AJAX, confirmation and validation flows. They may cancel
    // the native submit before this delegated listener runs.
    if (e.defaultPrevented || form.hasAttribute('data-no-loading') || form.hasAttribute('data-ajax')
      || form.hasAttribute('data-loading')) return;
    if (form.dataset.p6Submitting === '1') {
      e.preventDefault();
      return;
    }
    form.dataset.p6Submitting = '1';
    const submitter = e.submitter || form.querySelector('button[type="submit"], input[type="submit"]');
    if (submitter && !submitter.disabled) {
      submitter.dataset.p6OrigText = submitter.tagName === 'INPUT' ? submitter.value : submitter.textContent;
      submitter.setAttribute('aria-busy', 'true');
      submitter.disabled = true;
      if (submitter.tagName === 'INPUT') {
        submitter.value = 'Working…';
      } else {
        submitter.textContent = 'Working…';
      }
      // Preserve submitter name/value in a hidden input when disabled
      if (submitter.name) {
        const hid = document.createElement('input');
        hid.type = 'hidden';
        hid.name = submitter.name;
        hid.value = submitter.value;
        hid.dataset.p6Injected = '1';
        form.appendChild(hid);
      }
    }
  });

  window.addEventListener('pageshow', function () {
    document.querySelectorAll('form[data-p6-submitting="1"]').forEach(form => {
      delete form.dataset.p6Submitting;
      form.querySelectorAll('input[data-p6-injected="1"]').forEach(n => n.remove());
      form.querySelectorAll('[aria-busy="true"]').forEach(btn => {
        btn.removeAttribute('aria-busy');
        btn.disabled = false;
        if (btn.dataset.p6OrigText !== undefined) {
          if (btn.tagName === 'INPUT') btn.value = btn.dataset.p6OrigText;
          else btn.textContent = btn.dataset.p6OrigText;
        }
      });
    });
  });
})();
