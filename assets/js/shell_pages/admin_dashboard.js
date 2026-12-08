const chartUrl = 'https://cdn.jsdelivr.net/npm/chart.js';
let chartLoad;

function ensureChart() {
  if (window.Chart) return Promise.resolve();
  if (chartLoad) return chartLoad;
  chartLoad = new Promise((resolve, reject) => {
    const script = document.createElement('script');
    script.src = chartUrl;
    const timeout = setTimeout(() => { script.remove(); reject(new Error('Chart library timed out')); }, 10000);
    script.onload = () => { clearTimeout(timeout); window.Chart ? resolve() : reject(new Error('Chart library unavailable')); };
    script.onerror = () => { clearTimeout(timeout); script.remove(); reject(new Error('Chart library failed to load')); };
    document.head.appendChild(script);
  }).catch(error => { chartLoad = null; throw error; });
  return chartLoad;
}

export async function mount(main) {
  const controller = new AbortController();
  let active = true;
  let initialized = false;
  const charts = [];
  const recent = main.querySelector('#admin-recent-bookings');
  const expand = main.querySelector('#adminRecentExpand');
  if (recent && expand) {
    recent.dataset.collapsed = '1';
    expand.addEventListener('click', () => {
      const expanded = recent.dataset.collapsed === '1';
      recent.dataset.collapsed = expanded ? '0' : '1';
      expand.setAttribute('aria-expanded', String(expanded));
      expand.textContent = expanded ? 'Show fewer bookings' : `Show ${Math.max(0, recent.querySelectorAll('tbody tr').length - 3)} more bookings`;
    }, { signal: controller.signal });
  }

  const fallback = id => {
    const canvas = main.querySelector('#' + id);
    if (!canvas) return;
    canvas.hidden = true;
    canvas.parentElement?.querySelector('[data-chart-fallback]')?.removeAttribute('hidden');
  };
  const render = async () => {
    if (initialized) return;
    initialized = true;
    try { await ensureChart(); } catch { fallback('trendChart'); fallback('serviceChart'); return; }
    if (!active || !main.isConnected) return;
    const data = JSON.parse(main.querySelector('#adminChartData')?.textContent || '{}');
    const light = document.documentElement.getAttribute('data-theme') === 'light';
    const text = light ? '#475569' : '#8B949E';
    const grid = light ? 'rgba(0,0,0,.06)' : 'rgba(128,128,128,.1)';
    const trend = main.querySelector('#trendChart');
    try {
      if (trend) charts.push(new window.Chart(trend, {
        type: 'line',
        data: { labels: data.trendLabels || [], datasets: [{ label: 'Bookings', data: data.trendCounts || [],
          borderColor: '#EA580C', backgroundColor: 'rgba(234,88,12,.12)', borderWidth: 2,
          fill: true, tension: .4, pointBackgroundColor: '#EA580C', pointRadius: 4 }] },
        options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
          scales: { x: { grid: { color: grid }, ticks: { color: text } },
            y: { grid: { color: grid }, ticks: { color: text } } } }
      }));
    } catch { fallback('trendChart'); }
    const service = main.querySelector('#serviceChart');
    try {
      if (service) charts.push(new window.Chart(service, {
        type: 'doughnut',
        data: { labels: data.serviceLabels || [], datasets: [{ data: data.serviceCounts || [],
          backgroundColor: ['#3B82F6', '#10B981', '#8B5CF6', '#F59E0B', '#EF4444', '#06B6D4'],
          borderWidth: 0, hoverOffset: 6 }] },
        options: { responsive: true, maintainAspectRatio: false,
          plugins: { legend: { position: 'bottom', labels: { color: text, boxWidth: 12, padding: 10 } } } }
      }));
    } catch { fallback('serviceChart'); }
  };
  const trends = main.querySelector('#adminTrends');
  if (trends) {
    trends.addEventListener('toggle', () => { if (trends.open) requestAnimationFrame(render); }, { signal: controller.signal });
    if (trends.open) requestAnimationFrame(render);
  } else {
    requestAnimationFrame(render);
  }
  return () => { active = false; controller.abort(); charts.forEach(chart => chart.destroy()); };
}
