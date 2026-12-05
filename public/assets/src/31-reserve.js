// ---------------------------------------------------------------- 🛟 Reserve-RzSense (1.286.0)
// Instellingen → Systeem → Reserve-RzSense. Op de hoofdserver: koppelcode en de toestand van de reserve. Op een nieuwe
// RzSense: koppelen als reserve. Op de reserve: wanneer de laatste kopieën binnenkwamen.
// 1.287.0: het adres van de reserve voor de agents, en wanneer de reserve het werk overnam.

const rsWhen = (dt) => (dt ? `${esc(fmtDateTime(dt))} <span class="muted">(${esc(ago(dt))})</span>` : `<span class="muted">${L('nog niet')}</span>`);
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
  // 1.403.0: de hartslag en de stappen elke 30 seconden bijwerken zolang je kijkt (alleen dat stuk: wat je invult blijft staan)
  if (!loadReserveSet.poll && d.beat) {
    loadReserveSet.poll = setInterval(async () => {
      const cur = $('#reserve-body .rs-beat');
      if (!cur || !cur.offsetParent || document.hidden) return;
      try {
        const n = await api('reserve_overview');
        const open = !!$('#reserve-body .rs-how[open]');
        const now = $('#reserve-body .rs-beat');
        if (now && n.beat) { now.outerHTML = rsBeat(n); if (open) $('#reserve-body .rs-how').open = true; }
      } catch (ex) { /* volgende keer weer */ }
    }, 30000);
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
  const hour = b.hour.map((x) => `<i class="rs-b ${x.s}" title="${esc(`${x.t} · ${word[x.s]}${x.s === 'ok' && x.ms ? ` · ${x.ms} ms` : ''}${x.e ? ` · ${x.e}` : ''}`)}"></i>`).join('');
  const quarters = b.quarters.map((x) => `<i class="rs-b ${x.s}" title="${esc(`${x.t} · ${x.s === 'none' ? word.none : L('{a} van {n} minuten antwoord', { a: x.ok, n: x.ok + x.bad })}${x.max ? ` · ${L('traagste {n} ms', { n: x.max })}` : ''}`)}"></i>`).join('');
  const total = b.ok + b.fail + b.miss;
  const last = b.last_ok ? `✔ ${esc(L('laatste antwoord {t}', { t: ago(b.last_ok.at) }))}${b.last_ok.ms ? ` · ${b.last_ok.ms} ms` : ''}` : `<span class="muted">${L('nog geen hartslag')}</span>`;
  const sum = total ? L('{a} van {n} minuten antwoord', { a: b.ok, n: total }) + (b.avg ? ' · ' + L('gemiddeld {a} ms, 95% onder {p} ms, traagste {m} ms', { a: b.avg, p: b.p95, m: b.max }) : '') : '';
  const fail = b.last_fail ? ` · <span class="warn-txt">${esc(L('laatst gemist {t}: {e}', { t: fmtDateTime(b.last_fail.at), e: b.last_fail.note || L('geen antwoord') }))}</span>` : '';
  const agents = !prim && (b.agents || []).length ? `<div class="rs-knock"><b>${L('Agents die hier aanklopten (24 uur)')}</b>
      <span class="muted small">${L('Ze bereikten de Active niet en stuurden hun rapport naar de Standby. Staat de hartslag toen op groen, dan zit het probleem tussen die agent en de Active.')}</span>
      <ul>${b.agents.map((a) => `<li><b>${esc(a.name)}</b> <span class="muted">${esc(L('{n}×, laatst {t}', { n: a.n, t: fmtDateTime(a.last) }))}</span></li>`).join('')}</ul></div>` : '';
  return `<div class="rs-beat">
    <div class="rs-beat-h"><b>💓 ${L('Hartslag')}</b><span class="small">${prim ? esc(L('De Standby meldt zich elke minuut bij deze server.')) : esc(L('Deze Standby vraagt de Active elke minuut of hij er nog is.'))} ${last}</span></div>
    <div class="rs-beat-lbl small muted">${L('Laatste uur, per minuut')}</div>
    <div class="rs-strip rs-strip-h" role="img" aria-label="${esc(L('Hartslag laatste uur') + ': ' + sum)}">${hour}</div>
    <div class="rs-axis small muted"><span>${L('1 uur geleden')}</span><span>${L('nu')}</span></div>
    <div class="rs-beat-lbl small muted">${L('Laatste 24 uur, per kwartier')}</div>
    <div class="rs-strip rs-strip-d" role="img" aria-label="${esc(L('Hartslag laatste 24 uur') + ': ' + sum)}">${quarters}</div>
    <div class="rs-axis small muted"><span>${L('24 uur geleden')}</span><span>${L('12 uur geleden')}</span><span>${L('nu')}</span></div>
    <p class="rs-legend small muted"><span><i class="rs-b ok"></i>${L('antwoord')}</span><span><i class="rs-b warn"></i>${L('soms gemist')}</span><span><i class="rs-b bad"></i>${prim ? L('niets ontvangen') : L('geen antwoord')}</span><span><i class="rs-b none"></i>${L('geen gegevens')}</span></p>
    ${sum ? `<p class="small">${esc(sum)}${fail}</p>` : ''}
    ${prim ? '' : rsBeatSteps(b.steps)}${agents}
    <details class="rs-how small"><summary>${L('Hoe beslist de Standby om over te nemen?')}</summary>
      <p>${L('Er moeten <b>twee dingen tegelijk</b> waar zijn: de Standby bereikt de Active een tijd niet (de overnametijd), én een agent bereikt de Active ook niet en stuurt zijn rapport naar de Standby. Valt alleen de verbinding tussen de twee RzSense-servers weg, dan blijft de Active dus de Active: zo worden ze nooit allebei actief.')}</p>
      <p>${L('Mist de hartslag {n} minuten, dan krijg je meteen een melding en kleurt de chip bovenaan oranje, ook als er (nog) niets wordt overgenomen. Na een overname geeft de Standby het werk terug zodra de Active tien minuten aan één stuk antwoordt.', { n: 2 })}</p></details>
  </div>`;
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
    ${rsRow(L('Adres voor de agents'), `<span class="rs-agent-url"><input id="rs-agent-url" type="url" spellcheck="false" value="${esc(d.agent_url)}" placeholder="${esc((d.cert && d.cert.agent_url) || d.reserve_url || 'https://reserve.voorbeeld.nl')}">
      <button type="button" class="btn small-btn" id="rs-agent-save">${L('Opslaan')}</button></span>
      <label class="small rs-after">${L('Overstappen na')}<input id="rs-agent-after" type="number" min="1" max="10" value="${esc(String(d.after || 3))}">${L('mislukte rapporten achter elkaar')}</label>
      <span class="muted small">${L('Tot dan bewaart de agent zijn metingen en stuurt hij ze later mee.')}</span>
      <label class="small rs-after">${L('Overnemen na')}<input id="rs-takeover-min" type="number" min="1" max="30" value="${esc(String(d.takeover_min || 5))}">${L('minuten zonder Active')}</label>
      <label class="small rs-ext">${L('Extern adres (voor agents buiten je lokale netwerk)')}<input id="rs-agent-url-ext" type="url" spellcheck="false" value="${esc(d.agent_url_ext || '')}" placeholder="https://reserve.jouwdomein.nl"></label>
      ${d.agent_url_ext && d.agent_url_ext.replace(/\/+$/, '') === String(d.agent_url || (d.cert && d.cert.agent_url) || '').replace(/\/+$/, '') ? `<span class="small warn-txt">ℹ️ ${L('Het externe adres is hetzelfde als het adres hierboven, dus het doet niets extra. Laat het leeg, of zet hierboven het lokale adres van de Standby (bv. https://192.168.1.11:9444): dan vinden de agents in je netwerk de Standby ook als internet of de DNS van buiten weg is.')}</span><br>` : ''}
      <br><span class="muted small">${L('Leeg = automatisch: het adres dat de Standby zelf meldt, of zonder reverse proxy https op zijn IP-adres met het gedeelde certificaat.')}
      ${L('{n} agent(s) kennen de Standby', { n: ag.ready })}${ag.old ? ' · <span class="warn-txt">' + L('{n} agent(s) eerst bijwerken (1.111.0 of nieuwer)', { n: ag.old }) + '</span>' : ''}</span>`)}
    ${rsRow(L('Kleine kopie (elke 15 min)'), d.snap ? `${rsWhen(d.snap.at)} · ${esc(fmtBytes(d.snap.size))}` : `<span class="muted">${L('nog niet')}</span>`)}
    ${rsRow(L('Volledige kopie (elke nacht)'), d.full ? `${rsWhen(d.full.at)} · ${esc(fmtBytes(d.full.size))}` : `<span class="muted">${L('nog niet')}</span>`)}
    ${rsRow(L('Bij de Standby'), `${L('kleine kopie van {a}', { a: st.snap_at ? esc(fmtDateTime(st.snap_at)) : L('nog geen') })} · ${L('volledige van {a}', { a: st.full_at ? esc(fmtDateTime(st.full_at)) : L('nog geen') })}${dl ? ' · ' + esc(dl) : ''}`)}
    ${rsRow(L('Inloggen op de Standby'), d.logins ? `✔ ${L('{n} account(s), waarvan {a} beheerder(s)', { n: d.logins_all, a: d.logins })} · <a href="#settings/users" data-goto="settings/users">${L('Gebruikers')} →</a>`
      : `<span class="warn-txt">⚠ ${L('Geen beheerder mag op de Standby inloggen.')}</span> ${L('Zet bij een account 🛟 aan (Gebruikers), anders kun je de Standby niet gebruiken als de Active weg is.')} <a href="#settings/users" data-goto="settings/users">${L('Gebruikers')} →</a>`)}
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
    ${rsRow(L('Kleine kopie'), `${d.snap_at ? esc(fmtDateTime(d.snap_at)) : `<span class="muted">${L('nog niet')}</span>`}${d.snap_applied ? ` · ${L('teruggezet {t}', { t: esc(ago(d.snap_applied)) })}` : ''}`)}
    ${rsRow(L('Volledige kopie'), `${d.full_at ? esc(fmtDateTime(d.full_at)) : `<span class="muted">${L('nog niet')}</span>`}${d.full_applied ? ` · ${L('teruggezet {t}', { t: esc(ago(d.full_applied)) })}` : ''}`)}
    ${dl ? rsRow(L('Bezig'), esc(dl)) : ''}
    ${rsCertReserve(d.cert)}
    ${rsRow(L('E-mail en meldkanalen'), `<label class="switch"><input type="checkbox" id="rs-own-notify" ${d.own_notify ? 'checked' : ''}><span></span> ${L('Eigen instelling op de Standby')}</label>
      <br><span class="muted small">${d.own_notify ? L('Deze Standby gebruikt zijn eigen e-mail en meldkanalen; die stel je hier in en ze worden niet overschreven.') : L('Uit: ze volgen de Active en komen mee met elke kopie.')}</span>`)}
    ${(d.local_logins || []).length ? rsRow(L('Noodtoegang'), esc(d.local_logins.join(', ')) + ` <span class="muted small">(${L('met het noodcommando op deze server')})</span>`) : ''}
    ${rsPeriods(d.periods)}${d.hist ? rsRow(L('Geschiedenis terugsturen'), esc(L('deel {i} van {n} verstuurd ({r} rijen)', { i: d.hist.next, n: d.hist.parts, r: d.hist.rows }))) : ''}${d.hold_full ? `<p class="muted small">${L('Volledige kopieën worden niet teruggezet zolang de geschiedenis van een overname alleen hier staat.')}</p>` : ''}
    ${d.error && !(d.follow && d.follow.text === d.error) ? `<p class="form-error">${esc(d.error)}</p>` : ''}${d.apply_error ? `<p class="form-error">${esc(d.apply_error)}</p>` : ''}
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
  const asv = $('#rs-agent-save', box);
  if (asv) asv.onclick = async () => {
    try { await api('reserve_agent_url', { url: $('#rs-agent-url', box).value.trim(), url_ext: ($('#rs-agent-url-ext', box) || { value: '' }).value.trim(), after: +$('#rs-agent-after', box).value || 3, takeover_min: +(($('#rs-takeover-min', box) || {}).value) || 5 }); toast(L('Opgeslagen: de agents krijgen het adres bij hun volgende rapport')); } catch (ex) { toast(ex.message, 'err'); }
    loadReserveSet();
  };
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
