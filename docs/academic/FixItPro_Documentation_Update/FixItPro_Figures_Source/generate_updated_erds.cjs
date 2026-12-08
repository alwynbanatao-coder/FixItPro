/**
 * FixItPro — Publication-Grade ERD Generator (47 Base Tables + 1 SQL View, 89 FK Constraints)
 * Reads live-synced verified_schema.json and outputs:
 *   1. Supplement_Complete_47_Table_ERD.mmd / .svg / .png (300 DPI)
 *   2. Figure_11_Core_ERD.mmd / .svg / .png (300 DPI)
 */
'use strict';

const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');

const ROOT = __dirname;
const SCHEMA_PATH = path.join(ROOT, 'verified_schema.json');
const CHROME_PATH = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';

const schema = JSON.parse(fs.readFileSync(SCHEMA_PATH, 'utf8'));

// Baseline 31 tables (for subtle "+NEW" badge on the 16 added tables)
const BASELINE_31 = new Set([
  'account_deletion_requests', 'admin_audit_log', 'bookings', 'booking_arrival_requests',
  'booking_cancellation_cases', 'booking_cancellation_events', 'booking_cancellation_policies',
  'booking_notification_outbox', 'booking_payment_acknowledgments', 'booking_payment_events',
  'booking_policy_acknowledgments', 'booking_status_history', 'categories', 'complaints',
  'email_verifications', 'login_attempts', 'messages', 'notifications', 'password_resets',
  'portfolio_images', 'reviews', 'review_reports', 'system_jobs', 'users',
  'worker_certifications', 'worker_locations', 'worker_profiles', 'worker_schedule',
  'worker_services', 'worker_unavailable_dates', 'worker_verifications',
]);

// Index columns and FKs
const colsByTable = new Map();
for (const c of schema.columns) {
  if (!colsByTable.has(c.TABLE_NAME)) colsByTable.set(c.TABLE_NAME, []);
  colsByTable.get(c.TABLE_NAME).push(c);
}

const fksByTable = new Map();
const fkColSetByTable = new Map();
const compFkColSetByTable = new Map();
for (const fk of schema.foreign_key_constraints) {
  if (!fksByTable.has(fk.TABLE_NAME)) fksByTable.set(fk.TABLE_NAME, []);
  fksByTable.get(fk.TABLE_NAME).push(fk);
  if (!fkColSetByTable.has(fk.TABLE_NAME)) fkColSetByTable.set(fk.TABLE_NAME, new Set());
  if (!compFkColSetByTable.has(fk.TABLE_NAME)) compFkColSetByTable.set(fk.TABLE_NAME, new Set());
  for (const col of fk.COLUMNS) {
    fkColSetByTable.get(fk.TABLE_NAME).add(col);
    if (fk.COLUMNS.length > 1) compFkColSetByTable.get(fk.TABLE_NAME).add(col);
  }
}

function esc(s) {
  return String(s)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

// Determine cardinality: true if 1:1 (every FK column is part of PK or UNI and table PK matches FK)
function isOneToOne(fk) {
  const cols = colsByTable.get(fk.TABLE_NAME) || [];
  const pkCols = cols.filter((c) => c.COLUMN_KEY === 'PRI').map((c) => c.COLUMN_NAME);
  if (fk.COLUMNS.length === 1) {
    const colObj = cols.find((c) => c.COLUMN_NAME === fk.COLUMNS[0]);
    if (colObj && colObj.COLUMN_KEY === 'UNI') return true;
    if (pkCols.length === 1 && pkCols[0] === fk.COLUMNS[0]) return true;
  }
  return false;
}

// Draw crow's-foot markers at (x, y) pointing in unit direction (dx, dy) INTO the box
function crowsFootSvg(x, y, dx, dy, isMany, color, strokeW = 1.6) {
  // Perpendicular vector
  const px = -dy;
  const py = dx;
  const parts = [];
  if (isMany) {
    // Crow's foot (3 prongs) extending back from box edge (x,y) by 10px
    const bx = x - dx * 11;
    const by = y - dy * 11;
    const s = 5.5;
    parts.push(`<line x1="${bx.toFixed(1)}" y1="${by.toFixed(1)}" x2="${(x + px * s).toFixed(1)}" y2="${(y + py * s).toFixed(1)}" stroke="${color}" stroke-width="${strokeW}" stroke-linecap="round"/>`);
    parts.push(`<line x1="${bx.toFixed(1)}" y1="${by.toFixed(1)}" x2="${(x - px * s).toFixed(1)}" y2="${(y - py * s).toFixed(1)}" stroke="${color}" stroke-width="${strokeW}" stroke-linecap="round"/>`);
    parts.push(`<line x1="${bx.toFixed(1)}" y1="${by.toFixed(1)}" x2="${x.toFixed(1)}" y2="${y.toFixed(1)}" stroke="${color}" stroke-width="${strokeW}" stroke-linecap="round"/>`);
    // Small optional circle at -14px
    const ox = x - dx * 14.5;
    const oy = y - dy * 14.5;
    parts.push(`<circle cx="${ox.toFixed(1)}" cy="${oy.toFixed(1)}" r="3" fill="#FFFFFF" stroke="${color}" stroke-width="${strokeW}"/>`);
  } else {
    // One-and-only-one (double bar) at -5px and -10px from box edge
    for (const d of [5, 10]) {
      const bx = x - dx * d;
      const by = y - dy * d;
      parts.push(`<line x1="${(bx + px * 5).toFixed(1)}" y1="${(by + py * 5).toFixed(1)}" x2="${(bx - px * 5).toFixed(1)}" y2="${(by - py * 5).toFixed(1)}" stroke="${color}" stroke-width="${strokeW}" stroke-linecap="round"/>`);
    }
  }
  return parts.join('');
}

// Inject 300 DPI pHYs chunk into a PNG buffer
function setPngDpi(pngBuffer, dpi = 300) {
  const ppm = Math.round(dpi / 0.0254); // 11811 pixels per meter for 300 DPI
  // Build pHYs chunk (length=9, type="pHYs", data=9 bytes, crc=4 bytes)
  const chunkData = Buffer.alloc(13);
  chunkData.write('pHYs', 0, 4, 'ascii');
  chunkData.writeUInt32BE(ppm, 4);
  chunkData.writeUInt32BE(ppm, 8);
  chunkData.writeUInt8(1, 12); // unit = meter

  // CRC32 table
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

  // Insert immediately after IHDR chunk (offset 8 + 4 + 4 + 13 + 4 = 33)
  return Buffer.concat([pngBuffer.subarray(0, 33), physChunk, pngBuffer.subarray(33)]);
}

// Rasterize SVG to 300 DPI PNG via headless Chrome
function renderSvgToPng(svgPath, pngPath, width, height, scale = 2) {
  const htmlPath = svgPath.replace(/\.svg$/i, '.render.tmp.html');
  const svgContent = fs.readFileSync(svgPath, 'utf8');
  const htmlDoc = `<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
  * { margin: 0; padding: 0; box-sizing: border-box; }
  html, body { width: ${width}px; height: ${height}px; overflow: hidden; background: #FFFFFF; }
  svg { display: block; width: ${width}px; height: ${height}px; }
</style>
</head>
<body>${svgContent}</body>
</html>`;
  fs.writeFileSync(htmlPath, htmlDoc, 'utf8');
  const fileUrl = 'file:///' + htmlPath.replace(/\\/g, '/');
  try {
    execFileSync(CHROME_PATH, [
      '--headless=new',
      '--disable-gpu',
      '--no-sandbox',
      '--hide-scrollbars',
      `--window-size=${width},${height}`,
      `--force-device-scale-factor=${scale}`,
      '--default-background-color=ffffffff',
      `--screenshot=${pngPath}`,
      fileUrl,
    ], { stdio: 'pipe', timeout: 60000 });
  } finally {
    if (fs.existsSync(htmlPath)) fs.unlinkSync(htmlPath);
  }
  // Inject 300 DPI pHYs metadata
  const raw = fs.readFileSync(pngPath);
  fs.writeFileSync(pngPath, setPngDpi(raw, 300));
  const stat = fs.statSync(pngPath);
  console.log(`Rendered ${path.basename(pngPath)}: ${(stat.size / 1024).toFixed(1)} KB (${width * scale}x${height * scale}px @ 300 DPI)`);
}

// ============================================================================
// PART 1: COMPLETE 47-TABLE + 1-VIEW PHYSICAL ERD
// ============================================================================
function buildComplete47Mermaid() {
  const lines = [
    '%% Generated from verified_schema.json (live skilledworker_backupdb on MySQL port 3307).',
    `%% Verified snapshot: ${schema.summary.base_tables} base tables + ${schema.summary.views} SQL view (${schema.summary.total_objects} objects); ${schema.summary.foreign_key_constraints} FK constraints (${schema.summary.foreign_key_constraints - schema.summary.composite_foreign_key_constraints} single-column + ${schema.summary.composite_foreign_key_constraints} composite); ${schema.summary.foreign_key_column_rows} FK column rows.`,
    'erDiagram',
  ];

  for (const t of schema.tables) {
    lines.push(`    ${t} {`);
    const cols = colsByTable.get(t) || [];
    const fkSet = fkColSetByTable.get(t) || new Set();
    for (const c of cols) {
      const isPk = c.COLUMN_KEY === 'PRI';
      const isFk = fkSet.has(c.COLUMN_NAME);
      if (isPk || isFk) {
        const tag = isPk && isFk ? 'PK, FK' : (isPk ? 'PK' : 'FK');
        lines.push(`        ${c.DATA_TYPE} ${c.COLUMN_NAME} ${tag}`);
      }
    }
    lines.push('    }');
  }

  for (const fk of schema.foreign_key_constraints) {
    const oneToOne = isOneToOne(fk);
    const cols = colsByTable.get(fk.TABLE_NAME) || [];
    const nullable = fk.COLUMNS.some((cn) => {
      const co = cols.find((c) => c.COLUMN_NAME === cn);
      return co && co.IS_NULLABLE === 'YES';
    });
    const left = oneToOne ? '|o' : '}o';
    const right = nullable ? 'o|' : '||';
    const label = `${fk.CONSTRAINT_NAME} (${fk.COLUMNS.join(',')} -> ${fk.REFERENCED_COLUMNS.join(',')})`;
    lines.push(`    ${fk.TABLE_NAME} ${left}--${right} ${fk.REFERENCED_TABLE_NAME} : "${label}"`);
  }

  lines.push('    %% SQL View (1 derived read-only view; 0 base FK constraints)');
  lines.push('    worker_specific_service_eligibility {');
  lines.push('        int worker_id "VIEW_COL"');
  lines.push('        int service_id "VIEW_COL"');
  lines.push('        tinyint is_eligible "COMPUTED_VIEW_COL"');
  lines.push('    }');
  const viewDeps = [
    ['worker_specific_services', 'SQL VIEW reads approval window'],
    ['service_catalog', 'SQL VIEW checks active & qualification_class'],
    ['categories', 'SQL VIEW checks active category'],
    ['worker_profiles', 'SQL VIEW joins worker user_id'],
    ['users', 'SQL VIEW checks active & verified worker'],
    ['worker_specific_service_credentials', 'SQL VIEW EXISTS verified evidence'],
    ['worker_certifications', 'SQL VIEW EXISTS approved unexpired certs'],
  ];
  for (const [dep, lbl] of viewDeps) {
    lines.push(`    worker_specific_service_eligibility }o..|| ${dep} : "${lbl}"`);
  }

  const outPath = path.join(ROOT, 'Supplement_Complete_47_Table_ERD.mmd');
  fs.writeFileSync(outPath, lines.join('\n') + '\n', 'utf8');
  console.log(`Wrote ${path.basename(outPath)} (${lines.length} lines)`);
}

function buildComplete47Svg() {
  // 6 logical domain clusters (47 base tables + 1 SQL view = 48 objects)
  const DOMAINS = [
    {
      id: 'D1',
      title: '1. Identity, Accounts & Worker Verification',
      accent: '#1D4ED8',
      bg: '#EFF6FF',
      border: '#93C5FD',
      headerBg: '#1E40AF',
      cols: 2,
      x: 40, y: 155, w: 960, h: 780,
      tables: [
        'users', 'worker_profiles',
        'email_verifications', 'worker_verifications',
        'password_resets', 'worker_identity_prechecks',
        'login_attempts', 'worker_identity_precheck_events',
        'account_deletion_requests', 'customer_declarations',
      ],
    },
    {
      id: 'D2',
      title: '2. Service Catalog, Credentials & Eligibility',
      accent: '#0F766E',
      bg: '#F0FDFA',
      border: '#5EEAD4',
      headerBg: '#115E59',
      cols: 2,
      x: 1040, y: 155, w: 1020, h: 780,
      tables: [
        'categories', 'service_catalog',
        'worker_services', 'worker_specific_services',
        'worker_certifications', 'worker_specific_service_credentials',
        'portfolio_images', 'worker_specific_service_eligibility',
        'worker_schedule', 'worker_schedule_exceptions',
        'worker_unavailable_dates',
      ],
    },
    {
      id: 'D3',
      title: '3. Core Bookings & Three-Stage Quotations',
      accent: '#C2410C',
      bg: '#FFF7ED',
      border: '#FDBA74',
      headerBg: '#C2410C',
      cols: 2,
      x: 2100, y: 155, w: 1060, h: 780,
      tables: [
        'bookings', 'booking_quotations',
        'booking_requested_services', 'booking_quotation_items',
        'booking_scheduling_preferences', 'booking_quotation_services',
        'booking_status_history',
      ],
    },
    {
      id: 'D4',
      title: '4. Live Travel & Arrival Verification',
      accent: '#0369A1',
      bg: '#F0F9FF',
      border: '#7DD3FC',
      headerBg: '#075985',
      cols: 1,
      x: 40, y: 975, w: 540, h: 660,
      tables: [
        'booking_travel_authorizations',
        'booking_arrival_requests',
        'worker_locations',
      ],
    },
    {
      id: 'D5',
      title: '5. Settlement, Cash Payment, Cancellation & Accountability',
      accent: '#B45309',
      bg: '#FFFBEB',
      border: '#FCD34D',
      headerBg: '#92400E',
      cols: 3,
      x: 620, y: 975, w: 1480, h: 660,
      tables: [
        'booking_settlements', 'booking_payment_acknowledgments', 'booking_payment_events',
        'booking_cancellation_policies', 'booking_policy_acknowledgments', 'booking_cancellation_cases',
        'booking_cancellation_events', 'booking_accountability_incidents', 'complaints',
      ],
    },
    {
      id: 'D6',
      title: '6. Reviews, Messaging, Notifications & Admin Governance',
      accent: '#6D28D9',
      bg: '#F5F3FF',
      border: '#C4B5FD',
      headerBg: '#5B21B6',
      cols: 2,
      x: 2140, y: 975, w: 1020, h: 660,
      tables: [
        'reviews', 'review_reports',
        'messages', 'notifications',
        'booking_notification_outbox', 'admin_audit_log',
        'system_jobs', 'schema_migrations',
      ],
    },
  ];

  // Verify all 47 tables + 1 view accounted for
  const placed = new Set();
  for (const d of DOMAINS) for (const t of d.tables) placed.add(t);
  for (const t of [...schema.tables, ...schema.views]) {
    if (!placed.has(t)) throw new Error(`Missing table/view in Complete ERD layout: ${t}`);
  }

  const W = 3200;
  const H = 1730;
  const boxes = new Map(); // name -> { x, y, w, h, domain }

  // Build rows for each table card
  function getCardRows(tName) {
    if (tName === 'worker_specific_service_eligibility') {
      return [
        { badge: 'VIEW', text: 'worker_id (int)', meta: 'worker_specific_services' },
        { badge: 'VIEW', text: 'service_id (int)', meta: 'service_catalog' },
        { badge: 'CALC', text: 'is_eligible (tinyint)', meta: '7-table eligibility rule' },
      ];
    }
    const cols = colsByTable.get(tName) || [];
    const fkList = fksByTable.get(tName) || [];
    const compSet = compFkColSetByTable.get(tName) || new Set();
    const fkTargetByCol = new Map();
    for (const fk of fkList) {
      for (const col of fk.COLUMNS) {
        if (!fkTargetByCol.has(col)) fkTargetByCol.set(col, fk.REFERENCED_TABLE_NAME);
      }
    }
    const rows = [];
    for (const c of cols) {
      const isPk = c.COLUMN_KEY === 'PRI';
      const isFk = fkTargetByCol.has(c.COLUMN_NAME);
      if (isPk || isFk) {
        const badge = isPk && isFk ? 'PK/FK' : (isPk ? 'PK' : (compSet.has(c.COLUMN_NAME) ? 'CFK' : 'FK'));
        const meta = isFk ? `-> ${fkTargetByCol.get(c.COLUMN_NAME)}` : c.DATA_TYPE;
        rows.push({ badge, text: c.COLUMN_NAME, meta, isComp: compSet.has(c.COLUMN_NAME) });
      }
    }
    return rows;
  }

  // Compute card positions inside each domain (compact, evenly spaced, zero overlap)
  for (const d of DOMAINS) {
    const padX = 22;
    const padTop = 58;
    const padBot = 20;
    const gapX = 24;
    const gapY = 18;
    const colW = (d.w - padX * 2 - gapX * (d.cols - 1)) / d.cols;
    const colY = new Array(d.cols).fill(d.y + padTop);

    for (let idx = 0; idx < d.tables.length; idx++) {
      const tName = d.tables[idx];
      const rows = getCardRows(tName);
      const rowH = 19;
      const cardH = Math.max(76, 36 + rows.length * rowH + 10);
      // Place in shortest column to balance heights cleanly
      let colIdx = idx % d.cols;
      if (d.cols > 1) {
        let minCol = 0;
        for (let c = 1; c < d.cols; c++) if (colY[c] < colY[minCol]) minCol = c;
        colIdx = minCol;
      }
      const x = d.x + padX + colIdx * (colW + gapX);
      const y = colY[colIdx];
      colY[colIdx] = y + cardH + gapY;
      boxes.set(tName, { x, y, w: colW, h: cardH, domain: d, rows });
    }
    // Check overflow
    const maxY = Math.max(...colY);
    if (maxY > d.y + d.h - padBot + 20) {
      throw new Error(`Domain ${d.id} overflowed vertically: ${maxY} > ${d.y + d.h}`);
    }
  }

  const svg = [];
  svg.push(`<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="${H}" viewBox="0 0 ${W} ${H}">`);
  svg.push(`<defs>
    <style>
      .title { font-family: "Segoe UI", Arial, sans-serif; font-weight: 800; fill: #0F172A; }
      .sub { font-family: "Segoe UI", Arial, sans-serif; font-weight: 500; fill: #475569; }
      .dom-title { font-family: "Segoe UI", Arial, sans-serif; font-weight: 700; font-size: 17px; fill: #FFFFFF; }
      .tbl-name { font-family: "Segoe UI", Arial, sans-serif; font-weight: 700; font-size: 13.5px; fill: #0F172A; }
      .tbl-meta { font-family: "Consolas", "Courier New", monospace; font-size: 11px; fill: #64748B; }
      .col-name { font-family: "Consolas", "Courier New", monospace; font-size: 11.5px; fill: #1E293B; }
      .col-ref { font-family: "Consolas", "Courier New", monospace; font-size: 10.5px; fill: #64748B; }
      .badge-txt { font-family: "Segoe UI", Arial, sans-serif; font-weight: 700; font-size: 9.5px; }
      .legend-txt { font-family: "Segoe UI", Arial, sans-serif; font-size: 13px; fill: #334155; }
    </style>
  </defs>`);

  // Background
  svg.push(`<rect width="${W}" height="${H}" fill="#FFFFFF"/>`);

  // Header Banner
  svg.push(`<rect x="40" y="24" width="${W - 80}" height="108" rx="14" fill="#F8FAFC" stroke="#CBD5E1" stroke-width="1.5"/>`);
  svg.push(`<rect x="40" y="24" width="10" height="108" rx="4" fill="#EA580C"/>`);
  svg.push(`<text x="72" y="64" class="title" font-size="30">FixItPro — Complete Physical Entity-Relationship Diagram (47 Base Tables + 1 SQL View)</text>`);
  svg.push(`<text x="72" y="94" class="sub" font-size="16">Verified live schema (skilledworker_backupdb, MariaDB/MySQL port 3307) · 89 Foreign-Key Constraints (79 Single-Column + 10 Composite) · 101 FK Column Mappings</text>`);

  // Inline legend in top-right of header
  const lx = 2120;
  svg.push(`<rect x="${lx}" y="42" width="38" height="18" rx="4" fill="#FEF3C7" stroke="#D97706"/><text x="${lx + 19}" y="55" text-anchor="middle" class="badge-txt" fill="#92400E">PK</text>`);
  svg.push(`<text x="${lx + 46}" y="55" class="legend-txt">Primary Key</text>`);
  svg.push(`<rect x="${lx + 145}" y="42" width="38" height="18" rx="4" fill="#DBEAFE" stroke="#2563EB"/><text x="${lx + 164}" y="55" text-anchor="middle" class="badge-txt" fill="#1E40AF">FK</text>`);
  svg.push(`<text x="${lx + 191}" y="55" class="legend-txt">Foreign Key</text>`);
  svg.push(`<rect x="${lx + 290}" y="42" width="44" height="18" rx="4" fill="#FFEDD5" stroke="#EA580C"/><text x="${lx + 312}" y="55" text-anchor="middle" class="badge-txt" fill="#C2410C">CFK</text>`);
  svg.push(`<text x="${lx + 342}" y="55" class="legend-txt">Composite FK (10)</text>`);
  svg.push(`<rect x="${lx + 475}" y="42" width="48" height="18" rx="9" fill="#DCFCE7" stroke="#16A34A"/><text x="${lx + 499}" y="55" text-anchor="middle" class="badge-txt" fill="#166534">+NEW</text>`);
  svg.push(`<text x="${lx + 531}" y="55" class="legend-txt">Added since 31-table baseline (+16)</text>`);
  svg.push(`<rect x="${lx + 775}" y="42" width="60" height="18" rx="4" fill="#CCFBF1" stroke="#0F766E" stroke-dasharray="4,2"/><text x="${lx + 805}" y="55" text-anchor="middle" class="badge-txt" fill="#115E59">VIEW</text>`);
  svg.push(`<text x="${lx + 843}" y="55" class="legend-txt">Derived SQL View (1)</text>`);

  // Second row of legend: connector styles
  svg.push(`<line x1="${lx}" y1="96" x2="${lx + 54}" y2="96" stroke="#334155" stroke-width="2"/>`);
  svg.push(crowsFootSvg(lx + 54, 96, 1, 0, true, '#334155', 1.5));
  svg.push(`<text x="${lx + 66}" y="100" class="legend-txt">1:N FK (Intra-Domain)</text>`);

  svg.push(`<line x1="${lx + 225}" y1="96" x2="${lx + 279}" y2="96" stroke="#EA580C" stroke-width="2.4"/>`);
  svg.push(crowsFootSvg(lx + 279, 96, 1, 0, true, '#EA580C', 1.8));
  svg.push(`<text x="${lx + 291}" y="100" class="legend-txt">Composite FK (10)</text>`);

  svg.push(`<line x1="${lx + 435}" y1="96" x2="${lx + 489}" y2="96" stroke="#64748B" stroke-width="1.3" stroke-opacity="0.55"/>`);
  svg.push(`<text x="${lx + 499}" y="100" class="legend-txt">Cross-Domain FK</text>`);

  svg.push(`<line x1="${lx + 635}" y1="96" x2="${lx + 689}" y2="96" stroke="#0F766E" stroke-width="2" stroke-dasharray="6,4"/>`);
  svg.push(`<text x="${lx + 699}" y="100" class="legend-txt">SQL VIEW Source Dependency (7 tables)</text>`);

  // Layer 1: Domain Region Containers
  for (const d of DOMAINS) {
    const cntBase = d.tables.filter((t) => t !== 'worker_specific_service_eligibility').length;
    const hasView = d.tables.includes('worker_specific_service_eligibility');
    const countLabel = hasView ? `${cntBase} tables + 1 view` : `${cntBase} tables`;
    svg.push(`<rect x="${d.x}" y="${d.y}" width="${d.w}" height="${d.h}" rx="14" fill="${d.bg}" stroke="${d.border}" stroke-width="1.8"/>`);
    svg.push(`<path d="M ${d.x} ${d.y + 14} Q ${d.x} ${d.y} ${d.x + 14} ${d.y} L ${d.x + d.w - 14} ${d.y} Q ${d.x + d.w} ${d.y} ${d.x + d.w} ${d.y + 14} L ${d.x + d.w} ${d.y + 42} L ${d.x} ${d.y + 42} Z" fill="${d.headerBg}"/>`);
    svg.push(`<text x="${d.x + 18}" y="${d.y + 27}" class="dom-title">${esc(d.title)}</text>`);
    svg.push(`<rect x="${d.x + d.w - 148}" y="${d.y + 9}" width="132" height="24" rx="12" fill="#FFFFFF" fill-opacity="0.18"/>`);
    svg.push(`<text x="${d.x + d.w - 82}" y="${d.y + 25}" text-anchor="middle" font-family="Segoe UI, Arial" font-size="12" font-weight="700" fill="#FFFFFF">${countLabel}</text>`);
  }

  // Layer 2: Cross-domain FK lines (drawn BEHIND table cards so text is 100% readable!)
  svg.push('<g id="cross-domain-fks">');
  const intraFks = [];
  let crossIdx = 0;
  for (const fk of schema.foreign_key_constraints) {
    const child = boxes.get(fk.TABLE_NAME);
    const parent = boxes.get(fk.REFERENCED_TABLE_NAME);
    if (!child || !parent) continue;
    const isComposite = fk.COLUMNS.length > 1;
    if (child.domain.id === parent.domain.id) {
      intraFks.push(fk);
      continue;
    }
    crossIdx++;
    const color = isComposite ? '#EA580C' : child.domain.accent;
    const opacity = isComposite ? 0.65 : 0.24;
    const sw = isComposite ? 2.0 : 1.25;
    // Route smoothly through center-edge anchors with gentle curve offset to avoid overlapping paths
    const cx1 = child.x + child.w / 2;
    const cy1 = child.y + child.h / 2;
    const cx2 = parent.x + parent.w / 2;
    const cy2 = parent.y + parent.h / 2;
    const midY = (cy1 + cy2) / 2 + ((crossIdx % 7) - 3) * 14;
    const midX = (cx1 + cx2) / 2 + ((crossIdx % 5) - 2) * 18;
    svg.push(`<path d="M ${cx1.toFixed(1)} ${cy1.toFixed(1)} Q ${midX.toFixed(1)} ${midY.toFixed(1)} ${cx2.toFixed(1)} ${cy2.toFixed(1)}" fill="none" stroke="${color}" stroke-width="${sw}" stroke-opacity="${opacity}"/>`);
  }
  // SQL VIEW 7 source table dashed dependencies (drawn behind cards so table text stays 100% unobstructed)
  const viewBox = boxes.get('worker_specific_service_eligibility');
  const viewTargets = [
    'worker_specific_services', 'service_catalog', 'categories',
    'worker_specific_service_credentials', 'worker_certifications',
    'worker_profiles', 'users',
  ];
  for (let i = 0; i < viewTargets.length; i++) {
    const tgt = boxes.get(viewTargets[i]);
    if (!tgt) continue;
    const vx = viewBox.x;
    const vy = viewBox.y + 18 + i * 9;
    const tx = tgt.x + tgt.w;
    const ty = tgt.y + tgt.h * 0.5;
    const mx = (vx + tx) / 2;
    svg.push(`<path d="M ${vx} ${vy} C ${mx} ${vy}, ${mx} ${ty}, ${tx} ${ty}" fill="none" stroke="#0F766E" stroke-width="1.8" stroke-dasharray="6,4" stroke-opacity="0.72"/>`);
  }
  svg.push('</g>');

  // Layer 3: Table Cards (and SQL View Card)
  svg.push('<g id="table-cards">');
  for (const [tName, b] of boxes.entries()) {
    const isView = tName === 'worker_specific_service_eligibility';
    const isNew = !isView && !BASELINE_31.has(tName);
    const totalCols = isView ? 3 : (colsByTable.get(tName) || []).length;
    const fkCount = isView ? 0 : (fksByTable.get(tName) || []).length;

    if (isView) {
      svg.push(`<rect x="${b.x}" y="${b.y}" width="${b.w}" height="${b.h}" rx="10" fill="#F0FDFA" stroke="#0F766E" stroke-width="2.4" stroke-dasharray="7,4"/>`);
      svg.push(`<rect x="${b.x + 1}" y="${b.y + 1}" width="${b.w - 2}" height="30" rx="9" fill="#CCFBF1"/>`);
      svg.push(`<text x="${b.x + 12}" y="${b.y + 21}" class="tbl-name" fill="#115E59">${esc(tName)}</text>`);
      svg.push(`<rect x="${b.x + b.w - 76}" y="${b.y + 6}" width="66" height="18" rx="9" fill="#0F766E"/>`);
      svg.push(`<text x="${b.x + b.w - 43}" y="${b.y + 19}" text-anchor="middle" class="badge-txt" fill="#FFFFFF">SQL VIEW</text>`);
    } else {
      const cardBorder = tName === 'bookings' ? '#EA580C' : '#CBD5E1';
      const cardSW = tName === 'bookings' ? 2.4 : 1.3;
      const hdrFill = tName === 'bookings' ? '#FFEDD5' : '#F8FAFC';
      svg.push(`<rect x="${b.x}" y="${b.y}" width="${b.w}" height="${b.h}" rx="9" fill="#FFFFFF" stroke="${cardBorder}" stroke-width="${cardSW}"/>`);
      svg.push(`<path d="M ${b.x + 1} ${b.y + 9} Q ${b.x + 1} ${b.y + 1} ${b.x + 9} ${b.y + 1} L ${b.x + b.w - 9} ${b.y + 1} Q ${b.x + b.w - 1} ${b.y + 1} ${b.x + b.w - 1} ${b.y + 9} L ${b.x + b.w - 1} ${b.y + 30} L ${b.x + 1} ${b.y + 30} Z" fill="${hdrFill}"/>`);
      svg.push(`<line x1="${b.x}" y1="${b.y + 30}" x2="${b.x + b.w}" y2="${b.y + 30}" stroke="#E2E8F0" stroke-width="1"/>`);
      svg.push(`<text x="${b.x + 11}" y="${b.y + 20}" class="tbl-name">${esc(tName)}</text>`);

      // Right-aligned metadata + optional +NEW pill
      let rightEdge = b.x + b.w - 10;
      if (isNew) {
        svg.push(`<rect x="${rightEdge - 42}" y="${b.y + 6}" width="42" height="17" rx="8.5" fill="#DCFCE7" stroke="#16A34A" stroke-width="0.9"/>`);
        svg.push(`<text x="${rightEdge - 21}" y="${b.y + 18}" text-anchor="middle" class="badge-txt" fill="#166534">+NEW</text>`);
        rightEdge -= 48;
      }
      svg.push(`<text x="${rightEdge}" y="${b.y + 19}" text-anchor="end" class="tbl-meta">${totalCols}c · ${fkCount}fk</text>`);
    }

    // Column rows
    let ry = b.y + 47;
    for (const r of b.rows) {
      let fill = '#F1F5F9', stroke = '#94A3B8', fg = '#334155';
      if (r.badge === 'PK') { fill = '#FEF3C7'; stroke = '#D97706'; fg = '#92400E'; }
      else if (r.badge === 'PK/FK') { fill = '#FEF3C7'; stroke = '#EA580C'; fg = '#9A3412'; }
      else if (r.badge === 'CFK') { fill = '#FFEDD5'; stroke = '#EA580C'; fg = '#C2410C'; }
      else if (r.badge === 'FK') { fill = '#DBEAFE'; stroke = '#2563EB'; fg = '#1E40AF'; }
      else if (r.badge === 'VIEW' || r.badge === 'CALC') { fill = '#CCFBF1'; stroke = '#0F766E'; fg = '#115E59'; }

      svg.push(`<rect x="${b.x + 10}" y="${ry - 11}" width="38" height="14.5" rx="3.5" fill="${fill}" stroke="${stroke}" stroke-width="0.8"/>`);
      svg.push(`<text x="${b.x + 29}" y="${ry - 0.5}" text-anchor="middle" class="badge-txt" fill="${fg}">${r.badge}</text>`);
      svg.push(`<text x="${b.x + 54}" y="${ry}" class="col-name">${esc(r.text)}</text>`);
      svg.push(`<text x="${b.x + b.w - 10}" y="${ry}" text-anchor="end" class="col-ref">${esc(r.meta)}</text>`);
      ry += 19;
    }
  }
  svg.push('</g>');

  // Layer 4: Intra-domain FK connectors + SQL VIEW 7-table dashed dependencies (drawn neatly on top of borders)
  svg.push('<g id="intra-domain-fks">');
  for (let i = 0; i < intraFks.length; i++) {
    const fk = intraFks[i];
    const child = boxes.get(fk.TABLE_NAME);
    const parent = boxes.get(fk.REFERENCED_TABLE_NAME);
    const isComposite = fk.COLUMNS.length > 1;
    const color = isComposite ? '#EA580C' : child.domain.accent;
    const sw = isComposite ? 2.2 : 1.5;

    if (fk.TABLE_NAME === fk.REFERENCED_TABLE_NAME) {
      // Self-referencing FK (booking_quotations.supersedes_quotation_id)
      const sx = child.x + child.w;
      const sy1 = child.y + 42;
      const sy2 = child.y + 68;
      svg.push(`<path d="M ${sx} ${sy1} C ${sx + 28} ${sy1}, ${sx + 28} ${sy2}, ${sx} ${sy2}" fill="none" stroke="${color}" stroke-width="${sw}"/>`);
      svg.push(crowsFootSvg(sx, sy2, -1, 0, true, color, sw));
      continue;
    }

    // Choose nearest horizontal/vertical edge pair
    const sameCol = Math.abs(child.x - parent.x) < 10;
    let x1, y1, x2, y2, dx1, dy1, dx2, dy2;
    if (sameCol) {
      // Connect via right edge gutter
      const off = 14 + (i % 4) * 5;
      x1 = child.x + child.w;
      y1 = child.y + child.h * 0.5;
      x2 = parent.x + parent.w;
      y2 = parent.y + parent.h * 0.5;
      dx1 = -1; dy1 = 0; dx2 = -1; dy2 = 0;
      const gx = Math.max(x1, x2) + off;
      svg.push(`<path d="M ${x1} ${y1} L ${gx} ${y1} L ${gx} ${y2} L ${x2} ${y2}" fill="none" stroke="${color}" stroke-width="${sw}" stroke-opacity="0.85"/>`);
    } else if (child.x > parent.x) {
      x1 = child.x;
      y1 = child.y + child.h * 0.5;
      x2 = parent.x + parent.w;
      y2 = parent.y + parent.h * 0.5;
      dx1 = 1; dy1 = 0; dx2 = -1; dy2 = 0;
      const mx = (x1 + x2) / 2;
      svg.push(`<path d="M ${x1} ${y1} C ${mx} ${y1}, ${mx} ${y2}, ${x2} ${y2}" fill="none" stroke="${color}" stroke-width="${sw}" stroke-opacity="0.85"/>`);
    } else {
      x1 = child.x + child.w;
      y1 = child.y + child.h * 0.5;
      x2 = parent.x;
      y2 = parent.y + parent.h * 0.5;
      dx1 = -1; dy1 = 0; dx2 = 1; dy2 = 0;
      const mx = (x1 + x2) / 2;
      svg.push(`<path d="M ${x1} ${y1} C ${mx} ${y1}, ${mx} ${y2}, ${x2} ${y2}" fill="none" stroke="${color}" stroke-width="${sw}" stroke-opacity="0.85"/>`);
    }
    svg.push(crowsFootSvg(x1, y1, dx1, dy1, !isOneToOne(fk), color, sw));
    svg.push(crowsFootSvg(x2, y2, dx2, dy2, false, color, sw));
  }
  svg.push('</g>');

  // Footer Summary Bar
  svg.push(`<rect x="40" y="${H - 72}" width="${W - 80}" height="48" rx="10" fill="#F8FAFC" stroke="#CBD5E1" stroke-width="1.2"/>`);
  svg.push(`<text x="64" y="${H - 42}" class="sub" font-size="14">Composite Foreign Keys (10, orange): bookings.fk_3a_accepted_quote · booking_quotations.fk_3a_quote_owner (4-col) · booking_quotation_items (2) · booking_quotation_services · booking_requested_services · booking_settlements · booking_travel_authorizations · worker_specific_service_credentials (2)</text>`);
  svg.push(`<text x="${W - 64}" y="${H - 42}" text-anchor="end" class="sub" font-size="14" font-weight="700">FixItPro Live Schema Audit · 48 Objects · 89 FKs</text>`);

  svg.push('</svg>');

  const svgPath = path.join(ROOT, 'Supplement_Complete_47_Table_ERD.svg');
  const pngPath = path.join(ROOT, 'Supplement_Complete_47_Table_ERD.png');
  fs.writeFileSync(svgPath, svg.join('\n'), 'utf8');
  console.log(`Wrote ${path.basename(svgPath)} (${(fs.statSync(svgPath).size / 1024).toFixed(1)} KB)`);
  renderSvgToPng(svgPath, pngPath, W, H, 2);
}

// ============================================================================
// PART 2: CORE DOMAIN ERD (13 PRIMARY TABLES — FIGURE 11)
// ============================================================================
const CORE_TABLES = [
  'users', 'worker_profiles', 'categories', 'service_catalog',
  'worker_specific_services', 'bookings', 'booking_quotations', 'booking_travel_authorizations',
  'booking_settlements', 'reviews', 'complaints', 'messages', 'notifications',
];

const CORE_DOMAIN_STYLE = {
  users: { accent: '#1D4ED8', hdr: '#DBEAFE', tag: 'Identity' },
  worker_profiles: { accent: '#1D4ED8', hdr: '#DBEAFE', tag: 'Identity' },
  categories: { accent: '#0F766E', hdr: '#CCFBF1', tag: 'Catalog' },
  service_catalog: { accent: '#0F766E', hdr: '#CCFBF1', tag: 'Catalog' },
  worker_specific_services: { accent: '#0F766E', hdr: '#CCFBF1', tag: 'Eligibility' },
  bookings: { accent: '#EA580C', hdr: '#FFEDD5', tag: 'Core Hub' },
  booking_quotations: { accent: '#C2410C', hdr: '#FFEDD5', tag: 'Quotation' },
  booking_travel_authorizations: { accent: '#0369A1', hdr: '#E0F2FE', tag: 'Dispatch' },
  booking_settlements: { accent: '#B45309', hdr: '#FEF3C7', tag: 'Settlement' },
  reviews: { accent: '#6D28D9', hdr: '#EDE9FE', tag: 'Feedback' },
  complaints: { accent: '#B91C1C', hdr: '#FEE2E2', tag: 'Disputes' },
  messages: { accent: '#6D28D9', hdr: '#EDE9FE', tag: 'Comms' },
  notifications: { accent: '#6D28D9', hdr: '#EDE9FE', tag: 'Comms' },
};

// Curated key non-key attributes to display in Figure 11 for clear manuscript readability
const CORE_EXTRA_COLS = {
  users: ['email', 'role', 'full_name', 'is_active', 'is_verified'],
  worker_profiles: ['bio', 'service_radius_km', 'verification_status', 'average_rating'],
  categories: ['name', 'slug', 'is_active'],
  service_catalog: ['name', 'qualification_class', 'base_price_min', 'base_price_max', 'is_active'],
  worker_specific_services: ['approval_status', 'custom_price', 'approval_valid_until'],
  bookings: ['booking_model', 'status', 'scheduled_date', 'total_amount'],
  booking_quotations: ['quotation_status', 'total_quoted_amount', 'revision_number', 'valid_until'],
  booking_travel_authorizations: ['authorization_status', 'distance_km', 'eta_minutes', 'arrived_at'],
  booking_settlements: ['settlement_status', 'final_amount', 'customer_confirmed_at', 'worker_confirmed_at'],
  reviews: ['rating', 'comment', 'status', 'created_at'],
  complaints: ['category', 'status', 'severity', 'resolved_at'],
  messages: ['message', 'is_read', 'created_at'],
  notifications: ['type', 'title', 'is_read', 'created_at'],
};

function buildCore13Mermaid() {
  const coreSet = new Set(CORE_TABLES);
  const lines = [
    '%% Figure 11 — FixItPro Core Domain Entity-Relationship Diagram (13 Primary Tables)',
    '%% Extracted from live skilledworker_backupdb (47 base tables + 1 SQL view; 89 total FK constraints).',
    'erDiagram',
  ];
  for (const t of CORE_TABLES) {
    lines.push(`    ${t} {`);
    const cols = colsByTable.get(t) || [];
    const fkSet = fkColSetByTable.get(t) || new Set();
    const extras = new Set(CORE_EXTRA_COLS[t] || []);
    for (const c of cols) {
      const isPk = c.COLUMN_KEY === 'PRI';
      const isFk = fkSet.has(c.COLUMN_NAME);
      if (isPk || isFk || extras.has(c.COLUMN_NAME)) {
        const tag = isPk && isFk ? ' PK, FK' : (isPk ? ' PK' : (isFk ? ' FK' : ''));
        lines.push(`        ${c.DATA_TYPE} ${c.COLUMN_NAME}${tag}`);
      }
    }
    lines.push('    }');
  }
  for (const fk of schema.foreign_key_constraints) {
    if (!coreSet.has(fk.TABLE_NAME) || !coreSet.has(fk.REFERENCED_TABLE_NAME)) continue;
    const oneToOne = isOneToOne(fk);
    const left = oneToOne ? '|o' : '}o';
    lines.push(`    ${fk.TABLE_NAME} ${left}--|| ${fk.REFERENCED_TABLE_NAME} : "${fk.COLUMNS.join(',')}"`);
  }
  const outPath = path.join(ROOT, 'Figure_11_Core_ERD.mmd');
  fs.writeFileSync(outPath, lines.join('\n') + '\n', 'utf8');
  console.log(`Wrote ${path.basename(outPath)} (${lines.length} lines)`);
}

function buildCore13Svg() {
  const coreSet = new Set(CORE_TABLES);
  const W = 2280;
  const H = 1600;

  // Hand-tuned 4x4 grid with generous horizontal (110px) and vertical (85px) gutters for zero label collisions
  const cardW = 450;
  const xCols = [65, 625, 1185, 1745];
  const yRows = [165, 520, 910, 1275];

  const pos = {
    users:                         { x: xCols[0], y: yRows[0] },
    worker_profiles:               { x: xCols[1], y: yRows[0] },
    categories:                    { x: xCols[2], y: yRows[0] },
    service_catalog:               { x: xCols[3], y: yRows[0] },

    worker_specific_services:      { x: xCols[3], y: yRows[1] },
    bookings:                      { x: xCols[0], y: yRows[1] },
    booking_quotations:            { x: xCols[1], y: yRows[1] },
    booking_travel_authorizations: { x: xCols[2], y: yRows[1] },

    booking_settlements:           { x: xCols[1], y: yRows[2] },
    reviews:                       { x: xCols[0], y: yRows[2] },
    complaints:                    { x: xCols[2], y: yRows[2] },
    messages:                      { x: xCols[3], y: yRows[2] },

    notifications:                 { x: xCols[0], y: yRows[3] },
  };

  // Build rows for each core table
  const boxes = new Map();
  for (const tName of CORE_TABLES) {
    const cols = colsByTable.get(tName) || [];
    const fkList = (fksByTable.get(tName) || []).filter((f) => coreSet.has(f.REFERENCED_TABLE_NAME));
    const fkColSet = new Set();
    const compSet = new Set();
    for (const f of fkList) {
      for (const col of f.COLUMNS) {
        fkColSet.add(col);
        if (f.COLUMNS.length > 1) compSet.add(col);
      }
    }
    const extras = new Set(CORE_EXTRA_COLS[tName] || []);
    const rows = [];
    for (const c of cols) {
      const isPk = c.COLUMN_KEY === 'PRI';
      const isFk = fkColSet.has(c.COLUMN_NAME);
      if (isPk || isFk || extras.has(c.COLUMN_NAME)) {
        const badge = isPk && isFk ? 'PK/FK' : (isPk ? 'PK' : (compSet.has(c.COLUMN_NAME) ? 'CFK' : (isFk ? 'FK' : '')));
        rows.push({ badge, name: c.COLUMN_NAME, type: c.DATA_TYPE });
      }
    }
    const maxShow = 10;
    const shown = rows.slice(0, maxShow);
    const cardH = 44 + shown.length * 23 + 12;
    boxes.set(tName, { x: pos[tName].x, y: pos[tName].y, w: cardW, h: cardH, rows: shown, totalCols: cols.length });
  }

  const svg = [];
  svg.push(`<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="${H}" viewBox="0 0 ${W} ${H}">`);
  svg.push(`<defs>
    <style>
      .title { font-family: "Segoe UI", Arial, sans-serif; font-weight: 800; fill: #0F172A; }
      .sub { font-family: "Segoe UI", Arial, sans-serif; font-weight: 500; fill: #475569; }
      .tbl-name { font-family: "Segoe UI", Arial, sans-serif; font-weight: 700; font-size: 16px; fill: #0F172A; }
      .tbl-tag { font-family: "Segoe UI", Arial, sans-serif; font-weight: 700; font-size: 11px; }
      .col-name { font-family: "Consolas", "Courier New", monospace; font-size: 13px; fill: #0F172A; }
      .col-type { font-family: "Consolas", "Courier New", monospace; font-size: 12px; fill: #64748B; }
      .badge-txt { font-family: "Segoe UI", Arial, sans-serif; font-weight: 700; font-size: 10px; }
      .rel-lbl { font-family: "Segoe UI", Arial, sans-serif; font-weight: 600; font-size: 11px; fill: #334155; }
    </style>
  </defs>`);

  svg.push(`<rect width="${W}" height="${H}" fill="#FFFFFF"/>`);

  // Header
  svg.push(`<rect x="65" y="26" width="${W - 130}" height="104" rx="14" fill="#F8FAFC" stroke="#CBD5E1" stroke-width="1.5"/>`);
  svg.push(`<rect x="65" y="26" width="10" height="104" rx="4" fill="#EA580C"/>`);
  svg.push(`<text x="96" y="68" class="title" font-size="28">Figure 11. FixItPro Core Domain Entity-Relationship Diagram (13 Primary Tables)</text>`);
  svg.push(`<text x="96" y="100" class="sub" font-size="16">Extracted from live skilledworker_backupdb schema (47 base tables + 1 SQL view; 89 FK constraints). See Supplement_Complete_47_Table_ERD for all 48 objects.</text>`);

  // Layer 1: Primary relationship connectors (curated clean routing between the 13 core tables)
  // Collect unique (child, parent) pairs among the 13 core tables
  const corePairMap = new Map();
  for (const fk of schema.foreign_key_constraints) {
    if (!coreSet.has(fk.TABLE_NAME) || !coreSet.has(fk.REFERENCED_TABLE_NAME)) continue;
    if (fk.TABLE_NAME === fk.REFERENCED_TABLE_NAME) continue;
    const key = `${fk.TABLE_NAME}->${fk.REFERENCED_TABLE_NAME}`;
    if (!corePairMap.has(key)) corePairMap.set(key, []);
    corePairMap.get(key).push(fk);
  }

  svg.push('<g id="core-relations">');
  let relIdx = 0;
  for (const [key, fkList] of corePairMap.entries()) {
    relIdx++;
    const childName = fkList[0].TABLE_NAME;
    const parentName = fkList[0].REFERENCED_TABLE_NAME;
    const child = boxes.get(childName);
    const parent = boxes.get(parentName);
    const hasComp = fkList.some((f) => f.COLUMNS.length > 1);
    const isOne = fkList.length === 1 && isOneToOne(fkList[0]);
    const color = hasComp ? '#EA580C' : CORE_DOMAIN_STYLE[childName].accent;
    const sw = hasComp ? 2.4 : 1.7;

    // Determine best edge anchors so lines travel cleanly through gutters
    const cx1 = child.x + child.w / 2;
    const cy1 = child.y + child.h / 2;
    const cx2 = parent.x + parent.w / 2;
    const cy2 = parent.y + parent.h / 2;
    const dx = cx2 - cx1;
    const dy = cy2 - cy1;

    let x1, y1, x2, y2, ex1, ey1, ex2, ey2;
    const jitter = ((relIdx % 5) - 2) * 14;

    if (Math.abs(dx) > Math.abs(dy) * 1.15) {
      // Horizontal connection
      if (dx > 0) {
        x1 = child.x + child.w; y1 = cy1 + jitter; ex1 = -1; ey1 = 0;
        x2 = parent.x;          y2 = cy2 + jitter; ex2 = 1;  ey2 = 0;
      } else {
        x1 = child.x;           y1 = cy1 + jitter; ex1 = 1;  ey1 = 0;
        x2 = parent.x + parent.w; y2 = cy2 + jitter; ex2 = -1; ey2 = 0;
      }
      const mx = (x1 + x2) / 2;
      svg.push(`<path d="M ${x1.toFixed(1)} ${y1.toFixed(1)} C ${mx.toFixed(1)} ${y1.toFixed(1)}, ${mx.toFixed(1)} ${y2.toFixed(1)}, ${x2.toFixed(1)} ${y2.toFixed(1)}" fill="none" stroke="${color}" stroke-width="${sw}" stroke-opacity="${hasComp ? 0.92 : 0.62}"/>`);
    } else {
      // Vertical connection
      if (dy > 0) {
        x1 = cx1 + jitter; y1 = child.y + child.h; ex1 = 0; ey1 = -1;
        x2 = cx2 + jitter; y2 = parent.y;          ex2 = 0; ey2 = 1;
      } else {
        x1 = cx1 + jitter; y1 = child.y;           ex1 = 0; ey1 = 1;
        x2 = cx2 + jitter; y2 = parent.y + parent.h; ex2 = 0; ey2 = -1;
      }
      const my = (y1 + y2) / 2;
      svg.push(`<path d="M ${x1.toFixed(1)} ${y1.toFixed(1)} C ${x1.toFixed(1)} ${my.toFixed(1)}, ${x2.toFixed(1)} ${my.toFixed(1)}, ${x2.toFixed(1)} ${y2.toFixed(1)}" fill="none" stroke="${color}" stroke-width="${sw}" stroke-opacity="${hasComp ? 0.92 : 0.62}"/>`);
    }
    svg.push(crowsFootSvg(x1, y1, ex1, ey1, !isOne, color, sw));
    svg.push(crowsFootSvg(x2, y2, ex2, ey2, false, color, sw));
  }

  // Self-referencing loop on booking_quotations (supersedes_quotation_id)
  const bq = boxes.get('booking_quotations');
  svg.push(`<path d="M ${bq.x + bq.w - 30} ${bq.y} C ${bq.x + bq.w - 30} ${bq.y - 34}, ${bq.x + bq.w + 26} ${bq.y - 34}, ${bq.x + bq.w} ${bq.y + 18}" fill="none" stroke="#C2410C" stroke-width="1.8"/>`);
  svg.push(crowsFootSvg(bq.x + bq.w, bq.y + 18, -1, 0, true, '#C2410C', 1.6));
  svg.push(`<text x="${bq.x + bq.w + 8}" y="${bq.y - 18}" class="rel-lbl" fill="#C2410C">supersedes</text>`);
  svg.push('</g>');

  // Layer 2: Core Table Cards (drawn cleanly on top of connector tails)
  svg.push('<g id="core-cards">');
  for (const tName of CORE_TABLES) {
    const b = boxes.get(tName);
    const st = CORE_DOMAIN_STYLE[tName];
    const isHub = tName === 'bookings';
    svg.push(`<rect x="${b.x}" y="${b.y}" width="${b.w}" height="${b.h}" rx="12" fill="#FFFFFF" stroke="${st.accent}" stroke-width="${isHub ? 2.8 : 1.8}"/>`);
    svg.push(`<path d="M ${b.x + 1} ${b.y + 12} Q ${b.x + 1} ${b.y + 1} ${b.x + 12} ${b.y + 1} L ${b.x + b.w - 12} ${b.y + 1} Q ${b.x + b.w - 1} ${b.y + 1} ${b.x + b.w - 1} ${b.y + 12} L ${b.x + b.w - 1} ${b.y + 38} L ${b.x + 1} ${b.y + 38} Z" fill="${st.hdr}"/>`);
    svg.push(`<line x1="${b.x}" y1="${b.y + 38}" x2="${b.x + b.w}" y2="${b.y + 38}" stroke="${st.accent}" stroke-opacity="0.35" stroke-width="1.2"/>`);
    svg.push(`<text x="${b.x + 14}" y="${b.y + 25}" class="tbl-name">${esc(tName)}</text>`);
    // Domain pill
    svg.push(`<rect x="${b.x + b.w - 94}" y="${b.y + 9}" width="82" height="20" rx="10" fill="#FFFFFF" stroke="${st.accent}" stroke-width="1"/>`);
    svg.push(`<text x="${b.x + b.w - 53}" y="${b.y + 23}" text-anchor="middle" class="tbl-tag" fill="${st.accent}">${st.tag}</text>`);

    let ry = b.y + 60;
    for (const r of b.rows) {
      if (r.badge) {
        let fill = '#DBEAFE', stroke = '#2563EB', fg = '#1E40AF';
        if (r.badge === 'PK') { fill = '#FEF3C7'; stroke = '#D97706'; fg = '#92400E'; }
        else if (r.badge === 'PK/FK') { fill = '#FEF3C7'; stroke = '#EA580C'; fg = '#9A3412'; }
        else if (r.badge === 'CFK') { fill = '#FFEDD5'; stroke = '#EA580C'; fg = '#C2410C'; }
        svg.push(`<rect x="${b.x + 12}" y="${ry - 12}" width="42" height="16" rx="4" fill="${fill}" stroke="${stroke}" stroke-width="0.9"/>`);
        svg.push(`<text x="${b.x + 33}" y="${ry - 0.5}" text-anchor="middle" class="badge-txt" fill="${fg}">${r.badge}</text>`);
      } else {
        svg.push(`<circle cx="${b.x + 33}" cy="${ry - 4}" r="2.5" fill="#94A3B8"/>`);
      }
      svg.push(`<text x="${b.x + 64}" y="${ry}" class="col-name">${esc(r.name)}</text>`);
      svg.push(`<text x="${b.x + b.w - 14}" y="${ry}" text-anchor="end" class="col-type">${esc(r.type)}</text>`);
      ry += 23;
    }
  }
  svg.push('</g>');

  // Legend & Schema Summary Panel in Row 4 (Cols 2–4)
  const lx = xCols[1];
  const ly = yRows[3];
  const lw = xCols[3] + cardW - xCols[1];
  const lh = 225;
  svg.push(`<rect x="${lx}" y="${ly}" width="${lw}" height="${lh}" rx="14" fill="#F8FAFC" stroke="#CBD5E1" stroke-width="1.5"/>`);
  svg.push(`<text x="${lx + 24}" y="${ly + 36}" class="title" font-size="18">Notation, Cardinality &amp; Full Schema Coverage</text>`);
  svg.push(`<line x1="${lx + 24}" y1="${ly + 48}" x2="${lx + lw - 24}" y2="${ly + 48}" stroke="#E2E8F0" stroke-width="1.2"/>`);

  // Left half of legend: Badges & Crow's Foot
  svg.push(`<rect x="${lx + 24}" y="${ly + 66}" width="42" height="18" rx="4" fill="#FEF3C7" stroke="#D97706"/><text x="${lx + 45}" y="${ly + 79}" text-anchor="middle" class="badge-txt" fill="#92400E">PK</text><text x="${lx + 76}" y="${ly + 79}" class="sub" font-size="14">Primary Key</text>`);
  svg.push(`<rect x="${lx + 195}" y="${ly + 66}" width="42" height="18" rx="4" fill="#DBEAFE" stroke="#2563EB"/><text x="${lx + 216}" y="${ly + 79}" text-anchor="middle" class="badge-txt" fill="#1E40AF">FK</text><text x="${lx + 247}" y="${ly + 79}" class="sub" font-size="14">Single-Column Foreign Key</text>`);
  svg.push(`<rect x="${lx + 465}" y="${ly + 66}" width="46" height="18" rx="4" fill="#FFEDD5" stroke="#EA580C"/><text x="${lx + 488}" y="${ly + 79}" text-anchor="middle" class="badge-txt" fill="#C2410C">CFK</text><text x="${lx + 521}" y="${ly + 79}" class="sub" font-size="14">Composite Foreign Key (Multi-Column Integrity)</text>`);

  svg.push(`<line x1="${lx + 24}" y1="${ly + 118}" x2="${lx + 86}" y2="${ly + 118}" stroke="#1D4ED8" stroke-width="2"/>`);
  svg.push(crowsFootSvg(lx + 24, ly + 118, 1, 0, false, '#1D4ED8', 1.6));
  svg.push(crowsFootSvg(lx + 86, ly + 118, -1, 0, true, '#1D4ED8', 1.6));
  svg.push(`<text x="${lx + 112}" y="${ly + 123}" class="sub" font-size="14">One-to-Many (||——o{)  Parent to Child FK</text>`);

  svg.push(`<line x1="${lx + 465}" y1="${ly + 118}" x2="${lx + 527}" y2="${ly + 118}" stroke="#1D4ED8" stroke-width="2"/>`);
  svg.push(crowsFootSvg(lx + 465, ly + 118, 1, 0, false, '#1D4ED8', 1.6));
  svg.push(crowsFootSvg(lx + 527, ly + 118, -1, 0, false, '#1D4ED8', 1.6));
  svg.push(`<text x="${lx + 550}" y="${ly + 123}" class="sub" font-size="14">One-to-One (||——||)  Unique / Shared PK</text>`);

  svg.push(`<line x1="${lx + 905}" y1="${ly + 118}" x2="${lx + 967}" y2="${ly + 118}" stroke="#EA580C" stroke-width="2.5"/>`);
  svg.push(crowsFootSvg(lx + 967, ly + 118, -1, 0, true, '#EA580C', 1.8));
  svg.push(`<text x="${lx + 994}" y="${ly + 123}" class="sub" font-size="14">Composite FK (Orange Accent)</text>`);

  svg.push(`<text x="${lx + 24}" y="${ly + 168}" class="sub" font-size="14"><tspan font-weight="700" fill="#0F172A">Production Schema Scope:</tspan> This core figure highlights the 13 primary transactional entities for Chapter III/IV clarity. The complete production</text>`);
  svg.push(`<text x="${lx + 24}" y="${ly + 192}" class="sub" font-size="14">database (skilledworker_backupdb) contains 47 base tables + 1 SQL view (worker_specific_service_eligibility) and 89 FK constraints (101 FK column rows).</text>`);

  svg.push('</svg>');

  const svgPath = path.join(ROOT, 'Figure_11_Core_ERD.svg');
  const pngPath = path.join(ROOT, 'Figure_11_Core_ERD.png');
  fs.writeFileSync(svgPath, svg.join('\n'), 'utf8');
  console.log(`Wrote ${path.basename(svgPath)} (${(fs.statSync(svgPath).size / 1024).toFixed(1)} KB)`);
  renderSvgToPng(svgPath, pngPath, W, H, 2);
}

// Run all generators
buildComplete47Mermaid();
buildComplete47Svg();
buildCore13Mermaid();
buildCore13Svg();
console.log('ALL ERD ARTIFACTS GENERATED SUCCESSFULLY.');
