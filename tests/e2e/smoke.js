// Browserrondje (GitHub Actions): inloggen, elk tabblad openen, Ctrl+K, en geen fouten in de console.
// Gebruik: BASE=http://127.0.0.1:8099 RZ_USER=admin RZ_PASS=… node tests/e2e/smoke.js
const { chromium } = require('playwright');
const BASE = process.env.BASE || 'http://127.0.0.1:8099';
(async () => {
  const errs = [];
  const b = await chromium.launch();
  const pg = await (await b.newContext({ locale: 'nl-NL', viewport: { width: 1280, height: 900 } })).newPage();
  // 1.323.0: op een verse database opent de wizard Aan de slag vanzelf; die test staat apart hieronder, de rest zonder
  // 1.428.0: Cyber is de standaard; dit rondje test L1nes (de strook met cijfers), Cyber apart hieronder
  await pg.addInitScript(() => { try { sessionStorage.setItem('rzs-wz-later', '1'); localStorage.setItem('rzmon-layout', 'blox'); } catch (e) { /* geen opslag */ } });
  pg.on('pageerror', (e) => errs.push('pageerror: ' + e.message + (e.stack ? ' @ ' + String(e.stack).split('\n').slice(1, 4).map((s) => s.trim()).join(' < ') : '')));
  pg.on('console', (m) => { if (m.type() === 'error' && !/favicon/.test(m.text())) errs.push('console: ' + m.text()); });
  await pg.goto(BASE + '/?login=1');
  await pg.fill('#login-form [name=username]', process.env.RZ_USER || 'admin');
  await pg.fill('#login-form [name=password]', process.env.RZ_PASS || '');
  await pg.click('#login-form button.primary');
  await pg.waitForSelector('#health .kpi', { state: 'attached', timeout: 60000 });
  console.log('✔ ingelogd, dashboard geladen');
  await pg.waitForSelector('#home .hd-strip .hd-num', { timeout: 60000 });   // 1.134.0: het Dashboard is de startpagina; 1.322.0: in Default de strook met cijfers
  console.log('✔ Dashboard (startpagina) geladen');
  // 1.428.0: lay-out Cyber: de ringen en de wereldbol staan bovenaan, daarna terug naar L1nes
  await pg.evaluate(() => setLayout('cyber'));
  await pg.waitForSelector('#home .cy-rings .cy-donut', { timeout: 60000 });
  await pg.waitForSelector('#home #cy-globe', { timeout: 60000 });
  await pg.waitForTimeout(1500);
  const cyOk = await pg.evaluate(() => document.body.classList.contains('lay-cyber') && document.body.classList.contains('lay-cc') && $('.hm-title').textContent === 'Cyber');
  if (!cyOk) errs.push('Cyber: body.lay-cyber/lay-cc of de titel ontbreekt');
  await pg.evaluate(() => setLayout('blox'));
  await pg.waitForSelector('#home .hd-strip .hd-num', { timeout: 60000 });
  console.log('✔ Lay-out Cyber (ringen en wereldbol) en terug naar L1nes');
  for (const tab of await pg.$$eval('.main-tabs .tab', (t) => t.filter((x) => x.offsetParent !== null).map((x) => x.dataset.tab))) {   // 1.194.0: alleen zichtbare tabs (mDS is er alleen op een telefoon)
    await pg.click(`.main-tabs .tab[data-tab="${tab}"]`);
    await pg.waitForTimeout(1500);
    console.log(`✔ tabblad ${tab}`);
  }
  // 1.276.0: oude adressen (ook in meldingen en e-mails) komen op de nieuwe plek uit
  const moved = { 'settings/agents': 'tab-servers', 'settings/actlog': 'tab-settings', logboek: 'tab-settings', 'settings/nis2': 'tab-compliance', 'vulns/patch': 'tab-updates',
    'ids/inc': 'tab-ids', 'ids/prot': 'tab-settings', 'settings/quiet': 'tab-settings', 'settings/ids_ti': 'tab-settings',
    // 1.330.0: nieuwe indeling
    'dashboard/paths': 'tab-net', 'incidents/ids': 'tab-ids', 'settings/allchecks': 'tab-servers', 'dashboard/allchecks': 'tab-servers', 'settings/nis2set': 'tab-compliance', 'settings/ids_hunt': 'tab-ids', 'settings/unifi': 'tab-settings' };
  for (const [from, to] of Object.entries(moved)) {
    await pg.evaluate((h) => showTab(h), from);
    await pg.waitForTimeout(800);
    const at = await pg.evaluate(() => (document.querySelector('.tab-panel:not([hidden])') || {}).id);
    if (at !== to) errs.push(`oud adres #${from} komt uit op ${at}, verwacht ${to}`);
  }
  console.log(`✔ ${Object.keys(moved).length} oude adressen sturen door naar de nieuwe plek`);
  // 1.330.0: de lijst Aanvallen staat alleen op de IDS-pagina; een oud adres bij Incidenten komt daar uit
  const incVis = async () => pg.evaluate(() => { const p = document.querySelector('.ids-pane[data-pane="inc"]'); return p && !p.hidden && p.offsetParent !== null ? p.closest('.tab-panel').id : null; });
  await pg.evaluate(() => showTab('incidents/ids')); await pg.waitForTimeout(800);
  const atIds = await incVis();
  if (atIds !== 'tab-ids' || await pg.$('#inc-src [data-isrc="ids"]')) errs.push(`Aanvallen: via Incidenten op ${atIds}, of nog een tabblad Aanvallen bij Incidenten`);
  else console.log('✔ Aanvallen alleen op de IDS-pagina (een oud adres bij Incidenten komt daar uit)');
  // 1.277.2: een onthouden onderdeel dat nu een eigen pagina is, mag Instellingen niet wegsturen
  await pg.evaluate(() => { localStorage.setItem('rzmon-set-section', 'agents'); });
  await pg.reload();
  await pg.waitForSelector('#health .kpi', { state: 'attached', timeout: 60000 });
  await pg.evaluate(() => showTab('settings'));
  await pg.waitForTimeout(800);
  const atSet = await pg.evaluate(() => (document.querySelector('.tab-panel:not([hidden])') || {}).id);
  if (atSet !== 'tab-settings') errs.push(`Instellingen met onthouden 'agents' komt uit op ${atSet}`);
  else console.log('✔ Instellingen opent ook met een oud onthouden onderdeel');
  // 1.277.0: elke subpagina in de zijbalk opent de juiste weergave
  let nSub = 0;
  await pg.setViewportSize({ width: 1600, height: 900 });   // breed genoeg voor de uitgeklapte zijbalk
  await pg.waitForTimeout(500);
  for (const page of ['dashboard', 'incidents', 'ids', 'vulns', 'net', 'logs', 'analytics']) {
    if (!(await pg.$(`#main-tabs .tab[data-tab="${page}"]`))) continue;
    await pg.evaluate((p) => showTab(p), page);
    await pg.waitForTimeout(1500);
    const subs = await pg.$$eval(`.side-sub[data-sub-of="${page}"] .side-sub-i`, (x) => x.map((b) => b.dataset.sub));
    for (const k of subs) {
      await pg.click(`.side-sub[data-sub-of="${page}"] .side-sub-i[data-sub="${k}"]`);
      await pg.waitForTimeout(700);
      const ok = await pg.evaluate(([p, kk]) => { const b = document.querySelector(`.side-sub[data-sub-of="${p}"] .side-sub-i[data-sub="${kk}"]`); return !!b && b.classList.contains('active'); }, [page, k]);
      if (!ok) errs.push(`zijbalk: ${page} › ${k} wordt niet actief`);
      nSub++;
    }
  }
  console.log(`✔ ${nSub} subpagina's in de zijbalk geopend`);
  await pg.setViewportSize({ width: 1280, height: 900 });
  await pg.keyboard.press('Control+k');
  await pg.waitForSelector('#cmdk:not([hidden])', { timeout: 5000 });
  await pg.fill('#cmdk-in', 'instellingen');
  const n = await pg.$$eval('.cmdk-item', (x) => x.length);
  console.log(`✔ Ctrl+K opent, ${n} resultaten`);
  await pg.keyboard.press('Escape');
  // 1.322.4: linkjes naar een andere pagina werken op elke pagina (data-goto, href="#…" en het adres zelf)
  const linkTo = async (html, want) => {
    await pg.evaluate(() => showTab('proxy'));
    await pg.waitForTimeout(400);
    await pg.evaluate((h) => { const d = document.createElement('div'); d.id = 'smoke-link'; d.innerHTML = h; (document.querySelector('#tab-proxy') || document.body).append(d); }, html);
    await pg.click('#smoke-link a');
    await pg.waitForTimeout(500);
    const vis = await pg.evaluate((w) => !document.querySelector('#tab-' + w).hidden, want);
    await pg.evaluate(() => document.querySelector('#smoke-link')?.remove());
    return vis;
  };
  if (!(await linkTo('<a href="#settings/outside" data-goto="settings/outside">x</a>', 'settings'))) throw new Error('linkje met data-goto op Reverse proxy reageert niet');
  if (!(await linkTo('<a href="#alerts">x</a>', 'alerts'))) throw new Error('linkje met href="#alerts" reageert niet');
  await pg.evaluate(() => { location.hash = 'logboek'; });
  await pg.waitForTimeout(500);
  if (await pg.evaluate(() => document.querySelector('#tab-settings').hidden || document.querySelector('#actlog-card').hidden || location.hash !== '#settings/actlog')) throw new Error('het adres #logboek opent het Logboek in Instellingen niet');   // 1.395.0
  console.log('✔ linkjes naar een andere pagina werken overal (ook op Reverse proxy en via het adres)');
  // 1.402.0: elk onderdeel een eigen pagina; de groepsnaam opent een overzicht met tegels; delen met springknoppen
  await pg.evaluate(() => showTab('settings/grp-agents'));
  await pg.waitForTimeout(1200);
  const grp = await pg.evaluate(() => ({ view: document.querySelector('#tab-settings').classList.contains('set-grpview'), tiles: document.querySelectorAll('#set-grpov .set-tile').length, hash: location.hash }));
  if (!grp.view || grp.tiles < 2 || grp.hash !== '#settings/grp-agents') throw new Error('Instellingen → Agents (de groepsnaam) toont geen overzicht met tegels: ' + JSON.stringify(grp));
  // 1.405.0: de tegels krijgen de stand van het onderdeel (na het ophalen van settings_tiles)
  await pg.waitForFunction(() => document.querySelectorAll('#set-grpov .set-tile-s').length >= 2, null, { timeout: 8000 }).catch(() => {});
  const stand = await pg.evaluate(() => [...document.querySelectorAll('#set-grpov .set-tile-s')].map((e) => e.textContent.trim()));
  if (stand.length < 2 || stand.some((t) => !t || t.includes('{'))) throw new Error('Tegels zonder stand per onderdeel: ' + JSON.stringify(stand));
  await pg.click('#set-grpov .set-tile[data-set-go="sudo"]');
  await pg.waitForTimeout(1200);
  const sub = await pg.evaluate(() => ({ hash: location.hash, view: document.querySelector('#tab-settings').classList.contains('set-grpview'), shown: [...document.querySelectorAll('#tab-settings [data-sk]')].filter((c) => c.offsetParent).map((c) => c.dataset.sk), pn: !document.querySelector('#set-pn').hidden }));
  if (sub.hash !== '#settings/sudo' || sub.view || !sub.shown.length || !sub.pn) throw new Error('een tegel opent het onderdeel niet op een eigen pagina (met vorige/volgende): ' + JSON.stringify(sub));
  await pg.evaluate(() => showTab('settings/escalate'));
  await pg.waitForTimeout(1500);
  const jump = await pg.evaluate(() => ({ y: window.scrollY, hash: location.hash, act: (document.querySelector('#set-tabs .active') || {}).dataset?.setJump, heads: document.querySelectorAll('#tab-settings .set-subh').length }));
  if (jump.y <= 0 || jump.hash !== '#settings/channels' || jump.heads < 2 || !jump.act) throw new Error('een oud tabblad-adres springt niet naar zijn deel: ' + JSON.stringify(jump));
  console.log('✔ Instellingen: groepsoverzicht met tegels, een pagina per onderdeel, springen naar een deel');
  // 1.429.0: velden slaan zichzelf op (met ✔) en losse linkjes naar een andere pagina zijn knopjes
  const auto = await pg.evaluate(async () => {
    const box = document.createElement('div'); box.innerHTML = '<label>x <input id="e2e-auto" value="a"></label><input type="password" id="e2e-pw">'; document.body.append(box);
    const got = []; autoSave(box, (el) => { got.push(el.id + '=' + el.value); });
    const i = box.querySelector('#e2e-auto'); i.value = 'b'; i.dispatchEvent(new Event('change', { bubbles: true }));
    const pw = box.querySelector('#e2e-pw'); pw.value = 'geheim'; pw.dispatchEvent(new Event('change', { bubbles: true }));
    await new Promise((r) => setTimeout(r, 50));
    const r = { got, flag: !!box.querySelector('.saved-flag') }; box.replaceChildren(); return r;
  });
  if (auto.got.join() !== 'e2e-auto=b' || !auto.flag) throw new Error('een veld slaat zichzelf niet op (of een wachtwoordveld wel): ' + JSON.stringify(auto));
  await pg.evaluate(() => showTab('settings/reserve'));
  await pg.waitForTimeout(600);
  const loose = await pg.evaluate(() => [...document.querySelectorAll('#tab-settings a[data-goto="settings/users"]')].filter((a) => !a.classList.contains('btn')).length);
  if (loose) throw new Error('Standby: het linkje naar Gebruikers is geen knopje');
  console.log('✔ velden slaan zichzelf op met ✔ (wachtwoorden niet), linkjes naar een andere pagina zijn knopjes');
  // 1.396.2: de hartslag bij "Laden…" (pulse.js) heeft een vaste maat; zonder die CSS groeide het canvas tot een crash
  const cvw = await pg.evaluate(() => { const c = document.createElement('canvas'); c.className = 'rz-wait-cv'; document.body.append(c); const w = c.getBoundingClientRect().width; c.remove(); return w; });
  if (cvw !== 96) throw new Error('canvas.rz-wait-cv heeft geen vaste breedte in de CSS (nu ' + cvw + ' px)');
  console.log('✔ hartslag bij Laden… heeft een vaste maat');
  // 1.323.0: Aan de slag: de wizard (alleen advies), het knopje om verder te gaan, de checklist en de rondleiding
  await pg.evaluate(() => { sessionStorage.removeItem('rzs-wz-later'); wzOpen(1); });
  await pg.waitForSelector('#wz:not([hidden]) .wz-prof', { timeout: 10000 });
  await pg.click('.wz-prof[data-wz-prof="thuis"]');
  await pg.waitForSelector('.wz-prof.on[data-wz-prof="thuis"]');
  await pg.click('.wz-foot .btn.primary[data-wz-next]');
  await pg.click('.wz-foot .btn.primary[data-wz-next]');
  await pg.click('[data-wz-go="settings/channels"]');
  await pg.waitForSelector('#wz-pill');
  if (await pg.evaluate(() => document.querySelector('#tab-settings').hidden)) throw new Error('wizard: Open Instellingen → Kanalen opent de pagina niet');
  await pg.click('#wz-pill .wz-pill-go');
  if (await pg.evaluate(() => document.querySelector('#wz').hidden || wzStep !== 3)) throw new Error('wizard: Verder gaat niet terug naar stap 3');
  await pg.click('[data-wz-later]');
  await pg.evaluate(() => showTab('settings/overview'));
  await pg.waitForSelector('#set-overview .ads .ads-row', { timeout: 15000 });
  await pg.click('#acct-btn');
  await pg.click('[data-ob-open="tour"]');
  for (let i = 0; i < 5; i++) { await pg.waitForSelector('#tour:not([hidden]) [data-tour="next"]'); await pg.click('#tour [data-tour="next"]'); }
  if (!(await pg.evaluate(() => document.querySelector('#tour').hidden))) throw new Error('rondleiding gaat niet dicht na de laatste stap');
  console.log('✔ Aan de slag: wizard, verder-knopje, checklist en rondleiding');
  // 1.397.0: mDS op een telefoon in de moderne opmaak: cijferstrook, kaarten met rijen, en een server aantikken opent het blad
  const ph = await (await b.newContext({ locale: 'nl-NL', viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2,
    storageState: await pg.context().storageState() })).newPage();
  ph.on('pageerror', (e) => errs.push('mDS: ' + e.message));
  await ph.goto(BASE + '/#mds');
  await ph.waitForSelector('#mds .mds-hd .hd-strip .hd-num', { timeout: 15000 });
  const mds = await ph.evaluate(() => ({ boxes: document.querySelectorAll('#mds .hd-box').length, wide: document.documentElement.scrollWidth > window.innerWidth + 1 }));
  if (mds.boxes < 2 || mds.wide) throw new Error('mDS: verwacht kaarten zonder horizontaal scrollen: ' + JSON.stringify(mds));
  await ph.click('#mds [data-mds="host"]');
  await ph.waitForSelector('#mds-sheet:not([hidden])', { timeout: 5000 });
  await ph.close();
  console.log('✔ mDS (telefoon): moderne opmaak, en een server opent het blad');
  await b.close();
  if (errs.length) { console.log('✘ fouten:\n  ' + errs.join('\n  ')); process.exit(1); }
  console.log('✔ geen fouten in de browser');
})().catch((e) => { console.error('✘', e.message); process.exit(1); });
