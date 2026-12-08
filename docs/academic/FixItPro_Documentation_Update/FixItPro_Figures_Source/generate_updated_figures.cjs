/**
 * FixItPro — Publication-Grade Architecture, Use Case & DFD Generator (Figures 02–10)
 * Generates crisp vector .svg and 300 DPI .png files via Node.js + headless Chrome.
 * Reflects live production schema: 47 base tables + 1 SQL view (48 objects), 89 FK constraints.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const ROOT = __dirname;
const CHROME_PATH = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';

function esc(s) {
  return String(s)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function wrapText(text, maxChars) {
  const out = [];
  for (const rawLine of String(text).split('\n')) {
    const words = rawLine.split(' ');
    let cur = '';
    for (const w of words) {
      const nxt = cur ? cur + ' ' + w : w;
      if (nxt.length > maxChars && cur) {
        out.push(cur);
        cur = w;
      } else {
        cur = nxt;
      }
    }
    if (cur) out.push(cur);
  }
  return out;
}

function textLinesSvg(x, y, lines, { size = 14, lineH = 19, color = '#1E293B', weight = 500, anchor = 'start', mono = false } = {}) {
  const fam = mono ? 'Consolas, Courier New, monospace' : 'Segoe UI, Arial, sans-serif';
  return lines.map((ln, i) =>
    `<text x="${x}" y="${y + i * lineH}" text-anchor="${anchor}" font-family="${fam}" font-size="${size}" font-weight="${weight}" fill="${color}">${esc(ln)}</text>`
  ).join('\n');
}

function setPngDpi(pngBuffer, dpi = 300) {
  const ppm = Math.round(dpi / 0.0254);
  const chunkData = Buffer.alloc(13);
  chunkData.write('pHYs', 0, 4, 'ascii');
  chunkData.writeUInt32BE(ppm, 4);
  chunkData.writeUInt32BE(ppm, 8);
  chunkData.writeUInt8(1, 12);

  const crcTable = new Uint32Array(256);
  for (let n = 0; n < 256; n++) {
    let c = n;
    for (let k = 0; k < 8; k++) c = (c & 1) ? (0xedb88320 ^ (c >>> 1)) : (c >>> 1);
    crcTable[n] = c >>> 0;
  }
  let crc = 0xffffffff;
  for (let i = 0; i < chunkData.length; i++) crc = crcTable[(crc ^ chunkData[i]) & 0xff] ^ (crc >>> 8);
  crc = (crc ^ 0xffffffff) >>> 0;

  const physChunk = Buffer.alloc(21);
  physChunk.writeUInt32BE(9, 0);
  chunkData.copy(physChunk, 4);
  physChunk.writeUInt32BE(crc, 17);

  return Buffer.concat([pngBuffer.subarray(0, 33), physChunk, pngBuffer.subarray(33)]);
}

function saveFigure(name, w, h, bodySvg, scale = 2) {
  const svgStr = [
    `<svg xmlns="http://www.w3.org/2000/svg" width="${w}" height="${h}" viewBox="0 0 ${w} ${h}">`,
    `<defs>
      <marker id="arr-blue" viewBox="0 0 10 10" refX="8.5" refY="5" markerWidth="8" markerHeight="8" orient="auto-start-reverse">
        <path d="M 0 1.2 L 9 5 L 0 8.8 z" fill="#1D4ED8"/>
      </marker>
      <marker id="arr-orange" viewBox="0 0 10 10" refX="8.5" refY="5" markerWidth="8" markerHeight="8" orient="auto-start-reverse">
        <path d="M 0 1.2 L 9 5 L 0 8.8 z" fill="#C2410C"/>
      </marker>
      <marker id="arr-slate" viewBox="0 0 10 10" refX="8.5" refY="5" markerWidth="8" markerHeight="8" orient="auto-start-reverse">
        <path d="M 0 1.2 L 9 5 L 0 8.8 z" fill="#334155"/>
      </marker>
      <marker id="arr-teal" viewBox="0 0 10 10" refX="8.5" refY="5" markerWidth="8" markerHeight="8" orient="auto-start-reverse">
        <path d="M 0 1.2 L 9 5 L 0 8.8 z" fill="#0F766E"/>
      </marker>
      <marker id="arr-purple" viewBox="0 0 10 10" refX="8.5" refY="5" markerWidth="8" markerHeight="8" orient="auto-start-reverse">
        <path d="M 0 1.2 L 9 5 L 0 8.8 z" fill="#6D28D9"/>
      </marker>
      <marker id="arr-open" viewBox="0 0 10 10" refX="8.5" refY="5" markerWidth="8" markerHeight="8" orient="auto">
        <path d="M 1 1.5 L 8.5 5 L 1 8.5" fill="none" stroke="#475569" stroke-width="1.6"/>
      </marker>
    </defs>`,
    `<rect width="${w}" height="${h}" fill="#FFFFFF"/>`,
    bodySvg,
    `</svg>`,
  ].join('\n');

  const svgPath = path.join(ROOT, `${name}.svg`);
  const pngPath = path.join(ROOT, `${name}.png`);
  fs.writeFileSync(svgPath, svgStr, 'utf8');

  const htmlPath = svgPath.replace(/\.svg$/i, '.render.tmp.html');
  const htmlDoc = `<!DOCTYPE html><html><head><meta charset="utf-8"><style>*{margin:0;padding:0;box-sizing:border-box}html,body{width:${w}px;height:${h}px;overflow:hidden;background:#fff}svg{display:block;width:${w}px;height:${h}px}</style></head><body>${svgStr}</body></html>`;
  fs.writeFileSync(htmlPath, htmlDoc, 'utf8');
  const fileUrl = 'file:///' + htmlPath.replace(/\\/g, '/');
  try {
    execFileSync(CHROME_PATH, [
      '--headless=new', '--disable-gpu', '--no-sandbox', '--hide-scrollbars',
      `--window-size=${w},${h}`, `--force-device-scale-factor=${scale}`,
      '--default-background-color=ffffffff', `--screenshot=${pngPath}`, fileUrl,
    ], { stdio: 'pipe', timeout: 60000 });
  } finally {
    if (fs.existsSync(htmlPath)) fs.unlinkSync(htmlPath);
  }
  const raw = fs.readFileSync(pngPath);
  fs.writeFileSync(pngPath, setPngDpi(raw, 300));
  console.log(`Generated ${name}: SVG ${(fs.statSync(svgPath).size / 1024).toFixed(1)} KB | PNG ${(fs.statSync(pngPath).size / 1024).toFixed(1)} KB (${w * scale}x${h * scale}px @ 300 DPI)`);
}

function headerBanner(w, title, subtitle) {
  return [
    `<rect x="50" y="26" width="${w - 100}" height="100" rx="14" fill="#F8FAFC" stroke="#CBD5E1" stroke-width="1.5"/>`,
    `<rect x="50" y="26" width="10" height="100" rx="4" fill="#EA580C"/>`,
    `<text x="80" y="66" font-family='"Segoe UI", Arial, sans-serif' font-size="27" font-weight="800" fill="#0F172A">${esc(title)}</text>`,
    `<text x="80" y="98" font-family='"Segoe UI", Arial, sans-serif' font-size="15.5" font-weight="500" fill="#475569">${esc(subtitle)}</text>`,
  ].join('\n');
}

function cardBox(x, y, w, h, title, items, { accent = '#1D4ED8', bg = '#FFFFFF', hdrBg = '#EFF6FF', border = '#93C5FD', tag = '', mono = false, itemSize = 14.5 } = {}) {
  const out = [];
  out.push(`<rect x="${x}" y="${y}" width="${w}" height="${h}" rx="12" fill="${bg}" stroke="${border}" stroke-width="1.6"/>`);
  out.push(`<path d="M ${x + 1} ${y + 12} Q ${x + 1} ${y + 1} ${x + 12} ${y + 1} L ${x + w - 12} ${y + 1} Q ${x + w - 1} ${y + 1} ${x + w - 1} ${y + 12} L ${x + w - 1} ${y + 42} L ${x + 1} ${y + 42} Z" fill="${hdrBg}"/>`);
  out.push(`<line x1="${x}" y1="${y + 42}" x2="${x + w}" y2="${y + 42}" stroke="${border}" stroke-width="1"/>`);
  out.push(`<text x="${x + 16}" y="${y + 27}" font-family='"Segoe UI", Arial, sans-serif' font-size="17" font-weight="700" fill="${accent}">${esc(title)}</text>`);
  if (tag) {
    const tw = Math.max(76, tag.length * 7.8 + 20);
    out.push(`<rect x="${x + w - tw - 12}" y="${y + 11}" width="${tw}" height="21" rx="10.5" fill="#FFFFFF" stroke="${accent}" stroke-width="1"/>`);
    out.push(`<text x="${x + w - tw / 2 - 12}" y="${y + 25}" text-anchor="middle" font-family='"Segoe UI", Arial, sans-serif' font-size="11" font-weight="700" fill="${accent}">${esc(tag)}</text>`);
  }
  let cy = y + 66;
  const maxChars = Math.floor((w - 44) / (itemSize * 0.56));
  for (const item of items) {
    const wrapped = wrapText(item, maxChars);
    out.push(`<circle cx="${x + 20}" cy="${cy - 4}" r="3" fill="${accent}"/>`);
    out.push(textLinesSvg(x + 32, cy, wrapped, { size: itemSize, lineH: itemSize + 6, color: '#1E293B', weight: 500, mono }));
    cy += wrapped.length * (itemSize + 6) + 7;
  }
  return out.join('\n');
}

function pillLabel(cx, cy, lines, { bg = '#FFFFFF', border = '#CBD5E1', color = '#1E293B', size = 12.5, lineH = 16.5, maxW = 360 } = {}) {
  const longest = Math.max(...lines.map((l) => l.length));
  const bw = Math.min(maxW, Math.max(120, longest * (size * 0.56) + 24));
  const bh = lines.length * lineH + 14;
  const x = cx - bw / 2;
  const y = cy - bh / 2;
  return [
    `<rect x="${x.toFixed(1)}" y="${y.toFixed(1)}" width="${bw.toFixed(1)}" height="${bh.toFixed(1)}" rx="8" fill="${bg}" stroke="${border}" stroke-width="1.3"/>`,
    textLinesSvg(cx, y + 17, lines, { size, lineH, color, weight: 600, anchor: 'middle' }),
  ].join('\n');
}

// ============================================================================
// FIGURE 02: NETWORK ARCHITECTURE
// ============================================================================
function genFigure02Network() {
  const W = 2000, H = 1220;
  const p = [headerBanner(W, 'Figure 2. FixItPro Network Architecture', 'Four-portal browser clients communicating over HTTP/HTTPS with XAMPP Apache/PHP, MariaDB (port 3307), and verified external services')];

  // Zone backgrounds
  p.push(`<rect x="50" y="155" width="470" height="960" rx="14" fill="#EFF6FF" stroke="#93C5FD" stroke-width="1.5"/>`);
  p.push(`<text x="72" y="190" font-family='"Segoe UI", Arial' font-size="16" font-weight="800" fill="#1E40AF">CLIENT TIER (BROWSERS)</text>`);

  p.push(`<rect x="615" y="155" width="620" height="960" rx="14" fill="#FFF7ED" stroke="#FDBA74" stroke-width="1.5"/>`);
  p.push(`<text x="637" y="190" font-family='"Segoe UI", Arial' font-size="16" font-weight="800" fill="#C2410C">APPLICATION SERVER TIER (LOCAL XAMPP HOST)</text>`);

  p.push(`<rect x="1330" y="155" width="620" height="960" rx="14" fill="#F0FDFA" stroke="#5EEAD4" stroke-width="1.5"/>`);
  p.push(`<text x="1352" y="190" font-family='"Segoe UI", Arial' font-size="16" font-weight="800" fill="#115E59">DATA &amp; EXTERNAL SERVICE TIER</text>`);

  // Clients
  p.push(cardBox(74, 220, 422, 235, 'Customer Browser', [
    'Desktop (1280px+) & Mobile (375px+)',
    'Discovery map, DSS ranking & quote review',
    'Live GPS tracking (map_controller.js)',
    'Chat, arrival/settlement & reviews',
  ], { accent: '#1D4ED8', hdrBg: '#DBEAFE', border: '#93C5FD', tag: 'HTTP (Local) / HTTPS (Prod)' }));

  p.push(cardBox(74, 495, 422, 235, 'Skilled Worker Browser', [
    'Desktop & Mobile field interface',
    'Profile, TESDA/PRC uploads & ID OCR',
    'Specific-service quotes & schedule',
    'Live GPS broadcast, arrival & cash ack',
  ], { accent: '#1D4ED8', hdrBg: '#DBEAFE', border: '#93C5FD', tag: 'HTTP (Local) / HTTPS (Prod)' }));

  p.push(cardBox(74, 770, 422, 235, 'Administrator Browser', [
    'Email OTP authenticated admin console',
    'OCR precheck & credential queues',
    'Specific-service authorization control',
    'Disputes, accountability & audit logs',
  ], { accent: '#1D4ED8', hdrBg: '#DBEAFE', border: '#93C5FD', tag: 'OTP · HTTP/HTTPS' }));

  // App Server
  p.push(cardBox(645, 220, 560, 320, 'Apache 2.4 + PHP 8.x Web Server', [
    '4 Role Portals: Public/Auth, Customer, Worker, Admin',
    'REST-style JSON polling endpoints (api/*.php)',
    'Session RBAC, CSRF tokens & login rate-limiting',
    'Phase 6 solid-surface responsive UI & Leaflet maps',
    'Private document access proxy (ID & license files)',
  ], { accent: '#C2410C', hdrBg: '#FFEDD5', border: '#FDBA74', tag: 'Port 80 (Local) / 443 (Prod)' }));

  p.push(cardBox(645, 580, 560, 235, 'Domain Services & Background Workers', [
    'WorkerRecommendationRanker & SpecificServiceDiscovery',
    'SpecificQuoteReviewService & AppointmentValidator',
    'AdminEnforcement (explicit-only account rulings)',
    'Outbox dispatcher (booking_notification_outbox)',
  ], { accent: '#C2410C', hdrBg: '#FFEDD5', border: '#FDBA74', tag: 'PHP Runtime' }));

  p.push(cardBox(645, 855, 560, 220, 'Local OCR & File Storage', [
    'Local Tesseract OCR CLI (government-ID text extraction)',
    'Protected uploads directory (IDs, TESDA/PRC, portfolios)',
    'Zero external cloud dependency for ID precheck',
  ], { accent: '#B45309', hdrBg: '#FEF3C7', border: '#FCD34D', tag: 'Local Binary' }));

  // Data & External
  p.push(cardBox(1360, 220, 560, 320, 'MariaDB / MySQL Server (127.0.0.1:3307)', [
    'Active production DB: skilledworker_backupdb',
    'Isolated test DB: skilledworker_backupdb_test',
    '47 base tables + 1 SQL view (48 objects), 89 FKs',
    'PDO prepared statements & InnoDB ACID transactions',
    'Versioned schema tracking via schema_migrations',
  ], { accent: '#0F766E', hdrBg: '#CCFBF1', border: '#5EEAD4', tag: 'TCP 3307' }));

  p.push(cardBox(1360, 580, 560, 225, 'Mapping & Geolocation Services', [
    'OpenStreetMap (OSM) tile server via Leaflet.js',
    'Nominatim geocoding & Bacolod boundary polygon',
    'Browser Geolocation API (worker GPS telemetry)',
  ], { accent: '#0369A1', hdrBg: '#E0F2FE', border: '#7DD3FC', tag: 'HTTPS API' }));

  p.push(cardBox(1360, 845, 560, 230, 'Outbound Email Transport (SMTP)', [
    'PHPMailer via configured Google SMTP / TLS relay',
    'Email verification, password resets & admin OTP',
    'Async booking & settlement alerts via outbox queue',
  ], { accent: '#6D28D9', hdrBg: '#EDE9FE', border: '#C4B5FD', tag: 'SMTP/TLS' }));

  // Arrows Client -> App
  for (const cy of [337, 612, 887]) {
    p.push(`<path d="M 496 ${cy} C 555 ${cy}, 575 380, 645 380" fill="none" stroke="#1D4ED8" stroke-width="2.2" marker-start="url(#arr-blue)" marker-end="url(#arr-blue)"/>`);
  }
  p.push(pillLabel(568, 295, ['HTTP (Local)', 'HTTPS (Prod)'], { border: '#93C5FD', color: '#1E40AF', size: 11.5 }));

  // Internal App arrows
  p.push(`<line x1="925" y1="540" x2="925" y2="580" stroke="#C2410C" stroke-width="2.2" marker-end="url(#arr-orange)"/>`);
  p.push(`<line x1="925" y1="815" x2="925" y2="855" stroke="#B45309" stroke-width="2.2" marker-end="url(#arr-orange)"/>`);

  // App -> Data / External
  p.push(`<line x1="1205" y1="380" x2="1360" y2="380" stroke="#0F766E" stroke-width="2.4" marker-start="url(#arr-teal)" marker-end="url(#arr-teal)"/>`);
  p.push(pillLabel(1282, 348, ['PDO / SQL', 'Port 3307'], { border: '#5EEAD4', color: '#115E59', size: 12 }));

  p.push(`<line x1="1205" y1="692" x2="1360" y2="692" stroke="#0369A1" stroke-width="2.2" marker-start="url(#arr-blue)" marker-end="url(#arr-blue)"/>`);
  p.push(pillLabel(1282, 660, ['OSM / Geo'], { border: '#7DD3FC', color: '#0369A1', size: 12 }));

  p.push(`<path d="M 1205 745 C 1275 745, 1285 955, 1360 955" fill="none" stroke="#6D28D9" stroke-width="2.2" marker-end="url(#arr-purple)"/>`);
  p.push(pillLabel(1282, 922, ['SMTP/TLS'], { border: '#C4B5FD', color: '#6D28D9', size: 12 }));

  // Footer
  p.push(`<text x="50" y="1170" font-family='"Segoe UI", Arial' font-size="14" fill="#475569">Verified local XAMPP production-mirror topology. Public internet hosting and TLS certificate termination apply upon production server deployment.</text>`);

  saveFigure('Figure_02_Network', W, H, p.join('\n'));
}

// ============================================================================
// FIGURE 03: DATABASE ARCHITECTURE (47 BASE TABLES + 1 VIEW, 89 FKs)
// ============================================================================
function genFigure03Database() {
  const W = 2100, H = 1340;
  const p = [headerBanner(W, 'Figure 3. FixItPro Database Architecture (47 Base Tables + 1 SQL View)', 'InnoDB relational schema on MariaDB/MySQL port 3307 (skilledworker_backupdb & isolated _test) · 89 FK constraints (79 single + 10 composite) · 101 FK column rows')];

  const domains = [
    {
      title: '1. Identity, Accounts & Verification', tag: '10 tables', accent: '#1D4ED8', hdrBg: '#DBEAFE', border: '#93C5FD',
      items: ['users, worker_profiles, customer_declarations', 'email_verifications, password_resets, login_attempts', 'account_deletion_requests, worker_verifications', 'worker_identity_prechecks, worker_identity_precheck_events', 'Note: legacy trusted_devices retired & removed'],
    },
    {
      title: '2. Service Catalog & Eligibility', tag: '10 tables + 1 VIEW', accent: '#0F766E', hdrBg: '#CCFBF1', border: '#5EEAD4',
      items: ['categories, service_catalog (+regulatory class)', 'worker_services, worker_specific_services', 'worker_certifications, worker_specific_service_credentials', 'portfolio_images, worker_schedule, worker_schedule_exceptions', 'worker_unavailable_dates + SQL VIEW: worker_specific_service_eligibility'],
    },
    {
      title: '3. Core Bookings & Quotations', tag: '7 tables', accent: '#C2410C', hdrBg: '#FFEDD5', border: '#FDBA74',
      items: ['bookings (central lifecycle hub, 55 cols, 5 FKs)', 'booking_requested_services, booking_scheduling_preferences', 'booking_quotations (versioned, 4-col composite FK)', 'booking_quotation_items, booking_quotation_services', 'booking_status_history (immutable state transitions)'],
    },
    {
      title: '4. Live Travel & Arrival Verification', tag: '3 tables', accent: '#0369A1', hdrBg: '#E0F2FE', border: '#7DD3FC',
      items: ['booking_travel_authorizations (54 cols, dispatch + ETA)', 'booking_arrival_requests (check-in & customer verify)', 'worker_locations (live GPS coordinates & timestamps)'],
    },
    {
      title: '5. Settlement, Cash & Accountability', tag: '9 tables', accent: '#B45309', hdrBg: '#FEF3C7', border: '#FCD34D',
      items: ['booking_settlements (mutual completion & adjustments)', 'booking_payment_acknowledgments, booking_payment_events', 'booking_cancellation_policies, booking_policy_acknowledgments', 'booking_cancellation_cases, booking_cancellation_events', 'booking_accountability_incidents, complaints'],
    },
    {
      title: '6. Messaging, Outbox & Governance', tag: '8 tables', accent: '#6D28D9', hdrBg: '#EDE9FE', border: '#C4B5FD',
      items: ['reviews, review_reports, messages, notifications', 'booking_notification_outbox (reliable async dispatch)', 'admin_audit_log (explicit-only admin rulings)', 'system_jobs (cron locks), schema_migrations (versioning)'],
    },
  ];

  const colW = 640, gapX = 40, rowH = 390, gapY = 36;
  domains.forEach((d, i) => {
    const x = 50 + (i % 3) * (colW + gapX);
    const y = 158 + Math.floor(i / 3) * (rowH + gapY);
    p.push(cardBox(x, y, colW, rowH, d.title, d.items, { accent: d.accent, hdrBg: d.hdrBg, border: d.border, tag: d.tag, itemSize: 14.5 }));
  });

  // Bottom Governance & Isolation Strip
  p.push(`<rect x="50" y="1010" width="${W - 100}" height="275" rx="14" fill="#F8FAFC" stroke="#CBD5E1" stroke-width="1.5"/>`);
  p.push(`<text x="76" y="1048" font-family='"Segoe UI", Arial' font-size="18" font-weight="800" fill="#0F172A">Database Governance, Referential Integrity &amp; Environment Isolation</text>`);
  p.push(`<line x1="76" y1="1062" x2="${W - 76}" y2="1062" stroke="#E2E8F0" stroke-width="1.2"/>`);

  p.push(cardBox(76, 1082, 610, 178, 'Authorized Database Isolation', [
    'Production: skilledworker_backupdb (47 tables + 1 view)',
    'Automated Test: skilledworker_backupdb_test (identical schema)',
    'Config guardrails block unauthorized DB writes during tests',
  ], { accent: '#0F766E', hdrBg: '#CCFBF1', border: '#5EEAD4', tag: 'Port 3307', itemSize: 13.5 }));

  p.push(cardBox(720, 1082, 650, 178, 'Composite & View-Enforced Integrity', [
    '89 InnoDB FK constraints: 79 single-column + 10 composite FKs',
    'Composite FKs enforce booking_model & credential ownership',
    'SQL VIEW computes live worker_specific_service_eligibility',
  ], { accent: '#C2410C', hdrBg: '#FFEDD5', border: '#FDBA74', tag: '89 FKs / 101 cols', itemSize: 13.5 }));

  p.push(cardBox(1404, 1082, 620, 178, 'Transactional Reliability & Sync', [
    'schema_migrations tracks repeatable SQL upgrades (21 applied)',
    'booking_notification_outbox decouples email/SMTP from writes',
    'db/install.sql & db/schema_reconciled.sql 100% synced',
  ], { accent: '#6D28D9', hdrBg: '#EDE9FE', border: '#C4B5FD', tag: 'ACID / Outbox', itemSize: 13.5 }));

  saveFigure('Figure_03_Database', W, H, p.join('\n'));
}

// ============================================================================
// FIGURE 04: APPLICATION & MODULE ARCHITECTURE
// ============================================================================
function genFigure04Modules() {
  const W = 2100, H = 1320;
  const p = [headerBanner(W, 'Figure 4. FixItPro Application & Module Architecture', 'Four-portal PHP monolith with Phase 6 solid-surface responsive UI, JSON polling APIs, shared domain services, and MariaDB persistence')];

  // Layer 1: 4 Portals
  const pW = 475, pGap = 33, pY = 160, pH = 370;
  p.push(cardBox(50, pY, pW, pH, 'Public & Auth Portal', [
    'Landing, registration & login',
    'Email verification & password reset',
    'Admin Email OTP verification',
    'Legal pages (terms & privacy)',
    'Phase 6 solid-surface responsive UI',
  ], { accent: '#475569', hdrBg: '#F1F5F9', border: '#CBD5E1', tag: 'Root /*.php', itemSize: 14 }));

  p.push(cardBox(50 + (pW + pGap), pY, pW, pH, 'Customer Portal', [
    'Specific-service discovery & DSS',
    'Direct & hybrid quotation booking',
    'Live GPS tracking (map_controller.js)',
    'Arrival check-in & cash settlement',
    'History, Book Again, reviews, disputes',
  ], { accent: '#1D4ED8', hdrBg: '#DBEAFE', border: '#93C5FD', tag: 'customer/*', itemSize: 14 }));

  p.push(cardBox(50 + 2 * (pW + pGap), pY, pW, pH, 'Skilled Worker Portal', [
    'ID upload (OCR precheck) & TESDA/PRC',
    'Specific-service pricing & schedule',
    'Itemized quotation submission',
    'Travel dispatch, GPS & arrival',
    'Mutual completion, cash ack & reports',
  ], { accent: '#0F766E', hdrBg: '#CCFBF1', border: '#5EEAD4', tag: 'worker/*', itemSize: 14 }));

  p.push(cardBox(50 + 3 * (pW + pGap), pY, pW, pH, 'Administrator Portal', [
    'Live queue badges & KPI dashboard',
    'OCR precheck & credential review',
    'Specific-service catalog authorization',
    'Complaints, cancellations & reviews',
    'Explicit-only enforcement & audit log',
  ], { accent: '#C2410C', hdrBg: '#FFEDD5', border: '#FDBA74', tag: 'admin/*', itemSize: 14 }));

  // Layer 2: Frontend & JSON Polling API
  p.push(cardBox(50, 590, 975, 225, 'Shared Frontend Layer (assets/css/* & assets/js/*)', [
    'stitch_foundation.css + main.css: solid surfaces, 10px/16px/9999px radii, tabular-nums, light/dark parity',
    'map_controller.js: Leaflet maps, 750ms rAF live worker glide, pulsing pins, cooperative mobile scroll',
    'app.js: searchable comboboxes, unified SweetAlert2 dialogs, semantic toast notifications, reduced-motion',
  ], { accent: '#0369A1', hdrBg: '#E0F2FE', border: '#7DD3FC', tag: 'Phase 6 UI', itemSize: 14 }));

  p.push(cardBox(1075, 590, 975, 225, 'JSON Polling & Mutation API Layer (api/*.php)', [
    'api/dss.php: Bacolod geofencing, Haversine distance, Bayesian rating & weighted worker ranking',
    'api/booking.php & quotation endpoints: state-validated booking, quote counter/accept, travel & settlement',
    'api/chat.php, api/notifications.php, api/complaints.php, api/worker_location.php: live polling & actions',
  ], { accent: '#6D28D9', hdrBg: '#EDE9FE', border: '#C4B5FD', tag: 'REST/JSON', itemSize: 14 }));

  // Layer 3: Domain Services
  p.push(cardBox(50, 875, 2000, 195, 'Shared PHP Domain Services & Security Middleware (includes/ & includes/classes/)', [
    'Auth & Security: auth.php (RBAC, CSRF, OTP, login throttling) · AdminEnforcement (explicit-only account rulings) · admin_queue_counts.php',
    'Discovery & Booking: WorkerRecommendationRanker · SpecificServiceDiscovery · SpecificQuoteReviewService · AppointmentValidator · TravelEligibility',
    'Workflows & Notifications: notification_workflows.php (deep-link routing) · booking_notification_outbox · worker_identity_precheck OCR pipeline',
  ], { accent: '#B45309', hdrBg: '#FEF3C7', border: '#FCD34D', tag: 'Business Logic', itemSize: 14.5 }));

  // Layer 4: Data Layer
  p.push(`<rect x="50" y="1130" width="2000" height="135" rx="14" fill="#F0FDFA" stroke="#0F766E" stroke-width="2"/>`);
  p.push(`<text x="1050" y="1178" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="20" font-weight="800" fill="#115E59">PDO Relational Data Layer — MariaDB / MySQL (Port 3307)</text>`);
  p.push(`<text x="1050" y="1214" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="15.5" fill="#1E293B">skilledworker_backupdb · 47 Base Tables + 1 SQL View (worker_specific_service_eligibility) · 89 Foreign-Key Constraints · 21 Applied Migrations</text>`);
  p.push(`<text x="1050" y="1242" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="13.5" fill="#475569">External Integrations: Leaflet / OpenStreetMap / Nominatim · PHPMailer / Google SMTP · Local Tesseract OCR CLI</text>`);

  // Vertical connectors
  for (let i = 0; i < 4; i++) {
    const cx = 50 + i * (pW + pGap) + pW / 2;
    p.push(`<line x1="${cx}" y1="${pY + pH}" x2="${cx}" y2="590" stroke="#475569" stroke-width="2" marker-end="url(#arr-slate)"/>`);
  }
  p.push(`<line x1="537" y1="815" x2="537" y2="875" stroke="#0369A1" stroke-width="2.2" marker-end="url(#arr-blue)"/>`);
  p.push(`<line x1="1562" y1="815" x2="1562" y2="875" stroke="#6D28D9" stroke-width="2.2" marker-end="url(#arr-purple)"/>`);
  p.push(`<line x1="1050" y1="1070" x2="1050" y2="1130" stroke="#0F766E" stroke-width="2.4" marker-end="url(#arr-teal)"/>`);

  saveFigure('Figure_04_Modules', W, H, p.join('\n'));
}

// ============================================================================
// FIGURE 05: SECURITY ARCHITECTURE
// ============================================================================
function genFigure05Security() {
  const W = 2000, H = 1220;
  const p = [headerBanner(W, 'Figure 5. FixItPro Security Architecture', 'Defense-in-depth controls verified across PHP portals, APIs, Tesseract OCR identity precheck, explicit-only admin enforcement, and MariaDB')];

  p.push(cardBox(60, 165, 910, 445, '1. Identity, Authentication & OCR Verification', [
    'Password hashing via PHP password_hash() / password_verify() (bcrypt)',
    'Mandatory email verification tokens (email_verifications) & expiring password_resets',
    'Administrator Email OTP second-factor login challenge before admin access',
    'Brute-force login throttling tracked in login_attempts',
    'Tesseract OCR automated government-ID precheck (worker_identity_prechecks + events)',
    'Explicit-only admin approval required: OCR never auto-approves accounts',
    'Legacy trusted_devices table retired and removed from schema & runtime',
  ], { accent: '#1D4ED8', hdrBg: '#DBEAFE', border: '#93C5FD', tag: 'Identity Layer', itemSize: 15 }));

  p.push(cardBox(1030, 165, 910, 445, '2. Request Protection & Role Authorization', [
    'Strict role-based access control (Customer, Worker, Admin) via requireLogin()',
    'Synchronizer CSRF token validation on all state-changing POST forms & APIs',
    'Server-side input sanitization, regex/enum validation & Bacolod geofence checks',
    'Booking & quotation ownership enforcement (only participating users may mutate)',
    'Private document access gateway: IDs & TESDA/PRC credentials served via auth check',
    'No raw SQL string interpolation: 100% PDO parameterized prepared statements',
    'Cache-Control: no-store on sensitive JSON API responses',
  ], { accent: '#0F766E', hdrBg: '#CCFBF1', border: '#5EEAD4', tag: 'Perimeter & RBAC', itemSize: 15 }));

  p.push(cardBox(60, 660, 910, 445, '3. Transactional & Regulatory Data Integrity', [
    '89 InnoDB foreign-key constraints including 10 composite multi-column FKs',
    'Composite FKs lock quotation/settlement ownership & credential-to-service links',
    'SQL VIEW worker_specific_service_eligibility enforces unexpired credentials & active status',
    'Strict booking state-machine guards prevent invalid lifecycle jumps',
    'Mutual confirmation gates for worker arrival, job completion & cash payment',
    'Isolated test DB (skilledworker_backupdb_test) prevents test mutations in prod',
  ], { accent: '#C2410C', hdrBg: '#FFEDD5', border: '#FDBA74', tag: 'Data Integrity', itemSize: 15 }));

  p.push(cardBox(1030, 660, 910, 445, '4. Explicit-Only Enforcement & Immutable Auditability', [
    'Explicit-only admin enforcement: zero automatic user suspension or banning',
    'Every admin ruling (verify, reject, warn, suspend, resolve) writes admin_audit_log',
    'Structured accountability tracking in booking_accountability_incidents & complaints',
    'Append-only event histories: booking_status_history, booking_cancellation_events',
    'booking_payment_events & worker_identity_precheck_events preserve forensic trail',
    'Release-filter verification suite (506 automated checks) guards security invariants',
  ], { accent: '#6D28D9', hdrBg: '#EDE9FE', border: '#C4B5FD', tag: 'Governance & Audit', itemSize: 15 }));

  // Central trust badge connector
  p.push(`<line x1="970" y1="387" x2="1030" y2="387" stroke="#64748B" stroke-width="2" stroke-dasharray="5,4"/>`);
  p.push(`<line x1="970" y1="882" x2="1030" y2="882" stroke="#64748B" stroke-width="2" stroke-dasharray="5,4"/>`);
  p.push(`<line x1="515" y1="610" x2="515" y2="660" stroke="#64748B" stroke-width="2" stroke-dasharray="5,4"/>`);
  p.push(`<line x1="1485" y1="610" x2="1485" y2="660" stroke="#64748B" stroke-width="2" stroke-dasharray="5,4"/>`);

  p.push(`<text x="60" y="1162" font-family='"Segoe UI", Arial' font-size="14" fill="#475569">All listed controls are verified directly in active PHP source code (includes/auth.php, includes/admin_enforcement.php, api/*.php) and live MariaDB schema.</text>`);

  saveFigure('Figure_05_Security', W, H, p.join('\n'));
}

// ============================================================================
// FIGURE 06: INTEGRATION ARCHITECTURE
// ============================================================================
function genFigure06Integration() {
  const W = 2100, H = 1220;
  const p = [headerBanner(W, 'Figure 6. FixItPro Integration Architecture', 'Internal PHP application modules, MariaDB persistence, and external/local integrations (Leaflet/OSM/Nominatim, SMTP Outbox, Tesseract OCR)')];

  // Left: Browser Clients
  p.push(cardBox(50, 270, 400, 620, 'Browser Interfaces', [
    'Customer Portal (Discovery, Booking, Tracking, History)',
    'Worker Portal (Verification, Quotes, Dispatch, Reports)',
    'Admin Portal (Queues, Catalog, Enforcement, Audit)',
    'Leaflet.js interactive maps (map_controller.js)',
    'Browser Geolocation API (GPS telemetry)',
    'JSON polling (tracking, chat, notifications)',
  ], { accent: '#1D4ED8', hdrBg: '#DBEAFE', border: '#93C5FD', tag: 'Clients', itemSize: 14.5 }));

  // Center: FixItPro Monolith
  p.push(cardBox(595, 195, 620, 770, 'FixItPro PHP Application & APIs', [
    'Authentication, RBAC, CSRF & Admin Email OTP',
    'DSS Engine: Haversine + Bayesian Rating + Availability',
    'Specific-Service Catalog & Eligibility Enforcement',
    'Three-Stage Quotation & Booking Lifecycle Engine',
    'Travel Authorization, Live GPS & Arrival Verification',
    'Mutual Settlement, Cash Payment & Cancellation Cases',
    'Accountability Incidents, Complaints & Admin Audit Log',
    'Transactional Notification Outbox Dispatcher',
    'Worker Identity Precheck Orchestrator',
  ], { accent: '#C2410C', hdrBg: '#FFEDD5', border: '#FDBA74', tag: 'Core Monolith', itemSize: 15 }));

  // Right: 4 Integration Targets
  p.push(cardBox(1410, 165, 640, 215, 'MariaDB / MySQL (Port 3307)', [
    'skilledworker_backupdb (47 base tables + 1 SQL view)',
    '89 FK constraints · PDO prepared statements · ACID',
    'Isolated skilledworker_backupdb_test for CI/tests',
  ], { accent: '#0F766E', hdrBg: '#CCFBF1', border: '#5EEAD4', tag: 'Database', itemSize: 14 }));

  p.push(cardBox(1410, 410, 640, 215, 'OpenStreetMap & Nominatim', [
    'OSM map tiles rendered in Leaflet client views',
    'Nominatim forward/reverse geocoding for Bacolod City',
    'Bacolod boundary polygon & 750ms rAF live GPS glide',
  ], { accent: '#0369A1', hdrBg: '#E0F2FE', border: '#7DD3FC', tag: 'Maps / Geo', itemSize: 14 }));

  p.push(cardBox(1410, 655, 640, 215, 'PHPMailer / Google SMTP (via Outbox)', [
    'Reads queued jobs from booking_notification_outbox',
    'Delivers email verification, OTP & booking/quote alerts',
    'Decouples SMTP latency/failures from DB transactions',
  ], { accent: '#6D28D9', hdrBg: '#EDE9FE', border: '#C4B5FD', tag: 'Email / SMTP', itemSize: 14 }));

  p.push(cardBox(1410, 900, 640, 215, 'Local Tesseract OCR Engine', [
    'Executed locally on uploaded worker government IDs',
    'Extracts ID fields & logs worker_identity_precheck_events',
    'Advisory precheck only — explicit admin approval required',
  ], { accent: '#B45309', hdrBg: '#FEF3C7', border: '#FCD34D', tag: 'Local OCR', itemSize: 14 }));

  // Arrows
  p.push(`<line x1="450" y1="580" x2="595" y2="580" stroke="#1D4ED8" stroke-width="2.4" marker-start="url(#arr-blue)" marker-end="url(#arr-blue)"/>`);
  p.push(pillLabel(522, 545, ['HTTP/S', 'HTML + JSON'], { border: '#93C5FD', color: '#1E40AF', size: 12 }));

  const targets = [
    { y: 272, sy: 340, color: '#0F766E', marker: 'arr-teal', lbl: ['PDO / SQL'] },
    { y: 517, sy: 517, color: '#0369A1', marker: 'arr-blue', lbl: ['Tile / Geo API'] },
    { y: 762, sy: 690, color: '#6D28D9', marker: 'arr-purple', lbl: ['Outbox -> SMTP'] },
    { y: 1007, sy: 840, color: '#B45309', marker: 'arr-orange', lbl: ['CLI / ID Text'] },
  ];
  for (const t of targets) {
    p.push(`<path d="M 1215 ${t.sy} C 1300 ${t.sy}, 1315 ${t.y}, 1410 ${t.y}" fill="none" stroke="${t.color}" stroke-width="2.3" marker-start="url(#${t.marker})" marker-end="url(#${t.marker})"/>`);
    p.push(pillLabel(1312, (t.sy + t.y) / 2 - 22, t.lbl, { border: t.color, color: t.color, size: 12 }));
  }

  p.push(`<text x="50" y="1175" font-family='"Segoe UI", Arial' font-size="14" fill="#475569">Internal application logic and external/local service boundaries are separated so map, email, or OCR outages degrade gracefully without corrupting core bookings.</text>`);

  saveFigure('Figure_06_Integration', W, H, p.join('\n'));
}

// ============================================================================
// FIGURE 07: DEPLOYMENT ARCHITECTURE
// ============================================================================
function genFigure07Deployment() {
  const W = 2000, H = 1200;
  const p = [headerBanner(W, 'Figure 7. FixItPro Deployment Architecture', 'XAMPP Windows host running Apache 2.4, PHP 8.x, MariaDB/MySQL (port 3307), local Tesseract OCR, and scheduled outbox/cron jobs')];

  // Client Node
  p.push(`<rect x="50" y="165" width="400" height="890" rx="14" fill="#EFF6FF" stroke="#93C5FD" stroke-width="1.6"/>`);
  p.push(`<text x="72" y="200" font-family='"Segoe UI", Arial' font-size="15.5" font-weight="800" fill="#1E40AF">&lt;&lt;device&gt;&gt; Client Devices</text>`);
  p.push(cardBox(74, 230, 352, 230, 'Desktop Browsers', [
    'Chrome, Edge, Firefox (1280px+)',
    'Customer, Worker & Admin UI',
    'Leaflet maps & SweetAlert2',
  ], { accent: '#1D4ED8', hdrBg: '#DBEAFE', border: '#93C5FD', tag: 'Desktop' }));
  p.push(cardBox(74, 500, 352, 230, 'Mobile Browsers', [
    'Responsive viewport (375px–768px)',
    'Sticky mobile action bars & nav',
    'GPS geolocation for live tracking',
  ], { accent: '#1D4ED8', hdrBg: '#DBEAFE', border: '#93C5FD', tag: 'Mobile' }));
  p.push(cardBox(74, 770, 352, 250, 'External Endpoints', [
    'OpenStreetMap Tile CDN',
    'Nominatim Geocoding API',
    'Google SMTP Relay (TLS 587)',
  ], { accent: '#6D28D9', hdrBg: '#EDE9FE', border: '#C4B5FD', tag: 'External' }));

  // App Server Node
  p.push(`<rect x="550" y="165" width="760" height="890" rx="14" fill="#FFF7ED" stroke="#FDBA74" stroke-width="1.6"/>`);
  p.push(`<text x="572" y="200" font-family='"Segoe UI", Arial' font-size="15.5" font-weight="800" fill="#C2410C">&lt;&lt;server&gt;&gt; XAMPP Application Host (Windows / Apache 2.4)</text>`);
  p.push(cardBox(578, 230, 704, 245, 'Apache HTTP Server + PHP 8.x Runtime', [
    'DocumentRoot: Skilledworkers2-backup-20261122/',
    'Portals: root auth, customer/, worker/, admin/, api/',
    'Static assets: assets/css/stitch_foundation.css, assets/js/*',
    'Config: includes/config.php + local overrides (config.local.php)',
  ], { accent: '#C2410C', hdrBg: '#FFEDD5', border: '#FDBA74', tag: 'Port 80 (Local) / 443 (Prod)' }));

  p.push(cardBox(578, 510, 704, 235, 'Background Outbox & Cron Jobs (cron/)', [
    'Scheduled PHP CLI scripts coordinated via system_jobs locks',
    'Dispatches booking_notification_outbox emails via PHPMailer',
    'Handles stale booking/quote expirations & verification reminders',
  ], { accent: '#B45309', hdrBg: '#FEF3C7', border: '#FCD34D', tag: 'PHP CLI' }));

  p.push(cardBox(578, 780, 704, 240, 'Local Storage & OCR Binary', [
    'Tesseract OCR CLI invoked by WorkerIdentityPrecheck service',
    'Protected uploads/: government IDs, TESDA/PRC certs, portfolios',
    'Backup archive: C:\\xampp\\mysql_backups\\ (mysqldump snapshots)',
  ], { accent: '#475569', hdrBg: '#F1F5F9', border: '#CBD5E1', tag: 'Filesystem' }));

  // Database Node
  p.push(`<rect x="1410" y="165" width="540" height="890" rx="14" fill="#F0FDFA" stroke="#5EEAD4" stroke-width="1.6"/>`);
  p.push(`<text x="1432" y="200" font-family='"Segoe UI", Arial' font-size="15.5" font-weight="800" fill="#115E59">&lt;&lt;database&gt;&gt; MariaDB / MySQL (127.0.0.1:3307)</text>`);
  p.push(cardBox(1438, 230, 484, 345, 'Active Production Schema', [
    'Database: skilledworker_backupdb',
    '47 InnoDB Base Tables + 1 SQL View',
    '89 Foreign-Key Constraints (101 cols)',
    'schema_migrations (21 applied)',
    'Synced with db/install.sql & schema_reconciled.sql',
  ], { accent: '#0F766E', hdrBg: '#CCFBF1', border: '#5EEAD4', tag: 'Production' }));

  p.push(cardBox(1438, 615, 484, 280, 'Isolated Automated Test Schema', [
    'Database: skilledworker_backupdb_test',
    '100% schema parity (47 tables + 1 view)',
    'Enforced by AUTHORIZED_DATABASES guard',
    '506 release-filter + 1,170 DSS checks',
  ], { accent: '#0369A1', hdrBg: '#E0F2FE', border: '#7DD3FC', tag: 'Test DB' }));

  // Arrows
  p.push(`<line x1="426" y1="350" x2="578" y2="350" stroke="#1D4ED8" stroke-width="2.3" marker-start="url(#arr-blue)" marker-end="url(#arr-blue)"/>`);
  p.push(`<line x1="426" y1="605" x2="578" y2="410" stroke="#1D4ED8" stroke-width="2.3" marker-start="url(#arr-blue)" marker-end="url(#arr-blue)"/>`);
  p.push(pillLabel(500, 306, ['HTTP (Local)', 'HTTPS (Prod)'], { border: '#93C5FD', color: '#1E40AF', size: 11.5 }));

  p.push(`<line x1="578" y1="670" x2="426" y2="870" stroke="#6D28D9" stroke-width="2.2" marker-end="url(#arr-purple)"/>`);
  p.push(pillLabel(500, 815, ['SMTP/OSM'], { border: '#C4B5FD', color: '#6D28D9', size: 12 }));

  p.push(`<line x1="1282" y1="360" x2="1438" y2="360" stroke="#0F766E" stroke-width="2.4" marker-start="url(#arr-teal)" marker-end="url(#arr-teal)"/>`);
  p.push(`<line x1="1282" y1="630" x2="1438" y2="460" stroke="#0F766E" stroke-width="2.1" marker-start="url(#arr-teal)" marker-end="url(#arr-teal)"/>`);
  p.push(pillLabel(1360, 326, ['TCP 3307'], { border: '#5EEAD4', color: '#115E59', size: 12 }));

  p.push(`<text x="50" y="1125" font-family='"Segoe UI", Arial' font-size="14" fill="#475569">Local XAMPP deployment mirrors production architecture; cloud hosting requires TLS termination, restricted DB bind-address, and hardened SMTP credentials.</text>`);

  saveFigure('Figure_07_Deployment', W, H, p.join('\n'));
}

// ============================================================================
// FIGURE 08: USE CASE DIAGRAM (STRICT UML STICK FIGURES + SYSTEM BOUNDARY + OVALS)
// ============================================================================
function stickFigure(cx, cy, label, color = '#0F172A') {
  return [
    `<circle cx="${cx}" cy="${cy}" r="18" fill="#FFFFFF" stroke="${color}" stroke-width="2.4"/>`,
    `<line x1="${cx}" y1="${cy + 18}" x2="${cx}" y2="${cy + 70}" stroke="${color}" stroke-width="2.4"/>`,
    `<line x1="${cx - 26}" y1="${cy + 36}" x2="${cx + 26}" y2="${cy + 36}" stroke="${color}" stroke-width="2.4"/>`,
    `<line x1="${cx}" y1="${cy + 70}" x2="${cx - 22}" y2="${cy + 105}" stroke="${color}" stroke-width="2.4"/>`,
    `<line x1="${cx}" y1="${cy + 70}" x2="${cx + 22}" y2="${cy + 105}" stroke="${color}" stroke-width="2.4"/>`,
    `<text x="${cx}" y="${cy + 130}" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="16" font-weight="800" fill="${color}">${esc(label)}</text>`,
  ].join('\n');
}

function useCaseOval(cx, cy, rx, ry, lines, { fill = '#FFFFFF', stroke = '#1D4ED8', color = '#0F172A' } = {}) {
  const startY = cy - ((lines.length - 1) * 9.5) + 5;
  return [
    `<ellipse cx="${cx}" cy="${cy}" rx="${rx}" ry="${ry}" fill="${fill}" stroke="${stroke}" stroke-width="1.8"/>`,
    textLinesSvg(cx, startY, lines, { size: 13.5, lineH: 18, color, weight: 600, anchor: 'middle' }),
  ].join('\n');
}

function genFigure08UseCases() {
  const W = 2160, H = 1380;
  const p = [headerBanner(W, 'Figure 8. FixItPro UML Use Case Diagram', 'Role-scoped use cases for Customer, Skilled Worker, and Administrator covering specific-service catalog, itemized quotations, live GPS tracking, settlement, and enforcement')];

  // System Boundary
  const bx = 330, by = 155, bw = 1500, bh = 1145;
  p.push(`<rect x="${bx}" y="${by}" width="${bw}" height="${bh}" rx="12" fill="#F8FAFC" stroke="#334155" stroke-width="2.2"/>`);
  p.push(`<text x="${bx + bw / 2}" y="${by + 34}" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="19" font-weight="800" fill="#0F172A">FixItPro Web Application System Boundary</text>`);

  // Subtle swimlane dividers inside system boundary
  p.push(`<line x1="${bx + 20}" y1="540" x2="${bx + bw - 20}" y2="540" stroke="#CBD5E1" stroke-width="1.2" stroke-dasharray="6,5"/>`);
  p.push(`<line x1="${bx + 20}" y1="925" x2="${bx + bw - 20}" y2="925" stroke="#CBD5E1" stroke-width="1.2" stroke-dasharray="6,5"/>`);
  p.push(`<text x="${bx + 28}" y="220" font-family='"Segoe UI", Arial' font-size="12.5" font-weight="700" fill="#1D4ED8">CUSTOMER WORKFLOWS</text>`);
  p.push(`<text x="${bx + 28}" y="566" font-family='"Segoe UI", Arial' font-size="12.5" font-weight="700" fill="#0F766E">SKILLED WORKER WORKFLOWS</text>`);
  p.push(`<text x="${bx + 28}" y="952" font-family='"Segoe UI", Arial' font-size="12.5" font-weight="700" fill="#C2410C">ADMINISTRATOR GOVERNANCE &amp; ENFORCEMENT</text>`);

  // Actors (outside boundary)
  p.push(stickFigure(145, 310, 'Customer', '#1D4ED8'));
  p.push(stickFigure(145, 690, 'Skilled Worker', '#0F766E'));
  p.push(stickFigure(2005, 1030, 'Administrator', '#C2410C'));

  // Secondary actor box (External Services)
  p.push(`<rect x="1880" y="390" width="235" height="120" rx="8" fill="#F5F3FF" stroke="#6D28D9" stroke-width="2"/>`);
  p.push(textLinesSvg(1997, 424, ['«external system»', 'External Services', '(OSM/Nominatim,', 'SMTP, Tesseract OCR)'], { size: 13.5, lineH: 19, color: '#5B21B6', weight: 700, anchor: 'middle' }));

  // Customer Use Cases (6 ovals in 2 rows x 3 cols)
  const custUCs = [
    { cx: 590, cy: 295, lines: ['Register, Verify Email', '& Manage Profile'] },
    { cx: 1080, cy: 295, lines: ['Discover Workers via', 'Specific-Service Catalog & DSS'] },
    { cx: 1570, cy: 295, lines: ['Create Booking & Review /', 'Approve Itemized Quotes'] },
    { cx: 590, cy: 445, lines: ['Authorize Travel &', 'Track Live Worker GPS/ETA'] },
    { cx: 1080, cy: 445, lines: ['Confirm Arrival, Mutual', 'Settlement & Cash Payment'] },
    { cx: 1570, cy: 445, lines: ['Chat, Submit Reviews,', 'Cancellations & Disputes'] },
  ];

  // Worker Use Cases (6 ovals)
  const workUCs = [
    { cx: 590, cy: 650, lines: ['Register, Upload Gov ID', '(OCR Precheck) & TESDA/PRC'] },
    { cx: 1080, cy: 650, lines: ['Manage Specific Services,', 'Pricing & Weekly Schedule'] },
    { cx: 1570, cy: 650, lines: ['Review Requests &', 'Submit Itemized Quotations'] },
    { cx: 590, cy: 810, lines: ['Dispatch, Broadcast Live', 'GPS & Request Arrival Check'] },
    { cx: 1080, cy: 810, lines: ['Confirm Job Completion', '& Cash Payment Record'] },
    { cx: 1570, cy: 810, lines: ['Chat with Customer &', 'Report Disputed Reviews'] },
  ];

  // Admin Use Cases (5 ovals)
  const adminUCs = [
    { cx: 585, cy: 1035, lines: ['Authenticate via', 'Email OTP & Monitor KPIs'] },
    { cx: 1080, cy: 1035, lines: ['Review OCR Prechecks,', 'IDs & TESDA/PRC Credentials'] },
    { cx: 1575, cy: 1035, lines: ['Authorize Specific-Service', 'Offerings & Catalog Rules'] },
    { cx: 830, cy: 1195, lines: ['Adjudicate Cancellations,', 'Complaints & Accountability'] },
    { cx: 1380, cy: 1195, lines: ['Enforce Explicit Account', 'Rulings & Inspect Audit Log'] },
  ];

  // Association lines (drawn behind ovals)
  for (const uc of custUCs) {
    p.push(`<line x1="185" y1="365" x2="${uc.cx - 175}" y2="${uc.cy}" stroke="#1D4ED8" stroke-width="1.6" stroke-opacity="0.72"/>`);
  }
  for (const uc of workUCs) {
    p.push(`<line x1="185" y1="745" x2="${uc.cx - 175}" y2="${uc.cy}" stroke="#0F766E" stroke-width="1.6" stroke-opacity="0.72"/>`);
  }
  for (const uc of adminUCs) {
    p.push(`<line x1="1965" y1="1080" x2="${uc.cx + 175}" y2="${uc.cy}" stroke="#C2410C" stroke-width="1.6" stroke-opacity="0.72"/>`);
  }
  // External services links (strict UML 2.x solid actor association lines)
  p.push(`<line x1="1880" y1="430" x2="1265" y2="295" stroke="#6D28D9" stroke-width="1.6" stroke-opacity="0.78"/>`);
  p.push(`<line x1="1880" y1="450" x2="775" y2="445" stroke="#6D28D9" stroke-width="1.6" stroke-opacity="0.78"/>`);
  p.push(`<line x1="1880" y1="475" x2="775" y2="650" stroke="#6D28D9" stroke-width="1.6" stroke-opacity="0.78"/>`);

  // Draw ovals on top
  for (const uc of custUCs) p.push(useCaseOval(uc.cx, uc.cy, 190, 44, uc.lines, { fill: '#EFF6FF', stroke: '#1D4ED8' }));
  for (const uc of workUCs) p.push(useCaseOval(uc.cx, uc.cy, 190, 44, uc.lines, { fill: '#F0FDFA', stroke: '#0F766E' }));
  for (const uc of adminUCs) p.push(useCaseOval(uc.cx, uc.cy, 195, 44, uc.lines, { fill: '#FFF7ED', stroke: '#C2410C' }));

  // Footer
  p.push(`<text x="50" y="1342" font-family='"Segoe UI", Arial' font-size="14" fill="#475569">Solid lines denote standard UML 2.x actor-to-use-case associations for both primary human actors and secondary external system actors (dashed lines reserved strictly for «include» / «extend»).</text>`);

  saveFigure('Figure_08_Use_Cases', W, H, p.join('\n'));
}

// ============================================================================
// FIGURE 09: DFD LEVEL 0 (CONTEXT DIAGRAM) — STRICT TEXTBOOK DFD NOTATION
// ============================================================================
function genFigure09DfdLevel0() {
  const W = 2200, H = 1420;
  const p = [headerBanner(W, 'Figure 9. Data Flow Diagram — Level 0 (Context Diagram)', 'Strict Gane & Sarson DFD notation (matching Level 1): 1 central Process rounded rectangle (0: FixItPro System), 4 External Entity rectangles, and balanced bidirectional flows')];

  const cx = 1100, cy = 720, pw = 310, ph = 220;
  const px0 = cx - pw / 2, py0 = cy - ph / 2;

  // 4 Plain Textbook External Entity Rectangles (zero icons)
  const entities = [
    { x: 60, y: 205, w: 320, h: 100, title: 'Customer', sub: '' },
    { x: 60, y: 1125, w: 320, h: 100, title: 'Skilled Worker', sub: '' },
    { x: 1820, y: 205, w: 320, h: 100, title: 'Administrator', sub: '' },
    { x: 1820, y: 1125, w: 320, h: 116, title: 'External Services', sub: 'OSM/Nominatim Maps, SMTP Mail,\nTesseract OCR' },
  ];

  // Bidirectional Arrows (separated cleanly so ZERO labels touch the process border!)
  // 1. Customer <-> Process 0
  p.push(`<path d="M 380 232 C 660 220, 880 390, 995 610" fill="none" stroke="#1D4ED8" stroke-width="2.6" marker-end="url(#arr-blue)"/>`);
  p.push(pillLabel(670, 290, [
    'Registration, specific-service booking requests,',
    'quote approvals, travel/arrival confirmations,',
    'cash acknowledgments, reviews/disputes',
  ], { bg: '#EFF6FF', border: '#2563EB', color: '#1E3A8A', size: 13.5, lineH: 18.5, maxW: 410 }));

  p.push(`<path d="M 945 680 C 720 620, 500 475, 340 305" fill="none" stroke="#C2410C" stroke-width="2.6" marker-end="url(#arr-orange)"/>`);
  p.push(pillLabel(625, 520, [
    'Eligible worker recommendations, itemized quotes,',
    'live worker GPS/ETA updates, booking &',
    'settlement receipts',
  ], { bg: '#FFF7ED', border: '#EA580C', color: '#9A3412', size: 13.5, lineH: 18.5, maxW: 410 }));

  // 2. Skilled Worker <-> Process 0
  p.push(`<path d="M 380 1198 C 660 1210, 880 1050, 995 830" fill="none" stroke="#1D4ED8" stroke-width="2.6" marker-end="url(#arr-blue)"/>`);
  p.push(pillLabel(670, 1140, [
    'Profile & TESDA/PRC credentials, availability',
    'schedules, itemized quotes, live GPS telemetry,',
    'arrival/completion updates',
  ], { bg: '#EFF6FF', border: '#2563EB', color: '#1E3A8A', size: 13.5, lineH: 18.5, maxW: 410 }));

  p.push(`<path d="M 945 760 C 720 820, 500 965, 340 1125" fill="none" stroke="#C2410C" stroke-width="2.6" marker-end="url(#arr-orange)"/>`);
  p.push(pillLabel(625, 920, [
    'Booking requests, quote decisions, travel',
    'authorizations, settlement & rating notifications',
  ], { bg: '#FFF7ED', border: '#EA580C', color: '#9A3412', size: 13.5, lineH: 18.5, maxW: 400 }));

  // 3. Administrator <-> Process 0
  p.push(`<path d="M 1820 232 C 1540 220, 1320 390, 1205 610" fill="none" stroke="#1D4ED8" stroke-width="2.6" marker-end="url(#arr-blue)"/>`);
  p.push(pillLabel(1530, 290, [
    'Verification & credential approvals, specific-service',
    'authorizations, dispute/incident rulings,',
    'account enforcement actions',
  ], { bg: '#EFF6FF', border: '#2563EB', color: '#1E3A8A', size: 13.5, lineH: 18.5, maxW: 420 }));

  p.push(`<path d="M 1255 680 C 1480 620, 1700 475, 1860 305" fill="none" stroke="#C2410C" stroke-width="2.6" marker-end="url(#arr-orange)"/>`);
  p.push(pillLabel(1575, 520, [
    'OCR precheck queues, pending credential /',
    'cancellation cases, audit logs, system KPIs',
  ], { bg: '#FFF7ED', border: '#EA580C', color: '#9A3412', size: 13.5, lineH: 18.5, maxW: 400 }));

  // 4. External Services <-> Process 0
  p.push(`<path d="M 1820 1205 C 1540 1215, 1320 1050, 1205 830" fill="none" stroke="#1D4ED8" stroke-width="2.6" marker-end="url(#arr-blue)"/>`);
  p.push(pillLabel(1530, 1140, [
    'Geocoding coordinates, map tiles,',
    'SMTP delivery status, extracted ID OCR text',
  ], { bg: '#EFF6FF', border: '#2563EB', color: '#1E3A8A', size: 13.5, lineH: 18.5, maxW: 400 }));

  p.push(`<path d="M 1255 760 C 1480 820, 1700 965, 1860 1125" fill="none" stroke="#C2410C" stroke-width="2.6" marker-end="url(#arr-orange)"/>`);
  p.push(pillLabel(1575, 920, [
    'Address/route queries, outbound email payloads,',
    'uploaded ID image paths',
  ], { bg: '#FFF7ED', border: '#EA580C', color: '#9A3412', size: 13.5, lineH: 18.5, maxW: 400 }));

  // Draw 4 External Entity Rectangles on top
  for (const e of entities) {
    p.push(`<rect x="${e.x}" y="${e.y}" width="${e.w}" height="${e.h}" rx="4" fill="#FFFFFF" stroke="#0F172A" stroke-width="2.4"/>`);
    if (e.sub) {
      p.push(`<text x="${e.x + e.w / 2}" y="${e.y + 38}" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="20" font-weight="800" fill="#0F172A">${esc(e.title)}</text>`);
      p.push(textLinesSvg(e.x + e.w / 2, e.y + 66, e.sub.split('\n'), { size: 13.5, lineH: 19, color: '#475569', weight: 600, anchor: 'middle' }));
    } else {
      p.push(`<text x="${e.x + e.w / 2}" y="${e.y + e.h / 2 + 7}" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="21" font-weight="800" fill="#0F172A">${esc(e.title)}</text>`);
    }
  }

  // Draw Central Gane & Sarson Process Rounded Rectangle (0: FixItPro System — matches Level 1!)
  p.push(`<rect x="${px0}" y="${py0}" width="${pw}" height="${ph}" rx="18" fill="#FFFFFF" stroke="#0F172A" stroke-width="2.8"/>`);
  p.push(`<path d="M ${px0 + 1} ${py0 + 18} Q ${px0 + 1} ${py0 + 1} ${px0 + 18} ${py0 + 1} L ${px0 + pw - 18} ${py0 + 1} Q ${px0 + pw - 1} ${py0 + 1} ${px0 + pw - 1} ${py0 + 18} L ${px0 + pw - 1} ${py0 + 48} L ${px0 + 1} ${py0 + 48} Z" fill="#EFF6FF"/>`);
  p.push(`<line x1="${px0}" y1="${py0 + 48}" x2="${px0 + pw}" y2="${py0 + 48}" stroke="#0F172A" stroke-width="2"/>`);
  p.push(`<text x="${cx}" y="${py0 + 33}" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="24" font-weight="800" fill="#1E40AF">0</text>`);
  p.push(`<text x="${cx}" y="${py0 + 118}" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="27" font-weight="800" fill="#0F172A">FixItPro</text>`);
  p.push(`<text x="${cx}" y="${py0 + 154}" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="24" font-weight="700" fill="#334155">System</text>`);

  // Legend Bar at Bottom (Gane & Sarson rounded rectangle Process icon matching Level 1)
  p.push(`<rect x="60" y="1310" width="${W - 120}" height="74" rx="10" fill="#F8FAFC" stroke="#CBD5E1" stroke-width="1.3"/>`);
  p.push(`<rect x="92" y="1329" width="46" height="36" rx="8" fill="#FFFFFF" stroke="#0F172A" stroke-width="2"/><path d="M 93 1337 Q 93 1330 100 1330 L 130 1330 Q 137 1330 137 1337 L 137 1344 L 93 1344 Z" fill="#EFF6FF"/><line x1="92" y1="1344" x2="138" y2="1344" stroke="#0F172A" stroke-width="1.4"/><text x="115" y="1341" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="11" font-weight="800" fill="#1E40AF">0</text>`);
  p.push(`<text x="152" y="1352" font-family='"Segoe UI", Arial' font-size="14.5" font-weight="600" fill="#1E293B">Process (Gane &amp; Sarson)</text>`);

  p.push(`<rect x="385" y="1331" width="44" height="32" rx="3" fill="#FFFFFF" stroke="#0F172A" stroke-width="2"/>`);
  p.push(`<text x="444" y="1352" font-family='"Segoe UI", Arial' font-size="14.5" font-weight="600" fill="#1E293B">External Entity (Actor / System)</text>`);

  p.push(`<line x1="725" y1="1347" x2="795" y2="1347" stroke="#1D4ED8" stroke-width="2.6" marker-end="url(#arr-blue)"/>`);
  p.push(`<text x="812" y="1352" font-family='"Segoe UI", Arial' font-size="14.5" font-weight="600" fill="#1E3A8A">Incoming Data Flow (Entity → System)</text>`);

  p.push(`<line x1="1150" y1="1347" x2="1220" y2="1347" stroke="#C2410C" stroke-width="2.6" marker-end="url(#arr-orange)"/>`);
  p.push(`<text x="1237" y="1352" font-family='"Segoe UI", Arial' font-size="14.5" font-weight="600" fill="#9A3412">Outgoing Data Flow (System → Entity)</text>`);

  p.push(`<text x="${W - 85}" y="1352" text-anchor="end" font-family='"Segoe UI", Arial' font-size="13.5" font-weight="700" fill="#475569">No internal data stores shown at Level 0</text>`);

  saveFigure('Figure_09_DFD_Level_0', W, H, p.join('\n'));
}

// ============================================================================
// FIGURE 10: DFD LEVEL 1 (BALANCED DECOMPOSITION — GANE-SARSON TEXTBOOK NOTATION)
// ============================================================================
function dfdProcess(x, y, w, h, num, title, sub) {
  return [
    `<rect x="${x}" y="${y}" width="${w}" height="${h}" rx="14" fill="#FFFFFF" stroke="#0F172A" stroke-width="2"/>`,
    `<path d="M ${x + 1} ${y + 14} Q ${x + 1} ${y + 1} ${x + 14} ${y + 1} L ${x + w - 14} ${y + 1} Q ${x + w - 1} ${y + 1} ${x + w - 1} ${y + 14} L ${x + w - 1} ${y + 34} L ${x + 1} ${y + 34} Z" fill="#EFF6FF"/>`,
    `<line x1="${x}" y1="${y + 34}" x2="${x + w}" y2="${y + 34}" stroke="#0F172A" stroke-width="1.5"/>`,
    `<text x="${x + w / 2}" y="${y + 23}" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="15" font-weight="800" fill="#1E40AF">${esc(num)}</text>`,
    textLinesSvg(x + w / 2, y + 60, wrapText(title, 26), { size: 15, lineH: 19, color: '#0F172A', weight: 700, anchor: 'middle' }),
    textLinesSvg(x + w / 2, y + 104, wrapText(sub, 32), { size: 12.5, lineH: 16.5, color: '#475569', weight: 500, anchor: 'middle' }),
  ].join('\n');
}

function dfdDataStore(x, y, w, h, id, title, tables) {
  // Open-ended right side (classic Gane-Sarson textbook data store)
  return [
    `<rect x="${x}" y="${y}" width="${w}" height="${h}" fill="#F0FDFA" stroke="none"/>`,
    `<path d="M ${x + w} ${y} L ${x} ${y} L ${x} ${y + h} L ${x + w} ${y + h}" fill="none" stroke="#0F766E" stroke-width="2.2"/>`,
    `<line x1="${x + 56}" y1="${y}" x2="${x + 56}" y2="${y + h}" stroke="#0F766E" stroke-width="1.8"/>`,
    `<text x="${x + 28}" y="${y + h / 2 + 6}" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="16" font-weight="800" fill="#115E59">${esc(id)}</text>`,
    `<text x="${x + 70}" y="${y + 28}" font-family='"Segoe UI", Arial' font-size="14.5" font-weight="700" fill="#0F172A">${esc(title)}</text>`,
    textLinesSvg(x + 70, y + 48, wrapText(tables, 36), { size: 11.5, lineH: 15, color: '#475569', weight: 500, mono: true }),
  ].join('\n');
}

function genFigure10DfdLevel1() {
  const W = 2300, H = 1480;
  const p = [headerBanner(W, 'Figure 10. Data Flow Diagram — Level 1 (Balanced Decomposition of Process 0)', 'Decomposes Process 0 into 8 core processes (1.0–8.0) and 6 open-ended data stores (D1–D6), 100% balanced with Level 0 external entity flows')];

  // External Entities on Left & Right Margins (plain textbook rectangles)
  const extBoxes = [
    { x: 45, y: 215, w: 230, h: 90, title: 'Customer', sub: 'Same I/O as Level 0' },
    { x: 45, y: 695, w: 230, h: 90, title: 'Skilled Worker', sub: 'Same I/O as Level 0' },
    { x: 2025, y: 215, w: 230, h: 90, title: 'Administrator', sub: 'Same I/O as Level 0' },
    { x: 2025, y: 695, w: 230, h: 105, title: 'External Services', sub: 'OSM/Nominatim,\nSMTP, Tesseract OCR' },
  ];

  // 8 Processes (2 rows x 4 columns in center)
  const pw = 335, ph = 148;
  const px = [375, 765, 1155, 1545];
  const py = [185, 435];
  const procs = [
    { x: px[0], y: py[0], num: '1.0', title: 'Account & Identity Verification', sub: 'Registration, email/OTP auth, ID upload & OCR precheck' },
    { x: px[1], y: py[0], num: '2.0', title: 'Catalog, Credentials & Eligibility', sub: 'TESDA/PRC review, specific services & eligibility view' },
    { x: px[2], y: py[0], num: '3.0', title: 'Discovery, DSS & Geocoding', sub: 'Bacolod geofence, Haversine, Bayesian score & ranking' },
    { x: px[3], y: py[0], num: '4.0', title: 'Booking & Itemized Quotation', sub: 'Specific-service requests, itemized quotes & approvals' },

    { x: px[0], y: py[1], num: '5.0', title: 'Travel Auth, Live GPS & Arrival', sub: 'Dispatch approval, live GPS telemetry & arrival check' },
    { x: px[1], y: py[1], num: '6.0', title: 'Settlement, Cash & Cancellation', sub: 'Mutual completion, cash ack, cancellation & disputes' },
    { x: px[2], y: py[1], num: '7.0', title: 'Reviews, Chat & Notifications', sub: 'Verified ratings, booking chat & outbox email dispatch' },
    { x: px[3], y: py[1], num: '8.0', title: 'Admin Governance & Audit', sub: 'Explicit-only enforcement, KPIs & immutable audit log' },
  ];

  // 6 Open-Ended Data Stores (2 rows x 3 columns at bottom)
  const dw = 505, dh = 112;
  const dx = [375, 925, 1475];
  const dy = [880, 1035];
  const stores = [
    { x: dx[0], y: dy[0], id: 'D1', title: 'Users & Verifications', tables: 'users, worker_profiles, worker_verifications, worker_identity_prechecks (+events)' },
    { x: dx[1], y: dy[0], id: 'D2', title: 'Service Catalog & Eligibility', tables: 'categories, service_catalog, worker_specific_services, worker_certifications, eligibility VIEW' },
    { x: dx[2], y: dy[0], id: 'D3', title: 'Bookings & Quotations', tables: 'bookings, booking_requested_services, booking_quotations, quotation_items, status_history' },
    { x: dx[0], y: dy[1], id: 'D4', title: 'Travel & Locations', tables: 'booking_travel_authorizations, booking_arrival_requests, worker_locations' },
    { x: dx[1], y: dy[1], id: 'D5', title: 'Settlements, Cancellations & Incidents', tables: 'booking_settlements, payment_acks, cancellation_cases, accountability_incidents, complaints' },
    { x: dx[2], y: dy[1], id: 'D6', title: 'Messages, Notifications & Audit Logs', tables: 'messages, notifications, booking_notification_outbox, reviews, admin_audit_log, system_jobs' },
  ];

  // Connector Layer (drawn behind boxes)
  // Left External Entities -> Processes
  p.push(`<path d="M 275 245 L 375 245" fill="none" stroke="#1D4ED8" stroke-width="2.2" marker-start="url(#arr-orange)" marker-end="url(#arr-blue)"/>`);
  p.push(`<path d="M 275 275 C 330 275, 330 390, 1155 390 C 1220 390, 1270 360, 1320 333" fill="none" stroke="#1D4ED8" stroke-width="1.8" stroke-opacity="0.7" marker-start="url(#arr-orange)" marker-end="url(#arr-blue)"/>`);
  p.push(`<path d="M 275 290 C 310 290, 310 510, 375 510" fill="none" stroke="#1D4ED8" stroke-width="1.8" stroke-opacity="0.7" marker-start="url(#arr-orange)" marker-end="url(#arr-blue)"/>`);

  p.push(`<path d="M 275 725 C 325 725, 325 535, 375 535" fill="none" stroke="#0F766E" stroke-width="2.2" marker-start="url(#arr-orange)" marker-end="url(#arr-teal)"/>`);
  p.push(`<path d="M 275 755 C 340 755, 420 650, 930 650 C 930 610, 930 595, 930 583" fill="none" stroke="#0F766E" stroke-width="1.8" stroke-opacity="0.75" marker-start="url(#arr-orange)" marker-end="url(#arr-teal)"/>`);
  p.push(`<path d="M 160 695 C 160 620, 300 390, 765 390 C 830 390, 880 365, 910 333" fill="none" stroke="#0F766E" stroke-width="1.7" stroke-opacity="0.7" marker-end="url(#arr-teal)"/>`);

  // Right External Entities -> Processes
  p.push(`<path d="M 2025 255 C 1950 255, 1950 510, 1880 510" fill="none" stroke="#C2410C" stroke-width="2.2" marker-start="url(#arr-orange)" marker-end="url(#arr-blue)"/>`);
  p.push(`<path d="M 2025 235 C 1940 235, 1940 162, 930 162 L 930 185" fill="none" stroke="#C2410C" stroke-width="1.7" stroke-opacity="0.7" marker-end="url(#arr-blue)"/>`);

  p.push(`<path d="M 2025 725 C 1960 725, 1940 620, 1490 620 L 1490 583" fill="none" stroke="#6D28D9" stroke-width="2.1" marker-start="url(#arr-orange)" marker-end="url(#arr-purple)"/>`);
  p.push(`<path d="M 2025 755 C 1920 755, 1920 375, 1320 375 L 1320 333" fill="none" stroke="#6D28D9" stroke-width="1.7" stroke-opacity="0.7" marker-start="url(#arr-orange)" marker-end="url(#arr-purple)"/>`);
  p.push(`<path d="M 2025 780 C 1910 780, 1910 155, 540 155 L 540 185" fill="none" stroke="#6D28D9" stroke-width="1.6" stroke-opacity="0.65" marker-start="url(#arr-orange)" marker-end="url(#arr-purple)"/>`);

  // Horizontal process pipeline flows
  for (let i = 0; i < 3; i++) {
    p.push(`<line x1="${px[i] + pw}" y1="${py[0] + ph / 2}" x2="${px[i + 1]}" y2="${py[0] + ph / 2}" stroke="#334155" stroke-width="1.8" marker-end="url(#arr-slate)"/>`);
    p.push(`<line x1="${px[i] + pw}" y1="${py[1] + ph / 2}" x2="${px[i + 1]}" y2="${py[1] + ph / 2}" stroke="#334155" stroke-width="1.8" marker-end="url(#arr-slate)"/>`);
  }
  p.push(`<path d="M ${px[3] + pw / 2} ${py[0] + ph} L ${px[3] + pw / 2} 395 L ${px[0] + pw / 2} 395 L ${px[0] + pw / 2} ${py[1]}" fill="none" stroke="#334155" stroke-width="1.8" marker-end="url(#arr-slate)"/>`);

  // Process <-> Data Store vertical read/write arrows
  const pToD = [
    [0, 0], [1, 1], [2, 1], [3, 2],
    [4, 3], [5, 4], [6, 5], [7, 5], [7, 4],
  ];
  for (const [pi, di] of pToD) {
    const pr = procs[pi], st = stores[di];
    const x1 = pr.x + pw * (pi === 7 && di === 4 ? 0.35 : 0.5);
    const y1 = pr.y + ph;
    const x2 = st.x + dw * 0.5;
    const y2 = st.y;
    const midY = di < 3 ? 765 : 835;
    p.push(`<path d="M ${x1} ${y1} L ${x1} ${midY} L ${x2} ${midY} L ${x2} ${y2}" fill="none" stroke="#0F766E" stroke-width="1.6" stroke-opacity="0.72" marker-start="url(#arr-teal)" marker-end="url(#arr-teal)"/>`);
  }

  // Draw External Entities, Processes, and Data Stores on top
  for (const e of extBoxes) {
    p.push(`<rect x="${e.x}" y="${e.y}" width="${e.w}" height="${e.h}" rx="4" fill="#FFFFFF" stroke="#0F172A" stroke-width="2.2"/>`);
    p.push(`<text x="${e.x + e.w / 2}" y="${e.y + 34}" text-anchor="middle" font-family='"Segoe UI", Arial' font-size="18" font-weight="800" fill="#0F172A">${esc(e.title)}</text>`);
    p.push(textLinesSvg(e.x + e.w / 2, e.y + 58, e.sub.split('\n'), { size: 12.5, lineH: 17, color: '#475569', weight: 600, anchor: 'middle' }));
  }
  for (const pr of procs) p.push(dfdProcess(pr.x, pr.y, pw, ph, pr.num, pr.title, pr.sub));
  for (const st of stores) p.push(dfdDataStore(st.x, st.y, dw, dh, st.id, st.title, st.tables));

  // Balancing Verification Footer Banner
  p.push(`<rect x="45" y="1210" width="${W - 90}" height="220" rx="12" fill="#F8FAFC" stroke="#CBD5E1" stroke-width="1.4"/>`);
  p.push(`<text x="72" y="1244" font-family='"Segoe UI", Arial' font-size="16.5" font-weight="800" fill="#0F172A">Level 0 ↔ Level 1 Balancing Matrix (100% External Flow Parity)</text>`);
  p.push(`<line x1="72" y1="1256" x2="${W - 72}" y2="1256" stroke="#E2E8F0" stroke-width="1.2"/>`);
  const balLines = [
    '• Customer ↔ Processes 1.0, 3.0, 4.0, 5.0, 6.0, 7.0: Registration, specific-service bookings, quote approvals, travel/arrival checks, cash acks, reviews/disputes ↔ Recommendations, itemized quotes, GPS/ETA, receipts.',
    '• Skilled Worker ↔ Processes 1.0, 2.0, 4.0, 5.0, 6.0, 7.0: Profile/TESDA/PRC credentials, schedules, itemized quotes, live GPS, arrival/completion ↔ Booking requests, quote decisions, travel auths, settlement/rating alerts.',
    '• Administrator ↔ Processes 1.0, 2.0, 6.0, 8.0: Verification/credential approvals, specific-service authorizations, dispute/incident rulings, explicit enforcement ↔ OCR queues, pending cases, audit logs, KPIs.',
    '• External Services ↔ Processes 1.0, 3.0, 5.0, 7.0: Geocoding coordinates, OSM tiles, SMTP delivery status, extracted ID OCR text ↔ Address/route queries, outbox email payloads, uploaded ID image paths.',
  ];
  p.push(textLinesSvg(72, 1282, balLines, { size: 13.5, lineH: 24, color: '#334155', weight: 500 }));

  p.push(`<text x="72" y="1408" font-family='"Segoe UI", Arial' font-size="13" font-weight="700" fill="#0F766E">Data Stores D1–D6 map 1-to-1 to the 6 domain clusters of the 47-table + 1-view Physical ERD (Supplement_Complete_47_Table_ERD).</text>`);

  saveFigure('Figure_10_DFD_Level_1', W, H, p.join('\n'));
}

// Run all 9 figure generators
genFigure02Network();
genFigure03Database();
genFigure04Modules();
genFigure05Security();
genFigure06Integration();
genFigure07Deployment();
genFigure08UseCases();
genFigure09DfdLevel0();
genFigure10DfdLevel1();
console.log('ALL 9 FIGURES (FIGURES 02–10) GENERATED SUCCESSFULLY.');
