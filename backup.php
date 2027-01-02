<?php
/* Turnier-Anmeldeplattform für ianseo – Copyright (C) 2026 Peter Führer – MIT-Lizenz, siehe LICENSE – RevStand 20270102-v10.3 */
// Datensicherung, Wiederherstellung und Umzug in eine eigene Datenbank. Nur Funktionen.
const BACKUP_SKIP = ['reg_ratelimit', 'reg_api_cache', 'reg_pwreset'];          // nur Zwischendaten

function reg_tables(PDO $p): array { return $p->query("SHOW TABLES LIKE 'reg\\_%'")->fetchAll(PDO::FETCH_COLUMN); }

// Struktur und Inhalt aller Plattform-Tabellen als SQL-Datei (eine INSERT-Anweisung je Zeile)
function backup_sql(string $file): void {
    $h = fopen($file, 'w');
    fwrite($h, "-- Backup Anmeldeplattform " . date('Y-m-d H:i:s') . ", Version " . APP_VERSION . "\nSET NAMES utf8mb4;\nSET SQL_MODE='';\nSET FOREIGN_KEY_CHECKS=0;\n");
    foreach (reg_tables(db()) as $t) {
        $create = db()->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
        fwrite($h, "\nDROP TABLE IF EXISTS `$t`;\n$create;\n");
        if (in_array($t, BACKUP_SKIP, true)) continue;
        foreach (db()->query("SELECT * FROM `$t`") as $row) {
            $vals = array_map(fn($v) => $v === null ? 'NULL' : db()->quote((string)$v), array_values($row));
            fwrite($h, "INSERT INTO `$t` (`" . implode('`,`', array_keys($row)) . "`) VALUES (" . implode(',', $vals) . ");\n");
        }
    }
    fwrite($h, "SET FOREIGN_KEY_CHECKS=1;\n");
    fclose($h);
}

// Werteliste einer INSERT-Zeile der eigenen Sicherung lesen (nur NULL und Zeichenketten)
function backup_values(string $s): array {
    $out = []; $pos = 0; $len = strlen($s);
    $map = ['0' => "\0", 'n' => "\n", 'r' => "\r", 'Z' => "\x1a", 't' => "\t", '\\' => '\\', "'" => "'", '"' => '"'];
    while ($pos < $len) {
        if (!preg_match("/\G(?:NULL|'((?:[^'\\\\]++|\\\\.|'')*+)')(?:,|$)/s", $s, $m, 0, $pos)) throw new RuntimeException(t('Keine gültige Backup-Datei dieser Plattform.'));
        $out[] = isset($m[1]) ? preg_replace_callback("/\\\\(.)|''/s", fn($x) => isset($x[1]) ? ($map[$x[1]] ?? $x[1]) : "'", $m[1]) : null;
        $pos += strlen($m[0]);
    }
    return $out;
}

// Spielt eine Sicherung ein. Das SQL wird NICHT ausgeführt, sondern gelesen: nur Daten in vorhandene reg_-Tabellen.
function restore_backup(string $path): array {
    $zip = null;
    if (file_get_contents($path, false, null, 0, 2) === 'PK') {
        if (!class_exists('ZipArchive')) throw new RuntimeException('PHP zip fehlt – bitte datenbank.sql hochladen.');
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new RuntimeException(t('Keine gültige Backup-Datei dieser Plattform.'));
        $sql = (string)$zip->getFromName('datenbank.sql');
    } else $sql = (string)file_get_contents($path);
    if (!str_starts_with($sql, '-- Backup Anmeldeplattform')) throw new RuntimeException(t('Keine gültige Backup-Datei dieser Plattform.'));
    $data = [];
    foreach (explode("\n", $sql) as $line) {
        $line = rtrim($line, "\r");
        if (preg_match('/^DROP TABLE IF EXISTS `(reg_[a-z_]+)`;$/', $line, $m)) { if (!in_array($m[1], BACKUP_SKIP, true)) $data[$m[1]] ??= []; continue; }
        if (!str_starts_with($line, 'INSERT INTO `reg_')) continue;
        if (!preg_match('/^INSERT INTO `(reg_[a-z_]+)` \(`([A-Za-z0-9_`,]+)`\) VALUES \(/', $line, $m) || !str_ends_with($line, ');')) throw new RuntimeException(t('Keine gültige Backup-Datei dieser Plattform.'));
        $cols = explode('`,`', $m[2]); $vals = backup_values(substr($line, strlen($m[0]), -2));
        if (count($cols) !== count($vals)) throw new RuntimeException(t('Keine gültige Backup-Datei dieser Plattform.'));
        $data[$m[1]][] = array_combine($cols, $vals);
    }
    if (!array_filter($data['reg_users'] ?? [], fn($u) => ($u['role'] ?? 'admin') === 'admin')) throw new RuntimeException(t('Die Sicherung enthält keinen Administrator – nicht eingespielt.'));
    $have = array_flip(reg_tables(db())); $count = 0;
    foreach (array_keys($data) as $t) if (!isset($have[$t])) throw new RuntimeException(t('Tabelle %s fehlt in der Datenbank.', $t));
    db()->exec("SET FOREIGN_KEY_CHECKS=0");
    db()->beginTransaction();                      // alles oder nichts
    try {
        foreach ($data as $t => $rows) {
            $known = array_flip(array_column(db()->query("SHOW COLUMNS FROM `$t`")->fetchAll(), 'Field'));
            db()->exec("DELETE FROM `$t`");
            foreach ($rows as $r) {
                $r = array_intersect_key($r, $known);
                q("INSERT INTO `$t` (`" . implode('`,`', array_keys($r)) . "`) VALUES (" . implode(',', array_fill(0, count($r), '?')) . ")", array_values($r));
                $count++;
            }
        }
        db()->commit();
    } catch (Throwable $x) { db()->rollBack(); throw $x; }
    finally { db()->exec("SET FOREIGN_KEY_CHECKS=1"); }
    $files = 0;                                    // nur Dateinamen, wie sie die Plattform selbst vergibt
    if ($zip) {
        if (!is_dir(__DIR__ . '/uploads')) mkdir(__DIR__ . '/uploads', 0755, true);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (!preg_match('~^uploads/((logo|pdf)-[0-9a-f]{16}\.(pdf|png|jpg|webp)|club-[0-9A-Za-z]{1,20}\.(png|jpg))$~', (string)$zip->getNameIndex($i), $m)) continue;
            if (file_put_contents(__DIR__ . '/uploads/' . $m[1], (string)$zip->getFromIndex($i)) !== false) $files++;
        }
    }
    return ['rows' => $count, 'files' => $files] + restore_relink();
}

// Nach dem Einspielen passen die ianseo-Verknüpfungen evtl. nicht mehr: falsche lösen, bezahlte neu zuordnen
function restore_relink(): array {
    $unlinked = $linked = 0;
    foreach (q("SELECT e.*, v.to_id FROM reg_entries e JOIN reg_events v ON v.id=e.event_id")->fetchAll() as $r) {
        if ($r['en_id']) {
            $en = iq("SELECT EnTournament,EnCode FROM Entries WHERE EnId=?", [$r['en_id']])->fetch();
            $code = $r['license'] !== '' ? $r['license'] : 'R' . $r['id'];
            if ($en && (int)$en['EnTournament'] === (int)$r['to_id'] && strcasecmp((string)$en['EnCode'], $code) === 0) continue;
            q("UPDATE reg_entries SET en_id=NULL WHERE id=?", [$r['id']]); $unlinked++;
        }
        if ($r['paid'] && ($id = ianseo_find((int)$r['to_id'], $r['lastname'], $r['firstname'], $r['license'], $r['division'], $r['class']))) {
            q("UPDATE reg_entries SET en_id=? WHERE id=?", [$id, $r['id']]); $linked++;
        }
    }
    return ['unlinked' => $unlinked, 'linked' => $linked];
}

// Eigene Datenbank (db_app) neu eingerichtet: die reg_-Tabellen einmalig aus der ianseo-Datenbank kopieren.
// reg_users kommt zuletzt – solange sie fehlt, wird der Umzug beim nächsten Aufruf wiederholt.
function app_db_migrate(): void {
    if (!app_db_separate() || db()->query("SHOW TABLES LIKE 'reg\\_users'")->fetch()) return;
    $src = reg_tables(idb());
    if (!in_array('reg_users', $src, true)) return;
    if (!(int)db()->query("SELECT GET_LOCK('atr_migrate', 30)")->fetchColumn()) throw new RuntimeException('Datenbank-Umzug läuft bereits.');
    try {
        if (db()->query("SHOW TABLES LIKE 'reg\\_users'")->fetch()) return;
        db()->exec("SET FOREIGN_KEY_CHECKS=0");
        usort($src, fn($a, $b) => ($a === 'reg_users') <=> ($b === 'reg_users'));
        foreach ($src as $t) {
            $create = idb()->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
            $tmp = $t === 'reg_users' ? 'atr_tmp_users' : $t;          // erst vollständig füllen, dann umbenennen
            db()->exec("DROP TABLE IF EXISTS `$tmp`");
            db()->exec($tmp === $t ? $create : (string)preg_replace('/^CREATE TABLE `reg_users`/', "CREATE TABLE `$tmp`", $create));
            foreach (idb()->query("SELECT * FROM `$t`") as $row)
                q("INSERT INTO `$tmp` (`" . implode('`,`', array_keys($row)) . "`) VALUES (" . implode(',', array_fill(0, count($row), '?')) . ")", array_values($row));
            if ($tmp !== $t) db()->exec("RENAME TABLE `$tmp` TO `$t`");
        }
        db()->exec("SET FOREIGN_KEY_CHECKS=1");
    } finally { db()->query("SELECT RELEASE_LOCK('atr_migrate')"); }
}
