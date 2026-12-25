<?php
/*
 * Custodia – Ablauf der Aufgaben (Sicherungen, Selbstsicherung, OPNsense, AdGuard, Scrub, Abschalten)
 * Aufruf: php custodia.php <befehl> [argumente]
 * Entwickler: Lutor (github.com/Lutor-pl)
 * © 2026 Lutor
 */
require_once __DIR__ . '/../include/lib.php';

@mkdir(CU_RUN, 0700, true);
$args = array_slice($argv, 1);
$cmd = array_shift($args) ?? 'help';
$flag = fn(string $f) => in_array($f, $args, true);
$opt = function (string $k, $def = null) use ($args) {
  foreach ($args as $i => $a) if ($a === "--$k") return $args[$i + 1] ?? $def;
  return $def;
};

/* nur ein Lauf gleichzeitig */
function cu_lock() {
  $fp = fopen(CU_RUN . '/lock', 'c');
  if (!flock($fp, LOCK_EX | LOCK_NB)) { cu_log('Es läuft schon eine Aufgabe – übersprungen', 'warn'); exit(0); }
  file_put_contents(CU_RUN . '/running', getmypid());
  register_shutdown_function(fn() => @unlink(CU_RUN . '/running'));
  return $fp;
}

function cu_set_job_state(string $id, bool $ok, string $info): void {
  $s = cu_state();
  $s['jobs'][$id] = ['ok' => $ok, 'time' => date('c'), 'info' => $info];
  cu_save_state($s);
}

/* ---------- Sicherungs-Auftrag ---------- */
function cu_run_job(array $c, array $j, bool $dry = false): array {
  $r = cu_run_job_inner($c, $j, $dry);
  if (!$r[0] && !str_contains($r[1], 'Fehler (rsync')) { cu_log($r[1], 'error'); if (!$dry) cu_set_job_state($j['id'], false, preg_replace('/^[^:]+: /', '', $r[1])); }
  return $r;
}

function cu_run_job_inner(array $c, array $j, bool $dry = false): array {
  $name = $j['name'] ?: $j['id'];
  $src = cu_conn($c, $j['src']['conn'] ?? 'local');
  $dst = cu_conn($c, $j['dst']['conn'] ?? 'local');
  if ($src && $dst) return [false, "$name: Quelle und Ziel dürfen nicht beide auf anderen Servern liegen"];
  $sp = rtrim($j['src']['path'] ?? '', '/'); $dp = rtrim($j['dst']['path'] ?? '', '/');
  if ($sp === '' || $dp === '') return [false, "$name: Quelle oder Ziel fehlt"];
  cu_log("Auftrag „{$name}“ startet" . ($dry ? ' (Testlauf)' : ''));

  if ($src) { if (cu_exec_on($src, 'test -d ' . escapeshellarg($sp)) !== 0) return [false, "$name: Quelle nicht erreichbar oder leer"]; }
  elseif (!is_dir($sp)) return [false, "$name: Quellordner fehlt"];
  if (!$dst && !$dry) @mkdir($dp, 0777, true);
  elseif ($dst && !$dry) cu_exec_on($dst, 'mkdir -p ' . escapeshellarg($dp));

  /* Container anhalten */
  $running = '';
  if (!empty($j['stop_containers']) && !$dry) {
    cu_exec_on($src, "docker ps --format '{{.Names}}'", $o);
    $running = trim(implode(' ', array_map('escapeshellarg', array_filter($o))));
    if ($running) { cu_log("Halte Container an: " . implode(' ', $o)); cu_exec_on($src, "docker stop $running >/dev/null"); }
  }

  $o = ['-aH', '--numeric-ids', '-s', '-h', '--stats', '--partial'];
  if (!empty($j['delete'])) $o[] = '--delete';
  if ($dry) { $o[] = '-n'; $o[] = '-v'; }
  foreach (array_filter(array_map('trim', explode(',', $j['excludes'] ?? ''))) as $e) $o[] = '--exclude=' . escapeshellarg($e);
  $remote = $src ?: $dst;
  if ($remote) $o[] = '-e ' . escapeshellarg('ssh ' . cu_ssh_opts($remote));
  $cmd = 'rsync ' . implode(' ', $o) . ' ' . escapeshellarg(cu_rsync_loc($src, $sp) . '/') . ' ' . escapeshellarg(cu_rsync_loc($dst, $dp) . '/');
  exec($cmd . ' 2>&1', $out, $rc);
  foreach ($out as $l) if (preg_match('/^(Number of (regular )?files transferred|Total transferred file size|rsync error)/', $l)) cu_log("  $l");
  if ($dry) foreach (array_slice($out, 0, 200) as $l) file_put_contents(CU_LOG, "    $l\n", FILE_APPEND);

  if ($running) { cu_exec_on($src, "docker start $running >/dev/null"); cu_log('Container laufen wieder'); }

  $ok = ($rc === 0 || $rc === 24);   // 24 = Dateien während des Kopierens verschwunden
  $moved = ''; foreach ($out as $l) if (preg_match('/^Number of (regular )?files transferred: ([\d,.]+)/', $l, $m)) $moved = $m[2];

  /* Snapshot, wenn das Ziel lokal auf ZFS liegt */
  if ($ok && !$dry && !$dst && intval($j['snaps'] ?? 0) > 0 && ($ds = cu_zfs_dataset($dp))) {
    $pre = 'custodia-' . preg_replace('/[^a-z0-9]/i', '', $j['id']) . '-';
    exec('zfs snapshot ' . escapeshellarg("$ds@$pre" . date('Y-m-d_Hi')) . ' 2>&1', $so, $src2);
    if ($src2 === 0) {
      $snaps = cu_zfs_snaps($ds, $pre);
      foreach (array_slice($snaps, 0, max(0, count($snaps) - intval($j['snaps']))) as $old) exec('zfs destroy ' . escapeshellarg($old));
      cu_log("  Snapshot erstellt, " . min(count($snaps), intval($j['snaps'])) . " bleiben");
    }
  }
  $info = $ok ? ($dry ? 'Testlauf fertig' : ($moved !== '' ? "$moved Dateien übertragen" : 'fertig')) : "Fehler (rsync $rc)";
  cu_log("Auftrag „{$name}“: $info", $ok ? 'ok' : 'error');
  if (!$dry) cu_set_job_state($j['id'], $ok, $info);
  return [$ok, "$name: $info"];
}

/* ---------- Selbstsicherung ---------- */
/* Das Archiv wird direkt an jedes Ziel gestreamt – ohne Zwischenablage im Arbeitsspeicher */
function cu_run_self(array $c): array {
  $host = gethostname(); $name = "$host-boot_" . date('Y-m-d_Hi') . '.tar.gz';
  cu_log('Selbstsicherung: packe den Boot-Bereich und schicke ihn direkt an die Ziele');
  $okAll = true; $done = 0; $size = 0;
  foreach ($c['self']['targets'] as $t) {
    $conn = cu_conn($c, $t['conn'] ?? 'local'); $dir = rtrim($t['path'] ?? '', '/'); $keep = max(1, intval($t['keep'] ?? 3));
    if ($dir === '') continue;
    $f = "$dir/$name"; $pat = escapeshellarg($dir) . '/' . escapeshellarg($host) . '-boot_*.tar.gz';
    if ($conn) {
      $remote = 'mkdir -p ' . escapeshellarg($dir) . ' && cat > ' . escapeshellarg("$f.tmp") . ' && mv ' . escapeshellarg("$f.tmp") . ' ' . escapeshellarg($f) . ' && stat -c %s ' . escapeshellarg($f);
      $cmd = 'set -o pipefail; tar -czf - -C /boot . | ssh ' . cu_ssh_opts($conn) . ' ' . escapeshellarg(cu_target($conn)) . ' ' . escapeshellarg($remote);
      exec('bash -c ' . escapeshellarg($cmd) . ' 2>&1', $o2, $rc2);
      if ($rc2 === 0) { $size = (int)end($o2); cu_exec_on($conn, "ls -1t $pat | tail -n +" . ($keep + 1) . ' | xargs -r rm -f'); }
      else cu_exec_on($conn, 'rm -f ' . escapeshellarg("$f.tmp"));
    } else {
      @mkdir($dir, 0777, true);
      exec('tar -czf ' . escapeshellarg("$f.tmp") . ' -C /boot . 2>&1', $o2, $rc2);
      if ($rc2 === 0 && rename("$f.tmp", $f)) { $size = filesize($f); exec("ls -1t $pat | tail -n +" . ($keep + 1) . ' | xargs -r rm -f'); }
      else { $rc2 = 1; @unlink("$f.tmp"); }
    }
    $o2 = [];
    $where = ($conn ? $conn['name'] . ':' : '') . $dir;
    cu_log("  → $where: " . ($rc2 === 0 ? 'gespeichert' : 'FEHLER'), $rc2 === 0 ? 'ok' : 'error');
    $rc2 === 0 ? $done++ : $okAll = false;
  }
  if (!$done && $okAll) { cu_set_job_state('self', false, 'kein Ziel eingetragen'); return [false, 'Selbstsicherung: kein Ziel eingetragen']; }
  $info = "$done Ziel(e), " . number_format($size / 1048576, 1, ',', '') . ' MB';
  cu_set_job_state('self', $okAll, $info);
  return [$okAll, "Selbstsicherung: $info"];
}

/* gemeinsam für OPNsense und AdGuard: neuen Stand nur speichern, wenn er sich geändert hat */
function cu_keep_version(string $tmp, string $dir, string $prefix, string $ext, int $keep): string {
  @mkdir($dir, 0777, true);
  $files = glob("$dir/$prefix-*.$ext") ?: []; rsort($files);
  if ($files && md5_file($files[0]) === md5_file($tmp)) { @unlink($tmp); return 'unverändert'; }
  rename($tmp, "$dir/$prefix-" . date('Y-m-d_Hi') . ".$ext");
  $files = glob("$dir/$prefix-*.$ext") ?: []; rsort($files);
  foreach (array_slice($files, $keep) as $old) @unlink($old);
  return 'neuer Stand gespeichert';
}

function cu_run_opn(array $c): array {
  $r = cu_run_opn_inner($c);
  if (!$r[0]) { cu_log($r[1], 'error'); cu_set_job_state('opn', false, preg_replace('/^[^:]+: /', '', $r[1])); }
  return $r;
}

function cu_run_opn_inner(array $c): array {
  $o = $c['opn'];
  if (!$o['url'] || !$o['key'] || !$o['secret'] || !$o['dst']) return [false, 'OPNsense: Angaben unvollständig'];
  $tmp = CU_RUN . '/opn.xml';
  $ch = curl_init(rtrim($o['url'], '/') . '/api/core/backup/download/this');
  $fp = fopen($tmp, 'w');
  curl_setopt_array($ch, [CURLOPT_USERPWD => $o['key'] . ':' . $o['secret'], CURLOPT_FILE => $fp, CURLOPT_TIMEOUT => 60,
    CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0]);
  curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); fclose($fp);
  if ($code !== 200 || !str_contains((string)@file_get_contents($tmp, false, null, 0, 400), '<opnsense')) { @unlink($tmp); return [false, "OPNsense: Abruf fehlgeschlagen (HTTP $code)"]; }
  $r = cu_keep_version($tmp, rtrim($o['dst'], '/'), 'config', 'xml', max(1, intval($o['keep'])));
  cu_log("OPNsense: $r", 'ok'); cu_set_job_state('opn', true, $r);
  return [true, "OPNsense: $r"];
}

function cu_run_adg(array $c): array {
  $r = cu_run_adg_inner($c);
  if (!$r[0]) { cu_log($r[1], 'error'); cu_set_job_state('adg', false, preg_replace('/^[^:]+: /', '', $r[1])); }
  return $r;
}

function cu_run_adg_inner(array $c): array {
  $a = $c['adg']; $conn = cu_conn($c, $a['conn']);
  if (!$conn || !$a['path'] || !$a['dst']) return [false, 'AdGuard: Angaben unvollständig'];
  $tmp = CU_RUN . '/adg.yaml';
  exec('ssh ' . cu_ssh_opts($conn) . ' ' . escapeshellarg(cu_target($conn)) . ' ' . escapeshellarg('cat ' . escapeshellarg($a['path'])) . ' > ' . escapeshellarg($tmp) . ' 2>/dev/null', $o, $rc);
  if ($rc !== 0 || filesize($tmp) < 50) { @unlink($tmp); return [false, 'AdGuard: Datei nicht lesbar']; }
  $r = cu_keep_version($tmp, rtrim($a['dst'], '/'), 'AdGuardHome', 'yaml', max(1, intval($a['keep'])));
  cu_log("AdGuard: $r", 'ok'); cu_set_job_state('adg', true, $r);
  return [true, "AdGuard: $r"];
}

/* ---------- Scrub ---------- */
function cu_scrub_due(array $c): bool {
  $last = cu_state()['scrub_last'] ?? null;
  if (!$last) return true;
  [$y, $m] = array_map('intval', explode('-', $last));
  return ((int)date('Y') * 12 + (int)date('n')) - ($y * 12 + $m) >= max(1, intval($c['scrub']['months']));
}

function cu_run_scrub(array $c): array {
  $pools = $c['scrub']['pools'];
  if (!$pools) return [false, 'Scrub: keine Pools gewählt'];
  foreach ($pools as $p) exec('zpool scrub ' . escapeshellarg($p) . ' 2>&1');
  $s = cu_state(); $s['scrub_last'] = date('Y-m'); cu_save_state($s);
  cu_log('Scrub gestartet: ' . implode(', ', $pools));
  return [true, 'Scrub gestartet: ' . implode(', ', $pools)];
}

function cu_scrub_wait(array $c): string {
  $busy = fn() => array_filter($c['scrub']['pools'], function ($p) { exec('zpool status ' . escapeshellarg($p), $o); return (bool)preg_grep('/scrub in progress/', $o); });
  if (!$busy()) return '';
  cu_log('Warte, bis der Scrub fertig ist …');
  while ($busy()) sleep(60);
  $res = [];
  foreach ($c['scrub']['pools'] as $p) { exec('zpool status -x ' . escapeshellarg($p), $o); $res[] = $p . (preg_grep('/is healthy/', $o) ? ' ok' : ' FEHLER'); $o = []; }
  return 'Scrub fertig: ' . implode(', ', $res);
}

/* ---------- Abschalten ---------- */
function cu_shutdown(array $c): void {
  /* „pending“ = Abschalten war fällig, wurde aber per Kachel aufgeschoben; stellt man dort wieder auf Abschalten, geht es weiter */
  $pend = CU_RUN . '/shutdown-pending'; $wait = CU_RUN . '/shutdown-waiting'; @mkdir(CU_RUN, 0700, true);
  if (!$c['shutdown']) { @unlink($pend); cu_log('Abschalten ist aus'); return; }
  if ($c['stay_always'] || cu_stay_once()) { touch($pend); cu_log('Abschalten übersprungen (Server bleibt an)'); return; }
  if (is_file($wait) && time() - filemtime($wait) < 120) { cu_log('Warten auf Ruhe läuft schon'); return; }
  @unlink($pend); touch($wait);
  register_shutdown_function(fn() => @unlink(CU_RUN . '/shutdown-waiting'));
  $min = max(1, intval($c['idle_min'])); $quiet = 0; $told = false;
  cu_log("Warte auf $min Minuten Ruhe, dann Abschalten");
  while ($quiet < $min * 2) {
    $c = cu_cfg();
    touch($wait);
    if (!$c['shutdown']) { cu_log('Abschalten abgebrochen (Abschalten ausgeschaltet)'); return; }
    if ($c['stay_always'] || cu_stay_once()) { touch($pend); cu_log('Abschalten abgebrochen (Server bleibt an)'); return; }
    $act = cu_activity($c);
    if ($act) { $quiet = 0; if (!$told) { cu_notify('Wartet mit dem Abschalten', "Du bist aktiv: $act. Abschalten $min Minuten nach der letzten Aktivität."); $told = true; } }
    else $quiet++;
    if ($quiet < $min * 2) sleep(30);
  }
  /* Wecken vorbereiten */
  if ($c['wake'] === 'bios' && ($t = cu_next_wake($c))) cu_log(cu_set_rtc($t) ? 'BIOS-Wecker gestellt: ' . date('d.m.Y H:i', $t) : 'BIOS-Wecker konnte nicht gestellt werden', 'warn');
  if ($c['wake'] === 'wol') exec('ethtool -s eth0 wol g 2>&1');
  cu_notify('Schaltet sich aus', 'Alle Aufgaben erledigt.');
  cu_log('Schalte aus');
  sleep(15);
  exec('/sbin/poweroff');
}

/* ---------- Herunterfahren-Schutz ---------- */
/* Platten nach Controller gruppieren (letzte PCI-Adresse im Gerätepfad = der Controller) */
function cu_disks_by_controller(bool $onlyStandby): array {
  $byCtl = [];
  foreach (glob('/sys/block/sd*') as $b) {
    $dev = '/dev/' . basename($b);
    if ($onlyStandby) { exec('hdparm -C ' . escapeshellarg($dev) . ' 2>/dev/null', $o); $sb = (bool)preg_grep('/standby/', $o); $o = []; if (!$sb) continue; }
    preg_match_all('#/([0-9a-f]{4}:[0-9a-f]{2}:[0-9a-f]{2}\.[0-9a-f])(?=/)#', (string)realpath($b), $m);
    $ctl = $m[1] ? end($m[1]) : 'unbekannt';
    if (str_contains((string)realpath($b), '/usb')) continue;   // USB-Geräte auslassen
    $byCtl[$ctl][] = $dev;
  }
  ksort($byCtl);
  return $byCtl;
}

function cu_guard(array $c): void {
  if (empty($c['guard']['enabled'])) return;
  /* kurzes Protokoll auf dem Stick – überlebt das Herunterfahren, damit man es nach dem Start nachlesen kann */
  $rep = []; $say = function (string $m) use (&$rep) { $rep[] = date('Y-m-d H:i:s') . " $m"; exec('logger -t custodia ' . escapeshellarg($m)); };
  $n = 0;
  foreach (glob('/sys/devices/system/cpu/cpu*/cpuidle/state*') as $s) {
    $nm = trim(@file_get_contents("$s/name"));
    if (!in_array($nm, ['POLL', 'C1', 'C1E'])) { @file_put_contents("$s/disable", '1'); $n++; }
  }
  $say("Herunterfahren-Schutz: tiefe C-States aus ($n Einträge gesperrt)");
  $byCtl = cu_disks_by_controller(true);
  if (!$byCtl) $say('alle Platten waren schon wach – nichts zu wecken');
  $pause = max(0, intval($c['guard']['pause']));
  foreach ($byCtl as $ctl => $devs) {
    foreach ($devs as $d) exec('timeout 30 dd if=' . escapeshellarg($d) . ' of=/dev/null bs=4k count=1 iflag=direct >/dev/null 2>&1 &');
    $say("wecke Controller $ctl: " . implode(' ', $devs));
    sleep($pause);
  }
  sleep(5);
  if ($byCtl) {
    $still = array_merge(...array_values(cu_disks_by_controller(true)));
    $say($still ? 'noch im Schlaf: ' . implode(' ', $still) : 'alle Platten sind wach');
  }
  $say('Schutz fertig, Unraid fährt weiter herunter');
  @file_put_contents(CU_CFG_DIR . '/letzter-schutz.log', implode("\n", $rep) . "\n");
}

/* ---------- Wiederherstellen ---------- */
function cu_restore(array $c, array $j, string $snap, string $sub, string $to, bool $overwrite, bool $dry): array {
  $dst = cu_conn($c, $j['dst']['conn'] ?? 'local');
  if ($dst) return [false, 'Wiederherstellen geht nur, wenn die Sicherung auf diesem Server liegt'];
  $base = rtrim($j['dst']['path'], '/');
  $sub = trim(str_replace('..', '', $sub), '/');
  if ($snap && $snap !== 'latest') {
    $ds = cu_zfs_dataset($base);
    exec('zfs get -H -o value mountpoint ' . escapeshellarg($ds), $mp);
    $rel = ltrim(substr($base, strlen(trim($mp[0] ?? ''))), '/');
    $from = trim($mp[0]) . '/.zfs/snapshot/' . basename(str_replace('@', '/', $snap)) . ($rel ? "/$rel" : '');
  } else $from = $base;
  if ($sub) $from .= "/$sub";
  if (!file_exists($from)) return [false, 'Gewählter Stand oder Pfad nicht gefunden'];
  $src = cu_conn($c, $j['src']['conn'] ?? 'local');
  if ($to === 'original') { $target = rtrim($j['src']['path'], '/') . ($sub ? "/$sub" : ''); $tconn = $src; }
  else { $target = rtrim($to, '/') . ($sub ? "/$sub" : ''); $tconn = null; }
  $o = ['-aH', '--numeric-ids', '-s', '-h', '--stats', '-v'];
  if (!$overwrite) $o[] = '--ignore-existing';
  if ($dry) $o[] = '-n';
  if ($tconn) $o[] = '-e ' . escapeshellarg('ssh ' . cu_ssh_opts($tconn));
  $isDir = is_dir($from);
  $running = '';
  if (!$dry && !empty($j['stop_containers']) && $to === 'original') {
    cu_exec_on($tconn, "docker ps --format '{{.Names}}'", $ro);
    $running = trim(implode(' ', array_map('escapeshellarg', array_filter($ro))));
    if ($running) cu_exec_on($tconn, "docker stop $running >/dev/null");
  }
  if (!$tconn && !$dry) @mkdir($isDir ? $target : dirname($target), 0777, true);
  $cmd = 'rsync ' . implode(' ', $o) . ' ' . escapeshellarg($from . ($isDir ? '/' : '')) . ' ' . escapeshellarg(cu_rsync_loc($tconn, $target) . ($isDir ? '/' : ''));
  cu_log(($dry ? 'Testlauf ' : '') . "Wiederherstellen: $from → " . ($tconn ? $tconn['name'] . ':' : '') . $target);
  exec($cmd . ' 2>&1', $out, $rc);
  if ($running) cu_exec_on($tconn, "docker start $running >/dev/null");
  foreach (array_slice($out, 0, 300) as $l) file_put_contents(CU_LOG, "    $l\n", FILE_APPEND);
  $n = ''; foreach ($out as $l) if (preg_match('/^Number of (regular )?files transferred: ([\d,.]+)/', $l, $m)) $n = $m[2];
  $ok = $rc === 0;
  cu_log(($dry ? 'Testlauf: ' : 'Wiederhergestellt: ') . "$n Dateien", $ok ? 'ok' : 'error');
  return [$ok, ($dry ? "Testlauf: $n Dateien kämen zurück" : "$n Dateien wiederhergestellt")];
}

/* ---------- Befehle ---------- */
$c = cu_cfg();
cu_prepare_key();

switch ($cmd) {
  case 'run-all':
    $lock = cu_lock();
    $boot = $flag('--boot');
    cu_log('=== Lauf startet' . ($boot ? ' (Serverstart)' : '') . ' ===');
    cu_notify('Sicherung gestartet', 'Custodia arbeitet die Aufgaben ab.', false, 'start');
    if ($boot) sleep(60);   // Netzwerk und andere Server Zeit geben
    $res = [];
    if ($c['self']['enabled']) $res[] = cu_run_self($c);
    if ($c['opn']['enabled']) $res[] = cu_run_opn($c);
    if ($c['adg']['enabled']) $res[] = cu_run_adg($c);
    foreach ($c['jobs'] as $j) if ($j['enabled'] ?? true) $res[] = cu_run_job($c, $j);
    if ($c['scrub']['enabled'] && cu_scrub_due($c)) $res[] = cu_run_scrub($c);
    $errors = array_filter($res, fn($r) => !$r[0]);
    $text = implode("\n", array_map(fn($r) => ($r[0] ? '✓ ' : '✕ ') . $r[1], $res));
    $s = cu_state(); $s['last_run'] = ['time' => date('c'), 'ok' => !$errors, 'lines' => array_map(fn($r) => [$r[0], $r[1]], $res)]; cu_save_state($s);
    cu_notify($errors ? 'Sicherung mit Fehlern' : 'Sicherung fertig', $text ?: 'Keine Aufgaben eingerichtet.', (bool)$errors);
    cu_log('=== Lauf fertig' . ($errors ? ' mit ' . count($errors) . ' Fehler(n)' : '') . ' ===', $errors ? 'error' : 'ok');
    if ($c['scrub']['enabled'] && $c['scrub']['wait'] && $c['shutdown'] && ($m = cu_scrub_wait($c))) { cu_log($m); cu_notify('Scrub fertig', $m, str_contains($m, 'FEHLER')); }
    flock($lock, LOCK_UN);
    if ($c['shutdown'] && ($boot || $c['mode'] === 'zeit')) cu_shutdown(cu_cfg());
    break;

  case 'run-job':
    $lock = cu_lock();
    $j = cu_find($c['jobs'], $args[0] ?? '');
    if (!$j) { cu_log('Auftrag nicht gefunden', 'error'); exit(1); }
    [$ok, $msg] = cu_run_job($c, $j, $flag('--dry'));
    if (!$flag('--dry')) cu_notify($ok ? 'Auftrag fertig' : 'Auftrag fehlgeschlagen', $msg, !$ok);
    break;

  case 'self': $lock = cu_lock(); [$ok, $m] = cu_run_self($c); cu_notify($ok ? 'Selbstsicherung fertig' : 'Selbstsicherung fehlgeschlagen', $m, !$ok); break;
  case 'opn':  $lock = cu_lock(); [$ok, $m] = cu_run_opn($c);  if (!$ok) cu_notify('OPNsense-Sicherung fehlgeschlagen', $m, true); break;
  case 'adg':  $lock = cu_lock(); [$ok, $m] = cu_run_adg($c);  if (!$ok) cu_notify('AdGuard-Sicherung fehlgeschlagen', $m, true); break;
  case 'scrub': [$ok, $m] = cu_run_scrub($c); break;

  case 'restore':
    $lock = cu_lock();
    $j = cu_find($c['jobs'], $args[0] ?? '');
    if (!$j) exit(1);
    [$ok, $m] = cu_restore($c, $j, (string)$opt('snap', 'latest'), (string)$opt('sub', ''), (string)$opt('to', 'original'), $opt('overwrite', '0') === '1', $flag('--dry'));
    if (!$flag('--dry')) cu_notify($ok ? 'Wiederherstellen fertig' : 'Wiederherstellen fehlgeschlagen', ($j['name'] ?? '') . ": $m", !$ok);
    break;

  case 'shutdown-check': cu_shutdown($c); break;
  case 'guard': cu_guard($c); break;
  case 'guard-test':
    foreach (cu_disks_by_controller(false) as $ctl => $d) echo "Controller $ctl: " . implode(' ', $d) . "\n";
    break;

  case 'wake':
    $x = cu_find($c['conns'], $args[0] ?? '');
    if ($x && !empty($x['wol_mac'])) cu_log('Wecke ' . $x['name'] . ' per Wake-on-LAN: ' . (cu_send_wol($x['wol_mac']) ? 'gesendet' : 'FEHLER'));
    break;

  default:
    echo "Custodia – Befehle: run-all [--boot] | run-job ID [--dry] | self | opn | adg | scrub | restore ID [--snap S] [--sub PFAD] [--to original|PFAD] [--overwrite 1] [--dry] | shutdown-check | guard | wake ID\n";
}
