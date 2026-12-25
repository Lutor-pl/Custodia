<?php
/*
 * Custodia – gemeinsame Funktionen (Einstellungen, Protokoll, Meldungen, SSH)
 * Entwickler: Lutor (github.com/Lutor-pl)
 * © 2026 Lutor
 */

const CU_CFG_DIR = '/boot/config/plugins/custodia';
const CU_CFG     = CU_CFG_DIR . '/custodia.json';
const CU_STATE   = CU_CFG_DIR . '/state.json';
const CU_KEY_SRC = CU_CFG_DIR . '/ssh/id_ed25519';
const CU_RUN     = '/tmp/custodia';
const CU_KEY     = '/etc/custodia/id_ed25519';
const CU_LOG     = '/var/log/custodia.log';
const CU_PLUGIN  = '/usr/local/emhttp/plugins/custodia';

function cu_defaults(): array {
  return [
    'mode' => 'start',            // start = beim Start abarbeiten, zeit = feste Zeiten
    'cron' => '0 3 * * *',        // Standard-Zeitplan im Modus „zeit“
    'shutdown' => true,           // danach abschalten
    'idle_min' => 5,              // Ruhezeit vor dem Abschalten
    'stay_always' => false,       // „Immer anlassen“ aus der Dashboard-Kachel
    'wake' => 'bios',             // bios | wol | strom
    'wake_time' => '03:00',       // BIOS-Wecker: Uhrzeit
    'wake_days' => [1,2,3,4,5,6,7],
    'conns' => [],                // [{id,name,host,port,user,kind,wol_mac,wol_time,wol_days}]
    'jobs' => [],                 // [{id,name,enabled,src:{conn,path},dst:{conn,path},delete,snaps,excludes,stop_containers,cron}]
    'self' => ['enabled' => false, 'targets' => []],   // targets: [{conn,path,keep}]
    'opn' => ['enabled' => false, 'url' => '', 'key' => '', 'secret' => '', 'dst' => '', 'keep' => 10],
    'adg' => ['enabled' => false, 'conn' => '', 'path' => '/usr/local/AdGuardHome/AdGuardHome.yaml', 'dst' => '', 'keep' => 10],
    'scrub' => ['enabled' => false, 'pools' => [], 'months' => 4, 'wait' => true],
    'notify' => ['via' => 'unraid', 'when' => 'both', 'tg_token' => '', 'tg_chat' => ''],
    'guard' => ['enabled' => false, 'pause' => 4],
  ];
}

function cu_merge(array $def, array $cur): array {
  foreach ($def as $k => $v) {
    if (!array_key_exists($k, $cur)) { $cur[$k] = $v; continue; }
    if (is_array($v) && is_array($cur[$k]) && $v && array_keys($v) !== range(0, count($v) - 1)) $cur[$k] = cu_merge($v, $cur[$k]);
  }
  return $cur;
}

function cu_cfg(): array {
  $c = @json_decode(@file_get_contents(CU_CFG), true);
  return cu_merge(cu_defaults(), is_array($c) ? $c : []);
}

function cu_save_cfg(array $c): bool {
  @mkdir(CU_CFG_DIR, 0700, true);
  $tmp = CU_CFG . '.tmp';
  if (file_put_contents($tmp, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) return false;
  return rename($tmp, CU_CFG);
}

function cu_state(): array {
  $s = @json_decode(@file_get_contents(CU_STATE), true);
  return is_array($s) ? $s : ['jobs' => [], 'last_run' => null, 'scrub_last' => null];
}

function cu_save_state(array $s): void {
  @mkdir(CU_CFG_DIR, 0700, true);
  file_put_contents(CU_STATE . '.tmp', json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  rename(CU_STATE . '.tmp', CU_STATE);
}

function cu_log(string $msg, string $lvl = 'info'): void {
  $line = date('Y-m-d H:i:s') . " [$lvl] $msg\n";
  file_put_contents(CU_LOG, $line, FILE_APPEND);
  if (PHP_SAPI === 'cli') fwrite(STDOUT, $line);
}

function cu_find(array $list, string $id): ?array {
  foreach ($list as $x) if (($x['id'] ?? '') === $id) return $x;
  return null;
}

/* ---------- Meldungen ---------- */
function cu_notify(string $subject, string $text, bool $error = false, string $kind = 'end'): void {
  $c = cu_cfg(); $n = $c['notify'];
  if ($n['via'] === 'off') return;
  if ($n['when'] === 'errors' && !$error) return;
  if ($n['when'] === 'end' && $kind === 'start') return;
  $host = gethostname();
  if (in_array($n['via'], ['unraid', 'both'])) {
    exec('/usr/local/emhttp/webGui/scripts/notify -e ' . escapeshellarg("Custodia $host") . ' -s ' . escapeshellarg($subject)
      . ' -d ' . escapeshellarg($text) . ' -i ' . ($error ? 'alert' : 'normal') . ' >/dev/null 2>&1');
  }
  if (in_array($n['via'], ['tg', 'both']) && $n['tg_token'] && $n['tg_chat']) cu_telegram($n['tg_token'], $n['tg_chat'], ($error ? '⚠️ ' : '') . "$host – $subject\n$text");
}

function cu_telegram(string $token, string $chat, string $text): bool {
  $ch = curl_init("https://api.telegram.org/bot$token/sendMessage");
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => ['chat_id' => $chat, 'text' => $text],
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
  $r = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
  return $r !== false && $code === 200;
}

/* ---------- SSH ---------- */
function cu_prepare_key(): bool {
  if (!is_file(CU_KEY_SRC)) return false;
  @mkdir(dirname(CU_KEY), 0700, true);
  copy(CU_KEY_SRC, CU_KEY); chmod(CU_KEY, 0600);
  return true;
}

function cu_ssh_opts(array $conn): string {
  return '-i ' . CU_KEY . ' -p ' . intval($conn['port'] ?: 22)
    . ' -o StrictHostKeyChecking=accept-new -o BatchMode=yes -o ConnectTimeout=10 -o UserKnownHostsFile=' . CU_CFG_DIR . '/ssh/known_hosts';
}

function cu_target(array $conn): string { return ($conn['user'] ?: 'root') . '@' . $conn['host']; }

/* führt einen Befehl auf einer Verbindung aus (oder lokal bei conn = local) */
function cu_exec_on(?array $conn, string $cmd, &$out = null): int {
  if (!$conn) { exec($cmd . ' 2>&1', $out, $rc); return $rc; }
  exec('ssh ' . cu_ssh_opts($conn) . ' ' . escapeshellarg(cu_target($conn)) . ' ' . escapeshellarg($cmd) . ' 2>&1', $out, $rc);
  return $rc;
}

/* Pfad als rsync-Angabe: lokal oder user@host:pfad */
function cu_rsync_loc(?array $conn, string $path): string {
  return $conn ? cu_target($conn) . ':' . $path : $path;
}

function cu_conn(array $c, string $id): ?array {
  if ($id === '' || $id === 'local') return null;
  return cu_find($c['conns'], $id);
}

/* ---------- ZFS ---------- */
function cu_zfs_dataset(string $path): ?string {
  if (!is_dir($path)) return null;
  exec('zfs list -H -o name ' . escapeshellarg($path) . ' 2>/dev/null', $o, $rc);
  return ($rc === 0 && !empty($o[0])) ? trim($o[0]) : null;
}

function cu_zfs_snaps(string $ds, string $prefix): array {
  exec('zfs list -H -t snapshot -o name -s creation -d 1 ' . escapeshellarg($ds) . ' 2>/dev/null', $o);
  return array_values(array_filter($o, fn($s) => str_contains($s, '@' . $prefix)));
}

/* ---------- Abschalten ---------- */
function cu_stay_once(): bool { return is_file(CU_RUN . '/stay-once'); }

function cu_web_ports(): array {
  $p = [80, 443];
  $i = @parse_ini_file('/boot/config/ident.cfg');
  foreach (['PORT', 'PORTSSL'] as $k) if (!empty($i[$k])) $p[] = intval($i[$k]);
  return array_unique($p);
}

/* Liefert eine Beschreibung der Aktivität eines Menschen oder '' */
function cu_activity(array $c): string {
  $skip = array_map(fn($x) => gethostbyname($x['host']), $c['conns']);
  $filter = function (array $lines) use ($skip) {
    return array_filter($lines, function ($l) use ($skip) {
      foreach ($skip as $ip) if ($ip && str_contains($l, $ip . ':')) return false;
      return trim($l) !== '';
    });
  };
  $a = [];
  $ports = implode(' or ', array_map(fn($p) => "sport = :$p", cu_web_ports()));
  exec("ss -Htn state established '( $ports )' 2>/dev/null", $w); if ($filter($w)) $a[] = 'Weboberfläche';
  exec("ss -Htn state established '( sport = :22 )' 2>/dev/null", $s); if ($filter($s)) $a[] = 'SSH';
  exec('who 2>/dev/null', $t); if (array_filter($t)) $a[] = 'Terminal';
  exec('smbstatus -b 2>/dev/null', $sm); if ($filter(preg_grep('/^\d+\s/', $sm))) $a[] = 'Freigaben';
  exec("pgrep -f '[u]nbalance|[m]idnight|/usr/bin/[m]c' 2>/dev/null", $p); if ($p) $a[] = 'Kopieren';
  return implode(', ', $a);
}

/* ---------- Wecken ---------- */
function cu_next_wake(array $c): ?int {
  [$h, $m] = array_map('intval', explode(':', $c['wake_time'] ?: '03:00') + [0, 0]);
  $days = $c['wake_days'] ?: [1,2,3,4,5,6,7];
  for ($i = 0; $i < 8; $i++) {
    $t = mktime($h, $m, 0, (int)date('n'), (int)date('j') + $i);
    if ($t > time() + 120 && in_array((int)date('N', $t), $days)) return $t;
  }
  return null;
}

function cu_set_rtc(int $t): bool {
  $f = '/sys/class/rtc/rtc0/wakealarm';
  if (!is_writable($f)) return false;
  @file_put_contents($f, '0');
  return @file_put_contents($f, (string)$t) !== false;
}

function cu_mac(string $if = 'eth0'): string { return trim(@file_get_contents("/sys/class/net/$if/address") ?: ''); }

function cu_send_wol(string $mac, string $bcast = '255.255.255.255'): bool {
  $hex = preg_replace('/[^0-9a-f]/i', '', $mac);
  if (strlen($hex) !== 12) return false;
  $pkt = str_repeat(chr(255), 6) . str_repeat(hex2bin($hex), 16);
  $s = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
  if (!$s) return false;
  socket_set_option($s, SOL_SOCKET, SO_BROADCAST, 1);
  $ok = socket_sendto($s, $pkt, strlen($pkt), 0, $bcast, 9) !== false;
  socket_close($s);
  return $ok;
}

/* ---------- Zeitplan (cron) ---------- */
function cu_write_cron(array $c): void {
  $php = '/usr/bin/php ' . CU_PLUGIN . '/scripts/custodia.php';
  $lines = ["# Custodia – automatisch erzeugt"];
  if ($c['mode'] === 'zeit') {
    $lines[] = trim($c['cron'] ?: '0 3 * * *') . " $php run-all --cron >/dev/null 2>&1";
    foreach ($c['jobs'] as $j) if (!empty($j['cron']) && ($j['enabled'] ?? true))
      $lines[] = trim($j['cron']) . " $php run-job " . escapeshellarg($j['id']) . ' --cron >/dev/null 2>&1';
  }
  foreach ($c['conns'] as $x) if (!empty($x['wol_mac']) && !empty($x['wol_time'])) {
    [$h, $m] = array_map('intval', explode(':', $x['wol_time']) + [0, 0]);
    $d = !empty($x['wol_days']) ? implode(',', array_map(fn($n) => $n % 7, $x['wol_days'])) : '*';
    $lines[] = "$m $h * * $d $php wake " . escapeshellarg($x['id']) . ' >/dev/null 2>&1';
  }
  file_put_contents(CU_CFG_DIR . '/custodia.cron', implode("\n", $lines) . "\n");
  exec('/usr/local/sbin/update_cron >/dev/null 2>&1');
}

/* Geheimnisse für den Export entfernen */
function cu_strip_secrets(array $c): array {
  $c['opn']['key'] = $c['opn']['secret'] = '';
  $c['notify']['tg_token'] = '';
  return $c;
}
