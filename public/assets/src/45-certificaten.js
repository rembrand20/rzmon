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
  const use = (list) => list.map((u) => (u === 'admin' ? L('beheerpagina') : L('agents'))).join(', ');
  const st = { staged: L('wordt neergezet…'), deleting: L('wordt verwijderd…'), error: L('fout') };
  const rows = [];
  // Het eigen certificaat van RzSense (of het eigen certificaat dat de agents nu gebruiken)
  rows.push(`<tr><td><b>${esc(d.own.custom ? L('Eigen certificaat (in gebruik voor de agents)') : L('Eigen certificaat van RzSense'))}</b>
      <div class="muted small">${esc((d.own.names || []).slice(0, 4).join(', '))}${(d.own.names || []).length > 4 ? ' …' : ''}</div></td>
    <td>${esc(L('agents, nooddeur'))}${d.own.pinned ? ` <span class="muted small">(${esc(L('{n} agents vastgezet', { n: d.own.pinned }))})</span>` : ''}</td>
    <td>${certDay(d.own.to)} ${certLeft(d.own.to)}</td>
    <td class="ct-acts"><button type="button" class="btn small-btn" data-cert-own>🔎 ${esc(L('Bekijken en vernieuwen'))}</button></td></tr>`);
  if (d.own.next) {
    rows.push(`<tr class="ct-next"><td colspan="4">⏳ ${esc(L('Nieuw certificaat klaargezet voor de agents: RzSense wisselt zodra alle agents de nieuwe vingerafdruk hebben (uiterlijk {d}).', { d: fmtDay(new Date(d.own.next.deadline * 1000).toISOString().slice(0, 10)) }))}</td></tr>`);
  }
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
  const optAgents = [['own', L('Eigen certificaat van RzSense')], ...ready.map((u) => [`up:${u.id}`, u.label + ' · ' + L('geldig tot {d}', { d: certDay(u.to) })])];
  const sel = (id, opts, cur) => `<select id="${id}">${opts.map(([v, l]) => `<option value="${esc(v)}" ${v === cur ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select>`;
  const last = d.last && !d.last.pending && Date.now() / 1000 - d.last.at < 600
    ? `<p class="small ${d.last.ok ? 'good-txt' : 'bad'}">${d.last.ok ? '✔ ' + esc(d.last.prepared ? L('Klaargezet: de agents krijgen eerst de nieuwe vingerafdruk.') : L('Gelukt.')) : '⚠️ ' + esc(d.last.error)}</p>`
    : d.last && d.last.pending ? `<p class="small muted">⏳ ${esc(L('De hulpdienst is bezig…'))}</p>` : '';
  box.innerHTML = `<div class="table-scroll"><table class="ct-table"><thead><tr><th>${esc(L('Certificaat'))}</th><th>${esc(L('Gebruikt voor'))}</th><th>${esc(L('Geldig tot'))}</th><th></th></tr></thead>
      <tbody>${rows.join('')}</tbody></table></div>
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
      : L('Eerst krijgen alle agents de nieuwe vingerafdruk; pas als ze die hebben (of na 7 dagen) gebruikt RzSense het nieuwe certificaat. Zonder vastgezette agents wisselt RzSense meteen.'),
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
