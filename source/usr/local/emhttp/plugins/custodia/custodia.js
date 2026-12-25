/*
 * Custodia – Einstellungsseite (Oberfläche)
 * Entwickler: Lutor (github.com/Lutor-pl)
 * © 2026 Lutor
 */
(function () {
  'use strict';
  const API = '/plugins/custodia/include/api.php';
  const $id = (i) => document.getElementById(i);
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  let C = null, S = {}, tab = 'allg', open = {}, dirty = false, rest = null, snapCache = {}, versions = {};
  try { tab = localStorage.getItem('custodia-tab') || 'allg'; } catch (e) {}

  const TABS = [['allg', 'Allgemein'], ['verb', 'Verbindungen'], ['sich', 'Sicherungen'], ['selbst', 'Selbstsicherung'],
    ['opn', 'OPNsense & AdGuard'], ['scrub', 'Scrub'], ['meld', 'Meldungen'], ['schutz', 'Herunterfahren-Schutz'], ['log', 'Protokoll']];
  const DAYS = [[1, 'Mo'], [2, 'Di'], [3, 'Mi'], [4, 'Do'], [5, 'Fr'], [6, 'Sa'], [7, 'So']];
  const KINDS = [['unraid', 'Unraid'], ['truenas', 'TrueNAS'], ['synology', 'Synology'], ['linux', 'Anderes Linux'], ['opnsense', 'OPNsense / FreeBSD']];
  const KEYHINT = {
    unraid: 'Unraid: Custodia trägt den Schlüssel per Passwort selbst ein (auch dauerhaft unter /boot/config/ssh/root). Von Hand: Einstellungen › Benutzer › root › „SSH-Schlüssel“.',
    truenas: 'TrueNAS: Anmeldedaten › Benutzer › root (oder eigener Benutzer) › Bearbeiten › „Öffentlicher SSH-Schlüssel“. SSH-Dienst unter System › Dienste einschalten.',
    synology: 'Synology: SSH in der Systemsteuerung › Terminal einschalten, dann den Schlüssel in ~/.ssh/authorized_keys des Benutzers eintragen. rsync-Dienst unter Dateidienste aktivieren.',
    linux: 'Linux: Schlüssel in ~/.ssh/authorized_keys des Benutzers eintragen. rsync muss installiert sein.',
    opnsense: 'OPNsense: System › Zugang › Benutzer › root › „Autorisierte Schlüssel“, und unter System › Einstellungen › Verwaltung „Secure Shell“ einschalten.'
  };

  /* eigene Schnittstelle ohne Unraid-Bausteine (nur das csrf-Token von Unraid wird gebraucht) */
  const token = () => (typeof window.csrf_token === 'string' && window.csrf_token) || ((document.querySelector('input[name=csrf_token]') || {}).value) || '';
  async function api(action, data) {
    /* als normales Formular senden (Unraid nimmt kein multipart/form-data an diese Adresse an) */
    const body = new URLSearchParams({ action, csrf_token: token() });
    for (const [k, v] of Object.entries(data || {})) body.append(k, v == null ? '' : String(v));
    try { const r = await fetch(API, { method: 'POST', body, credentials: 'same-origin', signal: AbortSignal.timeout(120000) }); return await r.json(); }
    catch (e) { return { ok: false, msg: 'Keine Antwort vom Server' }; }
  }
  let tt;
  function toast(t) { const e = $id('cu-toast'); e.textContent = t; e.hidden = false; clearTimeout(tt); tt = setTimeout(() => (e.hidden = true), 3500); }
  const uid = (p) => p + Math.random().toString(36).slice(2, 8);

  /* ---------- Bausteine ---------- */
  function get(path) { return path.split('.').reduce((o, k) => (o == null ? o : o[k]), C); }
  function set(path, v) { const k = path.split('.'); const last = k.pop(); const o = k.reduce((o, k) => o[k], C); o[last] = v; }
  const row = (label, ctrl, hint) => `<div class="cu-row"><span class="cu-lb">${label}</span><div>${ctrl}</div>${hint ? `<span class="cu-hint">${hint}</span>` : ''}</div>`;
  const txt = (p, ph, type) => `<input type="${type || 'text'}" data-b="${p}" value="${esc(get(p))}" placeholder="${esc(ph || '')}"${type === 'password' ? ' autocomplete="off"' : ''}>`;
  const num = (p, unit, min) => `<input type="number" data-b="${p}" data-n value="${esc(get(p))}" min="${min ?? 0}"> ${unit || ''}`;
  const sw = (p) => `<label class="cu-sw"><input type="checkbox" data-b="${p}" ${get(p) ? 'checked' : ''}><span></span></label>`;
  const seg = (p, opts) => `<div class="cu-seg">${opts.map(([v, t]) => `<button type="button" data-seg="${p}" data-v="${esc(v)}" aria-pressed="${String(get(p)) === String(v)}">${t}</button>`).join('')}</div>`;
  const btn = (label, attrs, cls) => `<button type="button" class="cu-b ${cls || ''}" ${attrs}>${label}</button>`;
  const connName = (id) => (id === 'local' || !id) ? 'Dieser Server' : ((C.conns.find((c) => c.id === id) || {}).name || '?');
  function ort(p) {
    const cur = get(p) || { conn: 'local', path: '' };
    const opts = [['local', 'Dieser Server'], ...C.conns.map((c) => [c.id, c.name || c.host])];
    return `<div class="cu-ort"><select data-b="${p}.conn">${opts.map(([v, t]) => `<option value="${esc(v)}"${cur.conn === v ? ' selected' : ''}>${esc(t)}</option>`).join('')}</select>`
      + `<input type="text" data-b="${p}.path" value="${esc(cur.path)}" placeholder="/mnt/user/…"></div>`;
  }
  const connSelect = (p) => `<select data-b="${p}"><option value="">– wählen –</option>${C.conns.map((c) => `<option value="${esc(c.id)}"${get(p) === c.id ? ' selected' : ''}>${esc(c.name || c.host)}</option>`).join('')}</select>`;
  const st = (id) => (S.state && S.state.jobs && S.state.jobs[id]) || null;
  const pill = (s) => s ? `<span class="cu-pill ${s.ok ? '' : 'e'}" title="${esc(new Date(s.time).toLocaleString('de-DE'))}">${s.ok ? 'OK' : 'Fehler'}</span>` : '<span class="cu-pill n">noch nie</span>';
  const lastLine = (s) => s ? `${esc(new Date(s.time).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' }))} · ${esc(s.info)}` : 'noch nie gelaufen';

  /* ---------- Reiter ---------- */
  const P = {
    allg() {
      const wakeHint = { bios: 'Custodia stellt vor dem Abschalten die Weckzeit in der Mainboard-Uhr (RTC). Das Mainboard muss das unterstützen – im BIOS oft „RTC Wake“ oder „Resume by Alarm“.' + (S.rtc ? '' : ' <b>Achtung: Auf diesem Server wurde keine stellbare Mainboard-Uhr gefunden.</b>'),
        wol: 'Ein anderes Gerät weckt den Server per Netzwerk. Custodia schaltet Wake-on-LAN an der Netzwerkkarte vor jedem Abschalten ein.',
        strom: 'Custodia selbst schaltet nichts ein: Der Server startet, wenn die Steckdose (z. B. ein Shelly) Strom gibt – dafür im BIOS „Nach Stromausfall einschalten“ wählen. Geht die Steckdose nach dem Abschalten aus, kann kein BIOS-Wecker mehr klingeln.' }[C.wake];
      let h = `<h2>Allgemein</h2><p class="cu-intro">Wann Custodia arbeitet und was danach passiert.</p>`
        + row('Betriebsart', seg('mode', [['start', 'Beim Start abarbeiten'], ['zeit', 'Feste Zeiten']]), C.mode === 'start'
          ? 'Startet der Server, arbeitet Custodia alles ab, was eingerichtet ist – gut für Backup-Server, die nur zum Sichern angehen.'
          : 'Alles läuft nach Zeitplan – gut für Server, die rund um die Uhr laufen. Einzelne Aufträge können einen eigenen Zeitplan haben.');
      if (C.mode === 'zeit') h += row('Zeitplan', txt('cron', '0 3 * * *'), 'Im cron-Format: Minute Stunde Tag Monat Wochentag. Beispiele: <code>0 3 * * *</code> täglich 3 Uhr · <code>0 3 * * 0</code> sonntags 3 Uhr · <code>0 3 1 * *</code> am 1. des Monats.');
      h += row('Danach abschalten', sw('shutdown'), 'Der Server fährt herunter, wenn alle Aufgaben fertig sind und eine Weile niemand aktiv war.');
      if (C.shutdown) {
        h += row('Ruhezeit vor dem Abschalten', num('idle_min', 'Minuten', 1), 'Zählt neu, solange jemand die Weboberfläche, SSH, Freigaben oder ein Terminal nutzt.')
          + row('Wieder einschalten', seg('wake', [['bios', 'BIOS-Wecker (empfohlen)'], ['wol', 'Wake-on-LAN'], ['strom', 'Strom / Steckdose']]), wakeHint);
        if (C.wake === 'bios') h += row('Weckzeit', `<input type="time" data-b="wake_time" value="${esc(C.wake_time)}" style="max-width:130px"> <div class="cu-seg" style="margin-top:8px">${DAYS.map(([n, t]) => `<button type="button" data-day="${n}" aria-pressed="${C.wake_days.includes(n)}">${t}</button>`).join('')}</div>`, S.next_wake ? 'Nächstes Wecken: ' + esc(S.next_wake) : '');
        if (C.wake === 'wol') h += `<div class="cu-row"><span class="cu-lb">So richtest du es ein</span><div class="cu-info" style="margin:0"><b>1. BIOS:</b> „Wake on LAN“ bzw. „Power On by PCI-E“ einschalten.<br><b>2. Netzwerkkarte:</b> macht Custodia selbst vor jedem Abschalten.<br><b>3. Weckendes Gerät:</b> ein Gerät, das immer läuft, schickt zur gewünschten Zeit das Aufwach-Paket an die MAC-Adresse unten. Läuft dort auch Custodia, trägst du diesen Server dort unter „Verbindungen“ mit MAC-Adresse und Weckzeit ein. Sonst geht es z. B. mit dem Wake-on-LAN-Plugin der OPNsense oder dem Befehl unten.<br><b>4. Testen:</b> Server ausschalten und vom anderen Gerät wecken.</div></div>`
          + row('MAC-Adresse (eth0)', `<div class="cu-key">${esc(S.mac || 'unbekannt')}</div>`)
          + row('Befehl zum Wecken', `<div class="cu-key">wakeonlan ${esc(S.mac)}</div>`);
      }
      h += `<div class="cu-btns">${btn('Jetzt alles starten', 'data-run="all"')}</div>`
        + `<h2 style="margin-top:28px">Custodia-Einstellungen sichern</h2><p class="cu-intro">Alle Aufträge, Verbindungen, Zeitpläne und Meldungen als eine Datei – zum Aufheben oder für einen neuen Server. Automatisch liegen die Einstellungen im Boot-Bereich und kommen bei jeder Selbstsicherung mit.</p>`
        + row('Schlüssel und Tokens', `<div class="cu-seg"><button type="button" id="cu-exs" data-exs="1" aria-pressed="true">Mit exportieren</button><button type="button" data-exs="0" aria-pressed="false">Weglassen</button></div>`, '„Weglassen“ ist sicherer, wenn du die Datei weitergibst. Der SSH-Schlüssel ist nie in der Datei – den erzeugst du auf einem neuen Server neu.')
        + row('Datei', `<div class="cu-btns" style="margin:0">${btn('Exportieren', 'data-export', 'cu-s')}${btn('Importieren', 'data-import', 'cu-s')}<input type="file" id="cu-impfile" accept=".json" hidden></div>`);
      return h;
    },

    verb() {
      let h = `<h2>Verbindungen</h2><p class="cu-intro">Andere Server, von denen gesichert wird oder auf die gesichert wird. Custodia meldet sich dort per SSH mit einem eigenen Schlüssel an.</p>`
        + `<div class="cu-info"><b>Server außer Haus:</b> Für Server übers Internet am besten Tailscale nutzen (in Unraid eingebaut) und als Adresse die Tailscale-Adresse (100.x.x.x) eintragen. So muss kein Port nach außen geöffnet werden, und rsync überträgt nur Änderungen.</div>`;
      C.conns.forEach((c, i) => {
        const p = `conns.${i}`;
        h += `<div class="cu-card"><div class="cu-hd" data-open="${c.id}"><b>${esc(c.name || 'Neuer Server')}</b><span class="cu-sub">${esc(c.user || 'root')}@${esc(c.host || '…')}:${esc(c.port || 22)}</span><span class="cu-r">${btn('Testen', `data-test="${c.id}"`, 'cu-s')}${btn('Entfernen', `data-delc="${i}"`, 'cu-s')}</span></div>`;
        if (open[c.id]) h += `<div class="cu-bd">` + row('Name', txt(p + '.name', 'z. B. Medienserver')) + row('Adresse', txt(p + '.host', 'z. B. 192.168.1.20 oder 100.x.x.x'))
          + row('Port', num(p + '.port', '', 1)) + row('Benutzer', txt(p + '.user', 'root'))
          + row('Server-Art', `<select data-b="${p}.kind">${KINDS.map(([v, t]) => `<option value="${v}"${(c.kind || 'unraid') === v ? ' selected' : ''}>${t}</option>`).join('')}</select>`, esc(KEYHINT[c.kind || 'unraid']))
          + row('Schlüssel per Passwort eintragen', `<div class="cu-ort"><input type="password" id="cu-pw-${c.id}" placeholder="Passwort dieses Servers" autocomplete="off">${btn('Eintragen', `data-copykey="${c.id}"`, 'cu-s')}</div>`, 'Das Passwort wird nur einmal benutzt und nicht gespeichert. Vorher „Übernehmen“ drücken.')
          + row('Wake-on-LAN (optional)', `<div class="cu-ort"><input type="text" data-b="${p}.wol_mac" value="${esc(c.wol_mac || '')}" placeholder="MAC-Adresse" style="max-width:200px"><input type="time" data-b="${p}.wol_time" value="${esc(c.wol_time || '')}" style="max-width:130px">${btn('Jetzt wecken', `data-wake="${c.id}"`, 'cu-s')}</div>`, 'Custodia weckt diesen Server zur angegebenen Uhrzeit täglich per Wake-on-LAN. Leer lassen, wenn nicht gebraucht.')
          + `</div>`;
        h += `</div>`;
      });
      h += `<div class="cu-btns">${btn('+ Server hinzufügen', 'data-addc')}</div>`
        + `<h2 style="margin-top:28px">Schlüssel dieses Servers</h2>`
        + row('Öffentlicher Schlüssel', S.pubkey ? `<div class="cu-key" id="cu-pub">${esc(S.pubkey)}</div>` : '<i>Noch kein Schlüssel – „Neu erzeugen“ drücken.</i>', 'Diesen Schlüssel auf den anderen Servern eintragen (siehe Hinweis bei der Server-Art) – oder dort per Passwort eintragen lassen.')
        + row('Schlüssel', `<div class="cu-btns" style="margin:0">${S.pubkey ? btn('Kopieren', 'data-copypub', 'cu-s') : ''}${btn('Neu erzeugen', 'data-keygen', 'cu-s')}${btn('Vorhandenen einpflegen', 'data-keyimp', 'cu-s')}</div>`
          + `<div id="cu-keyimp" hidden style="margin-top:8px"><textarea id="cu-keytxt" rows="5" placeholder="-----BEGIN OPENSSH PRIVATE KEY----- …"></textarea><div class="cu-btns">${btn('Übernehmen', 'data-keysave', 'cu-s')}</div></div>`,
          'Neu erzeugen ersetzt den alten Schlüssel – danach muss er auf den anderen Servern neu eingetragen werden.');
      return h;
    },

    sich() {
      let h = `<h2>Sicherungen</h2><p class="cu-intro">Jeder Auftrag gleicht einen Ordner mit einem Ziel ab (rsync). Liegt das Ziel auf diesem Server auf ZFS, bleiben alte Stände als Snapshots.</p>`;
      C.jobs.forEach((j, i) => {
        const p = `jobs.${i}`, s = st(j.id);
        h += `<div class="cu-card"><div class="cu-hd" data-open="${j.id}"><b>${esc(j.name || 'Neuer Auftrag')}</b><span class="cu-sub">${esc(connName(j.src.conn))}:${esc(j.src.path)} → ${esc(connName(j.dst.conn))}:${esc(j.dst.path)}</span><span class="cu-r">${j.enabled === false ? '<span class="cu-pill n">aus</span>' : pill(s)}${btn('Jetzt starten', `data-runjob="${j.id}"`, 'cu-s')}${btn('Entfernen', `data-delj="${i}"`, 'cu-s')}</span></div>`;
        if (open[j.id]) {
          h += `<div class="cu-bd">` + row('Aktiv', sw(p + '.enabled')) + row('Name', txt(p + '.name')) + row('Quelle', ort(p + '.src')) + row('Ziel', ort(p + '.dst'), 'Quelle und Ziel dürfen nicht beide auf anderen Servern liegen.')
            + row('Gelöschtes auch im Backup löschen', sw(p + '.delete'), 'Aus = auf der Quelle gelöschte Dateien bleiben im Backup erhalten.')
            + row('Snapshots behalten', num(p + '.snaps', 'Stück'), 'Nur wenn das Ziel auf diesem Server auf ZFS liegt. 0 = keine Snapshots.')
            + row('Ausnahmen', txt(p + '.excludes', 'z. B. .DS_Store, ._*, *.tmp'), 'Mit Komma trennen.')
            + row('Container währenddessen anhalten', sw(p + '.stop_containers'), 'Für appdata: laufende Docker-Container auf der Quelle stoppen und danach genau diese wieder starten.')
            + (C.mode === 'zeit' ? row('Eigener Zeitplan', txt(p + '.cron', 'leer = Standard-Zeitplan'), 'cron-Format, z. B. <code>0 2 * * 0</code> = sonntags 2 Uhr.') : '')
            + row('Letzter Lauf', lastLine(s))
            + `<div class="cu-btns">${btn('Testlauf', `data-dry="${j.id}"`)}${btn('Wiederherstellen', `data-rest="${j.id}"`)}</div>`;
          if (rest && rest.id === j.id) h += restoreBox(j);
          h += `</div>`;
        }
        h += `</div>`;
      });
      return h + `<div class="cu-btns">${btn('+ Auftrag hinzufügen', 'data-addj')}</div>`;
    },

    selbst() {
      let h = `<h2>Selbstsicherung</h2><p class="cu-intro">Der Boot-Bereich dieses Servers (Unraid-Konfiguration, Plugins, Schlüssel, auch die Custodia-Einstellungen) als Archiv mit Datum – an jedes Ziel.</p>`
        + row('Selbstsicherung', sw('self.enabled'));
      C.self.targets.forEach((t, i) => {
        h += `<div class="cu-card"><div class="cu-bd" style="padding-top:10px">` + row('Ziel', ort(`self.targets.${i}`)) + row('Archive behalten', num(`self.targets.${i}.keep`, 'Stück', 1), 'Ältere werden an diesem Ziel automatisch gelöscht.')
          + `<div class="cu-btns">${btn('Ziel entfernen', `data-delz="${i}"`, 'cu-s')}</div></div></div>`;
      });
      h += `<div class="cu-btns">${btn('+ Ziel hinzufügen', 'data-addz')}</div>` + row('Letzte Sicherung', lastLine(st('self')))
        + `<div class="cu-btns">${btn('Jetzt sichern', 'data-run="self"')}${btn('Wiederherstellen', 'data-vers="self"')}</div>` + versionList('self');
      return h;
    },

    opn() {
      return `<h2>OPNsense</h2><p class="cu-intro">Sichert die Konfiguration der Firewall (config.xml) mit Datum – über die Schnittstelle der OPNsense, ohne SSH. Ein neuer Stand wird nur gespeichert, wenn sich etwas geändert hat.</p>`
        + row('OPNsense sichern', sw('opn.enabled')) + row('Adresse', txt('opn.url', 'https://192.168.1.1'))
        + row('API-Schlüssel', txt('opn.key', 'aus System › Zugang › Benutzer', 'password')) + row('API-Geheimnis', txt('opn.secret', '', 'password'),
          'Am besten einen eigenen Benutzer anlegen, der nur das Recht „Diagnostics: Configuration History“ hat – mehr braucht Custodia nicht.')
        + row('Ziel (auf diesem Server)', txt('opn.dst', '/mnt/user/Backup/opnsense')) + row('Stände behalten', num('opn.keep', 'Stück', 1))
        + row('Letzte Sicherung', lastLine(st('opn')))
        + `<div class="cu-btns">${btn('Verbindung testen', 'data-opntest')}${btn('Jetzt sichern', 'data-run="opn"')}${btn('Wiederherstellen', 'data-vers="opn"')}</div>` + versionList('opn')
        + `<h2 style="margin-top:28px">AdGuard Home</h2><p class="cu-intro">Sichert die Einstellungen von AdGuard Home (AdGuardHome.yaml): Filterlisten, eigene Regeln, Geräte und DNS-Server – per SSH über eine Verbindung aus dem Reiter „Verbindungen“.</p>`
        + row('AdGuard sichern', sw('adg.enabled')) + row('Läuft auf', connSelect('adg.conn'))
        + row('Datei', txt('adg.path'), 'Beim OPNsense-Plugin: /usr/local/AdGuardHome/AdGuardHome.yaml · im Docker-Container: der Pfad in appdata, z. B. /mnt/user/appdata/adguard/conf/AdGuardHome.yaml')
        + row('Ziel (auf diesem Server)', txt('adg.dst', '/mnt/user/Backup/adguard')) + row('Stände behalten', num('adg.keep', 'Stück', 1))
        + row('Letzte Sicherung', lastLine(st('adg')))
        + `<div class="cu-btns">${btn('Verbindung testen', 'data-adgtest')}${btn('Jetzt sichern', 'data-run="adg"')}${btn('Wiederherstellen', 'data-vers="adg"')}</div>` + versionList('adg');
    },

    scrub() {
      const last = S.state && S.state.scrub_last;
      return `<h2>Scrub</h2><p class="cu-intro">Prüft die ZFS-Pools auf Lesefehler und repariert sie, wo es geht. Läuft mit, wenn er fällig ist.</p>`
        + row('Scrub', sw('scrub.enabled'))
        + row('Pools', `<div class="cu-seg">${(S.pools || []).map((p) => `<button type="button" data-pool="${esc(p)}" aria-pressed="${C.scrub.pools.includes(p)}">${esc(p)}</button>`).join('') || '<i>Keine ZFS-Pools gefunden</i>'}</div>`)
        + row('Abstand', `<select data-b="scrub.months" data-n>${[1, 2, 3, 4, 6, 12].map((m) => `<option value="${m}"${+C.scrub.months === m ? ' selected' : ''}>${m === 1 ? 'Jeden Monat' : 'Alle ' + m + ' Monate'}</option>`).join('')}</select>`)
        + row('Erst abschalten, wenn fertig', sw('scrub.wait'), 'Ein Scrub großer Pools dauert Stunden – der Server wartet damit und meldet das Ergebnis.')
        + row('Letzter Scrub', last ? esc(last) : 'noch nie')
        + `<div class="cu-btns">${btn('Jetzt prüfen', 'data-run="scrub"')}</div>`;
    },

    meld() {
      const n = C.notify, h = { unraid: 'Nutzt den Dienst, den du in Unraid unter Einstellungen › Benachrichtigungen eingerichtet hast – Telegram, E-Mail, Pushover und andere.', tg: 'Custodia schickt selbst über einen eigenen Telegram-Bot.', both: 'Über Unraid und zusätzlich über den Telegram-Bot von Custodia.', off: 'Keine Meldungen – das Protokoll gibt es trotzdem.' }[n.via];
      let x = `<h2>Meldungen</h2><p class="cu-intro">Wohin Custodia Bescheid gibt.</p>`
        + row('Melden über', seg('notify.via', [['unraid', 'Unraid'], ['tg', 'Telegram (Custodia)'], ['both', 'Beide'], ['off', 'Aus']]), h);
      if (n.via === 'tg' || n.via === 'both') x += row('Bot-Token', txt('notify.tg_token', 'vom @BotFather', 'password')) + row('Chat-ID', txt('notify.tg_chat', 'z. B. 123456789'), 'Die Chat-ID bekommst du z. B. vom Bot @userinfobot.')
        + row('', btn('Testnachricht senden', 'data-tgtest', 'cu-s'));
      if (n.via !== 'off') x += row('Wann', seg('notify.when', [['both', 'Start und Ende'], ['end', 'Nur am Ende'], ['errors', 'Nur bei Fehlern']]));
      return x;
    },

    schutz() {
      return `<h2>Herunterfahren-Schutz</h2><p class="cu-intro">Für Server, die beim Herunterfahren hängen bleiben.</p>`
        + `<div class="cu-info"><b>Was das macht:</b> Wenn das Array gestoppt wird (auch beim Herunterfahren), schaltet Custodia die tiefen Stromsparzustände der CPU ab und weckt schlafende Festplatten nacheinander, Controller für Controller, statt alle auf einmal. Manche Mainboards frieren sonst beim Herunterfahren ein – vor allem, wenn die Platten im Tiefschlaf sind und nichts per USB angesteckt ist. Wenn dein Server sauber herunterfährt, brauchst du das nicht. Nach einem Neustart gelten die normalen Stromsparzustände wieder.</div>`
        + row('Schutz aktiv', sw('guard.enabled')) + (C.guard.enabled ? row('Pause zwischen Controllern', num('guard.pause', 'Sekunden')) : '') + row('Erkannte Controller', btn('Anzeigen', 'data-guardtest', 'cu-s'), 'Zeigt, welche Platten an welchem Controller hängen – so werden sie beim Herunterfahren nacheinander geweckt.');
    },

    log() {
      const lr = S.state && S.state.last_run;
      return `<h2>Protokoll</h2>` + (lr ? `<p class="cu-intro">Letzter Gesamtlauf: ${esc(new Date(lr.time).toLocaleString('de-DE'))} – ${lr.ok ? 'ohne Fehler' : 'mit Fehlern'}</p>` : '')
        + `<div class="cu-log" id="cu-log">${fmtLog(S.log)}</div><div class="cu-btns">${btn('Aktualisieren', 'data-logref')}${btn('Kopieren', 'data-logcopy')}</div>`;
    }
  };

  function fmtLog(t) {
    return esc(t || 'Noch keine Einträge.').replace(/^(.*\[(ok|error|warn)\].*)$/gm, (m, l, k) => `<span class="${k}">${l}</span>`);
  }

  function versionList(kind) {
    const v = versions[kind]; if (!v) return '';
    if (!v.length) return '<p class="cu-intro" style="margin-top:8px">Keine gespeicherten Stände auf diesem Server gefunden.</p>';
    const hint = { opn: 'Herunterladen und in der OPNsense unter System › Konfiguration › Sicherungen einspielen.', adg: '„Zurückspielen“ legt die Datei per SSH zurück (die alte bleibt als .vor-custodia) und startet AdGuard neu.', self: 'Herunterladen und bei Bedarf auf einen neuen Boot-Stick auspacken.' }[kind];
    return `<p class="cu-intro" style="margin-top:10px">${hint}</p><div class="cu-files">${v.map((f) => `<div><span>${esc(f.name)}</span><span class="cu-sub" style="color:var(--mut)">${esc(f.time)} · ${Math.max(1, Math.round(f.size / 1024))} KB</span>`
      + `<a class="cu-b cu-s" href="${API}?action=download&kind=${kind}&name=${encodeURIComponent(f.name)}">Herunterladen</a>`
      + (kind === 'adg' ? btn('Zurückspielen', `data-adgrest="${esc(f.name)}"`, 'cu-s') : '') + `</div>`).join('')}</div>`;
  }

  function restoreBox(j) {
    const snaps = snapCache[j.id] || [];
    const local = (j.dst.conn || 'local') === 'local';
    if (!local) return `<div class="cu-info" style="margin-top:12px">Wiederherstellen geht hier nur, wenn die Sicherung auf diesem Server liegt. Liegt sie auf einem anderen Server, dort mit Custodia oder von Hand zurückholen.</div>`;
    return `<div class="cu-card" style="margin-top:12px;border-color:rgba(255,138,61,.6)"><div class="cu-bd" style="padding-top:10px"><h2 style="font-size:1.15em">Wiederherstellen: ${esc(j.name)}</h2>`
      + row('Stand', `<select id="cu-r-snap"><option value="latest">Neuester (Stand der letzten Sicherung)</option>${snaps.map((s) => `<option value="${esc(s)}">${esc(s.split('@')[1].replace(/^custodia-[a-z0-9]+-/i, 'Snapshot ').replace('_', ' '))}</option>`).join('')}</select>`)
      + row('Nur diesen Unterordner / diese Datei', `<input type="text" id="cu-r-sub" placeholder="leer = alles, z. B. plex/Preferences.xml">`, 'Pfad relativ zum Ziel des Auftrags.')
      + row('Wohin', `<div class="cu-seg"><button type="button" data-rto="original" aria-pressed="${rest.to === 'original'}">An den ursprünglichen Ort</button><button type="button" data-rto="other" aria-pressed="${rest.to !== 'original'}">In einen anderen Ordner</button></div>`
        + (rest.to !== 'original' ? `<input type="text" id="cu-r-to" style="margin-top:8px" placeholder="/mnt/user/wiederhergestellt">` : ''), '„Anderer Ordner“ (auf diesem Server) ist am sichersten: nichts wird überschrieben, du vergleichst in Ruhe.')
      + row('Vorhandene Dateien', `<div class="cu-seg"><button type="button" data-rov="0" aria-pressed="${!rest.ov}">Nur Fehlendes ergänzen</button><button type="button" data-rov="1" aria-pressed="${!!rest.ov}">Überschreiben</button></div>`)
      + `<div class="cu-info" style="margin-top:10px">Erst den <b>Testlauf</b> machen: Er schreibt ins Protokoll, welche Dateien zurückkommen würden. ${j.stop_containers ? 'Laufende Container werden beim echten Zurückspielen angehalten und danach wieder gestartet.' : ''}</div>`
      + `<div class="cu-btns">${btn('Testlauf', 'data-rgo="1"')}${btn('Wiederherstellen', 'data-rgo="0"', 'cu-p')}${btn('Abbrechen', 'data-rest=""')}</div></div></div>`;
  }

  /* ---------- Zeichnen ---------- */
  function draw() {
    $id('cu-tabs').innerHTML = TABS.map(([k, t]) => `<button type="button" role="tab" data-tab="${k}" aria-selected="${tab === k}">${t}</button>`).join('');
    $id('cu-pane').innerHTML = P[tab]();
    $id('cu-dirty').textContent = dirty ? 'Ungespeicherte Änderungen' : '';
    const lg = $id('cu-log'); if (lg) lg.scrollTop = lg.scrollHeight;
  }
  function status() {
    const lr = S.state && S.state.last_run;
    $id('cu-status').innerHTML = `<span class="cu-dot ${S.running ? 'run' : ''}"></span> ${S.running ? 'Läuft gerade …' : 'Bereit'}`
      + (lr ? ` · letzter Lauf ${esc(new Date(lr.time).toLocaleString('de-DE', { dateStyle: 'short', timeStyle: 'short' }))} ${lr.ok ? '✓' : '– mit Fehlern'}` : '');
  }
  async function load() {
    const r = await api('get'); if (!r || !r.cfg) { $id('cu-status').textContent = 'Fehler beim Laden'; return; }
    if (!dirty) C = r.cfg; S = r; status(); draw();
  }
  const markDirty = () => { dirty = true; $id('cu-dirty').textContent = 'Ungespeicherte Änderungen'; };
  async function save(quiet) {
    const r = await api('save', { cfg: JSON.stringify(C) });
    if (!quiet || !r.ok) toast(r.msg);
    if (r.ok) { dirty = false; await load(); }
    return r.ok;
  }
  async function needSaved() { return dirty ? await save(true) : true; }

  /* ---------- Eingaben ---------- */
  document.addEventListener('change', (e) => {
    const t = e.target; if (!t.closest('#cu')) return;
    if (t.dataset.b) {
      let v = t.type === 'checkbox' ? t.checked : t.value;
      if ('n' in t.dataset || t.type === 'number') v = Number(v) || 0;
      set(t.dataset.b, v); markDirty();
      if (t.type === 'checkbox' || t.tagName === 'SELECT') draw();
    }
    if (t.id === 'cu-impfile' && t.files[0]) {
      t.files[0].text().then(async (txt) => {
        let n; try { n = JSON.parse(txt); } catch (err) { toast('Datei ist kein gültiges JSON'); return; }
        if (!confirm(`Einstellungen aus der Datei übernehmen?\n${(n.jobs || []).length} Aufträge, ${(n.conns || []).length} Verbindungen.\nDie aktuellen Einstellungen werden ersetzt.`)) return;
        const r = await api('import', { json: txt }); toast(r.msg); dirty = false; load();
      });
      t.value = '';
    }
  });

  document.addEventListener('click', async (e) => {
    const b = e.target.closest('#cu button, #cu [data-open]'); if (!b) return;
    const d = b.dataset;
    if (b.closest('.cu-r') && b !== b.closest('[data-open]')) e.stopPropagation();
    if (d.tab) { tab = d.tab; try { localStorage.setItem('custodia-tab', tab); } catch (err) {} rest = null; versions = {}; draw(); return; }
    if (d.seg) { set(d.seg, d.v); markDirty(); draw(); return; }
    if (d.day) { const n = +d.day, a = C.wake_days; const i = a.indexOf(n); i < 0 ? a.push(n) : a.splice(i, 1); a.sort(); markDirty(); draw(); return; }
    if (d.pool) { const a = C.scrub.pools, i = a.indexOf(d.pool); i < 0 ? a.push(d.pool) : a.splice(i, 1); markDirty(); draw(); return; }
    if (d.open && !e.target.closest('button')) { open[d.open] = !open[d.open]; draw(); return; }
    if ('addc' in d) { const id = uid('c'); C.conns.push({ id, name: '', host: '', port: 22, user: 'root', kind: 'unraid' }); open[id] = true; markDirty(); draw(); return; }
    if (d.delc !== undefined) { const c = C.conns[+d.delc]; if (confirm(`Verbindung „${c.name || c.host}“ entfernen?`)) { C.conns.splice(+d.delc, 1); markDirty(); draw(); } return; }
    if ('addj' in d) { const id = uid('j'); C.jobs.push({ id, name: '', enabled: true, src: { conn: 'local', path: '' }, dst: { conn: 'local', path: '' }, delete: false, snaps: 10, excludes: '.DS_Store, ._*', stop_containers: false, cron: '' }); open[id] = true; markDirty(); draw(); return; }
    if (d.delj !== undefined) { const j = C.jobs[+d.delj]; if (confirm(`Auftrag „${j.name || 'ohne Namen'}“ entfernen? Die gesicherten Dateien bleiben erhalten.`)) { C.jobs.splice(+d.delj, 1); markDirty(); draw(); } return; }
    if ('addz' in d) { C.self.targets.push({ conn: 'local', path: '', keep: 3 }); markDirty(); draw(); return; }
    if (d.delz !== undefined) { C.self.targets.splice(+d.delz, 1); markDirty(); draw(); return; }
    if (b.id === 'cu-save') { save(); return; }

    if (d.run) { if (!(await needSaved())) return; const r = await api('run', { what: d.run }); toast(r.msg); setTimeout(load, 1500); return; }
    if (d.runjob || d.dry) { if (!(await needSaved())) return; const r = await api('run', { what: 'job', id: d.runjob || d.dry, dry: d.dry ? 1 : '' }); toast(r.msg); setTimeout(load, 1500); return; }
    if (d.test) { if (!(await needSaved())) return; toast('Teste …'); const r = await api('test-conn', { id: d.test }); toast(r.msg); return; }
    if (d.copykey) { if (!(await needSaved())) return; const pw = $id('cu-pw-' + d.copykey); if (!pw.value) { toast('Bitte Passwort eingeben'); return; } toast('Trage ein …'); const r = await api('copy-key', { id: d.copykey, pw: pw.value }); pw.value = ''; toast(r.msg); return; }
    if (d.wake) { if (!(await needSaved())) return; const r = await api('wake', { id: d.wake }); toast(r.msg); return; }
    if ('keygen' in d) { if (S.pubkey && !confirm('Neuen Schlüssel erzeugen? Der alte funktioniert danach nicht mehr – du musst den neuen auf allen Servern eintragen.')) return; const r = await api('keygen'); toast(r.msg); load(); return; }
    if ('keyimp' in d) { $id('cu-keyimp').hidden = !$id('cu-keyimp').hidden; return; }
    if ('keysave' in d) { const r = await api('key-import', { key: $id('cu-keytxt').value }); toast(r.msg); if (r.ok) load(); return; }
    if ('copypub' in d) { try { await navigator.clipboard.writeText(S.pubkey); toast('Öffentlicher Schlüssel kopiert'); } catch (err) { toast('Kopieren nicht möglich – bitte markieren und kopieren'); } return; }
    if ('tgtest' in d) { const r = await api('tg-test', { token: C.notify.tg_token, chat: C.notify.tg_chat }); toast(r.msg); return; }
    if ('opntest' in d) { if (!(await needSaved())) return; const r = await api('opn-test'); toast(r.msg); return; }
    if ('adgtest' in d) { if (!(await needSaved())) return; const r = await api('adg-test'); toast(r.msg); return; }
    if (d.vers) { const r = await api('versions', { kind: d.vers }); versions[d.vers] = r.files || []; draw(); return; }
    if (d.adgrest) { if (!confirm(`AdGuard-Einstellungen aus „${d.adgrest}“ zurückspielen? AdGuard wird dabei neu gestartet.`)) return; const r = await api('adg-restore', { name: d.adgrest }); toast(r.msg); return; }
    if (d.rest !== undefined) {
      if (!d.rest) { rest = null; draw(); return; }
      rest = { id: d.rest, to: 'other', ov: false };
      const r = await api('snaps', { id: d.rest }); snapCache[d.rest] = r.snaps || []; draw(); return;
    }
    if (d.rto) { rest.to = d.rto === 'original' ? 'original' : 'other'; draw(); return; }
    if (d.rov) { rest.ov = d.rov === '1'; draw(); return; }
    if (d.rgo !== undefined) {
      const dry = d.rgo === '1', to = rest.to === 'original' ? 'original' : ($id('cu-r-to') || {}).value || '';
      if (rest.to !== 'original' && !to) { toast('Bitte Zielordner angeben'); return; }
      if (!dry && !confirm(rest.to === 'original' ? (rest.ov ? 'Wirklich an den ursprünglichen Ort zurückspielen und vorhandene Dateien ÜBERSCHREIBEN?' : 'Wirklich an den ursprünglichen Ort zurückspielen (nur fehlende Dateien)?') : `Nach ${to} wiederherstellen?`)) return;
      const r = await api('restore', { id: rest.id, snap: $id('cu-r-snap').value, sub: $id('cu-r-sub').value, to, overwrite: rest.ov ? 1 : '', dry: dry ? 1 : '' });
      toast(r.msg); return;
    }
    if (d.exs) { document.querySelectorAll('[data-exs]').forEach((x) => x.setAttribute('aria-pressed', x === b)); return; }
    if ('export' in d) {
      const secrets = document.querySelector('[data-exs="1"]').getAttribute('aria-pressed') === 'true';
      const r = await api('export', { secrets: secrets ? 1 : '' });
      const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([r.json], { type: 'application/json' })); a.download = r.name; document.body.appendChild(a); a.click(); a.remove(); return;
    }
    if ('import' in d) { $id('cu-impfile').click(); return; }
    if ('guardtest' in d) { const r = await api('guard-test'); toast(r.msg); return; }
    if ('logref' in d) { load(); return; }
    if ('logcopy' in d) { try { await navigator.clipboard.writeText(S.log || ''); toast('Protokoll kopiert'); } catch (err) { toast('Kopieren nicht möglich'); } return; }
  });

  window.addEventListener('beforeunload', (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
  setInterval(async () => { const r = await api('log'); if (!r.ok) return; S.running = r.running; S.state = r.state; S.log = r.log; status(); if (tab === 'log') { const lg = $id('cu-log'); if (lg) { lg.innerHTML = fmtLog(r.log); lg.scrollTop = lg.scrollHeight; } } }, 5000);
  load();
})();
