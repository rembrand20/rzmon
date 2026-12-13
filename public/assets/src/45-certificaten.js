// ---------------------------------------------------------------- 1.388.0: Certificaten (SSL/TLS) op één plek
// Overzicht van alle certificaten van RzSense (het eigen certificaat, Let's Encrypt, eigen geüploade), de koppelingen
// (beheerpagina en agents), een eigen certificaat toevoegen (PEM of PFX) en verwijderen. Wat root nodig heeft, doet de
// hulpdienst: dan staat er "bezig" tot de uitkomst er is (certs_last).

let certsData = null;
let certsPoll = 0;

const certDay = (s) => (s ? fmtDay(String(s).slice(0, 10)) : '–');
const certDaysLeft = (s) => (s ? Math.floor((new Date(String(s).replace(' ', 'T')) - Date.now()) / 86400000) : null);
function certLeft(s) {
  const d = certDaysLeft(s);
  if (d === null) return '';
  const cls = d < 0 ? 'bad' : d <= 14 ? 'bad' : d <= 30 ? 'warn-txt' : 'muted';
  return `<span class="${cls}">${esc(d < 0 ? L('verlopen') : L('nog {n} dagen', { n: d }))}</span>`;
}

async function loadCerts() {
  const box = $('#certs-box');
  if (!box) return;
  try { certsData = await api('certs_overview'); } catch (ex) { box.innerHTML = `<p class="err-txt small">${esc(ex.message)}</p>`; return; }
  renderCerts();
  // Wacht er iets op de hulpdienst? Dan even opnieuw kijken
  clearTimeout(certsPoll);
  const busy = (certsData.last && certsData.last.pending && Date.now() / 1000 - certsData.last.at < 120) || certsData.uploads.some((u) => ['staged', 'deleting'].includes(u.state));
  if (busy) certsPoll = setTimeout(loadCerts, 3000);
}

/** 1.391.0: welke sleuteluitwisseling gebruikt https op deze server (post-quantum of klassiek)? */
function certPq(p) {
  if (!p) return '';
  const fb = p.fallback ? ' ' + L('Oudere browsers en agents vallen terug op X25519.') : '';
  if (p.state === 'pq') return `<div class="small ct-pq">🛡️ <b>${esc(L('Post-quantum'))}</b>: ${esc(L('https op poort {p} gebruikt X25519MLKEM768 als de browser of agent dat aanbiedt.', { p: p.port }))}${esc(fb)}</div>`;
  if (p.state === 'classic') return `<div class="small ct-pq">🔑 <b>${esc(L('Klassiek'))}</b>: ${esc(L('https op poort {p} gebruikt X25519, nog geen post-quantum. Daarvoor is OpenSSL 3.5 of nieuwer nodig (Rocky 10, of de nieuwste container).', { p: p.port }))}</div>`;
  return '';
}

function renderCerts() {
  const d = certsData, box = $('#certs-box');
  const use = (list) => list.map((u) => (u === 'admin' ? L('beheerpagina') : L('agents en nooddeur'))).join(', ');
  const st = { staged: L('wordt neergezet…'), deleting: L('wordt verwijderd…'), error: L('fout') };
  const rows = [];
  // 1.426.0: één kaart per taak. Poort 443 (agents en nooddeur): wat er nu echt staat, wie het gebruikt en wat vernieuwen doet
  const day = (t) => fmtDay(new Date(t * 1000).toISOString().slice(0, 10));
  const names = (list) => `${esc((list || []).slice(0, 4).join(', '))}${(list || []).length > 4 ? ' …' : ''}`;
  const ownKind = d.pki ? `🏛️ ${esc(L('RzPKI-certificaat'))} <span class="muted small">${esc(d.pki.label)} · ${esc(d.pki.issuer)}</span>`
    : d.own.custom ? `📄 ${esc(L('Eigen toegevoegd certificaat'))}` : `🔧 ${esc(L('Zelfgemaakt certificaat van RzSense'))} <span class="muted small">(${esc(L('zelf ondertekend'))})</span>`;
  const ownRenew = d.pki
    ? (d.pki.err ? `<span class="bad">⚠️ ${esc(d.pki.err)}</span> ` : d.pki.req ? `⏳ ${esc(L('Er wacht een aanvraag op goedkeuring in RzPKI.'))} ` : '')
      + esc(L('RzSense vraagt rond {a} zelf een nieuw aan bij RzPKI. Lukt dat niet, dan gaat hij vanaf {b} terug naar het zelfgemaakte certificaat, zodat de agents verbonden blijven.', { a: day(d.pki.renew_at), b: day(d.pki.fallback_at) }))
    : d.own.custom ? esc(L('Een eigen certificaat vernieuw je door een nieuw toe te voegen en dat te koppelen (hieronder).'))
      : esc(L('Vernieuwen maakt een nieuw zelfgemaakt certificaat; agents met een vastgezette vingerafdruk gaan vanzelf mee.'));
  const adminCur = d.admin === 'own' || (d.admin === '' && !d.le) ? null : d.admin === 'le' || d.admin === '' ? (d.le ? { label: 'Let\'s Encrypt · ' + d.le.domain, to: d.le.to } : null)
    : d.uploads.find((u) => `up:${u.id}` === d.admin) || null;
  // 1.427.0: wie welk certificaat echt gebruikt
  const m = d.more || { routes: [] };
  const by = (v) => m.routes.filter((r) => r.via === v).map((r) => r.name);
  const who = (list, text) => (list.length ? `<details class="ct-who"><summary>${esc(L(text, { n: list.length }))}</summary><span class="muted small">${esc(list.join(', '))}</span></details>` : '');
  const ownWho = who(by('own'), '{n} agents via het IP-adres');
  const selfLine = d.pki || d.own.custom ? `<div class="ct-task-row"><span class="muted small">🔧 ${esc(L('Zelfgemaakt'))}</span><span class="small muted">${esc(d.pki
    ? L('Niet in gebruik. RzSense maakt het opnieuw als terugval ({n} dagen voor het einde van het RzPKI-certificaat) of als je het kiest bij Koppelingen.', { n: 7 })
    : L('Niet in gebruik. RzSense maakt het opnieuw als je het kiest bij Koppelingen.'))}</span></div>` : '';
  const checkLine = `<div class="ct-task-row"><span class="muted small">${esc(L('Controle'))}</span><span class="small">${m.agent_ca && d.pki && m.root
    ? esc(L('De agents controleren dit certificaat met de root van RzPKI ({c}, geldig tot {d}).', { c: m.root.subject, d: day(m.root.to) }))
    : esc(L('De agents zetten de vingerafdruk van dit certificaat vast.'))}</span></div>`;
  const sbLine = m.standby ? `<div class="ct-task-row"><span class="muted small">${esc(L('Standby'))}</span><span class="small">${esc(m.standby.role === 'primary'
    ? (m.standby.share ? L('De Standby gebruikt een kopie van dit certificaat.') : L('De Standby heeft een eigen certificaat.'))
    : (m.standby.share ? L('Dit is een kopie van het certificaat van de Active.') : L('Deze Standby heeft een eigen certificaat.')))}</span></div>` : '';
  const noCert = [who(by('http'), '🔓 {n} agents via http (geen certificaat; de berichten zijn wel versleuteld)'),
    who(by('relay'), '🔁 {n} agents via een relay (de relay heeft een eigen certificaat)'), who(by('other'), '❔ {n} agents: route nog onbekend')].filter(Boolean).join('');
  const mt = m.mtls ? `<div class="ct-task"><div class="ct-task-h">🔑 ${esc(L('Clientcertificaten van de agents'))} <span class="muted small">mTLS · ${esc(m.mtls.mode === 'enforce' ? L('Controleren') : L('Meten'))}</span></div>
      <p class="small muted">${esc(L('Elke agent laat met een eigen certificaat van RzPKI zien wie hij is. De sleutel blijft op de agent. Alleen voor agents via het IP-adres (poort 443).'))}</p>
      <div class="ct-task-row"><span class="muted small">${esc(L('In gebruik'))}</span><span>${esc(L('{n} van {t} agents hebben er een', { n: m.mtls.with, t: m.mtls.total }))} <span class="muted small">· ${esc(L('{n} gemeten als goed', { n: m.mtls.ok }))}</span></span></div>
      ${m.mtls.first ? `<div class="ct-task-row"><span class="muted small">${esc(L('Geldig tot'))}</span><span>${esc(L('eerste verloopt {d}', { d: day(m.mtls.first) }))} <span class="muted small">· ${esc(L('RzSense vernieuwt ze zelf'))}</span></span></div>` : ''}
      <p class="small muted">${esc(L('Per agent: zie de kaart RzPKI.'))}</p></div>` : '';
  const rootBox = m.root ? `<p class="small ct-root">🏛️ <b>${esc(L('Root van RzPKI'))}</b>: ${esc(m.root.subject)} · ${esc(L('geldig tot {d}', { d: day(m.root.to) }))} · <code class="small">${esc(String(m.root.fp).slice(0, 16))}…</code><br>
    <span class="muted">${esc(L('Hiermee controleren de agents RzSense (als dat aan staat) en controleert de webserver de clientcertificaten. De root zelf staat in RzPKI; RzSense heeft alleen het openbare deel.'))}</span></p>` : '';
  const tasks = `<div class="ct-tasks">
    <div class="ct-task"><div class="ct-task-h">🚪 ${esc(L('Agents en nooddeur'))} <span class="muted small">${esc(L('poort 443, https op het IP-adres van RzSense'))}</span></div>
      <p class="small muted">${esc(L('Hiermee controleren de agents dat ze echt met RzSense praten, en het is het certificaat van de nooddeur. Je browser vertrouwt het meestal niet; dat hoeft ook niet.'))}</p>
      <div class="ct-task-row"><span class="muted small">${esc(L('In gebruik'))}</span><span>${ownKind}<div class="muted small">${names(d.own.names)}</div></span></div>
      <div class="ct-task-row"><span class="muted small">${esc(L('Geldig tot'))}</span><span>${certDay(d.own.to)} ${certLeft(d.own.to)}${d.own.pinned ? ` <span class="muted small">· ${esc(L('{n} agents vastgezet', { n: d.own.pinned }))}</span>` : ''}</span></div>
      <div class="ct-task-row"><span class="muted small">${esc(L('Gebruikt door'))}</span><span class="small">${ownWho || esc(L('nog geen agents via het IP-adres'))}<div class="muted">${esc(L('en de nooddeur (https op het IP-adres)'))}</div></span></div>
      ${checkLine}
      <div class="ct-task-row"><span class="muted small">${esc(L('Vernieuwen'))}</span><span class="small">${ownRenew}</span></div>
      ${selfLine}${sbLine}
      ${d.own.next ? `<p class="small">⏳ ${esc(L('Nieuw certificaat klaargezet voor de agents: RzSense wisselt zodra alle agents de nieuwe vingerafdruk hebben (uiterlijk {d}).', { d: day(d.own.next.deadline) }))}</p>` : ''}
      <div class="btn-row"><button type="button" class="btn small-btn" data-cert-own>🔎 ${esc(L('Details'))}</button>
        ${d.pki ? `<button type="button" class="btn small-btn" data-cert-pki-renew>🔄 ${esc(L('Vernieuwen bij RzPKI'))}</button>` : ''}</div></div>
    <div class="ct-task"><div class="ct-task-h">🌐 ${esc(L('Beheerpagina'))} <span class="muted small">${esc(d.admin_domain || L('(nog geen beheeradres)'))}</span></div>
      <p class="small muted">${esc(L('Voor je browser, op je beheeradres. Dit moet een certificaat zijn dat je browser vertrouwt, zoals Let\'s Encrypt.'))}</p>
      <div class="ct-task-row"><span class="muted small">${esc(L('In gebruik'))}</span><span>${adminCur ? esc(adminCur.label) : `<span class="muted">${esc(L('geen domeincertificaat (alleen via je reverse proxy)'))}</span>`}</span></div>
      ${adminCur ? `<div class="ct-task-row"><span class="muted small">${esc(L('Geldig tot'))}</span><span>${certDay(adminCur.to)} ${certLeft(adminCur.to)}</span></div>` : ''}
      <div class="ct-task-row"><span class="muted small">${esc(L('Gebruikt door'))}</span><span class="small">${esc(L('je browser'))}${by('ca').length ? who(by('ca'), '{n} agents via je beheeradres of proxy (een publiek certificaat)') : ''}</span></div></div>
    ${mt}
  </div>
  ${noCert ? `<div class="ct-nocert small">${noCert}</div>` : ''}
  ${rootBox}`;
  if (d.le) {
    rows.push(`<tr><td><b>Let's Encrypt</b><div class="muted small">${esc(d.le.domain)}</div></td>
      <td>${esc(d.admin === '' || d.admin === 'le' ? L('beheerpagina') : L('niet gekoppeld'))}</td>
      <td>${certDay(d.le.to)} ${certLeft(d.le.to)}</td>
      <td class="ct-acts"><button type="button" class="btn small-btn danger-txt" data-cert-le-del>🗑 ${esc(L('Verwijderen'))}</button></td></tr>`);
  }
  d.uploads.forEach((u) => rows.push(`<tr><td><b>${esc(u.label)}</b>${u.self ? ` <span class="muted small">(${esc(L('zelf ondertekend'))})</span>` : ''}
      <div class="muted small">${esc(u.names.slice(0, 4).join(', '))}${u.names.length > 4 ? ' …' : ''}${u.issuer ? ' · ' + esc(u.issuer) : ''}</div>
      ${u.state === 'error' ? `<div class="bad small">${esc(u.error)}</div>` : ''}</td>
    <td>${u.state !== 'ready' ? `<span class="muted">${esc(st[u.state] || u.state)}</span>` : u.used.length ? esc(use(u.used)) : `<span class="muted">${esc(L('niet gekoppeld'))}</span>`}</td>
    <td>${certDay(u.to)} ${certLeft(u.to)}</td>
    <td class="ct-acts">${u.used.length ? '' : `<button type="button" class="btn small-btn danger-txt" data-cert-del="${u.id}" ${['staged', 'deleting'].includes(u.state) ? 'disabled' : ''}>🗑 ${esc(L('Verwijderen'))}</button>`}</td></tr>`));
  const ready = d.uploads.filter((u) => u.state === 'ready');
  const unused = d.uploads.filter((u) => !u.used.length && !['staged', 'deleting'].includes(u.state));   // 1.424.0
  const optAdmin = [['', L('Automatisch (Let\'s Encrypt als die er is)')], ...(d.le ? [['le', 'Let\'s Encrypt · ' + d.le.domain]] : []), ['own', L('Geen domeincertificaat (alleen het eigen certificaat van RzSense)')],
    ...ready.map((u) => [`up:${u.id}`, u.label + ' · ' + L('geldig tot {d}', { d: certDay(u.to) })])];
  const optAgents = [['own', L('Zelfgemaakt certificaat van RzSense')], ...ready.map((u) => [`up:${u.id}`, u.label + ' · ' + L('geldig tot {d}', { d: certDay(u.to) })])];
  const sel = (id, opts, cur) => `<select id="${id}">${opts.map(([v, l]) => `<option value="${esc(v)}" ${v === cur ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select>`;
  const last = d.last && !d.last.pending && Date.now() / 1000 - d.last.at < 600
    ? `<p class="small ${d.last.ok ? 'good-txt' : 'bad'}">${d.last.ok ? '✔ ' + esc(d.last.prepared ? L('Klaargezet: de agents krijgen eerst de nieuwe vingerafdruk.') : L('Gelukt.')) : '⚠️ ' + esc(d.last.error)}</p>`
    : d.last && d.last.pending ? `<p class="small muted">⏳ ${esc(L('De hulpdienst is bezig…'))}</p>` : '';
  box.innerHTML = `${tasks}
    <h3 class="set-sub">📜 ${esc(L('Alle certificaten op deze server'))}</h3>
    ${rows.length ? `<div class="table-scroll"><table class="ct-table"><thead><tr><th>${esc(L('Certificaat'))}</th><th>${esc(L('Gebruikt voor'))}</th><th>${esc(L('Geldig tot'))}</th><th></th></tr></thead>
      <tbody>${rows.join('')}</tbody></table></div>` : `<p class="muted small">${esc(L('Nog geen andere certificaten.'))}</p>`}
    ${certPq(d.pq)}
    ${last}
    <h3 class="set-sub">🔗 ${esc(L('Koppelingen'))}</h3>
    <div class="ct-binds">
      <label>${esc(L('Beheerpagina'))} <span class="muted small">${esc(d.admin_domain ? d.admin_domain : L('(nog geen beheeradres)'))}</span>${sel('ct-admin', optAdmin, d.admin)}</label>
      <label>${esc(L('Agents en nooddeur'))} <span class="muted small">${esc(L('in twee stappen: eerst de vingerafdruk naar de agents'))}</span>${sel('ct-agents', optAgents, d.agents)}</label>
    </div>
    <div class="ct-foot"><button type="button" class="btn primary" id="ct-add">＋ ${esc(L('Eigen certificaat toevoegen'))}</button>
      ${unused.length ? `<button type="button" class="btn" id="ct-clean">🧹 ${esc(L('Ongebruikte opruimen ({n})', { n: unused.length }))}</button>` : ''}
      ${d.cleanup ? `<span class="muted small">⏳ ${esc(L('Nog {n} op te ruimen (één per minuut)', { n: d.cleanup }))}</span>` : ''}
      ${d.via === 'cli' ? `<span class="warn-txt small">${esc(L('Zonder hulpdienst kan dit alleen in de terminal (sudo bash install/install-helper.sh installeert de hulpdienst).'))}</span>` : ''}</div>`;
  $('[data-cert-own]', box).onclick = () => agentCertDialog();
  const pr = $('[data-cert-pki-renew]', box);
  if (pr) pr.onclick = () => pkiCertRenew();
  $$('[data-cert-del]', box).forEach((b) => (b.onclick = () => certDelete(+b.dataset.certDel)));
  const le = $('[data-cert-le-del]', box);
  if (le) le.onclick = () => certLeDelete();
  $('#ct-add').onclick = () => certAddDialog();
  const cl = $('#ct-clean');
  if (cl) cl.onclick = () => certCleanup(unused);
  $('#ct-admin').onchange = (e) => certBind('admin', e.target);
  $('#ct-agents').onchange = (e) => certBind('agents', e.target);
}

async function certBind(what, el) {
  const label = el.options[el.selectedIndex].textContent;
  const pw = await askConfirm({ title: what === 'admin' ? L('Beheerpagina koppelen aan: {c}?', { c: label }) : L('Agents koppelen aan: {c}?', { c: label }),
    text: what === 'admin' ? L('De webserver krijgt het nieuwe certificaat en wordt opnieuw geladen. Gaat de test mis, dan blijft alles zoals het was.')
      : (el.value === 'own' && certsData.pki ? L('Let op: het RzPKI-certificaat stopt dan voor de agents. RzSense maakt een nieuw zelfgemaakt certificaat, en de agents controleren RzSense weer met de vingerafdruk in plaats van de root van RzPKI. Bij de volgende vernieuwing door RzPKI koppelt RzSense het RzPKI-certificaat weer, tenzij je het servercertificaat via RzPKI uitzet.') + ' ' : '')
        + L('Eerst krijgen alle agents de nieuwe vingerafdruk; pas als ze die hebben (of na 7 dagen) gebruikt RzSense het nieuwe certificaat. Zonder vastgezette agents wisselt RzSense meteen.'),
    word: 'KOPPELEN', ok: '🔗 ' + L('Koppelen') });
  if (pw === null) { renderCerts(); return; }
  try {
    const r = await api('cert_bind', { what, to: el.value, confirm: pw });
    toast(r.pending ? L('De hulpdienst koppelt het certificaat…') : r.cli ? L('Voer op de server uit: {c}', { c: r.cli }) : L('Gekoppeld'));
  } catch (ex) { toast(ex.message, 'err'); }
  loadCerts();
}

async function certDelete(id) {
  const u = certsData.uploads.find((x) => x.id === id);
  const pw = await askConfirm({ title: L('{c} verwijderen?', { c: u ? u.label : '' }), text: L('Het certificaat en de sleutel worden van de server gehaald. Dit kan niet ongedaan worden gemaakt.'),
    word: 'VERWIJDEREN', danger: true, ok: '🗑 ' + L('Verwijderen') });
  if (pw === null) return;
  try { const r = await api('cert_delete', { id, confirm: pw }); toast(r.pending ? L('De hulpdienst verwijdert het certificaat…') : L('Verwijderd')); } catch (ex) { toast(ex.message, 'err'); }
  loadCerts();
}

// 1.424.0: alle certificaten die nergens aan gekoppeld zijn in één keer opruimen
async function certCleanup(list) {
  const names = list.slice(0, 8).map((u) => `<li>${esc(u.label)} <span class="muted small">${esc(L('geldig tot {d}', { d: certDay(u.to) }))}</span></li>`).join('');
  const pw = await askConfirm({ title: L('{n} ongebruikte certificaten opruimen?', { n: list.length }),
    text: `${esc(L('Deze certificaten zijn nergens aan gekoppeld. Certificaat en sleutel worden van de server gehaald; dit kan niet ongedaan worden gemaakt. Wat gekoppeld is, blijft.'))}<ul class="small">${names}${list.length > 8 ? `<li class="muted">${esc(L('en nog {n}', { n: list.length - 8 }))}</li>` : ''}</ul>`,
    word: 'OPRUIMEN', danger: true, ok: '🧹 ' + L('Opruimen') });
  if (pw === null) return;
  try {
    const r = await api('certs_cleanup', { confirm: pw });
    toast(r.pending ? L('De hulpdienst ruimt {n} certificaten op, één per minuut', { n: r.n }) : L('{n} certificaten opgeruimd', { n: r.n }));
  } catch (ex) { toast(ex.message, 'err'); }
  loadCerts();
}

async function certLeDelete() {
  const pw = await askConfirm({ title: L('Let\'s Encrypt-certificaat verwijderen?'),
    text: L('De beheerpagina gaat terug naar het eigen certificaat van RzSense (je browser waarschuwt dan weer). Het certificaat wordt alleen weggehaald, niet ingetrokken. Later opnieuw aanvragen kan altijd.'),
    word: 'LOSKOPPELEN', danger: true, ok: '🗑 ' + L('Verwijderen') });
  if (pw === null) return;
  try { await api('le_request', { what: 'remove', confirm: pw }); toast(L('Let\'s Encrypt wordt verwijderd…')); } catch (ex) { toast(ex.message, 'err'); }
  setTimeout(loadCerts, 3000);
}

/** Eigen certificaat toevoegen: PEM (plakken of bestanden kiezen) of PFX met wachtwoord */
function certAddDialog() {
  modal({
    title: '＋ ' + L('Eigen certificaat toevoegen'),
    wide: true,
    body: `<div class="seg ct-kind" role="tablist"><button type="button" class="seg-btn active" data-ct-kind="pem">PEM</button><button type="button" class="seg-btn" data-ct-kind="pfx">PFX / P12</button></div>
      <label>${esc(L('Naam'))} <span class="muted small">${esc(L('(voor jezelf, bv. "wildcard 2026")'))}</span><input name="label" maxlength="100"></label>
      <div class="ct-pem">
        <label>${esc(L('Certificaat en keten'))} <span class="muted small">${esc(L('(-----BEGIN CERTIFICATE----- …; eerst je certificaat, dan de tussencertificaten)'))}</span>
          <textarea name="pem" rows="6" spellcheck="false" class="mono"></textarea></label>
        <input type="file" accept=".pem,.crt,.cer,.txt" data-ct-file="pem">
        <label>${esc(L('Sleutel'))} <span class="muted small">${esc(L('(PEM: begint met BEGIN PRIVATE KEY)'))}</span>
          <textarea name="key" rows="5" spellcheck="false" class="mono" autocomplete="off"></textarea></label>
        <input type="file" accept=".pem,.key,.txt" data-ct-file="key">
      </div>
      <div class="ct-pfx" hidden>
        <label>${esc(L('PFX- of P12-bestand'))}<input type="file" accept=".pfx,.p12" data-ct-pfx></label>
        <input type="hidden" name="pfx">
      </div>
      <label>${esc(L('Wachtwoord'))} <span class="muted small">${esc(L('(van het PFX-bestand of de versleutelde sleutel; anders leeg)'))}</span><input name="pass" type="password" autocomplete="off"></label>
      <p class="muted small">${esc(L('RzSense controleert of de sleutel bij het certificaat hoort, of het niet verlopen is en welke namen erin staan. De sleutel komt nooit in de database en nooit terug in de browser.'))}</p>
      ${confirmField('TOEVOEGEN')}`,
    buttons: [{ label: L('Annuleren'), onClick: () => $('#modal').close() }, { label: L('Toevoegen'), cls: 'primary', submit: true }],
    onSubmit: async (d) => {
      const kind = $('#modal-body [data-ct-kind].active').dataset.ctKind;
      const r = await api('cert_upload', { label: d.label, pem: kind === 'pem' ? d.pem : '', key: kind === 'pem' ? d.key : '', pfx: kind === 'pfx' ? d.pfx : '', pass: d.pass, confirm: d.confirm });
      toast(r.pending ? L('Toegevoegd; de hulpdienst zet het neer') : L('Toegevoegd'));
      (r.warn || []).forEach((w) => toast('⚠️ ' + w, 'warn'));
      loadCerts();
    },
  });
  const body = $('#modal-body'), sig = { signal: modalSignal() };
  body.addEventListener('click', (e) => {
    const b = e.target.closest('[data-ct-kind]');
    if (!b) return;
    $$('[data-ct-kind]', body).forEach((x) => x.classList.toggle('active', x === b));
    $('.ct-pem', body).hidden = b.dataset.ctKind !== 'pem';
    $('.ct-pfx', body).hidden = b.dataset.ctKind !== 'pfx';
  }, sig);
  body.addEventListener('change', async (e) => {
    const f = e.target.files && e.target.files[0];
    if (!f) return;
    if (f.size > 200000) { toast(L('Te groot: hooguit 200 kB'), 'err'); e.target.value = ''; return; }
    if (e.target.dataset.ctFile) {
      $(`[name="${e.target.dataset.ctFile}"]`, body).value = await f.text();
    } else if (e.target.hasAttribute('data-ct-pfx')) {
      const buf = new Uint8Array(await f.arrayBuffer());
      let s = '';
      for (let i = 0; i < buf.length; i += 0x8000) s += String.fromCharCode.apply(null, buf.subarray(i, i + 0x8000));
      $('[name="pfx"]', body).value = btoa(s);
    }
  }, sig);
}
