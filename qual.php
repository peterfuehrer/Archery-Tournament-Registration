<?php
/* Turnier-Anmeldeplattform für ianseo – Copyright (C) 2026 Peter Führer – GNU AGPLv3 (OSI-approved), siehe LICENSE – RevStand 20261225-v9.5 */
// Automatische ÖM/ÖSTM-Nachweisprüfung gegen die importierten Teilnahmen (Tabelle reg_results).
// Erfüllt: mindestens 3 Turniere in den 12 Monaten vor Turnierbeginn ODER irgendwann eine Teilnahme an einer Staatsmeisterschaft (ÖM oder ÖSTM).
const QUAL_AUTO_BY = '(automatisch)';
const QUAL_MIN = 3;
const QUAL_REVOKED = '(zurückgenommen)';
const QUAL_DISCS = ['Indoor', 'Outdoor', 'Feld', '3D'];
const QUAL_COMP_RANK = ['ÖSTM' => 0, 'ÖSTM/ÖM' => 0, 'ÖM' => 1, 'LM' => 2];
// Staatsmeisterschaft ist alles mit ÖSTM oder ÖM im CompTyp
function qual_is_champ(string $c): bool { return str_contains($c, 'ÖSTM') || str_contains($c, 'ÖM'); }

function qual_enabled(): bool { return (bool)q("SELECT 1 FROM reg_results LIMIT 1")->fetch(); }

// Teilnahmen-CSV, Spalten nach REIHENFOLGE: LizenzNr; Turniername; Datum; TourType; CompTyp; … (Rest wird ignoriert)
// Rückgabe: [importiert, übersprungen]
function import_results(string $path, bool $replace): array {
    $rows = []; $skip = 0;
    foreach (csv_ordered($path, ['license', 'name', 'date', 'tourtype', 'comptype', 'division'], 5) as $r) {
        $d = parse_date($r['date']);
        if ($r['license'] === '' || $r['name'] === '' || !$d) { $skip++; continue; }
        $rows[] = ['license' => mb_substr($r['license'], 0, 25), 'tname' => mb_substr($r['name'], 0, 150), 'tdate' => substr($d, 0, 10),
            'comptype' => mb_substr(mb_strtoupper($r['comptype']), 0, 10),
            'tourtype' => mb_substr($r['tourtype'], 0, 20), 'division' => mb_substr(mb_strtoupper($r['division'] ?? ''), 0, 10)];
    }
    if (!$rows) throw new RuntimeException(t('Keine gültigen Teilnahmen in der Datei gefunden.'));
    return [import_table('reg_results', ['license', 'tname', 'tdate', 'comptype', 'tourtype', 'division'], $rows, $replace), $skip];
}

// Disziplin des Turniers: Einstellung am Turnier, sonst aus Titel und ianseo-Turniertyp erraten ('' = unbekannt)
function qual_disc(array $ev): string {
    if (in_array($ev['qual_disc'] ?? '', QUAL_DISCS, true)) return $ev['qual_disc'];
    $t = [];
    try { $t = iq("SELECT * FROM Tournament WHERE ToId=?", [$ev['to_id'] ?? 0])->fetch() ?: []; } catch (Throwable $x) {}
    $s = mb_strtolower(($ev['title'] ?? '') . ' ' . ($t['ToName'] ?? '') . ' ' . ($t['ToTypeName'] ?? ''));
    foreach (['3D' => '/3d/', 'Feld' => '/feld|field/', 'Indoor' => '/indoor|halle/', 'Outdoor' => '/outdoor|1440|70 ?m|50 ?m/'] as $d => $re)
        if (preg_match($re, $s)) return $d;
    return '';
}

// Reihenfolge: gleiche Disziplin, gleiche Bogenklasse, ÖSTM vor ÖM vor LM vor Rest, neuestes zuerst
function qual_sort(array $rows, string $disc, string $div): array {
    $key = fn(array $r) => [strcasecmp((string)$r['tourtype'], $disc) === 0 ? 0 : 1, mb_strtoupper((string)$r['division']) === mb_strtoupper($div) ? 0 : 1,
        QUAL_COMP_RANK[$r['comptype']] ?? 3];
    usort($rows, fn($a, $b) => ($key($a) <=> $key($b)) ?: strcmp($b['tdate'], $a['tdate']));
    return $rows;
}

// Rückgabe: ['ok' => bool, 'found' => gefundene Turniere der letzten 12 Monate, 'data' => Felder für die Anmeldung]
function qual_lookup(string $lic, array $ev, string $div = ''): array {
    $start = event_start_date($ev);
    if (str_starts_with($start, '9999')) $start = date('Y-m-d');
    $from = date('Y-m-d', strtotime("$start -12 months"));
    $rows = q("SELECT tname,tdate,comptype,tourtype,division FROM reg_results WHERE license=? AND tdate<?", [trim($lic), $start])->fetchAll();
    $found = []; $oestm = null;
    foreach (qual_sort($rows, qual_disc($ev), $div) as $r) {
        if (qual_is_champ((string)$r['comptype']) && !$oestm) $oestm = $r;
        if ($r['tdate'] >= $from)
            $found[mb_strtolower($r['tname']) . '|' . $r['tdate']] ??= mb_substr($r['tname'], 0, 135) . ' (' . fmt_date($r['tdate']) . ')';
    }
    $found = array_values($found);
    $empty = ['q1' => '', 'q2' => '', 'q3' => '', 'qy' => '', 'qe' => ''];
    $data = [];
    if ($oestm) $data = ['qtype' => 2, 'qy' => substr($oestm['tdate'], 0, 4), 'qe' => mb_substr($oestm['tname'], 0, 150)] + $empty;                // Staatsmeisterschaft hat Vorrang
    elseif (count($found) >= QUAL_MIN) $data = ['qtype' => 1, 'q1' => $found[0], 'q2' => $found[1], 'q3' => $found[2]] + $empty;
    return ['ok' => (bool)$data, 'found' => array_slice($found, 0, QUAL_MIN), 'data' => $data];
}

// Prüft den Nachweis einer Anmeldung. $f['lic_check'] muss 'ok' oder 'auto' sein (Lizenz passt sicher zur Person),
// sonst zählt nur die händische Eingabe. Rückgabe: [automatisch bestätigt, Fehlertext oder ''].
function qual_apply(array $ev, array &$f): array {
    $found = [];
    // Nur bei sicher zugeordneter Lizenz wird automatisch bestätigt. Sonst (z. B. keine aktuelle Lizenz, aber frühere Teilnahmen)
    // wird der gefundene Nachweis übernommen und muss im Backend händisch bestätigt werden.
    if ($f['license'] !== '' && !in_array($f['lic_check'] ?? '', ['ausland', 'frei'], true)) {
        $sure = in_array($f['lic_check'] ?? '', ['ok', 'auto', 'verein'], true);
        $r = qual_lookup($f['license'], $ev, (string)($f['division'] ?? ''));
        if ($r['ok']) { $f = array_merge($f, $r['data']); return [$sure, '']; }
        if ($sure) $found = $r['found'];
    }
    if (($f['qtype'] ?? 0) === 3) { $f['q1'] = $f['q2'] = $f['q3'] = $f['qy'] = $f['qe'] = ''; return [false, '']; }   // wird nachgereicht
    // Händische Eingabe
    if (!in_array($f['qtype'], [1, 2], true)) {
        if ($f['qy'] !== '' || $f['qe'] !== '') $f['qtype'] = 2;
        elseif ($f['q1'] . $f['q2'] . $f['q3'] !== '') $f['qtype'] = 1;
    }
    if ($f['qtype'] === 1 && $f['q1'] !== '' && $f['q2'] !== '' && $f['q3'] !== '') { $f['qy'] = $f['qe'] = ''; return [false, '']; }
    if ($f['qtype'] === 2 && preg_match('/^(19|20)\d\d$/', $f['qy']) && (int)$f['qy'] <= (int)date('Y') && $f['qe'] !== '') { $f['q1'] = $f['q2'] = $f['q3'] = ''; return [false, '']; }
    // Gefundene Turniere vorausfüllen, damit nur die fehlenden einzutragen sind
    if ($found && $f['qtype'] !== 2 && $f['q1'] . $f['q2'] . $f['q3'] === '') {
        $f['qtype'] = 1;
        foreach ($found as $i => $name) $f['q' . ($i + 1)] = $name;
    }
    return [false, t('Der Nachweis konnte nicht automatisch erbracht werden: %d von 3 Turnieren in den letzten 12 Monaten gefunden und keine Staatsmeisterschaft. Bitte die fehlenden Turniere (oder eine frühere ÖM/ÖSTM-Teilnahme) händisch eintragen. Diese Angaben werden vor der Aufnahme in die Starterliste geprüft.', count($found))];
}

// Händische Nachweise bestätigen dürfen nur Auswertung und Administration
function can_verify(array $ev): bool { return is_admin() || (role() === 'auswerter' && can_event($ev)); }

// Alle offenen Nachweise eines Turniers erneut automatisch prüfen (z. B. nach einem neuen Import)
function qual_recheck(array $ev): int {
    $n = 0;
    foreach (q("SELECT * FROM reg_entries WHERE event_id=? AND qual_ok=0 AND lic_check IN ('ok','auto','verein') AND license<>'' AND qual_ok_by<>?", [$ev['id'], QUAL_REVOKED])->fetchAll() as $e) {
        $r = qual_lookup((string)$e['license'], $ev, (string)$e['division']);
        if (!$r['ok']) continue;
        $d = $r['data'];
        q("UPDATE reg_entries SET qtype=?,q1=?,q2=?,q3=?,qy=?,qe=?,qual_ok=1,qual_ok_at=?,qual_ok_by=? WHERE id=?",
          [$d['qtype'], $d['q1'], $d['q2'], $d['q3'], $d['qy'], $d['qe'], date('Y-m-d H:i:s'), QUAL_AUTO_BY, $e['id']]);
        log_event('nachweis_ok', (int)$ev['id'], (int)$e['id'], $e['lastname'] . ' ' . $e['firstname'] . ' – ' . qual_text($d), QUAL_AUTO_BY);
        $n++;
    }
    return $n;
}

// Automatisch nachprüfen und Starterliste abgleichen – nur ÖM/ÖSTM-Turniere, die noch bevorstehen. Rückgabe: [Anzahl, ianseo-Meldungen]
function qual_refresh(?array $only = null): array {
    $n = 0; $msg = [];
    foreach ($only ? [$only] : q("SELECT * FROM reg_events WHERE kind='oem'")->fetchAll() as $ev) {
        if ($ev['kind'] !== 'oem' || event_start_date($ev) < date('Y-m-d')) continue;
        if ($c = qual_recheck($ev)) { $n += $c; $msg = array_merge($msg, sync_event((int)$ev['id'])); }
    }
    return [$n, $msg];
}
