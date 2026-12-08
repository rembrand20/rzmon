// ---------------------------------------------------------------- 🔁 Overzetten naar de Go-agent (1.381.0)
// Op Servers → Servers en agents: per server hoe ver het overzetten is (nog bash, proef, klaar om over te nemen, de
// Go-agent doet het werk, volledig over), met een link naar de Agent Manager van die server. In de Agent Manager zelf:
// de statuschip (Running, Waiting, Stopped, Not connected), "volledig verbonden met de daemon sinds …" en de knop
// Bash-agent opruimen (na de bedenktijd).

let goMigAt = 0;

/** De statuschip bovenaan de Agent Manager, in de stijl van de containers */
function agentChip(s, age) {
  if (s.mode !== 'agent') return '';
  const tick = +s.tick || 60;
  const bye = s.bye && (!s.seen || s.bye >= s.seen);
  const [cls, txt, tip] = !s.seen ? ['fail', 'Not connected', L('nog nooit verbonden')]
    : bye ? ['stop', 'Stopped', L('de agent is netjes gestopt (uitgezet of herstart)')]
      : age !== null && age < Math.max(150, tick * 2.5) ? ['run', 'Running', L('rapporteert op tijd')]
        : age !== null && age < 600 ? ['pause', 'Waiting', L('het rapport is te laat')]
          : ['fail', 'Not connected', L('al meer dan 10 minuten geen rapport')];
  return `<span class="ct-l ${cls} al-chip" title="${esc(tip)}"><i></i>${txt}</span>`;
}

/** 1.407.0: welke agent het werk doet: de Go-agent als daemon, de Go-agent met een timer, of de bash-agent (met proef) */
function agentKindChip(s) {
  const k = {
    daemon: ['run', L('Daemon'), L('de Go-agent draait als daemon met workers')],
    go: ['pause', L('Go-agent'), L('de Go-agent doet het werk, maar zonder daemon (elke minuut een ronde met een timer)')],
    bash: ['stop', L('Bash-agent'), L('de klassieke bash-agent doet het werk')],
    bash_proof: ['stop', L('Bash + Go-proef'), L('de bash-agent doet het werk; de Go-agent draait als proef ernaast')],
  }[s.kind];
  if (!k) return '';
  const ha = s.update && s.update.via === 'ha' ? ' · HA' : '';
  return `<span class="ct-l ${k[0]} al-chip al-kind" title="${esc(k[2])}">${esc(k[1])}${ha}</span>`;
}

const goDays = (t) => Math.max(0, Math.floor((Date.now() - new Date(String(t).replace(' ', 'T')).getTime()) / 86400000));

/** 1.409.0: de Go-agent doet het rustig aan: de server is druk (wat wachtte er), of de schijf is bijna vol */
function agentCalmNote(s) {
  const c = s.calm;
  if (!c) return '';
  const parts = (c.skipped || []).map((x) => L(x)).join(', ');
  const busy = c.busy ? `🐢 <b>${L('Rustig aan')}</b> · ${L('de server is druk ({why})', { why: esc(c.why || '') })}${parts ? ` · ${L('wacht: {p}', { p: esc(parts) })}` : ''}
    <span class="muted small">${c.forced ? L('al 30 minuten druk: het werk gaat nu toch door') : L('na hooguit 30 minuten gaat het toch door')}</span>` : '';
  const disk = c.disk_low ? `<div class="warn-txt">💾 ${L('De schijf is bijna vol: de agent houdt zijn wachtrijen klein. Maak ruimte vrij.')}</div>` : '';
  return `<div class="al-go al-calm small">${busy}${disk}</div>`;
}

/** Onder de tegels: zelfstandig (volledig verbonden), of de Go-agent doet het werk met de bash-agent als terugval */
function agentGoNote(s) {
  const g = s.go;
  if (!g) return '';
  if (g.solo) {
    const n = goDays(g.solo);
    return `<div class="al-go ok">✔ <b>${L('Volledig verbonden met de daemon')}</b> ${L('sinds {t} ({n} dagen)', { t: esc(fmtDateTime(g.solo)), n })}
      <span class="muted">· ${L('geen bash-agent meer op deze server')}</span></div>`;
  }
  const c = g.cleanup || {};
  const failed = /^\S+ \S+ ✘/.test(c.last || '') || /✘/.test(c.last || '');
  return `<div class="al-go">🔁 <b>${L('De Go-agent doet het werk')}</b> ${g.since ? L('sinds {t}', { t: esc(fmtDateTime(g.since)) }) : ''}
    <span class="muted">· ${L('de bash-agent staat uit en klaar als terugval')}</span>
    <div class="al-go-act">${c.can && isAdmin() ? `<button type="button" class="btn small-btn" data-go-cleanup>🧹 ${L('Bash-agent opruimen')}</button>
      <span class="muted small">${L('Reservekopie, instellingen en sleutel naar de Go-agent, en de bash-agent weg. Daarna is er geen terugval meer.')}</span>`
      : `<span class="muted small">${esc(c.why || '')}</span>`}</div>
    ${failed ? `<div class="warn-txt small">${esc(c.last)}</div>` : ''}</div>`;
}

/** Het overzicht op Servers (hooguit eens per minuut opnieuw ophalen) */
async function loadGoMigrate(force = false) {
  const box = $('#go-migrate');
  if (!box || !isAdmin()) return;
  if (!force && Date.now() - goMigAt < 60000 && box.dataset.done) return;
  goMigAt = Date.now();
  let d;
  try { d = await api('go_overview'); } catch (ex) { box.innerHTML = `<p class="form-error">${esc(ex.message)}</p>`; return; }
  const hs = d.hosts || [];
  const linux = hs.filter((h) => !['windows', 'none'].includes(h.state));
  const n = (st) => hs.filter((h) => st.includes(h.state)).length;
  const row = (h) => {
    // Alleen de tekst voor de eigen stand uitrekenen (niet elke server heeft bv. een datum "volledig over")
    const make = {
      solo: () => ['✔', h.solo ? L('volledig over sinds {t}', { t: fmtDateTime(h.solo) }) : L('volledig over')],
      active: () => ['🔁', h.cleanup && h.cleanup.can ? L('de Go-agent doet het werk; de bash-agent kan opgeruimd worden') : L('de Go-agent doet het werk · {why}', { why: (h.cleanup && h.cleanup.why) || '' })],
      ready: () => ['🟢', L('klaar om over te nemen')],
      proof: () => ['🧪', h.pct !== null && h.pct !== undefined ? L('proef: {p}% gelijk ({r} van {n} rondes)', { p: dec(h.pct), r: h.rounds, n: h.need }) : L('proef loopt')],
      bash: () => ['·', L('bash-agent · proef nog niet gestart')],
      stays: () => ['⏸', L('blijft bash ({why})', { why: h.why || '' })],
      windows: () => ['⊞', L('Windows-service (al een Go-agent)')],
      none: () => ['○', L('nog niet verbonden')],
    }[h.state];
    const [ic, txt] = make ? make() : ['·', h.state];
    return `<li class="gm-row gm-${esc(h.state)}"><span class="gm-ic">${ic}</span><button type="button" class="linklike" data-gm-host="${h.id}">${esc(h.name)}</button>
      <span class="gm-t">${esc(txt)}</span></li>`;
  };
  const order = ['ready', 'active', 'proof', 'bash', 'solo', 'stays', 'windows', 'none'];
  box.dataset.done = '1';
  box.innerHTML = !linux.length ? `<p class="muted small">${L('Nog geen Linux-servers met een agent.')}</p>`
    : `<p class="small">${L('{s} van de {t} Linux-servers volledig over · {a} doet de Go-agent het werk · {r} klaar om over te nemen · {p} in de proef · {b} nog bash', {
      s: n(['solo']), t: linux.length, a: n(['active']), r: n(['ready']), p: n(['proof']), b: n(['bash']) })}</p>
      <ul class="gm-list">${[...hs].sort((a, b) => order.indexOf(a.state) - order.indexOf(b.state) || a.name.localeCompare(b.name)).map(row).join('')}</ul>`;
  $$('[data-gm-host]', box).forEach((b) => { b.onclick = () => { const h = findHost(+b.dataset.gmHost); if (h) agentInstructions(h); }; });
}
