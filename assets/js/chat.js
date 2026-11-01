(() => {
  'use strict';
  const cfg = window.FIXITPRO_CHAT;
  if (!cfg) return;
  const form = document.getElementById('chatForm'), input = document.getElementById('messageInput');
  const feed = document.getElementById('chatMessages'), status = document.getElementById('chatStatus');
  const button = form.querySelector('button[type=submit]');
  const storageKey = `fixitpro-chat:${cfg.user_id}:${cfg.booking_id}`;
  let lastId = 0, pending = null, sending = false, fetching = false, active = true, authorized = true;
  let timer = null, pollController = null, sendController = null, sendError = '';
  const seen = new Set();
  try { const saved = JSON.parse(sessionStorage.getItem(storageKey) || 'null'); if (saved) { input.value = typeof saved.draft === 'string' ? saved.draft : ''; pending = saved.pending || null; } } catch (_) {}
  const persist = () => { try { if (input.value || pending) sessionStorage.setItem(storageKey, JSON.stringify({ draft: input.value, pending })); else sessionStorage.removeItem(storageKey); } catch (_) {} };
  input.addEventListener('input', persist);
  function notice(message) { status.textContent = message; status.hidden = !message; }
  function append(message) {
    const id = Number(message.id); if (!Number.isSafeInteger(id) || id < 1 || seen.has(id)) return;
    seen.add(id);
    const row = document.createElement('div'); row.dataset.messageId = String(id);
    row.style.cssText = `display:flex;flex-direction:column;max-width:80%;align-self:${message.is_mine ? 'flex-end' : 'flex-start'}`;
    const bubble = document.createElement('div'); bubble.className = message.is_mine ? 'chat-bubble-mine' : 'chat-bubble-theirs';
    bubble.style.cssText = 'padding:.75rem 1.15rem;margin-bottom:3px;line-height:1.45;font-size:.9rem;overflow-wrap:anywhere'; bubble.textContent = message.message;
    const time = document.createElement('small'); time.style.cssText = 'color:var(--text-muted);font-size:.68rem'; time.textContent = message.time || '';
    row.append(bubble, time);
    // A send acknowledgement can arrive ahead of an older poll response.
    const last = feed.lastElementChild;
    const next = Number(last?.dataset.messageId || 0) > id
      ? [...feed.querySelectorAll('[data-message-id]')].find(el => Number(el.dataset.messageId) > id) : null;
    if (next) feed.insertBefore(row,next); else feed.appendChild(row);
  }
  async function request(url, options = {}, sendingRequest = false) {
    const controller = new AbortController(); if (sendingRequest) sendController = controller; else pollController = controller;
    const timeout = setTimeout(() => controller.abort(), 12000);
    try {
      const response = await fetch(url, { ...options, credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
      let data; try { data = await response.json(); } catch (_) { throw new Error('Chat could not confirm the response. Keep your draft and try again.'); }
      if ([401,403].includes(response.status)) { authorized = false; button.disabled = true; }
      if (!response.ok || data.success !== true) throw new Error(data.error || 'Chat is temporarily unavailable.');
      return data;
    } finally { clearTimeout(timeout); }
  }
  async function poll() {
    if (!active || !authorized || fetching || document.hidden) return;
    fetching = true;
    try {
      const data = await request(`${cfg.base_url}/api/chat.php?action=fetch&booking_id=${cfg.booking_id}&last_id=${lastId}`);
      if (!active) return;
      const nearBottom = feed.scrollTop + feed.clientHeight >= feed.scrollHeight - 80;
      for (const message of data.messages || []) { append(message); lastId = Math.max(lastId, Number(message.id)); }
      if (nearBottom) feed.scrollTop = feed.scrollHeight;
      notice(sendError);
    } catch (_) { if (active) notice(authorized ? 'Messages could not refresh. Your draft is safe; we will retry.' : 'Chat access expired or is unavailable. Keep a copy of your draft and sign in again.'); }
    finally { fetching = false; if (active && authorized && !document.hidden) { clearTimeout(timer); timer = setTimeout(poll, 3000); } }
  }
  form.addEventListener('submit', async event => {
    event.preventDefault(); const text = input.value.trim(); if (!text || sending || !active || !authorized) return;
    if (!pending || pending.message !== text) { const bytes = new Uint8Array(16); crypto.getRandomValues(bytes); pending = { request_id: [...bytes].map(n => n.toString(16).padStart(2,'0')).join(''), message: text }; }
    const attempt = { ...pending }; persist(); sending = true; sendError = ''; button.disabled = true; form.setAttribute('aria-busy','true'); notice('Sending…');
    try {
      const data = await request(`${cfg.base_url}/api/chat.php?action=send&booking_id=${cfg.booking_id}`, { method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':cfg.csrf_token}, body:JSON.stringify(attempt) }, true);
      if (!active) return;
      append(data.message); feed.scrollTop = feed.scrollHeight;
      if (input.value.trim() === text) input.value = '';
      pending = null; persist(); notice(''); poll();
    } catch (error) { if (active) { sendError = ['AbortError','TypeError'].includes(error.name) ? 'Delivery is not confirmed. Your draft is safe. Check the conversation or retry this message.' : error.message; notice(sendError); persist(); } }
    finally { sending = false; if (active) { button.disabled = !authorized; form.removeAttribute('aria-busy'); input.focus(); } }
  });
  window.sendQuickReply = text => { if (sending) return; if (input.value.trim()) { notice('Your draft is still here. Send or clear it before choosing a quick reply.'); return; } input.value = text; persist(); form.requestSubmit(); };
  document.addEventListener('visibilitychange', () => { clearTimeout(timer); if (!document.hidden) poll(); });
  window.addEventListener('pagehide', () => { persist(); active = false; clearTimeout(timer); pollController?.abort(); sendController?.abort(); });
  window.addEventListener('pageshow', event => { if (event.persisted) { active = true; poll(); } });
  poll();
})();
