// ---------------------------------------------------------------- 1.374.0: Agent Manager met tegels en popups
// Bovenaan de status (kop) en een strook met wat aandacht vraagt. Daaronder per groep een tegel per onderdeel met een korte
// samenvatting; klik = een popup met alle instellingen van dat onderdeel. Wat op deze server niet bestaat, staat er niet;
// wat uit staat, staat onder "＋ Onderdeel aanzetten". De onderdelen zelf (schakelaars, keuzes, knoppen) blijven precies
// dezelfde: ze worden alleen verplaatst, naar de popup en weer terug.

/** Groepen en hun onderdelen (data-pk van de kaarten) */
const AM_GROUPS = () => [
  ['mon', L('Monitoren'), ['run', 'logs', 'cmd', 'snmp']],
  ['prot', L('Beveiliging'), ['sec', 'ransom', 'apps']],
  ['beheer', L('Beheer'), ['patch', 'sudo', 'relay']],
  ['conn', L('Verbinding en onderhoud'), ['conn', 'notify', 'goagent', 'actlog', 'maint']],
];

/** Onderdelen die op deze server niet bestaan: die staan nergens */
function amAbsent(h) {
  const out = new Set();
  if (h.mode !== 'agent') ['run', 'sec', 'notify', 'conn', 'maint', 'relay', 'goagent', 'logs', 'ransom', 'apps', 'patch', 'sudo', 'cmd'].forEach((k) => out.add(k));
  if (h.mode === 'agent' && isHaHost(h)) ['ransom', 'sudo', 'cmd', 'relay'].forEach((k) => out.add(k));
  if (h.mode !== 'agent' || h.os === 'windows' || isHaHost(h)) out.add('goagent');   // alleen een Linux-server met de bash-agent
  return out;
}

/** Samenvatting, eigen instelling, aandacht en "staat uit" per onderdeel, uit wat RzSense al weet */
function amState(h, pk) {
  const onOff = (v) => (v ? L('aan') : L('uit'));
  switch (pk) {
    case 'run': return {
      s: `${+h.agent_tick ? L('elke {t}', { t: tickText(+h.agent_tick) }) : L('standaard (elke {t})', { t: tickText(state.agent_tick) })} · ${L('realtime')} ${onOff(+h.realtime)}`,
      own: +h.agent_tick > 0,
    };
    case 'conn': {
      const own = ['enc', 'pin_mode', 'ip_lock', 'agent_https'].filter((k) => (h[k] || '') !== '').length;
      return {
        s: `${+h.enc_seen === 1 ? '🔐 ' + L('versleuteld') : '🔓 ' + L('onversleuteld')} · ${h.agent_fb_at ? '⚠ ' + L('via het reserve-adres') : h.agent_conn === 'http' ? 'http' : 'https'}${h.rsv && h.rsv.url ? ' · 🛟 ' + L('reserve bekend') : ''}`,
        own: own > 0, attn: !!(h.agent_ip_new || h.agent_fb_at),
      };
    }
    case 'maint': return {
      s: !h.agent_seen ? L('nog nooit verbonden: installeer de agent') : +h.agent_key_seen === 1 ? '🔑 ' + L('eigen sleutel') : L('nog geen eigen sleutel: koppel opnieuw'),
      attn: !h.agent_seen || +h.agent_key_seen !== 1,
    };
    case 'sec': return { s: `EDR ${onOff(+(h.edr_on ?? 1))}`, off: +(h.edr_on ?? 1) === 0 };
    case 'notify': return { s: `🐕 ${L('Waakhond')} ${+h.watchdog ? L('aan, na {n} min', { n: +h.watchdog_min || 5 }) : L('uit')}` };
    case 'goagent': return { s: L('de nieuwe agent naast de bash-agent laten meten en vergelijken') };
    case 'actlog': return { s: L('wat er op deze server gebeurde (30 dagen)') };
    case 'snmp': return {
      s: !h.snmp ? L('uit') : h.snmp.use === 'global' ? L('algemene instelling') : L('eigen instellingen (v{v})', { v: esc(h.snmp.v || '?') }),
      own: !!(h.snmp && h.snmp.use !== 'global'), off: h.mode === 'agent' && !h.snmp,
    };
    default: return null;
  }
}

/** De tegel van een onderdeel */
const amTile = (pk) => document.querySelector(`#modal-body .am-it[data-pk="${pk}"]`);
/** De inhoud van een onderdeel (in de opslag, of in de popup als die open is) */
const amPane = (pk) => document.querySelector(`#modal-body .am-pane[data-pk="${pk}"]`);

/**
 * Een samenvatting, aandacht of "staat uit" later bijwerken (vanuit de onderdelen die hun gegevens zelf ophalen).
 * off: true = staat uit (de tegel gaat naar "＋ Onderdeel aanzetten"), false = staat aan, undefined = niets veranderen.
 */
function amSum(pk, text, attn = false, off = undefined) {
  const it = amTile(pk);
  if (!it) return;
  if (text !== null && text !== undefined) $('.am-it-s', it).innerHTML = text;
  it.classList.toggle('am-attn', !!attn);
  if (off !== undefined) it.dataset.off = off ? '1' : '';
  amSortGroup(it.closest('.am-grp'));
  amLayout();
}
/** Eigen instelling later bijwerken (onderdelen die hun stand zelf ophalen); met de knop terug naar algemeen */
function amOwnSet(pk, own) {
  const it = amTile(pk);
  const pane = amPane(pk);
  if (!it || !pane) return;
  it.classList.toggle('own', own);
  $('.am-it-own', it).hidden = !own;
  const r = $('.am-it-reset', pane);
  if (own && !r) pane.insertAdjacentHTML('afterbegin', amResetHtml());
  if (!own && r) r.remove();
}
const amResetHtml = () => `<div class="am-it-reset"><span class="muted small">${L('Deze server heeft hier een eigen instelling.')}</span> <button type="button" class="btn small-btn" data-am-reset>↺ ${L('Terug naar algemeen')}</button></div>`;
/** Aandacht eerst binnen een groep */
function amSortGroup(grp) {
  const box = grp && $('.am-tiles', grp);
  if (!box) return;
  const items = [...box.querySelectorAll(':scope > .am-it')];
  items.sort((a, b) => (+b.classList.contains('am-attn') - +a.classList.contains('am-attn')) || (+a.dataset.ord - +b.dataset.ord));
  items.forEach((x) => box.append(x));
}

/** Terug naar de algemene instelling: zet de eigen keuzes van dit onderdeel uit, via de gewone schakelaars */
function amReset(pk) {
  const pane = amPane(pk);
  if (!pane) return;
  if (pk === 'run') { const b = $('[data-sw-seg=tick] [data-v="0"]', pane); if (b) b.click(); }
  if (pk === 'conn') $$('[data-am-own]', pane).forEach((sw) => { if (sw.checked) { sw.checked = false; sw.dispatchEvent(new Event('change', { bubbles: true })); } });
  if (pk === 'cmd') { const sw = $('#host-cmd-own', pane); if (sw && sw.checked) { sw.checked = false; sw.dispatchEvent(new Event('change', { bubbles: true })); } }
  if (pk === 'snmp') { const sw = $('#am-snmp-own', pane); if (sw && sw.checked) { sw.checked = false; sw.dispatchEvent(new Event('change', { bubbles: true })); } }
  amOwnSet(pk, false);
}

/** Wat zichtbaar is: tegels die aan staan, groepen met tegels, de strook Aandacht en de knop "＋ Onderdeel aanzetten" */
function amLayout() {
  const list = $('#modal-body .am-list');
  if (!list) return;
  const tiles = $$('.am-it', list);
  tiles.forEach((t) => { t.hidden = t.dataset.off === '1'; });
  $$('.am-grp', list).forEach((g) => { g.hidden = !$$('.am-it', g).some((t) => !t.hidden); });
  const off = tiles.filter((t) => t.hidden);
  const add = $('[data-am-add]', list);
  if (add) {
    add.hidden = !off.length;
    add.textContent = L('＋ Onderdeel aanzetten ({n})', { n: off.length });
  }
  const strip = $('#modal-body .am-attn-strip');
  if (strip) {
    const at = tiles.filter((t) => !t.hidden && t.classList.contains('am-attn'));
    strip.hidden = !at.length;
    strip.innerHTML = at.map((t) => `<div class="am-attn-i"><span class="am-attn-ic" aria-hidden="true">${$('.am-it-ic', t).textContent}</span>
      <span class="am-attn-t"><b>${esc($('.am-it-t b', t).textContent)}</b> <span class="small">${$('.am-it-s', t).innerHTML}</span></span>
      <button type="button" class="btn small-btn" data-am-open="${t.dataset.pk}">${L('Bekijken')}</button></div>`).join('');
  }
}

/** Een onderdeel openen in de popup (de inhoud verhuist erheen, en bij sluiten weer terug) */
function amOpen(pk) {
  const pop = $('#modal-body .am-pop');
  const pane = amPane(pk);
  const it = amTile(pk);
  if (!pop || !pane) return;
  amClose();
  $('.am-pop-ic', pop).textContent = it ? $('.am-it-ic', it).textContent : '';
  $('.am-pop-t', pop).textContent = it ? $('.am-it-t b', it).textContent : '';
  $('.am-pop-b', pop).append(pane);
  pop.dataset.pk = pk;
  pop.hidden = false;
  const first = $('.am-pop-x', pop);
  if (first) first.focus();
}
function amClose() {
  const pop = $('#modal-body .am-pop');
  if (!pop || pop.hidden) return;
  const pane = $('.am-pane', pop);
  if (pane) $('#modal-body .am-store').append(pane);
  else $('.am-pop-b', pop).innerHTML = '';   // de lijst van "Onderdeel aanzetten"
  pop.hidden = true;
  // EDR aan- of uitgezet in de popup: de tegel meteen mee (de andere onderdelen melden het zelf via amSum)
  const edr = $('#host-edr');
  const st = amTile('sec');
  if (edr && st) { st.dataset.off = edr.checked ? '' : '1'; $('.am-it-s', st).textContent = `EDR ${edr.checked ? L('aan') : L('uit')}`; }
  amLayout();
  const back = amTile(pop.dataset.pk);
  if (back && !back.hidden) back.focus();
}
/** "＋ Onderdeel aanzetten": de onderdelen die hier kunnen maar uit staan */
function amAddList() {
  const pop = $('#modal-body .am-pop');
  amClose();
  const off = $$('#modal-body .am-it').filter((t) => t.hidden);
  $('.am-pop-ic', pop).textContent = '＋';
  $('.am-pop-t', pop).textContent = L('Onderdeel aanzetten');
  $('.am-pop-b', pop).innerHTML = `<p class="am-lead">${L('Deze onderdelen kunnen op deze server, maar staan uit. Open er een om het aan te zetten.')}</p>
    <div class="am-add-list">${off.map((t) => `<button type="button" class="am-add-it" data-am-open="${t.dataset.pk}"><span class="am-it-ic" aria-hidden="true">${$('.am-it-ic', t).textContent}</span>
      <span class="am-it-t"><b>${esc($('.am-it-t b', t).textContent)}</b><small>${esc(t.dataset.lead || '')}</small></span><span class="btn small-btn">${L('Openen')}</span></button>`).join('')}</div>`;
  pop.dataset.pk = '';
  pop.hidden = false;
}

/** De kaarten van de Agent Manager omzetten naar tegels met popups */
function amAccordion(h, body) {
  const grid = $('.am-grid', body);
  if (!grid) return;
  const cards = Object.fromEntries($$(':scope > section.am-card', grid).map((c) => [c.dataset.pk, c]));
  const install = $('details.am-install', body);
  const absent = amAbsent(h);
  const list = document.createElement('div');
  list.className = 'am-list am-tiles-view';
  const store = document.createElement('div');
  store.className = 'am-store';
  store.hidden = true;
  let ord = 0;
  const groups = AM_GROUPS();
  if (h.mode !== 'agent') groups.unshift(['dev', L('Apparaat'), ['snmp']]);   // apparaat zonder agent: alleen SNMP
  const make = (pk) => {
    const card = cards[pk];
    if (!card) return null;
    const h3 = $('h3.am-h', card);
    const ic = h3 ? ($('i', h3)?.textContent || '') : '';
    let title = h3 ? h3.textContent.replace(ic, '').trim() : pk;
    const lead = $('p.am-lead', card);
    if (pk === 'maint') title = L('Koppelen en installeren');
    if (pk === 'sec') title = L('Endpoint-bewaking (EDR)');   // de groep heet al Beveiliging
    const st = amState(h, pk) || {};
    const it = document.createElement('button');
    it.type = 'button';
    it.className = 'am-it' + (card.classList.contains('need-admin') ? ' need-admin' : '');
    it.dataset.pk = pk;
    it.dataset.ord = String(ord++);
    it.dataset.lead = lead ? lead.textContent : '';
    it.dataset.off = st.off ? '1' : '';
    it.innerHTML = `<span class="am-it-ic" aria-hidden="true">${esc(ic)}</span>
      <span class="am-it-t"><b>${esc(title)}</b><small class="am-it-s">${st.s || (lead ? esc(lead.textContent) : '')}</small></span>
      <span class="am-it-own" ${st.own ? '' : 'hidden'}>${L('eigen')}</span><span class="am-it-dot" aria-hidden="true"></span>`;
    const pane = document.createElement('div');
    pane.className = 'am-pane';
    pane.dataset.pk = pk;
    if (st.own) pane.insertAdjacentHTML('beforeend', amResetHtml());
    [...card.childNodes].forEach((n) => { if (n !== h3) pane.append(n); });
    if (pk === 'maint' && install) {   // samen: sleutels, tokens en installeren
      install.classList.remove('am-sec');
      install.open = !h.agent_seen;
      pane.append(install);
    }
    it.classList.toggle('own', !!st.own);
    it.classList.toggle('am-attn', !!st.attn);
    store.append(pane);
    card.remove();
    return it;
  };
  for (const [key, label, pks] of groups) {
    const items = pks.filter((pk) => !absent.has(pk)).map(make).filter(Boolean);
    pks.filter((pk) => absent.has(pk)).forEach((pk) => { if (cards[pk]) cards[pk].remove(); });   // bestaat hier niet: weg
    if (!items.length) continue;
    const grp = document.createElement('section');
    grp.className = 'am-grp';
    grp.dataset.grp = key;
    grp.innerHTML = `<h3 class="am-grp-h">${esc(label)}</h3><div class="am-tiles"></div>`;
    items.forEach((x) => $('.am-tiles', grp).append(x));
    amSortGroup(grp);
    if (items.every((x) => x.classList.contains('need-admin'))) grp.classList.add('need-admin');
    list.append(grp);
  }
  list.insertAdjacentHTML('beforeend', `<div class="am-add-bar"><button type="button" class="am-add need-admin" data-am-add hidden></button></div>`);
  grid.replaceWith(list);
  list.before(Object.assign(document.createElement('div'), { className: 'am-attn-strip', hidden: true }));
  list.after(store);
  // De popup: in het venster zelf (zo werken de bestaande knoppen en schakelaars gewoon door)
  list.insertAdjacentHTML('afterend', `<div class="am-pop" hidden><div class="am-pop-bg" data-am-close></div>
    <div class="am-pop-card" role="dialog" aria-modal="true" aria-labelledby="am-pop-t">
      <div class="am-pop-h"><span class="am-pop-ic" aria-hidden="true"></span><h3 class="am-pop-t" id="am-pop-t"></h3><button type="button" class="am-pop-x" data-am-close aria-label="${esc(L('Sluiten'))}">✕</button></div>
      <div class="am-pop-b"></div>
      <div class="am-pop-f"><button type="button" class="btn primary" data-am-close>${L('Klaar')}</button></div></div></div>`);
  const tools = $('.pg-tools[data-pgtools="am"]', body);
  if (tools) tools.remove();
  // In de kop: installeren of opnieuw koppelen
  const btns = $('.am-hero-btns', body);
  if (btns && !absent.has('maint')) btns.insertAdjacentHTML('afterbegin', `<button type="button" class="btn" data-am-open="maint">🔗 ${L('Installeren of koppelen')}</button>`);
  const sig = modalSignal();
  body.addEventListener('click', (e) => {
    const r = e.target.closest('[data-am-reset]');
    if (r) { e.preventDefault(); amReset(r.closest('.am-pane').dataset.pk); return; }
    const t = e.target.closest('.am-it');
    if (t && t.closest('.am-list')) { e.preventDefault(); amOpen(t.dataset.pk); return; }
    const o = e.target.closest('[data-am-open]');
    if (o) { e.preventDefault(); amOpen(o.dataset.amOpen); return; }
    if (e.target.closest('[data-am-add]')) { e.preventDefault(); amAddList(); return; }
    if (e.target.closest('[data-am-close]')) { e.preventDefault(); amClose(); return; }
    if (e.target.closest('[data-am-pair]') && !e.target.closest('.am-pop')) amOpen('maint');   // koppelcode vanuit de statusbalk
  }, { signal: sig });
  // Escape sluit eerst de popup, niet de hele Agent Manager
  $('#modal').addEventListener('cancel', (e) => {
    const pop = $('#modal-body .am-pop');
    if (pop && !pop.hidden) { e.preventDefault(); amClose(); }
  }, { signal: sig });
  amLayout();
  if (!h.agent_seen && !absent.has('maint')) amOpen('maint');   // nog nooit verbonden: meteen installeren
}
