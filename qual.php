<?php
/* Turnier-Anmeldeplattform für ianseo – Copyright (C) 2026 Peter Führer – GNU AGPLv3 */
// Automatische ÖM/ÖSTM-Nachweisprüfung über eine externe MySQL-Datenbank (nur Lesen)
function qual_cfg(): array {
    $c = json_decode(setting('qual_config'), true) ?: [];
    $c += ['enabled' => false, 'host' => '', 'port' => '', 'db' => '', 'user' => '', 'pass' => '', 'period' => 'year', 'sql' => ''];
    $c['pass'] = dec((string)$c['pass']);
    return $c;
}
function qual_enabled(): bool { $c = qual_cfg(); return $c['enabled'] && $c['host'] !== '' && $c['db'] !== '' && $c['sql'] !== ''; }
// Nur ein einzelnes SELECT mit Platzhalter :lizenz
function qual_sql_ok(string $s): bool { return (bool)preg_match('/^\s*SELECT\b[^;]*:lizenz\b[^;]*$/is', $s); }
// Ergebnis: ['ok'=>bool, 'error'=>string, 'found'=>Text, 'data'=>Felder für die Anmeldung]
function qual_lookup(string $lic, array $ev): array {
    $c = qual_cfg(); $out = ['ok' => false, 'error' => '', 'found' => '', 'data' => []];
    if (!qual_sql_ok($c['sql'])) { $out['error'] = 'Abfrage ungültig'; return $out; }
    try {
        $pdo = new PDO("mysql:host={$c['host']};port=" . ((int)$c['port'] ?: 3306) . ";dbname={$c['db']};charset=utf8mb4", $c['user'], $c['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, PDO::ATTR_EMULATE_PREPARES => true]);
        $st = $pdo->prepare($c['sql']); $st->execute(['lizenz' => $lic]); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $x) { error_log('[anmeldung] Nachweis: ' . $x->getMessage()); $out['error'] = $x->getMessage(); return $out; }
    $start = event_start_date($ev); if (str_starts_with($start, '9999')) $start = date('Y-m-d');
    $year = (int)substr($start, 0, 4) - 1;
    [$from, $to] = $c['period'] === '12m'
        ? [date('Y-m-d', strtotime("$start -12 months")), date('Y-m-d', strtotime("$start -1 day"))]
        : ["$year-01-01", "$year-12-31"];
    $stern = []; $oem = null;
    foreach ($rows as $r) {
        $d = substr((string)($r['datum'] ?? ''), 0, 10); $n = trim((string)($r['turnier'] ?? ''));
        $art = mb_strtoupper(trim((string)($r['art'] ?? '')));
        if ($n === '' || $d === '') continue;
        if ($art === 'OEM' && $d < $start && (!$oem || $d > $oem[1])) $oem = [$n, $d];
        if ($art === 'STERN' && $d >= $from && $d <= $to) $stern[mb_strtolower($n) . '|' . $d] = mb_substr("$n (" . fmt_date($d) . ')', 0, 150);
    }
    $empty = ['q1' => '', 'q2' => '', 'q3' => '', 'qy' => '', 'qe' => ''];
    $out['found'] = count($stern) . ' Sternturnier(e) ' . fmt_date($from) . '–' . fmt_date($to) . ', ÖM/ÖSTM: ' . ($oem ? $oem[0] . ' ' . fmt_date($oem[1]) : 'keine');
    if (count($stern) >= 3) {
        ksort($stern); [$a, $b, $d3] = array_slice(array_values($stern), 0, 3);
        $out['ok'] = true; $out['data'] = ['qtype' => 1, 'q1' => $a, 'q2' => $b, 'q3' => $d3] + $empty;
    } elseif ($oem) {
        $out['ok'] = true; $out['data'] = ['qtype' => 2, 'qy' => substr($oem[1], 0, 4), 'qe' => mb_substr($oem[0], 0, 150)] + $empty;
    }
    return $out;
}
// Automatik nur, wenn die Lizenz sicher zur Person passt (Schützenabgleich ok)
function qual_auto(array $ev, array $f): ?array {
    if (!qual_enabled() || athlete_check($f) !== null || !in_array($f['lic_check'], ['ok', 'auto'], true)) return null;
    $r = qual_lookup($f['license'], $ev);
    return $r['ok'] ? $r['data'] : null;
}
