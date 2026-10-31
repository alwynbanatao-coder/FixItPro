/**
 * FixItPro - Worker Dispatch Reception & Active Job Dashboard
 * assets/js/worker_dashboard.js
 */

(function () {
  'use strict';

  // State
  let pollInterval = null;
  let countdownInterval = null;
  let remainingSeconds = 0;
  let activeBooking = null;
  let isModalOpen = false;
  let isSubmitting = false;

  const POLL_MS = 4000;
  const CSRF_TOKEN = window.FIXITPRO_CSRF_TOKEN || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
  const BASE_URL = window.FIXITPRO_BASE_URL || '/Skilledworkers2';

  // Elements
  const modalOverlay = document.getElementById('incomingJobModal');
  const timerVal = document.getElementById('modalTimerVal');
  const clientName = document.getElementById('modalClientName');
  const serviceName = document.getElementById('modalServiceName');
  const serviceIcon = document.getElementById('modalServiceIcon');
  const scheduledTime = document.getElementById('modalScheduledTime');
  const addressVal = document.getElementById('modalAddress');
  const feeVal = document.getElementById('modalEstimatedFee');
  const notesRow = document.getElementById('modalNotesRow');
  const notesVal = document.getElementById('modalNotes');
  const btnAccept = document.getElementById('btnDispatchAccept');
  const btnDecline = document.getElementById('btnDispatchDecline');
  const idleWidgets = document.getElementById('idleDashboardWidgets');
  const activeJobHandoff = document.getElementById('activeJobHandoffSection');

  /**
   * Play high-clarity notification chime
   */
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

  /**
   * Format seconds to MM:SS
   */
  function formatTime(sec) {
    const m = Math.floor(sec / 60);
    const s = sec % 60;
    return `${m < 10 ? '0' : ''}${m}:${s < 10 ? '0' : ''}${s}`;
  }

  /**
   * Start 1-second countdown interval
   */
  function startCountdown(initialSec) {
    if (countdownInterval) clearInterval(countdownInterval);
    remainingSeconds = Math.max(0, initialSec);
    if (timerVal) timerVal.textContent = formatTime(remainingSeconds);

    countdownInterval = setInterval(() => {
      remainingSeconds--;
      if (timerVal) timerVal.textContent = formatTime(Math.max(0, remainingSeconds));

      if (remainingSeconds <= 0) {
        clearInterval(countdownInterval);
        countdownInterval = null;
        if (activeBooking && !isSubmitting) {
          handleTimeoutReject();
        }
      }
    }, 1000);
  }

  function stopCountdown() {
    if (countdownInterval) {
      clearInterval(countdownInterval);
      countdownInterval = null;
    }
  }

  /**
   * Trigger incoming dispatch modal
   */
  function showDispatchModal(booking) {
    activeBooking = booking;
    isModalOpen = true;

    // Pause polling while modal is active
    stopPolling();

    // Populate fields
    if (clientName) clientName.textContent = booking.customer_name || 'Client';
    if (serviceName) serviceName.textContent = booking.service_name || 'Service Request';
    if (scheduledTime) scheduledTime.textContent = booking.scheduled_time || 'Immediate Request';
    if (addressVal) addressVal.textContent = booking.address || 'Bacolod City';
    if (feeVal) feeVal.textContent = '₱' + Number(booking.estimated_fee || 0).toLocaleString('en-US', { minimumFractionDigits: 2 });

    if (notesVal && notesRow) {
      if (booking.notes && booking.notes.trim()) {
        notesVal.textContent = booking.notes;
        notesRow.style.display = 'flex';
      } else {
        notesRow.style.display = 'none';
      }
    }

    // Audio chime
    playDispatchChime();

    // Start live countdown
    startCountdown(booking.remaining_seconds || 300);

    // Show modal
    if (modalOverlay) {
      modalOverlay.classList.add('active');
      modalOverlay.setAttribute('aria-hidden', 'false');
    }
  }

  function hideDispatchModal() {
    isModalOpen = false;
    activeBooking = null;
    stopCountdown();

    if (modalOverlay) {
      modalOverlay.classList.remove('active');
      modalOverlay.setAttribute('aria-hidden', 'true');
    }

    // Reset button states
    if (btnAccept) {
      btnAccept.disabled = false;
      btnAccept.innerHTML = '<span>✓</span> Accept Job';
    }
    if (btnDecline) {
      btnDecline.disabled = false;
      btnDecline.textContent = 'Decline';
    }
  }

  /**
   * Short-polling loop to api/worker_dispatch.php
   */
  async function pollDispatch() {
    if (isModalOpen || isSubmitting) return;

    try {
      const response = await fetch(`${BASE_URL}/api/worker_dispatch.php`, {
        cache: 'no-store',
        headers: {
          'Accept': 'application/json'
        }
      });

      if (!response.ok) return;

      const data = await response.json();
      if (data && data.success && data.has_pending && data.booking) {
        showDispatchModal(data.booking);
      }
    } catch (err) {
      console.warn('Dispatch poll notice:', err);
    }
  }

  function startPolling() {
    if (pollInterval) clearInterval(pollInterval);
    pollInterval = setInterval(pollDispatch, POLL_MS);
  }

  function stopPolling() {
    if (pollInterval) {
      clearInterval(pollInterval);
      pollInterval = null;
    }
  }

  /**
   * Accept incoming job
   */
  async function acceptJob() {
    if (!activeBooking || isSubmitting) return;
    isSubmitting = true;

    if (btnAccept) {
      btnAccept.disabled = true;
      btnAccept.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Accepting...';
    }
    if (btnDecline) btnDecline.disabled = true;

    try {
      const payload = {
        action: 'accept',
        booking_id: activeBooking.id,
        csrf_token: CSRF_TOKEN
      };

      const res = await fetch(`${BASE_URL}/api/job_action.php`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': CSRF_TOKEN
        },
        body: JSON.stringify(payload)
      });

      const result = await res.json();

      if (res.ok && result.success) {
        const acceptedBooking = result.booking || activeBooking;
        const dirUrl = result.directions_url || getDirectionsUrl(acceptedBooking);

        hideDispatchModal();
        transitionToActiveJob(acceptedBooking, dirUrl);

        if (window.SwalToast) {
          SwalToast.fire({ icon: 'success', title: 'Job Accepted! You are now on active dispatch.' });
        }
      } else {
        const errMsg = result.error || 'Could not accept job. It may have expired or been re-routed.';
        if (window.SwalToast) {
          SwalToast.fire({ icon: 'error', title: errMsg });
        } else {
          console.warn('Accept job error:', errMsg);
        }
        hideDispatchModal();
        startPolling();
      }
    } catch (err) {
      console.error('Accept job error:', err);
      if (window.SwalToast) {
        SwalToast.fire({ icon: 'error', title: 'Network error while accepting booking.' });
      }
      hideDispatchModal();
      startPolling();
    } finally {
      isSubmitting = false;
    }
  }

  /**
   * Reject incoming job
   */
  async function rejectJob(reason = 'Declined by worker') {
    if (!activeBooking || isSubmitting) return;
    isSubmitting = true;

    if (btnDecline) {
      btnDecline.disabled = true;
      btnDecline.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Declining...';
    }
    if (btnAccept) btnAccept.disabled = true;

    try {
      const payload = {
        action: 'reject',
        booking_id: activeBooking.id,
        reason: reason,
        csrf_token: CSRF_TOKEN
      };

      const res = await fetch(`${BASE_URL}/api/job_action.php`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': CSRF_TOKEN
        },
        body: JSON.stringify(payload)
      });

      const result = await res.json();
      hideDispatchModal();

      if (window.SwalToast) {
        SwalToast.fire({ icon: 'info', title: 'Job declined. Re-routing dispatch.' });
      }

      // Resume polling
      startPolling();
    } catch (err) {
      console.error('Reject job error:', err);
      hideDispatchModal();
      startPolling();
    } finally {
      isSubmitting = false;
    }
  }

  function handleTimeoutReject() {
    rejectJob('5-minute countdown expired (auto-timeout)');
  }

  function getDirectionsUrl(b) {
    const dest = (b.lat && b.lng) ? `${b.lat},${b.lng}` : `${b.address || 'Bacolod City'}, Bacolod City`;
    return `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(dest)}`;
  }

  /**
   * Seamless transition to Active Job View without full reload
   */
  function transitionToActiveJob(b, directionsUrl) {
    // 1. Hide idle widgets
    if (idleWidgets) {
      idleWidgets.classList.add('is-hidden');
    }

    // 2. Render Active Job Card
    if (activeJobHandoff) {
      const custName = document.getElementById('activeJobCustomerName');
      const sName = document.getElementById('activeJobServiceName');
      const addr = document.getElementById('activeJobAddress');
      const dirBtn = document.getElementById('btnActiveJobDirections');
      const chatBtn = document.getElementById('btnActiveJobChat');
      const phoneLink = document.getElementById('activeJobPhoneLink');

      if (custName) custName.textContent = b.customer_name || 'Customer';
      if (sName) sName.textContent = b.service_name || 'Active Service';
      if (addr) addr.textContent = b.address || 'Bacolod City';
      if (dirBtn) dirBtn.href = directionsUrl || getDirectionsUrl(b);
      if (chatBtn) chatBtn.href = `${BASE_URL}/chat.php?booking_id=${b.id}`;

      if (phoneLink) {
        if (b.customer_phone) {
          phoneLink.href = `tel:${b.customer_phone}`;
          phoneLink.textContent = `Call ${b.customer_phone}`;
          phoneLink.style.display = 'inline-flex';
        } else {
          phoneLink.style.display = 'none';
        }
      }

      activeJobHandoff.style.display = 'block';
      activeJobHandoff.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }

  // Bind Event Listeners
  if (btnAccept) {
    btnAccept.addEventListener('click', (e) => {
      e.preventDefault();
      acceptJob();
    });
  }

  if (btnDecline) {
    btnDecline.addEventListener('click', (e) => {
      e.preventDefault();
      rejectJob('Declined by worker');
    });
  }

  // Export functions to window for testing / manual triggering
  window.FixItProWorkerDashboard = {
    pollDispatch,
    showDispatchModal,
    hideDispatchModal,
    acceptJob,
    rejectJob,
    transitionToActiveJob,
    playDispatchChime
  };

  // Start short polling on page load
  document.addEventListener('DOMContentLoaded', () => {
    startPolling();
  });

})();
