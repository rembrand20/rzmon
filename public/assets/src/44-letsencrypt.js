// ---------------------------------------------------------------- Let's Encrypt (1.358.0; via DNS 1.389.0; CNAME en met de hand 1.390.0)
// Instellingen → Toegang tot RzSense → Certificaten (SSL/TLS) → Let's Encrypt-certificaat: aanvragen, koppelen, vernieuwen.
// Het werk zelf doet de hulpdienst (als root) of, in de container, RzSense op de achtergrond; hier alleen de knoppen,
// de voortgang en het stappenplan.
let leInfo = null;
let leTimer = null;
let leFilled = false;   // keuzes (manier, DNS-server, poort) één keer uit de opgeslagen stand invullen

/** De gekozen manier (http of dns) en de poort voor https van buiten */
function leMethod() { const m = $('#le-method').value; return ['dns', 'acmedns', 'manual'].includes(m) ? m : 'http'; }
/** De velden bij de gekozen manier tonen (1.390.0: ook CNAME via acme-dns en met de hand) */
function leShowFields() {
  const m = leMethod();
  $('#le-dns-fields').hidden = m !== 'dns';
  $('#le-acmedns-fields').hidden = m !== 'acmedns';
  $('#le-manual-fields').hidden = m !== 'manual';
}
function lePort() { const p = parseInt($('#le-port').value, 10); return p > 0 && p < 65536 ? p : 443; }
function leUrl(dom, port) { return 'https://' + dom + (port && port !== 443 ? ':' + port : ''); }
/** Standaardnaam van de DNS-server: acme.<bovenliggend domein> (zoals LetsEncrypt::defaultNs) */
function leDefaultNs(dom) {
  const p = String(dom || '').toLowerCase().split('.').filter(Boolean);
  return p.length >= 2 ? 'acme.' + (p.length > 2 ? p.slice(1) : p).join('.') : 'acme.jouwdomein.nl';
}

async function loadLe() {
  if (!$('#le-card')) return;
  try { leInfo = await api('le_info'); } catch (ex) { return; }
  renderLe();
  const st = leInfo.status && leInfo.status.state;
  if (st === 'running' || st === 'queued') lePoll();
}

function leCmd(id, cmd) {
  return copyBox('le-cmd-' + id, cmd);
}

function renderLe() {
  const i = leInfo;
  if (!i) return;
  const s = i.state || {};
  const rows = [];
  if (i.mode === 'apache') {
    rows.push(i.via === 'helper' ? `<span class="good">✔ ${L('Gewone installatie (Apache): RzSense doet het via de hulpdienst')}</span>`
      : `<span class="warn-txt">⚠️ ${L('De hulpdienst (als root) ontbreekt: installeer die eerst (stap 4 van het stappenplan), of gebruik het commando in de terminal')}</span>`);
    if (!i.apache_443) rows.push(`<span class="bad">✘ ${L('Apache heeft geen https-blok (poort 443) in rzmon.conf: voer install-rocky.sh opnieuw uit zonder --no-https')}</span>`);
    if (!i.apache_alias) rows.push(`<span class="warn-txt">⚠️ ${L('Apache geeft de controlebestanden van Let\'s Encrypt nog niet: werk RzSense bij (of voer install-rocky.sh opnieuw uit)')}</span>`);
  } else if (i.mode === 'container') {
    rows.push(`<span class="good">✔ ${L('Container: https met Let\'s Encrypt op poort {p} van de server', { p: i.tls_port })}</span>`);
    if (!i.certbot) rows.push(`<span class="bad">✘ ${L('certbot zit niet in deze image: haal de nieuwste image op en start de container opnieuw')}</span>`);
  } else {
    rows.push(`<span class="bad">✘ ${L('Hier kan RzSense geen certificaat koppelen (geen installatie met install-rocky.sh en geen container). Vraag het aan bij je webserver of reverse proxy.')}</span>`);
  }
  // 1.389.2: reserve met het beheeradres van de hoofdserver
  if (i.foreign_admin) rows.push(`<span class="warn-txt">⚠️ ${L('Op deze reserve staat het beheeradres van de hoofdserver ({url}). RzSense negeert het hier; vul bij <i>Https</i> het eigen adres van deze reserve in, bv. https://{d}.', { url: esc(i.admin_url), d: esc((i.state && i.state.domain) || i.domain || 'reserve.jouwdomein.nl') })}</span>`);
  if (i.via_proxy) rows.push(`<span class="warn-txt">⚠️ ${L('Je komt nu via een reverse proxy binnen. Die regelt het certificaat meestal zelf; aanvragen hier werkt alleen als poort 80 en 443 van het domein rechtstreeks bij RzSense uitkomen.')}</span>`);
  let html = rows.map((x) => `<div class="small">${x}</div>`).join('');
  if (s.active) {
    const d = (t) => (t ? new Date(t * 1000).toLocaleDateString(LOCALE, { day: 'numeric', month: 'short', year: 'numeric' }) : '–');
    const extra = `<div class="muted small">${L('Aangevraagd {a} · vernieuwd {r} · RzSense vernieuwt vanzelf vanaf {n} dagen voor het verloopt.', { a: d(s.issued_at), r: s.renewed_at ? d(s.renewed_at) : L('nog niet'), n: i.renew_days })}</div>`
      + (s.error ? `<div class="small"><b class="bad">✘ ${L('Laatste poging mislukt')}:</b> ${esc(s.error)}</div>` : '');
    html += i.cert ? certBlock('🔒 ' + esc(s.domain), i.cert, extra) : `<div class="cert-box">${esc(s.domain)}${extra}</div>`;
    const url = leUrl(s.domain, i.ext_port);
    if (i.admin_url !== url) {
      html += `<div class="small btn-row"><span class="warn-txt">💡 ${L('Het beheeradres is nog niet {url}.', { url: esc(url) })}</span> <button type="button" class="btn small-btn" id="le-use-admin">${L('Als beheeradres gebruiken')}</button></div>`;
    } else if (!i.https_only) {
      html += `<div class="small">💡 ${L('Open RzSense via {url} en zet bij <i>Beheer via https</i> hierboven <b>Beheer alleen via https</b> en <b>2FA verplicht</b> aan.', { url: `<a href="${esc(url)}/">${esc(url)}</a>` })}</div>`;
    }
  } else if (s.error) {
    html += `<div class="small"><b class="bad">✘ ${L('Laatste poging mislukt')}:</b> ${esc(s.error)}</div>`;
  }
  $('#le-now').innerHTML = html;
  const dom = $('#le-domain');
  if (document.activeElement !== dom && !dom.value) dom.value = s.domain || i.domain || '';
  const em = $('#le-email');
  if (document.activeElement !== em && !em.value) em.value = i.email || '';
  if (!leFilled) {
    leFilled = true;
    $('#le-method').value = ['dns', 'acmedns', 'manual'].includes(i.method) ? i.method : 'http';
    $('#le-acmedns-server').value = i.acmedns && i.acmedns.server !== i.acmedns_default ? i.acmedns.server : '';
    $('#le-ns').value = i.ns_set ? i.ns : '';
    $('#le-port').value = i.ext_port && i.ext_port !== 443 ? i.ext_port : '';
    $('#le-tls-port').value = i.tls_port || '';
  }
  $('#le-tls-row').hidden = i.mode !== 'container';
  $('#le-tls-port').placeholder = i.tls_port_env || 9443;
  $('#le-ns').placeholder = leDefaultNs($('#le-domain').value.trim() || i.domain);
  leShowFields();
  $('#le-acmedns-state').innerHTML = i.acmedns ? `✔ ${L('Aangemeld: de CNAME moet naar {t} wijzen', { t: `<code>${esc(i.acmedns.fulldomain)}</code>` })}` : L('Nog niet aangemeld');
  $('#le-acmedns-reg').innerHTML = '🔗 ' + (i.acmedns ? L('Opnieuw aanmelden') : L('Aanmelden bij acme-dns'));
  const can = i.mode !== 'none';
  $('#le-renew').hidden = !s.active;
  $('#le-remove').hidden = !s.active;
  $('#le-issue').innerHTML = s.active ? '🔒 ' + L('Opnieuw aanvragen en koppelen') : '🔒 ' + L('Aanvragen en koppelen');
  ['le-test', 'le-issue', 'le-renew', 'le-remove', 'le-check'].forEach((b) => { $('#' + b).disabled = !can; });
  renderLeCheck();
  renderLeProgress(i.status);
  renderLeSteps();
  const ua = $('#le-use-admin');
  if (ua) ua.onclick = leUseAdmin;
  wireCopy($('#le-card'));
}

function renderLeCheck() {
  const c = leInfo && leInfo.check;
  const box = $('#le-checkout');
  if (!c || !c.notes || !c.notes.length) { box.innerHTML = ''; return; }
  const ic = { good: '✔', warn: '⚠️', bad: '✘' };
  const cls = { good: 'good', warn: 'warn-txt', bad: 'bad' };
  box.innerHTML = `<div class="cert-box ${c.notes.some((n) => n[0] === 'bad') ? 'bad' : c.notes.some((n) => n[0] === 'warn') ? 'warn' : 'ok'}">
    <div class="cert-h">🔍 ${L('Voorcontrole voor {d}', { d: esc(c.domain) })} <span class="muted small">${c.at ? ago(new Date(c.at * 1000).toISOString()) : ''}</span></div>
    ${c.notes.map((n) => `<div class="small"><span class="${cls[n[0]] || ''}">${ic[n[0]] || '•'} ${esc(n[1])}</span></div>`).join('')}
    ${c.public_ip ? `<div class="muted small">${L('Publiek IP-adres van deze internetlijn: {ip}', { ip: `<code>${esc(c.public_ip)}</code>` })}</div>` : ''}</div>`;
}

function renderLeProgress(st) {
  const box = $('#le-progress');
  if (!st) { box.innerHTML = ''; return; }
  const names = { test: L('Proefaanvraag'), issue: L('Aanvragen en koppelen'), renew: L('Vernieuwen'), force: L('Nu vernieuwen'), remove: L('Loskoppelen'), deploy: L('Koppelen') };
  const what = esc(names[st.action] || '');
  const log = st.log ? `<details class="adv"><summary>${L('Logboek')}</summary><pre class="mono small le-log">${esc(st.log)}</pre></details>` : '';
  if (st.state === 'running' || st.state === 'queued') {
    // 1.390.0: met de hand: de naam en de code van het TXT-record, om te kopiëren
    const m = st.manual;
    const man = m ? `<div class="cert-box warn"><div class="cert-h">✍️ ${L('Zet nu dit TXT-record bij je DNS-beheer')}</div>
        <div class="small">${L('Naam (bij de meeste DNS-beheerders zonder je domein erachter):')}</div>${leCmd('mname', m.name)}
        <div class="small">${L('Waarde:')}</div>${leCmd('mval', m.value)}
        <div class="muted small">${L('Volledige naam: {z}. RzSense kijkt elke 15 seconden of hij er staat en gaat dan vanzelf verder (nog tot {t}).', { z: esc(m.zone), t: esc(new Date(m.until * 1000).toLocaleTimeString(LOCALE, { hour: '2-digit', minute: '2-digit' })) })}</div></div>` : '';
    box.innerHTML = `<div class="cert-box"><div class="cert-h">⏳ ${what}</div><progress max="100" value="${+st.pct || 0}" style="width:100%"></progress>
      <div class="small">${esc(st.message || '')}</div>${man}${log}</div>`;
    if (m) wireCopy(box);
  } else if (st.state === 'ok') {
    box.innerHTML = `<div class="cert-box ok"><div class="cert-h">✔ ${what}</div><div class="small">${esc(st.message || '')}</div>${log}</div>`;
  } else {
    box.innerHTML = `<div class="cert-box bad"><div class="cert-h">✘ ${what}</div><div class="small"><b>${esc(st.message || L('Mislukt'))}</b></div>
      ${st.hint ? `<div class="small">💡 ${esc(st.hint)}</div>` : ''}${log}</div>`;
  }
}

/** Het stappenplan: wat er nodig is, hoe, en waar (router, domeinprovider, server), voor deze installatie */
function renderLeSteps() {
  const i = leInfo;
  const dom = ($('#le-domain').value.trim() || i.domain || 'rzsense.jouwdomein.nl').toLowerCase();
  const pub = (i.check && i.check.public_ip) || L('<je publieke IP-adres>');
  const lan = (i.server_ips || []).filter((ip) => !ip.includes(':'))[0] || L('<LAN-IP van RzSense>');
  if (leMethod() === 'dns') { renderLeStepsDns(dom, pub, lan); return; }
  if (leMethod() === 'acmedns' || leMethod() === 'manual') { renderLeStepsCname(dom, pub, lan); return; }
  const steps = [];
  steps.push(`<li>${L('<b>Bij je domeinprovider</b> (TransIP, Cloudflare, Versio …): maak een <b>A-record</b> voor <code>{d}</code> naar je publieke IP-adres <code>{ip}</code>. Gebruik je Cloudflare, zet de proxy dan uit (grijze wolk, <i>DNS only</i>).', { d: esc(dom), ip: esc(pub) })}
    <div class="muted small">${L('Een AAAA-record (IPv6) alleen als poort 80 en 443 ook via IPv6 bij RzSense uitkomen; anders weghalen, want Let\'s Encrypt probeert IPv6 eerst.')}</div></li>`);
  steps.push(`<li>${L('<b>In je router</b> (port forwarding, ook wel <i>poorten doorsturen</i> of <i>NAT</i>): stuur <b>TCP 80</b> en <b>TCP 443</b> door naar <code>{lan}</code>, dezelfde poorten.', { lan: esc(lan) })}
    <div class="muted small">${L('Poort 80 is nodig: daar controleert Let\'s Encrypt bij elke aanvraag en vernieuwing dat het domein bij deze server hoort. RzSense stuurt http zelf door naar https als je <i>Beheer alleen via https</i> aanzet.')}</div></li>`);
  if (i.mode === 'container') {
    steps.push(`<li>${L('<b>Op de server</b> (de host van de container): laat de firewall 80 en 443 doorsturen naar de poorten van de container (http {h}, https {t}):', { h: i.http_port, t: i.tls_port })}
      ${leCmd('fw1', `sudo firewall-cmd --permanent --add-forward-port=port=80:proto=tcp:toport=${i.http_port}`)}
      ${leCmd('fw2', `sudo firewall-cmd --permanent --add-forward-port=port=443:proto=tcp:toport=${i.tls_port}`)}
      ${leCmd('fw3', 'sudo firewall-cmd --reload')}
      <div class="muted small">${L('Is poort {t} al in gebruik (bv. door een mailserver)? Kies hierboven een andere <b>Https-poort van RzSense op deze server</b>; RzSense controleert eerst of die vrij is. De nooddeur ({door}) blijft zoals hij is.', { t: i.tls_port, door: esc((httpsInfo && httpsInfo.door) || ':8443') })}</div>
      ${!i.certbot ? `<div class="small"><b class="bad">${L('Eerst de nieuwste image:')}</b></div>${leCmd('pull', 'sudo podman pull ghcr.io/rembrand20/rzsense:latest && sudo systemctl restart rzsense')}` : ''}</li>`);
  } else if (i.mode === 'apache') {
    steps.push(`<li>${L('<b>Op de server</b>: http en https open in de firewall (install-rocky.sh doet dat al):')}
      ${leCmd('fw1', 'sudo firewall-cmd --permanent --add-service=http --add-service=https && sudo firewall-cmd --reload')}</li>`);
    if (i.via !== 'helper') {
      steps.push(`<li>${L('<b>Hulpdienst</b>: certbot en Apache hebben root nodig. Installeer de hulpdienst (eenmalig), dan werken de knoppen hier:')}
        ${leCmd('helper', `sudo bash ${i.dir}/install/install-helper.sh`)}
        <div class="muted small">${L('Of alles in de terminal:')}</div>${leCmd('cli', i.cli)}</li>`);
    }
  }
  steps.push(`<li>${L('<b>Thuis</b> (aangeraden): een <b>DNS-rewrite</b> in AdGuard Home (Filters → DNS-herschrijvingen): <code>{d}</code> → <code>{lan}</code>. Dan gebruik je thuis hetzelfde adres met hetzelfde certificaat, ook als je router geen <i>NAT-loopback</i> kent, en kan RzSense zijn eigen certificaat controleren.', { d: esc(dom), lan: esc(lan) })}</li>`);
  steps.push(`<li>${L('<b>Hier</b>: vul het domein in, klik op <b>Voorcontrole</b> en daarna op <b>Proefaanvraag</b> (bij de testserver van Let\'s Encrypt; telt niet mee voor hun limieten). Gelukt? Dan <b>Aanvragen en koppelen</b>.')}</li>`);
  steps.push(`<li>${L('<b>Daarna</b>: zet het beheeradres op <code>https://{d}</code>, open RzSense via dat adres en zet bij <i>Beheer via https</i> <b>Beheer alleen via https</b> en <b>2FA verplicht</b> aan. Overweeg ook <i>Onzichtbaar van buiten</i> hieronder.', { d: esc(dom) })}
    <div class="muted small">${L('De agents hoef je niet aan te passen: ze blijven via het IP-adres met het eigen, vastgezette certificaat van RzSense werken.')}</div></li>`);
  $('#le-steps-body').innerHTML = `<ol class="https-steps small">${steps.join('')}</ol>`;
}

/** Stappenplan via DNS: de records, poort 53 en https op een eigen poort (geen poort 80 nodig) */
function renderLeStepsDns(dom, pub, lan) {
  const i = leInfo;
  const ns = ($('#le-ns').value.trim() || leDefaultNs(dom)).toLowerCase();
  $('#le-ns').placeholder = leDefaultNs(dom);
  const zone = '_acme-challenge.' + dom;
  const port = lePort();
  const url = leUrl(dom, port);
  const steps = [];
  steps.push(`<li>${L('<b>Bij je DNS-beheer</b>: drie records (één keer):')}
    <table class="small le-dns-tbl"><tr><th>${L('Soort')}</th><th>${L('Naam')}</th><th>${L('Wijst naar')}</th></tr>
      <tr><td>A</td><td><code>${esc(dom)}</code></td><td><code>${esc(pub)}</code></td></tr>
      <tr><td>A</td><td><code>${esc(ns)}</code></td><td><code>${esc(pub)}</code></td></tr>
      <tr><td>NS</td><td><code>${esc(zone)}</code></td><td><code>${esc(ns)}</code></td></tr></table>
    <div class="muted small">${L('Het NS-record geeft alleen de naam {z} aan RzSense; de rest van je domein blijft bij je eigen DNS. Zet geen TXT-record op {z}. Een nieuw NS-record kan tot een uur duren.', { z: esc(zone) })}</div></li>`);
  const fw = [];
  fw.push(leCmd('fw1', `sudo firewall-cmd --permanent --add-forward-port=port=53:proto=udp:toport=${i.dns_port}`));
  fw.push(leCmd('fw2', `sudo firewall-cmd --permanent --add-forward-port=port=53:proto=tcp:toport=${i.dns_port}`));
  if (i.mode === 'container') {
    fw.push(port === i.tls_port ? leCmd('fw3', `sudo firewall-cmd --permanent --add-port=${port}/tcp`)
      : leCmd('fw3', `sudo firewall-cmd --permanent --add-forward-port=port=${port}:proto=tcp:toport=${i.tls_port}`));
  } else {
    fw.push(leCmd('fw3', 'sudo firewall-cmd --permanent --add-service=https'));
  }
  fw.push(leCmd('fw4', 'sudo firewall-cmd --reload'));
  steps.push(`<li>${L('<b>Op de server</b>: de firewall stuurt DNS (poort 53, UDP en TCP) door naar het DNS-servertje van RzSense (poort {p}), en laat https binnen op poort {h}:', { p: i.dns_port, h: port })}
    ${fw.join('')}
    <div class="muted small">${L('Heeft je hostingpartij ook een firewall (in hun controlepaneel)? Zet daar dan UDP en TCP 53 en TCP {h} open. Zit er een router tussen, stuur die poorten dan door naar {lan}.', { h: port, lan: esc(lan) })}</div>
    ${i.mode === 'container' && !i.certbot ? `<div class="small"><b class="bad">${L('Eerst de nieuwste image:')}</b></div>${leCmd('pull', 'sudo podman pull ghcr.io/rembrand20/rzsense:latest && sudo systemctl restart rzsense')}` : ''}</li>`);
  if (i.mode === 'apache' && i.via !== 'helper') {
    steps.push(`<li>${L('<b>Hulpdienst</b>: certbot en Apache hebben root nodig. Installeer de hulpdienst (eenmalig), dan werken de knoppen hier:')}
      ${leCmd('helper', `sudo bash ${i.dir}/install/install-helper.sh`)}</li>`);
  }
  steps.push(`<li>${L('<b>Hier</b>: kies <i>Via DNS</i>, vul het domein en de naam van de DNS-server in, klik op <b>Voorcontrole</b> en daarna op <b>Proefaanvraag</b>. De proef test eerst zelf of een DNS-vraag van buiten bij RzSense aankomt. Gelukt? Dan <b>Aanvragen en koppelen</b>.')}</li>`);
  steps.push(`<li>${L('<b>Daarna</b>: zet het beheeradres op <code>{url}</code>, open RzSense via dat adres en zet bij <i>Beheer via https</i> <b>Beheer alleen via https</b> en <b>2FA verplicht</b> aan.', { url: esc(url) })}
    <div class="muted small">${L('Vernieuwen gaat vanzelf: elke 60 dagen start RzSense het DNS-servertje een minuut. Laat poort 53 dus open staan. De agents hoef je niet aan te passen.')}</div></li>`);
  $('#le-steps-body').innerHTML = `<ol class="https-steps small">${steps.join('')}</ol>`;
}

/** Stappenplan via een CNAME (acme-dns) of met de hand (TXT): geen poort 80 of 53, alleen https (1.390.0) */
function renderLeStepsCname(dom, pub, lan) {
  const i = leInfo;
  const manual = leMethod() === 'manual';
  const zone = '_acme-challenge.' + dom;
  const short = zone.split('.').length > 2 ? zone.split('.').slice(0, -2).join('.') : zone;
  const port = lePort();
  const url = leUrl(dom, port);
  const target = i.acmedns ? i.acmedns.fulldomain : L('<de naam die je bij Aanmelden krijgt>');
  const steps = [];
  if (!manual) {
    steps.push(`<li>${L('<b>Hier</b>: kies <i>Via DNS met een CNAME</i> en klik op <b>Aanmelden bij acme-dns</b> (één keer). Je krijgt dan de naam waar de CNAME naar moet wijzen.')}${i.acmedns ? ` <span class="good">✔ ${L('gedaan')}</span>` : ''}</li>`);
  }
  steps.push(`<li>${L('<b>Bij je DNS-beheer</b> (één keer):')}
    <table class="small le-dns-tbl"><tr><th>${L('Soort')}</th><th>${L('Naam')}</th><th>${L('Wijst naar')}</th></tr>
      <tr><td>A</td><td><code>${esc(dom)}</code></td><td><code>${esc(pub)}</code></td></tr>
      ${manual ? '' : `<tr><td>CNAME</td><td><code>${esc(short)}</code></td><td><code>${esc(target)}</code></td></tr>`}</table>
    <div class="muted small">${manual ? L('Het TXT-record op {z} zet je pas als RzSense de code toont (bij de aanvraag). Staat er al een CNAME op {z}? Haal die dan weg: een CNAME en een TXT op dezelfde naam kan niet.', { z: esc(zone) })
      : L('De naam is {s}: bij de meeste DNS-beheerders (zoals STRATO) vul je die in zonder je domein erachter; voluit is het {z}. Zet geen TXT-record op dezelfde naam. Een nieuw record kan tot een uur duren.', { s: `<code>${esc(short)}</code>`, z: esc(zone) })}</div></li>`);
  const fw = [];
  if (i.mode === 'container') {
    fw.push(port === i.tls_port ? leCmd('fw1', `sudo firewall-cmd --permanent --add-port=${port}/tcp`)
      : leCmd('fw1', `sudo firewall-cmd --permanent --add-forward-port=port=${port}:proto=tcp:toport=${i.tls_port}`));
  } else {
    fw.push(leCmd('fw1', 'sudo firewall-cmd --permanent --add-service=https'));
  }
  fw.push(leCmd('fw2', 'sudo firewall-cmd --reload'));
  steps.push(`<li>${L('<b>Op de server</b>: alleen https binnenlaten op poort {h}; poort 80 en 53 zijn niet nodig:', { h: port })}
    ${fw.join('')}
    <div class="muted small">${L('Heeft je hostingpartij ook een firewall (in hun controlepaneel)? Zet daar dan TCP {h} open.', { h: port })}</div>
    ${i.mode === 'container' && !i.certbot ? `<div class="small"><b class="bad">${L('Eerst de nieuwste image:')}</b></div>${leCmd('pull', 'sudo podman pull ghcr.io/rembrand20/rzsense:latest && sudo systemctl restart rzsense')}` : ''}</li>`);
  if (i.mode === 'apache' && i.via !== 'helper') {
    steps.push(`<li>${L('<b>Hulpdienst</b>: certbot en Apache hebben root nodig. Installeer de hulpdienst (eenmalig), dan werken de knoppen hier:')}
      ${leCmd('helper', `sudo bash ${i.dir}/install/install-helper.sh`)}</li>`);
  }
  steps.push(`<li>${manual ? L('<b>Hier</b>: klik op <b>Proefaanvraag</b>. RzSense toont de naam en de code van het TXT-record: zet dat bij je DNS-beheer, RzSense gaat dan vanzelf verder. Gelukt? Dan <b>Aanvragen en koppelen</b> (met een nieuwe code).')
    : L('<b>Hier</b>: klik op <b>Voorcontrole</b> (kijkt of de CNAME goed staat) en daarna op <b>Proefaanvraag</b>. Gelukt? Dan <b>Aanvragen en koppelen</b>.')}</li>`);
  steps.push(`<li>${L('<b>Daarna</b>: zet het beheeradres op <code>{url}</code>, open RzSense via dat adres en zet bij <i>Beheer via https</i> <b>Beheer alleen via https</b> en <b>2FA verplicht</b> aan.', { url: esc(url) })}
    <div class="muted small">${manual ? L('Vernieuwen gaat niet vanzelf: elke 60 dagen krijg je een melding; klik dan op Nu vernieuwen en zet de nieuwe code.') : L('Vernieuwen gaat vanzelf. De agents hoef je niet aan te passen.')}</div></li>`);
  $('#le-steps-body').innerHTML = `<ol class="https-steps small">${steps.join('')}</ol>`;
}

async function leUseAdmin(e) {
  const s = leInfo && leInfo.state;
  if (!s || !s.domain) return;
  const b = e.currentTarget;
  b.disabled = true;
  try {
    const h = httpsInfo || (await api('https_info'));
    await api('https_save', { admin_url: leUrl(s.domain, leInfo.ext_port), https_only: h.https_only, http_login_block: h.http_login_block, mfa_external: h.mfa_external });
    toast(L('Opgeslagen'));
    loadHttps();
    loadLe();
  } catch (ex) { toast(ex.message, 'err'); b.disabled = false; }
}

function lePoll() {
  clearTimeout(leTimer);
  leTimer = setTimeout(async () => {
    let r;
    try { r = await api('le_status'); } catch (ex) { lePoll(); return; }
    renderLeProgress(r.status);
    const st = r.status && r.status.state;
    if (st === 'running' || st === 'queued') { lePoll(); return; }
    loadLe();
    loadHttps();
    if (st === 'ok') toast(L('Let\'s Encrypt: klaar'));
    else if (st === 'error') toast(L('Let\'s Encrypt: mislukt'), 'err');
  }, 2000);
}

async function leRequest(what, extra = {}) {
  const err = $('#le-card .form-error');
  err.hidden = true;
  try {
    await api('le_request', { what, domain: $('#le-domain').value.trim(), email: $('#le-email').value.trim(), tos: $('#le-tos').checked,
      method: leMethod(), ns: $('#le-ns').value.trim(), port: lePort(), ...extra });
    renderLeProgress({ state: 'queued', action: what, pct: 2, message: L('Wacht op de start…') });
    lePoll();
  } catch (ex) {
    err.textContent = ex.message;
    err.hidden = false;
  }
}

function initLe() {
  const card = $('#le-card');
  if (!card) return;
  const reSteps = () => { if (leInfo) renderLeSteps(); wireCopy(card); };
  $('#le-domain').addEventListener('input', reSteps);
  $('#le-ns').addEventListener('input', reSteps);
  $('#le-port').addEventListener('input', reSteps);
  // 1.389.1: de https-poort van de container
  $('#le-tls-save').onclick = async (e) => {
    const b = e.currentTarget;
    const err = $('#le-card .form-error');
    err.hidden = true;
    b.disabled = true;
    try {
      const r = await api('le_tls_port', { port: parseInt($('#le-tls-port').value, 10) || 0 });
      toast(r.same ? L('Niets veranderd') : L('RzSense gebruikt nu poort {p} voor https', { p: r.port }));
      $('#le-tls-port').value = r.port;
      await loadLe();
      wireCopy(card);
    } catch (ex) { err.textContent = ex.message; err.hidden = false; }
    b.disabled = false;
  };
  $('#le-method').addEventListener('change', () => { leShowFields(); reSteps(); });
  // 1.390.0: aanmelden bij acme-dns (opnieuw aanmelden geeft een nieuwe naam: dan moet de CNAME mee)
  $('#le-acmedns-reg').onclick = async (e) => {
    const b = e.currentTarget;
    const err = $('#le-card .form-error');
    const again = !!(leInfo && leInfo.acmedns);
    if (again && !confirm(L('Opnieuw aanmelden geeft een nieuwe naam bij acme-dns. Daarna moet je de CNAME aanpassen. Doorgaan?'))) return;
    err.hidden = true;
    b.disabled = true;
    try {
      const r = await api('le_acmedns_register', { server: $('#le-acmedns-server').value.trim(), again });
      toast(L('Aangemeld: laat de CNAME naar {t} wijzen', { t: r.fulldomain }));
      await loadLe();
      wireCopy(card);
    } catch (ex) { err.textContent = ex.message; err.hidden = false; }
    b.disabled = false;
  };
  $('#le-check').onclick = async (e) => {
    const b = e.currentTarget;
    const err = $('#le-card .form-error');
    err.hidden = true;
    b.disabled = true;
    try {
      const r = await api('le_check', { domain: $('#le-domain').value.trim(), method: leMethod(), ns: $('#le-ns').value.trim() });
      if (leInfo) { leInfo.check = r.check; renderLeCheck(); renderLeSteps(); wireCopy(card); }
    } catch (ex) { err.textContent = ex.message; err.hidden = false; }
    b.disabled = false;
  };
  $('#le-test').onclick = () => leRequest('test');
  $('#le-issue').onclick = () => {
    const s = leInfo && leInfo.state;
    const dom = $('#le-domain').value.trim().toLowerCase();
    if (s && s.active && s.domain !== dom) {
      modal({
        title: '🔒 ' + L('Ander domein?'),
        body: `<p style="margin-top:0">${L('Er is nu een certificaat voor {a}. Met een nieuw certificaat voor {b} vervalt dat van {a} (het wordt opgeruimd zodra het nieuwe werkt).', { a: `<b>${esc(s.domain)}</b>`, b: `<b>${esc(dom)}</b>` })}</p>`,
        buttons: [{ label: L('Annuleren'), onClick: () => $('#modal').close() }, { label: L('Aanvragen'), cls: 'primary', submit: true }],
        onSubmit: async () => { await leRequest('issue'); },
      });
      return;
    }
    leRequest('issue');
  };
  $('#le-renew').onclick = () => leRequest('force');
  $('#le-remove').onclick = () => {
    const s = (leInfo && leInfo.state) || {};
    modal({
      title: '⚠️ ' + L('Let\'s Encrypt loskoppelen?'),
      body: `<p style="margin-top:0">${L('Via {d} krijg je dan weer het eigen certificaat van RzSense: je browser waarschuwt, en van buiten werkt https niet meer goed. Het certificaat wordt verwijderd.', { d: `<b>${esc(s.domain || '')}</b>` })}</p>${confirmField('LOSKOPPELEN')}`,
      buttons: [{ label: L('Annuleren'), onClick: () => $('#modal').close() }, { label: L('Loskoppelen'), cls: 'danger', submit: true }],
      onSubmit: async (d) => {
        await api('le_request', { what: 'remove', confirm: d.confirm });
        renderLeProgress({ state: 'queued', action: 'remove', pct: 2, message: L('Wacht op de start…') });
        lePoll();
      },
    });
  };
}
