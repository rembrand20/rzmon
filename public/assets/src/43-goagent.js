// ---------------------------------------------------------------- 1.339.0: Agent Manager → Go-agent (proef)
// De nieuwe agent (Go, het commando rzsense) draait op een Linux-server náást de bash-agent en stuurt elke minuut zijn
// metingen. RzSense legt ze naast die van de bash-agent. Dit blok laat zien hoe vaak ze gelijk zijn en waar ze
// verschillen, met het commando om de proef te starten of weg te halen.
// 1.344.0: overnemen per server. Was de proef lang genoeg gelijk en gebruikt de server niets wat de Go-agent nog niet kan,
// dan kun je hem het werk laten doen. De bash-agent staat dan uit (niet weg) en komt vanzelf terug als het misgaat.
function goTakeHtml(k, s) {
  if (!k) return '';
  const list = (title, items) => items.length ? `<p class="small"><b>${esc(title)}</b></p><ul class="small go-why">${items.map((x) => `<li>${esc(x)}</li>`).join('')}</ul>` : '';
  const note = k.note ? `<p class="small muted">${esc(L('Laatste bericht van de Go-agent:'))} ${esc(k.note)}</p>` : '';
  // 1.406.0: wat de bash-agent meldde over het zelf installeren van de Go-agent
  const ins = k.install && k.install.st && k.install.st !== 'ok' && !k.active
    ? `<p class="small ${k.install.st === 'fail' ? 'err-txt' : 'muted'}">${esc(k.install.st === 'fail' ? L('Automatisch installeren lukte niet:') : L('Automatisch installeren kan hier niet:'))} ${esc(k.install.msg || '')}</p>` : '';
  if (k.active) {
    return `<div class="go-take on"><p><b>✔ ${esc(L('De Go-agent {v} doet het werk op deze server.', { v: k.version || '' }))}</b><br>
      <span class="small">${esc(k.want ? L('De bash-agent staat uit, maar blijft geïnstalleerd. Lukt het rapporteren niet, dan gaat hij binnen 10 minuten vanzelf weer aan.')
        : L('Terug naar de bash-agent is gevraagd; dat gebeurt bij het volgende rapport (binnen een minuut).'))}</span></p>
      ${note}${k.want && isAdmin() ? `<p><button type="button" class="btn" data-go-want="0">${esc(L('Terug naar de bash-agent'))}</button></p>` : ''}</div>`;
  }
  if (k.want) {
    const wait = [...k.blockers, ...k.proof, ...k.need];
    // 1.406.0: automatisch overstappen (Instellingen → Agents → Standaardinstellingen)
    return `<div class="go-take wait"><p><b>⏳ ${esc(k.auto ? L('Automatisch overstappen op de Go-agent.') : L('Overnemen is gevraagd.'))}</b> <span class="small">${esc(wait.length ? L('Het gebeurt zodra dit is opgelost:') : L('Het gebeurt bij de volgende proefronde (binnen een minuut).'))}</span></p>
      ${wait.length ? `<ul class="small go-why">${wait.map((x) => `<li>${esc(x)}</li>`).join('')}</ul>` : ''}${note}${ins}
      ${isAdmin() ? `<p><button type="button" class="btn" data-go-want="0">${esc(k.auto ? L('Deze server op de bash-agent houden') : L('Toch niet overnemen'))}</button></p>` : ''}</div>`;
  }
  if (!s) return '';
  return `<div class="go-take"><p><b>${esc(L('Het werk laten overnemen door de Go-agent'))}</b><br>
    <span class="small">${esc(k.can ? L('De proef was lang genoeg gelijk en deze server gebruikt niets wat de Go-agent nog niet kan. De bash-agent wordt uitgezet (niet weggehaald) en komt vanzelf terug als het rapporteren niet lukt.')
      : L('Dat kan op deze server nog niet. De bash-agent blijft het werk doen.'))}</span></p>
    ${list(L('Dit gebruikt de server en kan de Go-agent nog niet:'), k.blockers)}${list(L('Dit is nog nodig van de proef:'), k.proof)}${list(L('Dit is nog nodig op de server:'), k.need)}${note}
    ${k.can && isAdmin() ? `<p><button type="button" class="btn primary" data-go-want="1">${esc(L('Overnemen'))}</button></p>` : ''}</div>`;
}


const goSide = {};   // 1.392.0: intern of extern, per server (zolang de pagina open is)

async function amGo(h, body) {
  const box = $('#am-go', body);
  if (!box) return;
  let d;
  try { d = await api('agent_shadow_get', null, { host_id: h.id }); } catch (ex) { box.innerHTML = `<p class="err-txt small">${esc(ex.message)}</p>`; return; }
  const side = goSide[h.id] || (d.place && d.place.auto) || 'internal';
  const base = placeBase(h, d.place, side), pin = cmdPin(base, d) ? ` -k --pinnedpubkey 'sha256//${cmdPin(base, d)}'` : '';   // 1.381.3: per adres
  const cmd = (extra) => `curl -fsSL${pin} '${base}/api.php?action=agent_go_install${dlArg()}' | sudo bash${extra}`;
  const copy = (txt) => `<div class="copy-line"><pre class="code">${esc(txt)}</pre><button type="button" class="btn" data-copy-text="${esc(txt)}">${esc(L('Kopieer'))}</button></div>`;
  const s = d.shadow;
  const when = (t) => new Date(String(t).replace(' ', 'T')).toLocaleString(LOCALE, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
  let html = '';
  if (!d.archs.length) {
    html += `<p class="callout small">${esc(L('RzSense heeft de Go-agent voor Linux nog niet. GitHub bouwt en ondertekent hem na een update (workflow "Windows-agent bouwen"); werk RzSense daarna bij.'))}</p>`;
  }
  // 1.394.1: TrueNAS SCALE nog niet: geen commando om te installeren en niet overnemen (wel weghalen als hij er toch staat)
  if (isTnHost(h) && !(d.take && d.take.active)) {
    html += `<p class="callout small">${esc(L('Dit is TrueNAS SCALE: daar wordt de Go-agent nog niet ondersteund. TrueNAS zet /usr en /etc bij elke update terug, dus de Go-agent zou daarna weg zijn. De bash-agent blijft hier alles doen.'))}</p>`;
    if (s) html += `<p class="small">${esc(L('Er loopt hier toch een proef. Haal hem weg met:'))}</p>${copy(cmd(' -s -- --remove'))}`;
    box.innerHTML = html;
    return;
  }
  const k = d.take;
  html += goTakeHtml(k, s);
  if (k && k.active) {
    // de Go-agent doet het werk: er zijn geen proefrondes meer om te vergelijken
  } else if (!s) {
    html += `<p class="muted small">${esc(L('Op deze server loopt nog geen proef.'))}</p>`;
  } else {
    const cls = !s.live ? 'unk' : s.n && s.same === s.n ? 'ok' : s.n ? 'warn' : 'unk';
    html += `<div class="go-sum"><span class="go-pct ${cls}">${s.pct === null ? '–' : dec(String(s.pct)) + '%'}</span>
      <div><b>${esc(s.win_n ? L('{ok} van de laatste {n} proefrondes gelijk aan de bash-agent', { ok: s.win_ok, n: s.win_n }) : L('Nog geen proefronde om te vergelijken'))}</b>
        <small>${esc([L('sinds {t}', { t: when(s.since) }), s.live ? L('laatste ronde {t}', { t: when(s.at) }) : L('geen proefronde meer sinds {t}', { t: when(s.at) }),
          `Go ${s.version}`, s.bash_version ? `bash ${s.bash_version}` : '', L('meten kostte {n} ms', { n: s.took_ms })].filter(Boolean).join(' · '))}</small></div></div>`;
    // 1.340.0: een oudere Go-agent op de server meet minder; de proef werkt zichzelf niet bij
    if (s.live && s.version && d.version && verCmp(s.version, d.version) < 0 && d.archs.length) {
      html += `<p class="callout small">${esc(L('Op de server draait Go-agent {a}; RzSense heeft {b}. Vanaf 0.12.0 werkt de Go-agent zichzelf bij; een oudere werk je bij door het installatiecommando hieronder opnieuw uit te voeren.', { a: s.version, b: d.version }))}
        ${s.update_last && s.update_last.includes('✘') ? '<br>' + esc(s.update_last) : ''}</p>`;
    }
    if (s.n) {
      html += `<div class="table-wrap"><table class="small go-tbl"><thead><tr><th>${esc(L('Meting'))}</th><th>${esc(L('Bash-agent'))}</th><th>${esc(L('Go-agent'))}</th><th></th></tr></thead><tbody>${
        s.items.map((i) => `<tr class="${i.ok ? '' : 'go-diff'}"><td data-th="${esc(L('Meting'))}">${esc(i.k)}</td><td data-th="${esc(L('Bash-agent'))}">${esc(i.bash)}</td><td data-th="${esc(L('Go-agent'))}">${esc(i.go)}</td>
          <td${i.once ? ` title="${esc(L('Alleen deze keer anders (de twee agents meten niet op hetzelfde moment); telt pas als het de volgende keer weer anders is'))}"` : ''}>${i.once ? '≈' : i.ok ? '✔' : '≠'}</td></tr>`).join('')}</tbody></table></div>`;
    } else {
      html += `<p class="muted small">${esc(L('De laatste ronde telde niet mee: er was geen meting van de bash-agent van de laatste 3 minuten om mee te vergelijken.'))}</p>`;
    }
    const top = Object.entries(s.diff_n || {}).slice(0, 5);
    if (top.length) html += `<p class="small"><b>${esc(L('Waar het vaakst een verschil zat:'))}</b> ${top.map(([k, n]) => `${esc(k)} (${n}×)`).join(' · ')}</p>`;
    if ((s.doctor || []).length) html += `<p class="small warn-txt">${s.doctor.map((f) => `${esc(f.t)}: ${esc(f.d)}${f.fix ? ' → ' + esc(f.fix) : ''}`).join('<br>')}</p>`;
  }
  html += `<details class="go-how" ${s ? '' : 'open'}><summary>${esc(s ? L('Opnieuw installeren, bijwerken of weghalen') : L('De proef starten'))}</summary>
    ${placeSwitch(d.place, side, h)}
    <p class="small">${L('Voer dit uit op de server. Het zet <code>/usr/local/bin/rzsense</code> neer (alleen als de handtekening van de ontwikkelaar klopt) en de dienst <code>rzsense.service</code>, een daemon die elke minuut een proefronde draait. De bash-agent, zijn instellingen en zijn sleutel blijven zoals ze zijn.')}</p>
    ${copy(cmd(''))}
    <p class="small">${esc(L('Weghalen (de server is daarna precies zoals hij was):'))}</p>
    ${copy(cmd(' -s -- --remove'))}
    <p class="small muted">${L('Op de server zelf: <code>rzsense status</code>, <code>rzsense test</code> en <code>rzsense doctor</code> (loopt alles na en zegt hoe je een probleem oplost).')}</p>
    ${s ? `<p><button type="button" class="btn small-btn" data-go-reset>${esc(L('Opnieuw beginnen te tellen'))}</button></p>` : ''}</details>`;
  box.innerHTML = html;
  if (typeof amSum === 'function' && k && k.active) amSum('goagent', esc(L('de Go-agent doet het werk')), false);
  else if (typeof amSum === 'function') amSum('goagent', esc(!s ? L('loopt nog niet op deze server') : !s.live ? L('geen proefronde meer sinds {t}', { t: when(s.at) }) : L('{ok} van de laatste {n} proefrondes gelijk aan de bash-agent', { ok: s.win_ok || 0, n: s.win_n || 0 })), !!(s && s.live && s.n && s.same !== s.n), !s);   // 1.374.0: geen proef = onder "Onderdeel aanzetten"
  $$('[data-go-want]', box).forEach((b) => { b.onclick = async () => {
    const on = b.dataset.goWant === '1';
    if (on && !confirm(L('De Go-agent het werk laten doen op {name}? De bash-agent wordt uitgezet, niet weggehaald. Gaat het mis, dan komt hij vanzelf terug.', { name: h.name }))) return;
    try { await api('agent_go_want', { host_id: h.id, on: on ? 1 : 0 }); toast(on ? L('Gevraagd: de Go-agent neemt het bij de volgende proefronde over') : L('Gevraagd: de bash-agent neemt het werk weer over')); amGo(h, body); } catch (ex) { toast(ex.message, 'err'); }
  }; });
  $$('[data-place]', box).forEach((pb) => { pb.onclick = () => { goSide[h.id] = pb.dataset.place; amGo(h, body).then(() => { const det = $('.go-how', box); if (det) det.open = true; }); }; });
  const rb = $('[data-go-reset]', box);
  if (rb) rb.onclick = async () => { try { await api('agent_shadow_reset', { host_id: h.id }); amGo(h, body); } catch (ex) { toast(ex.message, 'err'); } };
}
