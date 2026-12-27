<?php
/* Turnier-Anmeldeplattform für ianseo – Copyright (C) 2026 Peter Führer – GNU AGPLv3 (OSI-approved), siehe LICENSE – RevStand 20261225-v9 */
// Ergebnisliste als ODS-Tabelle: Daten direkt aus ianseo, Datei ohne Zusatzbibliothek (nur ZipArchive).
// Result list as ODS spreadsheet: data straight from ianseo, file built without extra libraries (ZipArchive only).
declare(strict_types=1);

// Reihung der Gruppen: true = erst Altersklasse, dann Bogenklasse (Vorgabe Archery Austria)
// Group order: true = age class first, then division (Archery Austria rule)
const RES_AGE_FIRST = true;
const RES_MAX_DIST = 8;
// Anzahl der gewerteten Schützen je Mannschaft / number of archers counted per team
const RES_TEAM_SIZE = 3;

// ---- Daten aus ianseo / data from ianseo -----------------------------------

// Name der Gruppe aus Bogenklasse und Altersklasse / group title from division and age class
function res_title(array $opt, string $div, string $cls): string {
    $d = $opt['div'][$div] ?? $div;
    $c = $opt['cls'][$cls] ?? $cls;
    return $d . ' – ' . $c;
}

// Gibt es die Spalte EnCountry2 (Bundesland)? / is there an EnCountry2 column (state)?
function res_has_state(): bool {
    static $has = null;
    if ($has === null) $has = (bool)iq("SHOW COLUMNS FROM Entries LIKE 'EnCountry2'")->fetch();
    return $has;
}

// Bundesland-Kürzel; Mannschaftscodes (M01 ...) zählen nicht
// State code; team codes (M01 ...) do not count
function res_state(?string $code): string {
    $code = trim((string)$code);
    return preg_match('/^M\d+$/', $code) ? '' : $code;
}

// Bundesland eines Schützen: aus ianseo, bei Mannschaften über den Verein
// State of an archer: from ianseo, for team members via the club
function res_state_of(array $r): string {
    $s = res_state($r['StCode'] ?? '');
    if ($s !== '' || trim((string)($r['CoCode'] ?? '')) === '') return $s;
    $club = club_by_code((string)$r['CoCode']);
    return $club ? trim((string)$club['state_code']) : '';
}

// Vereinsname: lang, sonst kurz / club name: long, else short
function res_club(array $r): string {
    $n = trim((string)($r['CoNameComplete'] ?? ''));
    return $n !== '' ? $n : trim((string)($r['CoName'] ?? ''));
}

// Alle Ergebniszeilen eines Turniers (Schütze mit Verein, Bundesland bzw. Mannschaft)
// All result rows of a tournament (archer with club, state or team)
function res_rows(int $to): array {
    $st = res_has_state();
    $sql = "SELECT e.EnCode, e.EnName, e.EnFirstName, e.EnDivision, e.EnAgeClass,
                   c.CoCode, c.CoName, c.CoNameComplete, q.*"
         . ($st ? ", s.CoCode AS StCode, s.CoNameComplete AS StName" : "")
         . " FROM Entries e JOIN Qualifications q ON q.QuId = e.EnId"
         . " LEFT JOIN Countries c ON c.CoId = e.EnCountry"
         . ($st ? " LEFT JOIN Countries s ON s.CoId = e.EnCountry2" : "")
         . " WHERE e.EnTournament = ? AND e.EnAthlete = 1 AND q.QuScore > 0";
    return iq($sql, [$to])->fetchAll();
}

// Zeilen je Altersklasse und Bogenklasse gruppieren und ordnen
// Group rows by age class and division and sort them
function res_groups(int $to, array $rows): array {
    $opt = ianseo_opts($to);
    $divPos = array_flip(array_keys($opt['div']));
    $clsPos = array_flip(array_keys($opt['cls']));
    $groups = [];
    foreach ($rows as $r) {
        $cls = (string)$r['EnAgeClass'];
        $div = (string)$r['EnDivision'];
        $groups[$cls . "\t" . $div][] = $r;
    }
    $keys = array_keys($groups);
    usort($keys, function ($a, $b) use ($divPos, $clsPos) {
        [$ca, $da] = explode("\t", $a);
        [$cb, $db] = explode("\t", $b);
        $pa = [$clsPos[$ca] ?? 999, $divPos[$da] ?? 999];
        $pb = [$clsPos[$cb] ?? 999, $divPos[$db] ?? 999];
        if (!RES_AGE_FIRST) { $pa = array_reverse($pa); $pb = array_reverse($pb); }
        return $pa <=> $pb;
    });
    $out = [];
    foreach ($keys as $k) {
        [$cls, $div] = explode("\t", $k);
        $list = $groups[$k];
        usort($list, 'res_cmp');
        $out[] = ['title' => res_title($opt, $div, $cls), 'rows' => $list];
    }
    return $out;
}

// Qualifikation: eine Gruppe je Altersklasse und Bogenklasse
// Qualification: one group per age class and division
function res_qualification(int $to, array $rows): array {
    return res_groups($to, $rows);
}

// Mannschaften: Summe der besten Schützen je Mannschaft (M01, M02 ... in ianseo).
// Die Mannschaft wird zuerst aus allen ihren Schützen gebildet (jeder Schütze hat eigene Bogen- und
// Altersklasse) und dann nach Bogenklasse gruppiert (bei Gleichstand der Schützenzahl: erste Klasse).
// Teams: sum of the best archers per team (M01, M02 ... in ianseo). The team is built from all its archers
// first (each archer has own division and age class) and then grouped by division.
function res_teams(int $to, array $rows): array {
    $opt = ianseo_opts($to);
    $divPos = array_flip(array_keys($opt['div']));
    $teams = [];
    foreach ($rows as $r) {
        $code = trim((string)($r['StCode'] ?? ''));
        if (preg_match('/^M\d+$/', $code) === 1) $teams[$code][] = $r;
    }
    $groups = [];
    foreach ($teams as $members) {
        $cnt = [];
        foreach ($members as $m) { $d = (string)$m['EnDivision']; $cnt[$d] = ($cnt[$d] ?? 0) + 1; }
        arsort($cnt);                                       // häufigste Bogenklasse der Mannschaft / most common division
        $div = (string)array_key_first($cnt);
        $groups[$div][] = res_team_sum($members);
    }
    uksort($groups, fn($a, $b) => ($divPos[$a] ?? 999) <=> ($divPos[$b] ?? 999));
    $out = [];
    foreach ($groups as $div => $list) {
        usort($list, 'res_cmp');
        $out[] = ['title' => ($opt['div'][$div] ?? $div) . ' – Mannschaft', 'rows' => $list];
    }
    return $out;
}

// Eine Mannschaft: Ergebnisse der besten RES_TEAM_SIZE Schützen zählen
// One team: the results of the best RES_TEAM_SIZE archers count
function res_team_sum(array $members): array {
    usort($members, 'res_cmp');
    $t = ['QuScore' => 0, 'QuGold' => 0, 'QuXnine' => 0];
    for ($d = 1; $d <= RES_MAX_DIST; $d++) $t['QuD' . $d . 'Score'] = 0;
    foreach (array_slice($members, 0, RES_TEAM_SIZE) as $m)
        foreach (array_keys($t) as $k) $t[$k] += (int)($m[$k] ?? 0);
    $name = (string)preg_replace('/^\d+\s*-\s*/', '', trim((string)($members[0]['StName'] ?? '')));
    $t['name'] = $name !== '' ? $name : (string)$members[0]['StCode'];
    $cols = ['no' => fn($m) => (string)$m['CoCode'], 'club' => 'res_club', 'state' => 'res_state_of'];
    foreach ($cols as $key => $get) {
        $vals = [];
        foreach ($members as $m) {
            $v = trim((string)$get($m));
            if ($v !== '' && !in_array($v, $vals, true)) $vals[] = $v;
        }
        $t[$key] = implode(' / ', $vals);
    }
    $names = array_map(fn($m) => trim($m['EnFirstName'] . ' ' . $m['EnName']), $members);
    $t['members'] = implode('; ', $names);
    return $t;
}

// Sortierung: ianseo-Platz, sonst Ergebnis, 10er/10, X
// Order: ianseo rank, else score, tens, X
function res_cmp(array $a, array $b): int {
    $ra = (int)($a['QuClRank'] ?? 0) ?: 9999;
    $rb = (int)($b['QuClRank'] ?? 0) ?: 9999;
    return [$ra, -(int)$a['QuScore'], -(int)$a['QuGold'], -(int)$a['QuXnine']]
       <=> [$rb, -(int)$b['QuScore'], -(int)$b['QuGold'], -(int)$b['QuXnine']];
}

// Anzahl Durchgänge (Distanzen) einer Gruppe: höchste Distanz mit Ergebnis
// Number of distances in a group: highest distance that has a score
function res_dists(array $list): int {
    $n = 1;
    foreach ($list as $r)
        for ($d = RES_MAX_DIST; $d > $n; $d--)
            if ((int)($r['QuD' . $d . 'Score'] ?? 0) > 0) { $n = $d; break; }
    return $n;
}

// ---- Finals und Mannschaften direkt aus ianseo / finals and teams straight from ianseo ----------

function res_rows_q(string $sql, array $p): array {
    try { return iq($sql, $p)->fetchAll(); } catch (Throwable $x) { return []; }
}

// Bewerbe: Einzel (0) oder Mannschaft inkl. Mixed Team (1) / events: individual (0) or team incl. mixed team (1)
function res_events(int $to, int $team): array {
    $r = res_rows_q("SELECT * FROM Events WHERE EvTournament = ? AND EvTeamEvent = ? ORDER BY EvProgr, EvCode", [$to, $team]);
    return $r ?: res_rows_q("SELECT * FROM Events WHERE EvTournament = ? AND EvTeamEvent = ? ORDER BY EvCode", [$to, $team]);
}

function res_event_title(array $ev): string {
    $t = trim((string)($ev['EvEventName'] ?? ''));
    return $t !== '' ? $t : (string)$ev['EvCode'];
}

// Runde eines Matches nach Match-Nummer: [Reihenfolge, Beschriftung]; Gold und Bronze stehen gemeinsam in "Gold"
// Round of a match by match number: [order, label]; gold and bronze share the "Gold" column
function res_round(int $m): array {
    if ($m < 4) return [0, 'Gold'];
    if ($m < 8) return [1, '1/2'];
    if ($m < 16) return [2, '1/4'];
    if ($m < 32) return [3, '1/8'];
    if ($m < 64) return [4, '1/16'];
    if ($m < 128) return [5, '1/32'];
    return [6, '1/64'];
}
function res_round_label(int $order): string {
    return ['Gold', '1/2', '1/4', '1/8', '1/16', '1/32', '1/64'][$order] ?? (string)$order;
}

// Ergebnis eines Matches als Zelle: Pfeildurchschnitt (Gesamtwertung) bzw. Satzpunkte (Satzsystem)
// Result of one match as a cell: arrow average (cumulative scoring) or set points (set system)
function res_match_cell(array $ev, $score, $setScore, string $arrows): ?array {
    $score = (int)$score; $setScore = (int)$setScore;
    if ($score <= 0 && $setScore <= 0 && trim($arrows) === '') return null;
    if ((int)($ev['EvMatchMode'] ?? 0) === 1) return ['v' => $setScore, 'st' => 'FA'];
    $n = (int)($ev['EvFinEnds'] ?? 0) * (int)($ev['EvFinArrows'] ?? 0);
    if ($n <= 0) $n = strlen(trim($arrows));
    if ($n <= 0 || $score <= 0) return ['v' => $score, 'st' => 'FA'];
    $avg = $score / $n;
    return ['v' => round($avg, 3), 'st' => 'FD'];                // 3 Nachkommastellen / 3 decimal places
}

// Namensformat der Listen: FAMILIENNAME Vorname (ianseo: EnFirstName = Familienname) / list name format
function res_list_name(array $r): string {
    return trim(mb_strtoupper((string)$r['EnFirstName']) . ' ' . (string)$r['EnName']);
}

// Finals Einzel: je Bewerb Endreihung, Qualifikation (Ergebnis-Platz) und Runden / individual finals per event
function res_finals_ind(int $to): array {
    $out = [];
    foreach (res_events($to, 0) as $ev) {
        $code = (string)$ev['EvCode'];
        $rows = res_rows_q("SELECT i.IndId, i.IndRank, i.IndScore, i.IndRankFinal, e.EnName, e.EnFirstName,
                                   c.CoCode, c.CoName, c.CoNameComplete, qq.QuScore, qq.QuClRank, qq.QuGold, qq.QuXnine
                            FROM Individuals i JOIN Entries e ON e.EnId = i.IndId
                            LEFT JOIN Qualifications qq ON qq.QuId = e.EnId
                            LEFT JOIN Countries c ON c.CoId = e.EnCountry
                            WHERE i.IndTournament = ? AND i.IndEvent = ? AND i.IndRankFinal > 0
                            ORDER BY i.IndRankFinal, i.IndRank", [$to, $code]);
        if (!$rows) continue;
        $vals = []; $maxO = -1;
        foreach (res_rows_q("SELECT FinAthlete, FinMatchNo, FinScore, FinSetScore, FinArrowString FROM Finals
                             WHERE FinTournament = ? AND FinEvent = ? AND FinAthlete > 0", [$to, $code]) as $f) {
            $cell = res_match_cell($ev, $f['FinScore'], $f['FinSetScore'], (string)($f['FinArrowString'] ?? ''));
            if (!$cell) continue;
            [$o] = res_round((int)$f['FinMatchNo']);
            $vals[(int)$f['FinAthlete']][$o] = $cell;
            $maxO = max($maxO, $o);
        }
        // Quali-Ergebnis (aus den Qualifikationen) und Quali-Rang (ianseo-Rang, sonst Reihung nach Ergebnis)
        // Quali result (from the qualifications) and quali rank (ianseo rank, else order by result)
        $byScore = $rows;
        usort($byScore, fn($a, $b) => [-(int)$a['QuScore'], -(int)$a['QuGold'], -(int)$a['QuXnine']] <=> [-(int)$b['QuScore'], -(int)$b['QuGold'], -(int)$b['QuXnine']]);
        $pos = [];
        foreach ($byScore as $i => $r) $pos[(int)$r['IndId']] = $i + 1;
        $entries = [];
        foreach ($rows as $r) {
            $score = (int)$r['QuScore'] > 0 ? (int)$r['QuScore'] : (int)$r['IndScore'];
            $rank = (int)$r['IndRank'] > 0 ? (int)$r['IndRank'] : ((int)$r['QuClRank'] > 0 ? (int)$r['QuClRank'] : $pos[(int)$r['IndId']]);
            $entries[] = ['pos' => (int)$r['IndRankFinal'], 'name' => res_list_name($r), 'code' => (string)$r['CoCode'],
                'club' => res_club($r), 'quali' => $score . '-' . sprintf('%02d', $rank),
                'vals' => $vals[(int)$r['IndId']] ?? []];
        }
        $out[] = ['title' => res_event_title($ev), 'entries' => $entries, 'maxO' => $maxO];
    }
    return $out;
}

// Mitglieder einer Mannschaft (Finalmannschaft bzw. Qualifikationsmannschaft) / team members
function res_team_members(int $to, string $code, int $coId, int $sub, bool $fin): string {
    $q1 = "SELECT e.EnName, e.EnFirstName FROM TeamFinComponent f JOIN Entries e ON e.EnId = f.TfcId
           WHERE f.TfcTournament = ? AND f.TfcEvent = ? AND f.TfcCoId = ? AND f.TfcSubTeam = ? ORDER BY f.TfcOrder";
    $q2 = "SELECT e.EnName, e.EnFirstName FROM TeamComponent f JOIN Entries e ON e.EnId = f.TcId
           WHERE f.TcTournament = ? AND f.TcEvent = ? AND f.TcCoId = ? AND f.TcSubTeam = ? ORDER BY f.TcOrder";
    $list = $fin ? [$q1, $q2] : [$q2, $q1];
    foreach ($list as $sql) {
        $rows = res_rows_q($sql, [$to, $code, $coId, $sub]);
        if ($rows) return implode(' / ', array_map('res_list_name', $rows));
    }
    return '';
}

// Alle Mannschaften eines Bewerbs mit Verein und Quali-Ergebnis / all teams of one event
function res_team_list(int $to, array $ev): array {
    $code = (string)$ev['EvCode'];
    $sql = "SELECT t.TeCoId, t.TeSubTeam, t.TeScore, t.TeRank, t.TeGold, t.TeXnine, %s AS RankFinal, c.CoCode, c.CoName, c.CoNameComplete
            FROM Teams t LEFT JOIN Countries c ON c.CoId = t.TeCoId
            WHERE t.TeTournament = ? AND t.TeEvent = ? AND t.TeScore > 0";
    $rows = res_rows_q(sprintf($sql, 't.TeRankFinal') . " ORDER BY t.TeRank", [$to, $code]);
    if (!$rows) $rows = res_rows_q(sprintf($sql, '0') . " ORDER BY t.TeRank", [$to, $code]);
    $per = [];
    foreach ($rows as $r) $per[(int)$r['TeCoId']] = ($per[(int)$r['TeCoId']] ?? 0) + 1;
    $seen = [];
    foreach ($rows as &$r) {
        $co = (int)$r['TeCoId'];
        $seen[$co] = ($seen[$co] ?? 0) + 1;
        $r['label'] = res_club($r) . (($per[$co] ?? 1) > 1 ? ' ' . $seen[$co] : '');
    }
    unset($r);
    return $rows;
}

// Finals Mannschaft und Mixed Team / team and mixed team finals
function res_finals_team(int $to): array {
    $out = [];
    foreach (res_events($to, 1) as $ev) {
        $code = (string)$ev['EvCode'];
        $rows = array_values(array_filter(res_team_list($to, $ev), fn($r) => (int)$r['RankFinal'] > 0));
        if (!$rows) continue;
        usort($rows, fn($a, $b) => [(int)$a['RankFinal'], (int)$a['TeRank']] <=> [(int)$b['RankFinal'], (int)$b['TeRank']]);
        $vals = []; $maxO = -1;
        foreach (res_rows_q("SELECT TfTeam, TfSubTeam, TfMatchNo, TfScore, TfSetScore, TfArrowString FROM TeamFinals
                             WHERE TfTournament = ? AND TfEvent = ?", [$to, $code]) as $f) {
            $cell = res_match_cell($ev, $f['TfScore'], $f['TfSetScore'], (string)($f['TfArrowString'] ?? ''));
            if (!$cell) continue;
            [$o] = res_round((int)$f['TfMatchNo']);
            $vals[(int)$f['TfTeam'] . '-' . (int)$f['TfSubTeam']][$o] = $cell;
            $maxO = max($maxO, $o);
        }
        $entries = [];
        foreach ($rows as $r) {
            $entries[] = ['pos' => (int)$r['RankFinal'], 'name' => res_team_members($to, $code, (int)$r['TeCoId'], (int)$r['TeSubTeam'], true),
                'code' => (string)$r['CoCode'], 'club' => $r['label'], 'quali' => (int)$r['TeScore'] . '-' . sprintf('%02d', (int)$r['TeRank']),
                'vals' => $vals[(int)$r['TeCoId'] . '-' . (int)$r['TeSubTeam']] ?? []];
        }
        $out[] = ['title' => res_event_title($ev), 'entries' => $entries, 'maxO' => $maxO];
    }
    return $out;
}

// Qualifikation der Mannschaften je Bewerb / team qualification per event
function res_team_qual(int $to): array {
    $out = [];
    foreach (res_events($to, 1) as $ev) {
        $rows = res_team_list($to, $ev);
        if (!$rows) continue;
        foreach ($rows as &$r) $r['members'] = res_team_members($to, (string)$ev['EvCode'], (int)$r['TeCoId'], (int)$r['TeSubTeam'], false);
        unset($r);
        $out[] = ['title' => res_event_title($ev), 'rows' => $rows];
    }
    return $out;
}

// ---- Tabellenblätter / sheets ------------------------------------------------

function res_person(array $r): array {
    $name = trim($r['EnFirstName'] . ' ' . $r['EnName']);
    return [(string)$r['EnCode'], $name, (string)$r['CoCode'], res_club($r), res_state_of($r)];
}

// Blatt Qualifikation / qualification sheet
function res_sheet_qual(array $groups, array $lab): array {
    $maxD = 1;
    foreach ($groups as $g) $maxD = max($maxD, res_dists($g['rows']));
    $cols = [1.6, 2.4, 5.2, 2.2, 6.4, 1.6];
    for ($d = 1; $d <= $maxD; $d++) $cols[] = 2.0;
    array_push($cols, 2.2, 1.6, 1.6);
    $rows = [];
    foreach ($groups as $g) {
        $n = res_dists($g['rows']);
        $head = ['Platz', 'Lizenznummer', 'Name', 'Vereinsnr.', 'Verein', 'BL'];
        for ($d = 1; $d <= $n; $d++) $head[] = $d . ' DG';
        array_push($head, 'Gesamt', $lab['names'][0], $lab['names'][1]);
        $rows[] = ['st' => 'G', 'cells' => [$g['title']]];
        $rows[] = ['st' => 'H', 'cells' => $head];
        $place = 0;
        foreach ($g['rows'] as $r) {
            $place++;
            $rank = (int)($r['QuClRank'] ?? 0) ?: $place;
            $cells = array_merge([$rank], res_person($r));
            for ($d = 1; $d <= $n; $d++) $cells[] = (int)($r['QuD' . $d . 'Score'] ?? 0);
            array_push($cells, (int)$r['QuScore'], ...res_pair($r['QuGold'] ?? 0, $r['QuXnine'] ?? 0, $lab));
            $rows[] = ['st' => 'T', 'cells' => $cells];
        }
        $rows[] = ['st' => 'B', 'cells' => []];
    }
    return ['name' => 'Qualifikation', 'cols' => $cols, 'rows' => $rows];
}

// Blatt Mannschaften / team sheet
function res_sheet_team(array $groups, array $lab): array {
    $maxD = 1;
    foreach ($groups as $g) $maxD = max($maxD, res_dists($g['rows']));
    $cols = [1.6, 6.0, 2.2, 5.0, 1.6, 9.0];
    for ($d = 1; $d <= $maxD; $d++) $cols[] = 2.0;
    array_push($cols, 2.2, 1.6, 1.6);
    $rows = [];
    foreach ($groups as $g) {
        $n = res_dists($g['rows']);
        $head = ['Platz', 'Mannschaft', 'Vereinsnr.', 'Verein', 'BL', 'Schützen'];
        for ($d = 1; $d <= $n; $d++) $head[] = $d . ' DG';
        array_push($head, 'Gesamt', $lab['names'][0], $lab['names'][1]);
        $rows[] = ['st' => 'G', 'cells' => [$g['title']]];
        $rows[] = ['st' => 'H', 'cells' => $head];
        $place = 0; $rank = 0; $last = null;
        foreach ($g['rows'] as $t) {
            $place++;
            $key = [$t['QuScore'], $t['QuGold'], $t['QuXnine']];
            if ($key !== $last) $rank = $place;      // gleiches Ergebnis = gleicher Platz / same result = same place
            $last = $key;
            $cells = [$rank, $t['name'], $t['no'], $t['club'], $t['state'], $t['members']];
            for ($d = 1; $d <= $n; $d++) $cells[] = (int)$t['QuD' . $d . 'Score'];
            array_push($cells, $t['QuScore'], ...res_pair($t['QuGold'], $t['QuXnine'], $lab));
            $rows[] = ['st' => 'T', 'cells' => $cells];
        }
        $rows[] = ['st' => 'B', 'cells' => []];
    }
    return ['name' => 'Mannschaften', 'cols' => $cols, 'rows' => $rows];
}

// Finals-Liste im Listenformat (Titel, Pos., Athlet, Land / Verein, Quali, Runden bis Gold)
// Finals list in list format (title, pos., athlete, country / club, quali, rounds up to gold)
function res_sheet_finals(string $name, string $head, array $blocks): array {
    $maxR = 0;
    foreach ($blocks as $b) $maxR = max($maxR, $b['maxO'] + 1);
    $cols = [1.4, 7.0, 1.5, 6.4, 2.4];
    for ($i = 0; $i < $maxR; $i++) $cols[] = 1.9;
    $rows = [];
    foreach ($blocks as $b) {
        $r = $b['maxO'] + 1;                                  // Rundenspalten dieses Bewerbs / round columns of this event
        $lead = array_fill(0, $maxR - $r, null);              // Gold bleibt ganz rechts / gold stays at the far right
        $rows[] = ['st' => 'F', 'cells' => [['v' => $b['title'], 'st' => 'FT', 'span' => 5 + $maxR]]];
        $h = [['v' => 'Pos.', 'st' => 'FH'], ['v' => $head, 'st' => 'FH'], ['v' => 'Land / Verein', 'st' => 'FH', 'span' => 2], ['v' => 'Quali', 'st' => 'FH']];
        array_push($h, ...$lead);
        for ($o = $b['maxO']; $o >= 0; $o--) $h[] = ['v' => res_round_label($o), 'st' => 'FH'];
        $rows[] = ['st' => 'F', 'cells' => $h];
        foreach ($b['entries'] as $e) {
            $c = [['v' => $e['pos'], 'st' => 'FP'], ['v' => $e['name'], 'st' => 'FN'], ['v' => $e['code'], 'st' => 'FR'],
                  ['v' => $e['club'], 'st' => 'FN'], ['v' => $e['quali'], 'st' => 'FC']];
            array_push($c, ...$lead);
            for ($o = $b['maxO']; $o >= 0; $o--) $c[] = $e['vals'][$o] ?? ['v' => '', 'st' => 'FA'];
            $rows[] = ['st' => 'F', 'cells' => $c];
        }
        $rows[] = ['st' => 'B', 'cells' => []];
    }
    return ['name' => $name, 'cols' => $cols, 'rows' => $rows];
}

// Blatt Mannschaften (Qualifikation) aus ianseo, inkl. Mixed Team / team qualification sheet from ianseo
function res_sheet_teamq(array $groups, array $lab): array {
    $cols = [1.6, 6.4, 11.0, 2.2, 1.8, 1.8];
    $rows = [];
    foreach ($groups as $g) {
        $rows[] = ['st' => 'G', 'cells' => [$g['title']]];
        $rows[] = ['st' => 'H', 'cells' => ['Platz', 'Mannschaft', 'Schützen', 'Gesamt', $lab['names'][0], $lab['names'][1]]];
        foreach ($g['rows'] as $r) {
            $rows[] = ['st' => 'T', 'cells' => array_merge([(int)$r['TeRank'], $r['label'], $r['members'], (int)$r['TeScore']],
                res_pair($r['TeGold'], $r['TeXnine'], $lab))];
        }
        $rows[] = ['st' => 'B', 'cells' => []];
    }
    return ['name' => 'Mannschaften', 'cols' => $cols, 'rows' => $rows];
}

// Letzte zwei Spalten: outdoor "X" und "10", indoor "10" und "9" (Reihenfolge absteigend).
// Beschriftung und Zählung kommen aus den ianseo-Turniereinstellungen ("Gold" = QuGold, "X/Neun" = QuXnine).
// Zählt ianseo die X zu den Zehnern (z. B. "10+X"), werden sie für die Spalte "10" abgezogen.
// Last two columns: outdoor "X" and "10", indoor "10" and "9" (descending). Label and count come from the
// ianseo tournament settings; if ianseo counts the X within the tens ("10+X") they are subtracted for "10".
function res_labels(int $to): array {
    $g = ''; $x = '';
    try {
        $r = iq("SELECT ToGolds, ToXNine FROM Tournament WHERE ToId = ?", [$to])->fetch();
        if ($r) { $g = trim((string)$r['ToGolds']); $x = trim((string)$r['ToXNine']); }
    } catch (Throwable $e) {}
    if ($g === '' && $x === '') $x = 'X';
    if (stripos($g . $x, 'x') !== false) {
        $xs = preg_match('/^x$/i', $g) && !preg_match('/^x$/i', $x) ? 'gold' : 'xnine';
        $other = $xs === 'xnine' ? $g : $x;
        return ['out' => true, 'xs' => $xs, 'sub' => stripos($other, 'x') !== false, 'names' => ['X', '10']];
    }
    $flip = is_numeric($g) && is_numeric($x) && (float)$x > (float)$g;
    return ['out' => false, 'flip' => $flip, 'names' => $flip ? [$x, $g] : [$g !== '' ? $g : '10', $x !== '' ? $x : '9']];
}

// Werte der letzten beiden Spalten aus Gold- und X/Neun-Zählung / values of the last two columns
function res_pair($gold, $xnine, array $lab): array {
    $gold = (int)$gold; $xnine = (int)$xnine;
    if ($lab['out']) {
        $xv = $lab['xs'] === 'xnine' ? $xnine : $gold;
        $ov = $lab['xs'] === 'xnine' ? $gold : $xnine;
        return [$xv, $lab['sub'] ? max(0, $ov - $xv) : $ov];
    }
    return $lab['flip'] ? [$xnine, $gold] : [$gold, $xnine];
}

// Hinweis, falls es Mannschaftsschützen gibt, aber keine Mannschaft ausgewertet werden konnte
// Note if team archers exist but no team could be ranked
function res_team_note(int $to): string {
    if (!res_has_state()) return 'Mannschaften nicht auswertbar: In ianseo fehlt das Feld EnCountry2 (zweites Land).';
    try {
        $base = "FROM Entries e JOIN Countries s ON s.CoId = e.EnCountry2 WHERE e.EnTournament = ? AND s.CoCode REGEXP '^M[0-9]+$'";
        $all = (int)iq("SELECT COUNT(*) " . $base, [$to])->fetchColumn();
        if ($all === 0) return '';
        $sc = (int)iq("SELECT COUNT(*) " . $base . " AND EXISTS (SELECT 1 FROM Qualifications z WHERE z.QuId = e.EnId AND z.QuScore > 0)", [$to])->fetchColumn();
        return $sc === 0 ? 'Mannschaften angemeldet (' . $all . ' Schützen), aber noch ohne Ergebnis in ianseo.' : '';
    } catch (Throwable $e) { return ''; }
}

// Alle Blätter eines Turniers / all sheets of one tournament
function res_sheets(int $to): array {
    $lab = res_labels($to);
    $rows = res_rows($to);
    $sheets = [res_sheet_qual(res_qualification($to, $rows), $lab)];
    $tq = res_team_qual($to);                                 // Mannschaften und Mixed Team aus ianseo / teams and mixed team from ianseo
    if ($tq) {
        $sheets[] = res_sheet_teamq($tq, $lab);
    } else {                                                  // sonst Mannschaften der Anmeldeplattform (M01 ...) / else platform teams
        $teams = res_teams($to, $rows);
        if ($teams) $sheets[] = res_sheet_team($teams, $lab);
        elseif (($note = res_team_note($to)) !== '')
            $sheets[] = ['name' => 'Mannschaften', 'cols' => [24.0], 'rows' => [['st' => 'G', 'cells' => ['Mannschaften']], ['st' => 'T', 'cells' => [$note]]]];
    }
    if ($fi = res_finals_ind($to)) $sheets[] = res_sheet_finals('Finale Einzel', 'Athlet', $fi);
    if ($ft = res_finals_team($to)) $sheets[] = res_sheet_finals('Finale Mannschaft', 'Mannschaft', $ft);
    return $sheets;
}

// ---- ODS schreiben / write ODS -----------------------------------------------

function ods_x(string $s): string {
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? '';
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

// Blattname: keine verbotenen Zeichen, höchstens 31 Zeichen, eindeutig
// Sheet name: no forbidden characters, 31 characters at most, unique
function ods_name(string $n, array &$used): string {
    $n = trim((string)preg_replace('/[\[\]*?:\/\\\\\']/', ' ', $n));
    $n = mb_substr($n !== '' ? $n : 'Blatt', 0, 31);
    $base = $n; $i = 1;
    while (in_array(mb_strtolower($n), $used, true)) { $i++; $n = mb_substr($base, 0, 28) . ' ' . $i; }
    $used[] = mb_strtolower($n);
    return $n;
}

const ODS_NS = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" '
    . 'xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" '
    . 'xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" '
    . 'xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" '
    . 'xmlns:fo="urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0" '
    . 'xmlns:dc="http://purl.org/dc/elements/1.1/" '
    . 'xmlns:number="urn:oasis:names:tc:opendocument:xmlns:datastyle:1.0" '
    . 'xmlns:meta="urn:oasis:names:tc:opendocument:xmlns:meta:1.0"';

// styles.xml: Kopfzeile (Titel, Verein, Ort, Datum) und Fußzeile (Seitenzahlen, Kontakt)
// styles.xml: header (title, club, place, date) and footer (page numbers, contact)
function ods_styles(string $title, string $line2, string $contact): string {
    $head = '<text:p text:style-name="Hd1">' . ods_x($title) . '</text:p>'
          . '<text:p text:style-name="Hd2">' . ods_x($line2) . '</text:p>';
    $foot = '<text:p text:style-name="Hd2"><text:sheet-name/> – Seite <text:page-number/>'
          . ' von <text:page-count/>' . ($contact !== '' ? ' · ' . ods_x($contact) : '') . '</text:p>';
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<office:document-styles ' . ODS_NS . ' office:version="1.2"><office:styles>'
        . '<style:style style:name="Hd1" style:family="paragraph">'
        . '<style:paragraph-properties fo:text-align="center"/>'
        . '<style:text-properties fo:font-size="14pt" fo:font-weight="bold"/></style:style>'
        . '<style:style style:name="Hd2" style:family="paragraph">'
        . '<style:paragraph-properties fo:text-align="center"/>'
        . '<style:text-properties fo:font-size="10pt"/></style:style>'
        . '</office:styles><office:automatic-styles>'
        . '<style:page-layout style:name="pm1"><style:page-layout-properties fo:page-width="29.7cm"'
        . ' fo:page-height="21cm" style:print-orientation="landscape" fo:margin-top="0.8cm"'
        . ' fo:margin-bottom="0.8cm" fo:margin-left="1.2cm" fo:margin-right="1.2cm"/>'
        . '<style:header-style><style:header-footer-properties fo:min-height="1cm"'
        . ' fo:margin-bottom="0.3cm"/></style:header-style>'
        . '<style:footer-style><style:header-footer-properties fo:min-height="0.6cm"'
        . ' fo:margin-top="0.3cm"/></style:footer-style></style:page-layout>'
        . '</office:automatic-styles><office:master-styles>'
        . '<style:master-page style:name="Default" style:page-layout-name="pm1">'
        . '<style:header>' . $head . '</style:header><style:footer>' . $foot . '</style:footer>'
        . '</style:master-page></office:master-styles></office:document-styles>';
}

// Zellstile: G = Gruppenzeile, H = Spaltenkopf, T = Datenzeile
// Cell styles: G = group row, H = column head, T = data row
function ods_cell_styles(): string {
    $pad = 'fo:padding="0.05cm"';
    return '<number:number-style style:name="N3"><number:number number:decimal-places="3" number:min-integer-digits="1"/></number:number-style>'
        . '<style:style style:name="ta1" style:family="table" style:master-page-name="Default">'
        . '<style:table-properties table:display="true" style:writing-mode="lr-tb"/></style:style>'
        . '<style:style style:name="ceG" style:family="table-cell">'
        . '<style:table-cell-properties fo:background-color="#e0f1f3" ' . $pad . '/>'
        . '<style:text-properties fo:font-weight="bold" fo:font-size="11pt"/></style:style>'
        . '<style:style style:name="ceH" style:family="table-cell">'
        . '<style:table-cell-properties fo:border="0.5pt solid #000000" fo:background-color="#f2f2f2" '
        . $pad . ' fo:wrap-option="wrap"/><style:text-properties fo:font-weight="bold"/></style:style>'
        . '<style:style style:name="ceT" style:family="table-cell">'
        . '<style:table-cell-properties fo:border="0.5pt solid #999999" ' . $pad . '/></style:style>'
        . ods_fstyle('FT', '#d9d9d9', 'center', '<style:text-properties fo:font-weight="bold" fo:font-size="14pt"/>')
        . ods_fstyle('FH', '#f2f2f2', 'center', '<style:text-properties fo:font-weight="bold"/>')
        . ods_fstyle('FP', '', 'center', '<style:text-properties fo:font-weight="bold"/>')
        . ods_fstyle('FN', '', 'start', '')
        . ods_fstyle('FR', '', 'end', '')
        . ods_fstyle('FC', '', 'center', '')
        . ods_fstyle('FA', '', 'center', '<style:text-properties fo:font-size="9pt"/>')
        . ods_fstyle('FD', '', 'center', '<style:text-properties fo:font-size="9pt"/>', 'N3');
}

// Zellstil für die Finals-Listen (Rahmen, optional Hintergrund, Ausrichtung) / cell style for the finals lists
function ods_fstyle(string $n, string $bg, string $align, string $text, string $fmt = ''): string {
    return '<style:style style:name="ce' . $n . '" style:family="table-cell"' . ($fmt !== '' ? ' style:data-style-name="' . $fmt . '"' : '') . '><style:table-cell-properties fo:border="0.5pt solid #000000" '
        . 'fo:padding="0.05cm" fo:wrap-option="wrap"' . ($bg !== '' ? ' fo:background-color="' . $bg . '"' : '') . '/>'
        . '<style:paragraph-properties fo:text-align="' . $align . '"/>' . $text . '</style:style>';
}

// Freie Zelle: ['v' => Wert, 'st' => Stil, 'span' => Spalten, 't' => Anzeigetext bei Zahlen]
// Free cell: ['v' => value, 'st' => style, 'span' => columns, 't' => display text for numbers]
function ods_cellx(array $c): string {
    $st = (string)($c['st'] ?? 'T'); $v = $c['v'] ?? '';
    if (isset($c['t']))
        $x = '<table:table-cell table:style-name="ce' . $st . '" office:value-type="float" office:value="' . $v . '"><text:p>' . ods_x((string)$c['t']) . '</text:p></table:table-cell>';
    else $x = ods_cell($st, $v);
    $span = (int)($c['span'] ?? 1);
    if ($span > 1)
        $x = str_replace('<table:table-cell ', '<table:table-cell table:number-columns-spanned="' . $span . '" ', $x) . str_repeat('<table:covered-table-cell/>', $span - 1);
    return $x;
}

function ods_cell(string $style, $v): string {
    $s = ' table:style-name="ce' . $style . '"';
    if (is_int($v) || is_float($v))
        return '<table:table-cell' . $s . ' office:value-type="float" office:value="' . $v . '"><text:p>' . $v . '</text:p></table:table-cell>';
    return '<table:table-cell' . $s . ' office:value-type="string"><text:p>' . ods_x((string)$v) . '</text:p></table:table-cell>';
}

function ods_sheet(array $s, string $name, array &$colStyles): string {
    $x = '<table:table table:name="' . ods_x($name) . '" table:style-name="ta1">';
    foreach ($s['cols'] as $w) {
        $k = 'co' . (int)round($w * 10);
        $colStyles[$k] = $w;
        $x .= '<table:table-column table:style-name="' . $k . '"/>';
    }
    $n = count($s['cols']);
    foreach ($s['rows'] as $r) {
        if ($r['st'] === 'B') { $x .= '<table:table-row/>'; continue; }
        $x .= '<table:table-row>';
        if ($r['st'] === 'G') {      // Gruppenzeile über alle Spalten / group row across all columns
            $x .= str_replace('<table:table-cell ', '<table:table-cell table:number-columns-spanned="' . $n . '" ', ods_cell('G', $r['cells'][0]));
            $x .= str_repeat('<table:covered-table-cell/>', $n - 1);
        } else {
            foreach ($r['cells'] as $v) $x .= is_array($v) ? ods_cellx($v) : ($v === null ? '<table:table-cell/>' : ods_cell($r['st'], $v));
        }
        $x .= '</table:table-row>';
    }
    return $x . '</table:table>';
}

function ods_content(array $sheets): string {
    $used = []; $colStyles = []; $body = '';
    foreach ($sheets as $s) $body .= ods_sheet($s, ods_name($s['name'], $used), $colStyles);
    $cs = '';
    foreach ($colStyles as $k => $w)
        $cs .= '<style:style style:name="' . $k . '" style:family="table-column">'
             . '<style:table-column-properties style:column-width="' . $w . 'cm"/></style:style>';
    return '<?xml version="1.0" encoding="UTF-8"?><office:document-content ' . ODS_NS . ' office:version="1.2">'
        . '<office:automatic-styles>' . ods_cell_styles() . $cs . '</office:automatic-styles>'
        . '<office:body><office:spreadsheet>' . $body . '</office:spreadsheet></office:body></office:document-content>';
}

// Fertige ODS-Datei als Text (Bytes). $meta: title, line2, contact
// Finished ODS file as a string (bytes). $meta: title, line2, contact
function ods_build(array $meta, array $sheets): string {
    $mime = 'application/vnd.oasis.opendocument.spreadsheet';
    $manifest = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2">'
        . '<manifest:file-entry manifest:full-path="/" manifest:media-type="' . $mime . '"/>'
        . '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
        . '<manifest:file-entry manifest:full-path="styles.xml" manifest:media-type="text/xml"/>'
        . '<manifest:file-entry manifest:full-path="meta.xml" manifest:media-type="text/xml"/></manifest:manifest>';
    $info = '<?xml version="1.0" encoding="UTF-8"?><office:document-meta ' . ODS_NS . ' office:version="1.2">'
        . '<office:meta><dc:title>' . ods_x($meta['title']) . '</dc:title>'
        . '<meta:creation-date>' . date('Y-m-d\TH:i:s') . '</meta:creation-date></office:meta></office:document-meta>';
    $tmp = tempnam(sys_get_temp_dir(), 'ods');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $zip->addFromString('mimetype', $mime);                 // muss die erste Datei sein, ohne Kompression / must be the first file, stored
    $zip->setCompressionName('mimetype', ZipArchive::CM_STORE);
    $zip->addFromString('META-INF/manifest.xml', $manifest);
    $zip->addFromString('content.xml', ods_content($sheets));
    $zip->addFromString('styles.xml', ods_styles($meta['title'], $meta['line2'], $meta['contact']));
    $zip->addFromString('meta.xml', $info);
    $zip->close();
    $bytes = (string)file_get_contents($tmp);
    unlink($tmp);
    return $bytes;
}

// Kopfzeilen-Daten eines Turniers: Titel, "Verein | Ort | Datum", Kontakt (E-Mail der Organisationsleitung)
// Header data of a tournament: title, "club | place | date", contact (organiser e-mail)
function res_meta(array $ev): array {
    [$date, $where, $org] = event_when_where($ev);
    $o = owner_of($ev);
    $mail = $o && trim((string)$o['email']) !== '' ? trim((string)$o['email']) : '';
    return [
        'title' => (string)$ev['title'],
        'line2' => implode(' | ', array_filter([$org, $where, $date], fn($v) => $v !== '')),
        'contact' => $mail !== '' ? 'Organisation: ' . $mail : '',
    ];
}
