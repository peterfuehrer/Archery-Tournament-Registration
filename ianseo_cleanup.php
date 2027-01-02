<?php
/* RevStand 20270102-v10.3 */
/* Aufräum-Skript: entfernt halb angelegte (oder beliebige) Turniere samt allen Daten aus der ianseo-Datenbank.
 * Ablauf: in den Ordner der Anmeldeplattform legen, im Backend als Administrator anmelden, dann ianseo_cleanup.php aufrufen.
 * Danach die Datei wieder löschen. Vorher ein Datenbank-Backup machen! */
require __DIR__ . '/lib.php';
if (role() !== 'admin') { http_response_code(403); exit('Nur für Administratoren (bitte zuerst im Backend anmelden).'); }

// Alle Tabellen mit einer Spalte "...Tournament" (ianseo-Schema), ohne die Tabellen der Anmeldeplattform (reg_...)
function cleanup_targets(): array {
    return iq("SELECT c.TABLE_NAME t, c.COLUMN_NAME c FROM information_schema.COLUMNS c
              JOIN information_schema.TABLES x ON x.TABLE_SCHEMA = c.TABLE_SCHEMA AND x.TABLE_NAME = c.TABLE_NAME AND x.TABLE_TYPE = 'BASE TABLE'
              WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME LIKE '%Tournament' AND c.TABLE_NAME NOT LIKE 'reg\\_%'
              ORDER BY c.TABLE_NAME")->fetchAll();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    post_guard();
    $id = (int)($_POST['id'] ?? 0);
    $t = $id > 0 ? iq("SELECT ToId, ToName FROM Tournament WHERE ToId=?", [$id])->fetch() : false;
    if (!$t) { flash('Turnier nicht gefunden.', 'err'); go('ianseo_cleanup.php'); }
    if (q("SELECT 1 FROM reg_events WHERE to_id=?", [$id])->fetch()) {
        flash('Das Turnier ist in der Anmeldeplattform angelegt – bitte dort zuerst im Backend entfernen.', 'err'); go('ianseo_cleanup.php');
    }
    $rows = 0; $tables = [];
    try {
        // Tabellen ohne eigene Turnier-Spalte zuerst (hängen an den Teilnehmern)
        $rows += iq("DELETE FROM Qualifications WHERE QuId IN (SELECT EnId FROM Entries WHERE EnTournament=?)", [$id])->rowCount();
        foreach (cleanup_targets() as $x) {
            $n = iq("DELETE FROM `{$x['t']}` WHERE `{$x['c']}`=?", [$id])->rowCount();
            if ($n) $tables[] = $x['t'] . ' (' . $n . ')';
            $rows += $n;
        }
        $rows += iq("DELETE FROM Tournament WHERE ToId=?", [$id])->rowCount();
        flash('Turnier ' . $id . ' entfernt: ' . $rows . ' Datensätze' . ($tables ? ' – ' . implode(', ', $tables) : '') . '.');
    } catch (Throwable $x) { flash('Fehler: ' . $x->getMessage(), 'err'); }
    go('ianseo_cleanup.php');
}

page_head('ianseo aufräumen', '<a class="navl" href="admin.php">Zum Backend</a>');
echo '<h2>ianseo aufräumen</h2><p class="info">Entfernt das gewählte Turnier mit allen zugehörigen Daten endgültig aus der ianseo-Datenbank. Vorher ein Backup machen! Diese Datei danach löschen.</p>';
echo '<div class="box scroll"><table><thead><tr><th>ID</th><th>Code</th><th>Name</th><th>Datum</th><th>Teilnehmer</th><th>Status</th><th></th></tr></thead><tbody>';
foreach (iq("SELECT ToId, ToCode, ToName, ToWhenFrom, ToWhenTo FROM Tournament ORDER BY ToId")->fetchAll() as $r) {
    $n = (int)iq("SELECT COUNT(*) FROM Entries WHERE EnTournament=?", [$r['ToId']])->fetchColumn();
    $used = (bool)q("SELECT 1 FROM reg_events WHERE to_id=?", [$r['ToId']])->fetch();
    $from = (string)$r['ToWhenFrom'];
    $empty = trim((string)$r['ToName']) === '' || trim((string)$r['ToCode']) === '' || $from === '' || str_starts_with($from, '0000');
    echo '<tr><td>' . (int)$r['ToId'] . '</td><td>' . e($r['ToCode']) . '</td><td>' . e($r['ToName'] !== '' ? $r['ToName'] : '–') . '</td><td>' . e($from . ' – ' . $r['ToWhenTo']) . '</td><td>' . $n . '</td><td>'
       . ($used ? '<span class="tag paid">in der Anmeldeplattform</span>' : ($empty ? '<span class="tag open">unvollständig</span>' : '')) . '</td><td>';
    if (!$used) {
        $ask = 'Turnier ' . $r['ToId'] . ' (' . ($r['ToName'] !== '' ? $r['ToName'] : 'ohne Namen') . ') mit allen Daten endgültig löschen?';
        echo '<form method="post" class="inl">' . tf() . '<input type="hidden" name="id" value="' . (int)$r['ToId'] . '"><button class="sm dng" onclick="return confirm(' . e(json_encode($ask, JSON_UNESCAPED_UNICODE)) . ')">Löschen</button></form>';
    }
    echo '</td></tr>';
}
echo '</tbody></table></div>';
page_foot();
