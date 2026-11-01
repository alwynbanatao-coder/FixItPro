// ── FixItPro Customer Booking JavaScript ──────────────────────────
// Refactored for standardized bookingToast UX and robust map/DSS integration.
// PHP-injected config is expected on window.BOOKING_CONFIG:
//   { baseUrl, categories, preselectedWorker, preselectedCategory, bacolodPolygon, customerLat, customerLng, svgIcons }

// ── Fallback Toast Notification Adapter ─────────────────────────
const bookingToast = window.FixItToast || {
    show(opts = {}) {
        if (window.FixItToast) return window.FixItToast.show(opts);
        const msg = opts.message || opts.text || (typeof opts === 'string' ? opts : '');
        const title = opts.title || '';
        const type = opts.type || 'warning';
        if (window.SW && window.SW.toast) {
            window.SW.toast(msg, type, title);
        } else if (typeof SwalToast !== 'undefined') {
            SwalToast.fire({ icon: type === 'danger' ? 'error' : type, title: (title ? title + ': ' : '') + msg });
        } else {
            console.warn('[bookingToast]', title, msg);
        }
    },
    warning(title, message, duration = 4500) {
        return this.show({ title, message, type: 'warning', duration });
    },
    error(title, message, duration = 4500) {
        return this.show({ title, message, type: 'error', duration });
    },
    success(title, message, duration = 4500) {
        return this.show({ title, message, type: 'success', duration });
    },
    info(title, message, duration = 4500) {
        return this.show({ title, message, type: 'info', duration });
    }
};

// ── State Management ─────────────────────────────────────────────
const BACOLOD_LAT = 10.6765;
const BACOLOD_LNG = 122.9509;

let currentStep = 1;
let selectedWorker = null;
let selectedServiceId = null;
let customerLat = null;
let customerLng = null;
let hasCustomCustomerPin = false;
let currentViewMode = 'split';

let workersData = [];
let workerMarkers = [];
let map = null;
let customerMarker = null;
let isSubmitting = false;

let reverseGeocodeTimer = null;
let calViewDate = new Date();
let selectedDateStr = '';
let selectedSlotDatetime = '';
let jobPhotoDataUrl = null;

// Backward-compatible global state bridge for any legacy HTML onclick handlers
const GS = {
    get currentStep() { return { value: currentStep }; },
    get selectedWorker() { return { value: selectedWorker }; },
    get selectedServiceId() { return { value: selectedServiceId }; },
    get serviceOptions() { return { value: getCategoriesList() }; },
    get customerLat() { return { value: customerLat }; },
    get customerLng() { return { value: customerLng }; },
    get hasCustomCustomerPin() { return { value: hasCustomCustomerPin }; },
    get viewMode() { return { value: currentViewMode }; },
};

// ── Helper Resolvers ─────────────────────────────────────────────
function unwrap(val, fallback = null) {
    if (val && typeof val === 'object' && 'value' in val) {
        return val.value !== null && val.value !== undefined ? val.value : fallback;
    }
    return val !== null && val !== undefined ? val : fallback;
}

function getCategoriesList() {
    if (window.BOOKING_CONFIG && Array.isArray(window.BOOKING_CONFIG.categories)) {
        return window.BOOKING_CONFIG.categories;
    }
    const select = document.getElementById('filterCategory');
    if (!select) return [];
    const list = [];
    for (let i = 0; i < select.options.length; i++) {
        const opt = select.options[i];
        if (opt.value) {
            list.push({ id: Number(opt.value), name: opt.textContent.trim() });
        }
    }
    return list;
}

function getSelectedWorker(override = null) {
    const candidate = unwrap(override, selectedWorker);
    if (candidate && typeof candidate === 'object' && candidate.id) {
        return candidate;
    }
    if (selectedWorker && selectedWorker.id) {
        return selectedWorker;
    }
    const postWorkerId = document.getElementById('postWorkerId')?.value;
    if (postWorkerId && workersData.length > 0) {
        const found = workersData.find(w => Number(w.id) === Number(postWorkerId));
        if (found) {
            selectedWorker = found;
            return found;
        }
    }

    return null;
}

function getSelectedService(override = null) {
    const categories = getCategoriesList();
    const catId = Number(unwrap(override, selectedServiceId || document.getElementById('filterCategory')?.value || document.getElementById('inputCategory')?.value || 0));
    if (catId) {
        return categories.find(c => Number(c.id) === catId) || { id: catId, name: 'Selected Service' };
    }
    return null;
}

function escapeWorkerMapText(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    })[character]);
}

function getWorkerRatingDisplay(worker) {
    const reviewCount = Number(worker.review_count);
    const rawRating = worker.avg_rating ?? worker.rating;
    const rating = rawRating === null || rawRating === undefined || rawRating === ''
        ? NaN
        : Number(rawRating);
    const hasReviews = Number.isFinite(reviewCount) && reviewCount > 0;

    return {
        hasReviews: hasReviews && Number.isFinite(rating),
        reviewCount: hasReviews ? Math.floor(reviewCount) : 0,
        label: !hasReviews ? 'No reviews' : (Number.isFinite(rating) ? rating.toFixed(1) : 'Rating unavailable')
    };
}

function isWithinBacolodPolygon(lat, lng, bacolodPolygon) {
    const poly = bacolodPolygon || window.BOOKING_CONFIG?.bacolodPolygon;
    return window.FixItServiceArea?.contains(lat, lng, poly) === true;
}

// Reuse the existing disclosure for cards, map selections and the preselected banner.
function renderDssBreakdown(worker) {
    const sb = worker.score_breakdown || {}, points = sb.points || {}, weights = sb.weights || {};
    const number = (value, digits = 1) => typeof value === 'number' && Number.isFinite(value) ? value.toFixed(digits) : 'Unavailable';
    const explanation = value => escapeWorkerMapText(typeof value === 'string' && value ? value : 'Explanation unavailable. Refresh the search to check current data.');
    const rows = [['Rating', 'rating', sb.rating_explanation], ['Distance', 'proximity', sb.distance_explanation], ['Availability', 'availability', sb.availability_explanation]];
    return `<section class="dss-rank-popover" id="dssPopover_${Number(worker.id)}" hidden style="display:none" role="region" tabindex="-1" aria-labelledby="dssTitle_${Number(worker.id)}">
      <div class="dss-detail-heading"><strong id="dssTitle_${Number(worker.id)}">Ranking score: ${number(sb.match_pct, 0)} / 100</strong>
      <button type="button" class="btn btn-ghost btn-sm" aria-label="Close ranking explanation" onclick="closeAllRankPopovers(event, true)">×</button></div>
      ${rows.map(([label,key,text])=>`<div class="dss-factor"><div class="dss-factor-values"><strong>${label}</strong><span>+${number(points[key])} points (${number(weights[key],0)}%)</span></div><p>${explanation(text)}</p></div>`).join('')}
      <p class="dss-score-note">${explanation(sb.score_explanation)}</p>
    </section>`;
}

// ── View Mode Toggles ────────────────────────────────────────────
function switchViewMode(mode) {
    currentViewMode = mode;
    const grid = document.getElementById('step1Grid');
    const btnSplit = document.getElementById('btnViewSplit');
    const btnList = document.getElementById('btnViewList');
    const btnMap = document.getElementById('btnViewMap');

    if (btnSplit) btnSplit.classList.toggle('active', mode === 'split');
    if (btnList) btnList.classList.toggle('active', mode === 'list');
    if (btnMap) btnMap.classList.toggle('active', mode === 'map');
    if (btnSplit) btnSplit.setAttribute('aria-pressed', mode === 'split' ? 'true' : 'false');
    if (btnList) btnList.setAttribute('aria-pressed', mode === 'list' ? 'true' : 'false');
    if (btnMap) btnMap.setAttribute('aria-pressed', mode === 'map' ? 'true' : 'false');

    if (grid) {
        grid.className = 'step1-grid view-' + (mode === 'split' ? 'split' : (mode === 'list' ? 'list-only' : 'map-only'));
    }

    if (map) {
        setTimeout(() => map.invalidateSize(), 200);
    }
}

// ── Stepper Navigation ───────────────────────────────────────────
function goToStep(step) {
    currentStep = step;

    // Update Indicators & Panes (3-Step Guided Workflow)
    for (let i = 1; i <= 3; i++) {
        const ind = document.getElementById('stepInd' + i);
        const pane = document.getElementById('step' + i + 'Pane');
        if (ind) {
            if (i < step) {
                ind.className = 'step-indicator completed';
            } else if (i === step) {
                ind.className = 'step-indicator active';
                ind.setAttribute('aria-current', 'step');
            } else {
                ind.className = 'step-indicator';
            }
            if (i !== step) ind.removeAttribute('aria-current');
        }
        if (pane) pane.classList.toggle('active', i === step);
    }

    const paneHeading = document.getElementById('bookingStepHeading' + step);
    if (paneHeading) {
        paneHeading.setAttribute('tabindex', '-1');
        paneHeading.focus();
    }

    const conn1 = document.getElementById('stepConn1');
    if (conn1) conn1.classList.toggle('completed', step > 1);
    const conn2 = document.getElementById('stepConn2');
    if (conn2) conn2.classList.toggle('completed', step > 2);

    if (step === 1 && map) {
        setTimeout(() => map.invalidateSize(), 150);
    } else if (step === 2) {
        updateLiveSummary();
    } else if (step === 3) {
        populateStep3Review();
        updateCostBreakdown();
    }
}

function canGoToStep(targetStep) {
    if (targetStep === 1) return true;
    if (targetStep === 2) return getSelectedWorker() !== null;
    if (targetStep === 3) return getSelectedWorker() !== null && validateStep2(false);
    return false;
}

function prefersReducedMotion() {
    return typeof window.matchMedia === 'function'
        && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

function clearPreselectedWorker() {
    if (window.BOOKING_CONFIG) window.BOOKING_CONFIG.preselectedWorker = null;
    clearSlotSelection();
    selectedWorker = null;
    const postWorker = document.getElementById('postWorkerId');
    if (postWorker) postWorker.value = '';
    syncBookingSelectionUrl();
    const banner = document.getElementById('preselectedWorkerBanner');
    if (banner) banner.style.display = 'none';
    document.querySelectorAll('.worker-item-card, .step1-worker-card').forEach(el => el.classList.remove('selected'));
}

function confirmPreselectedWorker() {
    const worker = getSelectedWorker();
    if (worker) {
        selectWorker(worker);
    }
}

function updateSelectedServiceSummary() {
    const service = getSelectedService();
    const name = document.getElementById('selectedServiceName');
    const price = document.getElementById('selectedServicePrice');
    const hidden = document.getElementById('inputCategory');
    const alertBox = document.getElementById('serviceSelectionAlert');
    const filterHint = document.getElementById('filterServiceHint');
    const worker = getSelectedWorker();

    if (hidden) hidden.value = service ? service.id : '';
    if (name) name.textContent = service ? service.name : 'Choose a service from search';
    if (price) {
        price.textContent = worker && service
            ? `Worker's listed rate for ${service.name}: ₱${Number(worker.hourly_rate || 0).toFixed(2)} / hour`
            : 'Worker rate shown after selecting an eligible worker';
    }
    if (alertBox) alertBox.style.display = service ? 'none' : 'block';
    if (filterHint) filterHint.style.display = service ? 'none' : 'inline-block';
    return service;
}

function changeSelectedService() {
    clearPreselectedWorker();
    syncBookingSelectionUrl();
    document.querySelectorAll('.step1-worker-card, .worker-item-card').forEach(card => card.classList.remove('selected'));
    goToStep(1);
    updateSelectedServiceSummary();
    const categoryFilter = document.getElementById('filterCategory');
    if (categoryFilter) categoryFilter.focus();
}

function clearSlotSelection() {
    selectedSlotDatetime = '';
    const hidden = document.getElementById('inputScheduledAt');
    if (hidden) hidden.value = '';
    document.querySelectorAll('.slot-btn').forEach(b => {
        b.classList.remove('active');
        b.setAttribute('aria-checked', 'false');
    });
    const sumBox = document.getElementById('selectedSlotSummary');
    if (sumBox) sumBox.style.display = 'none';
}

function selectWorker(workerObj) {
    const service = updateSelectedServiceSummary();
    if (!service) {
        bookingToast.warning('Select a Service', 'Please choose a service from the filter above before selecting a worker.');
        const catFilter = document.getElementById('filterCategory');
        if (catFilter) catFilter.focus();
        return;
    }
    const offeredServiceIds = (workerObj.all_skills || []).map(skill => Number(skill.id));
    if (offeredServiceIds.length > 0 && !offeredServiceIds.includes(Number(service.id))) {
        bookingToast.warning('Service Unavailable', `This worker does not offer ${service.name}. Please choose another worker or service.`);
        return;
    }

    if (Number(selectedWorker?.id) !== Number(workerObj.id)) clearSlotSelection();
    selectedWorker = workerObj;
    const postWorker = document.getElementById('postWorkerId');
    if (postWorker) postWorker.value = workerObj.id;

    syncBookingSelectionUrl(workerObj.id);
    document.querySelectorAll('.step1-worker-card, .worker-item-card').forEach(el => {
        el.classList.toggle('selected', Number(el.dataset.workerId) === Number(workerObj.id));
    });
    updateStep2WorkerUI(workerObj);
    updateScheduledAtHiddenInput();
    goToStep(2);
}

function syncBookingSelectionUrl(workerId = null) {
    const url = new URL(window.location.href);
    const catId = document.getElementById('filterCategory')?.value || selectedServiceId;
    if (catId) url.searchParams.set('category', catId);
    else url.searchParams.delete('category');
    if (workerId) url.searchParams.set('worker_id', workerId);
    else url.searchParams.delete('worker_id');
    window.history.replaceState({}, '', url.pathname + url.search + url.hash);
}

function updateStep2WorkerUI(worker) {
    if (!worker) return;
    const avatarEl = document.getElementById('step2WorkerAvatar');
    if (avatarEl) {
        if (worker.avatar || worker.avatar_url) {
            const avatarSrc = worker.avatar_url || worker.avatar;
            avatarEl.innerHTML = `<img src="${avatarSrc}" alt="${worker.name}" style="width:100%;height:100%;border-radius:50%;object-fit:cover;">`;
            avatarEl.style.background = 'transparent';
        } else {
            avatarEl.textContent = worker.name.charAt(0).toUpperCase();
            avatarEl.style.background = 'linear-gradient(135deg,var(--color-primary),var(--color-secondary))';
        }
    }
    const nameEl = document.getElementById('step2WorkerName');
    if (nameEl) nameEl.textContent = worker.name;

    const workerStatus = document.getElementById('step2WorkerStatus');
    if (workerStatus) {
        const locationLabel = worker.location_type === 'saved' ? 'Saved service-area location' : 'Service location not set';
        workerStatus.textContent = `${worker.status_label || 'Availability verified'} · ${locationLabel}`;
    }
    const metaEl = document.getElementById('step2WorkerMeta');
    if (metaEl) {
        const rating = getWorkerRatingDisplay(worker);
        const ratingHtml = rating.hasReviews
            ? `<svg width="12" height="12" fill="#F59E0B" viewBox="0 0 24 24" style="vertical-align:middle;display:inline-block;"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg> ${rating.label} (${rating.reviewCount} ${rating.reviewCount === 1 ? 'review' : 'reviews'})`
            : rating.label;
        metaEl.innerHTML = `₱${Number(worker.hourly_rate || 0).toFixed(0)}/hr · ${ratingHtml}`;
    }

    const termsRate = document.getElementById('termsHourlyRate');
    if (termsRate) termsRate.textContent = `₱${Number(worker.hourly_rate || 0).toFixed(2)} / hour`;
    const termsMinimum = document.getElementById('termsMinimumHours');
    if (termsMinimum) termsMinimum.textContent = Number(worker.minimum_billable_hours ?? 1).toFixed(1);

    updateSelectedServiceSummary();
}

// ── Validation for Step 1 -> 2 ───────────────────────────────────
function validateStep1AndProceed(showAlert = true) {
    const worker = getSelectedWorker();
    if (!worker) {
        if (showAlert) {
            bookingToast.warning('Worker Required', 'Please select an eligible worker first.');
        }
        return false;
    }
    updateStep2WorkerUI(worker);
    goToStep(2);
    return true;
}

// ── Job Photo Upload Preview & Clear ─────────────────────────────
function handleJobPhotoSelected(input) {
    const file = input.files && input.files[0];
    const previewContainer = document.getElementById('jobPhotoPreviewContainer');
    const emptyPrompt = document.getElementById('jobPhotoEmptyPrompt');
    const previewImg = document.getElementById('jobPhotoPreviewImg');
    const fileNameEl = document.getElementById('jobPhotoFileName');
    const fileSizeEl = document.getElementById('jobPhotoFileSize');

    if (!file) return;

    // Validate size (max 5MB)
    if (file.size > 5 * 1024 * 1024) {
        bookingToast.warning('File Too Large', 'The selected photo exceeds the 5MB file size limit. Please choose a smaller photo.');
        input.value = '';
        return;
    }

    // Validate type
    const validTypes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!validTypes.includes(file.type)) {
        bookingToast.warning('Invalid Format', 'Invalid image format. Only JPG, PNG, and WebP photos are supported.');
        input.value = '';
        return;
    }

    const reader = new FileReader();
    reader.onload = function (e) {
        jobPhotoDataUrl = e.target.result;
        if (previewImg) previewImg.src = jobPhotoDataUrl;
        if (fileNameEl) fileNameEl.textContent = file.name;
        if (fileSizeEl) fileSizeEl.textContent = (file.size / (1024 * 1024)).toFixed(2) + ' MB';
        if (emptyPrompt) emptyPrompt.style.display = 'none';
        if (previewContainer) previewContainer.style.display = 'flex';
    };
    reader.readAsDataURL(file);
}

function clearJobPhoto(e) {
    if (e) e.stopPropagation();
    const input = document.getElementById('inputJobPhoto');
    const previewContainer = document.getElementById('jobPhotoPreviewContainer');
    const emptyPrompt = document.getElementById('jobPhotoEmptyPrompt');
    const previewImg = document.getElementById('jobPhotoPreviewImg');

    if (input) input.value = '';
    jobPhotoDataUrl = null;
    if (previewImg) previewImg.src = '';
    if (previewContainer) previewContainer.style.display = 'none';
    if (emptyPrompt) emptyPrompt.style.display = 'block';
}

// ── Live Summary & Hidden Field Sync ────────────────────────────
function updateLiveSummary() {
    const worker = getSelectedWorker();
    if (!worker) return;

    // Worker Name
    const sumWorker = document.getElementById('sumWorkerName');
    if (sumWorker) {
        sumWorker.innerHTML = `${worker.name} ${worker.is_verified ? '<span style="color:#10B981;font-size:0.75rem;display:inline-flex;align-items:center;"><svg width="12" height="12" fill="currentColor" viewBox="0 0 24 24"><path d="M9 16.17L4.83 12l-1.42 1.41L9 19 21 7l-1.41-1.41L9 16.17z"/></svg></span>' : ''}`;
    }

    // Category
    const service = getSelectedService();
    const sumCat = document.getElementById('sumCategory');
    if (sumCat) {
        sumCat.textContent = service ? service.name : 'Select a service';
    }

    // Rate
    const sumRate = document.getElementById('sumRate');
    if (sumRate) {
        sumRate.textContent = `₱${Number(worker.hourly_rate || 0).toFixed(2)} / hr`;
    }

    // Schedule
    const schedRaw = document.getElementById('inputScheduledAt')?.value;
    const sumSched = document.getElementById('sumSchedule');
    if (sumSched) {
        if (schedRaw) {
            const d = new Date(schedRaw);
            if (!isNaN(d.getTime())) {
                sumSched.textContent = d.toLocaleString('en-US', {
                    weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true
                });
            } else {
                sumSched.textContent = schedRaw;
            }
        } else {
            sumSched.textContent = 'Please pick a slot above';
        }
    }

    // Hidden Form Inputs
    const postWorker = document.getElementById('postWorkerId');
    if (postWorker) postWorker.value = worker.id;

    const postLat = document.getElementById('postLat');
    const postLng = document.getElementById('postLng');
    if (postLat) postLat.value = hasCustomCustomerPin && customerLat ? customerLat : '';
    if (postLng) postLng.value = hasCustomCustomerPin && customerLng ? customerLng : '';
}

// ── Validation for Final Submission ──────────────────────────────
function validateStep2(showAlert = true) {
    const alertBox = document.getElementById('step2ValidationAlert');
    if (alertBox) alertBox.style.display = 'none';

    const worker = getSelectedWorker();
    if (!worker) {
        if (showAlert) {
            bookingToast.warning('Worker Required', 'Please select a worker first.');
            goToStep(1);
        }
        return false;
    }

    const service = getSelectedService();
    if (!service) {
        if (showAlert) {
            bookingToast.warning('Service Required', 'Please choose a service for your booking.');
            goToStep(1);
        }
        return false;
    }

    const desc = (document.getElementById('inputJobDescription')?.value || '').trim();
    const scheduled = (document.getElementById('inputScheduledAt')?.value || '').trim();
    const street = (document.getElementById('inputStreet')?.value || '').trim();
    const brgy = (document.getElementById('inputBarangay')?.value || '').trim();

    if (desc.length < 5) {
        if (showAlert) {
            bookingToast.warning('Job Description Required', 'Please provide a detailed job description (at least 5 characters) so the worker can prepare appropriate tools.');
            document.getElementById('inputJobDescription')?.focus();
        }
        return false;
    }

    // ── Primary Booking Validation Toast Replacement ──────────────
    if (!scheduled) {
        updateScheduledAtHiddenInput();
    }
    const currentScheduled = (document.getElementById('inputScheduledAt')?.value || '').trim();
    if (!currentScheduled) {
        if (showAlert) {
            bookingToast.warning('Select Your Appointment', 'Please choose a preferred date and time slot in Step 1.');
            goToStep(1);
        }
        return false;
    }

    const slotInput = document.getElementById('filterBookingSlot')?.value;
    const schedDate = new Date(currentScheduled.replace(' ', 'T'));
    if (slotInput !== 'immediate' && (isNaN(schedDate.getTime()) || schedDate.getTime() < (Date.now() - 300000))) {
        if (showAlert) {
            bookingToast.warning('Invalid Appointment Time', 'The selected appointment time is in the past. Please choose a future time slot in Step 1.');
            goToStep(1);
        }
        return false;
    }

    if (!street || !brgy) {
        if (showAlert) {
            bookingToast.warning('Address Incomplete', 'Please provide your street address and select a Bacolod City barangay.');
            if (!street) document.getElementById('inputStreet')?.focus();
            else document.getElementById('inputBarangay')?.focus();
        }
        return false;
    }

    return true;
}

function validateStep2AndProceed(showAlert = true) {
    if (!validateStep2(showAlert)) {
        return false;
    }
    goToStep(3);
    return true;
}

function populateStep3Review() {
    const worker = getSelectedWorker();
    const service = getSelectedService();

    // Worker card
    const nameEl = document.getElementById('step3WorkerName');
    if (nameEl && worker) {
        nameEl.textContent = worker.name;
    }

    const avatarEl = document.getElementById('step3WorkerAvatar');
    if (avatarEl && worker) {
        if (worker.avatar) {
            avatarEl.innerHTML = `<img src="${worker.avatar}" alt="${escapeWorkerMapText(worker.name)}" style="width:100%;height:100%;object-fit:cover;">`;
        } else {
            avatarEl.textContent = (worker.name || 'W').charAt(0).toUpperCase();
        }
    }

    const svcEl = document.getElementById('step3ServiceBadge');
    if (svcEl) {
        svcEl.textContent = service ? service.name : 'Home Service';
    }

    const rateEl = document.getElementById('step3WorkerRateDisplay');
    if (rateEl && worker) {
        rateEl.textContent = `₱${Number(worker.hourly_rate || 0).toFixed(2)} / hr · Cash upon completion`;
    }

    // Appointment schedule
    const schedRaw = document.getElementById('inputScheduledAt')?.value;
    const schedEl = document.getElementById('step3ReviewSchedule');
    if (schedEl) {
        if (schedRaw) {
            const d = new Date(schedRaw);
            if (!isNaN(d.getTime())) {
                schedEl.textContent = d.toLocaleString('en-US', {
                    weekday: 'short', month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true
                });
            } else {
                schedEl.textContent = schedRaw;
            }
        } else {
            schedEl.textContent = 'Not selected';
        }
    }

    // Service address
    const street = (document.getElementById('inputStreet')?.value || '').trim();
    const brgy = (document.getElementById('inputBarangay')?.value || '').trim();
    const addrEl = document.getElementById('step3ReviewAddress');
    if (addrEl) {
        addrEl.textContent = [street, brgy, 'Bacolod City'].filter(Boolean).join(', ');
    }

    // Description
    const desc = (document.getElementById('inputJobDescription')?.value || '').trim();
    const descEl = document.getElementById('step3ReviewDesc');
    if (descEl) {
        descEl.textContent = desc || '—';
    }

    // Optional Photo preview
    const photoWrapper = document.getElementById('step3PhotoPreviewWrapper');
    const photoImg = document.getElementById('step3ReviewPhoto');
    const photoInput = document.getElementById('inputJobPhoto');
    if (photoWrapper && photoImg) {
        if (photoInput && photoInput.files && photoInput.files[0]) {
            const reader = new FileReader();
            reader.onload = function (e) {
                photoImg.src = e.target.result;
                photoWrapper.style.display = 'block';
            };
            reader.readAsDataURL(photoInput.files[0]);
        } else {
            photoWrapper.style.display = 'none';
        }
    }
}

function updateCostBreakdown() {
    const worker = getSelectedWorker();
    const hourlyRate = worker ? Number(worker.hourly_rate || 0) : 0;
    const durationSelect = document.getElementById('estimatedDurationSelect');
    const duration = durationSelect ? Number(durationSelect.value || 2) : 2;
    const minHours = Number(worker?.minimum_billable_hours ?? 1);
    const termsMinimum = document.getElementById('termsMinimumHours');
    if (termsMinimum) termsMinimum.textContent = minHours.toFixed(1);
    const termsRate = document.getElementById('termsHourlyRate');
    if (termsRate) termsRate.textContent = `₱${hourlyRate.toFixed(2)} / hour`;
    const rateCents = Math.round(hourlyRate * 100);
    const minCharge = Math.round(rateCents * minHours) / 100;
    const laborCost = Math.round(rateCents * Math.max(duration, minHours)) / 100;

    const costWorkerRate = document.getElementById('costWorkerRate');
    if (costWorkerRate) costWorkerRate.textContent = `₱${hourlyRate.toFixed(2)} / hr`;

    const costMinChargeNotice = document.getElementById('costMinChargeNotice');
    if (costMinChargeNotice) {
        costMinChargeNotice.textContent = `${minHours.toFixed(1)} hrs minimum billing (₱${minCharge.toFixed(2)} min)`;
    }

    const calcRowRate = document.getElementById('calcRowRate');
    if (calcRowRate) calcRowRate.textContent = `₱${hourlyRate.toFixed(2)} / hr`;

    const calcRowDuration = document.getElementById('calcRowDuration');
    if (calcRowDuration) {
        calcRowDuration.textContent = `${duration} hour${duration > 1 ? 's' : ''}`;
    }

    const calcMinTag = document.getElementById('calcMinTag');
    if (calcMinTag) {
        calcMinTag.textContent = `${minHours} hr Minimum Applied`;
        calcMinTag.style.display = (duration < minHours) ? 'inline-block' : 'none';
    }

    const calcRowLabor = document.getElementById('calcRowLabor');
    if (calcRowLabor) calcRowLabor.textContent = `₱${laborCost.toFixed(2)}`;

    const calcRowTotal = document.getElementById('calcRowTotal');
    if (calcRowTotal) calcRowTotal.textContent = `₱${laborCost.toFixed(2)}`;
}

function showStep2Error(msg) {
    const alertBox = document.getElementById('step2ValidationAlert');
    if (alertBox) {
        alertBox.textContent = msg;
        alertBox.style.display = 'block';
        alertBox.scrollIntoView({ behavior: prefersReducedMotion() ? 'auto' : 'smooth', block: 'center' });
    }
    bookingToast.warning('Select Your Appointment', msg);
}

// ── Booking Form Submission Handler ──────────────────────────────
function initBookingFormSubmission() {
    const mainBookingForm = document.getElementById('bookingMainForm');
    if (!mainBookingForm) return;

    mainBookingForm.addEventListener('submit', function (e) {
        if (!validateStep2(true)) {
            e.preventDefault();
            return false;
        }
        if (currentStep !== 3) {
            e.preventDefault();
            goToStep(3);
            return false;
        }
        if (isSubmitting) {
            e.preventDefault();
            return false;
        }
        isSubmitting = true;
        const btn = document.getElementById('btnConfirmBook');
        if (btn) {
            btn.disabled = true;
            const hourIcon = window.BOOKING_CONFIG?.svgIcons?.hourglass16 || '';
            btn.innerHTML = `${hourIcon} Submitting Request...`;
            btn.style.opacity = '0.7';
        }
    });
}

// ── Map & DSS Logic ──────────────────────────────────────────────
function initBookingMap() {
    const mapEl = document.getElementById('bookingMap');
    if (!mapEl || map) return;

    if (typeof L === 'undefined') {
        setTimeout(initBookingMap, 100);
        return;
    }

    const cfg = window.BOOKING_CONFIG || {};
    const bacolodPolygon = cfg.bacolodPolygon || [];
    const initLat = customerLat || BACOLOD_LAT;
    const initLng = customerLng || BACOLOD_LNG;

    try {
        map = L.map('bookingMap', {
            zoomControl: true,
            scrollWheelZoom: true
        }).setView([initLat, initLng], 13);

        let bookingTileLayer = null;
        function updateBookingMapTheme() {
            if (bookingTileLayer) {
                map.removeLayer(bookingTileLayer);
            }
            bookingTileLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors',
                maxZoom: 19
            }).addTo(map);
        }
        updateBookingMapTheme();
        document.getElementById('themeToggle')?.addEventListener('click', () => {
            setTimeout(updateBookingMapTheme, 80);
        });

        if (bacolodPolygon && bacolodPolygon.length > 0) {
            const boundaryPolygonLayer = L.polygon(bacolodPolygon, {
                color: '#6366F1',
                weight: 2,
                fillColor: '#6366F1',
                fillOpacity: 0.05,
                dashArray: '5, 5'
            }).addTo(map);
            boundaryPolygonLayer.bindTooltip('Bacolod City Service Zone (All eligible workers serve citywide)', { sticky: true });
        }

        map.on('click', function (e) {
            const lat = e.latlng.lat;
            const lng = e.latlng.lng;
            if (!isWithinBacolodPolygon(lat, lng, bacolodPolygon)) {
                bookingToast.warning('Outside Service Zone', 'The clicked location is outside the Bacolod City service boundary. FixItPro services are only available within Bacolod City.');
                return;
            }
            setCustomerLocation(lat, lng);
        });

        // GPS Crosshair Control
        const GpsControl = L.Control.extend({
            options: { position: 'topleft' },
            onAdd: function () {
                const container = L.DomUtil.create('div', 'leaflet-bar');
                const btn = L.DomUtil.create('a', 'leaflet-control-gps', container);
                btn.href = '#';
                btn.title = 'Center on My Current Location';
                btn.setAttribute('role', 'button');
                btn.setAttribute('aria-label', 'Locate Me');
                btn.innerHTML = `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="7"/><line x1="12" y1="2" x2="12" y2="5"/><line x1="12" y1="19" x2="12" y2="22"/><line x1="2" y1="12" x2="5" y2="12"/><line x1="19" y1="12" x2="22" y2="12"/></svg>`;
                L.DomEvent.disableClickPropagation(btn);
                btn.onclick = function (e) {
                    e.preventDefault();
                    locateCustomerGps();
                };
                return container;
            }
        });
        map.addControl(new GpsControl());

        setTimeout(() => {
            if (map) map.invalidateSize();
        }, 200);

        if (customerLat && customerLng) {
            setCustomerLocation(customerLat, customerLng);
        }
    } catch (err) {
        console.error('Error initializing Leaflet map:', err);
    }
}

function locateCustomerGps() {
    if (!navigator.geolocation) {
        bookingToast.warning('Geolocation Unavailable', 'Geolocation is not supported by your browser.');
        return;
    }
    bookingToast.info('Locating', 'Fetching current GPS location...');
    navigator.geolocation.getCurrentPosition(
        function (pos) {
            const lat = pos.coords.latitude;
            const lng = pos.coords.longitude;
            if (!isWithinBacolodPolygon(lat, lng)) {
                bookingToast.warning('Outside Bacolod', 'Your current location is outside Bacolod City service zone. Showing Bacolod City center.');
                if (map) map.setView([BACOLOD_LAT, BACOLOD_LNG], 14);
                return;
            }
            setCustomerLocation(lat, lng);
            if (map) map.setView([lat, lng], 15);
            bookingToast.success('Location Found', 'Pinned your location in Bacolod City.');
        },
        function (err) {
            bookingToast.warning('Location Notice', 'Could not obtain GPS coordinates. Please click on the map to pin your location.');
        },
        { enableHighAccuracy: true, timeout: 8000, maximumAge: 60000 }
    );
}

function fuzzyMatchBarangay(candidate) {
    if (!candidate) return null;
    const select = document.getElementById('inputBarangay');
    if (!select) return null;

    const normalize = (s) => String(s || '').toLowerCase()
        .replace(/(barangay|brgy|bgy|city|bacolod)[.\s]*/gi, '')
        .replace(/[^a-z0-9]/gi, '')
        .trim();

    const candNorm = normalize(candidate);
    if (!candNorm) return null;

    // Pass 1: Exact match after normalization
    const exactMatches = [];
    for (let i = 0; i < select.options.length; i++) {
        const val = select.options[i].value;
        if (!val) continue;
        if (candNorm === normalize(val)) {
            exactMatches.push(val);
        }
    }
    if (exactMatches.length === 1) return exactMatches[0];
    if (exactMatches.length > 1) return null;

    if (/^\d+$/.test(candNorm)) return null;
    if (candNorm.length < 4) return null;

    // Pass 2: Partial match
    const partialMatches = [];
    for (let i = 0; i < select.options.length; i++) {
        const val = select.options[i].value;
        if (!val) continue;
        const optNorm = normalize(val);
        if (optNorm.includes(candNorm) || candNorm.includes(optNorm)) {
            partialMatches.push(val);
        }
    }
    if (partialMatches.length === 1) return partialMatches[0];
    return null;
}

function reverseGeocodeAddress(lat, lng, baseUrl) {
    const url = baseUrl + '/api/reverse_geocode.php?lat=' + encodeURIComponent(lat) + '&lng=' + encodeURIComponent(lng);
    fetch(url, { credentials: 'same-origin' })
        .then(res => res.ok ? res.json() : null)
        .then(data => {
            if (!data || !data.success || !data.address) return;
            const addr = data.address;

            const streetVal = addr.road || addr.pedestrian || addr.street || addr.neighbourhood || addr.suburb || '';
            const streetInput = document.getElementById('inputStreet');
            if (streetInput && streetVal) {
                streetInput.value = streetVal;
            }

            const candidates = [
                addr.quarter,
                addr.suburb,
                addr.village,
                addr.neighbourhood,
                addr.city_district,
                addr.residential
            ].filter(Boolean);

            let matchedBarangay = null;
            for (const cand of candidates) {
                matchedBarangay = fuzzyMatchBarangay(cand);
                if (matchedBarangay) break;
            }

            if (!matchedBarangay && data.display_name) {
                const parts = data.display_name.split(',').map(s => s.trim());
                for (const part of parts) {
                    matchedBarangay = fuzzyMatchBarangay(part);
                    if (matchedBarangay) break;
                }
            }

            if (matchedBarangay) {
                const brgySelect = document.getElementById('inputBarangay');
                if (brgySelect) {
                    brgySelect.value = matchedBarangay;
                }
            }

            updateLiveSummary();
        })
        .catch(() => { });
}

function debounceReverseGeocode(lat, lng, baseUrl) {
    if (reverseGeocodeTimer) clearTimeout(reverseGeocodeTimer);
    reverseGeocodeTimer = setTimeout(() => {
        reverseGeocodeAddress(lat, lng, baseUrl);
    }, 600);
}

function setCustomerLocation(lat, lng) {
    if (!isWithinBacolodPolygon(lat, lng)) return;
    if (lat !== customerLat || lng !== customerLng) {
        const confirmation = document.querySelector('input[name="destination_confirmed"]');
        if (confirmation) confirmation.checked = false;
    }
    customerLat = lat;
    customerLng = lng;
    hasCustomCustomerPin = true;

    if (!map) return;

    if (customerMarker) {
        customerMarker.setLatLng([lat, lng]);
    } else {
        const custIcon = L.divIcon({
            className: 'fixit-customer-pin-container customer-pin-icon',
            html: `
                <div class="fixit-customer-pin" title="Your Service Address (Drag to relocate)">
                    <div class="fixit-pin-pulse customer-pulse"></div>
                    <svg class="fixit-pin-shape" width="38" height="48" viewBox="0 0 38 48" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M19 46C19 46 35 29 35 18C35 8.611 27.837 1 19 1C10.163 1 3 8.611 3 18C3 29 19 46 19 46Z" fill="#0284C7" stroke="#ffffff" stroke-width="2.5"/>
                    </svg>
                    <div class="fixit-pin-avatar customer-avatar">
                        <svg width="15" height="15" fill="#0284C7" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5a2.5 2.5 0 0 1 0-5 2.5 2.5 0 0 1 0 5z"/></svg>
                    </div>
                </div>
            `,
            iconSize: [38, 48],
            iconAnchor: [19, 46],
            popupAnchor: [0, -48]
        });
        customerMarker = L.marker([lat, lng], { icon: custIcon, draggable: true }).addTo(map);

        customerMarker.on('dragend', function (e) {
            const p = e.target.getLatLng();
            if (!isWithinBacolodPolygon(p.lat, p.lng)) {
                bookingToast.warning('Outside Service Zone', 'The dragged location is outside the Bacolod City service boundary. FixItPro services are only available within Bacolod City.');
                customerMarker.setLatLng([customerLat, customerLng]);
                return;
            }
            setCustomerLocation(p.lat, p.lng);
        });
    }
    customerMarker.bindPopup(`
        <div class="fixit-customer-popup">
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">
                <span style="color:#0284C7;display:inline-flex;align-items:center;"><svg width="18" height="18" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5a2.5 2.5 0 0 1 0-5 2.5 2.5 0 0 1 0 5z"/></svg></span>
                <strong style="font-size:0.95rem;color:var(--text-primary, #F1F5F9);">Your Service Address</strong>
            </div>
            <p style="margin:0;font-size:0.8rem;color:var(--text-muted, #94A3B8);line-height:1.4;">Bacolod City service boundary. Drag this pin or click anywhere on the map to relocate.</p>
        </div>
    `, {
        className: 'fixit-custom-leaflet-popup',
        offset: [0, -48]
    }).openPopup();

    const overlayText = document.getElementById('mapOverlayText');
    if (overlayText) {
        overlayText.textContent = 'Service address pinned in Bacolod City. Workers sorted by proximity.';
    }

    const postLat = document.getElementById('postLat');
    const postLng = document.getElementById('postLng');
    if (postLat) postLat.value = lat;
    if (postLng) postLng.value = lng;

    const baseUrl = window.BOOKING_CONFIG?.baseUrl || '';
    debounceReverseGeocode(lat, lng, baseUrl);

    fetchWorkersViaDSS();
}

function onCategoryFilterChange() {
    const nextServiceId = Number(document.getElementById('filterCategory')?.value) || 0;
    if (nextServiceId !== Number(selectedServiceId)) {
        clearPreselectedWorker();
        const postWorker = document.getElementById('postWorkerId');
        if (postWorker) postWorker.value = '';
        document.querySelectorAll('.step1-worker-card, .worker-item-card').forEach(card => card.classList.remove('selected'));
    }
    selectedServiceId = nextServiceId;
    syncBookingSelectionUrl();
    updateSelectedServiceSummary();
    fetchWorkersViaDSS();
}

function onScheduleFilterChange() {
    clearSlotSelection();
    updateScheduledAtHiddenInput();
    fetchWorkersViaDSS();
}

function getSelectedScheduleDatetime() {
    const dateInput = document.getElementById('filterBookingDate')?.value;
    const slotInput = document.getElementById('filterBookingSlot')?.value;
    if (!dateInput) return null;
    if (!slotInput) return null;
    if (slotInput === 'immediate') {
        const now = new Date();
        const y = now.getFullYear();
        const m = String(now.getMonth() + 1).padStart(2, '0');
        const d = String(now.getDate()).padStart(2, '0');
        const hours = String(now.getHours()).padStart(2, '0');
        const mins = String(now.getMinutes()).padStart(2, '0');
        return `${y}-${m}-${d} ${hours}:${mins}:00`;
    }
    const slotTime = (slotInput && slotInput.length === 5) ? (slotInput + ':00') : (slotInput || '10:00:00');
    return `${dateInput} ${slotTime}`;
}

function updateScheduledAtHiddenInput() {
    const dt = getSelectedScheduleDatetime();
    const hidden = document.getElementById('inputScheduledAt');
    if (hidden) hidden.value = dt || '';

    const display = document.getElementById('step2AppointmentDisplay');
    const slotSelect = document.getElementById('filterBookingSlot');
    const dateInput = document.getElementById('filterBookingDate')?.value;
    if (display && dateInput) {
        const d = new Date(dateInput + 'T00:00:00');
        const dateStr = d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
        const timeLabel = slotSelect?.value === 'immediate'
            ? 'Immediate / ASAP'
            : (slotSelect?.selectedOptions[0]?.textContent || slotSelect?.value || '10:00 AM');
        display.textContent = `${dateStr} at ${timeLabel}`;
    }
    updateLiveSummary();
}

function onSortChange() {
    fetchWorkersViaDSS();
}

let discoverySequence = 0, discoveryController = null;
function fetchWorkersViaDSS() {
    const sequence = ++discoverySequence;
    discoveryController?.abort();
    const controller = discoveryController = new AbortController();
    const timeout = setTimeout(()=>controller.abort(),12000);
    const cat = document.getElementById('filterCategory')?.value || '';
    const dateVal = document.getElementById('filterBookingDate')?.value || '';
    const slotVal = document.getElementById('filterBookingSlot')?.value || '';
    const btn = document.getElementById('btnRefreshWorkers');
    const overlayText = document.getElementById('mapOverlayText');
    const listContainer = document.getElementById('workersListContainer');
    const countLabel = document.getElementById('workerCountLabel');

    const hourIcon = window.BOOKING_CONFIG?.svgIcons?.hourglass14 || '';
    const searchIcon = window.BOOKING_CONFIG?.svgIcons?.search14 || '';

    if (btn) {
        btn.innerHTML = `${hourIcon} Searching...`;
        btn.disabled = true;
    }
    if (overlayText) {
        overlayText.textContent = 'Finding verified workers in Bacolod City...';
    }

    if (map) {
        workerMarkers.forEach(m => map.removeLayer(m));
    }
    workerMarkers = [];

    const sortSelect = document.getElementById('dssSortSelect');
    const sortVal = sortSelect ? sortSelect.value : 'recommended';
    const lat = customerLat || BACOLOD_LAT;
    const lng = customerLng || BACOLOD_LNG;
    const baseUrl = window.BOOKING_CONFIG?.baseUrl || '';
    // Omit an absent location so the API can disclose its unchanged city-centre reference.
    const hasServiceCoordinates = Number.isFinite(customerLat) && Number.isFinite(customerLng);
    let url = baseUrl + '/api/dss.php?sort=' + encodeURIComponent(sortVal)
        + (hasServiceCoordinates ? '&lat=' + lat + '&lng=' + lng : '')
        + (cat ? '&category=' + cat : '');
    if (dateVal) url += '&date=' + encodeURIComponent(dateVal);
    if (slotVal) url += '&slot=' + encodeURIComponent(slotVal);

    url += '&duration_hours=' + encodeURIComponent(document.getElementById('estimatedDurationSelect')?.value || '2');
    if (listContainer) listContainer.textContent = 'Checking eligible workers...';
    if (countLabel) countLabel.textContent = 'Checking availability...';
    workersData = [];
    fetch(url, {signal:controller.signal})
        .then(async res => { const data = await res.json(); if (!res.ok) throw new Error(data.error || 'Unable to load workers.'); return data; })
        .then(data => {
            if (sequence !== discoverySequence) return;
            if (btn) {
                btn.innerHTML = `${searchIcon} Search Bacolod Workers`;
                btn.disabled = false;
            }

            if (data.error) throw new Error(data.error);

            const workers = Array.isArray(data) ? data : (data.workers || []);
            workersData = workers;
            if (selectedWorker && !workers.some(w=>Number(w.id)===Number(selectedWorker.id))) clearPreselectedWorker();
            if (countLabel) {
                countLabel.textContent = `${workers.length} eligible worker${workers.length === 1 ? '' : 's'}`;
            }
            if (overlayText) {
                overlayText.textContent = `${workers.length} eligible worker${workers.length === 1 ? '' : 's'} in Bacolod City`;
            }

            if (!listContainer) return;
            listContainer.innerHTML = '';

            if (workers.length === 0) {
                const search24 = window.BOOKING_CONFIG?.svgIcons?.search24 || '';
                listContainer.innerHTML = `
                    <div style="text-align:center;padding:2.5rem 1.5rem;color:var(--text-muted);border:1px dashed var(--border);border-radius:var(--radius-lg);background:var(--bg-secondary);">
                        <div style="width:48px;height:48px;margin:0 auto 1rem;border-radius:50%;background:rgba(99,102,241,0.1);color:var(--color-primary);display:flex;align-items:center;justify-content:center;">
                            ${search24}
                        </div>
                        <h4 style="margin:0 0 0.5rem;color:var(--text-primary);font-size:1.05rem;">No Eligible Workers Found</h4>
                        <p style="margin:0 0 1rem;font-size:0.85rem;line-height:1.5;">No active verified workers currently matched this service and slot in Bacolod City. Try expanding your search or selecting a different time slot.</p>
                        <button type="button" class="btn btn-primary btn-sm" onclick="document.getElementById('filterCategory').value='';document.getElementById('filterBookingSlot').value='immediate';onCategoryFilterChange();">
                            Reset Filters
                        </button>
                    </div>
                `;
                return;
            }

            const bounds = [];
            if (customerMarker) {
                bounds.push([customerLat || BACOLOD_LAT, customerLng || BACOLOD_LNG]);
            }

            // Radial separation for identical coords
            const coordGroups = {};
            workers.forEach(w => {
                if (w.lat && w.lng) {
                    const key = `${Number(w.lat).toFixed(4)},${Number(w.lng).toFixed(4)}`;
                    if (!coordGroups[key]) coordGroups[key] = [];
                    coordGroups[key].push(w);
                }
            });

            workers.forEach((w, idx) => {
                const ratingDisplay = getWorkerRatingDisplay(w);
                const currentSel = getSelectedWorker();
                const isSelected = currentSel && Number(currentSel.id) === Number(w.id);
                const isTopMatch = idx === 0 && sortVal === 'recommended';

                const avatarImg = w.avatar
                    ? `<img src="${w.avatar}" alt="${w.name}" style="width:38px;height:38px;border-radius:50%;object-fit:cover;">`
                    : `<div style="width:38px;height:38px;border-radius:50%;background:linear-gradient(135deg,var(--color-primary),var(--color-secondary));color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:1rem;">${w.name.charAt(0)}</div>`;

                let marker = null;
                if (map && w.lat && w.lng) {
                    let markerLat = Number(w.lat);
                    let markerLng = Number(w.lng);
                    const coordKey = `${markerLat.toFixed(4)},${markerLng.toFixed(4)}`;
                    const group = coordGroups[coordKey] || [];
                    if (group.length > 1) {
                        const groupIdx = group.indexOf(w);
                        const angle = (2 * Math.PI * groupIdx) / group.length;
                        const offsetRadius = 0.00035;
                        markerLat += offsetRadius * Math.sin(angle);
                        markerLng += offsetRadius * Math.cos(angle);
                    }

                    const markerColor = w.can_book_immediate ? '#10B981' : (w.accepts_advance_booking ? '#F59E0B' : '#64748B');
                    const statusClass = w.can_book_immediate ? 'status-online' : (w.accepts_advance_booking ? 'status-advance' : 'status-offline');
                    const initial = w.name ? escapeWorkerMapText(w.name.charAt(0).toUpperCase()) : 'W';
                    const pinAvatarHtml = w.avatar
                        ? `<img src="${w.avatar}" alt="${escapeWorkerMapText(w.name)}" class="fixit-pin-avatar-img">`
                        : `<span class="fixit-pin-avatar-initial">${initial}</span>`;

                    const pinHtml = `
                        <div class="fixit-worker-pin ${statusClass} ${isSelected ? 'is-selected' : ''}" data-worker-id="${w.id}" title="${escapeWorkerMapText(w.name)} (${escapeWorkerMapText(w.status_label || 'Availability verified')})">
                            ${w.can_book_immediate ? '<div class="fixit-pin-pulse"></div>' : ''}
                            <svg class="fixit-pin-shape" width="38" height="48" viewBox="0 0 38 48" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path d="M19 46C19 46 35 29 35 18C35 8.611 27.837 1 19 1C10.163 1 3 8.611 3 18C3 29 19 46 19 46Z" fill="${markerColor}" stroke="#ffffff" stroke-width="2.5"/>
                            </svg>
                            <div class="fixit-pin-avatar">
                                ${pinAvatarHtml}
                            </div>
                            <span class="fixit-pin-dot ${statusClass}"></span>
                        </div>
                    `;

                    marker = L.marker([markerLat, markerLng], {
                        icon: L.divIcon({
                            className: 'fixit-worker-pin-container worker-availability-marker',
                            html: pinHtml,
                            iconSize: [38, 48],
                            iconAnchor: [19, 46],
                            popupAnchor: [0, -48]
                        })
                    }).addTo(map);
                    marker._workerId = w.id;

                    const filterCatVal = document.getElementById('filterCategory')?.value || '';
                    const escapeName = escapeWorkerMapText(w.name);
                    const escapeService = escapeWorkerMapText(w.service || 'Skilled Professional');
                    const hourlyRateFormatted = Number(w.hourly_rate || 0).toLocaleString('en-PH', { minimumFractionDigits: 0, maximumFractionDigits: 0 });
                    const distFormatted = (w.distance_km !== null && w.distance_km !== undefined)
                        ? `${Number(w.distance_km).toFixed(2)} km straight-line`
                        : 'Bacolod City';

                    const statusBadgeText = w.can_book_immediate
                        ? 'Online · Check appointment schedule'
                        : (w.accepts_advance_booking ? 'Advance Booking Available' : (w.status_label || 'Offline · Check Schedule'));

                    const statusBadgeClass = w.can_book_immediate ? 'badge-available' : (w.accepts_advance_booking ? 'badge-advance' : 'badge-offline');

                    const popupAvatar = w.avatar
                        ? `<img src="${w.avatar}" alt="${escapeName}" class="popup-avatar-img">`
                        : `<div class="popup-avatar-placeholder">${initial}</div>`;

                    const ratingContent = ratingDisplay.hasReviews
                        ? `<span class="popup-rating-stars"><svg width="13" height="13" fill="#F59E0B" viewBox="0 0 24 24"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg> <strong>${ratingDisplay.label}</strong> <span class="popup-review-count">(${ratingDisplay.reviewCount})</span></span>`
                        : `<span class="popup-rating-new"><svg width="12" height="12" fill="#10B981" viewBox="0 0 24 24"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg> ${ratingDisplay.label}</span>`;

                    const ctaLabel = w.can_book_immediate ? 'Book Now →' : (w.accepts_advance_booking ? 'Choose Date →' : 'View Schedule →');

                    const popupScore = w.score_breakdown?.match_pct;
                    const popupHtml = `
                        <div class="fixit-rich-popup-card">
                            <div class="popup-card-header">
                                <div class="popup-avatar-wrapper">
                                    ${popupAvatar}
                                    <span class="popup-status-indicator ${statusClass}"></span>
                                </div>
                                <div class="popup-header-info">
                                    <div class="popup-name-row">
                                        <h4 class="popup-worker-name">${escapeName}</h4>
                                        ${w.is_verified ? '<span class="popup-verified-badge" title="Verified Professional"><svg width="13" height="13" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg></span>' : ''}
                                    </div>
                                    <div class="popup-service-tag">${escapeService}</div>
                                </div>
                            </div>

                            <div class="popup-card-body">
                                <div class="popup-stats-row">
                                    <div class="popup-stat-item">
                                        ${ratingContent}
                                    </div>
                                    <div class="popup-stat-item popup-rate">
                                        <span class="popup-price-label">₱${hourlyRateFormatted}</span><small>/hr</small>
                                    </div>
                                </div>

                                <div class="popup-meta-row">
                                    <span class="popup-status-pill ${statusBadgeClass}">
                                        <span class="popup-pill-dot"></span> ${escapeWorkerMapText(statusBadgeText)}
                                    </span>
                                    <span class="popup-dist-text" title="Straight-line distance from pinned address">${distFormatted}</span>
                                </div>
                            </div>

                            <p class="dss-map-score">Ranking score: ${Number.isFinite(popupScore) ? popupScore : 'Unavailable'} / 100 · Approximate straight-line distance</p>
                            <button type="button" class="btn btn-ghost btn-sm" data-dss-worker-id="${Number(w.id)}" aria-controls="dssPopover_${Number(w.id)}" aria-expanded="false" onclick="toggleRankPopover(event, ${Number(w.id)})">Why this ranking?</button>
                            <div class="popup-card-actions">
                                <a href="${baseUrl}/customer/worker_profile.php?id=${w.id}${filterCatVal ? '&category=' + encodeURIComponent(filterCatVal) : ''}" target="_blank" class="popup-btn-profile">
                                    Profile
                                </a>
                                <button type="button" class="btn-worker-map-select popup-btn-select" data-worker-id="${w.id}">
                                    ${ctaLabel}
                                </button>
                            </div>
                        </div>
                    `;

                    marker.bindPopup(popupHtml, {
                        className: 'fixit-custom-leaflet-popup',
                        closeButton: true,
                        autoPan: true,
                        autoPanPadding: [35, 35],
                        maxWidth: 290,
                        minWidth: 260
                    });

                    // Interactive click & hover behavior
                    let markerHoverTimer = null;
                    marker.on('mouseover', function () {
                        clearTimeout(markerHoverTimer);
                        marker.openPopup();
                        const pinEl = marker.getElement()?.querySelector('.fixit-worker-pin');
                        if (pinEl) pinEl.classList.add('is-hovered');
                    });

                    marker.on('mouseout', function () {
                        const pinEl = marker.getElement()?.querySelector('.fixit-worker-pin');
                        if (pinEl) pinEl.classList.remove('is-hovered');
                        markerHoverTimer = setTimeout(() => {
                            const popupEl = map.getContainer().querySelector('.leaflet-popup');
                            const isHoveringPopup = popupEl && popupEl.matches(':hover');
                            const isCurrentSelected = getSelectedWorker() && Number(getSelectedWorker().id) === Number(w.id);
                            if (!isHoveringPopup && !isCurrentSelected) {
                                marker.closePopup();
                            }
                        }, 350);
                    });

                    marker.on('click', function () {
                        clearTimeout(markerHoverTimer);
                        const card = document.querySelector(`.step1-worker-card[data-worker-id="${w.id}"]`);
                        if (card) {
                            card.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                            card.classList.remove('card-flash-highlight');
                            void card.offsetWidth;
                            card.classList.add('card-flash-highlight');
                        }
                    });

                    workerMarkers.push(marker);
                    bounds.push([markerLat, markerLng]);
                }

                // Add Card to List (2-Column Financial Grid Layout)
                const item = document.createElement('div');
                item.className = 'step1-worker-card' + (isSelected ? ' selected' : '');
                item.dataset.workerId = w.id;
                item.style.cursor = 'pointer';

                item.addEventListener('mouseenter', () => {
                    if (marker && map) {
                        marker.openPopup();
                        const pinEl = marker.getElement()?.querySelector('.fixit-worker-pin');
                        if (pinEl) pinEl.classList.add('highlighted-pin');
                    }
                });

                item.addEventListener('mouseleave', () => {
                    const isCurrentSelected = getSelectedWorker() && Number(getSelectedWorker().id) === Number(w.id);
                    if (marker && !isCurrentSelected) {
                        marker.closePopup();
                    }
                    const pinEl = marker?.getElement()?.querySelector('.fixit-worker-pin');
                    if (pinEl) pinEl.classList.remove('highlighted-pin');
                });

                item.onclick = (e) => {
                    if (e.target.closest('button, a, .dss-rank-popover')) return;
                    if (marker && map) {
                        map.setView(marker.getLatLng(), 15, { animate: true });
                        marker.openPopup();
                    }
                };

                const statusDotClass = w.can_book_immediate ? 'online' : (w.is_busy ? 'busy' : 'offline');

                const cardAvatarHtml = `
                    <div class="worker-avatar-wrap">
                        ${w.avatar
                        ? `<img src="${w.avatar}" class="worker-avatar-thumb" alt="${escapeWorkerMapText(w.name)}">`
                        : `<div class="worker-avatar-placeholder">${w.name ? escapeWorkerMapText(w.name.charAt(0).toUpperCase()) : 'W'}</div>`
                    }
                        <span class="worker-status-dot-badge ${statusDotClass}" title="${escapeWorkerMapText(w.status_label || 'Status')}"></span>
                    </div>
                `;

                const verifiedBadge = w.is_verified
                    ? `<span class="verified-pro-tag"><svg width="10" height="10" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg> Verified Pro</span>`
                    : '';

                const sb = w.score_breakdown || {};
                const pts = sb.points || {};
                const weights = sb.weights || {};
                const matchPct = sb.match_pct;

                const dssRankPopoverHtml = renderDssBreakdown(w);

                // Curate non-repetitive highlights
                const curatedChips = [];
                if (w.experience && Number(w.experience) >= 2) {
                    curatedChips.push(`<span class="worker-curated-chip"><svg width="11" height="11" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg> ${w.experience}+ yrs exp</span>`);
                }
                if (w.certifications && w.certifications.length > 0) {
                    curatedChips.push(`<span class="worker-curated-chip highlight"><svg width="11" height="11" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M6.267 3.455a3.066 3.066 0 001.745-.723 3.066 3.066 0 013.976 0 3.066 3.066 0 001.745.723 3.066 3.066 0 012.812 2.812c.051.643.304 1.254.723 1.745a3.066 3.066 0 010 3.976 3.066 3.066 0 00-.723 1.745 3.066 3.066 0 01-2.812 2.812 3.066 3.066 0 00-1.745.723 3.066 3.066 0 01-3.976 0 3.066 3.066 0 00-1.745-.723 3.066 3.066 0 01-2.812-2.812 3.066 3.066 0 00-.723-1.745 3.066 3.066 0 010-3.976 3.066 3.066 0 00.723-1.745 3.066 3.066 0 012.812-2.812zm7.44 5.252a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg> Certified</span>`);
                } else if (Number(w.avg_rating || 0) >= 4.8 && Number(w.review_count || 0) >= 5) {
                    curatedChips.push(`<span class="worker-curated-chip highlight">Customer rating: ${Number(w.avg_rating).toFixed(1)} / 5</span>`);
                } else if (w.total_jobs && Number(w.total_jobs) >= 10) {
                    curatedChips.push(`<span class="worker-curated-chip highlight">⚡ Experienced</span>`);
                }

                const filterCatVal = document.getElementById('filterCategory')?.value || '';

                // 2-Column Worker Card: Main Details (Left) + Financial/CTA (Right)
                item.innerHTML = `
                    ${isTopMatch ? `<div class="worker-card-ribbon"><svg width="10" height="10" fill="currentColor" viewBox="0 0 20 20"><path d="M9.049 2.927c.3-.921 1.603-.921 1.902 0l1.07 3.292a1 1 0 00.95.69h3.462c.969 0 1.371 1.24.588 1.81l-2.8 2.034a1 1 0 00-.364 1.118l1.07 3.292c.3.921-.755 1.688-1.54 1.118l-2.8-2.034a1 1 0 00-1.175 0l-2.8 2.034c-.784.57-1.838-.197-1.539-1.118l1.07-3.292a1 1 0 00-.364-1.118L2.98 8.72c-.783-.57-.38-1.81.588-1.81h3.461a1 1 0 00.951-.69l1.07-3.292z"/></svg> First by ranking score</div>` : ''}
                    ${dssRankPopoverHtml}

                    <div class="worker-card-main-col">
                        <div style="display:flex;align-items:flex-start;gap:0.85rem;">
                            ${cardAvatarHtml}
                            <div style="flex:1;min-width:0;">
                                <div class="worker-name-group">
                                    <h4 class="worker-name-heading">${escapeWorkerMapText(w.name)}</h4>
                                    ${verifiedBadge}
                                </div>
                                <div class="worker-service-name" style="margin-top:2px;">
                                    <svg width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
                                    ${escapeWorkerMapText(w.service || 'Skilled Professional')}
                                </div>
                                <div class="worker-meta-stats" style="margin-top:4px;">
                                    <span class="meta-stat-item meta-rating-val">
                                        ${ratingDisplay.hasReviews
                                            ? `<svg width="12" height="12" fill="#F59E0B" viewBox="0 0 24 24"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
                                               ${ratingDisplay.label} <span style="color:var(--text-muted);font-weight:normal;">(${ratingDisplay.reviewCount})</span>`
                                            : ratingDisplay.label}
                                    </span>
                                    <span class="meta-stat-sep">•</span>
                                    <span class="meta-stat-item"><span>${w.total_jobs || 0} jobs</span></span>
                                </div>
                            </div>
                        </div>

                        ${curatedChips.length > 0 ? `
                            <div class="worker-curated-chips">
                                ${curatedChips.join('')}
                            </div>
                        ` : ''}

                        <div class="worker-availability-label ${statusDotClass}" style="margin-top:2px;">
                            <span class="avail-status-dot"></span>
                            <span>${escapeWorkerMapText(w.status_label || (w.can_book_immediate ? 'Available Now' : 'Accepts Bookings'))}</span>
                        </div>
                    </div>

                    <div class="worker-card-financial-col">
                        <div style="text-align:right;width:100%;">
                            <div class="worker-price-group">
                                <span class="worker-hourly-rate">₱${Number(w.hourly_rate).toFixed(0)}</span>
                                <span class="worker-rate-unit">/hr</span>
                                <div class="worker-price-subtext">Cash upon completion</div>
                            </div>
                        </div>

                        <div style="display:flex;flex-direction:column;align-items:flex-end;gap:5px;width:100%;">
                            <button type="button" class="dss-match-badge-btn" onclick="toggleRankPopover(event, '${w.id}')" title="View ranking explanation" aria-label="Ranking explanation for ${escapeWorkerMapText(w.name)}" data-dss-worker-id="${Number(w.id)}" aria-controls="dssPopover_${Number(w.id)}" aria-expanded="false">
                                <svg width="11" height="11" fill="currentColor" viewBox="0 0 24 24"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>
                                <span>${Number.isFinite(sb.match_pct) ? sb.match_pct : 'Unavailable'} / 100</span>
                                <span class="dss-why-text">(Why?)</span>
                            </button>
                            <span class="distance-pill" title="Straight-line distance from Bacolod location">
                                <svg width="10" height="10" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7zm0 9.5a2.5 2.5 0 0 1 0-5 2.5 2.5 0 0 1 0 5z"/></svg>
                                ${Number.isFinite(w.distance_km) ? w.distance_km.toFixed(1) + ' km straight-line' : 'Distance unavailable'}
                            </span>
                        </div>

                        <div style="width:100%;display:flex;flex-direction:column;gap:4px;">
                            <button type="button" class="btn-worker-card-select" data-worker-id="${w.id}" style="width:100%;">
                                Book Now →
                            </button>
                            <a href="${baseUrl}/customer/worker_profile.php?id=${w.id}${filterCatVal ? '&category=' + encodeURIComponent(filterCatVal) : ''}" target="_blank" class="btn-card-profile" onclick="event.stopPropagation()" style="font-size:0.72rem;padding:3px 8px;text-align:center;">
                                View Profile
                            </a>
                        </div>
                    </div>
                `;

                // Bind selectWorker click explicitly
                const cardBtn = item.querySelector('.btn-worker-card-select');
                if (cardBtn) {
                    cardBtn.addEventListener('click', (e) => {
                        e.stopPropagation();
                        selectWorker(w);
                    });
                }

                listContainer.appendChild(item);
            });

            if (map && bounds.length > 0) {
                map.fitBounds(bounds, { padding: [40, 40], maxZoom: 14 });
            }
        })
        .catch(err => {
            if (sequence !== discoverySequence) return;
            if (listContainer) listContainer.textContent = 'Unable to load eligible workers. Please retry.';
            if (countLabel) countLabel.textContent = 'Availability unavailable';
            console.error('Error fetching workers:', err);
            if (btn) {
                btn.innerHTML = `${searchIcon} Search Bacolod Workers`;
                btn.disabled = false;
            }
            if (overlayText) {
                overlayText.textContent = 'Error loading workers. Please retry.';
            }
        }).finally(()=>clearTimeout(timeout));
}

// ── Schedule Picker ──────────────────────────────────────────────
function initSchedulePickerForWorker(worker) {
    const lbl = document.getElementById('scheduleWorkerNameLabel');
    if (lbl && worker) lbl.textContent = worker.name;

    calViewDate = new Date();
    selectedDateStr = getTodayStr();
    renderCalendar();
    selectCalendarDate(selectedDateStr);
}

function getTodayStr() {
    const d = new Date();
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

function getMaxDateStr() {
    const d = new Date();
    d.setDate(d.getDate() + 30);
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${y}-${m}-${day}`;
}

function renderCalendar() {
    const grid = document.getElementById('calDaysGrid');
    const label = document.getElementById('calMonthYearLabel');
    if (!grid || !label) return;

    const year = calViewDate.getFullYear();
    const month = calViewDate.getMonth();
    const monthNames = ['January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December'];
    label.textContent = `${monthNames[month]} ${year}`;

    grid.innerHTML = '';

    const firstDayIndex = new Date(year, month, 1).getDay();
    const totalDays = new Date(year, month + 1, 0).getDate();
    const todayStr = getTodayStr();
    const maxStr = getMaxDateStr();

    for (let i = 0; i < firstDayIndex; i++) {
        const emptyCell = document.createElement('div');
        emptyCell.className = 'cal-day-cell empty';
        grid.appendChild(emptyCell);
    }

    for (let d = 1; d <= totalDays; d++) {
        const dayStr = `${year}-${String(month + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
        const cell = document.createElement('button');
        cell.type = 'button';
        cell.className = 'cal-day-cell';
        cell.textContent = d;
        cell.setAttribute('role', 'gridcell');
        cell.setAttribute('aria-label', `${monthNames[month]} ${d}, ${year}`);

        if (dayStr < todayStr || dayStr > maxStr) {
            cell.classList.add('disabled');
            cell.disabled = true;
        } else {
            if (dayStr === todayStr) {
                cell.classList.add('today');
            }
            if (dayStr === selectedDateStr) {
                cell.classList.add('selected');
            }
            cell.onclick = () => selectCalendarDate(dayStr);
        }
        grid.appendChild(cell);
    }

    const now = new Date();
    const isCurrentMonth = (year === now.getFullYear() && month === now.getMonth());
    const btnPrev = document.getElementById('btnCalPrev');
    if (btnPrev) btnPrev.disabled = isCurrentMonth;
}

function changeCalendarMonth(delta) {
    calViewDate.setMonth(calViewDate.getMonth() + delta);
    renderCalendar();
}

let slotRequestSeq = 0;
let slotAbortController = null;
let slotValidationPending = false;

function bookingDurationChanged() {
    fetchWorkersViaDSS();
    updateCostBreakdown();
    const worker = getSelectedWorker();
    if (worker && selectedDateStr) {
        fetchWorkerSlots(worker.id, selectedDateStr, window.BOOKING_CONFIG?.baseUrl || '');
    }
}

function selectCalendarDate(dateStr) {
    selectedDateStr = dateStr;
    renderCalendar();

    if (selectedSlotDatetime && !selectedSlotDatetime.startsWith(dateStr)) {
        clearSlotSelection();
    }

    const dateObj = new Date(dateStr + 'T00:00:00');
    const dateDisplay = dateObj.toLocaleDateString('en-US', {
        weekday: 'short', month: 'short', day: 'numeric', year: 'numeric'
    });
    const headerDate = document.getElementById('slotsHeaderDate');
    if (headerDate) headerDate.textContent = dateDisplay;

    const worker = getSelectedWorker();
    const baseUrl = window.BOOKING_CONFIG?.baseUrl || '';
    if (worker && worker.id) {
        fetchWorkerSlots(worker.id, dateStr, baseUrl);
    } else {
        const container = document.getElementById('slotsContainer');
        if (container) {
            container.innerHTML = '<div style="text-align:center;padding:1.5rem;color:var(--text-muted);font-size:0.85rem;">Please select a worker first to view slots.</div>';
        }
    }
}

function fetchWorkerSlots(workerId, dateStr, baseUrl) {
    const container = document.getElementById('slotsContainer');
    const countLabel = document.getElementById('slotsHeaderCount');
    if (!container) return;

    if (slotAbortController) {
        slotAbortController.abort();
    }
    slotAbortController = new AbortController();
    const currentSeq = ++slotRequestSeq;
    slotValidationPending = true;
    const requestedDuration = document.getElementById('estimatedDurationSelect')?.value || '2';

    const hour20 = window.BOOKING_CONFIG?.svgIcons?.hourglass20 || '';
    container.innerHTML = `
        <div style="text-align:center;padding:2rem 1rem;color:var(--text-muted);font-size:0.85rem;">
            ${hour20}<br>
            <span style="display:inline-block;margin-top:6px;">Checking worker availability...</span>
        </div>
    `;
    if (countLabel) countLabel.textContent = '';

    fetch(baseUrl + '/api/worker_slots.php?worker_id=' + workerId + '&date=' + dateStr + '&duration_hours=' + encodeURIComponent(requestedDuration) + '&category=' + encodeURIComponent(getSelectedService()?.id || ''), {
        signal: slotAbortController.signal
    })
        .then(res => res.json())
        .then(data => {
            if (currentSeq !== slotRequestSeq) return;
            const activeWorker = getSelectedWorker();
            if (!activeWorker || Number(activeWorker.id) !== Number(workerId) || selectedDateStr !== dateStr) {
                return;
            }
            if (data.success) {
                activeWorker.hourly_rate = data.hourly_rate;
                activeWorker.minimum_billable_hours = data.minimum_billable_hours;
                updateCostBreakdown();
            }

            if (!data.success) {
                clearSlotSelection();
                container.innerHTML = `
                    <div style="text-align:center;padding:1.5rem;color:#EF4444;font-size:0.85rem;">
                        ${data.error || 'Failed to load schedule.'}
                        <div style="margin-top:8px;">
                            <button type="button" class="btn btn-ghost btn-sm" onclick="fetchWorkerSlots(${workerId}, '${dateStr}', '${baseUrl}')">Retry</button>
                        </div>
                    </div>
                `;
                return;
            }

            if (countLabel) {
                countLabel.textContent = `${data.available_count} of ${data.total_slots} available`;
            }

            if (!data.is_online && !data.accepts_advance_booking) {
                clearSlotSelection();
                container.innerHTML = '<div style="text-align:center;padding:1.5rem;color:var(--text-muted);font-size:.85rem">This worker is offline and has disabled advance booking. Their profile remains visible, but requests cannot be submitted.</div>';
                return;
            }

            container.innerHTML = '';

            // Verify if selectedSlotDatetime is still available among returned slots
            const isSelectedStillAvailable = data.slots && data.slots.some(s => s.datetime === selectedSlotDatetime && s.available);
            if (selectedSlotDatetime && !isSelectedStillAvailable) {
                clearSlotSelection();
                bookingToast.warning('Schedule changed', 'Choose another appointment time that fits the selected duration.');
            }

            if (!data.slots || data.slots.length === 0 || data.available_count === 0) {
                clearSlotSelection();
                const cal22 = window.BOOKING_CONFIG?.svgIcons?.calendar22 || '';
                const reasonText = (data.slots && data.slots.find(slot => slot.reason)?.reason) || 'No time slots are available for this date. Choose another date.';
                container.innerHTML = `
                    <div style="text-align:center;padding:2rem 1rem;color:var(--text-muted);font-size:0.85rem;background:var(--bg-card);border:1px dashed var(--border);border-radius:var(--radius-sm);">
                        <div style="color:var(--color-warning);margin-bottom:6px;">${cal22}</div>
                        <strong>No Open Slots on this Date</strong>
                        <p style="margin:4px 0 0;font-size:0.78rem;line-height:1.4;">
                            ${escapeWorkerMapText(reasonText)}
                        </p>
                    </div>
                `;
                return;
            }

            const clock14 = window.BOOKING_CONFIG?.svgIcons?.clock14 || '';

            data.slots.forEach(slot => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'slot-btn';
                btn.setAttribute('role', 'radio');
                btn.setAttribute('aria-label', `${slot.label} ${slot.status}`);

                const isSelected = selectedSlotDatetime === slot.datetime;
                if (isSelected) btn.classList.add('active');

                let statusPillClass = 'slot-status-pill available';
                let statusPillText = 'Available';

                if (slot.status === 'booked') {
                    statusPillClass = 'slot-status-pill booked';
                    statusPillText = 'Booked';
                    btn.disabled = true;
                } else if (slot.status === 'past') {
                    statusPillClass = 'slot-status-pill past';
                    statusPillText = 'Past';
                    btn.disabled = true;
                } else if (slot.status === 'unavailable') {
                    statusPillClass = 'slot-status-pill past';
                    statusPillText = 'Unavailable';
                    btn.disabled = true;
                }

                btn.innerHTML = `
                    <span style="display:flex;align-items:center;gap:6px;">
                        ${clock14} ${slot.label}
                    </span>
                    <span class="${statusPillClass}">${statusPillText}</span>
                `;

                if (slot.available) {
                    btn.onclick = () => selectSlot(slot, btn);
                }

                container.appendChild(btn);
            });
        })
        .catch(err => {
            if (err.name === 'AbortError') return;
            if (currentSeq !== slotRequestSeq) return;
            clearSlotSelection();
            container.innerHTML = `
                <div style="text-align:center;padding:1.5rem;color:#EF4444;font-size:0.85rem;">
                    Error checking schedule. <button type="button" class="btn btn-ghost btn-sm" onclick="fetchWorkerSlots(${workerId}, '${dateStr}', '${baseUrl}')">Retry</button>
                </div>
            `;
        }).finally(() => { if (currentSeq === slotRequestSeq) slotValidationPending = false; });
}

function selectSlot(slot, btnEl) {
    selectedSlotDatetime = slot.datetime;
    const hidden = document.getElementById('inputScheduledAt');
    if (hidden) hidden.value = slot.datetime.replace(' ', 'T');

    document.querySelectorAll('.slot-btn').forEach(b => {
        b.classList.remove('active');
        b.setAttribute('aria-checked', 'false');
    });
    if (btnEl) {
        btnEl.classList.add('active');
        btnEl.setAttribute('aria-checked', 'true');
    }

    const sumBox = document.getElementById('selectedSlotSummary');
    const sumText = document.getElementById('selectedSlotSummaryText');
    if (sumBox && sumText) {
        const d = new Date(slot.datetime.replace(' ', 'T'));
        const formatted = d.toLocaleDateString('en-US', {
            weekday: 'short', month: 'short', day: 'numeric', year: 'numeric'
        }) + ' at ' + slot.label;
        sumText.textContent = formatted;
        sumBox.style.display = 'flex';
    }

    const alertBox = document.getElementById('step2ValidationAlert');
    if (alertBox) alertBox.style.display = 'none';

    updateLiveSummary();
}

// ── DSS Rank Breakdown Popovers ──────────────────────────────────
let lastDssTrigger = null;
window.closeAllRankPopovers = function(e, restoreFocus = false) {
    if (e) e.stopPropagation();
    document.querySelectorAll('.dss-rank-popover').forEach(p=>{p.hidden=true;p.style.display='none';});
    document.querySelectorAll('[data-dss-worker-id]').forEach(b=>b.setAttribute('aria-expanded','false'));
    if (restoreFocus && lastDssTrigger?.isConnected) lastDssTrigger.focus();
};
window.toggleRankPopover = function(e, id) {
    if (e) e.stopPropagation();
    const target=document.getElementById('dssPopover_'+Number(id));
    if(!target){bookingToast.info('Ranking details unavailable','Refresh the current search or choose a valid schedule to view this worker’s ranking.');return;}
    const wasOpen=!target.hidden;
    closeAllRankPopovers();
    if(wasOpen)return;
    lastDssTrigger=e?.currentTarget || document.querySelector('.dss-match-badge-btn[data-dss-worker-id="'+Number(id)+'"]');
    document.querySelectorAll('[data-dss-worker-id="'+Number(id)+'"]').forEach(b=>b.setAttribute('aria-expanded','true'));
    target.hidden=false;target.style.display='block';target.scrollIntoView({block:'nearest'});target.focus({preventScroll:true});
};
document.addEventListener('click', e=>{if(!e.target.closest('.dss-rank-popover'))closeAllRankPopovers();});
document.addEventListener('keydown', e=>{if(e.key==='Escape'&&document.querySelector('.dss-rank-popover:not([hidden])')){e.preventDefault();closeAllRankPopovers(e,true);}});

// ── Duplicate Submission & Repeated Click Defense ─────────────────
function initBookingFormSubmission() {
    const form = document.getElementById('bookingMainForm');
    const submitBtn = document.getElementById('btnConfirmBook');
    if (!form || !submitBtn) return;

    form.addEventListener('submit', function (e) {
        if (slotValidationPending) {
            e.preventDefault();
            bookingToast.warning('Checking schedule', 'Please wait for duration-aware availability to finish.');
            return false;
        }
        if (isSubmitting) {
            e.preventDefault();
            return false;
        }

        // Validate required fields before disabling
        const descInput = document.getElementById('inputJobDescription');
        const schedInput = document.getElementById('inputScheduledAt');
        const workerId = document.getElementById('postWorkerId')?.value;
        const catId = document.getElementById('inputCategory')?.value;

        if (!workerId || workerId === '0') {
            e.preventDefault();
            bookingToast.warning('Missing Worker', 'Please choose a skilled worker first.');
            if (typeof goToStep === 'function') goToStep(1);
            return false;
        }
        if (!catId) {
            e.preventDefault();
            bookingToast.warning('Missing Service', 'Please choose a service category.');
            if (typeof goToStep === 'function') goToStep(1);
            return false;
        }
        if (!schedInput || !schedInput.value) {
            e.preventDefault();
            bookingToast.warning('Missing Schedule', 'Please select an available appointment time slot.');
            return false;
        }
        if (!descInput || descInput.value.trim().length < 5) {
            e.preventDefault();
            bookingToast.warning('Job Description Required', 'Please provide at least 5 characters describing the job.');
            descInput?.focus();
            return false;
        }

        // Lock form and submit button
        isSubmitting = true;
        submitBtn.disabled = true;
        submitBtn.style.opacity = '0.7';
        submitBtn.style.cursor = 'not-allowed';
        const originalContent = submitBtn.innerHTML;
        submitBtn.innerHTML = `
            <svg class="spinner" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="animation:spin 1s linear infinite;display:inline-block;vertical-align:middle;margin-right:6px;">
                <circle cx="12" cy="12" r="10" stroke-opacity="0.25"></circle>
                <path d="M12 2a10 10 0 0 1 10 10" stroke-opacity="0.9"></path>
            </svg>
            Submitting Booking...
        `;

        // Safety timeout in case navigation is delayed or cancelled
        setTimeout(() => {
            if (isSubmitting) {
                isSubmitting = false;
                submitBtn.disabled = false;
                submitBtn.style.opacity = '1';
                submitBtn.style.cursor = 'pointer';
                submitBtn.innerHTML = originalContent;
            }
        }, 15000);
    });
}

// ── Page Initialization ──────────────────────────────────────────
function initBooking() {
    document.addEventListener('click', e => {
        const button = e.target.closest('.btn-worker-map-select');
        if (!button) return;
        const worker = workersData.find(w=>Number(w.id)===Number(button.dataset.workerId));
        if (worker) selectWorker(worker);
    });
    const cfg = window.BOOKING_CONFIG || {};
    if (cfg.preselectedWorker) {
        selectedWorker = cfg.preselectedWorker;
    }
    if (cfg.preselectedCategory) {
        selectedServiceId = Number(cfg.preselectedCategory);
        const catSelect = document.getElementById('filterCategory');
        if (catSelect) catSelect.value = selectedServiceId;
    }
    if (isWithinBacolodPolygon(Number(cfg.customerLat), Number(cfg.customerLng))) {
        customerLat = Number(cfg.customerLat); customerLng = Number(cfg.customerLng);
    }

    // Initialize Map
    initBookingMap();

    // Fetch workers via DSS immediately
    fetchWorkersViaDSS();

    // Initialize schedule hidden input and display
    updateScheduledAtHiddenInput();

    // Initialize Booking Form Submission Event
    initBookingFormSubmission();

    // Initialize Service Summary & Hint
    updateSelectedServiceSummary();

    // If preselected worker exists, init step 2
    if (selectedWorker) {
        updateStep2WorkerUI(selectedWorker);
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initBooking);
} else {
    initBooking();
}
