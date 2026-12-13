// ---------------------------------------------------------------- 1.421.0: RzPKI (certificaten voor de agents)
// Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → RzPKI: het adres en de API-token van RzPKI, de root
// (plakken en de vingerafdruk bevestigen), en drie schakelaars: servercertificaat, agents controleren met de root, en
// een clientcertificaat per agent (mTLS: uit, meten of controleren). Onderaan per agent hoe het ervoor staat.

let pkiData = null;

async function loadPki() {
  const box = $('#pki-box');
  if (!box) return;
  try { pkiData = await api('pki_info'); } catch (ex) { box.innerHTML = `<p class="err-txt small">${esc(ex.message)}</p>`; return; }
  renderPki();
}

const pkiWhen = (t) => (t ? fmtDay(new Date(t * 1000).toISOString().slice(0, 10)) : '–');

// 1.424.1: niet op de root? Dan laten zien hoe de agent RzSense wél controleert (zijn adres bepaalt dat)
function pkiVia(v) {
  const m = {
    ca: ['good-txt', '✔ ' + L('publiek certificaat'), L('Deze agent rapporteert via een adres met een publiek vertrouwd certificaat (bv. Let\'s Encrypt van je reverse proxy). Hij controleert dat zoals een browser; de root en de vingerafdruk zijn dan niet nodig.')],
    relay: ['muted', L('vingerafdruk (via relay)'), L('Deze agent rapporteert via een relay en controleert die relay met de vingerafdruk van de relay.')],
    http: ['warn-txt', '⚠️ ' + L('http, zonder TLS'), L('Deze agent rapporteert via http. De gegevens zijn wel versleuteld, maar het adres heeft geen certificaat. Gebruik liever https.')],
    other: ['warn-txt', '⚠️ ' + L('onbekend certificaat'), L('Het adres van deze agent geeft een certificaat dat niet van RzSense is en niet publiek vertrouwd. Kijk welk adres de agent gebruikt (MONITOR_URL in /etc/default/rzmon-agent).')],
    err: ['warn-txt', '⚠️ ' + L('adres niet bereikbaar'), L('RzSense kon het adres van deze agent niet controleren.')],
  }[v];
  if (!m) return `<span class="muted" title="${esc(L('De agent controleert het eigen certificaat van RzSense met de vingerafdruk.'))}">${esc(L('vingerafdruk'))}</span>`;
  return `<span class="${m[0]}" title="${esc(m[2])}">${esc(m[1])}</span>`;
}

function pkiAgentRows(d) {
  if (!d.agents.length) return `<p class="muted small">${esc(L('Nog geen agents.'))}</p>`;
  const ca = (a) => a.relay ? `<span class="muted" title="${esc(L('Het doorstuurprogramma van de relay controleert RzSense met de vingerafdruk; de agents achter de relay controleren de relay met zijn eigen vingerafdruk.'))}">${esc(L('vingerafdruk (relay)'))}</span>`
    : !a.can ? `<span class="muted">${esc(L('agent te oud'))}</span>`
    : a.ca === 'ok' ? `<span class="good-txt">✔ ${esc(L('root'))}</span>`
      : a.ca === 'fail' ? `<span class="warn-txt">⚠️ ${esc(L('terugval op vingerafdruk'))}</span>` : pkiVia(a.via);
  const cert = (a) => a.err ? `<span class="bad">${esc(a.err)}</span>`
    : a.pending ? `<span class="muted">⏳ ${esc(L('wordt aangevraagd'))}</span>`
      : a.cert ? `${a.cert.installed ? '✔' : '⏳'} ${esc(L('tot {d}', { d: pkiWhen(a.cert.until) }))}` : '<span class="muted">–</span>';
  const mt = { ok: `<span class="good-txt">✔ ${esc(L('goed'))}</span>`, none: `<span class="muted">${esc(L('geen'))}</span>`, other: `<span class="bad">${esc(L('ander certificaat'))}</span>`, bad: `<span class="bad">${esc(L('ongeldig'))}</span>`, revoked: `<span class="bad">🚫 ${esc(L('ingetrokken'))}</span>` };
  return `<div class="table-scroll"><table class="ct-table"><thead><tr><th>${esc(L('Server'))}</th><th>${esc(L('Certificaat van RzSense'))}</th><th>${esc(L('Clientcertificaat'))}</th><th>mTLS</th></tr></thead><tbody>
    ${d.agents.map((a) => `<tr><td>${esc(a.name)}</td><td>${ca(a)}</td><td>${cert(a)}</td><td>${mt[a.mtls] || '<span class="muted">–</span>'}${a.mtls && a.mtls_at && a.mtls_at < Date.now() / 1000 - 1200 ? `<br><span class="muted small" title="${esc(L('Niet meer gemeten: de agent rapporteert niet via de poort met het eigen certificaat, of mTLS staat uit'))}">${esc(ago(new Date(a.mtls_at * 1000).toISOString()))}</span>` : ''}</td></tr>`).join('')}</tbody></table></div>`;
}

const pkiStamp = (t) => new Date(t * 1000).toLocaleString(LOCALE, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });

// 1.425.0: intrekken in RzPKI (wachtrij en laatst ingetrokken) en de CRL bij mTLS
function pkiRevokeInfo(d) {
  const r = d.revoke;
  const crl = r.crl && d.mtls !== 'off' ? (r.crl.at && !r.crl.err
    ? `<p class="small good-txt">✔ ${esc(L('RzSense controleert clientcertificaten met de intrekkingslijst (CRL) van RzPKI: {n} ingetrokken, bijgewerkt {d}.', { n: r.crl.count, d: pkiStamp(r.crl.at) }))}</p>`
    : `<p class="small warn-txt">⚠️ ${esc(L('De intrekkingslijst (CRL) van RzPKI is niet bijgewerkt'))}${r.crl.err ? ': ' + esc(r.crl.err) : ''}${r.crl.at ? ' (' + esc(L('laatste goede: {d}', { d: pkiStamp(r.crl.at) })) + ')' : ''}</p>`) : '';
  if (!r.on && !r.count && !r.log.length) return crl ? `<h3 class="set-sub">🚫 ${esc(L('Intrekken'))}</h3>${crl}` : '';
  const why = (x) => (x.reason === 5 ? L('niet meer in gebruik') : L('vervangen'));
  const wait = (s) => (s >= 3600 ? L('over {n} uur', { n: Math.ceil(s / 3600) }) : s > 0 ? L('over {n} min', { n: Math.ceil(s / 60) }) : L('nu'));
  const st = { revoked: '✔ ' + L('ingetrokken'), expired: L('al verlopen'), skip: L('niet gevonden in RzPKI') };
  const q = r.count ? `<p class="small">⏳ ${esc(L('Wacht op intrekken ({n}):', { n: r.count }))}</p><ul class="small pki-rv">${r.queue.map((x) => `<li>${esc(x.what)} · <span class="mono">${esc(x.serial)}</span> · ${esc(why(x))} · ${esc(r.on ? wait(x.wait) : L('schakelaar staat uit'))}${x.tries ? ' · ' + esc(L('{n}× mislukt', { n: x.tries })) : ''}</li>`).join('')}</ul>` : '';
  const log = r.log.length ? `<details class="small"><summary>${esc(L('Laatst ingetrokken'))}</summary><ul class="pki-rv">${r.log.map((x) => `<li>${esc(pkiStamp(x.at))} · ${esc(x.what)} · <span class="mono">${esc(x.serial)}</span> · ${esc(st[x.st] || x.st)}</li>`).join('')}</ul></details>` : '';
  const err = r.err ? `<p class="small bad">⚠️ ${esc(r.err)}${r.pause ? ' · ' + esc(L('opnieuw over {n} min', { n: Math.ceil(r.pause / 60) })) : ''}</p>` : '';
  return `<h3 class="set-sub">🚫 ${esc(L('Intrekken'))}</h3>${err}${q}${log}${crl}`;
}

function renderPki() {
  const d = pkiData, box = $('#pki-box');
  const sw = (name, on, label, hint) => `<label class="switch"><input type="checkbox" name="${name}" ${on ? 'checked' : ''}><span></span> <span><b>${esc(label)}</b> <span class="hint">${esc(hint)}</span></span></label>`;
  const t = d.test;
  const test = !t ? '' : t.ok ? `<p class="small good-txt">✔ ${esc(L('Verbonden als {u} ({r}){a}', { u: t.user, r: t.role, a: t.auto ? ', ' + L('keurt zelf goed') : '' }))}</p>${t.warn ? `<p class="small warn-txt">⚠️ ${esc(t.warn)}</p>` : ''}`
    : `<p class="small bad">⚠️ ${esc(t.error)}</p>`;
  const srv = d.srv.cert ? `${esc(d.srv.cert.label)} · ${esc(L('geldig tot {d}', { d: certDay(d.srv.cert.to) }))} · ${esc(d.srv.cert.bound ? L('gekoppeld aan de agents') : d.srv.cert.state !== 'ready' ? L('wordt neergezet…') : L('wordt gekoppeld…'))}`
    : d.srv.req ? esc(L('Aanvraag #{n} wacht op goedkeuring in RzPKI', { n: d.srv.req })) : esc(L('nog geen'));
  const web = d.web ? { ok: '✔ ' + L('de webserver vraagt om een clientcertificaat'), off: L('de webserver vraagt niet om een clientcertificaat'), pending: '⏳ ' + L('de hulpdienst is bezig…'), error: '⚠️ ' + (d.web.error || L('fout')) }[d.web.state] || '' : '';
  box.innerHTML = `<form id="pki-form" class="pki-form" autocomplete="off">
      <label>${esc(L('Adres van RzPKI'))} <span class="hint">${esc(L('(https://…, zoals je RzPKI in de browser opent)'))}</span><input name="url" value="${esc(d.url)}" placeholder="https://pki.thuis.lan" spellcheck="false"></label>
      <label>${esc(L('API-token'))} <span class="hint">${esc(L('(RzPKI → Tokens; met "automatisch goedkeuren" gaat het vanzelf)'))}</span><input name="token" type="password" placeholder="${d.token ? '••••••••' : 'rzp_…'}" autocomplete="new-password" spellcheck="false"></label>
      <label>${esc(L('Rootcertificaat van RzPKI'))} <span class="hint">${esc(L('(plakken: -----BEGIN CERTIFICATE----- …; RzSense haalt het nooit zelf op)'))}</span>
        <textarea name="root" rows="${d.root ? 2 : 5}" class="mono" spellcheck="false" placeholder="${esc(d.root ? L('Laat leeg om de huidige root te houden') : '-----BEGIN CERTIFICATE-----')}"></textarea></label>
      <p class="small"><button type="button" class="btn" id="pki-root-up">📤 ${esc(L('Rootcertificaat uploaden'))}</button>
        <input type="file" id="pki-root-file" accept=".crt,.pem,.cer,.der,.ca-bundle,application/x-x509-ca-cert,application/pkix-cert" hidden>
        <span class="hint">${esc(L('(.crt, .pem, .cer of .der; ook een bundel met de keten. Je ziet eerst de vingerafdruk, daarna is hij meteen actief.)'))}</span></p>
      ${d.root ? `<p class="small">🔐 ${esc(d.root.subject)} · ${esc(L('geldig tot {d}', { d: pkiWhen(d.root.to) }))}<br><span class="mono muted">SHA-256 ${esc(d.root.fp.replace(/(..)(?!$)/g, '$1:'))}</span></p>` : ''}
      <div class="pki-tpl"><label>${esc(L('Sjabloon servercertificaat'))}<input name="tpl_server" value="${esc(d.tpl_server)}" spellcheck="false"></label>
        <label>${esc(L('Sjabloon clientcertificaat'))}<input name="tpl_agent" value="${esc(d.tpl_agent)}" spellcheck="false"></label></div>
      ${sw('server', d.server, L('Servercertificaat via RzPKI'), L('(RzSense vraagt het aan voor zijn namen en IP-adressen en vernieuwt het zelf)'))}
      ${sw('agent_ca', d.agent_ca, L('Agents controleren RzSense met de root'), L('(in plaats van alleen de vingerafdruk)'))}
      ${sw('fallback', d.fallback, L('Terugval op de vingerafdruk'), L('(tijdelijk: als de controle met de root mislukt, werkt de agent toch en meldt hij het)'))}
      <label>${esc(L('Clientcertificaat per agent (mTLS)'))}<select name="mtls">
        ${[['off', L('Uit')], ['measure', L('Meten: aanvragen en bekijken, niet weigeren')], ['enforce', L('Controleren: weigeren zonder het juiste certificaat')]].map(([v, l]) => `<option value="${v}" ${d.mtls === v ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
      ${sw('revoke', d.revoke.on, L('Ongebruikte certificaten intrekken in RzPKI'), L('(alleen wat RzSense zelf aanvroeg; het servercertificaat 24 uur nadat het niet meer gebruikt wordt. Zet in RzPKI bij de token "Mag eigen certificaten intrekken" aan.)'))}
      <div class="ct-foot"><button type="submit" class="btn primary">💾 ${esc(L('Opslaan'))}</button>
        <button type="button" class="btn" id="pki-test" ${d.on ? '' : 'disabled'}>🔌 ${esc(L('Verbinding testen'))}</button>
        <button type="button" class="btn" id="pki-srv" ${d.on && d.server ? '' : 'disabled'}>📜 ${esc(L('Servercertificaat nu aanvragen'))}</button></div>
    </form>
    ${test}
    <p class="small">📜 ${esc(L('Servercertificaat'))}: ${srv}${d.srv.err ? ` <span class="bad">${esc(d.srv.err)}</span>` : ''}</p>
    ${d.agent_ca ? `<p class="small ${d.own_ok ? 'good-txt' : 'warn-txt'}">${d.own_ok ? '✔ ' + esc(L('Het certificaat dat de agents zien is van RzPKI: ze controleren het met de root.')) : '⏳ ' + esc(L('Het certificaat dat de agents zien is (nog) niet van RzPKI: ze blijven de vingerafdruk gebruiken.'))}</p>` : ''}
    ${web ? `<p class="small">🔒 ${esc(web)}</p>` : ''}
    <h3 class="set-sub">🖥️ ${esc(L('Agents'))}</h3>
    ${pkiAgentRows(d)}
    ${pkiRevokeInfo(d)}`;
  $('#pki-form').addEventListener('submit', (e) => { e.preventDefault(); pkiSave(); });
  $('#pki-test').onclick = () => pkiTest();
  $('#pki-root-up').onclick = () => $('#pki-root-file').click();
  $('#pki-root-file').onchange = (e) => { const f = e.target.files[0]; e.target.value = ''; if (f) pkiRootUpload(f); };
  $('#pki-srv').onclick = () => pkiServerNow();
}

async function pkiSave(rootFp = '', pw = '') {
  const f = $('#pki-form');
  const v = (n) => f.elements[n].value;
  const body = { url: v('url'), token: v('token'), root: v('root'), tpl_server: v('tpl_server'), tpl_agent: v('tpl_agent'),
    server: f.elements.server.checked ? 1 : 0, agent_ca: f.elements.agent_ca.checked ? 1 : 0, fallback: f.elements.fallback.checked ? 1 : 0, mtls: v('mtls'), revoke: f.elements.revoke.checked ? 1 : 0, root_fp: rootFp };
  if (!pw) {
    pw = await askConfirm({ title: L('RzPKI-instellingen opslaan?'), text: esc(L('Agents en webserver gaan de nieuwe keuzes bij hun volgende rapport of binnen een paar minuten gebruiken.')), word: 'OPSLAAN', ok: '💾 ' + L('Opslaan') });
    if (pw === null) return;
  }
  try {
    const r = await api('pki_save', { ...body, confirm: pw });
    if (r.confirm) {
      const fp = r.confirm.fp.replace(/(..)(?!$)/g, '$1:');
      const ok = await askConfirm({ title: L('Is dit de root van jouw RzPKI?'),
        text: `${esc(L('Vergelijk de vingerafdruk met die in RzPKI (Instellingen → PKI). Klopt hij niet, ga dan niet verder.'))}<br><b>${esc(r.confirm.subject)}</b><br><code class="mono small pki-fp">SHA-256 ${esc(fp)}</code>`,
        word: 'OPSLAAN', ok: '✔ ' + L('Klopt, opslaan') });
      if (ok === null) return;
      return pkiSave(r.confirm.fp, ok);
    }
    toast(L('Opgeslagen'));
  } catch (ex) { toast(ex.message, 'err'); }
  loadPki();
}

// 1.422.0: de root als bestand uploaden en meteen actief maken (na het bevestigen van de vingerafdruk)
async function pkiRootUpload(file) {
  if (file.size > 262144) { toast(L('Te groot voor een rootcertificaat'), 'err'); return; }
  const bytes = new Uint8Array(await file.arrayBuffer());
  let bin = '';
  for (let i = 0; i < bytes.length; i += 0x8000) bin += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
  const b64 = btoa(bin);
  let r;
  try { r = await api('pki_root', { file: b64 }); } catch (ex) { toast(ex.message, 'err'); return; }
  const c = r.confirm, fp = c.fp.replace(/(..)(?!$)/g, '$1:');
  const act = pkiData && !pkiData.agent_ca
    ? `<br><label class="switch"><input type="checkbox" id="pki-root-act" checked><span></span> ${esc(L('Agents meteen met deze root laten controleren'))}</label>` : '';
  const pw = await askConfirm({ title: L('Is dit de root van jouw RzPKI?'),
    text: `${esc(L('Vergelijk de vingerafdruk met die in RzPKI (Instellingen → PKI). Klopt hij niet, ga dan niet verder.'))}<br><b>${esc(c.subject)}</b> · ${esc(L('geldig tot {d}', { d: pkiWhen(c.to) }))}<br><code class="mono small pki-fp">SHA-256 ${esc(fp)}</code>${c.same ? `<br><span class="muted">${esc(L('Dit is de root die al actief is.'))}</span>` : ''}${act}`,
    word: 'ACTIVEREN', ok: '✔ ' + L('Klopt, activeren') });
  if (pw === null) return;
  const on = act ? !!$('#confirm-dlg #pki-root-act')?.checked : false;
  try {
    await api('pki_root', { file: b64, root_fp: c.fp, agent_ca: on ? 1 : 0, confirm: pw });
    toast(on ? L('Root actief; de agents controleren RzSense ermee zodra RzSense een certificaat van RzPKI gebruikt') : L('Root actief'));
  } catch (ex) { toast(ex.message, 'err'); }
  loadPki();
}

async function pkiTest() {
  try {
    const r = await api('pki_test', {});
    toast(r.ok ? L('Verbinding met RzPKI werkt') : r.error, r.ok ? '' : 'err');
  } catch (ex) { toast(ex.message, 'err'); }
  loadPki();
}

async function pkiServerNow() {
  const pw = await askConfirm({ title: L('Servercertificaat nu aanvragen?'),
    text: esc(L('RzSense vraagt bij RzPKI een nieuw certificaat aan voor zijn namen en IP-adressen. Daarna krijgen de agents eerst de nieuwe vingerafdruk; pas dan wisselt RzSense.')),
    word: 'AANVRAGEN', ok: '📜 ' + L('Aanvragen') });
  if (pw === null) return;
  try {
    const r = await api('pki_server_now', { confirm: pw });
    toast(r.msg || L('Aangevraagd'));
  } catch (ex) { toast(ex.message, 'err'); }
  loadPki();
  loadCerts();
}
