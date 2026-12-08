export function mount(main) {
const controller = new AbortController();
function toggleVerificationWorkspace(id) {
  var row = document.getElementById('workspace-row-' + id);
  var btn = document.getElementById('toggle-btn-' + id);
  if (!row || !btn) return;
  var isExpanded = btn.getAttribute('aria-expanded') === 'true';
  if (isExpanded) {
    row.style.display = 'none';
    btn.setAttribute('aria-expanded', 'false');
    btn.innerHTML = '<span class="toggle-icon" aria-hidden="true">▾</span> View application details';
    row.classList.remove('is-open');
  } else {
    row.style.display = '';
    btn.setAttribute('aria-expanded', 'true');
    btn.innerHTML = '<span class="toggle-icon" aria-hidden="true">▴</span> Close application details';
    row.classList.add('is-open');
    row.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'nearest' });
  }
}

function switchOcrTab(id, tabKind) {
  var workspace = document.getElementById('workspace-' + id);
  if (!workspace) return;
  var tabs = workspace.querySelectorAll('.identity-ocr-tab');
  var panels = workspace.querySelectorAll('.identity-ocr-panel');
  tabs.forEach(function(t) {
    var isMatch = t.id === 'tab-' + tabKind + '-' + id;
    t.classList.toggle('active', isMatch);
    t.setAttribute('aria-selected', isMatch ? 'true' : 'false');
  });
  panels.forEach(function(p) {
    var isMatch = p.id === 'panel-' + tabKind + '-' + id;
    p.style.display = isMatch ? 'block' : 'none';
  });
}

function fillReason(id, formKind, text) {
  var textarea = document.getElementById(formKind + '-notes-' + id);
  if (textarea) {
    textarea.value = text;
    textarea.focus();
  }
}

function toggleCertWorkspace(id) {
  var row = document.getElementById('cert-workspace-row-' + id);
  var btn = document.getElementById('toggle-cert-btn-' + id);
  if (!row || !btn) return;
  var isExpanded = btn.getAttribute('aria-expanded') === 'true';
  var isPending = btn.dataset.pending === '1';
  var closedText = isPending ? 'Review Credential' : 'View Details';
  if (isExpanded) {
    row.style.display = 'none';
    btn.setAttribute('aria-expanded', 'false');
    btn.innerHTML = '<span class="toggle-icon" aria-hidden="true">▾</span> ' + closedText;
    row.classList.remove('is-open');
  } else {
    row.style.display = '';
    btn.setAttribute('aria-expanded', 'true');
    btn.innerHTML = '<span class="toggle-icon" aria-hidden="true">▴</span> Close details';
    row.classList.add('is-open');
    row.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'nearest' });
  }
}

function fillCertReason(id, formKind, text) {
  var textarea = document.getElementById('cert-' + formKind + '-notes-' + id);
  if (textarea) {
    textarea.value = text;
    textarea.focus();
  }
}

// Accessible arrow key tab switching for OCR tabs
main.addEventListener('keydown', function(e) {
  if (e.target && e.target.classList.contains('identity-ocr-tab')) {
    var tab = e.target;
    var tablist = tab.closest('[role="tablist"]');
    if (!tablist) return;
    var tabs = Array.from(tablist.querySelectorAll('[role="tab"]'));
    var idx = tabs.indexOf(tab);
    if (idx === -1) return;
    var nextTab = null;
    if (e.key === 'ArrowRight' || e.key === 'ArrowDown') {
      nextTab = tabs[(idx + 1) % tabs.length];
    } else if (e.key === 'ArrowLeft' || e.key === 'ArrowUp') {
      nextTab = tabs[(idx - 1 + tabs.length) % tabs.length];
    }
    if (nextTab) {
      e.preventDefault();
      nextTab.focus();
      nextTab.click();
    }
  }
}, { signal: controller.signal });

const exposed = { toggleVerificationWorkspace, switchOcrTab, fillReason, toggleCertWorkspace, fillCertReason };
Object.assign(window, exposed);
return () => { controller.abort(); for (const [name, fn] of Object.entries(exposed)) if (window[name] === fn) delete window[name]; };
}
