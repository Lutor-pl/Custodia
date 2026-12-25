<?php
/*
 * Custodia – Schnittstelle für die Einstellungsseite und die Dashboard-Kachel
 * Entwickler: Lutor (github.com/Lutor-pl)
 * © 2026 Lutor
 */
require_once __DIR__ . '/lib.php';

const CU_MASK = '••••••••';
$php = '/usr/bin/php ' . CU_PLUGIN . '/scripts/custodia.php';
$a = $_REQUEST['action'] ?? '';

function out($d) { header('Content-Type: application/json'); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function bg(string $cmd) { exec("nohup $cmd >/dev/null 2>&1 &"); }
function mask(array $c): array {
  foreach ([['opn', 'secret'], ['opn', 'key'], ['notify', 'tg_token']] as [$g, $k]) if (!empty($c[$g][$k])) $c[$g][$k] = CU_MASK;
  return $c;
}
function unmask(array $new, array $old): array {
  foreach ([['opn', 'secret'], ['opn', 'key'], ['notify', 'tg_token']] as [$g, $k]) if (($new[$g][$k] ?? '') === CU_MASK) $new[$g][$k] = $old[$g][$k] ?? '';
  return $new;
}
function list_dir_files(string $dir, string $glob): array {
  $f = glob(rtrim($dir, '/') . "/$glob") ?: []; rsort($f);
  return array_map(fn($p) => ['name' => basename($p), 'size' => filesize($p), 'time' => date('d.m.Y H:i', filemtime($p))], $f);
}

switch ($a) {
  case 'get':
    $c = cu_cfg();
    exec("zpool list -H -o name 2>/dev/null", $pools);
    $log = @file(CU_LOG) ?: [];
    out(['cfg' => mask($c), 'state' => cu_state(), 'pools' => $pools, 'mac' => cu_mac(),
      'pubkey' => trim(@file_get_contents(CU_KEY_SRC . '.pub') ?: ''), 'running' => is_file(CU_RUN . '/running'),
      'stay_once' => cu_stay_once(), 'log' => implode('', array_slice($log, -300)), 'host' => gethostname(),
      'rtc' => is_writable('/sys/class/rtc/rtc0/wakealarm'), 'next_wake' => ($t = cu_next_wake($c)) ? date('d.m.Y H:i', $t) : '']);

  case 'save':
    $new = json_decode($_POST['cfg'] ?? '', true);
    if (!is_array($new)) out(['ok' => false, 'msg' => 'Ungültige Daten']);
    $new = cu_merge(cu_defaults(), unmask($new, cu_cfg()));
    $ok = cu_save_cfg($new); cu_write_cron($new);
    out(['ok' => $ok, 'msg' => $ok ? 'Gespeichert' : 'Speichern fehlgeschlagen']);

  case 'run':
    $w = $_POST['what'] ?? ''; $id = $_POST['id'] ?? ''; $dry = !empty($_POST['dry']) ? ' --dry' : '';
    if (is_file(CU_RUN . '/running')) out(['ok' => false, 'msg' => 'Es läuft schon eine Aufgabe']);
    $map = ['all' => 'run-all', 'self' => 'self', 'opn' => 'opn', 'adg' => 'adg', 'scrub' => 'scrub'];
    if ($w === 'job') bg("$php run-job " . escapeshellarg($id) . $dry);
    elseif (isset($map[$w])) bg("$php {$map[$w]}");
    else out(['ok' => false, 'msg' => 'Unbekannte Aufgabe']);
    out(['ok' => true, 'msg' => $dry ? 'Testlauf gestartet – Ergebnis im Protokoll' : 'Gestartet – Fortschritt im Protokoll']);

  case 'restore':
    if (is_file(CU_RUN . '/running')) out(['ok' => false, 'msg' => 'Es läuft schon eine Aufgabe']);
    $cmd = "$php restore " . escapeshellarg($_POST['id'] ?? '') . ' --snap ' . escapeshellarg($_POST['snap'] ?? 'latest')
      . ' --sub ' . escapeshellarg($_POST['sub'] ?? '') . ' --to ' . escapeshellarg(($_POST['to'] ?? '') ?: 'original')
      . ' --overwrite ' . (!empty($_POST['overwrite']) ? '1' : '0') . (!empty($_POST['dry']) ? ' --dry' : '');
    bg($cmd);
    out(['ok' => true, 'msg' => !empty($_POST['dry']) ? 'Testlauf gestartet – Ergebnis im Protokoll' : 'Wiederherstellen gestartet']);

  case 'snaps':
    $c = cu_cfg(); $j = cu_find($c['jobs'], $_POST['id'] ?? '');
    $list = [];
    if ($j && ($ds = cu_zfs_dataset(rtrim($j['dst']['path'], '/')))) {
      $pre = 'custodia-' . preg_replace('/[^a-z0-9]/i', '', $j['id']) . '-';
      $list = array_reverse(cu_zfs_snaps($ds, $pre));
    }
    out(['ok' => true, 'snaps' => $list]);

  case 'test-conn':
    cu_prepare_key();
    $x = cu_find(cu_cfg()['conns'], $_POST['id'] ?? '');
    if (!$x) out(['ok' => false, 'msg' => 'Erst speichern, dann testen']);
    $rc = cu_exec_on($x, 'command -v rsync >/dev/null && echo ok', $o);
    $ok = $rc === 0 && in_array('ok', $o);
    out(['ok' => $ok, 'msg' => $ok ? "Verbindung zu {$x['name']} klappt" : ($rc === 0 ? 'Anmeldung klappt, aber rsync fehlt dort' : 'Anmeldung fehlgeschlagen: ' . implode(' ', array_slice($o, -1)))]);

  case 'keygen':
    @mkdir(dirname(CU_KEY_SRC), 0700, true);
    @unlink(CU_KEY_SRC); @unlink(CU_KEY_SRC . '.pub');
    exec('ssh-keygen -q -t ed25519 -N "" -C ' . escapeshellarg('custodia@' . gethostname()) . ' -f ' . escapeshellarg(CU_KEY_SRC) . ' 2>&1', $o, $rc);
    out(['ok' => $rc === 0, 'msg' => $rc === 0 ? 'Neues Schlüsselpaar erzeugt' : 'Fehler beim Erzeugen', 'pubkey' => trim(@file_get_contents(CU_KEY_SRC . '.pub') ?: '')]);

  case 'key-import':
    $k = trim($_POST['key'] ?? '') . "\n";
    if (!str_contains($k, 'PRIVATE KEY')) out(['ok' => false, 'msg' => 'Das ist kein privater Schlüssel']);
    @mkdir(dirname(CU_KEY_SRC), 0700, true);
    file_put_contents(CU_KEY_SRC, $k); chmod(CU_KEY_SRC, 0600);
    cu_prepare_key();
    exec('ssh-keygen -y -f ' . CU_KEY . ' 2>/dev/null', $pub, $rc);
    if ($rc !== 0) { @unlink(CU_KEY_SRC); out(['ok' => false, 'msg' => 'Schlüssel unlesbar (mit Passwort geschützte Schlüssel gehen nicht)']); }
    file_put_contents(CU_KEY_SRC . '.pub', $pub[0] . "\n");
    out(['ok' => true, 'msg' => 'Schlüssel übernommen', 'pubkey' => $pub[0]]);

  case 'copy-key':
    /* Schlüssel per Passwort eintragen – das Passwort wird nur für diesen einen Aufruf benutzt und nicht gespeichert */
    $x = cu_find(cu_cfg()['conns'], $_POST['id'] ?? ''); $pw = $_POST['pw'] ?? '';
    $pub = trim(@file_get_contents(CU_KEY_SRC . '.pub') ?: '');
    if (!$x || !$pub) out(['ok' => false, 'msg' => 'Erst Server speichern und Schlüssel erzeugen']);
    $ask = CU_RUN . '/askpass.sh'; @mkdir(CU_RUN, 0700, true);
    file_put_contents($ask, "#!/bin/sh\nprintf '%s' \"\$CU_PW\"\n"); chmod($ask, 0700);
    $remote = 'umask 077; mkdir -p ~/.ssh; grep -qxF ' . escapeshellarg($pub) . ' ~/.ssh/authorized_keys 2>/dev/null || echo ' . escapeshellarg($pub) . ' >> ~/.ssh/authorized_keys;'
      . ' if [ -d /boot/config/ssh ]; then mkdir -p /boot/config/ssh/root; grep -qxF ' . escapeshellarg($pub) . ' /boot/config/ssh/root/authorized_keys 2>/dev/null || echo ' . escapeshellarg($pub) . ' >> /boot/config/ssh/root/authorized_keys; fi; echo ok';
    $cmd = 'setsid -w ssh -p ' . intval($x['port'] ?: 22) . ' -o StrictHostKeyChecking=accept-new -o UserKnownHostsFile=' . CU_CFG_DIR . '/ssh/known_hosts'
      . ' -o PubkeyAuthentication=no -o PreferredAuthentications=password,keyboard-interactive -o NumberOfPasswordPrompts=1 -o ConnectTimeout=10 '
      . escapeshellarg(cu_target($x)) . ' ' . escapeshellarg($remote);
    $env = ['CU_PW' => $pw, 'SSH_ASKPASS' => $ask, 'SSH_ASKPASS_REQUIRE' => 'force', 'DISPLAY' => ':0', 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
    $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $o = stream_get_contents($pipes[1]); $e = stream_get_contents($pipes[2]); $rc = proc_close($p);
    @unlink($ask); $pw = ''; unset($_POST['pw']);
    $ok = $rc === 0 && str_contains($o, 'ok');
    out(['ok' => $ok, 'msg' => $ok ? "Schlüssel bei {$x['name']} eingetragen" : 'Eintragen fehlgeschlagen – Schlüssel bitte von Hand kopieren. ' . trim(substr($e, -160))]);

  case 'tg-test':
    $c = cu_cfg(); $tok = $_POST['token'] ?? ''; if ($tok === CU_MASK || $tok === '') $tok = $c['notify']['tg_token'];
    $ok = cu_telegram($tok, $_POST['chat'] ?? $c['notify']['tg_chat'], 'Custodia auf ' . gethostname() . ': Testnachricht ✓');
    out(['ok' => $ok, 'msg' => $ok ? 'Testnachricht gesendet' : 'Senden fehlgeschlagen – Token und Chat-ID prüfen']);

  case 'opn-test':
    $o = cu_cfg()['opn'];
    $ch = curl_init(rtrim($o['url'], '/') . '/api/core/firmware/status');
    curl_setopt_array($ch, [CURLOPT_USERPWD => $o['key'] . ':' . $o['secret'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_NOBODY => false]);
    curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    out(['ok' => in_array($code, [200, 403]), 'msg' => $code === 200 || $code === 403 ? 'OPNsense erreichbar, Anmeldung klappt' : ($code === 401 ? 'API-Schlüssel oder Geheimnis falsch' : "OPNsense nicht erreichbar (HTTP $code)")]);

  case 'adg-test':
    cu_prepare_key(); $c = cu_cfg(); $x = cu_conn($c, $c['adg']['conn']);
    if (!$x) out(['ok' => false, 'msg' => 'Erst Verbindung wählen und speichern']);
    $rc = cu_exec_on($x, 'test -r ' . escapeshellarg($c['adg']['path']) . ' && echo ok', $o);
    out(['ok' => $rc === 0, 'msg' => $rc === 0 ? 'Datei gefunden, Verbindung klappt' : 'Datei nicht gefunden oder keine Anmeldung']);

  case 'versions':   /* gespeicherte Stände von OPNsense, AdGuard und Selbstsicherung (lokale Ziele) */
    $c = cu_cfg(); $k = $_POST['kind'] ?? '';
    if ($k === 'opn') out(['ok' => true, 'files' => list_dir_files($c['opn']['dst'], 'config-*.xml')]);
    if ($k === 'adg') out(['ok' => true, 'files' => list_dir_files($c['adg']['dst'], 'AdGuardHome-*.yaml')]);
    if ($k === 'self') { $f = []; foreach ($c['self']['targets'] as $t) if (($t['conn'] ?? 'local') === 'local' && $t['path']) $f = array_merge($f, array_map(fn($x) => $x + ['dir' => $t['path']], list_dir_files($t['path'], '*-boot_*.tar.gz'))); out(['ok' => true, 'files' => $f]); }
    out(['ok' => false]);

  case 'download':
    $c = cu_cfg(); $k = $_GET['kind'] ?? ''; $n = basename($_GET['name'] ?? '');
    $dir = $k === 'opn' ? $c['opn']['dst'] : ($k === 'adg' ? $c['adg']['dst'] : '');
    if ($k === 'self') foreach ($c['self']['targets'] as $t) if (($t['conn'] ?? 'local') === 'local' && is_file(rtrim($t['path'], '/') . "/$n")) $dir = $t['path'];
    $f = rtrim($dir, '/') . "/$n";
    if (!$dir || !preg_match('/^(config-|AdGuardHome-|[\w.-]+-boot_)[\w.-]+$/', $n) || !is_file($f)) { http_response_code(404); exit('Nicht gefunden'); }
    header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="' . $n . '"'); header('Content-Length: ' . filesize($f));
    readfile($f); exit;

  case 'adg-restore':
    cu_prepare_key(); $c = cu_cfg(); $x = cu_conn($c, $c['adg']['conn']); $n = basename($_POST['name'] ?? '');
    $f = rtrim($c['adg']['dst'], '/') . "/$n";
    if (!$x || !is_file($f) || !str_starts_with($n, 'AdGuardHome-')) out(['ok' => false, 'msg' => 'Stand nicht gefunden']);
    $p = escapeshellarg($c['adg']['path']);
    exec('ssh ' . cu_ssh_opts($x) . ' ' . escapeshellarg(cu_target($x)) . ' ' . escapeshellarg("cp $p $p.vor-custodia 2>/dev/null; cat > $p && (service adguardhome restart >/dev/null 2>&1 || configctl adguardhome restart >/dev/null 2>&1 || true) && echo ok") . ' < ' . escapeshellarg($f) . ' 2>&1', $o, $rc);
    cu_log("AdGuard wiederhergestellt aus $n", $rc === 0 ? 'ok' : 'error');
    out(['ok' => $rc === 0, 'msg' => $rc === 0 ? 'AdGuard-Einstellungen zurückgespielt (alte Datei als .vor-custodia aufgehoben)' : 'Zurückspielen fehlgeschlagen']);

  case 'export':
    $c = cu_cfg(); if (empty($_POST['secrets'])) $c = cu_strip_secrets($c);
    $c['_custodia_export'] = date('c');
    out(['ok' => true, 'json' => json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'name' => 'custodia-einstellungen_' . date('Y-m-d') . '.json']);

  case 'import':
    $n = json_decode($_POST['json'] ?? '', true);
    if (!is_array($n) || !isset($n['jobs'])) out(['ok' => false, 'msg' => 'Keine gültige Custodia-Datei']);
    unset($n['_custodia_export']);
    $old = cu_cfg();
    foreach ([['opn', 'key'], ['opn', 'secret'], ['notify', 'tg_token']] as [$g, $k]) if (empty($n[$g][$k])) $n[$g][$k] = $old[$g][$k] ?? '';
    $n = cu_merge(cu_defaults(), $n); cu_save_cfg($n); cu_write_cron($n);
    out(['ok' => true, 'msg' => 'Einstellungen übernommen: ' . count($n['jobs']) . ' Aufträge, ' . count($n['conns']) . ' Verbindungen']);

  case 'dash':
    $c = cu_cfg(); $d = $_POST['do'] ?? '';
    @mkdir(CU_RUN, 0700, true);
    if ($d === 'once') touch(CU_RUN . '/stay-once');
    if ($d === 'off') { @unlink(CU_RUN . '/stay-once'); }
    if ($d === 'always') $c['stay_always'] = true;
    if ($d === 'auto') { $c['stay_always'] = false; @unlink(CU_RUN . '/stay-once'); }
    if ($d === 'minutes') $c['idle_min'] = max(1, min(240, intval($_POST['v'] ?? 5)));
    cu_save_cfg($c);
    /* War das Abschalten aufgeschoben und steht jetzt wieder auf Abschalten: Warten auf Ruhe neu starten */
    $resumed = false;
    if (in_array($d, ['off', 'auto'], true) && $c['shutdown'] && !$c['stay_always'] && !cu_stay_once()
        && is_file(CU_RUN . '/shutdown-pending') && !is_file(CU_RUN . '/running')
        && !(is_file(CU_RUN . '/shutdown-waiting') && time() - filemtime(CU_RUN . '/shutdown-waiting') < 120)) {
      bg('/usr/bin/php ' . CU_PLUGIN . '/scripts/custodia.php shutdown-check'); $resumed = true;
    }
    out(['ok' => true, 'stay_always' => $c['stay_always'], 'stay_once' => cu_stay_once(), 'idle_min' => $c['idle_min'], 'resumed' => $resumed]);

  case 'wake':
    $x = cu_find(cu_cfg()['conns'], $_POST['id'] ?? '');
    if (!$x || empty($x['wol_mac'])) out(['ok' => false, 'msg' => 'Keine MAC-Adresse eingetragen']);
    $ok = cu_send_wol($x['wol_mac']); cu_log("Wecke {$x['name']} per Wake-on-LAN: " . ($ok ? 'gesendet' : 'FEHLER'));
    out(['ok' => $ok, 'msg' => $ok ? "Aufwach-Paket an {$x['name']} gesendet" : 'Senden fehlgeschlagen']);

  case 'guard-test':
    exec('/usr/bin/php ' . CU_PLUGIN . '/scripts/custodia.php guard-test 2>&1', $o);
    $last = @file_get_contents(CU_CFG_DIR . '/letzter-schutz.log');
    out(['ok' => true, 'msg' => ($o ? implode(' · ', $o) : 'Keine SATA-Platten gefunden') . ($last ? ' — Letztes Herunterfahren: ' . str_replace("\n", ' · ', trim($last)) : '')]);

  case 'log':
    $log = @file(CU_LOG) ?: [];
    out(['ok' => true, 'log' => implode('', array_slice($log, -300)), 'running' => is_file(CU_RUN . '/running'), 'state' => cu_state()]);

  default:
    out(['ok' => false, 'msg' => 'Unbekannte Aktion']);
}
