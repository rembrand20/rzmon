// ---------------------------------------------------------------- 🛟 Reserve-RzSense (1.286.0)
// Instellingen → Systeem → Reserve-RzSense. Op de hoofdserver: koppelcode en de toestand van de reserve. Op een nieuwe
// RzSense: koppelen als reserve. Op de reserve: wanneer de laatste kopieën binnenkwamen.
// 1.287.0: het adres van de reserve voor de agents, en wanneer de reserve het werk overnam.

const rsWhen = (dt) => (dt ? `${esc(fmtDateTime(dt))} <span class="muted">(${esc(ago(dt))})</span>` : `<span class="muted">${L('nog niet')}</span>`);
// 1.431.0: de publieke adressen van je netwerk (wat de Standby van buiten ziet) met wat elke regel nu betekent
const rsPubList = (pub) => (pub || []).map((x) => `<code>${esc(x.e)}</code>${x.ips.length && x.ips[0] !== x.e ? ` → ${x.ips.map((i) => `<code>${esc(i)}</code>`).join(' ')}` : !x.ips.length ? ` <span class="warn-txt">(${L('niet gevonden in DNS')})</span>` : ''}${x.lan ? ` <span class="muted">(${L('zo ziet deze server het via je eigen DNS; de Standby zoekt de naam zelf op')})</span>` : ''}`).join('<br>');
const rsRow = (label, val) => `<div class="acct-field"><span class="acct-lbl">${label}</span><span class="acct-ctl">${val}</span></div>`;
/** De perioden waarin de reserve het werk deed (1.287.0) */
const rsPeriods = (list) => (list && list.length ? rsRow(L('Overgenomen'), list.slice(-5).reverse().map((x) => `${esc(fmtDateTime(x.from))} – ${esc(fmtDateTime(x.to))}${x.sent ? ` <span class="muted">(${L('geschiedenis terug: {n} rijen', { n: x.rows || 0 })})</span>` : ` <span class="muted">(${L('geschiedenis nog hier')})</span>`}`).join('<br>')) : '');
/** 1.375.0: het gedeelde certificaat, op de hoofdserver */
function rsCertPrimary(c) {
  if (!c) return '';
  let v;
  if (!c.known) v = `<span class="muted">${L('De Standby meldt dit vanaf RzSense 1.375.0: werk de Standby bij.')}</span>`;
  else if (!c.share) v = `${L('De Standby gebruikt een eigen certificaat (zo ingesteld op de Standby).')} <span class="muted small">${L('Agents krijgen het adres van de Standby dan alleen als dat een geldig certificaat heeft (Let\'s Encrypt of een reverse proxy).')}</span>`;
  else if (c.shared) v = `✔ ${L('Gedeeld: de Standby gebruikt hetzelfde certificaat, dus agents vertrouwen hem ook zonder reverse proxy.')}`;
  else if (c.pending) v = `⏳ ${L('Een nieuw certificaat met de namen van de Standby staat klaar. Het gaat in gebruik zodra de agents de nieuwe vingerafdruk hebben; daarna krijgt de Standby het.')}`;
  else if (c.cli) v = `⚠ ${L('Voer op deze server uit:')} <code class="mono">${esc(c.cli)}</code>`;
  else if (c.need === 'names') v = `⏳ ${L('Er komt een nieuw certificaat met ook de namen van de Standby (binnen 10 minuten).')}`;
  else v = `⏳ ${L('De Standby krijgt het certificaat bij het volgende contact.')}`;
  const names = c.share && c.names && c.names.length ? `<br><span class="muted small">${L('Namen van de Standby in het certificaat: {n}', { n: esc(c.names.join(', ')) })}</span>` : '';
  return rsRow(L('Certificaat'), v + names);
}

/** 1.375.0: het gedeelde certificaat, op de reserve */
function rsCertReserve(c) {
  if (!c) return '';
  let v;
  if (!c.share) v = L('Uit: deze Standby gebruikt een eigen certificaat. Agents krijgen dit adres dan alleen als het een geldig certificaat heeft (Let\'s Encrypt of een reverse proxy).');
  else if (c.same) v = `✔ ${c.door ? L('In gebruik: dezelfde vingerafdruk als de Active. Agents kunnen hier ook zonder reverse proxy terecht, via {u}.', { u: `<code class="mono">${esc(c.door)}</code>` }) : L('In gebruik: dezelfde vingerafdruk als de Active. Agents kunnen hier ook zonder reverse proxy terecht.')}`;
  else if (c.state === 'cli' && c.cli) v = `⚠ ${L('Voer op deze server uit:')} <code class="mono">${esc(c.cli)}</code>`;
  else if (c.state === 'error') v = `<span class="form-error">${esc(c.error)}</span>`;
  else if (c.state === 'wait') v = `⏳ ${L('De hulpdienst zet het certificaat in de webserver.')}`;
  else v = `⏳ ${L('Komt bij het volgende contact met de Active (kan tot 10 minuten duren).')}`;
  return rsRow(L('Certificaat'), `<label class="switch"><input type="checkbox" id="rs-cert-share" ${c.share ? 'checked' : ''}><span></span> ${L('Het certificaat van de Active gebruiken')}</label>
    <br><span class="small">${v}</span><br><span class="muted small">${L('Een eigen naam met Let\'s Encrypt kan daarnaast gewoon (Toegang tot RzSense → Let\'s Encrypt); het IP-adres houdt dit certificaat.')}</span>`);
}

/** 1.288.0: geschiedenis van een overname bij de hoofdserver: binnen en ingelezen */
const rsHistIn = (list) => (list && list.length ? rsRow(L('Geschiedenis van de Standby'), list.slice(-3).reverse().map((x) => `${esc(fmtDateTime(x.from))} – ${esc(fmtDateTime(x.to))}: ${x.finished
  ? L('ingelezen, {a} rijen toegevoegd', { a: x.added }) : x.complete ? L('inlezen: deel {i} van {n} ({a} rijen toegevoegd)', { i: Math.min(x.pos[0], x.parts), n: x.parts, a: x.added }) : L('komt binnen ({n} delen)', { n: x.parts })}`).join('<br>')) : '');

async function loadReserveSet() {
  const box = $('#reserve-body');
  if (!box) return;
  let d;
  try { d = await api('reserve_overview'); } catch (ex) { box.innerHTML = `<p class="form-error">${esc(ex.message)}</p>`; return; }
  box.innerHTML = d.role === 'primary' ? rsPrimary(d) : d.role === 'reserve' ? rsReserve(d) : rsNone(d);
  rsEvents(box, d);
  if (d.beat) { rsBeatSeen = d.beat.last_at || ''; rsBeatMount(d, false); }
  // 1.403.0: de hartslag en de stappen elke 20 seconden bijwerken zolang je kijkt (alleen dat stuk: wat je invult blijft staan)
  // 1.404.0: een nieuwe hartslag sinds de vorige keer tekent zich in de lijn
  if (!loadReserveSet.poll && d.beat) {
    loadReserveSet.poll = setInterval(async () => {
      const cur = $('#reserve-body .rs-beat');
      if (!cur || !cur.offsetParent || document.hidden) return;
      try {
        const n = await api('reserve_overview');
        const now = $('#reserve-body .rs-beat');
        if (!now || !n.beat) return;
        const how = !!$('.rs-how[open]', now), log = !!$('.rs-log[open]', now), more = !!$('.rs-log-more[open]', now), ls = ($('.rs-log-more ol', now) || {}).scrollTop || 0;
        now.outerHTML = rsBeat(n);
        const nb = $('#reserve-body .rs-beat');
        $('.rs-how', nb).open = how;
        $('.rs-log', nb).open = log;
        if ($('.rs-log-more', nb)) { $('.rs-log-more', nb).open = more; $('.rs-log-more ol', nb).scrollTop = ls; }
        const fresh = (n.beat.last_at || '') !== rsBeatSeen;
        rsBeatSeen = n.beat.last_at || '';
        rsBeatMount(n, fresh);
      } catch (ex) { /* volgende keer weer */ }
    }, 20000);
  }
}

// ---------------------------------------------------------------- 1.403.0: de hartslag tussen Active en Standby
const rsMinTxt = (s) => (s >= 60 ? (s % 60 ? L('{m} min {s} s', { m: Math.floor(s / 60), s: s % 60 }) : L('{n} min', { n: s / 60 })) : L('{s} s', { s }));
/** De stappen naar overnemen (en terug), op de Standby */
function rsBeatSteps(st) {
  if (!st) return '';
  const step = (cls, title, txt) => `<li class="${cls}"><b>${title}</b><span>${txt}</span></li>`;
  let html;
  if (st.active) {
    const back = Math.min(st.back_s, st.back_need_s);
    html = step('done', L('Overgenomen'), esc(L('sinds {t}', { t: fmtDateTime(st.active_since) })))
      + step(st.back_s > 0 ? 'cur' : 'wait', L('Active weer bereikbaar'), st.back_s > 0
        ? `${esc(L('{a} van {b} aan één stuk', { a: rsMinTxt(back), b: rsMinTxt(st.back_need_s) }))}<i class="rs-prog"><i style="width:${Math.round((100 * back) / st.back_need_s)}%"></i></i>`
        : esc(L('nog niet: de Standby probeert het elke minuut')))
      + step('wait', L('Teruggeven'), esc(L('vanzelf, met de geschiedenis van deze periode')));
    return `<ol class="rs-steps">${html}</ol>`;
  }
  const down = st.down_s > 0, long = down && st.down_s >= st.need_s, knock = !!st.knock;
  html = step(down ? 'bad' : 'done', L('Active bereikbaar?'), down ? esc(L('nee, sinds {t}', { t: fmtDateTime(st.down_since) })) : esc(L('ja')))
    + step(!down ? 'wait' : long ? 'done' : 'cur', L('Lang genoeg onbereikbaar?'), !down ? esc(L('nodig: {n} minuten aan één stuk', { n: Math.round(st.need_s / 60) }))
      : `${esc(L('{a} van {b}', { a: rsMinTxt(Math.min(st.down_s, st.need_s)), b: rsMinTxt(st.need_s) }))}<i class="rs-prog"><i style="width:${Math.min(100, Math.round((100 * st.down_s) / st.need_s))}%"></i></i>`)
    + step(!down ? 'wait' : knock ? 'done' : 'cur', L('Bereikt een agent de Active ook niet?'), knock
      ? esc(L('ja: {n} rapport(en) hier, laatste {t}', { n: st.knock.n, t: fmtDateTime(st.knock.last) }))
      : esc(L('nodig: één agent die de Active {n} keer achter elkaar mist en dan hier rapporteert', { n: st.after })))
    + step(!st.copy ? 'bad' : 'wait', L('Overnemen'), !st.copy ? esc(L('kan nog niet: er is nog geen kopie van de Active')) : esc(L('zodra alle stappen hierboven ✔ zijn')));
  return `<ol class="rs-steps">${html}</ol>`;
}

function rsBeat(d) {
  const b = d.beat;
  if (!b) return '';
  const prim = d.role === 'primary';
  const word = { ok: L('antwoord'), fail: L('geen antwoord'), miss: L('niets ontvangen'), none: L('geen gegevens') };
  const quarters = b.quarters.map((x) => `<i class="rs-b ${x.s}" title="${esc(`${x.t} · ${x.s === 'none' ? word.none : L('{a} van {n} minuten antwoord', { a: x.ok, n: x.ok + x.bad })}${x.max ? ` · ${L('traagste {n} ms', { n: x.max })}` : ''}`)}"></i>`).join('');
  const total = b.ok + b.fail + b.miss;
  const lastHour = b.hour[b.hour.length - 1].s === 'none' ? b.hour[b.hour.length - 2] : b.hour[b.hour.length - 1];
  const lastTxt = lastHour && lastHour.s === 'ok' ? (lastHour.ms ? `${lastHour.ms} ms` : L('ja')) : lastHour && lastHour.s !== 'none' ? L('geen') : '–';
  const sum = total ? L('{a} van {n} minuten antwoord', { a: b.ok, n: total }) + (b.avg ? ' · ' + L('gemiddeld {a} ms, 95% onder {p} ms, traagste {m} ms', { a: b.avg, p: b.p95, m: b.max }) : '') : '';
  const fail = b.last_fail ? ` · <span class="warn-txt">${esc(L('laatst gemist {t}: {e}', { t: fmtDateTime(b.last_fail.at), e: b.last_fail.note || L('geen antwoord') }))}</span>` : '';
  const agents = !prim && (b.agents || []).length ? `<div class="rs-knock"><b>${L('Agents die hier aanklopten (24 uur)')}</b>
      <span class="muted small">${L('Ze bereikten de Active niet en stuurden hun rapport naar de Standby. Staat de hartslag toen op groen, dan zit het probleem tussen die agent en de Active.')}</span>
      <ul>${b.agents.map((a) => `<li><b>${esc(a.name)}</b> <span class="muted">${esc(L('{n}×, laatst {t}', { n: a.n, t: fmtDateTime(a.last) }))}</span></li>`).join('')}</ul></div>` : '';
  const other = esc(String((prim ? d.reserve_url : d.primary_url) || '').replace(/^https?:\/\//, ''));
  return `<div class="rs-beat">
    <div class="rs-beat-h"><b><span class="rs-heart" aria-hidden="true">❤</span> ${L('Hartslag')}</b>
      <span class="small muted">${prim ? L('De <b>Standby</b> ({u}) vraagt deze server elke minuut: ben je er nog?', { u: other }) : L('Deze <b>Standby</b> vraagt de <b>Active</b> ({u}) elke minuut: ben je er nog?', { u: other })}</span></div>
    <div class="rs-mon">
      <div class="rs-ecgbox">
        <div class="rs-ecgh small muted"><span>${prim ? L('Laatste uur · een piek per minuut dat de Standby zich meldde') : L('Laatste uur · een piek per minuut, hoe hoger hoe trager')}</span><span>${prim ? L('laatst gemeld') : L('laatste antwoord')} <b class="rs-lastms">${esc(lastTxt)}</b></span></div>
        <div class="rs-ecg" role="img" aria-label="${esc(L('Hartslag laatste uur') + ': ' + sum)}"><svg></svg></div>
        <div class="rs-axis small muted"><span>${L('60 min geleden')}</span><span>45</span><span>30</span><span>15</span><span>${L('nu')}</span></div>
      </div>
      <div class="rs-ring" aria-live="polite">
        <svg viewBox="0 0 120 120" aria-hidden="true"><circle cx="60" cy="60" r="50" fill="none" stroke="var(--rs-grid)" stroke-width="10"/><circle class="rs-arc" cx="60" cy="60" r="50" fill="none" stroke="var(--ok)" stroke-width="10" stroke-linecap="round" transform="rotate(-90 60 60)" stroke-dasharray="314.16" stroke-dashoffset="314.16"/><text class="rs-ring-ic" x="60" y="68" text-anchor="middle" font-size="26" fill="currentColor">✓</text></svg>
        <div class="rs-ring-big"></div><div class="rs-ring-cap small muted"></div><div class="rs-ring-sub small muted"></div>
      </div>
    </div>
    ${prim ? '' : rsBeatSteps(b.steps)}
    <div class="rs-beat-lbl small muted">${L('Laatste 24 uur, per kwartier')}</div>
    <div class="rs-strip rs-strip-d" role="img" aria-label="${esc(L('Hartslag laatste 24 uur') + ': ' + sum)}">${quarters}</div>
    <div class="rs-axis small muted"><span>${L('24 uur geleden')}</span><span>${L('12 uur geleden')}</span><span>${L('nu')}</span></div>
    <p class="rs-legend small muted"><span><i class="rs-b ok"></i>${L('antwoord')}</span><span><i class="rs-b warn"></i>${L('soms gemist')}</span><span><i class="rs-b bad"></i>${prim ? L('niets ontvangen') : L('geen antwoord')}</span><span><i class="rs-b none"></i>${L('geen gegevens')}</span></p>
    ${sum ? `<p class="small">${esc(sum)}${fail}</p>` : ''}
    ${agents}
    <details class="rs-log small" open><summary>${L('Gesprekslog (laatste 60 minuten)')}</summary>${rsBeatLog(d)}</details>
    <details class="rs-how small"><summary>${L('Hoe beslist de Standby om over te nemen?')}</summary>
      <p>${L('Er moeten <b>twee dingen tegelijk</b> waar zijn: de Standby bereikt de Active een tijd niet (de overnametijd), én een agent bereikt de Active ook niet en stuurt zijn rapport naar de Standby. Valt alleen de verbinding tussen de twee RzSense-servers weg, dan blijft de Active dus de Active: zo worden ze nooit allebei actief.')}</p>
      <p>${L('Mist de hartslag {n} minuten, dan krijg je meteen een melding en kleurt de chip bovenaan oranje, ook als er (nog) niets wordt overgenomen. Na een overname geeft de Standby het werk terug zodra de Active tien minuten aan één stuk antwoordt.', { n: 2 })}</p></details>
  </div>`;
}

/** Het gesprekslog: elke vraag en elk antwoord, agents die aanklopten, en de overname */
function rsBeatLog(d) {
  const b = d.beat, prim = d.role === 'primary', st = b.steps || {};
  const rows = (b.log || []).map((x) => {
    if (x.side === 'agent') return { at: x.at, cls: 'ag', who: L('{n} → Standby: Active niet bereikt', { n: x.note }), res: '⚠ ' + L('aangeklopt') };
    if (prim) return { at: x.at, cls: 'ok', who: L('Standby → deze server: ben je er?'), res: '✔ ' + L('beantwoord') };
    return x.ok ? { at: x.at, cls: 'ok', who: L('Standby → Active: ben je er?'), res: '✔ ' + (x.ms ? L('ja · {n} ms', { n: x.ms }) : L('ja')) }
      : { at: x.at, cls: 'bad', who: L('Standby → Active: ben je er?'), res: '✕ ' + (x.note || L('geen antwoord')) };
  });
  const hourAgo = Date.now() - 3600000 - (rsBeatOff || 0);
  const ev = (at, txt) => { if (at && new Date(at.replace(' ', 'T')).getTime() > hourAgo) rows.push({ at, cls: 'ev', who: txt, res: '' }); };
  ev(st.active_since, '🛟 ' + L('De Standby neemt het werk over'));
  ev(st.warn_sent, '⚠️ ' + L('Melding: Active reageert niet'));
  rows.sort((x, y) => (x.at < y.at ? 1 : x.at > y.at ? -1 : 0));
  if (!rows.length) return `<p class="muted">${L('Nog niets in het laatste uur.')}</p>`;
  const li = (r) => `<li class="${r.cls}"><time>${esc(String(r.at).slice(11, 16))}</time><span>${esc(r.who)}</span><span class="r">${esc(r.res)}</span></li>`;
  // 1.405.0: de laatste 4 open, de rest van het uur ingeklapt
  const rest = rows.slice(4);
  return `<ol>${rows.slice(0, 4).map(li).join('')}</ol>${rest.length ? `<details class="rs-log-more"><summary>${L('Nog {n} van het laatste uur', { n: rest.length })}</summary><ol>${rest.map(li).join('')}</ol></details>` : ''}`;
}

// De hartmonitor en de ring leven in de pagina: de lijn tekent zich naar de breedte, de ring telt per seconde af.
let rsBeatD = null;
let rsBeatOff = 0;   // verschil tussen de klok van de browser en die van RzSense
let rsBeatRO = null;
let rsBeatRaf = 0;
let rsBeatSeen = '';
const rsMs = (t) => (t ? new Date(String(t).replace(' ', 'T')).getTime() : 0);

/** Na het tekenen van de kaart: de lijn en de ring starten. animate = er is een nieuwe hartslag sinds de vorige keer */
function rsBeatMount(d, animate) {
  const box = $('#reserve-body .rs-ecg');
  if (!box || !d.beat) return;
  rsBeatD = d;
  rsBeatOff = d.beat.now ? Date.now() - rsMs(d.beat.now) : 0;
  if (rsBeatRO) rsBeatRO.disconnect();
  rsBeatRO = new ResizeObserver(() => rsEcgDraw(false));
  rsBeatRO.observe(box);
  rsEcgDraw(animate);
  if (animate && afMotion(null)) { const h = $('#reserve-body .rs-heart'); if (h) { h.classList.remove('beat'); void h.offsetWidth; h.classList.add('beat'); } }
  clearTimeout(rsBeatRaf);
  rsRingTick();
}

/** De ECG-lijn: per minuut een vak; een antwoord is een kleine golf, een piek (hoogte = responstijd) en nog een golf */
function rsEcgDraw(shift) {
  const box = $('#reserve-body .rs-ecg'), d = rsBeatD;
  if (!box || !d) return;
  const s = $('svg', box), W = box.clientWidth, H = box.clientHeight;
  if (!W || !H) return;
  const hour = d.beat.hour, n = hour.length, slot = W / n, base = H * 0.72, top = 14;
  const amp = (ms) => Math.max(18, Math.min(base - top, ((base - top) * (Math.log(Math.max(ms, 15)) - Math.log(15))) / (Math.log(400) - Math.log(15))));
  const y100 = base - amp(100);
  let ok = '', bad = '', none = '', last = '';
  let li = n - 1;
  if (hour[li].s === 'none') li--;   // de minuut van nu kan nog komen
  hour.forEach((b, i) => {
    const x = i * slot, X = (f) => (x + f * slot).toFixed(1);
    if (b.s === 'none') { if (i < li) none += `M${X(0)},${base}L${X(1)},${base}`; return; }
    if (b.s !== 'ok') { bad += `M${X(0)},${base}L${X(1)},${base}`; return; }
    const A = amp(b.ms || 30);
    const p = `M${X(0)},${base}L${X(0.3)},${base}Q${X(0.36)},${base - 6} ${X(0.42)},${base}L${X(0.5)},${base}L${X(0.54)},${base + 5}L${X(0.6)},${base - A}L${X(0.66)},${base + 9}L${X(0.7)},${base}L${X(0.78)},${base}Q${X(0.86)},${base - 10} ${X(0.94)},${base}L${X(1)},${base}`;
    if (i === li) last = p; else ok += p;
  });
  const lb = hour[li] || { s: 'none' };
  const px = (li + 0.6) * slot, py = lb.s === 'ok' ? base - amp(lb.ms || 30) : base, col = lb.s === 'ok' ? 'var(--ok)' : lb.s === 'none' ? 'var(--muted)' : 'var(--crit)';
  s.innerHTML = `${[1, 2, 3].map((k) => `<line x1="${((W * k) / 4).toFixed(1)}" x2="${((W * k) / 4).toFixed(1)}" y1="0" y2="${H}" stroke="var(--rs-grid)"/>`).join('')}
    <line x1="0" x2="${W}" y1="${y100.toFixed(1)}" y2="${y100.toFixed(1)}" stroke="var(--rs-grid)" stroke-dasharray="4 4"/>
    <text x="4" y="${(y100 - 5).toFixed(1)}" font-size="11" fill="var(--muted)">100 ms</text>
    <g class="rs-tr"><path d="${none}" fill="none" stroke="var(--rs-grid)" stroke-width="2"/><path d="${ok}" fill="none" stroke="var(--ok)" stroke-width="2" stroke-linejoin="round"/>
      <path d="${bad}" fill="none" stroke="var(--crit)" stroke-width="3"/>${last ? `<path class="rs-lastp" d="${last}" fill="none" stroke="var(--ok)" stroke-width="2.4" stroke-linejoin="round"/>` : ''}</g>
    <circle cx="${px.toFixed(1)}" cy="${py.toFixed(1)}" r="4.5" fill="${col}"/><circle class="rs-halo" cx="${px.toFixed(1)}" cy="${py.toFixed(1)}" r="4.5" fill="none" stroke="${col}" stroke-width="2"/>`;
  if (!shift || !afMotion(null)) return;
  $('.rs-tr', s).animate([{ transform: `translateX(${slot}px)` }, { transform: 'translateX(0)' }], { duration: 600, easing: 'cubic-bezier(.3,.7,.3,1)' });
  const lp = $('.rs-lastp', s);
  if (lp) { const len = lp.getTotalLength(); lp.style.strokeDasharray = String(len); lp.animate([{ strokeDashoffset: len }, { strokeDashoffset: 0 }], { duration: 700, delay: 250, fill: 'backwards', easing: 'ease-out' }); }
  $('.rs-halo', s).animate([{ r: 4.5, opacity: 0.9 }, { r: 16, opacity: 0 }], { duration: 900, delay: 600 });
}

/** De ring: tot de volgende controle, tot overname, of tot teruggeven */
function rsRingTick() {
  const ring = $('#reserve-body .rs-ring'), d = rsBeatD;
  if (!ring || !d) return;
  const b = d.beat, st = b.steps || {}, prim = d.role === 'primary';
  const now = Date.now() - rsBeatOff, age = b.last_at ? Math.max(0, (now - rsMs(b.last_at)) / 1000) : 9999;
  const mm = (s) => `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}`;
  let frac, col, ic, big, cap, sub;
  if (prim && d.status && d.status.state === 'active') {
    frac = 1; col = 'var(--primary)'; ic = '🛟'; big = L('Standby'); cap = L('de Standby doet nu het werk'); sub = L('hij geeft het terug als deze server tien minuten aan één stuk antwoordt');
  } else if (prim) {
    const late = age > 120;
    frac = late ? Math.min(1, age / 300) : Math.min(1, age / 60); col = late ? 'var(--warn)' : 'var(--ok)'; ic = late ? '!' : '✓';
    big = late ? mm(age) : `0:${String(Math.max(0, Math.ceil(60 - age))).padStart(2, '0')}`;
    cap = late ? L('niets van de Standby gehoord') : L('tot de Standby zich weer meldt');
    sub = late ? L('na 5 minuten krijg je een waarschuwing') : L('de Standby meldt zich elke minuut');
  } else if (st.active) {
    const bs = st.back_s ? st.back_s + (now - rsMs(b.now)) / 1000 : 0;
    frac = Math.min(1, bs / st.back_need_s); col = 'var(--primary)'; ic = '🛟'; big = `${mm(Math.min(bs, st.back_need_s))} / ${mm(st.back_need_s)}`;
    cap = bs ? L('Active antwoordt weer, aan één stuk') : L('de Standby doet nu het werk'); sub = bs ? L('daarna geeft de Standby het terug') : L('wacht tot de Active weer antwoordt');
  } else if (st.down_s) {
    const ds = st.down_s + (now - rsMs(b.now)) / 1000;
    frac = Math.min(1, ds / st.need_s); col = ds >= 120 ? 'var(--warn)' : 'var(--crit)'; ic = '!'; big = `${mm(Math.min(ds, st.need_s))} / ${mm(st.need_s)}`;
    cap = L('geen antwoord, tot overname'); sub = st.knock ? '✔ ' + L('een agent mist de Active ook') : L('… wacht ook op een agent die de Active mist');
  } else {
    frac = Math.min(1, age / 60); col = 'var(--ok)'; ic = '✓'; big = `0:${String(Math.max(0, Math.ceil(60 - age))).padStart(2, '0')}`;
    cap = L('tot de volgende controle'); sub = L('overname pas na {n} min zonder antwoord én een agent', { n: Math.round((st.need_s || 300) / 60) });
  }
  const arc = $('.rs-arc', ring);
  arc.setAttribute('stroke', col);
  arc.setAttribute('stroke-dashoffset', (314.16 * (1 - frac)).toFixed(1));
  $('.rs-ring-ic', ring).textContent = ic;
  $('.rs-ring-big', ring).textContent = big;
  $('.rs-ring-cap', ring).textContent = cap;
  $('.rs-ring-sub', ring).textContent = sub;
  // één keer per seconde is genoeg voor een klok
  rsBeatRaf = setTimeout(rsRingTick, 1000);
}

/** Nog niet gekoppeld: een code maken (hoofdserver) of koppelen als reserve */
function rsNone(d) {
  return `<div class="rs-grid">
    <div><h3 class="set-sub">${L('Dit is de Active')}</h3>
      <p class="muted small">${L('Maak een koppelcode en vul die in op de Standby. De code is 1 uur geldig.')}</p>
      ${d.code_until ? `<p class="small">${L('Er is een code geldig tot {t}.', { t: esc(fmtDateTime(d.code_until)) })}</p>` : ''}
      <button type="button" class="btn primary" id="rs-code">🔑 ${L('Koppelcode maken')}</button></div>
    <div><h3 class="set-sub">${L('Dit wordt de Standby')}</h3>
      <p class="muted small">${L('Alleen op een <b>nieuwe</b> RzSense: na het koppelen wordt deze database elke 15 minuten overschreven met die van de Active. Daarna log je hier in met je account van de Active.')}</p>
      <label>${L('Adres van de Active')}<input id="rs-url" type="url" placeholder="https://rzsense.voorbeeld.nl" spellcheck="false"></label>
      <label>${L('Koppelcode')}<input id="rs-pcode" placeholder="ABCDE-FGHJK-LMNPQ-RSTUV" spellcheck="false" autocomplete="off"></label>
      <button type="button" class="btn" id="rs-pair">🛟 ${L('Koppelen als Standby')}</button></div></div>`;
}

function rsPrimary(d) {
  const st = d.status || {};
  const dl = st.dl && st.dl.size ? L('haalt nu de {k} op: {p}%', { k: st.dl.kind === 'full' ? L('volledige kopie') : L('kleine kopie'), p: Math.floor((st.dl.off / st.dl.size) * 100) }) : '';
  const late = !d.seen || Date.now() - new Date(d.seen.replace(' ', 'T')).getTime() > 5 * 60000;
  const ag = d.agents || { ready: 0, old: 0 };
  return `${d.handover ? `<p class="warn-txt"><b>🛟 ${L('Overgedragen aan de Standby (sinds {t}).', { t: esc(fmtDateTime(d.handover)) })}</b> ${L('Deze server doet geen checks of meldingen en stuurt de agents naar de Standby. Klaar met het onderhoud? Klik op Teruggeven.')}</p>`
    : st.state === 'active' ? `<p class="warn-txt"><b>🛟 ${L('De Standby doet nu het werk (sinds {t}).', { t: esc(fmtDateTime(st.active_since)) })}</b> ${L('Zodra hij deze server tien minuten achter elkaar bereikt, geeft hij het terug. Tot dan neemt deze server geen rapporten aan: er is altijd maar één Active.')}</p>` : ''}
    ${rsRow(L('Standby'), `<b>${esc(d.reserve_url || '?')}</b> · RzSense ${esc(d.reserve_version || '?')}${d.reserve_version && d.reserve_version !== d.version ? ` <span class="${d.follow && d.follow.ok ? 'muted' : 'warn-txt'}">(${L('hier {v}', { v: esc(d.version) })})</span>` : ''}`)}
    ${d.follow ? rsRow(L('Bijwerken'), d.follow.on ? `🔁 ${esc(L('volgt deze server, {w}', { w: [L('meteen'), L('na 30 minuten'), L('na 2 uur'), L('na 1 dag')][[0, 30, 120, 1440].indexOf(d.follow.min)] || '' }))}${d.follow.text ? `<br><span class="small ${d.follow.ok ? 'muted' : 'warn-txt'}">${esc(d.follow.text)}</span>` : ''}`
      : esc(L('uit: werk de Standby zelf bij (Instellingen → Systeem → Bijwerken)'))) : ''}
    ${rsRow(L('Laatste contact'), `${late ? '⚠ ' : '✔ '}${rsWhen(d.seen)}`)}
    ${rsBeat(d)}
    ${rsCertPrimary(d.cert)}
    ${rsRow(L('Adres voor de agents'), `<div class="rs-agent-box"><span class="rs-agent-url"><label><input id="rs-agent-url" type="url" spellcheck="false" aria-label="${esc(L('Adres voor de agents'))}" value="${esc(d.agent_url)}" placeholder="${esc((d.cert && d.cert.agent_url) || d.reserve_url || 'https://reserve.voorbeeld.nl')}"></label></span>
      <label class="small rs-after">${L('Overstappen na')}<input id="rs-agent-after" type="number" min="1" max="10" value="${esc(String(d.after || 3))}">${L('mislukte rapporten achter elkaar')}</label>
      <span class="muted small">${L('Tot dan bewaart de agent zijn metingen en stuurt hij ze later mee.')}</span>
      <label class="small rs-after">${L('Overnemen na')}<input id="rs-takeover-min" type="number" min="1" max="30" value="${esc(String(d.takeover_min || 5))}">${L('minuten zonder Active')}</label>
      <label class="small rs-ext">${L('Extern adres (voor agents buiten je lokale netwerk)')}<input id="rs-agent-url-ext" type="url" spellcheck="false" value="${esc(d.agent_url_ext || '')}" placeholder="https://reserve.jouwdomein.nl"></label>
      ${d.agent_url_ext && d.agent_url_ext.replace(/\/+$/, '') === String(d.agent_url || (d.cert && d.cert.agent_url) || '').replace(/\/+$/, '') ? `<span class="small warn-txt">ℹ️ ${L('Het externe adres is hetzelfde als het adres hierboven, dus het doet niets extra. Laat het leeg, of zet hierboven het lokale adres van de Standby (bv. https://192.168.1.11:9444): dan vinden de agents in je netwerk de Standby ook als internet of de DNS van buiten weg is.')}</span><br>` : ''}
      <span class="muted small rs-ext">${L('Leeg = automatisch: het adres dat de Standby zelf meldt, of zonder reverse proxy https op zijn IP-adres met het gedeelde certificaat.')}
      ${L('{n} agent(s) kennen de Standby', { n: ag.ready })}${ag.old ? ' · <span class="warn-txt">' + L('{n} agent(s) eerst bijwerken (1.111.0 of nieuwer)', { n: ag.old }) + '</span>' : ''}</span></div>`)}
    ${rsRow(L('Publieke adressen van je netwerk'), `<div class="rs-pub-box"><label><textarea id="rs-pub" rows="2" spellcheck="false" aria-label="${esc(L('Publieke adressen van je netwerk'))}" placeholder="${esc(d.pub_suggest || 'thuis.voorbeeld.nl')}">${esc((d.pub || []).map((x) => x.e).join('\n'))}</textarea></label>
      ${d.pub_suggest ? `<button type="button" class="btn small-btn" id="rs-pub-add" data-no-auto>＋ ${esc(d.pub_suggest)}</button>` : ''}
      <div class="small rs-pub-now">${rsPubList(d.pub)}</div>
      <span class="muted small rs-ext">${L('Staat de Standby buiten je netwerk? Dan ziet hij je agents met het publieke IP van je verbinding en weigert het IP-slot ze. Zet hier dat adres: een IP-adres, een netwerk (CIDR) of je DDNS-naam (die gaat mee als je IP wisselt), één per regel. Alleen de Standby gebruikt dit, en alleen voor agents met hun eigen sleutel. Agents achter een relay hebben dit niet nodig: de relay geeft hun eigen adres door.')}</span></div>`)}
    ${rsRow(L('Kleine kopie (elke 15 min)'), `${d.snap ? `${rsWhen(d.snap.at)} · ${esc(fmtBytes(d.snap.size))}` : `<span class="muted">${L('nog niet')}</span>`}${d.copy_why ? `<br><span class="form-error">⚠ ${esc(d.copy_why)}</span>` : ''}`)}
    ${rsRow(L('Volledige kopie (elke nacht)'), d.full ? `${rsWhen(d.full.at)} · ${esc(fmtBytes(d.full.size))}` : `<span class="muted">${L('nog niet')}</span>`)}
    ${rsRow(L('Bij de Standby'), `${L('kleine kopie van {a}', { a: st.snap_at ? esc(fmtDateTime(st.snap_at)) : L('nog geen') })} · ${L('volledige van {a}', { a: st.full_at ? esc(fmtDateTime(st.full_at)) : L('nog geen') })}${dl ? ' · ' + esc(dl) : ''}`)}
    ${rsRow(L('Inloggen op de Standby'), d.logins ? `✔ ${L('{n} account(s), waarvan {a} beheerder(s)', { n: d.logins_all, a: d.logins })} · <a class="btn small-btn" href="#settings/users" data-goto="settings/users">${L('Gebruikers')} →</a>`
      : `<span class="warn-txt">⚠ ${L('Geen beheerder mag op de Standby inloggen.')}</span> ${L('Zet bij een account 🛟 aan (Gebruikers), anders kun je de Standby niet gebruiken als de Active weg is.')} <a class="btn small-btn" href="#settings/users" data-goto="settings/users">${L('Gebruikers')} →</a>`)}
    ${rsPeriods(st.periods)}${rsHistIn(d.hist_in)}
    ${d.build_error ? `<p class="form-error">${esc(d.build_error)}</p>` : ''}${st.apply_error ? `<p class="form-error">${L('Standby')}: ${esc(st.apply_error)}</p>` : ''}
    <div class="btn-row">${d.handover ? `<button type="button" class="btn primary" id="rs-give">↩ ${L('Teruggeven')}</button>` : `<button type="button" class="btn" id="rs-take" title="${esc(L('Bijvoorbeeld voor gepland onderhoud aan deze server'))}">🛟 ${L('Overdragen aan de Standby')}</button>`}
      <button type="button" class="btn" id="rs-now">📦 ${L('Nu een kleine kopie maken')}</button>
      <button type="button" class="btn" id="rs-code">🔑 ${L('Nieuwe koppelcode')}</button>
      <button type="button" class="btn danger" id="rs-unpair">✕ ${L('Ontkoppelen')}</button></div>`;
}

function rsReserve(d) {
  const dl = d.dl && d.dl.size ? `${d.dl.kind === 'full' ? L('volledige kopie') : L('kleine kopie')}: ${Math.floor((d.dl.off / d.dl.size) * 100)}% (${esc(fmtBytes(d.dl.off))} / ${esc(fmtBytes(d.dl.size))})` : '';
  return `${d.state === 'active' ? `<p class="warn-txt"><b>🛟 ${L('Deze Standby doet nu het werk van de Active (sinds {t}).', { t: esc(fmtDateTime(d.active_since)) })}</b> ${L('Checks en meldingen lopen hier. Is de Active tien minuten aan één stuk bereikbaar, dan geeft de Standby het terug.')}</p>` : ''}
    ${rsRow(L('Active'), `<b>${esc(d.primary_url)}</b> · RzSense ${esc(d.primary_version || '?')}`)}
    ${rsRow(L('Bijwerken'), esc({ git: L('zelf, via de hulpdienst (git)'), agent: L('via de agent op deze server (container)'), manual: L('met de hand (geen hulpdienst of agent gevonden)') }[d.update_how] || '?')
      + (d.follow ? `<br><span class="small ${d.follow.ok ? 'muted' : 'warn-txt'}">${esc(d.follow.text)}</span>` : ''))}
    ${rsRow(L('Laatste contact'), `${d.down_since ? '⚠ ' : '✔ '}${rsWhen(d.primary_seen)}${d.down_since ? ` · <span class="warn-txt">${L('onbereikbaar sinds {t}', { t: esc(fmtDateTime(d.down_since)) })}</span>` : ''}`)}
    ${rsBeat(d)}
    ${rsRow(L('Kleine kopie'), `${d.snap_at ? esc(fmtDateTime(d.snap_at)) : `<span class="muted">${L('nog niet')}</span>`}${d.snap_applied ? ` · ${L('teruggezet {t}', { t: esc(ago(d.snap_applied)) })}` : ''}${d.snap_why ? `<br><span class="small ${d.snap_why.late ? 'form-error' : 'muted'}">${d.snap_why.late ? '⚠ ' + esc(L('Te oud: er hoort elke 15 minuten een nieuwe te komen.')) + ' ' : ''}${esc(d.snap_why.why)}</span>` : ''}`)}
    ${rsRow(L('Volledige kopie'), `${d.full_at ? esc(fmtDateTime(d.full_at)) : `<span class="muted">${L('nog niet')}</span>`}${d.full_applied ? ` · ${L('teruggezet {t}', { t: esc(ago(d.full_applied)) })}` : ''}`)}
    ${dl ? rsRow(L('Bezig'), esc(dl)) : ''}
    ${rsCertReserve(d.cert)}
    ${rsRow(L('Publieke adressen van je netwerk'), `${(d.pub || []).length ? rsPubList(d.pub) : `<span class="muted">${L('geen (in te stellen op de Active, kaart Standby)')}</span>`}
      <br><span class="muted small">${d.proxies ? L('Er staan vertrouwde proxies ingesteld: achter een proxy telt het adres dat die doorgeeft.') : L('Staat er een reverse proxy vóór deze Standby, zet hem dan hier bij Toegang als vertrouwde proxy; anders lijken alle agents van de proxy te komen.')}</span>
      <a class="btn small-btn" href="#settings/access" data-goto="settings/access">${L('Toegang')} →</a>`)}
    ${rsRow(L('E-mail en meldkanalen'), `<label class="switch"><input type="checkbox" id="rs-own-notify" ${d.own_notify ? 'checked' : ''}><span></span> ${L('Eigen instelling op de Standby')}</label>
      <br><span class="muted small">${d.own_notify ? L('Deze Standby gebruikt zijn eigen e-mail en meldkanalen; die stel je hier in en ze worden niet overschreven.') : L('Uit: ze volgen de Active en komen mee met elke kopie.')}</span>`)}
    ${(d.local_logins || []).length ? rsRow(L('Noodtoegang'), esc(d.local_logins.join(', ')) + ` <span class="muted small">(${L('met het noodcommando op deze server')})</span>`) : ''}
    ${rsPeriods(d.periods)}${d.hist ? rsRow(L('Geschiedenis terugsturen'), esc(L('deel {i} van {n} verstuurd ({r} rijen)', { i: d.hist.next, n: d.hist.parts, r: d.hist.rows }))) : ''}${d.hold_full ? `<p class="muted small">${L('Volledige kopieën worden niet teruggezet zolang de geschiedenis van een overname alleen hier staat.')}</p>` : ''}
    ${d.error && !(d.follow && d.follow.text === d.error) ? `<p class="form-error">${esc(d.error)}${d.error_at ? ` <span class="small">(${esc(L('laatst {t}', { t: whenText(d.error_at) }))})</span>` : ''}</p>` : ''}${d.apply_error ? `<p class="form-error">${esc(d.apply_error)}</p>` : ''}
    <div class="btn-row">${d.state === 'active' ? `<button type="button" class="btn primary" id="rs-give">↩ ${L('Teruggeven aan de Active')}</button>` : `<button type="button" class="btn" id="rs-take">🛟 ${L('Nu overnemen')}</button>`}
      <button type="button" class="btn" id="rs-now">↻ ${L('Nu bijwerken')}</button>
      <button type="button" class="btn danger" id="rs-unpair">✕ ${L('Ontkoppelen')}</button></div>`;
}

function rsEvents(box, d) {
  const code = $('#rs-code', box);
  if (code) code.onclick = async () => {
    const pw = await askConfirm({ title: L('Koppelcode voor een Standby maken?'), text: L('Met deze code krijgt een Standby een volledige kopie van deze RzSense, met wachtwoorden en sleutels. Geef hem alleen aan je eigen Standby.'), word: 'RESERVE' });
    if (pw === null) return;
    try {
      const r = await api('reserve_code', { confirm: pw });
      modal({ title: '🔑 ' + L('Koppelcode'), body: `<p>${L('Vul op de Standby in (Instellingen → Systeem → Standby-RzSense):')}</p>
        ${rsRow(L('Adres van de Active'), `<code class="mono">${esc(r.url)}</code>`)}${rsRow(L('Koppelcode'), `<code class="mono" style="font-size:1.15rem">${esc(r.code)}</code>`)}
        <p class="muted small">${L('Geldig tot {t}. Een nieuwe code maakt deze ongeldig.', { t: esc(fmtDateTime(r.until)) })}</p>`, buttons: [] });
      loadReserveSet();
    } catch (ex) { toast(ex.message, 'err'); }
  };
  const pair = $('#rs-pair', box);
  if (pair) pair.onclick = async () => {
    const url = $('#rs-url', box).value.trim(), c = $('#rs-pcode', box).value.trim();
    if (!url || !c) { toast(L('Vul het adres en de koppelcode in'), 'err'); return; }
    const pw = await askConfirm({ title: L('Deze RzSense als Standby koppelen?'), text: L('<b>Alles in deze RzSense wordt overschreven</b> met de gegevens van {u}, ook de gebruikers. Daarna log je hier in met je account van de Active.', { u: esc(url) }), word: 'RESERVE', danger: true });
    if (pw === null) return;
    pair.disabled = true;
    try { await api('reserve_pair', { url, code: c, confirm: pw }); toast(L('Gekoppeld: de eerste kopie komt binnen een paar minuten')); } catch (ex) { toast(ex.message, 'err'); }
    pair.disabled = false;
    loadReserveSet();
  };
  // 1.429.0: slaat zichzelf op (de agents krijgen het adres bij hun volgende rapport)
  // 1.431.0: publieke adressen; het voorstel (je DDNS-naam) met één klik erbij
  const pubSave = async () => {
    const r = await api('reserve_pub_save', { pub: $('#rs-pub', box).value });
    const now = $('.rs-pub-now', box);
    if (now) now.innerHTML = rsPubList(r.pub);
    if (!r.suggest && $('#rs-pub-add', box)) $('#rs-pub-add', box).hidden = true;
  };
  autoSave($('.rs-pub-box', box), pubSave);
  const pubAdd = $('#rs-pub-add', box);
  if (pubAdd) pubAdd.onclick = async () => {
    const ta = $('#rs-pub', box);
    ta.value = [ta.value.trim(), pubAdd.textContent.replace('＋', '').trim()].filter(Boolean).join('\n');
    try { await pubSave(); autoKeep(ta); savedFlag(ta, true, '', true); } catch (ex) { savedFlag(ta, false, ex.message, true); toast(ex.message, 'err'); }
  };
  autoSave($('.rs-agent-box', box), () => api('reserve_agent_url', { url: $('#rs-agent-url', box).value.trim(), url_ext: ($('#rs-agent-url-ext', box) || { value: '' }).value.trim(), after: +$('#rs-agent-after', box).value || 3, takeover_min: +(($('#rs-takeover-min', box) || {}).value) || 5 }));
  const now = $('#rs-now', box);
  if (now) now.onclick = async () => {
    now.disabled = true;
    try { const r = await api('reserve_now', {}); if (r.message) toast(r.message); } catch (ex) { toast(ex.message, 'err'); }
    now.disabled = false;
    loadReserveSet();
  };
  const take = $('#rs-take', box);
  if (take) take.onclick = async () => {
    const pw = await askConfirm({ title: d.role === 'primary' ? L('Het werk overdragen aan de Standby?') : L('Nu het werk overnemen?'),
      text: d.role === 'primary' ? L('Deze server stopt met checks en meldingen en stuurt de agents naar de Standby (na hun ingestelde aantal pogingen). De Standby neemt het meteen over en houdt het tot je op Teruggeven klikt. Handig voor gepland onderhoud.')
        : L('De Standby neemt het werk meteen over. Is de Active bereikbaar, dan stopt die met checks en meldingen tot je op Teruggeven klikt; is hij weg, dan wacht de Standby niet de gewone 5 minuten.'),
      word: 'OVERNEMEN' });
    if (pw === null) return;
    take.disabled = true;
    try { await api('reserve_take', { confirm: pw }); toast(L('Overgedragen: de Standby doet nu het werk')); } catch (ex) { toast(ex.message, 'err'); }
    loadReserveSet();
  };
  const give = $('#rs-give', box);
  if (give) give.onclick = async () => {
    if (!confirm(L('Het werk teruggeven aan de Active? De Standby geeft het binnen een paar minuten terug, met de geschiedenis van deze periode.'))) return;
    give.disabled = true;
    try { await api('reserve_give', {}); toast(L('Teruggeven gestart: binnen een paar minuten doet de Active het werk weer')); } catch (ex) { toast(ex.message, 'err'); }
    loadReserveSet();
  };
  const own = $('#rs-own-notify', box);
  if (own) own.onchange = async () => {
    try {
      await api('reserve_own_notify', { on: own.checked });
      toast(own.checked ? L('E-mail en meldkanalen: eigen instelling op de Standby') : L('E-mail en meldkanalen volgen weer de Active (bij de volgende kopie)'));
      setTimeout(() => location.reload(), 900);   // de kaarten die je nu wel of niet kunt wijzigen
    } catch (ex) { toast(ex.message, 'err'); own.checked = !own.checked; }
  };
  const cs = $('#rs-cert-share', box);
  if (cs) cs.onchange = async () => {
    cs.disabled = true;
    try {
      const r = await api('reserve_cert_share', { on: cs.checked });
      toast(r.message || (cs.checked ? L('Het certificaat van de Active komt bij het volgende contact') : L('Deze Standby gebruikt weer een eigen certificaat')));
    } catch (ex) { toast(ex.message, 'err'); cs.checked = !cs.checked; }
    loadReserveSet();
  };
  const un = $('#rs-unpair', box);
  if (un) un.onclick = async () => {
    const pw = await askConfirm({ title: L('Standby ontkoppelen?'), text: d.role === 'primary' ? L('De Standby krijgt geen kopieën meer. De kopieën hier worden weggehaald.') : L('Deze RzSense haalt geen kopieën meer op. De gegevens blijven staan zoals ze nu zijn.'), word: 'ONTKOPPELEN', danger: true });
    if (pw === null) return;
    try { await api('reserve_unpair', { confirm: pw }); toast(L('Ontkoppeld')); } catch (ex) { toast(ex.message, 'err'); }
    loadReserveSet();
  };
}
