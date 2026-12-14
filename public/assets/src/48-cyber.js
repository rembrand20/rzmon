/* ---------- 1.428.0: lay-out Cyber: ringen en een draaiende wereldbol op het dashboard ---------- */

/** Een ring (donut) met segmenten; de kleuren komen uit de klassen (thema) */
function cyDonut(parts, big, lbl) {
  const r = 42, C = 2 * Math.PI * r, tot = parts.reduce((a, p) => a + p.n, 0);
  let off = 0;
  const segs = tot ? parts.filter((p) => p.n > 0).map((p) => {
    const len = Math.max(0, C * p.n / tot - (parts.filter((x) => x.n > 0).length > 1 ? 3 : 0));
    const s = `<circle cx="54" cy="54" r="${r}" class="cy-seg ${p.cls}" stroke-dasharray="${len.toFixed(1)} ${C.toFixed(1)}" stroke-dashoffset="${(-off).toFixed(1)}" transform="rotate(-90 54 54)"/>`;
    off += C * p.n / tot;
    return s;
  }).join('') : '';
  return `<svg class="cy-donut" width="108" height="108" viewBox="0 0 108 108" role="img" aria-label="${esc(lbl + ': ' + parts.map((p) => `${p.l} ${p.n}`).join(', '))}">
    <circle cx="54" cy="54" r="${r}" class="cy-seg-bg"/>${segs}<text x="54" y="58" text-anchor="middle" class="cy-donut-n">${esc(big)}</text></svg>`;
}

/** Kaart "Status in ringen": servers, checks, aanvalspogingen en kwetsbaarheden */
function cyRings(d, c) {
  const hosts = hmAllHosts(), live = hmLive(), s = c.sec;
  const cnt = (st) => hosts.filter((x) => x.st === st).length;
  const ring = (go, title, parts, big, sub) => `<button type="button" class="cy-ring" data-hm-go="${esc(go)}">
    <span class="cc-hl">${esc(title)}</span>${cyDonut(parts, big, title)}
    <span class="cy-leg">${parts.map((p) => `<span><i class="cy-dot ${p.cls}"></i>${esc(p.l)} <b>${hmNum(p.n)}</b></span>`).join('')}</span>
    ${sub ? `<span class="cc-mu small">${esc(sub)}</span>` : ''}</button>`;
  const rings = [
    ring('dashboard', L('Servers'), [{ l: L('In orde'), n: cnt('ok'), cls: 'ok' }, { l: L('Aandacht'), n: cnt('warn'), cls: 'warn' }, { l: L('Storing'), n: cnt('crit'), cls: 'crit' }, { l: L('Onbekend'), n: cnt('unk'), cls: 'unk' }],
      hmNum(hosts.length), ''),
    ring('alerts', L('Checks'), [{ l: L('In orde'), n: live.n[0], cls: 'ok' }, { l: L('Aandacht'), n: live.n[1], cls: 'warn' }, { l: L('Storing'), n: live.n[2], cls: 'crit' }, { l: L('Onbekend'), n: live.n[3], cls: 'unk' }],
      hmNum(live.total), ''),
    ring('ids/map', L('Aanvalspogingen'), [{ l: 'SSH', n: s.ssh_fail.n, cls: 'crit' }, { l: L('Web'), n: s.web.n, cls: 'warn' }, { l: L('Uitgaand'), n: s.out.n, cls: 'out' }],
      hmNum(s.ssh_fail.n + s.web.n + s.out.n), L('{n} tegengehouden', { n: hmNum(s.stopped) })),
  ];
  if (d.vulns) {
    const v = d.vulns.sev || {};
    rings.push(ring('vulns', L('Kwetsbaarheden'), [{ l: L('Kritiek'), n: +v[4] || 0, cls: 'crit' }, { l: L('Hoog'), n: +v[3] || 0, cls: 'warn' }, { l: L('Middel'), n: +v[2] || 0, cls: 'cy' }, { l: L('Laag'), n: +v[1] || 0, cls: 'unk' }],
      hmNum((+v[4] || 0) + (+v[3] || 0) + (+v[2] || 0) + (+v[1] || 0)), d.vulns.kev ? L('{n} in KEV', { n: d.vulns.kev }) : ''));
  }
  return ccCard('cyrings', `<div class="cy-rings">${rings.join('')}</div>`, 'cy-ringcard');
}

/** Kaart "Dreigingen & wereldbol": cijfers links, de bol in het midden, de landen rechts */
function cyGlobeCard(d, c) {
  const s = c.sec, cs = (c.top.countries || []).filter((x) => x.cc && x.cc !== 'LAN' && x.cc !== '??').slice(0, 6);
  const row = (go, lbl, n, cls) => `<button type="button" class="cy-stat ${n ? cls : ''}" data-hm-go="${esc(go)}"><span>${esc(lbl)}</span><b>${hmNum(n)}</b></button>`;
  return ccCard('cyglobe', `${ccHead(L('Dreigingen & wereldbol') + ' · ' + CC_PERIODS.find(([k]) => k === ccPeriod)[1](), ccGo('ids/map', L('Aanvalskaart')))}
    <div class="cy-gl">
      <div class="cy-stats">
        ${row('ids/inc', L('Kritieke incidenten'), s.ids_inc.crit, 'crit')}
        ${row('ids/inc', L('Nieuwe incidenten'), s.ids_inc.n, 'warn')}
        ${row('ids/blk', L('IDS-blokkades'), s.ids_blk.n, 'cy')}
        ${row('ids/blk', L('SSH-blokkades'), s.ssh_blk.n, 'cy')}
        ${row('ids/blk', L('Tegengehouden'), s.stopped, 'ok')}
      </div>
      <div class="cy-globe-wrap"><canvas id="cy-globe" role="img" aria-label="${esc(L('Wereldbol met de landen waar aanvallen vandaan komen'))}"></canvas></div>
      <div class="cy-cc">
        <span class="cc-mu small">${esc(L('Waar aanvallen vandaan komen'))}</span>
        ${cs.length ? `<ol>${cs.map((x) => `<li>${afCcBadge(x.cc, false)}<span>${esc(amCcName(x.cc))}</span><b>${x.pct}%</b><i style="--w:${Math.max(4, Math.min(100, +x.pct || 0))}%"></i></li>`).join('')}</ol>`
          : `<p class="cc-mu small">${esc(L('Geen aanvallen van buiten in deze periode.'))}</p>`}
      </div>
    </div>`, 'cy-globecard');
}

/* De bol: orthografische projectie van world.json (equirectangulair: lon = x/1000*360-180, lat = 84-y/470*144).
   Eén lus voor alle keren dat het dashboard wordt opgebouwd; hij stopt vanzelf als de bol weg is. */
const cyG = { shapes: null, cent: null, rot: -10, raf: 0, last: 0, marks: [], col: null, colAt: 0, motion: 2 };

function cyGlobeParse(w) {
  const rad = Math.PI / 180, shapes = [];
  Object.values(w.p || {}).forEach((p) => {
    p.split('Z').forEach((sub) => {
      const pts = [];
      sub.replace(/[ML]\s*(-?[\d.]+)[ ,](-?[\d.]+)/g, (m, x, y) => { pts.push([(+x / 1000 * 360 - 180) * rad, (84 - +y / 470 * 144) * rad]); return ''; });
      if (pts.length > 2) shapes.push(pts);
    });
  });
  const cent = {};
  Object.entries(w.c || {}).forEach(([k, [x, y]]) => { cent[k] = [(x / 1000 * 360 - 180) * rad, (84 - y / 470 * 144) * rad]; });
  cyG.shapes = shapes;
  cyG.cent = cent;
}

async function cyGlobeStart(c) {
  cyG.motion = afMotion({ live: { motion: c.motion ?? 2 } });
  const hits = {};
  (c.top.countries || []).forEach((x) => { if (x.cc && x.cc !== 'LAN') hits[x.cc] = Math.max(hits[x.cc] || 0, +x.pct || 1); });
  ((ccAtk && ccAtk.sources) || []).forEach((x) => { if (x.cc && !x.internal && x.cc !== 'LAN' && x.cc !== '??') hits[x.cc] = Math.max(hits[x.cc] || 0, 20); });
  cyG.hitsCc = hits;
  if (!cyG.shapes) {
    try { cyGlobeParse(await amLoadWorld()); } catch (e) { return; }
  }
  cyG.marks = Object.entries(cyG.hitsCc).filter(([k]) => cyG.cent[k]).map(([k, p]) => ({ cc: k, p, at: cyG.cent[k] }));
  if (!cyG.raf) cyG.raf = requestAnimationFrame(cyGlobeTick);
}

function cyGlobeTick(t) {
  cyG.raf = 0;
  const cv = $('#cy-globe');
  if (!cv || !isCyber()) return;   // weg: de lus stopt; de volgende opbouw start hem opnieuw
  const still = cyG.motion === 0;
  if (!document.hidden && (t - cyG.last >= 50 || !cyG.last)) {   // hooguit 20 beelden per seconde
    if (cyG.last && !still) cyG.rot += Math.min(0.2, (t - cyG.last) / 1000) * (cyG.motion === 1 ? 3 : 6);
    cyG.last = t;
    cyGlobeDraw(cv, t);
  }
  if (!still) cyG.raf = requestAnimationFrame(cyGlobeTick);
  else cyG.last = 0;
}

function cyGlobeDraw(cv, t) {
  const dpr = Math.min(2, window.devicePixelRatio || 1), cw = cv.clientWidth, ch = cv.clientHeight;
  if (!cw || !ch) return;
  if (cv.width !== Math.round(cw * dpr) || cv.height !== Math.round(ch * dpr)) { cv.width = Math.round(cw * dpr); cv.height = Math.round(ch * dpr); }
  if (!cyG.col || t - cyG.colAt > 1500) {   // het thema kan wisselen: kleuren af en toe opnieuw lezen
    const cs = getComputedStyle(cv), g = (n, f) => (cs.getPropertyValue(n).trim() || f);
    cyG.col = { g1: g('--cy-g1', '#2b5fb8'), g2: g('--cy-g2', '#132d63'), g3: g('--cy-g3', '#070f24'), land: g('--cy-land', 'rgba(120,200,140,.35)'),
      edge: g('--cy-edge', 'rgba(255,255,255,.25)'), grid: g('--cy-grid', 'rgba(150,190,255,.16)'), mark: g('--fx-cr', '#ff5e7a'), glow: g('--cy-glow', 'rgba(79,140,255,.25)') };
    cyG.colAt = t;
  }
  const k = cyG.col, x = cv.getContext('2d');
  x.setTransform(dpr, 0, 0, dpr, 0, 0);
  x.clearRect(0, 0, cw, ch);
  const R = Math.min(cw, ch) / 2 / 1.13, ox = cw / 2, oy = ch / 2, rad = Math.PI / 180;
  const l0 = cyG.rot * rad, p0 = 18 * rad, sp0 = Math.sin(p0), cp0 = Math.cos(p0);
  const proj = (lon, lat) => {
    const cl = Math.cos(lat), dl = lon + l0;
    let px = cl * Math.sin(dl), py = cp0 * Math.sin(lat) - sp0 * cl * Math.cos(dl);
    const z = sp0 * Math.sin(lat) + cp0 * cl * Math.cos(dl);
    if (z < 0) { const n = Math.hypot(px, py) || 1; px /= n; py /= n; }   // achterkant: op de rand leggen
    return [ox + px * R, oy - py * R, z];
  };
  // gloed en zee
  const halo = x.createRadialGradient(ox, oy, R * 0.9, ox, oy, R * 1.12);
  halo.addColorStop(0, k.glow); halo.addColorStop(1, 'rgba(0,0,0,0)');
  x.fillStyle = halo; x.beginPath(); x.arc(ox, oy, R * 1.12, 0, 7); x.fill();
  const sea = x.createRadialGradient(ox - R * 0.35, oy - R * 0.4, R * 0.1, ox, oy, R);
  sea.addColorStop(0, k.g1); sea.addColorStop(0.6, k.g2); sea.addColorStop(1, k.g3);
  x.fillStyle = sea; x.beginPath(); x.arc(ox, oy, R, 0, 7); x.fill();
  x.save(); x.beginPath(); x.arc(ox, oy, R, 0, 7); x.clip();
  // graadnet
  x.strokeStyle = k.grid; x.lineWidth = 0.7;
  for (let la = -60; la <= 60; la += 30) { x.beginPath(); let on = false; for (let lo = -180; lo <= 180; lo += 6) { const [a, b, z] = proj(lo * rad, la * rad); if (z < 0) { on = false; continue; } on ? x.lineTo(a, b) : x.moveTo(a, b); on = true; } x.stroke(); }
  for (let lo = -180; lo < 180; lo += 30) { x.beginPath(); let on = false; for (let la = -84; la <= 84; la += 6) { const [a, b, z] = proj(lo * rad, la * rad); if (z < 0) { on = false; continue; } on ? x.lineTo(a, b) : x.moveTo(a, b); on = true; } x.stroke(); }
  // land
  x.fillStyle = k.land; x.strokeStyle = k.edge; x.lineWidth = 0.5;
  (cyG.shapes || []).forEach((pts) => {
    let front = false;
    x.beginPath();
    pts.forEach(([lo, la], i) => { const [a, b, z] = proj(lo, la); if (z > 0) front = true; i ? x.lineTo(a, b) : x.moveTo(a, b); });
    if (!front) return;
    x.closePath(); x.fill(); x.stroke();
  });
  // aanvallers: pulserende stippen
  const ph = cyG.motion === 0 ? 0.5 : (t / 1400) % 1;
  cyG.marks.forEach((m) => {
    const [a, b, z] = proj(m.at[0], m.at[1]);
    if (z <= 0.05) return;
    const sz = 2.5 + Math.min(4, m.p / 12);
    x.globalAlpha = (1 - ph) * 0.7 * z; x.strokeStyle = k.mark; x.lineWidth = 1.5;
    x.beginPath(); x.arc(a, b, sz + ph * 10, 0, 7); x.stroke();
    x.globalAlpha = Math.max(0.35, z); x.fillStyle = k.mark;
    x.beginPath(); x.arc(a, b, sz, 0, 7); x.fill();
    x.globalAlpha = 1;
  });
  x.restore();
  // rand
  x.strokeStyle = k.edge; x.lineWidth = 1; x.beginPath(); x.arc(ox, oy, R, 0, 7); x.stroke();
}
