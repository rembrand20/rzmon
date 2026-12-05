// ---------------------------------------------------------------- 1.401.0 (Go-agent 0.47.0): instellingen voor deze server
// Agent Manager: gewone instellingen van de agent (certificaten, containers, diepere service-controle, logins) vanuit
// RzSense. De grenzen (IDS_BLOCK, COMMANDS, HEAL, LOG_DIRS_MAX …) blijven op de server; wat daar staat, wint altijd.

/** Het blok in #agent-conf; c = {values, local, keys} uit agent_status of agent_conf_save */
function agentConfRender(hostId, c) {
  const box = $('#agent-conf');
  if (!box || !c) return;
  box.dataset.done = '1';
  const v = c.values || {}, local = c.local || [];
  const lbl = {
    CERTS: L('Certificaten om uit te lezen'), CERT_DIRS: L('Mappen met certificaten'), CERT_INTERVAL: L('Certificaten uitlezen elke'),
    PODMAN: 'Podman', DOCKER: 'Docker', PODMAN_USERS: L('Gebruikers met rootless containers'), SERVICE_DEEP: L('Diepere service-controle'),
    AUTH_LOGS: L('Logbestand voor logins'), AUTH_SOURCE: L('Logins lezen uit'),
  };
  const sel = (k, opts) => `<select id="ac-${k}" data-ac="${k}">${opts.map(([val, t]) => `<option value="${esc(val)}"${(v[k] || '') === val ? ' selected' : ''}>${esc(t)}</option>`).join('')}</select>`;
  const txt = (k, ph) => `<input type="text" class="mono" id="ac-${k}" data-ac="${k}" value="${esc(v[k] || '')}" placeholder="${esc(ph)}" spellcheck="false" autocomplete="off">`;
  const field = {
    CERTS: () => txt('CERTS', '/etc/ssl/certs/site.pem example.org:443'),
    CERT_DIRS: () => txt('CERT_DIRS', '/etc/letsencrypt/live /opt/app/certs'),
    CERT_INTERVAL: () => sel('CERT_INTERVAL', [['', L('standaard (elk uur)')], ['900', L('15 minuten')], ['3600', L('1 uur')], ['21600', L('6 uur')], ['86400', L('1 dag')]]),
    PODMAN: () => sel('PODMAN', [['', L('standaard (aan)')], ['1', L('aan')], ['0', L('uit')]]),
    DOCKER: () => sel('DOCKER', [['', L('standaard (aan)')], ['1', L('aan')], ['0', L('uit')]]),
    PODMAN_USERS: () => txt('PODMAN_USERS', L('auto, none of gebruikersnamen')),
    SERVICE_DEEP: () => sel('SERVICE_DEEP', [['', L('standaard (aan)')], ['1', L('aan')], ['0', L('uit')]]),
    AUTH_LOGS: () => txt('AUTH_LOGS', '/var/log/secure'),
    AUTH_SOURCE: () => sel('AUTH_SOURCE', [['', L('standaard (journal als die er is)')], ['file', L('altijd het logbestand')]]),
  };
  const rows = Object.keys(lbl).map((k) => `<label class="ac-row"><span>${esc(lbl[k])} <code class="muted">${k}</code></span>
      ${local.includes(k) ? `<span class="lf-tag">🔒 ${L('staat op de server zelf (wint)')}</span><input type="hidden" data-ac="${k}" value="${esc(v[k] || '')}">` : field[k]()}</label>`).join('');
  box.innerHTML = `<details class="audit-box al-sec"><summary>⚙️ <b>${L('Instellingen voor deze server')}</b> <span class="al-sum">${Object.keys(v).length
    ? L('{n} ingesteld', { n: Object.keys(v).length }) : L('standaard')}</span></summary>
    ${xpHtml(L('Gewone instellingen van de agent, hier in plaats van op de server.'),
      L('<b>Wat kan hier:</b> certificaten, containers, diepere service-controle en logins. <b>Wat niet:</b> de grenzen, zoals <code>IDS_BLOCK</code>, <code>COMMANDS</code>, <code>HEAL</code> en <code>LOG_DIRS_MAX</code>. Die blijven op de server, zodat niemand ze via RzSense ruimer kan zetten. <b>Op de server wint:</b> staat een regel in het instellingenbestand op de server, dan geldt die. <b>Veilig:</b> de waarden gaan alleen versleuteld naar de agent, die ze zelf nog eens controleert. Leeg = de standaard van de agent.'))}
    <div class="ac-grid">${rows}</div>
    <div class="btn-row"><button type="button" class="btn small-btn primary" id="ac-save">💾 ${L('Opslaan')}</button>
      <span class="muted small">${L('De agent gebruikt het bij zijn volgende rapport.')}</span></div></details>`;
  $('#ac-save', box).addEventListener('click', async () => {
    const conf = {};
    box.querySelectorAll('[data-ac]').forEach((el) => { conf[el.dataset.ac] = el.value.trim(); });
    try {
      const r = await api('agent_conf_save', { host_id: hostId, conf });
      toast(L('Opgeslagen; de agent gebruikt het bij zijn volgende rapport'));
      agentConfRender(hostId, r.conf);
      const d = $('#agent-conf details');
      if (d) d.open = true;
    } catch (ex) { toast(ex.message, 'err'); }
  }, { signal: modalSignal() });
}
