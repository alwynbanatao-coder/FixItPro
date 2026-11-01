/** FixItPro dispatch: one server deadline, read-only polling, explicit worker actions. */
(function () {
  'use strict';
  const POLL_MS = 4000;
  const BASE_URL = window.FIXITPRO_BASE_URL || '/Skilledworkers2';
  const CSRF_TOKEN = window.FIXITPRO_CSRF_TOKEN || '';
  const modal = document.getElementById('incomingJobModal');
  const accept = document.getElementById('btnDispatchAccept');
  const decline = document.getElementById('btnDispatchDecline');
  const list = document.getElementById('workerRequestList');
  const status = document.getElementById('dispatchStatus');
  const modalStatus = document.getElementById('dispatchModalStatus');
  let requests = [], activeBooking = null, submitting = false, inFlight = false;
  let generation = 0, controller = null, listHtml = null;
  let serverAnchor = Number(window.FIXITPRO_SERVER_NOW_MS || 0), monotonicAnchor = performance.now();
  const dismissed = new Set(), announced = new Set();
  for (const [key, target] of [['dismissed', dismissed], ['announced', announced]]) {
    try { JSON.parse(sessionStorage.getItem('fixitpro-dispatch-' + key) || '[]').forEach(id => target.add(Number(id))); } catch (_) {}
  }
  function persist() {
    try {
      sessionStorage.setItem('fixitpro-dispatch-dismissed', JSON.stringify([...dismissed]));
      sessionStorage.setItem('fixitpro-dispatch-announced', JSON.stringify([...announced]));
    } catch (_) {}
  }
  function serverNow() { return serverAnchor + performance.now() - monotonicAnchor; }
  function remaining(booking) { return Math.max(0, Math.ceil((Date.parse(booking.expires_at) - serverNow()) / 1000)); }
  function message(text) {
    if (status) { status.hidden = !text; status.textContent = text; }
    if (modalStatus) modalStatus.textContent = text;
  }
  function buttons() {
    const expired = !activeBooking || remaining(activeBooking) <= 0;
    if (accept) accept.disabled = submitting || expired;
    if (decline) decline.disabled = submitting || expired;
    if (accept) accept.textContent = submitting ? 'Please wait…' : 'Accept Job';
    if (decline) decline.textContent = 'Decline';
  }
  function hideDispatchModal(dismiss = true) {
    if (submitting) return;
    if (dismiss && activeBooking) { dismissed.add(activeBooking.id); persist(); }
    activeBooking = null;
    modal?.classList.remove('active'); modal?.setAttribute('aria-hidden', 'true');
  }
  function showDispatchModal(booking) {
    if (!booking || remaining(booking) <= 0 || submitting) return;
    activeBooking = booking;
    const fields = { modalClientName: booking.customer_name, modalServiceName: booking.service_name,
      modalScheduledTime: booking.scheduled_time, modalAddress: booking.address,
      modalEstimatedFee: '₱' + Number(booking.estimated_fee || 0).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2}),
      modalNotes: booking.notes || '' };
    for (const [id, text] of Object.entries(fields)) { const element = document.getElementById(id); if (element) element.textContent = text || ''; }
    const notesRow = document.getElementById('modalNotesRow'); if (notesRow) notesRow.style.display = booking.notes ? 'flex' : 'none';
    if (!announced.has(booking.id)) { announced.add(booking.id); persist(); playDispatchChime(); }
    modal?.classList.add('active'); modal?.setAttribute('aria-hidden', 'false');
    tick();
  }
  function openRequest(id) {
    const request = requests.find(b => Number(b.id) === Number(id));
    if (request) showDispatchModal(request); else { message('This request changed. Refreshing the list.'); pollDispatch(); }
  }
  function tick() {
    let refresh = false;
    for (const card of document.querySelectorAll('[data-request-id][data-dispatch-deadline]')) {
      const disabled = submitting || Date.parse(card.dataset.dispatchDeadline) <= serverNow();
      card.querySelectorAll('button').forEach(button => { button.disabled = disabled; });
    }
    if (activeBooking) {
      const seconds = remaining(activeBooking);
      const timer = document.getElementById('modalTimerVal');
      if (timer) timer.textContent = `${Math.floor(seconds / 3600).toString().padStart(2,'0')}:${Math.floor(seconds % 3600 / 60).toString().padStart(2,'0')}:${(seconds % 60).toString().padStart(2,'0')}`;
      buttons();
      if (seconds <= 0 && !submitting) {
        if (modalStatus) modalStatus.textContent = 'Request expired. Refreshing requests…';
        refresh = true;
      }
    }
    if (refresh) pollDispatch();
  }
  async function pollDispatch() {
    if (inFlight || submitting) return;
    inFlight = true;
    const version = generation, started = performance.now();
    controller = new AbortController();
    const pollController = controller;
    let timedOut = false;
    const timeout = setTimeout(() => { timedOut = true; pollController.abort(); }, 12000);
    try {
      const response = await fetch(`${BASE_URL}/api/worker_dispatch.php`, {cache:'no-store', signal:controller.signal, headers:{Accept:'application/json'}});
      const data = await response.json();
      if (version !== generation || submitting) return;
      if (!response.ok || !data.success || !Array.isArray(data.requests) || !Number.isFinite(data.server_time_ms)) throw new Error(data.error || 'Could not refresh booking requests.');
      const received = performance.now();
      serverAnchor = data.server_time_ms + (received - started) / 2; monotonicAnchor = received;
      requests = data.requests;
      const ids = new Set(requests.map(b => b.id));
      for (const id of dismissed) if (!ids.has(id)) dismissed.delete(id);
      persist();
      if (list && typeof data.requests_html === 'string' && data.requests_html !== listHtml) {
        list.innerHTML = data.requests_html; listHtml = data.requests_html;
      }
      const notice = document.getElementById('pendingRequestNotice');
      if (notice) { notice.hidden = requests.length === 0; const count = document.getElementById('pendingRequestNoticeCount'); if (count) count.textContent = requests.length; }
      message('');
      if (activeBooking) {
        const refreshed = requests.find(b => b.id === activeBooking.id);
        if (refreshed) activeBooking = refreshed; else hideDispatchModal(false);
      }
      if (!activeBooking) {
        const next = requests.find(b => !dismissed.has(b.id) && remaining(b) > 0);
        if (next) showDispatchModal(next);
      }
      tick();
    } catch (error) {
      if ((error.name !== 'AbortError' || timedOut) && version === generation) message('Could not refresh booking requests. Your requests have not been changed; retrying.');
    } finally { clearTimeout(timeout); inFlight = false; }
  }
  async function act(action, reason = 'Declined by worker') {
    if (!activeBooking || submitting) return;
    if (remaining(activeBooking) <= 0) { tick(); return; }
    const booking = activeBooking;
    submitting = true; generation++; controller?.abort(); buttons();
    const actionController = new AbortController();
    const timeout = setTimeout(() => actionController.abort(), 15000);
    try {
      const response = await fetch(`${BASE_URL}/api/job_action.php`, {method:'POST', signal:actionController.signal, headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF_TOKEN},
        body:JSON.stringify({action,booking_id:booking.id,reason,csrf_token:CSRF_TOKEN})});
      const result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.error || 'Request could not be updated.');
      // Reload authoritative forms, list, badges and active-job controls together.
      dismissed.add(booking.id); persist(); window.location.reload();
    } catch (error) {
      message(error.name === 'AbortError' ? 'The request timed out. Refresh the list to confirm its status before retrying.' : (error.message || 'Could not update this request. Check your connection and retry.'));
    } finally { clearTimeout(timeout); submitting = false; buttons(); }
  }
  const acceptJob = () => act('accept');
  const rejectJob = reason => act('decline', reason || 'Declined by worker');
  async function confirmAction(action) {
    if (!activeBooking || submitting || remaining(activeBooking) <= 0) return;
    const confirmedBookingId = activeBooking.id;
    if (typeof SwalDark !== 'undefined') {
      const result = await SwalDark.fire({title:action === 'accept' ? 'Accept Booking?' : 'Decline Booking',
        text:action === 'accept' ? 'Commit to this scheduled service time?' : 'Please provide a reason for declining.',
        input:action === 'accept' ? undefined : 'textarea', showCancelButton:true,
        confirmButtonText:action === 'accept' ? 'Yes, Accept' : 'Decline Job',
        preConfirm:action === 'accept' ? undefined : value => { if (!value?.trim()) { Swal.showValidationMessage('A reason is required.'); return false; } return value.trim(); }});
      if (result.isConfirmed) {
        if (!activeBooking || activeBooking.id !== confirmedBookingId) {
          message('The request changed while confirmation was open. Please review the current request.');
          return;
        }
        action === 'accept' ? acceptJob() : rejectJob(result.value);
      }
    } else if (action === 'accept' && window.confirm('Accept this scheduled booking?')) acceptJob();
    else if (action === 'decline') { const reason = window.prompt('Reason for declining:'); if (reason?.trim()) rejectJob(reason.trim()); }
  }
  accept?.addEventListener('click', () => confirmAction('accept'));
  decline?.addEventListener('click', () => confirmAction('decline'));
  document.getElementById('btnDispatchClose')?.addEventListener('click', () => hideDispatchModal());
  document.addEventListener('keydown', event => { if (event.key === 'Escape') hideDispatchModal(); });
  let pollTimer, tickTimer;
  function start() {
    initArrivalVerification();
    const form = document.getElementById('travelStartForm');
    form?.addEventListener('submit', async event => {
      event.preventDefault();
      if (form.dataset.travelEligible !== '1' || form.dataset.submitting === '1') return;
      form.dataset.submitting = '1';
      const button = document.getElementById('btnStartTravel'); if (button) button.disabled = true;
      let confirmed = false;
      try {
        if (typeof SwalDark !== 'undefined') {
          const first = await SwalDark.fire({title:'Start travelling to client location?',icon:'question',showCancelButton:true,confirmButtonText:'Continue'});
          if (first.isConfirmed) confirmed = (await SwalDark.fire({title:'Final confirmation',text:'Start travel and enable booking-specific tracking?',icon:'warning',showCancelButton:true,confirmButtonText:'Yes, proceed'})).isConfirmed;
        } else confirmed = window.confirm('Start travelling to client location?') && window.confirm('Enable booking-specific tracking?');
        if (confirmed) { if (button) button.textContent = 'Starting travel…'; HTMLFormElement.prototype.submit.call(form); }
      } finally {
        if (!confirmed) { form.dataset.submitting = '0'; if (button) button.disabled = false; }
      }
    });
    pollDispatch(); pollTimer = setInterval(pollDispatch, POLL_MS); tickTimer = setInterval(tick, 1000);
  }
  window.addEventListener('pagehide', () => { clearInterval(pollTimer); clearInterval(tickTimer); controller?.abort(); });
  window.FixItProWorkerDashboard = {pollDispatch, showDispatchModal, hideDispatchModal, openRequest, acceptJob, rejectJob, playDispatchChime};
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
  function playDispatchChime() {
    try {
      const audioElement = document.getElementById('dispatchChimeAudio');
      if (audioElement) {
        audioElement.currentTime = 0;
        const playPromise = audioElement.play();
        if (playPromise !== undefined) {
          playPromise.catch(() => playWebAudioFallback());
        }
      } else {
        playWebAudioFallback();
      }
    } catch (e) {
      playWebAudioFallback();
    }
  }

  function playWebAudioFallback() {
    try {
      const AudioCtx = window.AudioContext || window.webkitAudioContext;
      if (!AudioCtx) return;
      const ctx = new AudioCtx();
      const now = ctx.currentTime;

      // Note 1: D5 (587.33 Hz)
      const osc1 = ctx.createOscillator();
      const gain1 = ctx.createGain();
      osc1.type = 'sine';
      osc1.frequency.setValueAtTime(587.33, now);
      gain1.gain.setValueAtTime(0.35, now);
      gain1.gain.exponentialRampToValueAtTime(0.001, now + 0.5);
      osc1.connect(gain1);
      gain1.connect(ctx.destination);
      osc1.start(now);
      osc1.stop(now + 0.55);

      // Note 2: A5 (880.00 Hz)
      const osc2 = ctx.createOscillator();
      const gain2 = ctx.createGain();
      osc2.type = 'sine';
      osc2.frequency.setValueAtTime(880.0, now + 0.12);
      gain2.gain.setValueAtTime(0.4, now + 0.12);
      gain2.gain.exponentialRampToValueAtTime(0.001, now + 0.85);
      osc2.connect(gain2);
      gain2.connect(ctx.destination);
      osc2.start(now + 0.12);
      osc2.stop(now + 0.9);
    } catch (e) {
      console.warn('Audio chime fallback error:', e);
    }
  }


})();

// An arrival declaration only requests verification; the server authorizes the transition.
function initArrivalVerification() {
  const form = document.getElementById('arrivalGpsForm');
  if (!form) return;
  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (form.dataset.submitting === '1') return;
    form.dataset.submitting = '1';
    const button = form.querySelector('button');
    const feedback = document.getElementById('arrivalFeedback');
    const label = button.textContent;
    button.disabled = true;
    let submitted = false;
    try {
      let confirmed;
      if (typeof SwalDark !== 'undefined') {
        const first = await SwalDark.fire({title:"Verify your arrival?",text:'Use a fresh GPS fix at the service destination.',showCancelButton:true,confirmButtonText:'Continue'});
        confirmed = first.isConfirmed && (await SwalDark.fire({title:'Final confirmation',text:'Request server verification of arrival?',showCancelButton:true,confirmButtonText:'Verify arrival'})).isConfirmed;
      } else confirmed = window.confirm('Verify your arrival by GPS?') && window.confirm('Request server verification?');
      if (!confirmed) return;
      button.textContent = 'Verifying GPS…';
      feedback.textContent = 'Getting a fresh location. Allow GPS access when prompted.';
      if (window.isSecureContext === false) throw new Error('GPS requires HTTPS or a trusted localhost origin. Use a secure site address on your phone.');
      if (!navigator.geolocation) throw new Error('GPS is unavailable in this browser.');
      const position = await new Promise((resolve, reject) => navigator.geolocation.getCurrentPosition(resolve, error => reject(new Error(window.FixItWorkerLocation?.describeError(error) || 'GPS is unavailable or permission was denied.')), {enableHighAccuracy:true,maximumAge:0,timeout:15000}));
      const response = await fetch(form.getAttribute('action').replace(/booking\.php$/, 'geofence.php'), {
        method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify({booking_id:Number(form.elements.id.value),travel_started_at_ms:Number(form.dataset.travelSession),csrf_token:form.elements.csrf_token.value,lat:position.coords.latitude,lng:position.coords.longitude,accuracy:position.coords.accuracy,timestamp:position.timestamp})
      });
      const result = await response.json();
      // A cached/out-of-order fix may already be stored. Arrival still independently
      // rechecks the newest session-bound server evidence; never bypass a revoked session.
      if ((!response.ok || !result.success) && !(response.status === 409 && result.stop_tracking === false)) throw new Error(result.error || 'GPS update failed.');
      feedback.textContent = 'Verifying the latest authorized GPS evidence on the server…';
      submitted = true;
      HTMLFormElement.prototype.submit.call(form);
    } catch (error) {
      feedback.textContent = (error.message || 'Could not verify arrival.') + ' Retry GPS or request Manual Confirmation below. No booking status was changed.';
      const details = document.getElementById('manualArrivalDetails'); if (details) details.open = true;
    } finally {
      if (!submitted) { form.dataset.submitting = '0'; button.disabled = false; button.textContent = label; }
    }
  });
}
