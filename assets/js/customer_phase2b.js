(() => {
  'use strict';
  const filters = [...document.querySelectorAll('[data-booking-filter]')];
  const rows = [...document.querySelectorAll('.history-data-table tbody tr[data-booking-status]')];
  const empty = document.getElementById('customerBookingFilterEmpty');
  for (const button of filters) {
    button.addEventListener('click', () => {
      const filter = button.dataset.bookingFilter;
      let shown = 0;
      for (const row of rows) {
        const status = row.dataset.bookingStatus;
        const matches = filter === 'all'
          || (filter === 'action' && ['pending', 'quotation_pending', 'reschedule_requested', 'accepted', 'arrived', 'in_progress', 'overdue'].includes(status))
          || (filter === 'closed' && ['cancelled', 'declined', 'unavailable_conflict', 'ended_early'].includes(status));
        row.hidden = !matches;
        if (matches) shown++;
      }
      for (const tab of filters) {
        const active = tab === button;
        tab.classList.toggle('is-active', active);
        tab.setAttribute('aria-pressed', String(active));
      }
      if (empty) empty.hidden = shown > 0;
    });
  }
  const accountTabs = [...document.querySelectorAll('.customer-account-tabs a')];
  for (const link of accountTabs) {
    link.addEventListener('click', () => {
      for (const tab of accountTabs) {
        const active = tab === link;
        tab.classList.toggle('is-active', active);
        if (active) tab.setAttribute('aria-current', 'location');
        else tab.removeAttribute('aria-current');
      }
    });
  }
})();
