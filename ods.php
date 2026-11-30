<?php
/* Turnier-Anmeldeplattform für ianseo – Copyright (C) 2026 Peter Führer – GNU AGPLv3 (OSI-approved), siehe LICENSE – Version 2026.11.30-3 */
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
    if ($has === null) $has = (bool)q("SHOW COLUMNS FROM Entries LIKE 'EnCountry2'")->fetch();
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
    return q($sql, [$to])->fetchAll();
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

// Mannschaften: Summe der besten Schützen je Mannschaft (M01, M02 ... in ianseo)
// Teams: sum of the best archers per team (M01, M02 ... in ianseo)
function res_teams(int $to, array $rows): array {
    $mine = array_filter($rows, fn($r) => preg_match('/^M\d+$/', trim((string)($r['StCode'] ?? ''))) === 1);
    $out = [];
    foreach (res_groups($to, $mine) as $g) {
        $teams = [];
        foreach ($g['rows'] as $r) $teams[(string)$r['StCode']][] = $r;
        $list = [];
        foreach ($teams as $members) $list[] = res_team_sum($members);
        usort($list, 'res_cmp');
        $out[] = ['title' => $g['title'], 'rows' => $list];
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

// Finals: Endreihung je Bewerb (nur wenn ianseo sie berechnet hat)
// Finals: final ranking per event (only if ianseo has calculated it)
function res_finals(int $to): array {
    $st = res_has_state();
    $sql = "SELECT v.EvCode, v.EvEventName, i.IndRankFinal, e.EnCode, e.EnName, e.EnFirstName,
                   c.CoCode, c.CoName, c.CoNameComplete, qq.QuScore"
         . ($st ? ", s.CoCode AS StCode" : "")
         . " FROM Events v"
         . " JOIN Individuals i ON i.IndEvent = v.EvCode AND i.IndTournament = v.EvTournament"
         . " JOIN Entries e ON e.EnId = i.IndId"
         . " LEFT JOIN Qualifications qq ON qq.QuId = e.EnId"
         . " LEFT JOIN Countries c ON c.CoId = e.EnCountry"
         . ($st ? " LEFT JOIN Countries s ON s.CoId = e.EnCountry2" : "")
         . " WHERE v.EvTournament = ? AND v.EvTeamEvent = 0 AND i.IndRankFinal > 0"
         . " ORDER BY v.EvCode, i.IndRankFinal";
    try { $rows = q($sql, [$to])->fetchAll(); } catch (Throwable $x) { return []; }
    $out = [];
    foreach ($rows as $r) {
        $c = (string)$r['EvCode'];
        $out[$c]['title'] = trim((string)$r['EvEventName']) !== '' ? (string)$r['EvEventName'] : $c;
        $out[$c]['rows'][] = $r;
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
        array_push($head, 'Gesamt', $lab[0], $lab[1]);
        $rows[] = ['st' => 'G', 'cells' => [$g['title']]];
        $rows[] = ['st' => 'H', 'cells' => $head];
        $place = 0;
        foreach ($g['rows'] as $r) {
            $place++;
            $rank = (int)($r['QuClRank'] ?? 0) ?: $place;
            $cells = array_merge([$rank], res_person($r));
            for ($d = 1; $d <= $n; $d++) $cells[] = (int)($r['QuD' . $d . 'Score'] ?? 0);
            array_push($cells, (int)$r['QuScore'], (int)$r['QuGold'], (int)$r['QuXnine']);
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
        array_push($head, 'Gesamt', $lab[0], $lab[1]);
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
            array_push($cells, $t['QuScore'], $t['QuGold'], $t['QuXnine']);
            $rows[] = ['st' => 'T', 'cells' => $cells];
        }
        $rows[] = ['st' => 'B', 'cells' => []];
    }
    return ['name' => 'Mannschaften', 'cols' => $cols, 'rows' => $rows];
}

// Ein Blatt je Finalbewerb / one sheet per final event
function res_sheet_final(string $code, array $f): array {
    $cols = [1.6, 2.4, 5.2, 2.2, 6.4, 1.6, 2.6];
    $head = ['Platz', 'Lizenznummer', 'Name', 'Vereinsnr.', 'Verein', 'BL', 'Qualifikation'];
    $rows = [['st' => 'G', 'cells' => [$f['title']]], ['st' => 'H', 'cells' => $head]];
    foreach ($f['rows'] as $r) {
        $cells = array_merge([(int)$r['IndRankFinal']], res_person($r), [(int)$r['QuScore']]);
        $rows[] = ['st' => 'T', 'cells' => $cells];
    }
    return ['name' => 'Finale ' . $code, 'cols' => $cols, 'rows' => $rows];
}

// Beschriftung der letzten Spalten: 10 und X (outdoor) bzw. 10 und 9 (indoor), wie in ianseo eingestellt
// Labels of the last columns: 10 and X (outdoor) or 10 and 9 (indoor), as set in ianseo
function res_labels(int $to): array {
    $x = 'X';
    try {
        $v = trim((string)q("SELECT ToXNine FROM Tournament WHERE ToId = ?", [$to])->fetchColumn());
        if ($v !== '') $x = mb_substr($v, 0, 6);
    } catch (Throwable $e) {}
    return ['10', $x];
}

// Alle Blätter eines Turniers / all sheets of one tournament
function res_sheets(int $to): array {
    $lab = res_labels($to);
    $rows = res_rows($to);
    $sheets = [res_sheet_qual(res_qualification($to, $rows), $lab)];
    $teams = res_teams($to, $rows);
    if ($teams) $sheets[] = res_sheet_team($teams, $lab);
    foreach (res_finals($to) as $code => $f) $sheets[] = res_sheet_final((string)$code, $f);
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
    return '<style:style style:name="ta1" style:family="table" style:master-page-name="Default">'
        . '<style:table-properties table:display="true" style:writing-mode="lr-tb"/></style:style>'
        . '<style:style style:name="ceG" style:family="table-cell">'
        . '<style:table-cell-properties fo:background-color="#e0f1f3" ' . $pad . '/>'
        . '<style:text-properties fo:font-weight="bold" fo:font-size="11pt"/></style:style>'
        . '<style:style style:name="ceH" style:family="table-cell">'
        . '<style:table-cell-properties fo:border="0.5pt solid #000000" fo:background-color="#f2f2f2" '
        . $pad . ' fo:wrap-option="wrap"/><style:text-properties fo:font-weight="bold"/></style:style>'
        . '<style:style style:name="ceT" style:family="table-cell">'
        . '<style:table-cell-properties fo:border="0.5pt solid #999999" ' . $pad . '/></style:style>';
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
            foreach ($r['cells'] as $v) $x .= ods_cell($r['st'], $v);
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
