// ---------------------------------------------------------------- 1.254.0 (agent 1.97.0): reverse proxy beschermen
// Pagina Reverse proxy: per server met de rol de stand van de agent en per site het beleid (aan/uit, adminpagina's
// alleen vanaf je netwerk, rate limit, bots). Beheerportal › Beveiliging › Reverse proxy: welke server de proxy is.

const PX_LAN = () => [['off', L('Iedereen')], ['paths', L('Adminpaden alleen mijn netwerk')], ['site', L('Hele site alleen mijn netwerk')]];
const PX_RATE = () => [['off', L('Uit')], ['app', L('Ruim (apps)')], ['normal', L('Normaal')], ['strict', L('Streng')]];
const PX_STATE = () => ({ ok: ['ok', '✔ ' + L('doorgevoerd')], pending: ['wait', '⏳ ' + L('wacht op de agent')], error: ['bad', '✘ ' + L('mislukt')],
  off: ['', L('uit')], unsupported: ['wait', L('niet ondersteund')] });
const PX_KIND = { swag: 'SWAG', npm: 'Nginx Proxy Manager', nginx: 'nginx', traefik: 'Traefik', caddy: 'Caddy', none: '–' };
// 1.255.0 (agent 1.98.0): WAF (CrowdSec AppSec)
const WAF_MODES = ['detect', 'sure', 'strict'];
const WAF_MODE_TXT = () => ({ detect: L('Alleen melden: niets wordt tegengehouden. Kijk op de pagina Reverse proxy wat er tegengehouden zou worden.'),
  sure: L('Houdt alleen misbruik van bekende lekken tegen (virtuele patches): vrijwel nooit vals alarm.'),
  strict: L('Houdt ook verdachte verzoeken volgens de brede OWASP-regels tegen: meer bescherming, meer kans op vals alarm.') });
const WAF_SITE = () => [['inherit', L('Standaard (slider)')], ['detect', L('Alleen melden')], ['off', L('Uit')]];
const WAF_STATE = () => ({ ok: ['ok', '✔ ' + L('actief')], waiting: ['wait', '⏳ ' + L('wacht op SWAG')], starting: ['wait', '⏳ ' + L('wordt gestart')],
  error: ['bad', '✘ ' + L('fout')], off: ['', L('uit')], unsupported: ['wait', L('niet ondersteund')] });
const wafMsg = (m) => {
  if (!m) return '';
  const r = [[/^nep-aanval: (\d+) zoals verwacht$/, (x) => L('nep-aanval: {c} zoals verwacht', { c: x[1] })],
    [/^nep-aanval gaf (\S+), verwacht (\S+) \(gewoon verzoek: (\S+)\)$/, (x) => L('nep-aanval gaf {a}, verwacht {b} (gewoon verzoek: {c})', { a: x[1], b: x[2], c: x[3] })],
    [/^de WAF werkt nu alleen met SWAG \(gevonden: (.*)\)$/, (x) => L('de WAF werkt nu alleen met SWAG (gevonden: {p})', { p: x[1] })],
    [/^kon (\S+) niet aan het netwerk (\S+) hangen$/, (x) => L('kon {c} niet aan het netwerk {n} hangen', { c: x[1], n: x[2] })],
    [/^herstarten mislukt$/, () => L('herstarten mislukt')], [/^starten mislukt: (.*)$/s, (x) => L('starten mislukt: {m}', { m: x[1] })]];
  for (const [re, f] of r) { const x = m.match(re); if (x) return f(x); }
  return pxMsg(m);
};
/** Wat je één keer in SWAG zet (geen geheimen: de sleutel staat in een bestand dat alleen root kan lezen) */
const WAF_SWAG_ENV = 'DOCKER_MODS=linuxserver/mods:swag-crowdsec\nFILE__CROWDSEC_API_KEY=/config/nginx/rzsense-waf/crowdsec.key\nCROWDSEC_LAPI_URL=http://rzsense-crowdsec:8080\nCROWDSEC_APPSEC_URL=http://rzsense-crowdsec:7422';

/**
 * 1.369.6: wat je nog in SWAG moet doen om de WAF te koppelen. Weet de agent welke regels SWAG al heeft, dan alleen
 * wat er nog ontbreekt; staan ze er allemaal, dan moet SWAG nog opnieuw aangemaakt worden.
 */
function wafSwagHelp(w) {
  if (!(w.state === 'waiting' || (w.running && w.bouncer !== 'active'))) return '';
  const need = w.swag_seen ? (w.swag_need || []) : null;
  if (need && !need.length) {
    return `<div class="callout small">🔁 ${L('SWAG heeft de vier regels al, maar is nog niet gekoppeld. Maak de SWAG-container opnieuw aan (bij het starten installeert SWAG de koppeling met CrowdSec); daarna staat hier binnen een paar minuten ✔ actief.')}</div>`;
  }
  const lines = WAF_SWAG_ENV.split('\n').filter((l) => !need || need.includes(l.split('=')[0]));
  return `<div class="callout small">🔗 ${need ? L('SWAG mist nog: {l}.', { l: need.join(', ') }) + ' ' : ''}${L('Zet deze regels één keer bij de omgevingsvariabelen van SWAG en maak de SWAG-container opnieuw aan. De sleutel heeft de agent al in een bestand gezet dat alleen root kan lezen.')}
    ${L('Heb je al een DOCKER_MODS, zet de mods dan achter elkaar met een |.')}
    <pre class="code small">${esc(lines.join('\n'))}</pre></div>`;
}

/** De agent stuurt vaste Nederlandse teksten mee; die vertalen we hier */
const pxMsg = (m) => {
  if (!m) return '';
  const r = [[/^doorgevoerd \((\d+) sites\)$/, (x) => L('doorgevoerd ({n} sites)', { n: x[1] })], [/^doorgevoerd$/, () => L('doorgevoerd')],
    [/^bescherming weggehaald$/, () => L('bescherming weggehaald')],
    [/^geen reverse proxy gevonden/, () => L('geen reverse proxy gevonden (SWAG of Nginx Proxy Manager in Podman of Docker)')],
    [/^(\w+) wordt herkend maar nog niet ondersteund$/, (x) => L('{p} wordt herkend maar nog niet ondersteund', { p: x[1] })],
    [/^teruggezet: deze sites antwoordden daarna niet meer: (.*)$/, (x) => L('teruggezet: deze sites antwoordden daarna niet meer: {s}', { s: x[1] })],
    [/^de configmap van (.+) is niet gevonden op deze server$/, (x) => L('de configmap van {c} is niet gevonden op deze server', { c: x[1] })]];
  for (const [re, f] of r) { const x = m.match(re); if (x) return f(x); }
  return m;
};

// 1.296.0: nieuwe opbouw: tabbladen (Overzicht, Sites, WAF, Paden dicht, Malware-scan, Netwerk-IDS), een rustige sitelijst
// met zoeken en filters, en per site een zijpaneel met alle instellingen, het AI-voorstel en de score.
let pxTab = (() => { try { return localStorage.getItem('rzmon_px_tab') || 'overview'; } catch (e) { return 'overview'; } })();
let pxQ = '', pxF = 'all', pxD = null, pxOpen = null;
const PX_LAN_SHORT = () => ({ off: L('Iedereen'), paths: L('Adminpaden alleen thuis'), site: L('Alleen thuis') });
const PX_LAN_HELP = () => ({ off: L('De hele site is van overal op internet bereikbaar.'), paths: L('De site is openbaar, maar beheerpagina\'s alleen vanaf je eigen netwerk.'),
  site: L('Alleen je eigen netwerk (en je toegestane apparaten als je dat aanzet).') });
const pxSafe = (s) => String(s).replace(/[^a-z0-9]/gi, '_');
/** Vraagt deze site aandacht? Dan de reden, anders '' */
function pxAttn(x) {
  if (!x.enabled || x.rz) return '';
  if (x.lan_mode === 'off' && x.score && x.score.n < 70) return L('staat open voor iedereen op internet');
  if (x.score && x.score.n < 60) return L('score {g} {n}', { g: x.score.grade, n: x.score.n }) + (x.score.parts.find((p) => p.tip) ? ': ' + x.score.parts.find((p) => p.tip).tip : '');
  return '';
}

async function loadProxy() {
  const box = $('#proxy-page');
  if (!box) return;
  let d;
  try { d = await api('proxy_overview'); } catch (ex) { box.innerHTML = `<p class="form-error">${esc(ex.message)}</p>`; return; }
  pxD = d;
  const proxies = d.servers.filter((s) => s.role);
  const badge = $('#proxy-badge');
  if (badge) { const n = proxies.filter((s) => s.report && s.report.state === 'error').length; badge.textContent = n || ''; badge.hidden = !n; }
  const head = !d.on ? `<div class="callout">⏸ ${L('De bescherming staat uit voor alle servers.')} <a class="btn small-btn" href="#settings/proxy" data-goto="settings/proxy">${L('Aanzetten in de beheerportal')} →</a></div>` : '';
  if (!proxies.length) {
    $('#pxs-box').hidden = true;
    box.innerHTML = head + `<div class="callout">${L('Nog geen server met de rol reverse proxy.')} <a class="btn small-btn" href="#settings/proxy" data-goto="settings/proxy">${L('Kies de server in de beheerportal')} →</a></div>`;
    return;
  }
  const nSites = proxies.reduce((a, s) => a + (s.sites || []).length, 0);
  const tabs = [['overview', L('Overzicht')], ['sites', L('Sites'), nSites], ...(d.waf && d.waf.on ? [['waf', 'WAF']] : []), ...(d.on ? [['vp', L('Paden dicht')]] : []),
    ...(d.av && d.av.on ? [['av', L('Malware-scan')]] : []), ...(d.nids && d.nids.on ? [['nids', L('Netwerk-IDS')]] : [])];
  if (!tabs.some(([k]) => k === pxTab)) pxTab = 'overview';
  $('#pxs-box').hidden = pxTab !== 'overview';   // 1.264.0: de statistieken alleen bij Overzicht
  if (pxTab === 'overview') pxsLoad();
  const tabBar = `<nav class="px-tabs" role="tablist" aria-label="${esc(L('Onderdelen'))}">${tabs.map(([k, l, n]) => `<button type="button" role="tab" class="px-tab${k === pxTab ? ' on' : ''}" aria-selected="${k === pxTab}" data-px-tab="${k}">${esc(l)}${n !== undefined ? ` <span class="px-tab-n">${dec(n)}</span>` : ''}</button>`).join('')}</nav>`;
  const st = PX_STATE();
  const srvHead = (s) => {
    const r = s.report || {};
    const [cls, txt] = st[r.state || 'pending'] || st.pending;
    const sync = r.state === 'ok' && !s.in_sync ? ` <span class="lf-tag wait">⏳ ${L('nieuwe wijziging wacht op de agent')}</span>` : '';
    return `<div class="px-h"><b>${esc(s.name)}</b> <span class="muted small">${esc(PX_KIND[r.kind] || r.kind || '–')}${r.ctr ? ' · ' + esc(r.ctr) : ''}${r.engine ? ' (' + esc(r.engine) + ')' : ''}</span>
        <span class="lf-tag ${cls}">${txt}</span>${sync}<span class="lp-sp"></span></div>
      ${!s.agent_ok ? `<div class="callout small">⬆ ${L('Agent 1.97.0 of nieuwer nodig. Werk de agent bij in de Agent Manager.')}</div>` : ''}
      ${r.msg ? `<p class="small ${r.state === 'error' ? 'danger-txt' : 'muted'}">${esc(pxMsg(r.msg))}</p>` : ''}`;
  };
  const body = proxies.map((s) => {
    const sites = s.sites || [];
    let inner = '';
    if (pxTab === 'overview') inner = pxOverview(s, d);
    else if (pxTab === 'sites') inner = pxSiteList(s, d);
    else if (pxTab === 'waf') inner = wafPanel(s, d.waf);
    else if (pxTab === 'vp') inner = sites.length ? vpPanel(s) : `<p class="muted small">${L('Nog geen sites.')}</p>`;
    else if (pxTab === 'av') inner = avPanel(s);
    else if (pxTab === 'nids') inner = `<div class="waf-box">${nidsLine(s)} <p class="small"><a class="btn small-btn" href="#ids" data-goto="ids">${L('De meldingen staan bij IDS')} →</a></p></div>`;
    return `<section class="px-srv" data-px-host="${s.id}">${srvHead(s)}${inner}</section>`;
  }).join('');
  const anyDev = proxies.some((s) => (s.sites || []).some((x) => x.devices && !x.rz));
  const devNote = anyDev ? `<p class="small muted">📱 ${d.cookie_domain
    ? L('Toegestane apparaten gelden voor de sites onder {d}. Een apparaat krijgt de sleutel als het RzSense opent; een app met eigen cookies (zoals de Home Assistant-app) moet RzSense daarvoor één keer zelf openen.', { d: d.cookie_domain })
    : L('Toegestane apparaten gelden alleen voor sites onder hetzelfde domein als RzSense, en RzSense heeft geen domeinnaam als adres (Beheer via https).')}</p>` : '';
  box.innerHTML = head + tabBar + (pxTab === 'overview' ? pxAccessBox(d.access) + `<p class="small muted">${L('Mijn netwerk: {n}', { n: d.lan.map((x) => `<code>${esc(x)}</code>`).join(' ') })}</p>` + devNote : '') + body;
  if (pxTab === 'sites') pxFilter();
  if (pxOpen && $('#modal').open && $('#modal').classList.contains('drawer')) pxDrawer(pxOpen[0], pxOpen[1], true);
  box.oninput = (e) => { if (e.target.matches('[data-px-q]')) { pxQ = e.target.value; pxFilter(); } };
  box.onchange = (e) => {
    if (e.target.matches('[data-av-sugg-pick]')) {   // voorstel kiezen = map en site invullen
      const b = e.target.closest('.av-box');
      const x = JSON.parse(b.dataset.avSugg || '[]')[+e.target.value];
      if (!x) return;
      $('[data-av-path]', b).value = x.path; $('[data-av-site]', b).value = x.site || '';
    }
  };
  box.onclick = async (e) => {
    const tb = e.target.closest('[data-px-tab]');
    if (tb) { pxTab = tb.dataset.pxTab; try { localStorage.setItem('rzmon_px_tab', pxTab); } catch (ex) { /* alleen voor nu */ } loadProxy(); return; }
    const fl = e.target.closest('[data-px-f]');
    if (fl) { pxF = fl.dataset.pxF; $$('[data-px-f]', box).forEach((b) => b.classList.toggle('on', b === fl)); pxFilter(); return; }
    const op = e.target.closest('[data-px-open]');
    if (op) { pxDrawer(+op.closest('[data-px-host]').dataset.pxHost, op.dataset.pxOpen); return; }
    const host = e.target.closest('[data-px-host]') ? +e.target.closest('[data-px-host]').dataset.pxHost : 0;
    const ask = e.target.closest('[data-pxa-ask]');
    if (ask) {
      try { const res = await api('proxy_ai_ask', { host_id: host }); const bad = res.ai.last && res.ai.last.status === 'error';
        const n = Object.values(res.ai.items || {}).filter((i) => i.status === 'new').length;
        toast(bad ? res.ai.last.error : (d.ai.auto ? L('Advies ontvangen en toegepast waar het mocht') : L('{n} voorstellen klaar', { n })), bad ? 'err' : undefined); }
      catch (ex) { toast(ex.message, 'err'); }
      loadProxy();
      return;
    }
    if (await pxaClick(e, host)) { loadProxy(); return; }
    const vp = e.target.closest('[data-vp-sug], [data-vp-add], [data-vp-rm], [data-vp-ext]');
    if (vp) {
      const b2 = vp.closest('.vp-box');
      const days = +$('[data-vp-days]', b2).value;
      try {
        if (vp.matches('[data-vp-sug]')) {
          const x = JSON.parse(b2.dataset.vpSugg || '[]')[+vp.dataset.vpSug];
          await api('vp_add', { host_id: host, site: x.site, path: x.path, days, reason: x.reason, source: x.source });
        } else if (vp.matches('[data-vp-add]')) {
          const path = $('[data-vp-path]', b2).value.trim();
          if (!path) { $('[data-vp-path]', b2).focus(); return; }
          await api('vp_add', { host_id: host, site: $('[data-vp-site]', b2).value, path, days, source: 'user' });
        } else if (vp.matches('[data-vp-rm]')) {
          if (!confirm(L('Dit pad weer openzetten?'))) return;
          await api('vp_remove', { id: +vp.dataset.vpRm });
        } else await api('vp_extend', { id: +vp.dataset.vpExt, days: 30 });
        toast(L('Opgeslagen; de agent voert het binnen een minuut door'));
      } catch (ex) { toast(ex.message, 'err'); return; }
      loadProxy();
      return;
    }
    const sa = e.target.closest('[data-av-sugg-add]');   // 1.324.0: een map van een app toevoegen (met de site van die app)
    if (sa) {
      const x = JSON.parse(sa.closest('.av-box').dataset.avSugg || '[]')[+sa.dataset.avSuggAdd];
      if (!x) return;
      try { await api('av_dir_add', { host_id: host, path: x.path, site: x.site || '' }); toast(L('Map toegevoegd; de agent start ClamAV opnieuw met deze map (binnen een minuut)')); } catch (ex) { toast(ex.message, 'err'); return; }
      loadProxy();
      return;
    }
    const av = e.target.closest('[data-av-add], [data-av-rm], [data-av-full], [data-av-op]');
    if (av) {
      const box2 = av.closest('.av-box');
      try {
        if (av.matches('[data-av-add]')) {
          const path = $('[data-av-path]', box2).value.trim();
          if (!path) { $('[data-av-path]', box2).focus(); return; }
          await api('av_dir_add', { host_id: host, path, site: $('[data-av-site]', box2).value });
          toast(L('Map toegevoegd; de agent start ClamAV opnieuw met deze map (binnen een minuut)'));
        } else if (av.matches('[data-av-rm]')) {
          if (!confirm(L('Map {p} niet meer scannen?', { p: av.dataset.avRm }))) return;
          await api('av_dir_remove', { host_id: host, path: av.dataset.avRm }); toast(L('Map weggehaald'));
        } else if (av.matches('[data-av-full]')) {
          await api('av_full', { host_id: host }); toast(L('Volledige scan aangevraagd; die loopt op de achtergrond'));
        } else {
          const del = av.dataset.avOp === 'delete';
          if (!confirm(del ? L('Dit bestand definitief weghalen? Dat kan niet ongedaan worden.') : L('Dit bestand terugzetten op zijn oude plek? Het wordt daarna niet opnieuw in quarantaine gezet.'))) return;
          await api('av_op', { id: +av.dataset.id, op: av.dataset.avOp }); toast(L('Aangevraagd; de agent doet het bij zijn volgende ronde'));
        }
      } catch (ex) { toast(ex.message, 'err'); return; }
      loadProxy();
      return;
    }
    const x = e.target.closest('[data-waf-ex]');
    if (x) {
      if (!confirm(L('Regel {r} op {s} voortaan niet meer melden of tegenhouden?', { r: x.dataset.rule, s: x.dataset.site }))) return;
      x.disabled = true;
      try { await api('waf_except', { host_id: host, site: x.dataset.site, rule: x.dataset.rule }); toast(L('Uitzondering opgeslagen; de agent voert het binnen een minuut door')); loadProxy(); }
      catch (ex) { x.disabled = false; toast(ex.message, 'err'); }
    }
  };
}

/** AI-voorstel toepassen of negeren (op de pagina en in het zijpaneel). @returns {Promise<boolean>} of het een klik daarop was */
async function pxaClick(e, host) {
  const pa = e.target.closest('[data-pxa-apply], [data-pxa-dismiss], [data-pxa-all]');
  if (!pa) return false;
  pa.disabled = true;
  const site = pa.closest('[data-pxa-site]') ? pa.closest('[data-pxa-site]').dataset.pxaSite : '';
  try {
    if (pa.matches('[data-pxa-dismiss]')) { await api('proxy_ai_dismiss', { host_id: host, site }); toast(L('Voorstel genegeerd')); }
    else { const res = await api('proxy_ai_apply', pa.matches('[data-pxa-all]') ? { host_id: host, all: 1 } : { host_id: host, site });
      toast(L('{n} toegepast; de agent voert het binnen een minuut door', { n: res.n })); }
  } catch (ex) { toast(ex.message, 'err'); }
  return true;
}

/** Overzicht: de score van de proxy, wat aandacht vraagt, en het AI-advies */
function pxOverview(s, d) {
  const sites = s.sites || [], on = sites.filter((x) => x.enabled && x.score);
  const avg = on.length ? Math.round(on.reduce((a, x) => a + x.score.n, 0) / on.length) : null;
  const g = avg === null ? '–' : avg >= 85 ? 'A' : avg >= 70 ? 'B' : avg >= 50 ? 'C' : 'D';
  const home = sites.filter((x) => x.enabled && x.lan_mode !== 'off').length;
  const attn = sites.map((x) => [x, pxAttn(x)]).filter(([, w]) => w).sort((a, b) => (a[0].score ? a[0].score.n : 0) - (b[0].score ? b[0].score.n : 0));
  const ai = (s.ai || {}).items || {};
  const sum = attn.length ? L('{n} sites vragen aandacht', { n: attn.length }) : L('Alle sites zijn goed beschermd');
  return `<div class="px-ov">
      <div class="px-ov-score"><span class="px-grade ${pxGradeCls(g)}">${esc(g)}</span>${avg !== null ? `<span class="px-grade-n">${avg}</span>` : ''}</div>
      <div class="px-ov-txt"><b>${esc(sum)}</b><span class="muted small">${esc(L('{a} van de {n} sites zijn afgeschermd (adminpaden of de hele site alleen thuis).', { a: home, n: sites.length }))}</span></div></div>
    ${attn.length ? `<div class="px-attn">${attn.slice(0, 8).map(([x, why]) => {
      const it = ai[x.site], hasAi = it && it.status === 'new' && it.data && pxaChanges(x, it.data).length;
      return `<div class="px-attn-row" data-pxa-site="${esc(x.site)}"><span class="lf-tag wait">${L('Aandacht')}</span>
        <span class="px-attn-txt"><b>${esc(x.site)}</b> ${esc(why)}${hasAi && it.reason ? `<span class="muted small"> · 🤖 ${esc(it.reason)}</span>` : ''}</span>
        <span class="px-attn-acts">${hasAi ? `<button type="button" class="btn small-btn primary" data-pxa-apply>${L('Advies toepassen')}</button>` : ''}
          <button type="button" class="btn small-btn" data-px-open="${esc(x.site)}">${L('Bekijken')}</button></span></div>`;
    }).join('')}</div>` : ''}
    ${d.ai && d.ai.on && sites.length ? pxaHead(s, d.ai) : ''}`;
}

/** Sites: zoeken, filters en een rustige lijst; klik op een site voor het zijpaneel */
function pxSiteList(s, d) {
  const sites = s.sites || [];
  if (!sites.length) return `<p class="muted small">${s.report ? L('Geen sites gevonden in de proxy.') : L('Nog geen rapport van de agent. Dat komt bij zijn volgende ronde (meestal binnen een minuut).')}</p>`;
  const F = [['all', L('Alle')], ['attn', L('Aandacht')], ['home', L('Afgeschermd')], ['open', L('Open voor iedereen')], ['off', L('Uit')]];
  const lan = PX_LAN_SHORT(), rate = Object.fromEntries(PX_RATE()), wafS = Object.fromEntries(WAF_SITE());
  const rows = sites.map((x) => {
    const prot = [x.rate !== 'off' ? `<span class="lf-tag">${esc(L('Rate: {r}', { r: rate[x.rate] || x.rate }))}</span>` : '', x.bots ? `<span class="lf-tag">${L('Bots')}</span>` : '',
      x.devices || x.rz ? `<span class="lf-tag">📱 ${L('Apparaten')}</span>` : '', d.waf && d.waf.on ? `<span class="lf-tag ${x.waf === 'off' ? '' : 'ok'}">WAF${x.waf && x.waf !== 'inherit' ? ': ' + esc(wafS[x.waf] || x.waf) : ''}</span>` : ''].join(' ');
    const f = [x.enabled ? '' : 'off', pxAttn(x) ? 'attn' : '', x.enabled && x.lan_mode !== 'off' ? 'home' : '', x.enabled && x.lan_mode === 'off' ? 'open' : ''].filter(Boolean).join(' ');
    return `<tr class="px-row${x.enabled ? '' : ' dim'}" data-pxf="${f}" data-pxq="${esc((x.site + ' ' + x.names.join(' ') + ' ' + (x.up || '')).toLowerCase())}">
      <td><button type="button" class="px-site-btn" data-px-open="${esc(x.site)}"><b>${esc(x.site)}</b>${x.up ? `<span class="muted small mono">→ ${esc(x.up)}</span>` : ''}</button></td>
      <td><span class="lf-tag ${x.lan_mode === 'off' ? 'wait' : 'ok'}">${esc(x.enabled ? lan[x.lan_mode] || x.lan_mode : L('uit'))}</span></td>
      <td class="px-prot">${x.enabled ? prot : ''}</td>
      <td>${x.score ? `<span class="lf-tag px-score ${pxGradeCls(x.score.grade)}">${esc(x.score.grade)} ${x.score.n}</span>` : ''}</td>
      <td>${x.web && x.web.grade ? `<span class="lf-tag px-score ${pxWebCls(x.web.grade)}" title="${esc(L('Webcheck: https, certificaat en beveiligingsheaders'))}">${esc(x.web.grade)} ${x.web.n}</span>` : '<span class="muted small">–</span>'}</td>
      <td class="nowrap">${x.custom && x.source === 'ai' ? `<span class="lf-tag ok" title="${esc(x.ai_reason || '')}">🤖 ${L('AI')}</span>` : x.custom ? `<span class="lf-tag">${L('eigen')}</span>` : `<span class="muted small">${L('standaard')}</span>`}
        <button type="button" class="icon-btn" data-px-open="${esc(x.site)}" aria-label="${esc(L('{s} openen', { s: x.site }))}">›</button></td></tr>`;
  }).join('');
  return `<div class="px-tools"><input type="search" class="px-search" data-px-q value="${esc(pxQ)}" placeholder="${esc(L('Zoek een site'))}" aria-label="${esc(L('Zoek een site'))}">
      <div class="px-fil" role="group" aria-label="${esc(L('Filter'))}">${F.map(([k, l]) => `<button type="button" class="dchip${pxF === k ? ' on' : ''}" data-px-f="${k}">${esc(l)}</button>`).join('')}</div></div>
    <div class="table-scroll"><table class="vuln-table px-table px-list"><thead><tr><th>${L('Site')}</th><th>${L('Wie mag erbij')}</th><th>${L('Bescherming')}</th><th>${L('Score')}</th><th>${L('Webcheck')}</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>
    <p class="muted small px-none" hidden>${L('Geen sites die hierop passen.')}</p>`;
}
function pxFilter() {
  $$('#proxy-page .px-list').forEach((t) => {
    let n = 0;
    $$('tr.px-row', t).forEach((r) => {
      const ok = (pxF === 'all' || r.dataset.pxf.split(' ').includes(pxF)) && (!pxQ || r.dataset.pxq.includes(pxQ.toLowerCase()));
      r.hidden = !ok; if (ok) n++;
    });
    const none = t.closest('.px-srv').querySelector('.px-none');
    if (none) none.hidden = n > 0;
  });
}

/** Het zijpaneel van een site: score, AI-voorstel, wie mag erbij, verkeer, WAF, aan/uit en terug naar de standaard */
function pxDrawer(host, site, refresh = false) {
  const s = (pxD.servers || []).find((x) => x.id === host);
  const x = s && (s.sites || []).find((y) => y.site === site);
  if (!x) return;
  pxOpen = [host, site];
  const d = pxD, K = PX_SCORE_K(), lan = PX_LAN_SHORT(), help = PX_LAN_HELP();
  const it = ((s.ai || {}).items || {})[x.site];
  const ch = it && it.status === 'new' && it.data ? pxaChanges(x, it.data) : [];
  const F = PXA_FIELD();
  const id = (k) => `px-${k}-${host}-${pxSafe(x.site)}`;
  const html = `<div class="px-dr" data-px-host="${host}" data-px-site="${esc(x.site)}">
    <div class="px-dr-head"><span class="muted small mono">${esc(x.up ? '→ ' + x.up : '')}${x.names.length > 1 ? ' · ' + esc(x.names.slice(1).join(', ')) : ''}</span>
      ${x.score ? `<div class="px-dr-score"><span class="px-grade ${pxGradeCls(x.score.grade)}">${esc(x.score.grade)}</span><span class="px-grade-n">${x.score.n} / 100</span></div>
        <div class="px-tips">${x.score.parts.map((p) => `<div class="px-tip"><span class="px-tip-k">${esc(K[p.k] || p.k)}</span><span class="px-tip-bar"><i style="width:${p.max ? Math.round((p.got / p.max) * 100) : 0}%"></i></span><span class="small">${p.got}/${p.max}</span>${p.tip ? `<span class="small muted">${esc(p.tip)}</span>` : '<span class="small good">✔</span>'}</div>`).join('')}</div>` : ''}</div>
    ${pxWebSec(x)}
    ${ch.length ? `<section class="px-dr-sec px-dr-ai" data-pxa-site="${esc(x.site)}"><h3>🤖 ${L('Voorstel van de AI')}</h3>
        <div>${ch.map(([f, a, b]) => `<span class="pxa-ch">${esc(F[f])}: <s>${esc(pxaVal(f, a))}</s> → <b>${esc(pxaVal(f, b))}</b></span>`).join(' ')}</div>
        ${it.reason ? `<p class="small muted">${esc(it.reason)}</p>` : ''}
        <div class="btn-row"><button type="button" class="btn primary" data-pxa-apply>${L('Toepassen')}</button><button type="button" class="btn" data-pxa-dismiss>${L('Negeren')}</button></div></section>` : ''}
    <section class="px-dr-sec"><h3>${L('Wie mag erbij?')}</h3>
      ${['off', 'paths', 'site'].map((k) => `<label class="px-opt${x.lan_mode === k ? ' on' : ''}"><input type="radio" name="px_lan" value="${k}" data-px="lan_mode" ${x.lan_mode === k ? 'checked' : ''}>
        <span><b>${esc(lan[k])}</b><small>${esc(help[k])}</small></span></label>`).join('')}
      <label class="px-paths-l" ${x.lan_mode === 'paths' ? '' : 'hidden'}>${L('Adminpaden (met een komma ertussen)')}<input type="text" class="mono" data-px="lan_paths" value="${esc(x.lan_paths.replace(/,/g, ', '))}" placeholder="/admin"></label>
      ${x.rz ? `<p class="small muted">📱 ${L('De site van RzSense zelf: je toegestane apparaten komen er altijd bij.')}</p>`
        : `<label class="px-sw">${amSw(id('dev'), x.devices, `data-px="devices" ${s.dev_agent_ok ? '' : 'disabled'}`)} <span>${L('Toegestane apparaten mogen er van buiten bij')}${s.dev_agent_ok ? '' : ` <span class="muted small">(${esc(L('Agent {v} of nieuwer nodig', { v: '1.108.0' }))})</span>`}</span></label>`}</section>
    <section class="px-dr-sec"><h3>${L('Verkeer')}</h3>
      <label>${L('Te veel verzoeken afremmen')}<select data-px="rate">${PX_RATE().map(([k, l]) => `<option value="${k}" ${k === x.rate ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
      <label class="px-sw">${amSw(id('bots'), x.bots, 'data-px="bots"')} <span>${L('Slechte bots en scanners weren')}</span></label></section>
    ${d.waf && d.waf.on ? `<section class="px-dr-sec"><h3>WAF</h3>
      <label>${L('Op deze site')}<select data-px="waf">${WAF_SITE().map(([k, l]) => `<option value="${k}" ${k === (x.waf || 'inherit') ? 'selected' : ''}>${esc(l)}</option>`).join('')}</select></label>
      ${wafSiteStats((s.waf_stats || {})[x.site])}</section>` : ''}
    <section class="px-dr-sec"><label class="px-sw">${amSw(id('on'), x.enabled, 'data-px="enabled"')} <span><b>${L('Bescherming aan voor deze site')}</b></span></label>
      ${x.custom ? `<button type="button" class="btn" data-px-reset>↺ ${L('Terug naar de standaard')}</button>` : `<p class="small muted">${L('Deze site volgt de standaard uit de beheerportal.')}</p>`}
      <p class="small muted">${L('Wijzigingen gaan binnen een minuut naar de proxy.')}</p></section></div>`;
  if (refresh) { $('#modal-title').textContent = x.site; $('#modal-body').innerHTML = html; return; }
  modal({ title: x.site, body: html, drawer: true, buttons: [{ label: L('Sluiten'), onClick: () => $('#modal').close() }] });
  const mb = $('#modal-body'), sig = { signal: modalSignal() };
  const save = async (extra = {}) => {
    const c = $('.px-dr', mb);
    if (!c) return;
    const v = (k) => $(`[data-px="${k}"]`, c);
    const lanMode = ($('[data-px="lan_mode"]:checked', c) || {}).value || 'off';
    const body = { host_id: +c.dataset.pxHost, site: c.dataset.pxSite, enabled: v('enabled').checked, lan_mode: lanMode, lan_paths: v('lan_paths').value, rate: v('rate').value,
      bots: v('bots').checked, ...(v('waf') ? { waf: v('waf').value } : {}), ...(v('devices') && !v('devices').disabled ? { devices: v('devices').checked } : {}), ...extra };
    try { await api('proxy_site_save', body); toast(extra.reset ? L('Terug naar de standaard') : L('Opgeslagen; de agent voert het binnen een minuut door')); await loadProxy(); }
    catch (ex) { toast(ex.message, 'err'); }
  };
  mb.addEventListener('change', (e) => {
    const c = $('.px-dr', mb);
    if (!c || !e.target.dataset.px) return;
    if (e.target.dataset.px === 'lan_mode') {
      $$('.px-opt', c).forEach((o) => o.classList.toggle('on', $('input', o).checked));
      const p = $('.px-paths-l', c);
      p.hidden = e.target.value !== 'paths';
      if (!p.hidden && !$('input', p).value.trim()) { $('input', p).focus(); return; }   // eerst een pad invullen
    }
    save();
  }, sig);
  mb.addEventListener('click', async (e) => {
    if (e.target.closest('[data-px-reset]')) { save({ reset: 1 }); return; }
    const wb = e.target.closest('[data-px-web]');   // 1.299.0: webcheck nu
    if (wb) {
      wb.disabled = true; wb.textContent = '⏳ ' + L('Bezig…');
      try { const r = await api('webcheck_run', { host_id: host, site }); x.web = r.web; } catch (ex) { toast(ex.message, 'err'); }
      if (pxOpen && pxOpen[1] === site) pxDrawer(host, site, true);
      return;
    }
    if (await pxaClick(e, host)) await loadProxy();
  }, sig);
  $('#modal').addEventListener('close', () => { pxOpen = null; }, { once: true });
}

// 1.256.0: AI-advies per site
const PXA_FIELD = () => ({ lan_mode: L('Wie mag erbij'), lan_paths: L('Adminpaden'), rate: L('Rate limit'), bots: L('Bots weren'), waf: L('WAF') });
const pxaVal = (f, v) => {
  if (f === 'lan_mode') return (PX_LAN().find(([k]) => k === v) || [, v])[1];
  if (f === 'rate') return (PX_RATE().find(([k]) => k === v) || [, v])[1];
  if (f === 'waf') return (WAF_SITE().find(([k]) => k === v) || [, v])[1];
  if (f === 'bots') return v ? L('aan') : L('uit');
  return String(v || '–').replace(/,/g, ', ');
};
/** Wat het voorstel verandert (zelfde vergelijking als de server) */
function pxaChanges(x, d) {
  const out = [];
  for (const f of ['lan_mode', 'lan_paths', 'rate', 'bots', 'waf']) {
    if (f === 'lan_paths' && d.lan_mode !== 'paths') continue;
    const cur = f === 'waf' ? (x.waf || 'inherit') : x[f];
    if (f === 'bots' ? !!cur !== !!d[f] : String(cur ?? '') !== String(d[f] ?? '')) out.push([f, cur, d[f]]);
  }
  return out;
}
/** Kop van het AI-advies bij een server: laatste vraag, samenvatting, Vraag advies en Alles toepassen */
function pxaHead(s, cfg) {
  const a = s.ai || {}, last = a.last;
  const open = Object.values(a.items || {}).filter((i) => i.status === 'new').length;
  const st = !last ? `<span class="muted small">${L('Nog geen advies gevraagd.')}</span>`
    : last.status === 'error' ? `<span class="lf-tag bad">✘ ${esc(last.error || L('mislukt'))}</span>`
    : ['pending', 'running'].includes(last.status) ? `<span class="lf-tag wait">⏳ ${L('bezig')}</span>`
    : `<span class="muted small">${L('Laatste advies {t}', { t: esc(ago(last.at)) })} · ${esc(last.model || last.provider)}${last.auto ? ' · ' + L('vanzelf') : ''}</span>${last.error ? ` <span class="lf-tag bad">${esc(last.error)}</span>` : ''}`;
  return `<div class="pxa-box"><div class="px-h"><b>🤖 ${L('AI-advies')}</b> <span class="lf-tag ${cfg.auto ? 'ok' : ''}">${cfg.auto ? L('Automatisch') : L('Zelf beheren')}</span> ${st}<span class="lp-sp"></span>
      ${open ? `<button type="button" class="btn small-btn" data-pxa-all>✔ ${L('Alles toepassen ({n})', { n: open })}</button>` : ''}
      <button type="button" class="btn small-btn primary" data-pxa-ask>🤖 ${L('Vraag advies')}</button></div>
    ${last && last.summary ? `<p class="small">${esc(last.summary)}</p>` : ''}
    ${last && last.note ? `<p class="small muted">${esc(last.note)}</p>` : ''}</div>`;
}

// 1.258.0: score per site en virtual patching
const PX_SCORE_K = () => ({ access: L('Wie mag erbij'), rate: L('Rate limit'), bots: L('Bots weren'), waf: L('WAF'), vuln: L('Bekende lekken'), upload: L('Uploads scannen'), off: L('Uit') });
const pxGradeCls = (g) => ({ A: 'ok', B: 'ok', C: 'wait', D: 'bad' }[g] || '');
// 1.299.0: webcheck (A tot F)
const pxWebCls = (g) => ({ A: 'ok', B: 'ok', C: 'wait', D: 'wait', E: 'bad', F: 'bad' }[g] || '');
const PX_WEB_K = () => ({ tls: L('https en certificaat'), redirect: L('http naar https'), hsts: 'HSTS', csp: 'Content-Security-Policy', frame: L('Frames'), nosniff: 'nosniff',
  referrer: 'Referrer-Policy', perms: 'Permissions-Policy', leak: L('Versies verborgen') });
function pxWebSec(x) {
  const w = x.web, K = PX_WEB_K();
  const btn = isAdmin() ? `<button type="button" class="btn small-btn" data-px-web>${w ? '↻ ' + L('Opnieuw controleren') : '🌐 ' + L('Nu controleren')}</button>` : '';
  // 1.322.2: een naam als app.* zonder bekend domein wordt nooit gecontroleerd: zeg dat, in plaats van "nog niet gecontroleerd"
  if (!w && x.web_target === null) return `<section class="px-dr-sec px-web"><h3>🌐 ${L('Webcheck')}</h3><p class="small warn-txt">${esc(L('Deze site heeft geen volledige naam ({s}), dus RzSense weet niet welk adres het moet opvragen.', { s: x.site }))}</p>
    <p class="small muted">${L('Vul bij Instellingen → Web en buitenkant → Reverse proxy en WAF het veld Domein voor namen als naam.* in (bv. example.nl). Daarna controleert RzSense de site elke dag.')}</p></section>`;
  if (!w) return `<section class="px-dr-sec px-web"><h3>🌐 ${L('Webcheck')}</h3><p class="small muted">${L('Nog niet gecontroleerd. RzSense vraagt de site zelf op en kijkt naar https, het certificaat en de beveiligingsheaders.')}</p>${btn}</section>`;
  return `<section class="px-dr-sec px-web"><h3>🌐 ${L('Webcheck')}</h3>
    <div class="px-dr-score"><span class="px-grade ${pxWebCls(w.grade)}">${esc(w.grade)}</span><span class="px-grade-n">${w.n} / 100</span>
      <span class="muted small">${esc(L('gecontroleerd {t}', { t: ago(w.at) }))}</span></div>
    ${w.err ? `<p class="small err-txt">${esc(w.err)}</p>` : ''}
    <ul class="px-web-l">${w.parts.filter((p) => !w.err || p.k === 'tls').map((p) => `<li class="${p.ok ? 'ok' : p.got ? 'half' : 'no'}"><span aria-hidden="true">${p.ok ? '✔' : p.got ? '◐' : '✘'}</span>
      <b>${esc(K[p.k] || p.k)}</b> <span class="muted small">${esc(p.note)}</span></li>`).join('')}</ul>
    ${btn}</section>`;
}
const VP_DAYS = () => [[7, L('7 dagen')], [30, L('30 dagen')], [90, L('90 dagen')], [0, L('zonder einde')]];
const vpSite = (x) => (x === '*' ? L('alle sites') : x);
/** Op de pagina Reverse proxy: paden die dicht staan (virtual patching), voorstellen en zelf toevoegen */
function vpPanel(s) {
  const v = s.vpatch || { active: [], suggest: [] };
  const days = VP_DAYS().map(([k, l]) => `<option value="${k}" ${k === 30 ? 'selected' : ''}>${esc(l)}</option>`).join('');
  const act = v.active.map((a) => `<tr class="${a.expired ? 'dim' : ''}"><td>${esc(vpSite(a.site))}</td><td class="mono small">${esc(a.path)}</td><td class="small">${esc(a.reason || '')}</td>
      <td class="small nowrap">${a.expired ? `<span class="lf-tag">${L('verlopen')}</span>` : a.expires ? esc(L('tot {d}', { d: fmtDateTime(a.expires) })) : L('zonder einde')}</td>
      <td class="nowrap"><button type="button" class="btn small-btn" data-vp-ext="${a.id}">+30 ${L('dagen')}</button> <button type="button" class="btn small-btn" data-vp-rm="${a.id}">${L('Weer open')}</button></td></tr>`).join('');
  const sug = v.suggest.map((x, i) => `<tr><td>${esc(vpSite(x.site))}</td><td class="mono small">${esc(x.path)}</td>
      <td class="small">${esc(x.reason)}${x.n ? ` <span class="muted">· ${L('{n}× van {i} IP\'s', { n: x.n, i: x.ips })}${x.blocked ? ' · ' + L('WAF hield het tegen') : ''}</span>` : ''}</td>
      <td class="nowrap"><button type="button" class="btn small-btn primary" data-vp-sug="${i}">🩹 ${L('Dichtzetten')}</button></td></tr>`).join('');
  return `<div class="waf-box vp-box" data-vp-sugg="${esc(JSON.stringify(v.suggest))}"><div class="px-h"><b>🩹 ${L('Paden dichtzetten (virtual patching)')}</b>
      <span class="muted small">${L('{n} dicht', { n: v.active.filter((a) => !a.expired).length })}</span><span class="lp-sp"></span>
      <select data-vp-days aria-label="${esc(L('Hoe lang'))}">${days}</select></div>
    ${s.vp_agent_ok === false ? `<div class="callout small">⬆ ${L('Agent 1.100.0 of nieuwer nodig voor virtual patching. Werk de agent bij in de Agent Manager.')}</div>` : ''}
    ${act ? `<div class="table-scroll"><table class="vuln-table"><thead><tr><th>${L('Site')}</th><th>${L('Pad')}</th><th>${L('Waarom')}</th><th>${L('Hoe lang')}</th><th></th></tr></thead><tbody>${act}</tbody></table></div>` : `<p class="muted small">${L('Nog geen paden dichtgezet.')}</p>`}
    ${sug ? `<details class="vp-sug"><summary class="small"><b>${L('Voorstellen ({n})', { n: v.suggest.length })}</b></summary><div class="table-scroll"><table class="vuln-table"><tbody>${sug}</tbody></table></div></details>` : ''}
    <div class="av-add"><select data-vp-site aria-label="${esc(L('Site'))}"><option value="*">${esc(L('alle sites'))}</option>${(s.sites || []).map((x) => `<option value="${esc(x.site)}">${esc(x.site)}</option>`).join('')}</select>
      <input type="text" class="mono" data-vp-path placeholder="/xmlrpc.php" aria-label="${esc(L('Pad'))}">
      <button type="button" class="btn small-btn" data-vp-add>＋ ${L('Dichtzetten')}</button></div></div>`;
}

// 1.257.0: ClamAV op de reverse proxy
const AV_STATE = () => ({ ok: ['ok', '✔ ' + L('actief')], starting: ['wait', '⏳ ' + L('wordt gestart')], lowmem: ['bad', '✘ ' + L('te weinig geheugen')],
  error: ['bad', '✘ ' + L('fout')], off: ['', L('uit')], unsupported: ['wait', L('niet ondersteund')] });
const avMsg = (m) => {
  if (!m) return '';
  const r = [[/^te weinig vrij geheugen: (\d+) MB, nodig (\d+) MB$/, (x) => L('te weinig vrij geheugen: {a} MB, nodig {b} MB', { a: x[1], b: x[2] })],
    [/^klaar; nieuwe bestanden worden vanaf nu gescand$/, () => L('klaar; nieuwe bestanden worden vanaf nu gescand')],
    [/^ClamAV start nog/, () => L('ClamAV start nog (virusdefinities laden; de eerste keer een paar minuten)')],
    [/^meer dan 2000 nieuwe bestanden/, () => L('meer dan 2000 nieuwe bestanden in één minuut: start een volledige scan')],
    [/^de container draait niet$/, () => L('de container draait niet')], [/^geen Podman of Docker gevonden$/, () => L('geen Podman of Docker gevonden')],
    [/^starten mislukt: (.*)$/s, (x) => L('starten mislukt: {m}', { m: x[1] })]];
  for (const [re, f] of r) { const x = m.match(re); if (x) return f(x); }
  return m;
};
const avWhy = (w) => ({ 'bestaat niet': L('bestaat niet'), 'geen map': L('geen map'), systeemmap: L('systeemmap'), 'buiten het plafond (AV_DIRS_MAX)': L('buiten het plafond (AV_DIRS_MAX)') }[w] || w);
const AV_EV = () => ({ found: ['bad', L('gemeld')], quarantined: ['wait', L('in quarantaine')], restored: ['ok', L('teruggezet')], deleted: ['', L('weggehaald')] });

/** Op de pagina Reverse proxy: ClamAV per server (stand, mappen per site, voorstellen, vondsten met terugzetten) */
function avPanel(s) {
  const a = s.av || {};
  const [cls, txt] = AV_STATE()[a.state] || ['wait', '⏳ ' + L('wacht op de agent')];
  const siteOpts = (s.sites || []).map((x) => `<option value="${esc(x.site)}">${esc(x.site)}</option>`).join('');
  const dirs = (a.dirs || []).map((d) => `<span class="av-dir ${d.ok === false ? 'bad' : ''}" title="${esc(d.ok === false ? avWhy(d.why) : '')}">${d.site ? `<b>${esc(d.site)}</b> ` : ''}<code>${esc(d.path)}</code>${d.ok === false ? ` ✘ ${esc(avWhy(d.why))}` : d.ok ? ' ✔' : ''}
      <button type="button" class="btn small-btn" data-av-rm="${esc(d.path)}" aria-label="${esc(L('Weghalen'))}">×</button></span>`).join('');
  // 1.324.0: de mappen per app (container), met waar ze in de app zitten; mappen die op uploads lijken krijgen een label
  const apps = {};
  (a.suggest || []).forEach((x, i) => { (apps[x.ctr] ||= []).push({ ...x, i }); });
  const upl = (x) => /(upload|data|files|media|photo|picture|document|share|storage|nextcloud)/i.test(x.dest || x.path) && !/(config|conf|db|database|cache|log|tmp|mysql|maria|postgres|redis|cert|ssl)/i.test(x.dest || x.path);
  const appList = Object.keys(apps).sort((p, q) => (apps[q].some(upl) - apps[p].some(upl)) || p.localeCompare(q)).map((c) => {
    const list = apps[c], site = (list.find((x) => x.site) || {}).site, likely = list.some(upl);
    return `<details class="av-app"${likely ? ' open' : ''}><summary><b>${esc(c)}</b>${site ? ` <span class="muted">· ${esc(site)}</span>` : ''} <span class="muted small">${esc(list.length === 1 ? L('1 map') : L('{n} mappen', { n: list.length }))}</span>${likely ? ` <span class="lf-tag ok">${esc(L('uploads?'))}</span>` : ''}</summary>
      ${list.map((x) => `<div class="av-sug"><span class="av-sug-p"><code>${esc(x.path)}</code>${x.dest ? `<small class="muted">${esc(L('in de app: {d}', { d: x.dest }))}</small>` : ''}</span>
        ${upl(x) ? `<span class="lf-tag ok">${esc(L('uploads?'))}</span>` : ''}<button type="button" class="btn small-btn" data-av-sugg-add="${x.i}">＋ ${esc(L('Toevoegen'))}</button></div>`).join('')}</details>`;
  }).join('');
  // 1.267.0: de vondsten zelf (met Terugzetten/Weghalen) staan bij IDS → incident "Malware gevonden"
  const nFound = (a.events || []).filter((e) => e.status === 'found' || e.status === 'quarantined').length;
  const nQ = (a.events || []).filter((e) => e.status === 'quarantined').length;
  return `<div class="waf-box av-box" data-av-sugg="${esc(JSON.stringify(a.suggest || []))}"><div class="px-h"><b>🦠 ClamAV</b> <span class="lf-tag ${cls}">${txt}</span>
      <span class="muted small">${a.sigs ? esc(a.sigs) : ''}${a.mem ? ' · ' + L('{n} MB vrij', { n: a.mem }) : ''}${a.state === 'ok' ? ' · ' + L('{n} nieuwe bestanden gescand (laatste ronde)', { n: a.new || 0 }) : ''}</span><span class="lp-sp"></span>
      ${a.full === 'running' || a.full === 'requested' ? `<span class="lf-tag wait">⏳ ${L('volledige scan loopt')}</span>` : `<button type="button" class="btn small-btn" data-av-full ${(a.dirs || []).length ? '' : 'disabled'}>🔍 ${L('Volledige scan')}</button>`}</div>
    ${s.av_agent_ok === false ? `<div class="callout small">⬆ ${L('Agent 1.99.0 of nieuwer nodig voor ClamAV. Werk de agent bij in de Agent Manager.')}</div>` : ''}
    ${a.msg ? `<p class="small ${['error', 'lowmem'].includes(a.state) ? 'danger-txt' : 'muted'}">${esc(avMsg(a.msg))}</p>` : ''}
    <div class="small"><b>${L('Uploadmappen')}</b></div>
    <div class="av-dirs">${dirs || `<span class="muted small">${L('Nog geen mappen. Kies hieronder een voorstel of vul een map in.')}</span>`}</div>
    ${appList ? `<div class="small av-apps-h"><b>${L('Mappen per app')}</b> <span class="muted">${L('alleen mappen die ClamAV mag scannen; klik op een app om zijn mappen te zien')}</span></div><div class="av-apps">${appList}</div>
      <div class="small av-apps-h"><b>${L('Zelf een map invullen')}</b></div>` : ''}
    <div class="av-add">
      <select data-av-site aria-label="${esc(L('Site'))}"><option value="">${esc(L('Site (optioneel)'))}</option>${siteOpts}</select>
      <input type="text" class="mono" data-av-path placeholder="/srv/nextcloud/data" aria-label="${esc(L('Map'))}">
      <button type="button" class="btn small-btn primary" data-av-add>＋ ${L('Toevoegen')}</button></div>
    <p class="small">${nFound ? `🦠 <b>${L('{n} vondsten', { n: nFound })}</b>${nQ ? ' · ' + L('{n} in quarantaine', { n: nQ }) : ''} · <a class="btn small-btn" href="#ids" data-to-idscat="malware">${L('Bekijken en afhandelen bij IDS')} →</a>` : `<span class="muted">${L('Nog niets gevonden.')}</span>`}</p></div>`;
}

/** Per site: wat de WAF de laatste 14 dagen zag, en wat hij bij elke stand van de slider tegengehouden had */
function wafSiteStats(st) {
  if (!st || !st.seen) return `<div class="muted small">${L('geen aanvallen gezien')}</div>`;
  return `<div class="small waf-st" title="${esc(L('Laatste 14 dagen'))}">${L('{n} gezien', { n: st.seen })} · <b>${L('{n} tegengehouden', { n: st.blocked })}</b>
    <div class="muted">${L('zou tegenhouden: {a} (alleen zeker) · {b} (streng)', { a: st.sure, b: st.strict })}</div></div>`;
}

/** Op de pagina Reverse proxy: stand van de WAF en de laatste meldingen, met "dit is normaal" */
function wafPanel(s, cfg) {
  const w = s.waf || {};
  const [cls, txt] = WAF_STATE()[w.state] || ['wait', '⏳ ' + L('wacht op de agent')];
  // 1.267.0: per regel en site samengevat (14 dagen) om af te stellen; de losse aanvallen handel je af bij IDS
  const rows = (s.waf_rules || []).map((r) => `<tr><td class="small mono">${esc(r.rule || '–')}${r.vpatch ? ` <span class="lf-tag">${L('bekend lek')}</span>` : ''}<div class="muted small">${esc(r.uri || '')}</div></td>
      <td>${esc(r.site || '–')}</td><td class="num"><b>${r.n}</b></td><td class="num">${r.blocked ? `<span class="lf-tag bad">🛡️ ${r.blocked}</span>` : `<span class="lf-tag">👁 ${L('gemeld')}</span>`}</td>
      <td class="num hide-m">${r.ips}</td><td class="nowrap small hide-m">${esc(ago(r.last))}</td>
      <td>${r.rule && r.site ? `<button type="button" class="btn small-btn need-admin" data-waf-ex data-site="${esc(r.site)}" data-rule="${esc(r.rule)}" title="${esc(L('Valse melding: deze regel op deze site voortaan overslaan'))}">⚙️ ${L('Overslaan op deze site')}</button>` : ''}</td></tr>`).join('');
  return `<div class="waf-box"><div class="px-h"><b>🧱 ${L('WAF')}</b> <span class="lf-tag ${cls}">${txt}</span>
      <span class="muted small">${esc({ detect: L('Detecteren'), sure: L('Verzoek tegenhouden (alleen zeker)'), strict: L('Verzoek tegenhouden (streng)') }[cfg.mode] || cfg.mode)}</span>
      ${w.test === 'ok' ? `<span class="lf-tag ok">✔ ${L('zelftest')}</span>` : w.test === 'fail' ? `<span class="lf-tag bad">✘ ${L('zelftest')}</span>` : ''}<span class="lp-sp"></span>
      <button type="button" class="btn small-btn" data-to-idscat="weblog">🕸️ ${L('Webaanvallen bij IDS')} →</button></div>
    ${s.waf_agent_ok === false ? `<div class="callout small">⬆ ${L('Agent 1.98.0 of nieuwer nodig voor de WAF. Werk de agent bij in de Agent Manager.')}</div>` : ''}
    ${w.msg || w.test_msg ? `<p class="small ${w.state === 'error' || w.test === 'fail' ? 'danger-txt' : 'muted'}">${esc(wafMsg(w.state === 'error' ? w.msg : (w.test_msg || w.msg)))}</p>` : ''}
    ${wafSwagHelp(w)}
    ${rows ? `<div class="small"><b>${L('Afstellen per regel')}</b> <span class="muted">${L('(14 dagen; de losse aanvallen handel je af bij IDS)')}</span></div>
      <div class="table-scroll"><table class="vuln-table no-stack"><thead><tr><th>${L('Regel')}</th><th>${L('Site')}</th><th class="num">${L('Keer')}</th><th class="num">${L('Tegengehouden')}</th><th class="num hide-m">${L("IP's")}</th><th class="hide-m">${L('Laatst')}</th><th></th></tr></thead><tbody>${rows}</tbody></table></div>`
      : `<p class="muted small">${L('Nog geen aanvallen gezien door de WAF.')}</p>`}</div>`;
}

/** De slider (zonder naam) volgt het verborgen veld waf_mode, dat met de instellingen wordt opgeslagen */
function wafRangeSync(fallback) {
  const r = $('#waf-mode-range'), h = $('#settings-form [name="waf_mode"]');
  if (!r || !h) return;
  const sync = () => { $('#waf-mode-txt').textContent = WAF_MODE_TXT()[WAF_MODES[+r.value]] || ''; };
  r.value = String(Math.max(0, WAF_MODES.indexOf(h.value || fallback || 'detect')));
  sync();
  r.oninput = () => { h.value = WAF_MODES[+r.value]; sync(); };
}

// 1.259.0: advies voor alle velden (AI of standaard), daarna gewoon aan te passen
const PXF_LABEL = () => ({ proxy_on: L('Reverse proxy beschermen (hoofdschakelaar)'), proxy_def_lan: L('Adminpagina\'s en beheerprogramma\'s alleen vanaf mijn netwerk'),
  proxy_def_rate: L('Te veel verzoeken afremmen (rate limit)'), proxy_def_bots: L('Bots weren'), proxy_def_devices: L('Toegestane apparaten'), waf_on: L('WAF aan'), waf_mode: L('Wat de WAF doet'),
  waf_share: L('Delen met de CrowdSec-community'), proxy_ai_on: L('AI-advies voor de reverse proxy'), proxy_ai_auto: L('Wie voert het advies door'),
  av_on: L('ClamAV aan'), av_notify: L('Melden'), av_move: L('Verplaatsen'), nids_on: L('Suricata aan'), nids_profile: L('Regelprofiel'),
  nids_min_sev: L('Melden vanaf ernst'), proxy_lan_extra: L('Extra netwerken die bij "mijn netwerk" horen'), nids_iface: L('Netwerkinterface') });
function pxfVal(k, v) {
  if (k === 'proxy_def_rate') return (PX_RATE().find(([x]) => x === v) || [, v])[1];
  if (k === 'waf_mode') return { detect: L('Detecteren'), sure: L('Verzoek tegenhouden (alleen zeker)'), strict: L('Verzoek tegenhouden (streng)') }[v] || v;
  if (k === 'proxy_ai_auto') return v ? L('Automatisch') : L('Zelf beheren');
  if (k === 'nids_profile') return { web: L('Web'), balanced: L('Gebalanceerd'), full: L('Alles') }[v] || v;
  if (k === 'nids_min_sev') return { 1: L('1: alleen ernstig'), 2: L('2: ernstig en middel'), 3: L('3: alles') }[v] || v;
  if (k === 'proxy_lan_extra' || k === 'nids_iface') return v || '–';
  return v ? L('aan') : L('uit');
}
/** Eén veld in het formulier zetten (zoals de gebruiker het zou doen), zodat het wordt opgeslagen */
function pxfSet(k, v, reason) {
  const f = $('#settings-form');
  const el = f && f.elements[k];
  if (!el) return;
  if (el.type === 'checkbox') el.checked = !!v;
  else if (k === 'proxy_ai_auto') el.value = v ? '1' : '0';
  else el.value = v;
  if (k === 'waf_mode') wafRangeSync();
  if (k === 'proxy_ai_auto') pxaAutoSync();
  el.dispatchEvent(new Event('change', { bubbles: true }));
  const lab = (k === 'waf_mode' ? $('#waf-mode-range') : el).closest('label');
  if (lab) { lab.classList.add('pxf-filled'); lab.title = reason || ''; }
}
function pxfRender(r) {
  const out = $('#pxf-out');
  if (!out) return;
  const F = PXF_LABEL();
  const rows = Object.entries(r.fields).map(([k, x]) => {
    const same = String(x.value) === String(x.current);
    return `<tr class="${same ? 'dim' : ''}"><td>${esc(F[k] || k)}</td><td class="small nowrap">${esc(pxfVal(k, x.current))}${same ? '' : ` → <b>${esc(pxfVal(k, x.value))}</b>`}</td>
      <td class="small">${esc(x.reason)} ${x.source === 'ai' ? '<span class="lf-tag ok">🤖 AI</span>' : `<span class="lf-tag">${L('standaard')}</span>`}</td>
      <td>${same ? '<span class="small good">✔</span>' : `<button type="button" class="btn small-btn" data-pxf-one="${esc(k)}">${L('Invullen')}</button>`}</td></tr>`;
  }).join('');
  const todo = Object.values(r.fields).filter((x) => String(x.value) !== String(x.current)).length;
  const dirs = (r.dirs || []).map((x, i) => `<tr><td>${esc(x.site)}</td><td class="mono small">${esc(x.path)}</td><td class="small muted">${esc(x.ctr)}</td><td><button type="button" class="btn small-btn" data-pxf-dir="${i}">＋ ${L('Toevoegen')}</button></td></tr>`).join('');
  out.innerHTML = `${r.summary ? `<p class="small">${esc(r.summary)}</p>` : ''}
    <div class="table-scroll"><table class="vuln-table pxf-table"><thead><tr><th>${L('Veld')}</th><th>${L('Nu → advies')}</th><th>${L('Waarom')}</th><th>${todo ? `<button type="button" class="btn small-btn primary" data-pxf-all>✔ ${L('Alles invullen ({n})', { n: todo })}</button>` : ''}</th></tr></thead><tbody>${rows}</tbody></table></div>
    ${dirs ? `<p class="small"><b>${L('Uploadmappen voor ClamAV (voorstel)')}</b></p><div class="table-scroll"><table class="vuln-table"><tbody>${dirs}</tbody></table></div>` : ''}
    ${r.sites_asked ? `<p class="small muted">🤖 ${L('De AI maakt ook het advies per site; dat staat binnen een paar minuten op de pagina Reverse proxy.')}</p>` : ''}`;
  out.onclick = async (e) => {
    const one = e.target.closest('[data-pxf-one]'), all = e.target.closest('[data-pxf-all]'), dir = e.target.closest('[data-pxf-dir]');
    if (one) { const x = r.fields[one.dataset.pxfOne]; pxfSet(one.dataset.pxfOne, x.value, x.reason); x.current = x.value; pxfRender(r); }
    if (all) { Object.entries(r.fields).forEach(([k, x]) => { if (String(x.value) !== String(x.current)) { pxfSet(k, x.value, x.reason); x.current = x.value; } }); pxfRender(r); toast(L('Advies ingevuld; je kunt alles nog aanpassen')); }
    if (dir) {
      const x = r.dirs[+dir.dataset.pxfDir];
      try { await api('av_dir_add', { host_id: x.host_id, path: x.path, site: x.site }); r.dirs.splice(+dir.dataset.pxfDir, 1); pxfRender(r); toast(L('Map toegevoegd; de agent start ClamAV opnieuw met deze map (binnen een minuut)')); }
      catch (ex) { toast(ex.message, 'err'); }
    }
  };
}
/** Beheerportal: de knop, en bij een nog niet ingestelde proxy meteen het standaardadvies laten zien */
function pxfInit(d) {
  const btn = $('#pxf-btn');
  if (!btn) return;
  const ai = d.ai && d.ai.ai_on;
  $('#pxf-note').textContent = ai ? L('Met AI: de AI kiest per veld de beste waarde.') : L('AI-advies staat uit: RzSense vult de standaardwaarden in.');
  btn.onclick = async () => {
    try { const r = await api('proxy_fill_advice', { ai: ai ? 1 : 0 }); if (r.note) $('#pxf-note').textContent = r.note; pxfRender(r); }
    catch (ex) { toast(ex.message, 'err'); }
  };
  if (!d.on && !$('#pxf-out').innerHTML) api('proxy_fill_advice', { ai: 0 }).then(pxfRender).catch(() => {});
}

// 1.260.0: Suricata op het proxynetwerk
const NIDS_STATE = () => ({ ok: ['ok', '✔ ' + L('actief')], starting: ['wait', '⏳ ' + L('wordt gestart')], lowmem: ['bad', '✘ ' + L('te weinig geheugen')],
  error: ['bad', '✘ ' + L('fout')], off: ['', L('uit')], unsupported: ['wait', L('niet ondersteund')] });
const nidsMsg = (m) => {
  if (!m) return '';
  const r = [[/^te weinig vrij geheugen: (\d+) MB, nodig (\d+) MB$/, (x) => L('te weinig vrij geheugen: {a} MB, nodig {b} MB', { a: x[1], b: x[2] })],
    [/^geen netwerkbrug gevonden/, () => L('geen netwerkbrug gevonden (stel de interface in RzSense in)')],
    [/^regels worden opgehaald/, () => L('regels worden opgehaald (de eerste keer een paar minuten)')],
    [/^Suricata start nog$/, () => L('Suricata start nog')], [/^geen reverse proxy in Podman of Docker gevonden$/, () => L('geen reverse proxy in Podman of Docker gevonden')],
    [/^regels bijwerken mislukt: (.*)$/, (x) => L('regels bijwerken mislukt: {m}', { m: x[1] })], [/^de container draait niet$/, () => L('de container draait niet')],
    [/^starten mislukt: (.*)$/s, (x) => L('starten mislukt: {m}', { m: x[1] })]];
  for (const [re, f] of r) { const x = m.match(re); if (x) return f(x); }
  return m;
};
function nidsLine(s) {
  const n = s.nids || {};
  const [cls, txt] = NIDS_STATE()[n.state] || ['wait', '⏳ ' + L('wacht op de agent')];
  return `<div class="px-h"><b>👀 ${L('Suricata (proxynetwerk)')}</b> <span class="lf-tag ${cls}">${txt}</span>
    <span class="muted small">${(n.ifaces || []).length ? esc(n.ifaces.join(', ')) : ''}${n.rules ? ' · ' + L('{n} regels', { n: n.rules.toLocaleString(LOCALE) }) : ''}${n.mem ? ' · ' + L('{n} MB vrij', { n: n.mem }) : ''}${n.total ? ' · ' + L('{n} meldingen', { n: n.total }) : ''}</span></div>
    ${s.nids_agent_ok === false ? `<div class="callout small">⬆ ${L('Agent 1.101.0 of nieuwer nodig voor Suricata op het proxynetwerk. Werk de agent bij in de Agent Manager.')}</div>` : ''}
    ${n.msg ? `<p class="small ${['error', 'lowmem'].includes(n.state) ? 'danger-txt' : 'muted'}">${esc(nidsMsg(n.msg))}</p>` : ''}
    ${(n.found || []).length ? `<p class="small muted">${L('Gevonden bruggen van je proxy: {b}', { b: esc(n.found.join(', ')) })}</p>` : ''}`;
}
function nidsSettings(d) {
  const box = $('#nids-status');
  if (!box) return;
  const px = d.servers.filter((s) => s.role);
  box.innerHTML = !d.nids || !d.nids.on || !px.length ? '' : px.map((s) => `<div class="px-srv">${nidsLine(s).replace('👀 ' + L('Suricata (proxynetwerk)'), esc(s.name))}</div>`).join('');
}

/** Beheerportal: ClamAV per proxyserver (stand, geheugen, definities) */
function avSettings(d) {
  const box = $('#av-status');
  if (!box) return;
  const px = d.servers.filter((s) => s.role);
  box.innerHTML = !d.av || !d.av.on || !px.length ? '' : px.map((s) => {
    const a = s.av || {};
    const [cls, txt] = AV_STATE()[a.state] || ['wait', '⏳ ' + L('wacht op de agent')];
    return `<div class="px-srv"><div class="px-h"><b>${esc(s.name)}</b> <span class="lf-tag ${cls}">${txt}</span>
      <span class="muted small">${a.sigs ? esc(a.sigs) : ''}${a.mem ? ' · ' + L('{n} MB vrij', { n: a.mem }) : ''} · ${L('{n} mappen', { n: (a.dirs || []).length })}${a.quarantine ? ' · ' + L('{n} in quarantaine', { n: a.quarantine }) : ''}</span></div>
      ${a.msg ? `<p class="small muted">${esc(avMsg(a.msg))}</p>` : ''}
      ${!(a.dirs || []).length ? `<p class="small">${L('Kies de uploadmappen per site op de pagina Reverse proxy.')} <a class="btn small-btn" href="#proxy" data-goto="proxy">${L('Naar Reverse proxy')} →</a></p>` : ''}</div>`;
  }).join('');
}

/** De uitleg onder de slider Zelf beheren / Automatisch volgt de stand */
function pxaAutoSync() {
  const r = $('#proxy-ai-auto');
  if (!r) return;
  const sync = () => { $('#proxy-ai-txt').textContent = r.value === '1'
    ? L('RzSense past het advies meteen toe, behalve bij sites die je zelf hebt ingesteld. Alles staat in het logboek; ↺ zet een site terug.')
    : L('Het advies staat klaar op de pagina Reverse proxy; jij kiest per site Toepassen of Negeren.'); };
  sync();
  r.oninput = sync;
}

/** Beheerportal: uitleg bij de slider Zelf beheren / Automatisch, en een waarschuwing als AI-advies zelf uit staat */
function pxaSettings(d) {
  pxaAutoSync();
  const n = $('#proxy-ai-note');
  if (n) n.innerHTML = d.ai && !d.ai.ai_on ? `<div class="callout small">⚠️ ${L('AI-advies staat uit. Zet het eerst aan en kies een model.')} <a class="btn small-btn" href="#settings/ai" data-goto="settings/ai">${L('Naar AI-advies')} →</a></div>` : '';
}

/** Beheerportal: de WAF-slider en per proxyserver de stand en wat je één keer in SWAG zet */
function wafSettings(d) {
  wafRangeSync(d.waf && d.waf.mode);
  pxaSettings(d);
  avSettings(d);
  pxfInit(d);
  nidsSettings(d);
  const box = $('#waf-status');
  if (!box) return;
  const px = d.servers.filter((s) => s.role);
  box.innerHTML = !d.waf || !d.waf.on || !px.length ? '' : px.map((s) => {
    const w = s.waf || {};
    const [cls, txt] = WAF_STATE()[w.state] || ['wait', '⏳ ' + L('wacht op de agent')];
    return `<div class="px-srv"><div class="px-h"><b>${esc(s.name)}</b> <span class="lf-tag ${cls}">${txt}</span>
        ${w.test === 'ok' ? `<span class="lf-tag ok">✔ ${L('zelftest')}</span>` : w.test === 'fail' ? `<span class="lf-tag bad">✘ ${L('zelftest')}</span>` : ''}</div>
      ${w.msg || w.test_msg ? `<p class="small muted">${esc(wafMsg(w.state === 'error' ? w.msg : (w.test_msg || w.msg)))}</p>` : ''}
      ${wafSwagHelp(w)}</div>`;
  }).join('');
}

/** Beheerportal: bij welke server de rol staat (en welke op een proxy lijken) */
async function loadProxyRoles() {
  const box = $('#proxy-roles');
  if (!box) return;
  let d;
  try { d = await api('proxy_overview'); } catch (ex) { box.innerHTML = `<p class="form-error">${esc(ex.message)}</p>`; return; }
  box.innerHTML = d.servers.length ? `<div class="px-roles">${d.servers.map((s) => `<label class="switch"><input type="checkbox" data-px-role="${s.id}" ${s.role ? 'checked' : ''}><span></span>
      <b>${esc(s.name)}</b> ${s.report && s.report.kind && s.report.kind !== 'none' ? `<span class="lf-tag ok">${esc(PX_KIND[s.report.kind] || s.report.kind)}</span>` : ''}
      ${!s.agent_ok ? `<span class="muted small">${L('agent 1.97.0 nodig')}</span>` : ''}</label>`).join('')}</div>`
    : `<p class="muted small">${L('Nog geen servers met de agent.')}</p>`;
  wafSettings(d);
  box.onchange = async (e) => {
    const c = e.target.closest('[data-px-role]');
    if (!c) return;
    try { await api('proxy_role', { host_id: +c.dataset.pxRole, on: c.checked }); toast(c.checked ? L('Deze server is nu de reverse proxy') : L('Rol uitgezet; de agent haalt de bescherming weg')); }
    catch (ex) { c.checked = !c.checked; toast(ex.message, 'err'); }
  };
}

// 1.272.0: van buiten langs de proxy met een toegestaan apparaat; waarschuwing als RzSense van buiten gebruikt wordt maar dicht staat
function pxAccessBox(a) {
  const c = a && a.check;
  if (!c) return '';
  return `<div class="callout small ${c.status === 'warn' ? '' : 'px-access-ok'}">${c.status === 'warn' ? '⚠️' : '📱'} ${esc(c.text)}
    <a class="btn small-btn" href="#settings/outside" data-goto="settings/outside">${L('Toegestane apparaten')} →</a></div>`;
}
