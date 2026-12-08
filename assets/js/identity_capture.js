// FixItPro — Worker Government Identity Capture
// Camera images are securely reviewed by an administrator; the browser does not prove liveness.
let identityStream = null;
let identityActiveKind = null;
let identityCameraRequest = 0;
let identityOpener = null;
const identityVideo = document.getElementById('identityVideo');
const identityStatus = document.getElementById('identityCaptureStatus');
const identityType = document.getElementById('identity_type');
const identityCamera = document.getElementById('identityCamera');
const identityForm = document.getElementById('registerForm') || document.getElementById('identityResubmitForm');
const identityModes = document.querySelectorAll('input[name=capture_mode]');
const identityKinds = ['front', 'selfie'];
const previewUrls = {};

// Automated Pre-Check State
let precheckSeq = 0;
const precheckState = {
  front: {
    running: false,
    canSubmit: false,
    file: null,
    manualReview: false,
    mismatch: false
  }
};

function formatKind(kind) {
  switch (kind) {
    case 'front': return 'ID Front';
    case 'back': return 'ID Back';
    case 'selfie': return 'Selfie';
    default: return kind;
  }
}

function getCsrfToken() {
  const meta = document.querySelector('meta[name="csrf-token"]');
  if (meta && meta.content) return meta.content;
  const input = document.querySelector('input[name="csrf_token"]');
  return input ? input.value : '';
}

function setIdentityStatus(message, type = 'info') {
  if (!identityStatus) return;
  const textSpan = identityStatus.querySelector('.identity-status-text') || identityStatus;
  if (!message) {
    identityStatus.classList.remove('visible', 'status-info', 'status-warning', 'status-success');
    textSpan.textContent = '';
    return;
  }
  textSpan.textContent = message;
  identityStatus.className = `identity-status-banner visible status-${type}`;
}

function stopIdentityCamera() {
  identityCameraRequest++;
  if (identityStream) identityStream.getTracks().forEach(track => track.stop());
  identityStream = null;
  identityActiveKind = null;
  if (identityVideo) identityVideo.srcObject = null;
  if (identityCamera) identityCamera.hidden = true;
}

function updateSubmitButtonState() {
  const submitBtn = document.getElementById('submitIdentityBtn') || (identityForm ? identityForm.querySelector('button[type=submit]') : null);
  if (!submitBtn) return;

  const roleChoice = document.querySelector('input.role-choice:checked');
  if (roleChoice && roleChoice.value === 'customer') {
    submitBtn.disabled = false;
    return;
  }

  // If front image is present and precheck is currently running, disable submit
  if (precheckState.front.running) {
    submitBtn.disabled = true;
    return;
  }

  // If front file exists and precheck completed but cannot submit, disable submit
  if (precheckState.front.file && !precheckState.front.canSubmit) {
    submitBtn.disabled = true;
    return;
  }

  submitBtn.disabled = false;
}

function resetPrecheckUI(kind) {
  if (kind !== 'front') return;
  precheckSeq++;
  precheckState.front.running = false;
  precheckState.front.canSubmit = false;
  precheckState.front.file = null;
  precheckState.front.manualReview = false;
  precheckState.front.mismatch = false;

  const wrap = document.getElementById('identityPrecheckWrap_' + kind);
  if (wrap) wrap.hidden = true;

  const overall = document.getElementById('precheckOverall_' + kind);
  if (overall) {
    overall.textContent = 'Pending';
    overall.className = 'identity-precheck-overall';
  }

  ['quality', 'type', 'name'].forEach(item => {
    const el = document.getElementById(`precheckVal_${item}_${kind}`);
    if (el) {
      el.textContent = 'Pending';
      el.className = 'precheck-item-val';
      el.removeAttribute('title');
    }
  });

  const msg = document.getElementById('precheckMsg_' + kind);
  if (msg) {
    msg.textContent = '';
    msg.className = 'precheck-message';
  }

  const manualPrompt = document.getElementById('precheckManualReview_' + kind);
  if (manualPrompt) manualPrompt.hidden = true;

  const mismatchPrompt = document.getElementById('precheckNameMismatch_' + kind);
  if (mismatchPrompt) mismatchPrompt.hidden = true;

  updateSubmitButtonState();
}

async function runIdentityPrecheck(kind, file) {
  if (kind !== 'front' || !file) return;

  const wrap = document.getElementById('identityPrecheckWrap_' + kind);
  if (wrap) wrap.hidden = false;

  const selectedType = identityType ? identityType.value.trim() : '';
  if (!selectedType) {
    setIdentityStatus('Please select your Government ID Type first.', 'warning');
    const overall = document.getElementById('precheckOverall_' + kind);
    if (overall) {
      overall.textContent = 'Select ID Type';
      overall.className = 'identity-precheck-overall status-retake_required';
    }
    const msg = document.getElementById('precheckMsg_' + kind);
    if (msg) {
      msg.textContent = 'Please choose your ID type above so we can verify this photo.';
      msg.className = 'precheck-message status-retake_required';
    }
    precheckState.front.file = file;
    precheckState.front.canSubmit = false;
    updateSubmitButtonState();
    return;
  }

  const currentSeq = ++precheckSeq;
  precheckState.front.running = true;
  precheckState.front.canSubmit = false;
  precheckState.front.file = file;
  updateSubmitButtonState();

  // Set visual indicators to checking/analyzing
  const overall = document.getElementById('precheckOverall_' + kind);
  if (overall) {
    overall.textContent = 'Analyzing…';
    overall.className = 'identity-precheck-overall status-checking';
  }

  ['quality', 'type', 'name'].forEach(item => {
    const el = document.getElementById(`precheckVal_${item}_${kind}`);
    if (el) {
      el.textContent = 'Checking…';
      el.className = 'precheck-item-val status-checking';
      el.removeAttribute('title');
    }
  });

  const msg = document.getElementById('precheckMsg_' + kind);
  if (msg) {
    msg.textContent = 'Analyzing ID photo quality, document type, and registered name…';
    msg.className = 'precheck-message status-checking';
  }

  const manualPrompt = document.getElementById('precheckManualReview_' + kind);
  if (manualPrompt) manualPrompt.hidden = true;

  const mismatchPrompt = document.getElementById('precheckNameMismatch_' + kind);
  if (mismatchPrompt) mismatchPrompt.hidden = true;

  const formData = new FormData();
  formData.append('evidence_kind', kind);
  formData.append('document_type', selectedType);
  formData.append('photo', file);
  formData.append('client_seq', currentSeq);

  const csrf = getCsrfToken();
  if (csrf) formData.append('csrf_token', csrf);

  // If in registration form, send name fields
  const regFirst = document.getElementById('first_name')?.value;
  const regLast = document.getElementById('last_name')?.value;
  if (regFirst) formData.append('first_name', regFirst);
  if (regLast) formData.append('last_name', regLast);

  const metaBaseUrl = document.querySelector('meta[name="base-url"]')?.getAttribute('content');
  const baseUrl = (typeof window !== 'undefined' && typeof window.APP_BASE_URL === 'string')
    ? window.APP_BASE_URL
    : (typeof metaBaseUrl === 'string' ? metaBaseUrl : null);

  try {
    if (baseUrl === null) {
      throw new Error('Application base URL is not configured.');
    }
    const response = await fetch(baseUrl + '/api/validate_identity_precheck.php', {
      method: 'POST',
      body: formData,
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {})
      }
    });

    if (currentSeq !== precheckSeq) return;
    precheckState.front.running = false;

    if (!response.ok) {
      let errText = 'Automated pre-check could not be completed at this time.';
      try {
        const errJson = await response.json();
        if (errJson && errJson.error) errText = errJson.error;
      } catch (e) {}

      if (overall) {
        overall.textContent = 'Check Failed';
        overall.className = 'identity-precheck-overall status-retake_required';
      }
      if (msg) {
        msg.textContent = errText + ' Please retry the photo check.';
        msg.className = 'precheck-message status-retake_required';
      }
      ['quality', 'type', 'name'].forEach(item => {
        const el = document.getElementById(`precheckVal_${item}_${kind}`);
        if (el) {
          el.textContent = 'Inconclusive';
          el.className = 'precheck-item-val status-inconclusive';
        }
      });
      precheckState.front.canSubmit = false;
      updateSubmitButtonState();
      return;
    }

    const data = await response.json();
    if (currentSeq !== precheckSeq) return;

    if (!data.success) {
      if (overall) {
        overall.textContent = 'Check Failed';
        overall.className = 'identity-precheck-overall status-retake_required';
      }
      if (msg) {
        msg.textContent = data.error || 'Validation error.';
        msg.className = 'precheck-message status-retake_required';
      }
      precheckState.front.canSubmit = false;
      updateSubmitButtonState();
      return;
    }

    // Quality badge
    const valQuality = document.getElementById('precheckVal_quality_' + kind);
    if (valQuality && data.quality) {
      valQuality.textContent = data.quality.label || 'Inconclusive';
      valQuality.className = 'precheck-item-val status-' + (data.quality.status || 'inconclusive');
    }

    // Document Type badge
    const valType = document.getElementById('precheckVal_type_' + kind);
    if (valType && data.document_type) {
      valType.textContent = data.document_type.label || 'Inconclusive';
      valType.className = 'precheck-item-val status-' + (data.document_type.status || 'inconclusive');
      if (data.document_type.status === 'mismatch' && data.document_type.detected) {
        valType.title = 'Detected: ' + data.document_type.detected;
      }
    }

    // Name badge
    const valName = document.getElementById('precheckVal_name_' + kind);
    if (valName && data.name) {
      let nameText = data.name.label || 'Inconclusive';
      if (data.name.candidate) {
        nameText += ' (' + data.name.candidate + ')';
      }
      valName.textContent = nameText;
      valName.className = 'precheck-item-val status-' + (data.name.status || 'inconclusive');
    }

    // Overall Status and Guidance
    if (data.can_submit) {
      if (overall) {
        overall.textContent = data.manual_review_available ? 'Manual Review Eligible' : 'Passed';
        overall.className = 'identity-precheck-overall status-' + (data.manual_review_available ? 'inconclusive' : 'match');
      }
    } else {
      if (overall) {
        overall.textContent = 'Action Required';
        overall.className = 'identity-precheck-overall status-retake_required';
      }
    }

    if (msg) {
      msg.textContent = data.guidance || '';
      msg.className = 'precheck-message ' + (data.can_submit ? (data.manual_review_available ? 'status-inconclusive' : 'status-match') : 'status-retake_required');
    }

    if (manualPrompt) {
      manualPrompt.hidden = !data.manual_review_available;
    }

    if (mismatchPrompt) {
      mismatchPrompt.hidden = (data.name?.status !== 'mismatch');
    }

    precheckState.front.canSubmit = !!data.can_submit;
    precheckState.front.manualReview = !!data.manual_review_available;
    precheckState.front.mismatch = (data.document_type?.status === 'mismatch' || data.name?.status === 'mismatch');
    precheckState.front.checkedName = ((document.getElementById('first_name')?.value || '') + ' ' + (document.getElementById('last_name')?.value || '')).trim().toLowerCase();

    updateSubmitButtonState();
  } catch (err) {
    if (currentSeq !== precheckSeq) return;
    precheckState.front.running = false;
    console.warn('Identity precheck request failed:', err);
    if (overall) {
      overall.textContent = 'Check Failed';
      overall.className = 'identity-precheck-overall status-retake_required';
    }
    if (msg) {
      msg.textContent = 'Could not reach pre-check service. Please retry the photo check.';
      msg.className = 'precheck-message status-retake_required';
    }
    precheckState.front.canSubmit = false;
    updateSubmitButtonState();
  }
}

function updateIdentityPreview(kind) {
  const input = document.getElementById('identity_' + kind);
  const preview = document.getElementById('identityPreview_' + kind);
  const previewWrap = document.getElementById('identityPreviewWrap_' + kind);
  const slot = document.getElementById('identitySlot_' + kind);
  const badge = document.getElementById('identityBadge_' + kind);
  const retakeBtn = document.querySelector(`#identitySlot_${kind} .identity-retake`);

  if (previewUrls[kind]) URL.revokeObjectURL(previewUrls[kind]);
  const file = (input && input.value && input.files && input.files.length) ? input.files[0] : null;

  if (file && file.type.startsWith('image/')) {
    previewUrls[kind] = URL.createObjectURL(file);
    if (preview) {
      preview.src = previewUrls[kind];
      preview.hidden = false;
    }
    if (previewWrap) previewWrap.hidden = false;
    if (slot) slot.classList.add('slot-complete');
    if (badge) {
      badge.classList.add('badge-ready');
      badge.textContent = 'Ready';
    }
    if (retakeBtn) retakeBtn.hidden = false;
  } else {
    if (preview) {
      preview.removeAttribute('src');
      preview.hidden = true;
    }
    if (previewWrap) previewWrap.hidden = true;
    if (slot) slot.classList.remove('slot-complete');
    if (badge) {
      badge.classList.remove('badge-ready');
      badge.textContent = 'Required';
    }
    if (retakeBtn) retakeBtn.hidden = true;
    if (kind === 'front') resetPrecheckUI('front');
  }
}

function updateIdentityControls(resetFiles = false) {
  const selectedRole = document.querySelector('input.role-choice:checked');
  const worker = !selectedRole || selectedRole.value === 'worker';
  const manual = document.querySelector('input[name=capture_mode]:checked')?.value === 'manual';

  // Update dynamic step numbers
  const stepFront = document.getElementById('identityStep_front');
  const stepSelfie = document.getElementById('identityStep_selfie');
  if (stepFront) stepFront.textContent = '1';
  if (stepSelfie) stepSelfie.textContent = '2';

  // Update mode toggle pills active state
  document.querySelectorAll('.identity-mode-pill').forEach(pill => {
    const radio = pill.querySelector('input[type=radio]');
    pill.classList.toggle('active', !!(radio && radio.checked));
  });

  if (!worker || manual) stopIdentityCamera();

  identityKinds.forEach(kind => {
    const slot = document.getElementById('identitySlot_' + kind);
    const input = document.getElementById('identity_' + kind);
    if (!slot || !input) return;

    if (resetFiles) {
      input.value = '';
      updateIdentityPreview(kind);
      if (kind === 'front') resetPrecheckUI('front');
    }
    const manualWrap = slot.querySelector('.identity-manual');
    const cameraBtn = slot.querySelector('.identity-camera-button');
    if (manualWrap) manualWrap.hidden = !manual;
    if (cameraBtn) cameraBtn.hidden = !!manual;

    input.disabled = !worker;
    input.required = worker && !!manual;
  });

  if (resetFiles) {
    setIdentityStatus('Capture method changed. Please provide each required photo again.', 'info');
  }
}

async function openIdentityCamera(kind) {
  stopIdentityCamera();
  const request = identityCameraRequest;
  setIdentityStatus(`Opening camera for ${formatKind(kind)}…`, 'info');
  try {
    if (!navigator.mediaDevices?.getUserMedia) throw new Error('Camera unavailable');
    const stream = await navigator.mediaDevices.getUserMedia({
      video: kind === 'selfie'
        ? { facingMode: 'user' }
        : { facingMode: 'environment', width: { ideal: 1600 }, height: { ideal: 1200 } },
      audio: false
    });
    if (request !== identityCameraRequest || document.hidden) {
      stream.getTracks().forEach(track => track.stop());
      return;
    }
    identityStream = stream;
    identityActiveKind = kind;
    if (identityVideo) {
      identityVideo.srcObject = identityStream;
      await identityVideo.play();
    }
    if (identityCamera) identityCamera.hidden = false;
    setIdentityStatus(`Camera ready for ${formatKind(kind)}. Hold steady and capture.`, 'info');
    const captureBtn = document.getElementById('capturePhoto');
    if (captureBtn) captureBtn.focus();
  } catch (error) {
    stopIdentityCamera();
    setIdentityStatus('Camera unavailable. Switch to "Upload Files" to choose your photos.', 'warning');
  }
}

document.querySelectorAll('.identity-camera-button').forEach(button => {
  button.addEventListener('click', () => {
    identityOpener = button;
    openIdentityCamera(button.dataset.kind);
  });
});

const stopCameraBtn = document.getElementById('stopCamera');
if (stopCameraBtn) {
  stopCameraBtn.addEventListener('click', () => {
    stopIdentityCamera();
    setIdentityStatus('');
    identityOpener?.focus();
  });
}

const capturePhotoBtn = document.getElementById('capturePhoto');
if (capturePhotoBtn) {
  capturePhotoBtn.addEventListener('click', () => {
    if (!identityStream || !identityActiveKind || !identityVideo || !identityVideo.videoWidth) return;
    const kind = identityActiveKind;
    const canvas = document.createElement('canvas');
    canvas.width = identityVideo.videoWidth;
    canvas.height = identityVideo.videoHeight;
    canvas.getContext('2d').drawImage(identityVideo, 0, 0);
    canvas.toBlob(blob => {
      if (!blob) {
        setIdentityStatus('Could not capture the image. Please try again.', 'warning');
        return;
      }
      const file = new File([blob], `identity-${kind}.jpg`, { type: 'image/jpeg' });
      const files = new DataTransfer();
      files.items.add(file);
      const input = document.getElementById('identity_' + kind);
      if (input) {
        input.files = files.files;
        updateIdentityPreview(kind);
      }
      stopIdentityCamera();
      const dimensions = `${canvas.width}×${canvas.height}`;
      setIdentityStatus(`${formatKind(kind)} captured at ${dimensions}. Review your photo or retake if needed.`, 'success');
      const retakeBtn = document.querySelector(`#identitySlot_${kind} .identity-retake`);
      if (retakeBtn) retakeBtn.focus();

      if (kind === 'front') {
        runIdentityPrecheck('front', file);
      }
    }, 'image/jpeg', 0.85);
  });
}

identityKinds.forEach(kind => {
  const input = document.getElementById('identity_' + kind);
  if (input) {
    input.addEventListener('change', () => {
      updateIdentityPreview(kind);
      if (input.files && input.files.length) {
        setIdentityStatus(`${formatKind(kind)} file selected.`, 'success');
        if (kind === 'front') {
          runIdentityPrecheck('front', input.files[0]);
        }
      } else {
        if (kind === 'front') resetPrecheckUI('front');
      }
    });
  }
});

document.addEventListener('click', event => {
  const retakeBtn = event.target.closest('.identity-retake');
  if (!retakeBtn) return;
  const kind = retakeBtn.dataset.kind || (retakeBtn.closest('.identity-slot')?.id?.replace('identitySlot_', ''));
  if (!kind) return;
  const input = document.getElementById('identity_' + kind);
  if (input) {
    input.value = '';
    try {
      const dt = new DataTransfer();
      input.files = dt.files;
    } catch(e) {}
  }
  updateIdentityPreview(kind);
  if (kind === 'front') resetPrecheckUI('front');
  setIdentityStatus('');
  const isManual = document.querySelector('input[name=capture_mode]:checked')?.value === 'manual';
  if (isManual && input) {
    input.focus();
  } else {
    openIdentityCamera(kind);
  }
});

if (identityType) {
  identityType.addEventListener('change', () => {
    stopIdentityCamera();
    updateIdentityControls();
    const frontInput = document.getElementById('identity_front');
    const frontFile = (frontInput && frontInput.files && frontInput.files[0]) ? frontInput.files[0] : precheckState.front.file;
    if (frontFile && identityType.value) {
      runIdentityPrecheck('front', frontFile);
    } else {
      resetPrecheckUI('front');
    }
  });
}

identityModes.forEach(mode => {
  mode.addEventListener('change', () => {
    updateIdentityControls(true);
  });
});

document.addEventListener('visibilitychange', () => {
  if (document.hidden) stopIdentityCamera();
});

window.addEventListener('pagehide', () => {
  stopIdentityCamera();
  Object.values(previewUrls).forEach(url => URL.revokeObjectURL(url));
});

if (identityForm) {
  identityForm.addEventListener('submit', event => {
    const roleChoice = document.querySelector('input.role-choice:checked');
    if (roleChoice && roleChoice.value === 'customer') return;

    const currentRegName = ((document.getElementById('first_name')?.value || '') + ' ' + (document.getElementById('last_name')?.value || '')).trim().toLowerCase();
    if (precheckState.front.checkedName && currentRegName !== precheckState.front.checkedName) {
      event.preventDefault();
      precheckState.front.canSubmit = false;
      updateSubmitButtonState();
      setIdentityStatus('Your registered name was modified after ID verification. Please re-verify your ID photo.', 'warning');
      const frontInput = document.getElementById('identity_front');
      const frontFile = (frontInput && frontInput.files && frontInput.files[0]) ? frontInput.files[0] : precheckState.front.file;
      if (frontFile) runIdentityPrecheck('front', frontFile);
      return;
    }

    if (precheckState.front.running) {
      event.preventDefault();
      setIdentityStatus('Please wait for the automated ID check to finish before submitting.', 'warning');
      return;
    }

    if (precheckState.front.file && !precheckState.front.canSubmit) {
      event.preventDefault();
      setIdentityStatus('Please address the ID pre-check issues before submitting.', 'warning');
      const wrap = document.getElementById('identityPrecheckWrap_front');
      if (wrap) wrap.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      return;
    }

    const kinds = ['front', 'selfie'];

    for (const kind of kinds) {
      const input = document.getElementById('identity_' + kind);
      if (input && input.files && input.files.length) continue;

      event.preventDefault();
      setIdentityStatus(`Please provide your ${formatKind(kind)} photo before submitting.`, 'warning');
      const isManual = document.querySelector('input[name=capture_mode]:checked')?.value === 'manual';
      const targetFocus = document.querySelector(`#identitySlot_${kind} ${isManual ? 'input[type=file]' : '.identity-camera-button'}`);
      if (targetFocus) targetFocus.focus();
      break;
    }
  });
}

const fNameInput = document.getElementById('first_name');
const lNameInput = document.getElementById('last_name');

function getCurrentRegName() {
  return ((fNameInput?.value || '') + ' ' + (lNameInput?.value || '')).trim().toLowerCase();
}

function onRegistrationNameInput() {
  const currentName = getCurrentRegName();
  if (precheckState.front.checkedName && currentName !== precheckState.front.checkedName) {
    if (precheckState.front.canSubmit) {
      precheckState.front.canSubmit = false;
      updateSubmitButtonState();
      const valName = document.getElementById('precheckVal_name_front');
      if (valName && precheckState.front.file) {
        valName.textContent = 'Name edited (re-check required)';
        valName.className = 'identity-precheck-badge badge-warning';
      }
      const overall = document.getElementById('precheckOverall_front');
      if (overall && precheckState.front.file) {
        overall.textContent = 'Action Required';
        overall.className = 'identity-precheck-overall status-action';
      }
    }
  }
}

function onRegistrationNameChange() {
  const frontInput = document.getElementById('identity_front');
  const frontFile = (frontInput && frontInput.files && frontInput.files[0]) ? frontInput.files[0] : precheckState.front.file;
  if (frontFile && identityType && identityType.value) {
    runIdentityPrecheck('front', frontFile);
  }
}

if (fNameInput) {
  fNameInput.addEventListener('input', onRegistrationNameInput);
  fNameInput.addEventListener('change', onRegistrationNameChange);
}
if (lNameInput) {
  lNameInput.addEventListener('input', onRegistrationNameInput);
  lNameInput.addEventListener('change', onRegistrationNameChange);
}

window.addEventListener('DOMContentLoaded', () => updateIdentityControls());
