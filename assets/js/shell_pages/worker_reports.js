export async function mount(main, url) {
  const controller = new AbortController();
  let active = true;
  let reportDialogOpen = false;
  const tabs = Array.from(main.querySelectorAll('.worker-report-jumps a[href^="#"]'));
  const panels = ['completed-jobs', 'earnings-history', 'reviews'].map(id => main.querySelector('#' + id)).filter(Boolean);
  const showPanel = id => {
    const selected = panels.some(panel => panel.id === id) ? id : 'completed-jobs';
    panels.forEach(panel => { panel.hidden = panel.id !== selected; });
    tabs.forEach(tab => {
      const current = tab.getAttribute('href') === '#' + selected;
      tab.classList.toggle('is-active', current);
      if (current) tab.setAttribute('aria-current', 'page'); else tab.removeAttribute('aria-current');
    });
  };
  showPanel(window.location.hash.slice(1));
  tabs.forEach(tab => tab.addEventListener('click', event => {
    event.preventDefault();
    const id = tab.getAttribute('href').slice(1);
    showPanel(id);
    history.replaceState(history.state, '', '#' + id);
    main.querySelector('#' + id)?.scrollIntoView({ block: 'start', behavior: 'smooth' });
  }, { signal: controller.signal }));
  window.addEventListener('hashchange', () => showPanel(window.location.hash.slice(1)), { signal: controller.signal });
  const reportButtons = main.querySelectorAll('.report-review');
  for (const button of reportButtons) {
    button.addEventListener('click', async () => {
      if (!active || button.disabled) return;
      reportDialogOpen = true;
      const result = await window.FixItSwalDark.fire({
        title: 'Report review',
        input: 'textarea',
        inputLabel: 'Reason for report',
        inputPlaceholder: 'Describe why this review is unfair or abusive…',
        inputAttributes: { maxlength: 255 },
        showCancelButton: true,
        confirmButtonText: 'Submit report',
        cancelButtonText: 'Cancel',
        inputValidator: value => !value || !value.trim() ? 'Please enter a brief reason.' : null,
      });
      reportDialogOpen = false;
      if (!active || !result.isConfirmed) return;
      button.disabled = true;
      const formData = new FormData();
      formData.append('csrf_token', window.APP_CSRF_TOKEN);
      formData.append('action', 'report_review');
      formData.append('review_id', button.dataset.reviewId);
      formData.append('reason', result.value.trim());
      try {
        const response = await fetch(url.href, { method: 'POST', body: formData,
          signal: controller.signal,
          headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        if (!active) return;
        if (response.redirected || !response.headers.get('Content-Type')?.includes('application/json'))
          throw new Error('Report response unavailable');
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.message || 'Report failed');
        button.disabled = true;
        button.textContent = 'Reported';
        window.FixItSwalDark.fire({ icon: 'success', title: 'Report submitted', text: 'Thanks for flagging this review. Our team will review it.' });
      } catch (error) {
        if (active && error.name !== 'AbortError') {
          button.disabled = false;
          window.FixItSwalDark.fire({ icon: 'error', title: 'Could not submit report', text: 'Please try again.' });
        }
      }
    }, { signal: controller.signal });
  }

  const canvas = main.querySelector('#jobsChart');
  if (canvas) {
    const chartData = JSON.parse(main.querySelector('#workerReportChartData')?.textContent || '{}');
    const chart = document.createElement('div');
    chart.className = 'worker-jobs-bars';
    chart.setAttribute('role', 'img');
    chart.setAttribute('aria-label', 'Completed jobs by month: ' + (chartData.labels || []).map((label, index) => `${label}: ${chartData.jobs?.[index] || 0}`).join(', '));
    const max = Math.max(1, ...(chartData.jobs || []));
    (chartData.labels || []).forEach((label, index) => {
      const column = document.createElement('div');
      column.className = 'worker-jobs-bar-column';
      const count = Math.max(0, Number(chartData.jobs?.[index]) || 0);
      const value = document.createElement('strong'); value.textContent = String(count);
      const bar = document.createElement('span'); bar.className = 'worker-jobs-bar'; bar.style.height = `${Math.max(3, count / max * 100)}%`;
      const caption = document.createElement('small'); caption.textContent = label;
      column.append(value, bar, caption); chart.append(column);
    });
    canvas.replaceWith(chart);
  }
  return () => { active = false; controller.abort(); if (reportDialogOpen) window.Swal?.close(); };
}
