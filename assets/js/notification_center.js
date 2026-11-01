(() => {
  'use strict';
  const cfg = window.FIXITPRO_NOTIFICATIONS, button = document.getElementById('notifBtn');
  if (!cfg || !button) return;
  let lastId = Number(cfg.latest_id), sequence = 0, applied = 0, opening = false, acknowledging = false, polling = false, stopped = false, timer = null;
  const api = `${window.APP_BASE_URL || ''}/api/notify.php`;
  const safeUrl = url => { try { const parsed = new URL(url, location.origin); return parsed.origin === location.origin ? parsed.pathname + parsed.search + parsed.hash : '#'; } catch (_) { return '#'; } };
  function update(data, serial, announce = false) {
    if (stopped || serial < applied || !data || data.success !== true) return;
    applied = serial; const badge = document.getElementById('notifBadge');
    if (badge) { badge.textContent = String(data.unread); badge.style.display = Number(data.unread) ? 'inline-flex' : 'none'; }
    const fresh = (data.notifications || []).filter(n => Number(n.id) > lastId && Number(n.is_read) === 0);
    lastId = Math.max(lastId, Number(data.latest_id) || 0);
    window.dispatchEvent(new CustomEvent('notificationsRefreshed', {detail:data}));
    if (announce && fresh.length && window.FixItToast) {
      const newest = fresh[0]; const toast = window.FixItToast.show({type:'info',title:newest.title,message:newest.message || '',duration:8000});
      const content = toast.querySelector('.fixit-toast-content'), existing = content?.querySelector?.('.notification-toast-link');
      const link = existing || document.createElement('a'); link.className = 'notification-toast-link'; link.href = safeUrl(newest.url); link.textContent = 'Open'; link.style.cssText = 'display:inline-block;margin-top:.35rem;text-decoration:underline'; if (!existing) content?.appendChild(link);
    }
  }
  async function request(options = {}) {
    const serial = ++sequence, controller = new AbortController(), timeout = setTimeout(() => controller.abort(),12000);
    try {
      const response = await fetch(api,{...options,credentials:'same-origin',cache:'no-store',signal:controller.signal});
      const data = await response.json(); if (!response.ok || data.success !== true) { if (response.status === 401) stopped = true; throw new Error('Notifications could not be confirmed.'); }
      return {data,serial};
    } finally { clearTimeout(timeout); }
  }
  async function poll() {
    if (polling || acknowledging || stopped || document.hidden) return; polling = true;
    try { const result = await request(); update(result.data,result.serial,true); } catch (_) {} finally { polling = false; }
  }
  button.addEventListener('click',async () => {
    if (opening) return; opening = true; button.setAttribute('aria-busy','true');
    try {
      const {data,serial} = await request(); update(data,serial);
      const html = (data.notifications || []).map(n => `<div class="notif-modal-item"><div style="min-width:0;flex:1;overflow-wrap:anywhere"><a href="${escapeHtml(safeUrl(n.url))}" style="font-weight:${Number(n.is_read) ? 400 : 700}">${escapeHtml(n.title)}</a><div style="font-size:.82rem;margin-top:.3rem">${escapeHtml(n.message)}</div><small style="color:var(--text-muted)">${escapeHtml(n.created_at)}</small></div></div>`).join('');
      const result = await SwalDark.fire({title:'Notifications',html:html || 'You are all caught up.',showConfirmButton:Number(data.unread)>0,confirmButtonText:'Mark all as read',showCancelButton:true,cancelButtonText:'Close',width:'min(640px, calc(100vw - 2rem))',customClass:{popup:'notification-popup'}});
      if (result.isConfirmed && Number(data.latest_id)>0) {
        acknowledging = true;
        const body = new URLSearchParams({action:'read',through_id:String(data.latest_id),csrf_token:window.APP_CSRF_TOKEN || ''});
        const ack = await request({method:'POST',body}); update(ack.data,ack.serial);
      }
    } catch (_) { window.FixItToast?.error('Notifications unavailable','Read state was not confirmed. Please try again.'); }
    finally { opening = false; acknowledging = false; button.removeAttribute('aria-busy'); }
  });
  const start = () => { clearInterval(timer); if (!stopped && !document.hidden) timer = setInterval(poll,15000); };
  document.addEventListener('visibilitychange',() => { clearInterval(timer); if (!document.hidden) { poll(); start(); } });
  window.addEventListener('pagehide',() => { stopped = true; clearInterval(timer); });
  window.addEventListener('pageshow',e => { if (e.persisted) { stopped = false; start(); poll(); } });
  window.FixItNotifications = {refresh:poll}; start();
})();
