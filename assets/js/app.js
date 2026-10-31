// ============================================================
// FixItPro2 — General JS Utilities (SweetAlert2 edition)
// ============================================================

// ── Global HTML Escape Helper ───────────────────────────────
function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, (character) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'
  })[character]);
}

// ── SweetAlert2 Dynamic Theme Helper ────────────────────────
function getSwalThemeConfig() {
  const isLight = document.documentElement.getAttribute('data-theme') === 'light';
  return {
    background: isLight ? '#FFFFFF' : '#171E2E',
    color: isLight ? '#0F172A' : '#F1F5F9',
    confirmButtonColor: '#EA580C',
    cancelButtonColor: isLight ? '#E2E8F0' : '#1E273B',
  };
}

const SwalDark = {
  fire: (opts = {}) => {
    const theme = getSwalThemeConfig();
    const popupClass = 'sw-popup' + (opts.customClass?.popup ? ' ' + opts.customClass.popup : '');
    const confirmClass = 'sw-btn-confirm' + (opts.customClass?.confirmButton ? ' ' + opts.customClass.confirmButton : '');
    const cancelClass = 'sw-btn-cancel' + (opts.customClass?.cancelButton ? ' ' + opts.customClass.cancelButton : '');
    return Swal.fire({
      background: theme.background,
      color: theme.color,
      confirmButtonColor: opts.isDanger ? '#EF4444' : theme.confirmButtonColor,
      cancelButtonColor: theme.cancelButtonColor,
      ...opts,
      customClass: {
        ...(opts.customClass || {}),
        popup: popupClass,
        confirmButton: confirmClass,
        cancelButton: cancelClass,
      }
    });
  }
};

const SwalToast = {
  fire: (opts = {}) => {
    const theme = getSwalThemeConfig();
    const isMobile = window.innerWidth <= 768;
    return Swal.fire({
      toast: true,
      position: isMobile ? 'top' : 'top-end',
      showConfirmButton: false,
      timer: 4000,
      timerProgressBar: true,
      background: theme.background,
      color: theme.color,
      customClass: {
        popup: 'swal2-toast',
      },
      ...opts
    });
  }
};

document.addEventListener('DOMContentLoaded', () => {

  // ── Universal Password Visibility Toggle ──────────────────
  document.querySelectorAll('input[type="password"]').forEach(pwdInput => {
    if (pwdInput.closest('.password-toggle-wrapper')) return;

    const wrapper = document.createElement('div');
    wrapper.className = 'password-toggle-wrapper';
    pwdInput.parentNode.insertBefore(wrapper, pwdInput);
    wrapper.appendChild(pwdInput);

    const toggleBtn = document.createElement('button');
    toggleBtn.type = 'button';
    toggleBtn.className = 'password-toggle-btn';
    toggleBtn.setAttribute('aria-label', 'Toggle password visibility');
    toggleBtn.setAttribute('title', 'Show/Hide password');
    toggleBtn.innerHTML = `
      <svg class="eye-open" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
        <circle cx="12" cy="12" r="3"></circle>
      </svg>
      <svg class="eye-closed" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" style="display:none">
        <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
        <line x1="1" y1="1" x2="23" y2="23"></line>
      </svg>
    `;

    toggleBtn.addEventListener('click', (e) => {
      e.preventDefault();
      const isPassword = pwdInput.type === 'password';
      pwdInput.type = isPassword ? 'text' : 'password';
      const eyeOpen = toggleBtn.querySelector('.eye-open');
      const eyeClosed = toggleBtn.querySelector('.eye-closed');
      if (eyeOpen && eyeClosed) {
        eyeOpen.style.display = isPassword ? 'none' : 'block';
        eyeClosed.style.display = isPassword ? 'block' : 'none';
      }
    });

    wrapper.appendChild(toggleBtn);
  });

  // ── Light/dark theme toggle ──────────────────────────────
  const themeToggle = document.getElementById('themeToggle');
  const themeIconMoon = document.getElementById('themeIconMoon');
  const themeIconSun = document.getElementById('themeIconSun');
  const root = document.documentElement;
  const syncThemeIcon = () => {
    const isLight = root.getAttribute('data-theme') === 'light';
    if (themeIconSun) themeIconSun.style.display = isLight ? 'none' : 'block';
    if (themeIconMoon) themeIconMoon.style.display = isLight ? 'block' : 'none';
  };
  syncThemeIcon();
  themeToggle?.addEventListener('click', () => {
    const isLight = root.getAttribute('data-theme') === 'light';
    if (isLight) {
      root.setAttribute('data-theme', 'dark');
      localStorage.setItem('sw-theme', 'dark');
    } else {
      root.setAttribute('data-theme', 'light');
      localStorage.setItem('sw-theme', 'light');
    }
    syncThemeIcon();
    window.dispatchEvent(new Event('scroll'));
  });

  // ── Mobile Nav Toggle (public pages) ──────────────────────
  const navToggle = document.getElementById('navToggle');
  const navLinks = document.getElementById('navLinks');
  if (navToggle && navLinks) {
    navToggle.addEventListener('click', () => {
      const isOpen = navLinks.classList.toggle('open');
      navToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    });
  }

  // ── Sidebar Toggle (dashboard) ─────────────────────────────
  const sidebarToggle = document.getElementById('sidebarToggle');
  const sidebarClose = document.getElementById('sidebarClose');
  const sidebar = document.getElementById('sidebar');
  const sidebarOverlay = document.getElementById('sidebarOverlay');

  const openSidebar = () => {
    sidebar?.classList.add('open');
    sidebarOverlay?.classList.add('open');
    sidebarToggle?.setAttribute('aria-expanded', 'true');
  };
  const closeSidebar = () => {
    sidebar?.classList.remove('open');
    sidebarOverlay?.classList.remove('open');
    sidebarToggle?.setAttribute('aria-expanded', 'false');
  };

  const mobileMenuBtn = document.getElementById('mobileMenuBtn');

  sidebarToggle?.addEventListener('click', openSidebar);
  sidebarClose?.addEventListener('click', closeSidebar);
  sidebarOverlay?.addEventListener('click', closeSidebar);
  mobileMenuBtn?.addEventListener('click', openSidebar);

  // ── Scroll-activated navbar ────────────────────────────────
  const nav = document.getElementById('mainNav');
  if (nav) {
    window.addEventListener('scroll', () => {
      const isLight = root.getAttribute('data-theme') === 'light';
      nav.style.background = isLight
        ? (window.scrollY > 40 ? 'rgba(255,255,255,0.98)' : 'rgba(255,255,255,0.92)')
        : (window.scrollY > 40 ? 'rgba(7,11,20,0.98)' : 'rgba(7,11,20,0.85)');
    }, { passive: true });
  }

  // ── Animate on scroll ──────────────────────────────────────
  const observer = new IntersectionObserver((entries) => {
    entries.forEach(entry => {
      if (entry.isIntersecting) { entry.target.classList.add('animate-up'); observer.unobserve(entry.target); }
    });
  }, { threshold: 0.1 });
  document.querySelectorAll('[data-animate]').forEach(el => observer.observe(el));

  // ── Counters (stats section) ───────────────────────────────
  function animateCounter(el) {
    const target = parseInt(el.dataset.count, 10);
    const start = performance.now();
    const step = (now) => {
      const p = Math.min((now - start) / 1500, 1);
      const e = 1 - Math.pow(1 - p, 3);
      el.textContent = Math.floor(e * target).toLocaleString() + (el.dataset.suffix || '');
      if (p < 1) requestAnimationFrame(step);
    };
    requestAnimationFrame(step);
  }
  const cObs = new IntersectionObserver((entries) => {
    entries.forEach(entry => { if (entry.isIntersecting) { animateCounter(entry.target); cObs.unobserve(entry.target); } });
  }, { threshold: 0.5 });
  document.querySelectorAll('[data-count]').forEach(el => cObs.observe(el));

  // ── Convert .alert divs (visible or hidden) → Swal toasts ──
  document.querySelectorAll('.alert').forEach(el => {
    if (el.classList.contains('alert-persistent')) return;

    const type = el.classList.contains('alert-success') ? 'success'
      : el.classList.contains('alert-danger') ? 'error'
        : el.classList.contains('alert-warning') ? 'warning'
          : 'info';
    const msg = el.textContent.trim();
    if (msg) SwalToast.fire({ icon: type, title: msg });
    el.remove(); // always remove - Swal handles the display
  });

  // ── Form loading state ─────────────────────────────────────
  document.querySelectorAll('form[data-loading]').forEach(form => {
    form.addEventListener('submit', () => {
      const btn = form.querySelector('[type=submit]');
      if (btn) { btn.disabled = true; btn.dataset.originalText = btn.textContent; btn.textContent = 'Please wait…'; }
    });
  });

  // ── data-confirm → SweetAlert2 double confirm flow ───────
  document.querySelectorAll('[data-confirm]').forEach(el => {
    const isForm = el.tagName.toLowerCase() === 'form';
    const eventType = isForm ? 'submit' : 'click';
    
    el.addEventListener(eventType, async (e) => {
      if (isForm && !el.checkValidity()) {
        el.reportValidity();
        return;
      }
      if (el.form && !el.form.checkValidity()) {
        el.form.reportValidity();
        return;
      }

      e.preventDefault();

      const href = el.getAttribute('href');
      const msg = el.dataset.confirm || 'Are you sure?';
      const isDanger = el.classList.contains('btn-danger') || el.dataset.confirmDanger === 'true';

      const firstConfirm = await SwalDark.fire({
        title: isDanger ? 'Confirm action' : 'Please confirm',
        text: msg,
        icon: isDanger ? 'warning' : 'question',
        showCancelButton: true,
        confirmButtonText: 'Continue',
        cancelButtonText: 'Cancel',
        confirmButtonColor: isDanger ? '#EF4444' : '#EA580C',
        reverseButtons: true,
      });

      if (!firstConfirm.isConfirmed) return;

      const secondConfirm = await SwalDark.fire({
        title: 'Final confirmation',
        text: 'This action cannot be undone. Do you want to continue?',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: 'Yes, proceed',
        cancelButtonText: 'Go back',
        confirmButtonColor: '#EA580C',
        reverseButtons: true,
      });

      if (!secondConfirm.isConfirmed) return;

      if (href) {
        window.location.href = href;
        return;
      }

      if (isForm) {
        el.submit();
        return;
      }

      if (el.form) {
        el.form.submit();
        return;
      }

      if (el.type === 'submit') {
        el.click();
      }
    });
  });

  document.querySelectorAll('[data-confirm-danger]').forEach(el => {
    el.addEventListener('click', async (event) => {
      if (el.form && !el.form.checkValidity()) {
        el.form.reportValidity();
        return;
      }

      event.preventDefault();

      const msg = el.getAttribute('data-confirm-danger') || 'This action cannot be undone.';
      const confirmWord = el.getAttribute('data-confirm-word') || 'CONFIRM';
      const confirmed = await window.SW.confirmDangerous({
        title: 'Destructive action',
        text: msg,
        confirmWord,
        confirmButtonText: 'Confirm',
      });

      if (!confirmed) return;

      const href = el.getAttribute('href');
      if (href) {
        window.location.href = href;
        return;
      }

      if (el.form) {
        el.form.submit();
        return;
      }

      if (el.type === 'submit') {
        el.click();
      }
    });
  });

  // ── Status badge colours ───────────────────────────────────
  document.querySelectorAll('[data-status]').forEach(el => {
    const map = {
      pending: 'badge-warning',
      reschedule_requested: 'badge-warning',
      accepted: 'badge-primary',
      arrived: 'badge-info',
      in_progress: 'badge-primary',
      completed: 'badge-success',
      cancelled: 'badge-danger',
      declined: 'badge-danger',
    };
    el.classList.add('badge', map[el.dataset.status] || 'badge-neutral');
  });

  // ── Notification bell dropdown ─────────────────────────────
  const notifBtn = document.getElementById('notifBtn');
  if (notifBtn) {
    const apiUrl = `${window.APP_BASE_URL || ''}/api/notify.php`;

    notifBtn.addEventListener('click', async () => {
      try {
        const res = await fetch(apiUrl, { credentials: 'same-origin' });
        if (res.status === 401) {
          const result = await SwalDark.fire({
            icon: 'warning',
            title: 'Session expired',
            text: 'Sign in again to view your notifications.',
            confirmButtonText: 'Sign in',
            showCancelButton: true,
            cancelButtonText: 'Close'
          });
          if (result.isConfirmed) window.location.href = `${window.APP_BASE_URL || ''}/login.php`;
          return;
        }
        if (!res.ok) throw new Error('Notification service unavailable');
        const data = await res.json();
        const notifs = data.notifications || [];

        if (notifs.length === 0) {
          SwalDark.fire({ icon: 'info', title: 'No notifications', text: 'You\'re all caught up!', confirmButtonText: 'OK' });
          return;
        }

        const isLight = document.documentElement.getAttribute('data-theme') === 'light';
        const html = notifs.map(n => {
          let icon = '';
          if (n.type === 'booking') {
            icon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:18px;height:18px;"><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2m-2-1v2m12-2v2M9 11h6m-6 4h6m-6 4h6"/></svg>';
          } else if (n.type === 'arrival') {
            icon = '<svg viewBox="0 0 24 24" fill="currentColor" style="width:18px;height:18px;color:#EF4444;"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5a2.5 2.5 0 0 1 0-5 2.5 2.5 0 0 1 0 5z"/></svg>';
          } else if (n.type === 'review') {
            icon = '<svg viewBox="0 0 24 24" fill="currentColor" style="width:18px;height:18px;color:#F59E0B;"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>';
          } else {
            icon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width:18px;height:18px;color:var(--color-primary);"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>';
          }
          const itemTitleColor = n.is_read ? (isLight ? '#64748B' : '#8B949E') : (isLight ? '#0F172A' : '#F0F6FC');
          const itemSubColor = isLight ? '#64748B' : '#8B949E';
          return `
          <div class="notif-modal-item">
            <span class="notif-modal-icon">${icon}</span>
            <div style="flex:1;min-width:0">
              <div style="display:flex;align-items:center;justify-content:space-between;gap:0.75rem">
                <span style="font-weight:600;font-size:0.92rem;color:${itemTitleColor}">${escapeHtml(n.title)}</span>
                <span style="font-size:0.75rem;color:${itemSubColor};white-space:nowrap;display:flex;align-items:center;gap:6px">
                  ${escapeHtml(n.created_at)}
                  ${!n.is_read ? '<span style="width:8px;height:8px;border-radius:50%;background:var(--color-primary);display:inline-block"></span>' : ''}
                </span>
              </div>
              <div style="font-size:0.82rem;color:${itemSubColor};margin-top:0.2rem;line-height:1.4">${escapeHtml(n.message)}</div>
            </div>
          </div>`;
        }).join('');

        const headerMutedColor = isLight ? '#64748B' : '#8B949E';
        const result = await SwalDark.fire({
          title: `<span>Notifications</span> <small style="font-size:.78rem;font-weight:500;color:${headerMutedColor}">(${data.unread} unread)</small>`,
          html: `<div style="display:flex;flex-direction:column;gap:0.25rem">${html}</div>`,
          showConfirmButton: data.unread > 0,
          confirmButtonText: 'Mark all as read',
          showCancelButton: true,
          cancelButtonText: 'Close',
          width: 'min(640px, calc(100vw - 2rem))',
          customClass: { popup: 'notification-popup' },
        });

        if (result.isConfirmed && data.unread > 0) {
          const body = new URLSearchParams({ action: 'read', csrf_token: window.APP_CSRF_TOKEN || '' });
          const readResponse = await fetch(apiUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body
          });
          if (!readResponse.ok) throw new Error('Could not update notification read state');
          const badge = notifBtn.querySelector('.notif-badge');
          if (badge) badge.style.display = 'none';
          globalUnreadCount = 0;
        }
      } catch (err) {
        SwalToast.fire({ icon: 'error', title: 'Notifications are temporarily unavailable' });
      }
    });
  }

});

// ── Standardized FixItPro Toast Notification System ──────────
const FixItToast = {
  container: null,
  activeToasts: new Map(),

  getContainer() {
    if (!this.container || !document.body.contains(this.container)) {
      let existing = document.getElementById('fixit-toast-container');
      if (existing) {
        this.container = existing;
      } else {
        this.container = document.createElement('div');
        this.container.id = 'fixit-toast-container';
        this.container.className = 'fixit-toast-container';
        this.container.setAttribute('role', 'region');
        this.container.setAttribute('aria-label', 'Notifications');
        document.body.appendChild(this.container);
      }
    }
    return this.container;
  },

  getIconSvg(type) {
    if (type === 'warning') {
      return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>';
    }
    if (type === 'error' || type === 'danger') {
      return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>';
    }
    if (type === 'success') {
      return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>';
    }
    return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>';
  },

  show(options = {}) {
    let title = typeof options === 'string' ? options : (options.title || '');
    let message = options.message || options.text || '';
    let type = (options.type || 'warning').toLowerCase();
    let duration = typeof options.duration === 'number' ? options.duration : 4500;

    if (!message && title && !options.message) {
      message = title;
      title = type === 'warning' ? 'Notice' : (type === 'success' ? 'Success' : 'Notification');
    }

    const toastKey = `${title}::${message}`;

    // Prevent duplicate toasts when user repeatedly clicks submit
    if (this.activeToasts.has(toastKey)) {
      const existing = this.activeToasts.get(toastKey);
      if (existing && existing.element && document.body.contains(existing.element)) {
        existing.element.classList.remove('fixit-toast-shake');
        void existing.element.offsetWidth; // trigger reflow
        existing.element.classList.add('fixit-toast-shake');
        clearTimeout(existing.timer);
        existing.timer = setTimeout(() => this.dismiss(existing.element, toastKey), duration);
        return existing.element;
      }
    }

    const container = this.getContainer();
    const toast = document.createElement('div');
    toast.className = `fixit-toast fixit-toast-${type}`;
    toast.setAttribute('role', 'alert');
    toast.setAttribute('aria-live', 'assertive');
    toast.setAttribute('aria-atomic', 'true');

    const iconHtml = this.getIconSvg(type);
    const safeTitle = String(title).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));
    const safeMessage = String(message).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c]));

    toast.innerHTML = `
      <div class="fixit-toast-icon" aria-hidden="true">${iconHtml}</div>
      <div class="fixit-toast-content">
        <div class="fixit-toast-title">${safeTitle}</div>
        <div class="fixit-toast-message">${safeMessage}</div>
      </div>
      <button type="button" class="fixit-toast-close" aria-label="Close notification">&times;</button>
      <div class="fixit-toast-progress" aria-hidden="true">
        <div class="fixit-toast-progress-bar" style="transition: width ${duration}ms linear; width: 100%;"></div>
      </div>
    `;

    const closeBtn = toast.querySelector('.fixit-toast-close');
    if (closeBtn) {
      closeBtn.addEventListener('click', (e) => {
        e.stopPropagation();
        this.dismiss(toast, toastKey);
      });
    }

    container.appendChild(toast);

    const progressBar = toast.querySelector('.fixit-toast-progress-bar');
    if (progressBar) {
      requestAnimationFrame(() => {
        progressBar.style.width = '0%';
      });
    }

    const timer = setTimeout(() => {
      this.dismiss(toast, toastKey);
    }, duration);

    this.activeToasts.set(toastKey, { element: toast, timer });
    return toast;
  },

  dismiss(toast, key) {
    if (!toast || !toast.parentNode) return;
    this.activeToasts.delete(key);
    toast.style.animation = 'fixitToastSlideOut 0.28s cubic-bezier(0.4, 0, 1, 1) forwards';
    setTimeout(() => {
      if (toast.parentNode) {
        toast.parentNode.removeChild(toast);
      }
    }, 280);
  },

  warning(title, message, duration) {
    return this.show({ title, message, type: 'warning', duration });
  },

  success(title, message, duration) {
    return this.show({ title, message, type: 'success', duration });
  },

  error(title, message, duration) {
    return this.show({ title, message, type: 'error', duration });
  },

  info(title, message, duration) {
    return this.show({ title, message, type: 'info', duration });
  }
};

window.FixItToast = FixItToast;

// ── Utility Exports ────────────────────────────────────────
window.SW = {
  toast(message, type = 'info', title = '') {
    if (window.FixItToast) {
      window.FixItToast.show({ title, message, type });
    } else {
      SwalToast.fire({ icon: type, title: message });
    }
  },

  confirm(message, opts = {}) {
    return SwalDark.fire({
      title: opts.title || 'Confirm',
      text: message,
      icon: opts.icon || 'question',
      showCancelButton: true,
      confirmButtonText: opts.confirmText || 'Yes',
      cancelButtonText: opts.cancelText || 'Cancel',
      reverseButtons: true,
      ...opts,
    });
  },

  async confirmDangerous(options = {}) {
    const {
      title = 'Destructive action',
      text = 'This action cannot be undone.',
      confirmWord = 'CONFIRM',
      confirmButtonText = 'Confirm',
      cancelButtonText = 'Cancel',
      icon = 'warning',
    } = options;

    const first = await SwalDark.fire({
      title,
      text,
      icon,
      showCancelButton: true,
      confirmButtonText: 'I understand',
      cancelButtonText,
      confirmButtonColor: '#EF4444',
      reverseButtons: true,
    });

    if (!first.isConfirmed) {
      return false;
    }

    const second = await SwalDark.fire({
      title: 'Type to confirm',
      text: `Type "${confirmWord}" exactly to continue.`,
      icon: 'warning',
      input: 'text',
      inputPlaceholder: confirmWord,
      inputAttributes: {
        autocomplete: 'off',
        spellcheck: 'false',
      },
      showCancelButton: true,
      confirmButtonText,
      cancelButtonText,
      confirmButtonColor: '#EA580C',
      reverseButtons: true,
      preConfirm: (value) => {
        const typed = (value || '').trim();
        if (!typed) {
          Swal.showValidationMessage('Please type the confirmation word.');
          return false;
        }
        if (typed.toUpperCase() !== confirmWord.toUpperCase()) {
          Swal.showValidationMessage(`Type "${confirmWord}" exactly to continue.`);
          return false;
        }
        return true;
      },
    });

    return second.isConfirmed === true;
  },

  async fetch(url, data = {}) {
    const res = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(data),
    });
    return res.json();
  },
};

  // -- Form Validation Feedback -------------------------------
  function initFormValidation() {
    document.querySelectorAll('form').forEach(form => {
      if (form.dataset.validationBound) return;
      form.dataset.validationBound = 'true';

      form.addEventListener('submit', (e) => {
        let isValid = true;
        form.querySelectorAll('[required]').forEach(input => {
          if (input.disabled || input.type === 'hidden' || input.offsetParent === null) return;
          if (input.type === 'radio' || input.type === 'checkbox') {
            if (!input.checkValidity()) isValid = false;
            return;
          }
          if (!input.value.trim()) {
            isValid = false;
            input.classList.add('is-invalid');
            
            let feedback = input.nextElementSibling;
            if (!feedback || !feedback.classList.contains('invalid-feedback')) {
               feedback = document.createElement('div');
               feedback.className = 'invalid-feedback';
               feedback.textContent = 'This field is required.';
               input.parentNode.insertBefore(feedback, input.nextSibling);
            }
          } else {
            input.classList.remove('is-invalid');
            let feedback = input.nextElementSibling;
            if (feedback && feedback.classList.contains('invalid-feedback')) {
               feedback.remove();
            }
          }
        });
        
        if (!isValid) {
          e.preventDefault();
          const btn = form.querySelector('[type=submit]');
          if (btn && btn.dataset.originalText) {
            btn.disabled = false;
            btn.textContent = btn.dataset.originalText;
          }
        }
      });

      form.querySelectorAll('input, textarea, select').forEach(input => {
        const clearInvalid = () => {
          input.classList.remove('is-invalid');
          let feedback = input.nextElementSibling;
          if (feedback && feedback.classList.contains('invalid-feedback')) {
             feedback.remove();
          }
        };
        input.addEventListener('input', clearInvalid);
        input.addEventListener('change', clearInvalid);
      });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initFormValidation);
  } else {
    initFormValidation();
  }

  // ── Complaint & Dispute Dialog ──────────────────────────────
  window.fileComplaint = async function(bookingId, title = 'Booking') {
    const { value: formValues } = await SwalDark.fire({
      title: 'Report Issue / File Dispute',
      html: `
        <div style="text-align:left;font-size:0.875rem;margin-bottom:1rem;color:var(--text-secondary);">
          Submitting a dispute for <strong>${escapeHtml(title)}</strong> (Booking #${bookingId}). Our admin support team will review the case and evidence.
        </div>
        <div style="text-align:left;margin-bottom:0.75rem;">
          <label style="font-size:0.8rem;color:var(--text-muted);display:block;margin-bottom:0.25rem;">Dispute Category *</label>
          <select id="swal-dispute-type" class="form-control" style="width:100%;font-size:0.875rem;" onchange="
            const val = this.value;
            const evBox = document.getElementById('swal-dispute-ev-box');
            const scNote = document.getElementById('swal-dispute-ghost-note');
            const noShowNote = document.getElementById('swal-dispute-no-show-note');
            if (evBox) evBox.style.display = (val === 'scam' || val === 'other') ? 'block' : 'none';
            if (scNote) scNote.style.display = (val === 'ghosting') ? 'block' : 'none';
            if (noShowNote) noShowNote.style.display = (val === 'worker_no_show') ? 'block' : 'none';
          ">
            <option value="other">Service Issue / Other Dispute</option>
            <option value="ghosting">Customer No-Show (worker arrival verified)</option>
            <option value="worker_no_show">Worker No-Show (accepted booking, 30+ minutes late)</option>
            <option value="scam">Scam / Fraudulent Pricing (Evidence Required)</option>
          </select>
        </div>
        <div id="swal-dispute-ghost-note" style="display:none;text-align:left;margin-bottom:0.75rem;background:rgba(239,68,68,0.1);padding:6px 10px;border-radius:6px;font-size:0.78rem;color:#EF4444;align-items:center;gap:6px;">
          <svg width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
          <span>Customer no-show reports require the worker to have a verified arrival within the geofence.</span>
        </div>
        <div id="swal-dispute-no-show-note" style="display:none;text-align:left;margin-bottom:0.75rem;background:rgba(239,68,68,0.1);padding:6px 10px;border-radius:6px;font-size:0.78rem;color:#EF4444;">
          Worker no-show reports are available to the customer only for an accepted booking at least 30 minutes past the scheduled time with no recorded arrival. Filing cancels the booking but is only an allegation; an administrator decides the outcome.
        </div>
        <div style="text-align:left;margin-bottom:0.75rem;">
          <label style="font-size:0.8rem;color:var(--text-muted);display:block;margin-bottom:0.25rem;">Subject / Summary *</label>
          <input type="text" id="swal-dispute-subject" class="form-control" placeholder="Brief summary of dispute" style="width:100%;font-size:0.875rem;">
        </div>
        <div style="text-align:left;margin-bottom:0.75rem;">
          <label style="font-size:0.8rem;color:var(--text-muted);display:block;margin-bottom:0.25rem;">Detailed Explanation *</label>
          <textarea id="swal-dispute-desc" class="form-control" rows="3" placeholder="Please describe what happened in detail (min 10 chars, min 20 for scam)..." style="width:100%;font-size:0.875rem;"></textarea>
        </div>
        <div id="swal-dispute-ev-box" style="text-align:left;">
          <label style="font-size:0.8rem;color:var(--text-muted);display:block;margin-bottom:0.25rem;">Evidence Document or Photo (JPG, PNG, PDF)</label>
          <input type="file" id="swal-dispute-file" class="form-control" accept="image/jpeg,image/png,image/webp,application/pdf" style="width:100%;font-size:0.8rem;padding:4px;">
        </div>
      `,
      focusConfirm: false,
      showCancelButton: true,
      confirmButtonText: 'Submit Dispute',
      confirmButtonColor: '#EF4444',
      cancelButtonText: 'Cancel',
      preConfirm: () => {
        const type = document.getElementById('swal-dispute-type').value;
        const subject = document.getElementById('swal-dispute-subject').value.trim();
        const desc = document.getElementById('swal-dispute-desc').value.trim();
        const fileInput = document.getElementById('swal-dispute-file');
        const file = fileInput && fileInput.files ? fileInput.files[0] : null;

        if (!subject || subject.length < 3) {
          Swal.showValidationMessage('Please enter a valid subject (minimum 3 characters)');
          return false;
        }
        if (type === 'scam' && desc.length < 20) {
          Swal.showValidationMessage('Scam reports require a detailed explanation of at least 20 characters');
          return false;
        }
        if (desc.length < 10) {
          Swal.showValidationMessage('Please describe the issue in at least 10 characters');
          return false;
        }
        if (type === 'scam' && !file) {
          Swal.showValidationMessage('Supporting evidence is required for scam/fraud dispute reports');
          return false;
        }
        return { type, subject, desc, file };
      }
    });

    if (formValues) {
      try {
        const formData = new FormData();
        formData.append('booking_id', bookingId);
        formData.append('complaint_type', formValues.type);
        formData.append('subject', formValues.subject);
        formData.append('description', formValues.desc);
        formData.append('csrf_token', window.APP_CSRF_TOKEN || '');
        if (formValues.file) {
          formData.append('evidence', formValues.file);
        }

        const res = await fetch(`${window.APP_BASE_URL || ''}/api/complaints.php`, {
          method: 'POST',
          body: formData
        });

        const data = await res.json();
        if (res.ok && data.success) {
          SwalDark.fire({
            icon: 'success',
            title: 'Dispute Submitted',
            text: data.message || 'Your dispute has been logged and is under admin review.',
            confirmButtonText: 'OK'
          });
        } else {
          throw new Error(data.error || 'Failed to submit complaint');
        }
      } catch (err) {
        SwalDark.fire({
          icon: 'error',
          title: 'Submission Failed',
          text: err.message || 'Could not submit dispute at this time.'
        });
      }
    }
  };

  document.addEventListener('submit', async (event) => {
    const form = event.target.closest('form[data-complaint-reply]');
    if (!form) return;
    event.preventDefault();

    const submitButton = form.querySelector('button[type="submit"]');
    const errorBox = form.querySelector('[data-reply-error]');
    if (submitButton) submitButton.disabled = true;
    if (errorBox) {
      errorBox.hidden = true;
      errorBox.textContent = '';
    }

    try {
      const response = await fetch(form.getAttribute('action'), { method: 'POST', body: new FormData(form) });
      const result = await response.json();
      if (!response.ok || !result.success) {
        throw new Error(result.error || 'The reply could not be submitted.');
      }
      const confirmation = document.createElement('div');
      confirmation.className = 'alert alert-success';
      confirmation.textContent = result.message || 'Your statement was submitted for administrator review.';
      form.replaceWith(confirmation);
    } catch (error) {
      if (errorBox) {
        errorBox.textContent = error.message || 'The reply could not be submitted. Please retry.';
        errorBox.hidden = false;
      }
      if (submitButton) submitButton.disabled = false;
    }
  });

  // ── Global Page Loading Indicator ────────────────────────────
  (function initGlobalPageLoader() {
    function showLoader() {
      const loader = document.getElementById('pageLoader');
      if (loader) {
        loader.classList.add('is-loading');
        loader.setAttribute('aria-hidden', 'false');
      }
    }

    function hideLoader() {
      const loader = document.getElementById('pageLoader');
      if (loader) {
        loader.classList.remove('is-loading');
        loader.setAttribute('aria-hidden', 'true');
      }
    }

    // Hide loader when navigating via browser back/forward (bfcache)
    window.addEventListener('pageshow', () => {
      hideLoader();
    });

    // Handle internal link navigation
    document.addEventListener('click', (e) => {
      // Ignore non-primary clicks (middle click, right click)
      if (e.button !== 0) return;

      // Ignore modifier keys (Cmd/Ctrl + click, Shift, Alt)
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;

      // Ignore if default prevented by another handler
      if (e.defaultPrevented) return;

      // Find closest anchor tag
      const link = e.target.closest('a');
      if (!link) return;

      // Ignore invalid / javascript links
      const href = link.getAttribute('href');
      if (!href || href.startsWith('javascript:')) return;

      // Ignore in-page hash links (#)
      if (href.startsWith('#')) return;

      // Ignore protocols: mailto, tel
      if (href.startsWith('mailto:') || href.startsWith('tel:')) return;

      // Ignore download links
      if (link.hasAttribute('download')) return;

      // Ignore links targeting new windows/tabs (e.g., target="_blank")
      const target = link.getAttribute('target');
      if (target && target !== '_self') return;

      // Ignore explicitly bypassed links
      if (link.dataset.noLoader !== undefined || link.classList.contains('no-loader')) return;

      // Check same origin
      try {
        const url = new URL(link.href, window.location.origin);
        if (url.origin !== window.location.origin) return;

        // Ignore if only the hash differs on the exact same page & query
        if (url.pathname === window.location.pathname &&
            url.search === window.location.search &&
            url.hash !== '') {
          return;
        }
      } catch (_) {
        return;
      }

      // Show loading overlay (with safety fallback timeout)
      showLoader();
      setTimeout(hideLoader, 8000);
    });

    // Handle form submits navigating away
    document.addEventListener('submit', (e) => {
      const form = e.target;
      if (!form || form.tagName !== 'FORM') return;

      // Ignore target="_blank"
      const target = form.getAttribute('target');
      if (target && target !== '_self') return;

      // Ignore forms marked as no-loader or async modal submissions
      if (form.dataset.noLoader !== undefined || form.classList.contains('no-loader')) return;

      // Verify form action is same origin
      const action = form.getAttribute('action');
      if (action) {
        try {
          const url = new URL(action, window.location.href);
          if (url.origin !== window.location.origin) return;
        } catch (_) {
          return;
        }
      }

      // Check after current event loop so validation preventDefault() can execute first
      setTimeout(() => {
        if (!e.defaultPrevented) {
          showLoader();
          setTimeout(hideLoader, 10000);
        }
      }, 10);
    });

    window.showPageLoader = showLoader;
    window.hidePageLoader = hideLoader;
  })();
