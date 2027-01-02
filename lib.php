<?php
/*
 * Turnier-Anmeldeplattform für ianseo – Copyright (C) 2026 Peter Führer – RevStand 20270102-v10.3
 *
 * Released under the MIT License, see the file LICENSE. / Veröffentlicht unter der MIT-Lizenz.
 */
declare(strict_types=1);
// Copyright (C) 2026 Peter Führer – nur als Vermerk im Quelltext, wird nicht auf den Seiten angezeigt.
const APP_VERSION = '20270102-v10.3';
require_once __DIR__ . '/qual.php';   // ÖM/ÖSTM-Nachweis
require_once __DIR__ . '/backup.php'; // Sicherung, Wiederherstellung, eigene Datenbank
// Konfiguration (enthält die Datenbank-Zugangsdaten): bevorzugt außerhalb des Web-Ordners, sonst config.php im Plattform-Ordner
function config_file(): ?string {
    foreach ([(string)getenv('ANMELDUNG_CONFIG'), dirname(__DIR__) . '/anmeldung-config-' . substr(md5(__DIR__), 0, 8) . '.php', __DIR__ . '/config.php'] as $p)
        if ($p !== '' && is_file($p)) return $p;
    return null;
}
$CFGFILE = config_file();
if ($CFGFILE === null) {
    if (!defined('INSTALLING')) {
        if (is_file(__DIR__ . '/install.php')) { header('Location: install.php'); exit; }
        exit('config.php fehlt – config.sample.php nach config.php kopieren und anpassen.');
    }
    $CFG = ['site_title' => 'Turnier-Anmeldung', 'debug' => false, 'db' => ['host' => 'localhost', 'name' => '', 'user' => '', 'pass' => ''], 'mail' => []];
} else $CFG = require $CFGFILE;
date_default_timezone_set('Europe/Vienna');
set_exception_handler(function (Throwable $x) {
    global $CFG; error_log('[anmeldung] ' . $x);
    http_response_code(500);
    echo '<!doctype html><meta charset="utf-8"><p style="font:16px sans-serif;padding:1rem">' . t('Es ist ein Fehler aufgetreten.')
       . (!empty($CFG['debug']) ? '<br><code>' . htmlspecialchars($x->getMessage()) . '</code>' : ' ' . t('Bitte später erneut versuchen.')) . '</p>';
});
// Cookies (Sitzung, Sprache) nur nach Zustimmung (cookie_consent=1). Abgelehnt oder noch offen: keine Sitzung, keine weiteren Cookies.
define('COOKIES_OK', ($_COOKIE['cookie_consent'] ?? '') === '1');
if (COOKIES_OK) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
    session_start();
} else {
    $_SESSION = [];
    foreach ([session_name(), 'lang'] as $ck) if (isset($_COOKIE[$ck])) setcookie($ck, '', ['expires' => 1, 'path' => '/']);   // frühere Cookies entfernen
}

// ---- Sprache (Deutsch = Originaltext, Englisch über lang_en.php) -------------------------
function lang(): string {
    static $l = null;
    if ($l !== null) return $l;
    $g = (string)($_GET['lang'] ?? '');
    if (COOKIES_OK) {
        if (in_array($g, ['de', 'en'], true)) {
            $_SESSION['lang'] = $g;
            setcookie('lang', $g, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax', 'httponly' => true]);
        }
        $l = (string)($_SESSION['lang'] ?? ($_COOKIE['lang'] ?? 'de'));
    } else {                                                                      // ohne Cookies: nur Adresszeile (?lang=) bzw. Browsersprache, nichts wird gespeichert
        $l = in_array($g, ['de', 'en'], true) ? $g : (stripos((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 'en') === 0 ? 'en' : 'de');
    }
    return $l = in_array($l, ['de', 'en'], true) ? $l : 'de';
}
function tl(string $lang, string $de, ...$args): string {
    static $en = null;
    $s = $de;
    if ($lang === 'en') { $en ??= (require __DIR__ . '/lang_admin_en.php') + (require __DIR__ . '/lang_en.php'); $s = $en[$de] ?? $de; }
    return $args ? vsprintf($s, $args) : $s;
}
function t(string $de, ...$args): string { return tl(lang(), $de, ...$args); }
function lang_url(string $l): string { $q = $_GET; $q['lang'] = $l; return strtok((string)$_SERVER['REQUEST_URI'], '?') . '?' . http_build_query($q); }

// ---- Basis --------------------------------------------------------------
// Zwei Verbindungen: idb() = ianseo-Datenbank ($CFG['db']), db() = Datenbank der Plattform (reg_...).
// Ohne $CFG['db_app'] in der Konfiguration sind beide dieselbe Datenbank.
function db_connect(array $d): PDO {
    $pdo = new PDO("mysql:host={$d['host']};" . (!empty($d['port']) ? "port={$d['port']};" : '') . "dbname={$d['name']};charset=utf8mb4", $d['user'], $d['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec("SET SESSION sql_mode=''");   // wie ianseo: sonst scheitern Inserts an NOT-NULL-Spalten ohne Default
    return $pdo;
}
function app_db_separate(): bool { global $CFG; return !empty($CFG['db_app']['name']); }
function idb(): PDO { static $pdo = null; global $CFG; return $pdo ??= db_connect($CFG['db']); }
function db(): PDO { static $pdo = null; global $CFG; return $pdo ??= app_db_separate() ? db_connect($CFG['db_app']) : idb(); }
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function iq(string $sql, array $p = []): PDOStatement { $s = idb()->prepare($sql); $s->execute($p); return $s; }
function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function csrf(): string {
    if (COOKIES_OK) return $_SESSION['t'] ??= bin2hex(random_bytes(16));
    return hash_hmac('sha256', 'form|' . date('Y-m-d'), secret_key());              // ohne Cookies: tagesgültiges, serverseitig signiertes Token
}
function tf(): string { return '<input type="hidden" name="_t" value="' . csrf() . '">'; }
function post_guard(): void {
    $t = (string)($_POST['_t'] ?? '');
    $ok = hash_equals(csrf(), $t) || (!COOKIES_OK && hash_equals(hash_hmac('sha256', 'form|' . date('Y-m-d', time() - 86400), secret_key()), $t));
    if (!$ok) { http_response_code(400); exit(t('Ungültiges Formular-Token. Seite neu laden.')); }
}
function flash(string $m, string $type = 'ok'): void { $_SESSION['fl'][] = [$type, $m]; }
function show_flash(): void {
    foreach ($_SESSION['fl'] ?? [] as [$t, $m]) echo '<p class="msg ' . $t . '">' . e($m) . '</p>';
    unset($_SESSION['fl']);
}
function go(string $url): never { header('Location: ' . $url); exit; }
function fmt_date($d): string {
    $d = (string)$d; if ($d === '' || str_starts_with($d, '0000')) return '';
    $t = strtotime($d); return $t ? date('d.m.Y', $t) : '';
}

// ---- Schema (Updates laufen automatisch) -----------------------------------
function schema_marker(): string { global $CFG; return sys_get_temp_dir() . '/atr_schema31_' . substr(md5(__DIR__ . json_encode([$CFG['db'] ?? [], $CFG['db_app'] ?? []])), 0, 16); }
function ensure_schema(): void {
    if (($_SESSION['schema_v'] ?? '') === schema_marker() || (!COOKIES_OK && is_file(schema_marker()))) return;
    try {
        $db = db();
        $db->exec("CREATE TABLE IF NOT EXISTS reg_settings (k VARCHAR(40) PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $t = $db->query("SHOW COLUMNS FROM reg_settings LIKE 'v'")->fetch();                 // Impressum braucht mehr als 255 Zeichen
        if ($t && stripos($t['Type'], 'text') === false) $db->exec("ALTER TABLE reg_settings MODIFY v TEXT NOT NULL");
        $db->exec("CREATE TABLE IF NOT EXISTS reg_ratelimit (k VARCHAR(40) NOT NULL, ts INT NOT NULL, KEY kt (k, ts)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS reg_api_cache (k VARCHAR(40) PRIMARY KEY, data TEXT NOT NULL, ts INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS reg_log (id INT AUTO_INCREMENT PRIMARY KEY, ts DATETIME NOT NULL, event_id INT NULL, entry_id INT NULL, user_id INT NULL, actor VARCHAR(80) NOT NULL DEFAULT '', action VARCHAR(30) NOT NULL, details VARCHAR(500) NOT NULL DEFAULT '', KEY ev (event_id, ts), KEY ts (ts)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS reg_clubs (code VARCHAR(20) PRIMARY KEY, name VARCHAR(150) NOT NULL, state_code VARCHAR(10) NOT NULL DEFAULT '', state VARCHAR(60) NOT NULL DEFAULT '', KEY nm (name)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS reg_athletes (license VARCHAR(25) PRIMARY KEY, lastname VARCHAR(60) NOT NULL, firstname VARCHAR(60) NOT NULL, club_code VARCHAR(20) NOT NULL DEFAULT '', KEY nm (lastname, firstname)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS reg_event_users (event_id INT NOT NULL, user_id INT NOT NULL, PRIMARY KEY (event_id,user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS reg_event_scorers (event_id INT NOT NULL, user_id INT NOT NULL, PRIMARY KEY (event_id,user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS reg_teams (id INT AUTO_INCREMENT PRIMARY KEY, event_id INT NOT NULL, session_id INT NOT NULL, name VARCHAR(80) NOT NULL, seq INT NULL, created DATETIME NOT NULL, KEY (event_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS reg_event_orga (event_id INT NOT NULL, user_id INT NOT NULL, PRIMARY KEY (event_id,user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS reg_results (license VARCHAR(25) NOT NULL, tname VARCHAR(150) NOT NULL, tdate DATE NOT NULL, comptype VARCHAR(10) NOT NULL DEFAULT '', PRIMARY KEY (license,tdate,tname,comptype)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $add = [
            ['reg_results', 'tourtype', "VARCHAR(20) NOT NULL DEFAULT ''"],
            ['reg_results', 'division', "VARCHAR(10) NOT NULL DEFAULT ''"],
            ['reg_events', 'qual_disc', "VARCHAR(10) NOT NULL DEFAULT ''"],
            ['reg_users', 'role', "VARCHAR(12) NOT NULL DEFAULT 'admin'"],
            ['reg_users', 'fullname', "VARCHAR(100) NOT NULL DEFAULT ''"],
            ['reg_users', 'email', "VARCHAR(150) NOT NULL DEFAULT ''"],
            ['reg_events', 'kind', "VARCHAR(10) NOT NULL DEFAULT 'normal'"],
            ['reg_events', 'owner_id', "INT NULL"],
            ['reg_events', 'ref_text', "VARCHAR(200) NOT NULL DEFAULT ''"],
            ['reg_events', 'doc', "VARCHAR(120) NOT NULL DEFAULT ''"],
            ['reg_events', 'doc_url', "VARCHAR(300) NOT NULL DEFAULT ''"],
            ['reg_events', 'logo', "VARCHAR(120) NOT NULL DEFAULT ''"],
            ['reg_events', 'docs', "TEXT NULL"],
            ['reg_athletes', 'sex', "TINYINT NULL"],
            ['reg_athletes', 'classes', "VARCHAR(100) NOT NULL DEFAULT ''"],   // erlaubte Altersklassen / allowed age classes
            ['reg_sessions', 'closed', "TINYINT NOT NULL DEFAULT 0"],
            ['reg_sessions', 'deadline', "DATE NULL"],
            ['reg_entries', 'consent_at', "DATETIME NULL"],
            ['reg_entries', 'consent_media', "TINYINT NOT NULL DEFAULT 0"],
            ['reg_events', 'mail_tpl', "TEXT NULL"],
            ['reg_events', 'paypal_me', "VARCHAR(80) NOT NULL DEFAULT ''"],
            ['reg_events', 'fee', "VARCHAR(12) NOT NULL DEFAULT ''"],
            ['reg_entries', 'country', "VARCHAR(3) NOT NULL DEFAULT ''"],
            ['reg_entries', 'lang', "VARCHAR(2) NOT NULL DEFAULT 'de'"],
            ['reg_clubs', 'short', "VARCHAR(30) NOT NULL DEFAULT ''"],
            ['reg_events', 'allow_nolic', "TINYINT NOT NULL DEFAULT 0"],
            ['reg_events', 'nolic_next', "INT NOT NULL DEFAULT 1"],
            ['reg_events', 'allow_foreign', "TINYINT NOT NULL DEFAULT 1"],   // Ausländer zulassen / allow foreign archers
            ['reg_sessions', 'divisions', "VARCHAR(255) NOT NULL DEFAULT ''"],
            ['reg_entries', 'qtype', "TINYINT NULL"],
            ['reg_entries', 'q1', "VARCHAR(150) NOT NULL DEFAULT ''"],
            ['reg_entries', 'q2', "VARCHAR(150) NOT NULL DEFAULT ''"],
            ['reg_entries', 'q3', "VARCHAR(150) NOT NULL DEFAULT ''"],
            ['reg_entries', 'qy', "VARCHAR(4) NOT NULL DEFAULT ''"],
            ['reg_entries', 'qe', "VARCHAR(150) NOT NULL DEFAULT ''"],
            ['reg_entries', 'club_code', "VARCHAR(20) NOT NULL DEFAULT ''"],
            ['reg_entries', 'lic_check', "VARCHAR(12) NOT NULL DEFAULT ''"],
            ['reg_events', 'reg_start', "DATE NULL"],
            ['reg_events', 'auto_open', "TINYINT NOT NULL DEFAULT 0"],
            ['reg_entries', 'team_id', "INT NULL"],
            ['reg_events', 'team_reg', "TINYINT NOT NULL DEFAULT 0"],
            ['reg_entries', 'qual_ok', "TINYINT NOT NULL DEFAULT 0"],
            ['reg_entries', 'qual_ok_at', "DATETIME NULL"],
            ['reg_entries', 'qual_ok_by', "VARCHAR(80) NOT NULL DEFAULT ''"],
            ['reg_entries', 'note', "VARCHAR(500) NOT NULL DEFAULT ''"],
            ['reg_events', 'extra_fields', "TEXT NULL"],
            ['reg_entries', 'extra', "TEXT NULL"],
            ['reg_clubs', 'status', "VARCHAR(20) NOT NULL DEFAULT ''"],
            ['reg_events', 'created_by', "INT NULL"],
            ['reg_events', 'fee_class', "TEXT NULL"],            // Nenngeld je Altersklasse
            ['reg_entries', 'amount', "DECIMAL(8,2) NULL"],      // Betrag zum Zeitpunkt der Anmeldung
            ['reg_entries', 'wheelchair', "TINYINT NOT NULL DEFAULT 0"],   // Rollstuhlfahrer:in – Häkchen in ianseo (EnWChair) und 2 Startplätze
            ['reg_entries', 'lic_ok', "TINYINT NOT NULL DEFAULT 0"],   // Lizenz händisch bestätigt
            ['reg_entries', 'lic_ok_at', "DATETIME NULL"],
            ['reg_entries', 'lic_ok_by', "VARCHAR(80) NOT NULL DEFAULT ''"],
        ];
        $hadQ = (bool)$db->query("SHOW COLUMNS FROM `reg_entries` LIKE 'qual_ok'")->fetch();
        foreach ($add as [$t, $c, $def])
            if (!$db->query("SHOW COLUMNS FROM `$t` LIKE " . $db->quote($c))->fetch()) $db->exec("ALTER TABLE `$t` ADD COLUMN `$c` $def");
        // Bestehende Anmeldungen gelten als verifiziert, damit die Startliste unverändert bleibt.
        // Existing registrations count as verified so the starting list stays unchanged.
        if (!$hadQ) $db->exec("UPDATE reg_entries SET qual_ok=1, qual_ok_by='(Altbestand)'");
        $c = $db->query("SHOW COLUMNS FROM reg_entries LIKE 'dob'")->fetch();   // Geburtsdatum optional -> NULL statt Nulldatum
        if ($c && $c['Null'] === 'NO') $db->exec("ALTER TABLE reg_entries MODIFY dob DATE NULL");
        $db->exec("UPDATE reg_entries SET dob=NULL WHERE dob='0000-00-00'");
        // Mannschaftsanmeldung ist jetzt eine eigene Turnierart (kind='team'): alte Turniere mit Haken "Mannschaftsanmeldung möglich" werden umgestellt.
        // Team registration is now its own tournament kind (kind='team'): old tournaments with the checkbox "team registration possible" are converted.
        $db->exec("UPDATE reg_events SET kind='team' WHERE team_reg=1 AND kind='normal'");
        $db->exec("UPDATE reg_events SET team_reg=0 WHERE team_reg=1");
        $_SESSION['schema_v'] = schema_marker();
        if (!COOKIES_OK) @file_put_contents(schema_marker(), '22');
    } catch (Throwable $x) { error_log('[anmeldung] Schema: ' . $x->getMessage()); }
}
function setting(string $k): string {
    static $c = null;
    if ($c === null) { try { $c = array_column(db()->query("SELECT k,v FROM reg_settings")->fetchAll(), 'v', 'k'); } catch (Throwable $x) { $c = []; } }
    return (string)($c[$k] ?? '');
}
// Seitentitel ist optional: bleibt er leer, zeigt die Kopfzeile nur das Logo (ohne Logo immer den Titel)
// Page title is optional: if empty the header shows only the logo (without a logo it always shows the title)
function site_title_hidden(): bool { return setting('site_title_hide') === '1' && logo_html() !== ''; }
function site_title(): string { global $CFG; return setting('site_title') !== '' ? setting('site_title') : (string)($CFG['site_title'] ?? 'Turnier-Anmeldung'); }
function set_setting(string $k, string $v): void { q("REPLACE INTO reg_settings (k,v) VALUES (?,?)", [$k, $v]); }

// ---- Rollen ---------------------------------------------------------------
const ROLES = ['admin' => 'Administrator', 'orga' => 'Organisationsleitung', 'turnierorga' => 'Turnierorganisation', 'auswerter' => 'Auswertung', 'kassier' => 'Kassier:in'];

// ---- Turnierart: normal | oem (ÖM/ÖSTM) | team (Mannschaftsturnier) ----------------------------
// Tournament kind: normal | oem (Austrian championships) | team (team tournament). Team tournaments accept ONLY team registrations,
// all other kinds accept ONLY individual registrations.
const EVENT_KINDS = ['normal', 'oem', 'team'];
// JS-Text für Attribute wie onclick="confirm(...)": übersetzt, JSON-kodiert und HTML-maskiert
// JS string for attributes such as onclick="confirm(...)": translated, JSON-encoded and HTML-escaped
function jsq(string $de, ...$args): string { return e(json_encode(t($de, ...$args), JSON_UNESCAPED_UNICODE)); }
function norm_kind($k): string { return in_array((string)$k, EVENT_KINDS, true) ? (string)$k : 'normal'; }
function is_team_event(array $ev): bool { return ($ev['kind'] ?? '') === 'team'; }
function kind_tag(array $ev): string {
    if (($ev['kind'] ?? '') === 'oem') return ' <span class="tag">ÖM/ÖSTM</span>';
    if (($ev['kind'] ?? '') === 'team') return ' <span class="tag">' . e(t('Mannschaftsturnier')) . '</span>';
    return '';
}
function kind_label(string $k): string {
    return $k === 'oem' ? t('ÖM/ÖSTM (mit Qualifikationsnachweis)') : ($k === 'team' ? t('Mannschaftsturnier (nur Mannschaftsanmeldung)') : t('Normales Turnier (nur Einzelanmeldung)'));
}
function uid(): int { return (int)($_SESSION['uid'] ?? 0); }
function role(): string {
    if (!uid()) return '';
    if (empty($_SESSION['role'])) $_SESSION['role'] = (string)q("SELECT role FROM reg_users WHERE id=?", [uid()])->fetchColumn();
    return (string)$_SESSION['role'];
}
function is_admin(): bool { return role() === 'admin'; }
function can_create_event(): bool { return in_array(role(), ['admin', 'orga', 'auswerter'], true); }
// Auswertung: gleiche Rechte wie die Organisationsleitung, bis zu 3 je Turnier zugewiesen
// Evaluation: same rights as the organiser, up to 3 assigned per tournament
function is_auswerter_of(array $ev): bool {
    if (role() !== 'auswerter') return false;
    $st = q("SELECT 1 FROM reg_event_scorers WHERE event_id=? AND user_id=?", [$ev['id'], uid()]);
    return (bool)$st->fetch();
}
// Turnierorganisation: bis zu 3 Personen je Turnier, dürfen aber keine neuen Turniere anlegen
// Tournament organisation: up to 3 people per tournament, but they cannot create new tournaments
function is_turnierorga_of(array $ev): bool {
    if (role() !== 'turnierorga') return false;
    $st = q("SELECT 1 FROM reg_event_orga WHERE event_id=? AND user_id=?", [$ev['id'], uid()]);
    return (bool)$st->fetch();
}
function can_event(array $ev): bool {
    if (is_admin()) return true;
    $owner = in_array(role(), ['orga', 'auswerter'], true) && (int)$ev['owner_id'] === uid();
    return $owner || is_auswerter_of($ev) || is_turnierorga_of($ev);
}
function is_kassier_of(array $ev): bool {
    return role() === 'kassier' && (bool)q("SELECT 1 FROM reg_event_users WHERE event_id=? AND user_id=?", [$ev['id'], uid()])->fetch();
}
// Zahlung buchen, zurücksetzen, bearbeiten, löschen: Administration, Organisationsleitung, Turnierorganisation, Auswertung, freigegebene Kassier:in
// Book payment, reset, edit, delete: administration, organiser, tournament organisation, evaluation, released treasurer
function can_cash(array $ev): bool { return can_event($ev) || is_kassier_of($ev); }
function can_view(array $ev): bool { return can_event($ev) || is_kassier_of($ev); }
function deny(): never { http_response_code(403); exit(t('Keine Berechtigung.')); }

// ---- Layout -------------------------------------------------------------
function logo_html(?string $evLogo = null): string {
    foreach ([$evLogo, setting('logo')] as $l)
        if ($l && preg_match('/^[a-z]+-[0-9a-f]{16}\.(png|jpg|webp)$/', $l) && is_file(__DIR__ . '/uploads/' . $l))
            return '<img class="logo" src="uploads/' . e($l) . '" alt="Logo">';
    return '<span class="rings" aria-hidden="true"></span>';
}
function flag_svg(string $c): string {      // DE = österreichische Flagge, EN = britische Flagge (Union Jack)
    if ($c === 'at') return '<svg class="flag" viewBox="0 0 9 6" width="30" height="20" aria-hidden="true"><rect width="9" height="6" fill="#ed2939"/><rect y="2" width="9" height="2" fill="#fff"/></svg>';
    return '<svg class="flag" viewBox="0 0 60 30" width="40" height="20" aria-hidden="true"><clipPath id="ukS"><path d="M0,0 v30 h60 v-30 z"/></clipPath><clipPath id="ukT"><path d="M30,15 h30 v15 z v15 h-30 z h-30 v-15 z v-15 h30 z"/></clipPath><g clip-path="url(#ukS)"><path d="M0,0 v30 h60 v-30 z" fill="#012169"/><path d="M0,0 L60,30 M60,0 L0,30" stroke="#fff" stroke-width="6"/><path d="M0,0 L60,30 M60,0 L0,30" clip-path="url(#ukT)" stroke="#c8102e" stroke-width="4"/><path d="M30,0 v30 M0,15 h60" stroke="#fff" stroke-width="10"/><path d="M30,0 v30 M0,15 h60" stroke="#c8102e" stroke-width="6"/></g></svg>';
}
function is_public_page(): bool { return basename((string)($_SERVER['SCRIPT_NAME'] ?? '')) !== 'admin.php' || !empty($GLOBALS['cookiebar_force']); }
// Mitarbeiter-Bereich und Installation brauchen Cookies (Sitzung): ohne Zustimmung nur Hinweis mit Akzeptieren/Ablehnen
function need_cookies(): never {
    $GLOBALS['cookiebar_force'] = true;
    page_head(t('Cookies erforderlich'));
    echo '<div class="box"><p class="msg err">' . e(t('Dieser Bereich benötigt Cookies (Sitzung). Bitte akzeptieren Sie Cookies, um fortzufahren.')) . '</p></div>';
    page_foot();
    exit;
}
function page_head(string $title, string $nav = '', ?string $logo = null): void {
    $sw = '<div class="lang" role="group" aria-label="Sprache / Language">'
        . '<a href="' . e(lang_url('de')) . '" lang="de" hreflang="de" title="Deutsch" aria-label="Deutsch"' . (lang() === 'de' ? ' class="on" aria-current="true"' : '') . '>' . flag_svg('at') . '</a>'
        . '<a href="' . e(lang_url('en')) . '" lang="en" hreflang="en" title="English" aria-label="English"' . (lang() === 'en' ? ' class="on" aria-current="true"' : '') . '>' . flag_svg('gb') . '</a></div>';
    echo '<!doctype html><html lang="' . lang() . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
       . '<meta name="theme-color" content="#006c98"><title>' . e($title) . '</title><link rel="stylesheet" href="style.css?v=' . (int)@filemtime(__DIR__ . '/style.css') . '"></head><body>'
       . '<a class="skip" href="#main">' . e(t('Zum Inhalt springen')) . '</a>'
       . '<header class="top"><div class="top-in"><a class="brand" href="index.php"' . (site_title_hidden() ? ' aria-label="' . e(site_title()) . '"' : '') . '>' . logo_html() . (site_title_hidden() ? '' : '<strong>' . e(site_title()) . '</strong>') . '</a>'
       . ($nav !== '' ? '<nav class="topnav">' . $nav . '</nav>' : '') . $sw . '</div></header><main id="main">';
    show_flash();
}
function page_foot(): void {
    $pub = is_public_page();
    $osiFile = ''; foreach (['osi-approved-license.svg', 'osi-approved-license.png'] as $f) if (is_file(__DIR__ . '/assets/' . $f)) { $osiFile = $f; break; }
    $osi = $osiFile !== '' ? '<a class="gplink" href="https://opensource.org/" target="_blank" rel="noopener" title="Open Source Initiative"><img src="assets/' . $osiFile . '" alt="OSI Approved License" height="51"></a>' : '';   // nur wenn die Logo-Datei vorhanden ist
    $src = setting('source_url');
    echo '</main><footer class="foot"><div class="foot-in"><div class="foot-l"><p class="custom">' . e(t('Custom Tool: Diese Anmeldeplattform ist ein eigenständiges Projekt und hat nichts mit dem ianseo-Team zu tun.')) . '</p><span class="ver">Version ' . APP_VERSION . (defined('ADMIN_VERSION') ? ' · admin.php ' . ADMIN_VERSION : '') . '</span>'
       . '<nav class="foot-nav"><a href="impressum.php">' . e(t('Impressum')) . '</a><a href="datenschutz.php">' . e(t('Datenschutzerklärung')) . '</a>'
       . ($pub ? '<a href="#" id="cookie-open">' . e(t('Cookie-Einstellungen')) . '</a>' : '') . '<a href="' . e($src !== '' ? $src : 'impressum.php') . '">' . e(t('Quellcode auf Anfrage')) . '</a>' . '</nav></div>'
       . '<div class="foot-r">' . ($osi !== '' ? '<div class="lic-logos">' . $osi . '</div>' : '')
       . '<p class="lic-line"><a href="https://opensource.org/license/mit" target="_blank" rel="noopener license" title="MIT License">' . e(t('Veröffentlicht unter der MIT-Lizenz')) . '</a></p>'
       . ($osi !== '' ? '<p class="tm">' . e(t('OSI Approved License® – Das OSI-Logo ist eine Marke der Open Source Initiative. Dieses Projekt ist nicht mit der OSI verbunden und wird von ihr nicht unterstützt.')) . '</p>' : '') . '</div></div></footer>';
    if ($pub) {
        echo '<div id="cookiebar" class="cookiebar" role="dialog" aria-modal="false" aria-labelledby="cb-t" hidden><div class="cookiebar-in"><div class="cb-text"><strong id="cb-t">' . e(t('Cookies und Datenschutz')) . '</strong>'
           . '<p>' . str_replace('%s', '<a href="datenschutz.php">' . e(t('Datenschutzerklärung')) . '</a>', e(t('Mit Ihrer Zustimmung speichern wir Cookies für Sitzung und Sprache. Wenn Sie ablehnen, werden dafür keine Cookies gesetzt: Die Turnier-Anmeldung funktioniert weiterhin, die Sprachwahl wird aber nicht gespeichert und der Zugang für Mitarbeitende (Backend) ist nicht möglich. Ihre Entscheidung wird in einem Cookie (cookie_consent) gespeichert. Es gibt keine Tracking-, Analyse- oder Werbe-Cookies und keine Einbindung externer Dienste. Details in der %s.'))) . '</p>'
           . '<details><summary>' . e(t('Welche Cookies werden gesetzt?')) . '</summary><div class="scroll"><table><thead><tr><th>' . e(t('Name')) . '</th><th>' . e(t('Zweck')) . '</th><th>' . e(t('Dauer')) . '</th></tr></thead><tbody>'
           . '<tr><td>PHPSESSID</td><td>' . e(t('Sitzung, Schutz vor Formularmissbrauch (nur mit Zustimmung)')) . '</td><td>' . e(t('bis zum Schließen des Browsers')) . '</td></tr>'
           . '<tr><td>lang</td><td>' . e(t('gewählte Sprache (nur mit Zustimmung)')) . '</td><td>' . e(t('12 Monate')) . '</td></tr>'
           . '<tr><td>cookie_consent</td><td>' . e(t('Ihre Entscheidung: Zustimmung oder Ablehnung')) . '</td><td>' . e(t('12 Monate')) . '</td></tr></tbody></table></div></details></div>'
           . '<div class="cb-btns"><button type="button" id="cookie-ok">' . e(t('Akzeptieren')) . '</button><button type="button" id="cookie-no">' . e(t('Ablehnen')) . '</button><a href="datenschutz.php">' . e(t('Datenschutzerklärung')) . '</a></div></div></div>'
           . '<script>(function(){var b=document.getElementById("cookiebar");if(!b)return;'
           . 'function get(){var m=document.cookie.match(/(?:^|; )cookie_consent=([01])/);return m?m[1]:null}'
           . 'function set(v){document.cookie="cookie_consent="+v+"; Max-Age=31536000; Path=/; SameSite=Lax"+(location.protocol==="https:"?"; Secure":"");location.replace(location.href)}'
           . 'if(get()===null)b.hidden=false;'
           . 'document.getElementById("cookie-ok").addEventListener("click",function(){set("1")});'
           . 'document.getElementById("cookie-no").addEventListener("click",function(){set("0")});'
           . 'var o=document.getElementById("cookie-open");if(o)o.addEventListener("click",function(e){e.preventDefault();b.hidden=false})})();</script>';
    }
    echo '</body></html>';
}

function owner_of(array $ev): ?array {
    if (empty($ev['owner_id'])) return null;
    return q("SELECT username,fullname,email FROM reg_users WHERE id=?", [$ev['owner_id']])->fetch() ?: null;
}
function doc_link(array $ev): string {
    $h = '';
    if (!empty($ev['doc']) && preg_match('/^pdf-[0-9a-f]{16}\.pdf$/', $ev['doc']) && is_file(__DIR__ . '/uploads/' . $ev['doc']))
        $h .= '<a href="uploads/' . e($ev['doc']) . '" target="_blank" rel="noopener">' . e(t('Ausschreibung (PDF)')) . '</a>';
    if (!empty($ev['doc_url']) && preg_match('#^https?://#i', $ev['doc_url']))
        $h .= ($h ? ' · ' : '') . '<a href="' . e($ev['doc_url']) . '" target="_blank" rel="noopener">' . e(t('Ausschreibung online')) . '</a>';
    return $h;
}
// Weitere Dokumente (bis 4, mit Namen): JSON {"1":{"n":"Name","f":"pdf-….pdf"},…}
// Further documents (up to 4, with names)
function extra_docs(array $ev): array {
    $d = json_decode((string)($ev['docs'] ?? ''), true);
    $out = [];
    if (!is_array($d)) return $out;
    foreach ($d as $i => $x) {
        $i = (int)$i;
        if ($i < 1 || $i > 4 || !is_array($x)) continue;
        $f = (string)($x['f'] ?? '');
        if (!preg_match('/^pdf-[0-9a-f]{16}\.pdf$/', $f) || !is_file(__DIR__ . '/uploads/' . $f)) continue;
        $n = trim((string)($x['n'] ?? ''));
        $out[$i] = ['n' => $n !== '' ? $n : t('Dokument %d', $i), 'f' => $f];
    }
    ksort($out);
    return $out;
}
function extra_docs_links(array $ev): string {
    $h = [];
    foreach (extra_docs($ev) as $x)
        $h[] = '<a href="uploads/' . e($x['f']) . '" target="_blank" rel="noopener">' . e($x['n']) . '</a>';
    return implode(' · ', $h);
}
// Ausschreibung und weitere Dokumente als Buttons in einer eigenen Zeile / tournament documents as buttons in their own row
function doc_buttons(array $ev): string {
    $b = [];
    if (!empty($ev['doc']) && preg_match('/^pdf-[0-9a-f]{16}\.pdf$/', $ev['doc']) && is_file(__DIR__ . '/uploads/' . $ev['doc']))
        $b[] = '<a class="btn ghost" href="uploads/' . e($ev['doc']) . '" target="_blank" rel="noopener">' . e(t('Ausschreibung (PDF)')) . '</a>';
    if (!empty($ev['doc_url']) && preg_match('#^https?://#i', $ev['doc_url']))
        $b[] = '<a class="btn ghost" href="' . e($ev['doc_url']) . '" target="_blank" rel="noopener">' . e(t('Ausschreibung online')) . '</a>';
    foreach (extra_docs($ev) as $x)
        $b[] = '<a class="btn ghost" href="uploads/' . e($x['f']) . '" target="_blank" rel="noopener">' . e($x['n']) . '</a>';
    return $b ? '<div class="evlinks">' . implode('', $b) . '</div>' : '';
}
// Turnierlogo als <img> (leer, wenn keines vorhanden ist)
// Tournament logo as <img> (empty if there is none)
function event_logo(array $ev, string $class): string {
    $l = (string)($ev['logo'] ?? '');
    if (!preg_match('/^logo-[0-9a-f]{16}\.(png|jpg|webp)$/', $l)) return '';
    if (!is_file(__DIR__ . '/uploads/' . $l)) return '';
    return '<img class="' . $class . '" src="uploads/' . e($l) . '" alt="" loading="lazy">';
}
// Veranstalter: der veranstaltende Verein aus den ianseo-Turnierinfos (Organising Committee)
// organiser: the hosting club from the ianseo tournament info (organising committee)
function event_organizer(array $t): string {
    $n = trim((string)($t['ToComDescr'] ?? ''));
    return $n !== '' ? $n : trim((string)($t['ToCommitee'] ?? ''));
}
// Austragungsland (IOC-Code) aus den ianseo-Turnierinfos / host country (IOC code) from the ianseo tournament info
function event_country(array $t): string {
    foreach (['ToCountry', 'ToIocCode'] as $k) {
        $c = strtoupper(trim((string)($t[$k] ?? '')));
        if (preg_match('/^[A-Z]{3}$/', $c)) return $c;
    }
    return '';
}
// Länderflagge aus assets/flags/<IOC>.svg; leer, wenn Land oder Datei fehlt / empty if country or file is missing
function country_flag(string $ioc): string {
    if (!preg_match('/^[A-Z]{3}$/', $ioc) || !is_file(__DIR__ . '/assets/flags/' . $ioc . '.svg')) return '';
    return '<img class="flag" src="assets/flags/' . $ioc . '.svg" width="30" height="20" alt="' . $ioc . '" title="' . e(ioc_name($ioc)) . '" loading="lazy">';
}
// Datum, Ort, Veranstalter, Land aus den ianseo-Turnierdaten / date, place, organiser, country
function event_when_where(array $ev): array {
    $t = [];
    try { $t = iq("SELECT * FROM Tournament WHERE ToId=?", [$ev['to_id']])->fetch() ?: []; } catch (Throwable $x) {}
    $from = fmt_date($t['ToWhenFrom'] ?? '');
    $to = fmt_date($t['ToWhenTo'] ?? '');
    $date = ($from === $to) ? $from : trim($from . ' – ' . $to, ' –');
    return [$date, trim((string)($t['ToWhere'] ?? '')), event_organizer($t), event_country($t)];
}
// Turnierbeginn aus ianseo (für die Sortierung); ohne Datum = ganz unten / start date from ianseo (for sorting); no date = last
function event_start_date(array $ev): string {
    static $c = [];
    $k = (int)$ev['id'];
    if (!isset($c[$k])) {
        $d = '';
        try { $d = (string)iq("SELECT ToWhenFrom FROM Tournament WHERE ToId=?", [$ev['to_id']])->fetchColumn(); } catch (Throwable $x) {}
        $c[$k] = ($d === '' || strncmp($d, '0000', 4) === 0) ? '9999-99-99' : $d;
    }
    return $c[$k];
}
// Turniere nach Datum aufsteigend: frühestes zuerst, z. B. 1.12. vor 31.12. / tournaments by date, earliest first
function sort_events_by_date(array $rows): array {
    usort($rows, fn($a, $b) => [event_start_date($a), (int)$a['id']] <=> [event_start_date($b), (int)$b['id']]);
    return $rows;
}
// Turnierliste als Tabelle wie auf ianseo.net
// tournament list as a table like on ianseo.net
// Gruppen: "Anmeldung offen" (auch Turniere, deren Anmeldung noch startet) und "Anmeldung geschlossen",
// innerhalb jeder Gruppe aufsteigend nach Turnierdatum / groups: "Registration open" (including tournaments whose
// registration starts later) and "Registration closed", each group sorted by tournament date ascending
function event_table(array $events): void {
    $groups = ['Anmeldung offen' => [], 'Anmeldung geschlossen' => []];
    foreach ($events as $ev) {
        $key = (event_is_open($ev) || event_starts_later($ev)) ? 'Anmeldung offen' : 'Anmeldung geschlossen';
        $groups[$key][] = $ev;
    }
    echo '<div class="tlist"><h2 class="tl-title">' . e(t('Turnierliste')) . '</h2><div class="tl-row tl-head" aria-hidden="true">';
    echo '<span></span>';                      // Spalte Logo / logo column
    foreach (['Bewerb', 'Veranstalter', 'Ort', 'Datum'] as $h) echo '<span>' . e(t($h)) . '</span>';
    echo '</div>';
    foreach ($groups as $label => $rows) {
        if (!$rows) continue;
        $rows = sort_events_by_date($rows);    // aufsteigend nach Turnierdatum / ascending by tournament date
        echo '<h3 class="tl-group">' . e(t($label)) . '</h3>';
        foreach ($rows as $ev) event_row($ev);
    }
    echo '</div>';
}
// Eine Zeile der Turnierliste / one row of the tournament list
function event_row(array $ev): void {
    [$date, $where, $org, $country] = event_when_where($ev);
    $tags = kind_tag($ev);
    if (event_starts_later($ev)) $tags .= ' <span class="tag">' . e(t('Anmeldung ab %s', fmt_date($ev['reg_start']))) . '</span>';
    elseif (empty($ev['is_open'])) $tags .= ' <span class="tag">' . e(t('Anmeldung geschlossen')) . '</span>';
    echo '<a class="tl-row" href="?e=' . (int)$ev['id'] . '"><span class="tl-img">' . event_logo($ev, 'tl-logo') . '</span>';
    echo '<span>' . e($ev['title']) . ' ' . trim($tags) . '</span>';
    echo '<span>' . e($org) . '</span>';
    echo '<span class="tl-where">' . ($where !== '' ? country_flag($country) . e($where) : '') . '</span>';
    echo '<span>' . e($date) . '</span></a>';
}
// Eckdaten des Turniers (Kopfbereich)
function event_head(array $ev): void {
    $t = [];
    try { $t = iq("SELECT * FROM Tournament WHERE ToId=?", [$ev['to_id']])->fetch() ?: []; } catch (Throwable $x) {}
    $from = fmt_date($t['ToWhenFrom'] ?? ''); $to = fmt_date($t['ToWhenTo'] ?? '');
    $date = ($from === $to) ? $from : trim($from . ' – ' . $to, ' –');
    $o = owner_of($ev); $items = [];
    if ($date !== '') $items[] = [t('Datum'), e($date)];
    $org = event_organizer($t); $where = trim((string)($t['ToWhere'] ?? ''));
    if ($org !== '' && $where !== '') $items[] = [t('Veranstalter') . ' | ' . t('Ort'), e($org) . ' | ' . e($where)];
    elseif ($org !== '') $items[] = [t('Veranstalter'), e($org)];
    elseif ($where !== '') $items[] = [t('Ort'), e($where)];
    if (!empty($ev['reg_start'])) $items[] = [t('Anmeldestart'), e(fmt_date($ev['reg_start']))];
    if (!empty($ev['deadline'])) $items[] = [t('Anmeldeschluss'), e(fmt_date($ev['deadline']))];
    if ($o) $items[] = [t('Organisation'), e($o['fullname'] !== '' ? $o['fullname'] : $o['username']) . ($o['email'] !== '' ? '<br><a class="mail" href="mailto:' . e($o['email']) . '">' . e($o['email']) . '</a>' : '')];
    $img = event_logo($ev, 'evlogo');
    echo '<section class="evhead"><div class="evbody"><h2>' . e($ev['title']) . kind_tag($ev) . '</h2><dl>';
    foreach ($items as [$k, $v]) echo '<div><dt>' . $k . '</dt><dd>' . $v . '</dd></div>';
    echo '</dl>' . doc_buttons($ev) . '</div>' . $img . '</section>';
}

// ---- Uploads (Logo, Ausschreibung) -----------------------------------------
function save_upload(array $f, string $kind): string {          // $kind: 'logo' | 'pdf'
    $err = (int)($f['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) throw new RuntimeException($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE ? t('Datei ist größer als das Server-Limit (upload_max_filesize).') : t('Upload fehlgeschlagen (Code %d).', $err));
    if ($f['size'] > ($kind === 'pdf' ? 10 : 2) * 1048576) throw new RuntimeException(t('Datei zu groß (max. %d MB).', $kind === 'pdf' ? 10 : 2));
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ($kind === 'pdf' ? ['application/pdf' => 'pdf'] : ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'])[$mime] ?? null;
    if (!$ext) throw new RuntimeException($kind === 'pdf' ? t('Nur PDF-Dateien erlaubt.') : t('Nur PNG, JPG oder WebP erlaubt.'));
    if ($kind === 'logo' && !@getimagesize($f['tmp_name'])) throw new RuntimeException(t('Bild ungültig.'));
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    if (!is_file($dir . '/.htaccess')) file_put_contents($dir . '/.htaccess', "Options -Indexes -ExecCGI\n<FilesMatch \"\\.(php|phtml|phar|pl|py|cgi|sh)\$\">\n    Require all denied\n</FilesMatch>\n");
    $name = $kind . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) throw new RuntimeException(t('Datei konnte nicht gespeichert werden (Schreibrechte für uploads/ prüfen).'));
    return $name;
}
function delete_upload(?string $name): void {
    if ($name && preg_match('/^(logo|pdf)-[0-9a-f]{16}\.(pdf|png|jpg|webp)$/', $name)) @unlink(__DIR__ . '/uploads/' . $name);
}

// ---- Sicheres HTML (Impressum, Zusatztexte): Nur harmlose Tags, keine Skripte/Attribute -------------------
// Einfaches Markdown -> HTML (alles wird zuerst maskiert, nur sichere Links): **fett**, *kursiv*, [Text](URL), <https://...>, <mail@...>, E-Mail/URL automatisch,
// # Überschriften, - Listen, 1. Listen, > Zitat, | Tabellen, ---, \* Zeichen maskieren; jeder Zeilenumbruch bleibt ein harter Umbruch
function md_inline(string $s): string {
    $s = e($s); $ph = [];
    $hold = function (string $html) use (&$ph): string { $k = "\x01" . count($ph) . "\x02"; $ph[$k] = $html; return $k; };
    $a = fn(string $u, string $txt): string => '<a href="' . e($u) . '" rel="noopener noreferrer"' . (stripos($u, 'http') === 0 ? ' target="_blank"' : '') . '>' . $txt . '</a>';
    $s = preg_replace_callback('/\\\\([\\\\`*_{}\[\]()#+.!|~-])/', fn($m) => $hold($m[1]), $s);
    $s = preg_replace_callback('/&lt;((?:https?:\/\/|mailto:)\S*?)&gt;/i', fn($m) => $hold($a(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), $m[1])), $s);
    $s = preg_replace_callback('/&lt;([A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,})&gt;/', fn($m) => $hold('<a href="mailto:' . $m[1] . '">' . $m[1] . '</a>'), $s);
    $s = preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '<strong>$1</strong>', $s);
    $s = preg_replace('/(?<![\w*])\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?![\w*])/u', '<em>$1</em>', $s);
    $s = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/u', function ($m) use ($hold, $a) {
        $u = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
        if (!preg_match('~^(https?://|mailto:|tel:|/|#)~i', $u)) return $m[0];
        return $hold($a($u, $m[1]));
    }, $s);
    $s = preg_replace_callback('~(?<![\w"=/>])(https?://[^\s<]*[^\s<.,;:!?)])~i', fn($m) => $hold($a(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), $m[1])), $s);
    $s = preg_replace('/(?<![\w@.])([A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,})/', '<a href="mailto:$1">$1</a>', $s);
    return strtr($s, $ph);
}
function md_to_html(string $md): string {
    $lines = preg_split('/\R/u', trim($md)) ?: [];
    $out = ''; $p = []; $list = ''; $li = []; $gap = false; $tbl = []; $quote = [];
    $endP = function () use (&$p, &$out) { if ($p) { $out .= '<p>' . implode('<br>', array_map('md_inline', $p)) . '</p>'; $p = []; } };
    $endL = function () use (&$list, &$li, &$out) {
        if ($list === '') return;
        $out .= '<' . $list . '>';
        foreach ($li as $x) $out .= '<li>' . implode('<br>', array_map('md_inline', $x)) . '</li>';
        $out .= '</' . $list . '>'; $list = ''; $li = [];
    };
    $endQ = function () use (&$quote, &$out) { if ($quote) { $out .= '<blockquote>' . md_to_html(implode("\n", $quote)) . '</blockquote>'; $quote = []; } };
    $endT = function () use (&$tbl, &$out) {
        if (!$tbl) return;
        $rows = array_map(fn($l) => array_map('trim', explode('|', trim(trim($l), '|'))), $tbl);
        $head = count($rows) > 1 && !array_filter($rows[1], fn($c) => !preg_match('/^:?-{2,}:?$/', $c));
        $out .= '<table>';
        foreach ($rows as $i => $cells) {
            if ($head && $i === 1) continue;
            $tag = $head && $i === 0 ? 'th' : 'td';
            $out .= '<tr>' . implode('', array_map(fn($c) => "<$tag>" . md_inline($c) . "</$tag>", $cells)) . '</tr>';
        }
        $out .= '</table>'; $tbl = [];
    };
    $isItem = fn(string $t): bool => (bool)preg_match('/^\s*([-*+]|\d+[.)])\s+\S/u', $t);
    $isBlock = fn(string $t): bool => (bool)preg_match('/^\s*(>|\||#{1,6}\s)/u', $t) || (bool)preg_match('/^\s*([-*_])(\s*\1){2,}\s*$/', $t);
    foreach ($lines as $ln) {
        $t = rtrim((string)preg_replace('/\\\\$/', '', rtrim($ln)));                 // Backslash am Zeilenende (harter Umbruch) entfernen
        if (trim($t) === '') { $endP(); $endT(); $endQ(); if ($list !== '') $gap = true; continue; }
        $was = $gap; $gap = false;
        if ($list !== '' && !$isItem($t) && !$isBlock($t) && (!$was || preg_match('/^\s{2,}\S/', $t))) { $li[count($li) - 1][] = trim($t); continue; }   // Folgezeile eines Listenpunkts
        if ($was && $list !== '' && !$isItem($t)) $endL();
        if (preg_match('/^\s*>\s?(.*)$/u', $t, $m)) { $endP(); $endL(); $endT(); $quote[] = $m[1]; continue; }
        $endQ();
        if (preg_match('/^\s*\|/', $t)) { $endP(); $endL(); $tbl[] = $t; continue; }
        $endT();
        if (preg_match('/^(#{1,6})\s+(.+?)\s*#*$/u', $t, $m)) { $endP(); $endL(); $n = min(5, strlen($m[1]) + 2); $out .= "<h$n>" . md_inline($m[2]) . "</h$n>"; continue; }
        if (preg_match('/^\s*([-*_])(\s*\1){2,}\s*$/', $t)) { $endP(); $endL(); $out .= '<hr>'; continue; }
        if (preg_match('/^\s*([-*+]|\d+[.)])\s+(\S.*)$/u', $t, $m)) {
            $tag = ctype_digit($m[1][0]) ? 'ol' : 'ul';
            $endP();
            if ($list !== $tag) { $endL(); $list = $tag; }
            $li[] = [$m[2]]; continue;
        }
        $endL();
        $p[] = trim($t);
    }
    $endP(); $endL(); $endT(); $endQ();
    return $out;
}
function sanitize_html(string $html): string {
    $html = trim($html);
    if ($html === '') return '';
    $mail = fn(string $h) => preg_replace('/([A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,})/', '<a href="mailto:$1">$1</a>', $h);
    $probe = (string)preg_replace('~<(?:https?://|mailto:)[^>\s]+>|<[^>\s@]+@[^>\s]+>~i', '', $html);   // Markdown-Autolinks zählen nicht als HTML
    if (!preg_match('~</?[a-z][^>]*>~i', $probe)) return md_to_html($html);                       // reiner Text bzw. Markdown
    if (!class_exists('DOMDocument')) return nl2br(e(strip_tags($html)));
    $ok = ['p', 'br', 'a', 'strong', 'b', 'em', 'i', 'u', 'ul', 'ol', 'li', 'h2', 'h3', 'h4', 'h5', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'div', 'span', 'hr', 'small', 'address', 'blockquote', 'sup', 'sub'];
    $drop = ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'link', 'meta', 'svg', 'math', 'base'];
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><div id="root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    $root = $doc->getElementById('root');
    if (!$root) return nl2br(e(strip_tags($html)));
    $clean = function (DOMNode $n) use (&$clean, $ok, $drop): void {
        foreach (iterator_to_array($n->childNodes) as $c) {
            if ($c instanceof DOMComment || $c instanceof DOMProcessingInstruction) { $n->removeChild($c); continue; }
            if (!($c instanceof DOMElement)) continue;
            $tag = strtolower($c->tagName);
            if (in_array($tag, $drop, true)) { $n->removeChild($c); continue; }
            $clean($c);
            if (!in_array($tag, $ok, true)) { while ($c->firstChild) $n->insertBefore($c->firstChild, $c); $n->removeChild($c); continue; }
            foreach (iterator_to_array($c->attributes) as $a) {
                $name = strtolower($a->name);
                if ($tag === 'a' && $name === 'href' && preg_match('~^(https?://|mailto:|tel:|/|#)~i', trim($a->value))) continue;
                if (in_array($name, ['colspan', 'rowspan'], true)) continue;
                $c->removeAttribute($a->name);
            }
            if ($tag === 'a') { $c->setAttribute('rel', 'noopener noreferrer'); if (stripos((string)$c->getAttribute('href'), 'http') === 0) $c->setAttribute('target', '_blank'); }
        }
    };
    $clean($root);
    $out = ''; foreach ($root->childNodes as $c) $out .= $doc->saveHTML($c);
    return $out;
}
// Begrenzt Anfragen je IP (z. B. Lizenz-Abfrage): true = erlaubt
function rate_limit(string $key, int $max, int $window, bool $perIp = true): bool {
    $k = substr(hash('sha256', $key . '|' . ($perIp ? ($_SERVER['REMOTE_ADDR'] ?? '') : 'global')), 0, 40);
    q("DELETE FROM reg_ratelimit WHERE ts < ?", [time() - 3600]);
    if ((int)q("SELECT COUNT(*) FROM reg_ratelimit WHERE k=? AND ts > ?", [$k, time() - $window])->fetchColumn() >= $max) return false;
    q("INSERT INTO reg_ratelimit (k,ts) VALUES (?,?)", [$k, time()]);
    return true;
}
// PayPal.Me-Link (optional, ohne Skripte/Cookies – nur ein Link)
function paypal_url(array $ev, ?float $amount = null): string {
    $h = trim((string)($ev['paypal_me'] ?? '')); if ($h === '') return '';
    $h = trim((string)preg_replace('~^(https?://)?(www\.)?paypal\.me/~i', '', $h), '/');
    if (!preg_match('/^[A-Za-z0-9._-]{1,60}$/', $h)) return '';
    $fee = $amount !== null ? (string)$amount : str_replace(',', '.', (string)preg_replace('/[^0-9.,]/', '', (string)($ev['fee'] ?? '')));
    return 'https://www.paypal.me/' . $h . (is_numeric($fee) && (float)$fee > 0 ? '/' . number_format((float)$fee, 2, '.', '') . 'EUR' : '');
}

// ---- Länder (IOC-Codes) für ausländische Schützen -----------------------------------------
function ioc_countries(): array {
    return ['GER' => ['Deutschland', 'Germany'], 'SUI' => ['Schweiz', 'Switzerland'], 'ITA' => ['Italien', 'Italy'], 'CZE' => ['Tschechien', 'Czechia'], 'SVK' => ['Slowakei', 'Slovakia'],
        'HUN' => ['Ungarn', 'Hungary'], 'SLO' => ['Slowenien', 'Slovenia'], 'CRO' => ['Kroatien', 'Croatia'], 'POL' => ['Polen', 'Poland'], 'LIE' => ['Liechtenstein', 'Liechtenstein'],
        'FRA' => ['Frankreich', 'France'], 'NED' => ['Niederlande', 'Netherlands'], 'BEL' => ['Belgien', 'Belgium'], 'LUX' => ['Luxemburg', 'Luxembourg'], 'DEN' => ['Dänemark', 'Denmark'],
        'SWE' => ['Schweden', 'Sweden'], 'NOR' => ['Norwegen', 'Norway'], 'FIN' => ['Finnland', 'Finland'], 'GBR' => ['Großbritannien', 'Great Britain'], 'IRL' => ['Irland', 'Ireland'],
        'ESP' => ['Spanien', 'Spain'], 'POR' => ['Portugal', 'Portugal'], 'GRE' => ['Griechenland', 'Greece'], 'TUR' => ['Türkei', 'Türkiye'], 'ROU' => ['Rumänien', 'Romania'],
        'BUL' => ['Bulgarien', 'Bulgaria'], 'SRB' => ['Serbien', 'Serbia'], 'BIH' => ['Bosnien und Herzegowina', 'Bosnia and Herzegovina'], 'MKD' => ['Nordmazedonien', 'North Macedonia'],
        'MNE' => ['Montenegro', 'Montenegro'], 'UKR' => ['Ukraine', 'Ukraine'], 'LTU' => ['Litauen', 'Lithuania'], 'LAT' => ['Lettland', 'Latvia'], 'EST' => ['Estland', 'Estonia'],
        'ISR' => ['Israel', 'Israel'], 'USA' => ['USA', 'USA'], 'CAN' => ['Kanada', 'Canada'], 'JPN' => ['Japan', 'Japan'], 'KOR' => ['Südkorea', 'South Korea'], 'CHN' => ['China', 'China'],
        'IND' => ['Indien', 'India'], 'AUS' => ['Australien', 'Australia'], 'BRA' => ['Brasilien', 'Brazil']];
}
function ioc_name(string $code, ?string $lang = null): string { $c = ioc_countries()[$code] ?? null; return $c ? $c[($lang ?? lang()) === 'en' ? 1 : 0] : $code; }

// ---- Texte ------------------------------------------------------------------
function ref_code(int $eventId, int $entryId): string { return sprintf('A%d-%05d', $eventId, $entryId); }
// Verwendungszweck: Freitext des Veranstalters, Platzhalter {ref} {vorname} {nachname}
function purpose_text(array $ev, array $e, string $ref): string {
    $t = trim((string)($ev['ref_text'] ?? ''));
    return $t === '' ? $ref : strtr($t, ['{ref}' => $ref, '{vorname}' => $e['firstname'], '{nachname}' => $e['lastname']]);
}
// Zusatzfelder je Turnier, eine Zeile je Feld: "Bezeichnung", "Bezeichnung: A | B" (Auswahl), * am Zeilenende = Pflicht
function extra_defs(array $ev): array {
    $out = [];
    foreach (preg_split('/\R/u', (string)($ev['extra_fields'] ?? '')) ?: [] as $line) {
        $line = trim($line); $req = str_ends_with($line, '*'); $line = rtrim($line, '* ');
        [$label, $opts] = array_pad(explode(':', $line, 2), 2, '');
        $dep = str_starts_with($label, '>'); $label = ltrim($label, '> ');     // ">" = nur sichtbar, wenn das Feld davor "Ja" ist
        if (trim($label) === '') continue;
        $names = []; $price = [];                                   // Auswahl mit Sonderkosten: "Schnitzel=12.50"
        foreach (array_filter(array_map('trim', explode('|', $opts)), fn($o) => $o !== '') as $o) {
            if (preg_match('/^=\s*(\d+(?:[.,]\d{1,2})?)$/', $o, $m)) { $price['*'] = (float)str_replace(',', '.', $m[1]); continue; }   // Preis für Freitextfeld
            if (preg_match('/^(.*?)\s*=\s*(\d+(?:[.,]\d{1,2})?)\s*€?$/u', $o, $m) && $m[1] !== '') { $o = $m[1]; $price[$o] = (float)str_replace(',', '.', $m[2]); }
            $names[] = $o;
        }
        $out[] = [trim($label), $names, $req, $price, $dep && $out];
    }
    return array_slice($out, 0, 10);
}
function extra_inputs(array $ev, array $val, bool $public = true): string {
    $h = '';
    foreach (extra_defs($ev) as $i => [$label, $opts, $req, $price, $dep]) {
        $v = is_string($val[$i] ?? null) ? $val[$i] : ''; $r = $req && $public && !$dep ? ' required' : '';
        $h .= '<label class="wide"' . ($dep ? ' data-dep="' . ($i - 1) . '" data-req="' . (int)($req && $public) . '"' : '') . '>' . e($label) . ($req ? ' *' : '');
        if ($opts) {
            $h .= '<select name="extra[' . $i . ']"' . $r . '><option value="">–</option>';
            foreach ($opts as $o) $h .= '<option value="' . e($o) . '"' . ($v === $o ? ' selected' : '') . '>' . e($o . (isset($price[$o]) ? ' (+' . money($price[$o], lang()) . ')' : '')) . '</option>';
            $h .= '</select>';
        } else $h .= (isset($price['*']) ? ' (+' . money($price['*'], lang()) . ')' : '') . '<input name="extra[' . $i . ']" maxlength="200" value="' . e($v) . '"' . $r . '>';
        $h .= '</label>';
    }
    if (array_filter(array_column(extra_defs($ev), 4)))
        $h .= '<script>document.querySelectorAll("[data-dep]").forEach(function(l){var s=document.querySelector(\'[name="extra[\'+l.dataset.dep+\']"]\'),f=l.querySelector("input,select");if(!s||!f)return;'
            . 'function u(){var on=/^(ja|yes)$/i.test(s.value);l.style.display=on?"":"none";f.required=on&&l.dataset.req==="1";if(!on)f.value="";}s.addEventListener("change",u);u();});</script>';
    return $h;
}
function extra_read(array $ev, $post, array &$err): array {
    $out = [];
    $prev = '';
    foreach (extra_defs($ev) as $i => [$label, $opts, $req, , $dep]) {
        $v = is_array($post) && is_string($post[$i] ?? null) ? mb_substr(trim($post[$i]), 0, 200) : '';
        if ($opts && !in_array($v, $opts, true)) $v = '';
        $hidden = $dep && !in_array(mb_strtolower($prev), ['ja', 'yes'], true);
        if ($hidden) $v = '';
        if ($req && !$hidden && $v === '') $err[] = t('Bitte ausfüllen: %s', $label);
        $out[$label] = $prev = $v;
    }
    return $out;
}
function extra_vals(array $r): array { return json_decode((string)($r['extra'] ?? ''), true) ?: []; }
function extra_text(array $r): string {
    $p = [];
    foreach (extra_vals($r) as $k => $v) if ($v !== '') $p[] = $k . ': ' . $v;
    return implode('; ', $p);
}
function extra_save(int $id, array $v): void { if ($v) q("UPDATE reg_entries SET extra=? WHERE id=?", [json_encode($v, JSON_UNESCAPED_UNICODE), $id]); }
// ---- Nenngeld je Altersklasse und Sonderkosten ----
function money(float $v, string $lang = 'de'): string { return $lang === 'en' ? '€' . number_format($v, 2, '.', ',') : number_format($v, 2, ',', '.') . ' €'; }
function fee_num($s): ?float { $s = str_replace(',', '.', (string)preg_replace('/[^0-9.,]/', '', (string)$s)); return is_numeric($s) ? (float)$s : null; }
function fee_classes(array $ev): array { return json_decode((string)($ev['fee_class'] ?? ''), true) ?: []; }
function fees_used(array $ev): bool {
    if (fee_num($ev['fee'] ?? '') !== null || fee_classes($ev)) return true;
    foreach (extra_defs($ev) as $d) if ($d[3]) return true;
    return false;
}
function class_fee(array $ev, string $class): float { return (float)(fee_classes($ev)[$class] ?? fee_num($ev['fee'] ?? '') ?? 0); }
function calc_amount(array $ev, string $class, array $vals): float {
    $sum = class_fee($ev, $class);
    foreach (extra_defs($ev) as [$label, $opts, , $price]) {
        $v = (string)($vals[$label] ?? '');
        if ($v !== '') $sum += $price[$opts ? $v : '*'] ?? 0;          // Freitext: Preis, sobald etwas eingetragen ist
    }
    return round($sum, 2);
}
// Sonderangaben gelten bei Mannschaften nur einmal (erster Schütze der Mannschaft)
function extra_counts(array $r): bool {
    static $first = [];
    $t = (int)($r['team_id'] ?? 0);
    if (!$t) return true;
    $first[$t] ??= (int)q("SELECT MIN(id) FROM reg_entries WHERE team_id=?", [$t])->fetchColumn();
    return (int)$r['id'] === $first[$t];
}
function entry_amount(array $ev, array $r): float {
    if (isset($r['amount'])) return (float)$r['amount'];
    return calc_amount($ev, (string)($r['class'] ?? ''), extra_counts($r) ? extra_vals($r) : []);
}
function amount_save(int $id, float $v): void { q("UPDATE reg_entries SET amount=? WHERE id=?", [$v, $id]); }

function qual_text(array $r): string {
    if ((int)($r['qtype'] ?? 0) === 3) return ($r['qe'] ?? '') !== '' ? 'Ausnahme/Sonderregelung: ' . $r['qe'] : 'wird nachgereicht';
    if ((int)($r['qtype'] ?? 0) === 1) return '3 Turniere: ' . implode('; ', array_filter([$r['q1'], $r['q2'], $r['q3']]));
    if ((int)($r['qtype'] ?? 0) === 2) return 'ÖM/ÖSTM ' . $r['qy'] . ': ' . $r['qe'];
    return '';
}

// ---- Protokoll der Anmeldungen (Backend -> Protokoll) -------------------------------------------------
const LOG_ACTIONS = ['anmeldung' => 'Neue Anmeldung', 'bezahlt' => 'Als bezahlt markiert', 'zurueck' => 'Zahlung zurückgesetzt', 'bearbeitet' => 'Anmeldung bearbeitet', 'verschoben' => 'Durchgang gewechselt',
    'geloescht' => 'Anmeldung gelöscht', 'import' => 'Import', 'ianseo_neu' => 'Nach ianseo übertragen', 'ianseo_entfernt' => 'Aus ianseo entfernt', 'abgleich' => 'Lizenzabgleich',
    'turnier_auf' => 'Turnier geöffnet', 'backup' => 'Backup heruntergeladen', 'restore' => 'Backup eingespielt', 'turnier_zu' => 'Turnier geschlossen', 'durchgang_auf' => 'Durchgang geöffnet', 'durchgang_zu' => 'Durchgang geschlossen', 'turnier_geloescht' => 'Turnier entfernt', 'rundmail' => 'Rundmail gesendet', 'nachweis_ok' => 'Nachweis bestätigt', 'nachweis_zurueck' => 'Nachweis zurückgenommen', 'lizenz_ok' => 'Lizenz bestätigt', 'lizenz_zurueck' => 'Lizenz zurückgehalten', 'verein_uebernommen' => 'Verein aus Schützenliste übernommen'];
function log_event(string $action, ?int $eventId = null, ?int $entryId = null, string $details = '', ?string $actor = null): void {
    try {
        q("INSERT INTO reg_log (ts,event_id,entry_id,user_id,actor,action,details) VALUES (?,?,?,?,?,?,?)",
          [date('Y-m-d H:i:s'), $eventId, $entryId, uid() ?: null, mb_substr($actor ?? (uid() ? (string)($_SESSION['un'] ?? '') : 'Teilnehmer/in'), 0, 80), $action, mb_substr($details, 0, 500)]);
        if (mt_rand(1, 100) === 1) q("DELETE FROM reg_log WHERE ts < ?", [date('Y-m-d H:i:s', time() - 730 * 86400)]);      // Aufbewahrung höchstens 24 Monate
    } catch (Throwable $x) { error_log('[anmeldung] Protokoll: ' . $x->getMessage()); }
}

// ---- Mail-Konfiguration aus den Einstellungen (Passwörter verschlüsselt in der DB) ------------------
function secret_key(): string { global $CFG; return hash('sha256', ($CFG['secret'] ?? '') . '|' . ($CFG['db']['pass'] ?? '') . '|reg', true); }
function enc(string $s): string {
    if ($s === '' || !function_exists('openssl_encrypt')) return $s;
    $iv = random_bytes(12); $tag = '';
    $c = openssl_encrypt($s, 'aes-256-gcm', secret_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $c === false ? $s : 'v1:' . base64_encode($iv . $tag . $c);
}
function dec(string $s): string {
    if (!str_starts_with($s, 'v1:') || !function_exists('openssl_decrypt')) return $s;
    $raw = (string)base64_decode(substr($s, 3));
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', secret_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $p === false ? '' : $p;
}
function mail_cfg(): array {
    global $CFG;
    $j = setting('mail_config');
    if ($j !== '' && is_array($c = json_decode($j, true))) {
        foreach (['smtp', 'imap'] as $k) if (isset($c[$k]['pass'])) $c[$k]['pass'] = dec((string)$c[$k]['pass']);
        return $c;
    }
    return $CFG['mail'] ?? [];                // Rückfall: config.php (ältere Installationen)
}

// ---- Mail (SMTP, optional IMAP-Ablage, oder PHP mail()) -------------------------
function mail_build(string $from, string $name, string $to, string $subject, string $body, string $reply = ''): string {
    $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
    $h = ['Date: ' . date('r'), 'From: ' . ($name !== '' ? $enc($name) . ' ' : '') . '<' . $from . '>', 'To: <' . $to . '>',
          'Subject: ' . $enc($subject), 'Message-ID: <' . bin2hex(random_bytes(8)) . '@' . preg_replace('/^.*@/', '', $from) . '>',
          'MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: base64'];
    if ($reply !== '' && filter_var($reply, FILTER_VALIDATE_EMAIL)) $h[] = 'Reply-To: <' . $reply . '>';
    return implode("\r\n", $h) . "\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
}
function smtp_send(array $c, string $from, string $to, string $raw): void {
    $sec = $c['secure'] ?? 'tls';
    $fp = @stream_socket_client(($sec === 'ssl' ? 'ssl://' : 'tcp://') . $c['host'] . ':' . (int)$c['port'], $en, $es, 15);
    if (!$fp) throw new RuntimeException(t('SMTP-Verbindung fehlgeschlagen: %s', $es));
    stream_set_timeout($fp, 15);
    $read = function () use ($fp): string { $r = ''; while (($l = fgets($fp, 515)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
    $cmd = function (string $c2, array $ok) use ($fp, $read): string {
        if ($c2 !== '') fwrite($fp, $c2 . "\r\n");
        $r = $read(); if (!in_array((int)substr($r, 0, 3), $ok, true)) throw new RuntimeException('SMTP: ' . trim($r)); return $r;
    };
    $host = gethostname() ?: 'localhost';
    $cmd('', [220]); $cmd('EHLO ' . $host, [250]);
    if ($sec === 'tls') {
        $cmd('STARTTLS', [220]);
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException(t('SMTP: TLS-Verhandlung fehlgeschlagen.'));
        $cmd('EHLO ' . $host, [250]);
    }
    if (!empty($c['user'])) { $cmd('AUTH LOGIN', [334]); $cmd(base64_encode($c['user']), [334]); $cmd(base64_encode((string)$c['pass']), [235]); }
    $cmd('MAIL FROM:<' . $from . '>', [250]); $cmd('RCPT TO:<' . $to . '>', [250, 251]); $cmd('DATA', [354]);
    fwrite($fp, $raw . ".\r\n"); $cmd('', [250]);
    try { $cmd('QUIT', [221]); } catch (Throwable $x) {}
    fclose($fp);
}
function imap_save_sent(array $c, string $raw): void {
    $sec = $c['secure'] ?? 'ssl';
    $fp = @stream_socket_client(($sec === 'ssl' ? 'ssl://' : 'tcp://') . $c['host'] . ':' . (int)$c['port'], $en, $es, 15);
    if (!$fp) throw new RuntimeException(t('IMAP-Verbindung fehlgeschlagen: %s', $es));
    stream_set_timeout($fp, 15);
    fgets($fp);                                                          // Begrüßung
    $n = 0;
    $run = function (string $cmd, ?string $literal = null) use (&$n, $fp): void {
        $t = 'A' . ++$n; fwrite($fp, "$t $cmd\r\n");
        if ($literal !== null) {
            $l = fgets($fp); if ($l === false || $l[0] !== '+') throw new RuntimeException('IMAP: ' . trim((string)$l));
            fwrite($fp, $literal . "\r\n");
        }
        while (($l = fgets($fp)) !== false) {
            if (str_starts_with($l, $t . ' ')) { if (!str_starts_with($l, $t . ' OK')) throw new RuntimeException('IMAP: ' . trim($l)); return; }
        }
        throw new RuntimeException(t('IMAP: keine Antwort'));
    };
    if ($sec === 'tls') { $run('STARTTLS'); if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException(t('IMAP: TLS fehlgeschlagen.')); }
    $q = fn(string $s) => '"' . addcslashes($s, '"\\') . '"';
    $run('LOGIN ' . $q((string)$c['user']) . ' ' . $q((string)$c['pass']));
    $run('APPEND ' . $q((string)($c['folder'] ?? 'Sent')) . ' (\\Seen) {' . strlen($raw) . '}', $raw);
    try { $run('LOGOUT'); } catch (Throwable $x) {}
    fclose($fp);
}
// ---- Eigener SMTP-Server je Turnier / own SMTP server per tournament -------------------------------
function event_mail_cfg(int $eid): array {
    $c = json_decode(setting('mail_event_' . $eid), true);
    if (!is_array($c) || empty($c['host'])) return [];
    $c['pass'] = dec((string)($c['pass'] ?? ''));
    return $c;
}
function event_smtp_send(array $c, string $to, string $subject, string $body, string $reply = ''): void {
    $name = str_replace(["\r", "\n"], '', (string)($c['from_name'] ?? ''));
    smtp_send($c, (string)$c['from'], $to, mail_build((string)$c['from'], $name, $to, $subject, $body, $reply));
}

// Rückgabe: null = ok, sonst Fehlertext. driver 'smtp' (optional mit Rückfall auf mail()) oder 'mail'.
function send_mail(string $to, string $subject, string $body, ?string $replyTo = null, int $eventId = 0): ?string {
    $m = mail_cfg();
    if (!empty($GLOBALS['no_mail'])) return null;                       // z. B. während eines Imports
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return t('Ungültige Empfängeradresse.');
    $own = $eventId ? event_mail_cfg($eventId) : [];
    $ownError = null;
    if ($own) {
        try { event_smtp_send($own, $to, $subject, $body, (string)$replyTo); return null; }
        catch (Throwable $x) { $ownError = $x->getMessage(); error_log('[anmeldung] SMTP Turnier ' . $eventId . ': ' . $ownError); }
    }
    if (empty($m['enabled'])) return $ownError ?? t('E-Mail-Versand ist nicht aktiviert (Einstellungen → Mailserver).');
    if ($ownError !== null) {                                            // Rückfall auf den zentralen Server
        $err = send_mail($to, $subject, $body, $replyTo);
        return $err ?? t('Mail gesendet, aber über den zentralen Server, weil der Turnier-Server fehlschlug: %s', $ownError);
    }
    $from = (string)($m['from'] ?? ''); $name = str_replace(["\r", "\n"], '', (string)($m['from_name'] ?? ''));
    $note = null;
    if (($m['driver'] ?? 'mail') === 'smtp') {
        try {
            $raw = mail_build($from, $name, $to, $subject, $body, (string)$replyTo);
            smtp_send($m['smtp'] ?? [], $from, $to, $raw);
            if (!empty($m['imap']['enabled'])) {
                try { imap_save_sent($m['imap'], $raw); }
                catch (Throwable $x) { return t('Mail gesendet, aber Ablage per IMAP fehlgeschlagen: %s', $x->getMessage()); }
            }
            return null;
        } catch (Throwable $x) {
            if (empty($m['fallback_mail'])) return $x->getMessage();
            $note = t('SMTP fehlgeschlagen (%s), Rückfall auf mail()', $x->getMessage());
            error_log('[anmeldung] ' . $note);
        }
    }
    $h = 'From: ' . $name . ' <' . $from . ">\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8";
    if ($replyTo !== null && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $h .= "\r\nReply-To: " . $replyTo;
    if (!@mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $h, '-f' . $from)) return ($note ? $note . ' – ' : '') . t('mail() fehlgeschlagen.');
    return $note ? t('Mail wurde per mail() gesendet. Hinweis: %s', $note) : null;
}

// ---- Anmeldung offen/geschlossen (Turnier und Durchgänge) -------------------------------------------
// Offen: freigegeben, Anmeldestart erreicht und Anmeldeschluss (inkl. dieses Tages) nicht überschritten
// Open: released, registration start reached and deadline (including that day) not passed
function event_is_open(array $ev): bool {
    $today = date('Y-m-d');
    if (empty($ev['is_open'])) return false;
    if (!empty($ev['reg_start']) && $ev['reg_start'] > $today) return false;
    if (!empty($ev['deadline']) && $ev['deadline'] < $today) return false;
    return true;
}
// Der Anmeldestart liegt noch in der Zukunft
// The registration start is still in the future
function event_starts_later(array $ev): bool {
    if (empty($ev['reg_start']) || $ev['reg_start'] <= date('Y-m-d')) return false;
    return !empty($ev['is_open']) || !empty($ev['auto_open']);
}
// Statustext fürs Backend / status text for the back office
function event_state(array $ev): string {
    if (event_starts_later($ev)) return t('öffnet am %s', fmt_date($ev['reg_start']));
    if (empty($ev['is_open'])) return t('geschlossen');
    return event_is_open($ev) ? t('offen') : t('geschlossen (Anmeldeschluss erreicht)');
}
// Schaltet Turniere zum Anmeldestart auf "offen", wenn die Option gesetzt ist (einmalig)
// Opens tournaments on their registration start date if the option is set (once)
function auto_open_events(): void {
    try {
        $today = date('Y-m-d');
        $sql = "SELECT id,title FROM reg_events WHERE auto_open=1 AND reg_start IS NOT NULL AND reg_start <= ? AND (deadline IS NULL OR deadline >= ?)";
        foreach (q($sql, [$today, $today])->fetchAll() as $r) {
            $st = q("UPDATE reg_events SET is_open=1, auto_open=0 WHERE id=? AND auto_open=1", [$r['id']]);
            if ($st->rowCount() > 0) {
                log_event('turnier_auf', (int)$r['id'], null, $r['title'] . ' (automatisch zum Anmeldestart)', 'automatisch');
            }
        }
    } catch (Throwable $x) {
        error_log('[anmeldung] Anmeldestart: ' . $x->getMessage());
    }
}

// Durchgang offen = Turnier offen, nicht manuell geschlossen und ein eigener Anmeldeschluss (nur früher möglich) nicht überschritten
function session_is_open(array $ev, array $s): bool {
    if (!event_is_open($ev) || !empty($s['closed'])) return false;
    return empty($s['deadline']) || $s['deadline'] >= date('Y-m-d');
}

// ---- E-Mail-Texte je Turnier (Platzhalter in {geschweiften Klammern}) ---------------------------------
// Nenngeld als Text, z. B. "25,00 €"; leer, wenn nichts eingetragen ist
// Entry fee as text, e.g. "25,00 €"; empty if nothing is set
function fee_text(array $ev, string $lang = 'de'): string {
    $raw = trim((string)($ev['fee'] ?? ''));
    if ($raw === '') return '';
    $num = str_replace(',', '.', (string)preg_replace('/[^0-9.,]/', '', $raw));
    if (!is_numeric($num)) return $raw;
    if ($lang === 'en') return '€' . number_format((float)$num, 2, '.', ',');
    return number_format((float)$num, 2, ',', '.') . ' €';
}
// Ersetzt {platzhalter}, Groß-/Kleinschreibung egal, unbekannte bleiben stehen
// Replaces {placeholders}, case-insensitive, unknown ones stay as they are
function fill_vars(string $tpl, array $vars): string {
    $map = [];
    foreach ($vars as $k => $v) $map[strtolower((string)$k)] = (string)$v;
    $fn = fn($m) => $map[strtolower($m[1])] ?? $m[0];
    return (string)preg_replace_callback('/\{([A-Za-z_]+)\}/', $fn, $tpl);
}
function mail_vars(array $ev, array $e, array $s, string $ref, string $lang): array {
    $o = owner_of($ev);
    $used = fees_used($ev); $sum = $used ? entry_amount($ev, $e) : null;
    return ['vorname' => (string)$e['firstname'], 'nachname' => (string)$e['lastname'], 'name' => $e['firstname'] . ' ' . $e['lastname'], 'turnier' => (string)$ev['title'],
        'durchgang' => (string)(($s['name'] ?? '') !== '' ? $s['name'] : tl($lang, 'Durchgang') . ' ' . ($s['no'] ?? '')), 'ref' => $ref, 'verwendungszweck' => purpose_text($ev, $e, $ref),
        'zahlungsinfo' => (string)($ev['pay_info'] ?? ''), 'paypal' => paypal_url($ev, $sum), 'betrag' => $used ? money($sum, $lang) : '', 'verein' => (string)($e['club'] ?? ''), 'lizenz' => (string)($e['license'] ?? ''),
        'bogenklasse' => (string)($e['division'] ?? ''), 'altersklasse' => (string)($e['class'] ?? ''), 'anmeldeschluss' => fmt_date($ev['deadline'] ?? ''),
        'anmeldestart' => fmt_date($ev['reg_start'] ?? ''), 'nenngeld' => $used ? money($sum, $lang) : fee_text($ev, $lang),
        'organisation' => $o ? trim(($o['fullname'] !== '' ? $o['fullname'] : $o['username']) . ($o['email'] !== '' ? ' <' . $o['email'] . '>' : '')) : ''];
}
// Eigener Text des Turniers (Sprache des Teilnehmers, sonst die andere Sprache); null = Standardtext
function mail_tpl(array $ev, string $kind, string $lang, array $vars): ?array {
    $t = json_decode((string)($ev['mail_tpl'] ?? ''), true);
    if (!is_array($t) || empty($t[$kind])) return null;
    foreach ([$lang, $lang === 'en' ? 'de' : 'en'] as $l) {
        $b = trim((string)($t[$kind][$l]['b'] ?? ''));
        if ($b !== '') return [fill_vars(trim((string)($t[$kind][$l]['s'] ?? '')), $vars), fill_vars($b, $vars)];
    }
    return null;
}
// Betreff und Text: eigener Turnier-Text oder Standardtext. $kind: 'reg' = Anmeldung eingegangen, 'ok' = Startplatz bestätigt
function mail_render(array $ev, string $kind, string $lang, array $v): array {
    $custom = mail_tpl($ev, $kind, $lang, $v);
    if ($kind === 'reg') {
        $subj = tl($lang, 'Anmeldung eingegangen: %s', $ev['title']);
        $body = tl($lang, 'Hallo %s,', $v['vorname']) . "\n\n" . tl($lang, 'deine Anmeldung zu „%s“ ist eingegangen. Du stehst auf der Warteliste, bis die Zahlung verbucht ist.', $ev['title']) . "\n\n"
              . tl($lang, 'Verwendungszweck: %s', $v['verwendungszweck']) . "\n\n" . ($v['betrag'] !== '' ? tl($lang, 'Betrag: %s', $v['betrag']) . "\n\n" : '') . ($v['zahlungsinfo'] !== '' ? $v['zahlungsinfo'] . "\n\n" : '')
              . ($v['paypal'] !== '' ? tl($lang, 'Alternativ per PayPal: %s', $v['paypal']) . "\n\n" : '') . tl($lang, 'Sobald die Zahlung verbucht ist, bekommst du eine Bestätigung.');
    } else {
        $subj = tl($lang, 'Startplatz bestätigt: %s', $ev['title']);
        $body = tl($lang, 'Hallo %s,', $v['vorname']) . "\n\n" . tl($lang, 'deine Zahlung ist verbucht. Du stehst in der Starterliste von „%s“ (%s).', $ev['title'], $v['durchgang'])
              . "\n" . tl($lang, 'Referenz: %s', $v['ref']) . "\n\n" . tl($lang, 'Schöne Grüße') . "\n" . tl($lang, 'das Organisationsteam');
    }
    return [$custom !== null && $custom[0] !== '' ? $custom[0] : $subj, $custom !== null ? $custom[1] : $body];
}

// ---- Empfänger der Anmeldemails: nur die beim Turnier hinterlegten Personen ------------------------
// Organisationsleitung, Turnierorganisation und Kassier:innen. Administratoren nur, wenn sie dort eingetragen sind.
// Recipients of registration mails: only the people stored for this tournament.
function event_orga_recipients(array $ev): array {
    $rows = q("SELECT email FROM reg_users WHERE id=? OR id IN (SELECT user_id FROM reg_event_orga WHERE event_id=?) OR id IN (SELECT user_id FROM reg_event_users WHERE event_id=?)",
        [(int)($ev['owner_id'] ?? 0), $ev['id'], $ev['id']])->fetchAll();
    $out = [];
    foreach ($rows as $r) if (filter_var($r['email'], FILTER_VALIDATE_EMAIL)) $out[mb_strtolower($r['email'])] = $r['email'];
    return array_values($out);
}
function notify_orga(array $ev, string $subject, string $body): void {
    foreach (event_orga_recipients($ev) as $to) send_mail($to, $subject, $body, null, (int)$ev['id']);
}

// ---- Mail an die Teilnehmer:innen bei Datenänderungen / mail to participants when their data changes ----
// Stand einer Anmeldung als [Sprache, E-Mail, Felder] in der Sprache der Person
function entry_snapshot(array $ev, int $id): ?array {
    $r = q("SELECT * FROM reg_entries WHERE id=?", [$id])->fetch(); if (!$r) return null;
    $l = ($r['lang'] ?? '') === 'en' ? 'en' : 'de';
    $o = ianseo_opts((int)$ev['to_id']);
    $s = q("SELECT no,name FROM reg_sessions WHERE id=?", [$r['session_id']])->fetch() ?: ['no' => '', 'name' => ''];
    $team = !empty($r['team_id']) ? (string)q("SELECT name FROM reg_teams WHERE id=?", [$r['team_id']])->fetchColumn() : '';
    $vals = [
        'Vorname' => (string)$r['firstname'], 'Nachname' => (string)$r['lastname'],
        'Geschlecht' => tl($l, $r['sex'] ? 'Weiblich' : 'Männlich'),
        'Geburtsdatum' => fmt_date($r['dob'] ?? ''), 'Verein' => (string)$r['club'], 'Land' => (string)$r['country'],
        'Lizenznummer' => (string)$r['license'], 'E-Mail' => (string)$r['email'],
        'Bogenklasse' => stat_label((string)$r['division'], $o['div']), 'Altersklasse' => stat_label((string)$r['class'], $o['cls']),
        'Durchgang' => $s['no'] . ($s['name'] !== '' ? ' – ' . $s['name'] : ''),
        'Rollstuhl' => tl($l, !empty($r['wheelchair']) ? 'ja' : 'nein'),
        'Mannschaft' => $team, 'Nachweis' => qual_text($r),
    ];
    return ['lang' => $l, 'email' => (string)$r['email'], 'vals' => $vals];
}
// Vergleicht mit dem Stand vor der Änderung und schickt die Mail. Rückgabe: null = nichts zu tun oder gesendet, sonst Fehlertext.
function notify_change(array $ev, int $id, ?array $before): ?string {
    $now = entry_snapshot($ev, $id);
    if (!$before || !$now) return null;
    $l = $now['lang']; $lines = [];
    foreach ($now['vals'] as $k => $v) {
        $old = $before['vals'][$k] ?? '';
        if ($old !== $v) $lines[] = '- ' . tl($l, 'Änderung bei %s: von „%s“ auf „%s“', tl($l, $k), $old !== '' ? $old : '–', $v !== '' ? $v : '–');
    }
    if (!$lines || !filter_var($now['email'], FILTER_VALIDATE_EMAIL)) return null;
    $owner = owner_of($ev);
    $reply = $owner && filter_var($owner['email'], FILTER_VALIDATE_EMAIL) ? (string)$owner['email'] : null;
    $body = tl($l, 'Hallo %s,', $now['vals']['Vorname']) . "\n\n"
          . tl($l, 'deine Anmeldung zu „%s“ (Referenz %s) wurde geändert:', $ev['title'], ref_code((int)$ev['id'], $id)) . "\n\n"
          . implode("\n", $lines) . "\n\n" . tl($l, 'Falls etwas nicht stimmt, wende dich bitte an die Organisationsleitung.')
          . ($reply ? ' (' . $reply . ')' : '') . "\n\n" . tl($l, 'Schöne Grüße') . "\n" . tl($l, 'das Organisationsteam');
    return send_mail($now['email'], tl($l, 'Änderung deiner Anmeldung: %s', $ev['title']), $body, $reply, (int)$ev['id']);
}

// ---- Starter-/Warteliste ------------------------------------------------
// Rollstuhlfahrer:innen belegen 2 Startplätze / wheelchair users take 2 starting places
function entry_weight(array $e): int { return !empty($e['wheelchair']) ? 2 : 1; }
// Belegte Plätze einer Liste (Rollstuhl zählt doppelt) / places used by a list (wheelchair counts twice)
function places_used(array $rows): int { $n = 0; foreach ($rows as $r) $n += entry_weight($r); return $n; }
const LIC_REVOKED = '(zurückgenommen)';
// Lizenzstatus ohne Klärungsbedarf / licence states that need no confirmation
function lic_clean(array $e): bool {
    $s = (string)($e['lic_check'] ?? '');
    return in_array($s, ['ok', 'auto', 'frei', 'ausland'], true) || ($s === '' && !athletes_available());
}
// Darf übernommen werden: geprüft oder bestätigt. Bereits nach ianseo Übertragene bleiben, solange nicht zurückgehalten.
function lic_ready(array $e): bool {
    if (!empty($e['lic_ok'])) return true;
    if (($e['lic_ok_by'] ?? '') === LIC_REVOKED) return false;
    return !empty($e['en_id']) || lic_clean($e);
}
// Starter: bezahlt, in Zahlungsreihenfolge, bis zur Kapazität (0 = unbegrenzt). Bei ÖM/ÖSTM zusätzlich Nachweis verifiziert.
// Rollstuhlfahrer:innen zählen mit 2 Plätzen: passt ein Platz nicht mehr, kommt die Anmeldung auf die Warteliste.
// Warteliste: Überhang der Vollständigen, dann bezahlt ohne Nachweis, dann unbezahlt.
// Starters: paid, in payment order, up to the capacity (0 = unlimited). For Austrian championships the evidence must be verified too.
// Wheelchair users count as 2 places: when a place no longer fits the registration goes to the waiting list.
// Waiting list: overflow of complete ones, then paid without evidence, then unpaid.
function lists(int $sid): array {
    $cap = (int)q("SELECT capacity FROM reg_sessions WHERE id=?", [$sid])->fetchColumn();
    $kind = q("SELECT e.kind FROM reg_events e JOIN reg_sessions s ON s.event_id=e.id WHERE s.id=?", [$sid])->fetchColumn();
    $oem = $kind === 'oem';
    $sql = "SELECT * FROM reg_entries WHERE session_id=? AND ";
    $ready = q($sql . ($oem ? "paid=1 AND qual_ok=1" : "paid=1") . " ORDER BY paid_at, id", [$sid])->fetchAll();
    $noProof = $oem ? q($sql . "paid=1 AND qual_ok=0 ORDER BY paid_at, id", [$sid])->fetchAll() : [];
    $unpaid = q($sql . "paid=0 ORDER BY created, id", [$sid])->fetchAll();
    $noLic = array_values(array_filter($ready, fn($e) => !lic_ready($e)));     // Lizenz noch nicht geklärt
    $ready = array_values(array_filter($ready, 'lic_ready'));
    $starter = []; $overflow = [];
    if ($cap > 0) {
        $used = 0;
        foreach ($ready as $e) {
            $w = entry_weight($e);
            if ($used + $w <= $cap) { $starter[] = $e; $used += $w; }
            else $overflow[] = $e;
        }
    } else $starter = $ready;
    return [$starter, array_merge($overflow, $noLic, $noProof, $unpaid), $cap];
}

// ---- ianseo-Zugriff -----------------------------------------------------
function ins(string $table, array $row): int {
    static $cols = [];
    if (!isset($cols[$table])) foreach (idb()->query("SHOW COLUMNS FROM `$table`")->fetchAll() as $c) $cols[$table][$c['Field']] = $c;
    $row = array_intersect_key($row, $cols[$table]);               // nur Spalten, die es in dieser ianseo-Version gibt
    foreach ($cols[$table] as $f => $c) {                          // NOT NULL ohne Default -> neutral füllen
        if (array_key_exists($f, $row) || $c['Null'] === 'YES' || $c['Default'] !== null || stripos((string)$c['Extra'], 'auto_increment') !== false) continue;
        $t = strtolower($c['Type']);
        $row[$f] = str_contains($t, 'datetime') ? '0000-00-00 00:00:00' : (str_contains($t, 'timestamp') ? date('Y-m-d H:i:s')
                 : (str_contains($t, 'date') ? '0000-00-00' : (preg_match('/int|decimal|float|double/', $t) ? 0 : '')));
    }
    $names = implode(',', array_map(fn($c) => "`$c`", array_keys($row)));
    iq("INSERT INTO `$table` ($names) VALUES (" . implode(',', array_fill(0, count($row), '?')) . ")", array_values($row));
    return (int)idb()->lastInsertId();
}
// Gästewertung: Altersklasse G, nur wenn sie im ianseo-Turnier angelegt ist
const GUEST_CLASS = 'G';
// Gleiche Person (Lizenz oder Name; Geburtsdatum nur, wenn beide bekannt) schon in dieser Bogen- UND Altersklasse, turnierweit
function entry_duplicate(int $eid, string $lic, string $fn, string $ln, ?string $dob, string $div, string $cls, int $skip = 0): bool {
    return (bool)q("SELECT 1 FROM reg_entries WHERE event_id=? AND division=? AND class=? AND id<>? AND ((?<>'' AND license=?) OR (lower(firstname)=lower(?) AND lower(lastname)=lower(?) AND (dob IS NULL OR ? IS NULL OR dob=?))) LIMIT 1",
        [$eid, $div, $cls, $skip, $lic, $lic, $fn, $ln, $dob, $dob])->fetch();
}
function duplicate_message(array $opts, string $cls): string {
    $m = t('Diese Person ist bei diesem Turnier in dieser Bogen- und Altersklasse bereits angemeldet.');
    if ($cls !== GUEST_CLASS && isset($opts['cls'][GUEST_CLASS])) $m .= ' ' . t('Für einen weiteren Start bitte die Gästewertung verwenden (Altersklasse G).');
    return $m;
}
function ianseo_opts(int $to): array {
    $d = $c = $cs = [];
    try {
        foreach (iq("SELECT DivId,DivDescription FROM Divisions WHERE DivTournament=? AND DivAthlete=1 ORDER BY DivViewOrder", [$to]) as $r) $d[$r['DivId']] = $r['DivDescription'];
        foreach (iq("SELECT ClId,ClDescription FROM Classes WHERE ClTournament=? AND ClAthlete=1 ORDER BY ClViewOrder", [$to]) as $r) $c[$r['ClId']] = $r['ClDescription'];
    } catch (Throwable $x) {}
    // Geschlecht je Altersklasse: 0 = männlich, 1 = weiblich, -1 = beide; fehlt die Spalte, gelten alle Klassen für beide
    // Gender per age class: 0 = male, 1 = female, -1 = both; if the column is missing every class counts for both
    try {
        foreach (iq("SELECT ClId,ClSex FROM Classes WHERE ClTournament=? AND ClAthlete=1", [$to]) as $r) $cs[$r['ClId']] = (int)$r['ClSex'];
    } catch (Throwable $x) {}
    if (isset($c[GUEST_CLASS])) $cs[GUEST_CLASS] = -1;
    return ['div' => $d, 'cls' => $c, 'clsex' => $cs];
}
// Vereinsname für ianseo: genau so, wie er in der Vereinsliste steht. Es wird kein Bundesland-Kürzel automatisch davorgesetzt.
// Club name for ianseo: exactly as it is in the club list. No state code is added automatically.
function club_label(array $club): string {
    return trim((string)$club['name']);
}
function ianseo_country(int $to, string $club, string $code = ''): int {
    $club = trim($club) !== '' ? trim($club) : 'Einzel';
    $co = $code !== '' ? iq("SELECT CoId FROM Countries WHERE CoTournament=? AND CoCode=? LIMIT 1", [$to, substr($code, 0, 10)])->fetchColumn() : false;
    if (!$co) {
        $gen = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $club), 0, 10)) ?: 'EINZEL';
        $co = iq("SELECT CoId FROM Countries WHERE CoTournament=? AND (CoName=? OR CoNameComplete=? OR CoCode=? OR CoCode=?) ORDER BY CoId LIMIT 1", [$to, $club, $club, $club, $gen])->fetchColumn();
    }
    if (!$co) {
        $c = $code !== '' ? club_by_code($code) : null;                    // Name wie in der Vereinsliste / name as in the club list
        $full = $c ? club_label($c) : $club;
        $co = ins('Countries', ['CoTournament' => $to, 'CoCode' => substr($code !== '' ? $code : $gen, 0, 10), 'CoName' => mb_substr($full, 0, 30), 'CoNameComplete' => mb_substr($full, 0, 80)]);
    }
    return (int)$co;
}
// Eintrag in ianseo-Countries über das Kürzel suchen, sonst anlegen (das Kürzel ist je Turnier eindeutig)
// Find an ianseo Countries entry by its code, create it if missing (the code is unique per tournament)
function ianseo_country_row(int $to, string $code, string $short, string $long): int {
    $find = fn() => iq("SELECT CoId FROM Countries WHERE CoTournament=? AND CoCode=? ORDER BY CoId LIMIT 1", [$to, $code])->fetchColumn();
    $id = $find();
    if ($id) return (int)$id;
    try {
        $id = ins('Countries', ['CoTournament' => $to, 'CoCode' => $code, 'CoName' => $short, 'CoNameComplete' => $long]);
    } catch (Throwable $x) {
        $id = $find();      // parallel angelegt / created in parallel
        if (!$id) throw $x;
    }
    return (int)$id;
}

// Bundesland (Kürzel und Langname) als eigener Eintrag in ianseo (Countries), der Schütze verweist per EnCountry2 darauf.
// Rückgabe: CoId, 0 = kein Bundesland bekannt.
// Federal state (code and long name) as its own ianseo entry (Countries), the archer points to it via EnCountry2.
// Returns: CoId, 0 = no state known.
function ianseo_state(int $to, string $clubCode): int {
    $club = $clubCode !== '' ? club_by_code($clubCode) : null;
    $stateCode = $club ? trim((string)$club['state_code']) : '';
    $stateName = $club ? trim((string)$club['state']) : '';
    if ($stateCode === '' && $stateName === '') return 0;
    $code = $stateCode !== '' ? $stateCode : strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $stateName));
    $long = mb_substr($stateName !== '' ? $stateName : $stateCode, 0, 80);
    return ianseo_country_row($to, substr($code, 0, 10), mb_substr($long, 0, 30), $long);
}

// Mannschaften: Code M01, M02, ... und Name "1 - Mannschaftsname" (fortlaufend je Turnier)
// Teams: code M01, M02, ... and name "1 - team name" (running number per tournament)
function team_code(int $seq): string { return 'M' . str_pad((string)$seq, 2, '0', STR_PAD_LEFT); }
function team_label(array $team, int $seq): string { return $seq . ' - ' . $team['name']; }

// Fortlaufende Nummer der Mannschaft, wird beim ersten Übertrag nach ianseo vergeben
// Running number of the team, assigned at the first transfer to ianseo
function team_seq(int $teamId): int {
    $team = q("SELECT * FROM reg_teams WHERE id=?", [$teamId])->fetch();
    if (!$team) return 0;
    if ($team['seq']) return (int)$team['seq'];
    $next = (int)q("SELECT COALESCE(MAX(seq),0)+1 FROM reg_teams WHERE event_id=?", [$team['event_id']])->fetchColumn();
    q("UPDATE reg_teams SET seq=? WHERE id=? AND seq IS NULL", [$next, $teamId]);
    return (int)q("SELECT seq FROM reg_teams WHERE id=?", [$teamId])->fetchColumn();
}

// Mannschaft als Eintrag in ianseo (Countries), Rückgabe CoId, 0 = nicht möglich
// Team as an ianseo Countries entry, returns CoId, 0 = not possible
function ianseo_team(int $to, int $teamId): int {
    $team = q("SELECT * FROM reg_teams WHERE id=?", [$teamId])->fetch();
    $seq = $team ? team_seq($teamId) : 0;
    if (!$seq) return 0;
    $label = team_label($team, $seq);
    return ianseo_country_row($to, team_code($seq), mb_substr($label, 0, 30), mb_substr($label, 0, 80));
}
// Feld EnCountry2 für ianseo: bei Mannschaften die Mannschaft, sonst das Bundesland (falls die Spalte existiert)
// Field EnCountry2 for ianseo: the team for team members, otherwise the federal state (if the column exists)
function ianseo_state_fields(int $to, array $e): array {
    static $hasColumn = null;
    if ($hasColumn === null) $hasColumn = (bool)iq("SHOW COLUMNS FROM Entries LIKE 'EnCountry2'")->fetch();
    if (!$hasColumn) return [];
    $teamId = (int)($e['team_id'] ?? 0);
    $id = $teamId > 0 ? ianseo_team($to, $teamId) : ianseo_state($to, (string)($e['club_code'] ?? ''));
    return $id > 0 ? ['EnCountry2' => $id] : [];
}
// Rollstuhl-Häkchen für ianseo (EnWChair), nur wenn die Spalte in dieser ianseo-Version existiert
// Wheelchair flag for ianseo (EnWChair), only if the column exists in this ianseo version
function ianseo_wheelchair(array $e): array {
    if (empty($e['wheelchair'])) return [];
    static $has = null;
    if ($has === null) { try { $has = (bool)iq("SHOW COLUMNS FROM Entries LIKE 'EnWChair'")->fetch(); } catch (Throwable $x) { $has = false; } }
    return $has ? ['EnWChair' => 1] : [];
}
// Felder für Anmeldung UND spätere Änderungen (ianseo: EnName = Vorname, EnFirstName = Familienname)
function ianseo_fields(array $e): array {
    $dob = !empty($e['dob']) && $e['dob'] !== '0000-00-00' ? $e['dob'] : '0000-00-00';
    return [
        'EnDivision' => $e['division'], 'EnClass' => $e['class'], 'EnAgeClass' => $e['class'],
        'EnCode' => $e['license'] !== '' ? $e['license'] : 'R' . $e['id'],
        'EnName' => mb_substr($e['firstname'], 0, 30), 'EnFirstName' => mb_substr($e['lastname'], 0, 30),
        'EnOdfShortname' => mb_substr(mb_substr($e['firstname'], 0, 1) . '. ' . strtoupper(strtr($e['lastname'], ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'Ä' => 'A', 'Ö' => 'O', 'Ü' => 'U', 'ß' => 'ss'])), 0, 18),
        'EnSex' => (int)$e['sex'], 'EnDob' => $dob,
    ] + (!empty($e['country']) ? ['EnIocCode' => $e['country']] : []) + ianseo_wheelchair($e);
}
function ianseo_add(int $to, array $e, int $sesNo): int {
    idb()->beginTransaction();
    try {
        $id = ins('Entries', ianseo_fields($e) + [
            'EnTournament' => $to, 'EnSubClass' => '', 'EnCountry' => ianseo_country($to, $e['club'], (string)($e['club_code'] ?? '')), 'EnStatus' => 0,
            'EnIndClEvent' => 1, 'EnTeamClEvent' => 0, 'EnIndFEvent' => 1, 'EnTeamFEvent' => 1, 'EnTeamMixEvent' => 1, 'EnAthlete' => 1,     // Mannschaftsfinale + Mixed Team = ja / team final + mixed team = yes
        ] + ianseo_state_fields($to, $e));
        ins('Qualifications', ['QuId' => $id, 'QuSession' => $sesNo]);
        idb()->commit();
        return $id;
    } catch (Throwable $x) { idb()->rollBack(); throw $x; }
}
function ianseo_update(int $to, array $e): void {
    $f = ianseo_fields($e) + ['EnCountry' => ianseo_country($to, $e['club'], (string)($e['club_code'] ?? ''))] + ianseo_state_fields($to, $e);
    iq("UPDATE Entries SET " . implode(',', array_map(fn($c) => "`$c`=?", array_keys($f))) . " WHERE EnId=? AND EnTournament=?",
      [...array_values($f), (int)$e['en_id'], $to]);
}
function ianseo_remove(int $to, int $enId): void {
    $score = iq("SELECT QuScore FROM Qualifications WHERE QuId=?", [$enId])->fetchColumn();
    if ($score !== false && (int)$score > 0) throw new RuntimeException(t('hat bereits Ergebnisse in ianseo – nicht gelöscht'));
    iq("DELETE FROM Qualifications WHERE QuId=?", [$enId]);
    iq("DELETE FROM Entries WHERE EnId=? AND EnTournament=?", [$enId, $to]);
}
// Gleicht ianseo mit der aktuellen Starterliste ab: Starter rein (+ Bestätigungsmail), Wartende raus.
function sync_event(int $eid): array {
    $ev = q("SELECT * FROM reg_events WHERE id=?", [$eid])->fetch(); $msg = [];
    foreach (q("SELECT * FROM reg_sessions WHERE event_id=? ORDER BY no", [$eid])->fetchAll() as $s) {
        [$st, $wl] = lists((int)$s['id']);
        foreach ($st as $e) if (!$e['en_id']) {
            try {
                q("UPDATE reg_entries SET en_id=? WHERE id=?", [ianseo_add((int)$ev['to_id'], $e, (int)$s['no']), $e['id']]);
                log_event('ianseo_neu', (int)$ev['id'], (int)$e['id'], $e['lastname'] . ' ' . $e['firstname'] . ', Durchgang ' . $s['no']);
                $lg = $e['lang'] ?: 'de';
                [$ms, $mb] = mail_render($ev, 'ok', $lg, mail_vars($ev, $e, $s, ref_code((int)$ev['id'], (int)$e['id']), $lg));
                send_mail($e['email'], $ms, $mb, null, (int)$ev['id']);
            } catch (Throwable $x) { $msg[] = "{$e['lastname']} {$e['firstname']}: " . $x->getMessage(); }
        }
        foreach ($wl as $e) if ($e['en_id']) {
            try { ianseo_remove((int)$ev['to_id'], (int)$e['en_id']); q("UPDATE reg_entries SET en_id=NULL WHERE id=?", [$e['id']]); log_event('ianseo_entfernt', (int)$ev['id'], (int)$e['id'], $e['lastname'] . ' ' . $e['firstname']); }
            catch (Throwable $x) { $msg[] = "{$e['lastname']} {$e['firstname']}: " . $x->getMessage(); }
        }
    }
    return $msg;
}

// Nächste lizenzfreie Nummer (LL1, LL2, …) je Turnier; atomar über einen Zähler am Turnier
function next_nolic(int $eid): string {
    $max = 0;
    foreach (q("SELECT license FROM reg_entries WHERE event_id=? AND license LIKE 'LL%'", [$eid])->fetchAll() as $r)
        if (preg_match('/^LL(\d+)$/', $r['license'], $m)) $max = max($max, (int)$m[1]);
    q("UPDATE reg_events SET nolic_next = GREATEST(nolic_next, ?) WHERE id=?", [$max + 1, $eid]);
    q("UPDATE reg_events SET nolic_next = LAST_INSERT_ID(nolic_next) + 1 WHERE id=?", [$eid]);
    return 'LL' . (int)q("SELECT LAST_INSERT_ID()")->fetchColumn();
}

// ---- Vereins- und Schützenliste (CSV) ---------------------------------------------
function norm_name(string $s): string {
    return preg_replace('/[^a-z0-9]/', '', strtr(mb_strtolower(trim($s)), ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'á' => 'a', 'à' => 'a', 'č' => 'c', 'ć' => 'c', 'š' => 's', 'ž' => 'z', 'ñ' => 'n']));
}
// Liest CSV (Trennzeichen ; , oder Tab automatisch; UTF-8 oder Windows-1252). $cols: Feld => Liste normalisierter Spaltennamen
function csv_rows(string $path, array $cols, array $required): array {
    $raw = (string)file_get_contents($path);
    if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    $first = (string)strtok($raw, "\n"); $delim = ';'; $max = -1;
    foreach ([';', ',', "\t"] as $d) { $c = substr_count($first, $d); if ($c > $max) { $max = $c; $delim = $d; } }
    $h = fopen('php://temp', 'r+'); fwrite($h, $raw); rewind($h);
    $head = fgetcsv($h, 0, $delim, '"', '');
    if (!$head) throw new RuntimeException(t('Datei ist leer.'));
    $idx = [];
    foreach ($cols as $name => $aliases) foreach ($head as $i => $hc) if (in_array(norm_name((string)$hc), $aliases, true)) { $idx[$name] = $i; break; }
    $miss = array_diff($required, array_keys($idx));
    if ($miss) throw new RuntimeException(t('Spalte(n) nicht gefunden: %s. Kopfzeile der Datei: %s', implode(', ', $miss), implode(' | ', array_map('strval', $head))));
    $rows = [];
    while (($r = fgetcsv($h, 0, $delim, '"', '')) !== false) {
        if ($r === [null]) continue;
        $row = []; foreach ($idx as $name => $i) $row[$name] = trim((string)($r[$i] ?? ''));
        $rows[] = $row;
    }
    fclose($h);
    return $rows;
}
// CSV ohne Rücksicht auf die Überschriften: die REIHENFOLGE der Spalten zählt.
// Die erste Zeile gilt als Kopfzeile, wenn ihre erste Spalte keine Ziffer enthält.
function csv_ordered(string $path, array $names, int $min): array {
    $raw = (string)file_get_contents($path);
    if (str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
    if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    $first = (string)strtok($raw, "\n"); $delim = ';'; $max = -1;
    foreach ([';', ',', "\t"] as $d) { $c = substr_count($first, $d); if ($c > $max) { $max = $c; $delim = $d; } }
    $h = fopen('php://temp', 'r+'); fwrite($h, $raw); rewind($h);
    $rows = []; $line = 0;
    while (($r = fgetcsv($h, 0, $delim, '"', '')) !== false) {
        if ($r === [null]) continue;
        if (++$line === 1) {
            if (count($r) < $min) throw new RuntimeException(t('Die Datei hat zu wenige Spalten (mindestens %d nötig).', $min));
            if (!preg_match('/\d/', (string)$r[0])) continue;
        }
        $row = [];
        foreach ($names as $i => $name) if (isset($r[$i])) $row[$name] = trim((string)$r[$i]);
        if (count($row) >= $min) $rows[] = $row;
    }
    fclose($h);
    if (!$rows) throw new RuntimeException(t('Datei ist leer.'));
    return $rows;
}
function import_table(string $table, array $fields, array $rows, bool $replace): int {
    set_time_limit(300);
    db()->beginTransaction();
    try {
        if ($replace) db()->exec("DELETE FROM `$table`");
        $st = db()->prepare("REPLACE INTO `$table` (" . implode(',', $fields) . ") VALUES (" . implode(',', array_fill(0, count($fields), '?')) . ")");
        $n = 0; foreach ($rows as $r) { $st->execute(array_map(fn($f) => $r[$f], $fields)); $n++; }
        db()->commit(); return $n;
    } catch (Throwable $x) { db()->rollBack(); throw $x; }
}
// Erlaubte Altersklassen: Trenner Komma oder Semikolon, leer = alle / allowed age classes, empty = all
function split_classes(string $s): array {
    return array_values(array_unique(array_filter(array_map(fn($c) => mb_strtoupper(trim($c)), preg_split('/[,;]+/', $s) ?: []), fn($c) => $c !== '')));
}
// Gemeinsame Stammdaten-CSV in fester Reihenfolge: Lizenznummer, Vorname, Nachname, Vereinsnummer, Vereinsname, Bundeslandkürzel, Bundeslandname (+ optional Geschlecht)
// Liefert [Anzahl Schützen, Anzahl Vereine]
function import_master(string $path, bool $replace): array {
    // Reihenfolge ist fix, die Überschriften sind egal; die ersten 3 Spalten sind Pflicht
    $head = rtrim((string)strtok((string)file_get_contents($path), "\r\n"), ";,\t ");
    if (max(substr_count($head, ';'), substr_count($head, ','), substr_count($head, "\t")) > 5 && !preg_match('/"[^"]*,[^"]*"/', $head))
        throw new RuntimeException(t('Zu viele Spalten: Die Schützen-CSV hat jetzt nur noch Lizenznummer; Vorname; Nachname; Vereinsnummer; Geschlecht; Altersklassen.'));
    $rows = csv_ordered($path, ['license', 'firstname', 'lastname', 'club_code', 'sex', 'classes'], 3);
    $ath = [];
    // Ohne Spalte "Altersklassen" bleiben beim Ergänzen die bisherigen Werte erhalten
    $old = $replace ? [] : q("SELECT license,classes FROM reg_athletes WHERE classes<>''")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($rows as $r) {
        if ($r['license'] === '' || $r['lastname'] === '') continue;
        $code = mb_substr($r['club_code'] ?? '', 0, 20);
        $ath[] = ['license' => mb_substr($r['license'], 0, 25), 'lastname' => mb_substr($r['lastname'], 0, 60), 'firstname' => mb_substr($r['firstname'], 0, 60), 'club_code' => $code, 'sex' => norm_sex($r['sex'] ?? ''),
            'classes' => mb_substr(isset($r['classes']) ? implode(',', split_classes($r['classes'])) : (string)($old[$r['license']] ?? ''), 0, 100)];
    }
    $na = import_table('reg_athletes', ['license', 'lastname', 'firstname', 'club_code', 'sex', 'classes'], $ath, $replace);
    $nc = count(array_unique(array_filter(array_column($ath, 'club_code'), fn($c) => $c !== '' && !club_by_code((string)$c))));   // Vereinsnummern ohne Eintrag in der Vereinsliste
    return [$na, $nc];
}
// Vereine ergänzen/aktualisieren, nie löschen; der Status bleibt erhalten, wenn keiner mitgeliefert wird
function clubs_upsert(array $clubs): int {
    foreach ($clubs as $c)
        q("INSERT INTO reg_clubs (code,name,short,state_code,state,status) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name),state_code=VALUES(state_code),state=IF(VALUES(state)='',state,VALUES(state)),status=IF(VALUES(status)='',status,VALUES(status))",
          [$c['code'], $c['name'], $c['short'] ?? '', $c['state_code'], $c['state'], $c['status'] ?? '']);
    return count($clubs);
}
function import_clubs(string $path): int {
    $list = [];
    if (str_contains((string)file_get_contents($path), "\0")) throw new RuntimeException(t('Die Datei enthält Binärdaten (Logos). Bitte nur die Vereinsspalten exportieren.'));
    foreach (csv_ordered($path, ['code', 'name', 'state_code', 'status', 'state'], 2) as $r) {
        if ($r['code'] === '' || $r['name'] === '') continue;
        $list[] = ['code' => mb_substr($r['code'], 0, 20), 'name' => mb_substr($r['name'], 0, 150), 'state_code' => mb_substr($r['state_code'] ?? '', 0, 10),
            'state' => mb_substr($r['state'] ?? '', 0, 60), 'status' => mb_substr($r['status'] ?? '', 0, 20)];
    }
    return clubs_upsert($list);
}

// ---- Vereinslogos: uploads/club-<Vereinsnummer>.png|jpg ----
function club_logo(string $code): string {
    if (!preg_match('/^[0-9A-Za-z]{1,20}$/', $code)) return '';
    foreach (['png', 'jpg'] as $x)
        if (is_file(__DIR__ . "/uploads/club-$code.$x"))
            return '<img src="uploads/club-' . $code . '.' . $x . '" alt="" loading="lazy" style="width:36px;height:24px;object-fit:contain;vertical-align:middle;margin-right:.4rem">';
    return '';
}
// ZIP mit Dateien wie 429.png; andere Namen (z. B. 101_alt.jpg) werden übersprungen
function import_club_logos(string $path): int {
    if (!class_exists('ZipArchive')) throw new RuntimeException('PHP zip fehlt.');
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) throw new RuntimeException(t('Keine gültige ZIP-Datei.'));
    $dir = __DIR__ . '/uploads';
    if (!is_dir($dir)) mkdir($dir, 0755, true);
    $n = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        if (!preg_match('/^(\d{1,20})\.(png|jpe?g)$/i', basename((string)$zip->getNameIndex($i)), $m) || ($zip->statIndex($i)['size'] ?? 0) > 2097152) continue;
        $data = (string)$zip->getFromIndex($i);
        $ext = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg'][(@getimagesizefromstring($data) ?: [2 => 0])[2]] ?? null;
        if (!$ext) continue;
        @unlink("$dir/club-{$m[1]}." . ($ext === 'png' ? 'jpg' : 'png'));
        if (file_put_contents("$dir/club-{$m[1]}.$ext", $data) !== false) $n++;
    }
    return $n;
}

// ---- Anmeldungen: Import (Format = Export) ----------------------------------------
function parse_date(string $s): ?string {
    $s = trim($s); if ($s === '' || str_starts_with($s, '0000')) return null;
    foreach (['Y-m-d H:i:s', 'Y-m-d', 'd.m.Y H:i:s', 'd.m.Y H:i', 'd.m.Y'] as $f) {
        $d = DateTime::createFromFormat('!' . $f, $s);
        if ($d && !DateTime::getLastErrors()) return $d->format('Y-m-d H:i:s');
    }
    return null;
}
function ianseo_find(int $to, string $ln, string $fn, string $lic, string $div, string $cls): ?int {          // vorhandenen ianseo-Eintrag finden (kein Duplikat anlegen)
    $cand = null;
    if ($lic !== '') { $by = iq("SELECT EnId FROM Entries WHERE EnTournament=? AND EnCode=? AND EnDivision=? AND EnClass=?", [$to, $lic, $div, $cls])->fetchAll(PDO::FETCH_COLUMN); if (count($by) === 1) $cand = (int)$by[0]; }
    if ($cand === null) { $ids = iq("SELECT EnId FROM Entries WHERE EnTournament=? AND EnFirstName=? AND EnName=? AND EnDivision=? AND EnClass=?", [$to, $ln, $fn, $div, $cls])->fetchAll(PDO::FETCH_COLUMN); if (count($ids) === 1) $cand = (int)$ids[0]; }
    if ($cand !== null && q("SELECT 1 FROM reg_entries WHERE en_id=?", [$cand])->fetch()) return null;
    return $cand;
}
// Rückgabe: [importiert, übersprungen (Duplikate), Fehlerliste]. Keine Mails; bezahlte Starter werden mit ianseo verknüpft bzw. angelegt.
function import_entries(array $ev, string $path): array {
    $rows = csv_rows($path, [
        'session' => ['durchgang'], 'lastname' => ['nachname'], 'firstname' => ['vorname'], 'sex' => ['geschlecht'], 'dob' => ['geburtsdatum'],
        'club' => ['verein', 'vereinsname'], 'club_code' => ['vereinsnummer'], 'license' => ['lizenz', 'lizenznummer'], 'email' => ['email', 'emailadresse'],
        'country' => ['land', 'ioccode', 'nation'], 'division' => ['bogenklasse', 'division'], 'class' => ['altersklasse', 'klasse'], 'paid' => ['bezahlt'], 'paid_at' => ['bezahltam'],
        'qtype' => ['nachweistyp'], 'q1' => ['turnier1'], 'q2' => ['turnier2'], 'q3' => ['turnier3'], 'qy' => ['omjahr'], 'qe' => ['omturnier'], 'created' => ['angemeldetam'],
        'wheelchair' => ['rollstuhl', 'rollstuhlfahrer', 'wheelchair'],
    ], ['session', 'lastname', 'firstname', 'division', 'class']);
    $o = ianseo_opts((int)$ev['to_id']); $ses = [];
    foreach (q("SELECT * FROM reg_sessions WHERE event_id=?", [$ev['id']])->fetchAll() as $s) $ses[(int)$s['no']] = $s;
    $ok = 0; $dup = 0; $err = []; $GLOBALS['no_mail'] = true;
    try {
        foreach ($rows as $i => $r) {
            $n = $i + 1; $g = fn(string $k) => trim((string)($r[$k] ?? ''));
            $s = $ses[(int)$g('session')] ?? null;
            if (!$s) { $err[] = t("Datensatz %d: Durchgang '%s' existiert nicht.", $n, $g('session')); continue; }
            if ($g('lastname') === '' || $g('firstname') === '') { $err[] = t('Datensatz %d: Name fehlt.', $n); continue; }
            $sx = mb_strtolower($g('sex')); $sex = in_array($sx, ['m', 'männlich', 'maennlich', '0'], true) ? 0 : (in_array($sx, ['w', 'f', 'weiblich', '1'], true) ? 1 : null);
            if ($sex === null) { $err[] = t('Datensatz %d: Geschlecht muss M oder W sein.', $n); continue; }
            if (($o['div'] && !isset($o['div'][$g('division')])) || ($o['cls'] && !isset($o['cls'][$g('class')]))) { $err[] = t("Datensatz %d: Bogenklasse '%s' oder Altersklasse '%s' unbekannt.", $n, $g('division'), $g('class')); continue; }
            if ($s['divisions'] !== '' && !in_array($g('division'), explode(',', $s['divisions']), true)) { $err[] = t('Datensatz %d: Bogenklasse im Durchgang %s nicht zugelassen.', $n, $g('session')); continue; }
            if ($g('email') !== '' && !filter_var($g('email'), FILTER_VALIDATE_EMAIL)) { $err[] = t('Datensatz %d: E-Mail ungültig.', $n); continue; }
            $dob = $g('dob') !== '' ? parse_date($g('dob')) : null;
            if ($g('dob') !== '' && !$dob) { $err[] = t('Datensatz %d: Geburtsdatum ungültig.', $n); continue; }
            $dob = $dob ? substr($dob, 0, 10) : null;
            $club = $g('club'); $cc = $g('club_code');
            if ($cc !== '' && ($c = club_by_code($cc))) { if ($club === '') $club = $c['name']; } elseif ($cc === '') $cc = club_code_by_name($club);
            if (entry_duplicate((int)$ev['id'], $g('license'), $g('firstname'), $g('lastname'), $dob, $g('division'), $g('class'))) { $dup++; continue; }
            $paid = in_array(mb_strtolower($g('paid')), ['ja', 'j', '1', 'x', 'yes', 'true'], true) ? 1 : 0;
            $paidAt = $paid ? (parse_date($g('paid_at')) ?? date('Y-m-d H:i:s')) : null;
            $qt = $ev['kind'] === 'oem' && in_array((int)$g('qtype'), [1, 2, 3], true) ? (int)$g('qtype') : null;
            $lic = $g('license'); $ctry = strtoupper($g('country')); if ($ctry === 'AUT' || !preg_match('/^[A-Z]{3}$/', $ctry)) $ctry = '';
            $wh = in_array(mb_strtolower($g('wheelchair')), ['ja', 'j', '1', 'x', 'yes', 'true'], true) ? 1 : 0;   // Rollstuhlfahrer:in
            $lc = lic_status($lic, $g('lastname'), $g('firstname')); if ($ctry !== '' && $lc !== 'frei') $lc = 'ausland';
            q("INSERT INTO reg_entries (event_id,session_id,firstname,lastname,sex,dob,club,license,email,division,class,paid,paid_at,qtype,q1,q2,q3,qy,qe,club_code,lic_check,created,country,wheelchair) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
              [$ev['id'], $s['id'], $g('firstname'), $g('lastname'), $sex, $dob, $club, $lic, $g('email'), $g('division'), $g('class'), $paid, $paidAt, $qt, $g('q1'), $g('q2'), $g('q3'), $g('qy'), $g('qe'),
               $cc, $lc, parse_date($g('created')) ?? date('Y-m-d H:i:s'), $ctry, $wh]);
            $newId = (int)db()->lastInsertId();
            if ($paid && ($en = ianseo_find((int)$ev['to_id'], $g('lastname'), $g('firstname'), $lic, $g('division'), $g('class')))) q("UPDATE reg_entries SET en_id=? WHERE id=?", [$en, $newId]);
            $ok++;
        }
        $err = array_merge($err, array_map(fn($m) => 'ianseo: ' . $m, sync_event((int)$ev['id'])));
    } finally { unset($GLOBALS['no_mail']); }
    return [$ok, $dup, $err];
}
function club_by_code(string $c): ?array { return $c === '' ? null : (q("SELECT * FROM reg_clubs WHERE code=?", [$c])->fetch() ?: null); }
function club_code_by_name(string $n): string { return $n === '' ? '' : (string)q("SELECT code FROM reg_clubs WHERE name=? LIMIT 1", [$n])->fetchColumn(); }
function athletes_loaded(): bool { static $v = null; return $v ??= (bool)q("SELECT 1 FROM reg_athletes LIMIT 1")->fetch(); }
function athlete_by_license(string $lic): ?array { return q("SELECT * FROM reg_athletes WHERE license=?", [$lic])->fetch() ?: null; }
function athletes_by_name(string $ln, string $fn): array { return q("SELECT * FROM reg_athletes WHERE lastname=? AND firstname=?", [$ln, $fn])->fetchAll(); }
function same_person(array $a, string $ln, string $fn): bool { return norm_name($a['lastname']) === norm_name($ln) && norm_name($a['firstname']) === norm_name($fn); }
// Status der Lizenznummer: ok | unbekannt | abweichend | '' (keine Liste / keine Nummer)
function lic_status(string $lic, string $ln, string $fn): string {
    if (preg_match('/^LL\d+$/', $lic)) return 'frei';                      // automatisch vergebene Nummer (lizenzfrei)
    if ($lic === '' || !athletes_available()) return '';
    $a = athlete_find($lic);
    return !$a ? 'unbekannt' : ($a['lastname'] === '' || same_person($a, $ln, $fn) ? 'ok' : 'abweichend');
}
// ---- Externe Lizenz-Schnittstelle (API, OAuth2 client_credentials) – optional, in den Einstellungen aktivierbar --------
function api_cfg(): array {
    $d = ['enabled' => false, 'base' => 'https://www.archeryaustria.net/api/v2', 'token_url' => '', 'auth' => 'form', 'client_id' => '', 'secret' => '',
          'path' => '/ext/licence/check', 'method' => 'GET', 'param' => 'licence', 'found_key' => 'valid', 'first_key' => 'firstname', 'last_key' => 'lastname',
          'club_code_key' => 'club_id', 'club_name_key' => 'club_name', 'sex_key' => 'gender', 'classes_key' => '', 'check_club' => false];
    $j = setting('api_config'); $c = $j !== '' ? (json_decode($j, true) ?: []) : [];
    $c = array_merge($d, $c); $c['secret'] = dec((string)$c['secret']);
    return $c;
}
function api_enabled(): bool { $c = api_cfg(); return !empty($c['enabled']) && str_starts_with(strtolower($c['base']), 'https://') && $c['client_id'] !== '' && $c['secret'] !== ''; }
// Genau EINE Quelle für die Lizenzprüfung: Stammdaten ('local'), SQL oder API / exactly ONE source for the licence check
function lic_source(): string {
    $s = setting('lic_source');
    if (in_array($s, ['local', 'sql', 'api'], true)) return $s;
    return athletes_loaded() ? 'local' : (sql_enabled() ? 'sql' : (api_enabled() ? 'api' : 'local'));   // noch nichts gewählt / nothing chosen yet
}
function athletes_available(): bool {
    return match (lic_source()) { 'sql' => sql_enabled(), 'api' => api_enabled(), default => athletes_loaded() };
}
// Geschlechterkürzel, das in den erlaubten Altersklassen für "AK" eingesetzt wird / gender code replacing "AK" in allowed classes
const GENDER_CODES = [0 => 'M', 1 => 'W'];
function allowed_classes(string $s, ?int $sex): array {
    $codes = isset(GENDER_CODES[$sex ?? -1]) ? [GENDER_CODES[$sex]] : array_values(GENDER_CODES);   // Geschlecht unbekannt: beide
    $out = [];
    foreach (split_classes($s) as $c) foreach ($codes as $g) $out[] = str_replace('AK', $g, $c);
    return array_values(array_unique($out));
}
// Geschlecht normalisieren: 0 = männlich, 1 = weiblich, null = unbekannt (Ziffern werden bewusst nicht gedeutet)
function norm_sex($v): ?int {
    $v = mb_strtolower(trim((string)$v));
    if (in_array($v, ['m', 'männlich', 'maennlich', 'male', 'mann', 'herr', 'herren', 'h'], true)) return 0;
    if (in_array($v, ['w', 'weiblich', 'female', 'f', 'frau', 'dame', 'damen'], true)) return 1;
    return null;
}
function truthy($v): bool { return in_array(strtolower(is_bool($v) ? ($v ? 'true' : 'false') : (string)$v), ['1', 'true', 'yes', 'ja', 'j', 'y', 'valid', 'active', 'aktiv', 'gültig'], true); }

// ---- Externe SQL-Datenbank (nur Lesezugriff) – optional, in den Einstellungen aktivierbar ----------------------------
function sql_cfg(): array {
    $d = ['enabled' => false, 'driver' => 'mysql', 'host' => '', 'port' => '', 'db' => '', 'user' => '', 'pass' => '', 'table' => '', 'license_col' => '', 'first_col' => '', 'last_col' => '',
          'club_code_col' => '', 'club_name_col' => '', 'sex_col' => '', 'classes_col' => '', 'valid_col' => '', 'check_club' => false];
    $j = setting('sql_config'); $c = $j !== '' ? (json_decode($j, true) ?: []) : [];
    $c = array_merge($d, $c); $c['pass'] = dec((string)$c['pass']);
    return $c;
}
function sql_drivers(): array { return array_values(array_intersect(['mysql', 'pgsql', 'sqlsrv'], PDO::getAvailableDrivers())); }
function sql_ident_ok(string $s): bool { return (bool)preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $s); }
function sql_enabled(): bool {
    $c = sql_cfg();
    return !empty($c['enabled']) && in_array($c['driver'], sql_drivers(), true) && $c['host'] !== '' && $c['db'] !== '' && $c['user'] !== '' && sql_ident_ok($c['table']) && sql_ident_ok($c['license_col']);
}
function sql_qid(string $drv, string $id): string {
    [$l, $r] = $drv === 'mysql' ? ['`', '`'] : ($drv === 'sqlsrv' ? ['[', ']'] : ['"', '"']);
    return implode('.', array_map(fn($p) => $l . $p . $r, explode('.', $id)));
}
function sql_pdo(array $c): PDO {
    static $pdo = null; if ($pdo) return $pdo;
    $h = $c['host']; $p = $c['port'] !== '' ? (int)$c['port'] : 0;
    $dsn = match ($c['driver']) {
        'pgsql' => "pgsql:host=$h;" . ($p ? "port=$p;" : '') . "dbname={$c['db']}",
        'sqlsrv' => "sqlsrv:Server=$h" . ($p ? ",$p" : '') . ";Database={$c['db']}",
        default => "mysql:host=$h;" . ($p ? "port=$p;" : '') . "dbname={$c['db']};charset=utf8mb4",
    };
    return $pdo = new PDO($dsn, $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}
// Schütze zur Lizenznummer in der externen Datenbank suchen (nur SELECT mit gebundenem Parameter; Tabellen-/Spaltennamen werden geprüft)
function sql_licence_lookup(string $lic): array {
    $c = sql_cfg();
    try {
        $drv = $c['driver']; $pdo = sql_pdo($c);
        $col = fn(string $k, string $alias) => $c[$k] !== '' && sql_ident_ok($c[$k]) ? sql_qid($drv, $c[$k]) . ' AS ' . $alias : 'NULL AS ' . $alias;
        $sel = implode(', ', [sql_qid($drv, $c['license_col']) . ' AS c_lic', $col('first_col', 'c_fn'), $col('last_col', 'c_ln'), $col('club_code_col', 'c_cc'), $col('club_name_col', 'c_cn'), $col('sex_col', 'c_sx'), $col('classes_col', 'c_kl'), $col('valid_col', 'c_vd')]);
        $st = $pdo->prepare('SELECT ' . ($drv === 'sqlsrv' ? 'TOP 1 ' : '') . $sel . ' FROM ' . sql_qid($drv, $c['table']) . ' WHERE ' . sql_qid($drv, $c['license_col']) . ' = ?' . ($drv === 'sqlsrv' ? '' : ' LIMIT 1'));
        $st->execute([$lic]); $r = $st->fetch();
        if (!$r) return ['found' => false, 'data' => null, 'error' => ''];
        $d = ['first' => (string)$r['c_fn'], 'last' => (string)$r['c_ln'], 'club_code' => (string)$r['c_cc'], 'club' => (string)$r['c_cn'], 'sex' => norm_sex($r['c_sx']), 'classes' => (string)$r['c_kl'], 'found' => $r['c_vd'] !== null ? truthy($r['c_vd']) : true];
        return ['found' => $d['found'], 'data' => $d, 'error' => ''];
    } catch (Throwable $x) { error_log('[anmeldung] SQL-Abfrage: ' . $x->getMessage()); return ['found' => false, 'data' => null, 'error' => $x->getMessage()]; }
}
function api_http(string $method, string $url, array $headers = [], ?string $body = null): array {
    if (!preg_match('~^https://~i', $url)) return ['status' => 0, 'body' => '', 'error' => t('Nur https:// ist erlaubt.')];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $out = curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $er = curl_error($ch); curl_close($ch);
        return ['status' => $st, 'body' => $out === false ? '' : (string)$out, 'error' => $out === false ? $er : ''];
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body ?? '', 'timeout' => 8, 'ignore_errors' => true, 'follow_location' => 0],
                                  'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $out = @file_get_contents($url, false, $ctx); $st = 0;
    foreach ($http_response_header ?? [] as $h) if (preg_match('~^HTTP/\S+\s+(\d+)~', $h, $m)) $st = (int)$m[1];
    return ['status' => $st, 'body' => $out === false ? '' : $out, 'error' => $out === false ? t('Verbindung fehlgeschlagen') : ''];
}
// Zugriffs-Token (gilt ca. 15 Minuten) holen und – verschlüsselt – zwischenspeichern
function api_token(bool $force = false): array {
    $c = api_cfg();
    if (!$force && ($t = dec(setting('api_token'))) !== '' && (int)setting('api_token_exp') > time() + 30) return ['token' => $t, 'error' => ''];
    $url = $c['token_url'] !== '' ? $c['token_url'] : rtrim($c['base'], '/') . '/oauth/token';
    $h = ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded']; $body = 'grant_type=client_credentials';
    if ($c['auth'] === 'basic') $h[] = 'Authorization: Basic ' . base64_encode($c['client_id'] . ':' . $c['secret']);
    else $body .= '&client_id=' . rawurlencode($c['client_id']) . '&client_secret=' . rawurlencode($c['secret']);
    $r = api_http('POST', $url, $h, $body); $j = json_decode($r['body'], true);
    if ($r['status'] !== 200 || !is_array($j) || empty($j['access_token'])) return ['token' => null, 'error' => 'Token: HTTP ' . $r['status'] . ' ' . ($r['error'] ?: mb_substr(trim(strip_tags($r['body'])), 0, 150))];
    set_setting('api_token', enc((string)$j['access_token'])); set_setting('api_token_exp', (string)(time() + (int)($j['expires_in'] ?? 900)));
    return ['token' => (string)$j['access_token'], 'error' => ''];
}
// Abfrage mit Bearer-Token; hält die Grenzen der Schnittstelle ein (max. 5/Sekunde, 100/Minute) und erneuert abgelaufene Tokens
function api_call(string $path, array $query = []): array {
    $c = api_cfg();
    if (!rate_limit('api_s', 4, 1, false) || !rate_limit('api_m', 80, 60, false)) return ['status' => 429, 'json' => null, 'raw' => '', 'error' => t('Abfrage-Limit der Schnittstelle erreicht')];
    for ($try = 0; $try < 2; $try++) {
        $t = api_token($try === 1);
        if (!$t['token']) return ['status' => 0, 'json' => null, 'raw' => '', 'error' => $t['error']];
        $method = $c['method'] === 'POST' ? 'POST' : 'GET'; $url = rtrim($c['base'], '/') . '/' . ltrim($path, '/');
        $h = ['Accept: application/json', 'Authorization: Bearer ' . $t['token']]; $body = null;
        if ($method === 'GET' && $query) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        if ($method === 'POST') { $h[] = 'Content-Type: application/x-www-form-urlencoded'; $body = http_build_query($query); }
        $r = api_http($method, $url, $h, $body);
        if ($r['status'] === 401 && $try === 0) continue;
        return ['status' => $r['status'], 'json' => json_decode($r['body'], true), 'raw' => $r['body'], 'error' => $r['error']];
    }
    return ['status' => 0, 'json' => null, 'raw' => '', 'error' => t('Anmeldung an der Schnittstelle fehlgeschlagen')];
}
function dot_get($a, string $path) { if ($path === '') return null; foreach (explode('.', $path) as $k) { if (!is_array($a) || !array_key_exists($k, $a)) return null; $a = $a[$k]; } return $a; }
// Antwort der Schnittstelle auf Name/Verein abbilden (Feldnamen in den Einstellungen, Punktschreibweise z. B. data.firstname)
function api_map($j, array $c): array {
    if (is_array($j) && isset($j[0]) && is_array($j[0])) $j = $j[0];
    $g = fn(string $k) => (string)(is_scalar($v = dot_get($j, $k)) ? $v : '');
    $d = ['first' => $g($c['first_key']), 'last' => $g($c['last_key']), 'club_code' => $g($c['club_code_key']), 'club' => $g($c['club_name_key']), 'sex' => norm_sex($g((string)($c['sex_key'] ?? '')))];
    $kl = dot_get($j, (string)($c['classes_key'] ?? ''));
    $d['classes'] = is_array($kl) ? implode(',', array_filter($kl, 'is_scalar')) : (string)$kl;
    $flag = dot_get($j, (string)$c['found_key']);
    $any = $d['first'] !== '' || $d['last'] !== '' || $d['club_code'] !== '' || $d['club'] !== '';
    $d['found'] = $flag !== null && is_scalar($flag) ? truthy($flag) : $any;
    return $d;
}
// Lizenz bei der Schnittstelle nachschlagen (24 Stunden zwischengespeichert). Bei Fehlern: nicht gefunden (die Anmeldung bleibt möglich).
function api_licence_lookup(string $lic): array {
    $c = api_cfg(); $k = sha1(mb_strtolower($lic));
    $row = q("SELECT data FROM reg_api_cache WHERE k=? AND ts > ?", [$k, time() - 86400])->fetchColumn();
    if ($row !== false && is_array($d = json_decode((string)$row, true))) return ['found' => !empty($d['found']), 'data' => $d, 'error' => ''];
    $r = api_call($c['path'], [$c['param'] => $lic]);
    if ($r['status'] === 404) $d = ['found' => false, 'first' => '', 'last' => '', 'club_code' => '', 'club' => '', 'sex' => null];
    elseif ($r['status'] < 200 || $r['status'] >= 300 || !is_array($r['json'])) return ['found' => false, 'data' => null, 'error' => $r['error'] ?: 'HTTP ' . $r['status']];
    else $d = api_map($r['json'], $c);
    q("DELETE FROM reg_api_cache WHERE ts < ?", [time() - 86400]);
    q("REPLACE INTO reg_api_cache (k,data,ts) VALUES (?,?,?)", [$k, json_encode($d, JSON_UNESCAPED_UNICODE), time()]);
    return ['found' => !empty($d['found']), 'data' => $d, 'error' => ''];
}
// Schütze zu einer Lizenznummer aus der gewählten Quelle. Fehler der externen Quelle stehen in $GLOBALS['lic_error'].
// Archer for a licence number from the selected source. Errors of the external source are stored in $GLOBALS['lic_error'].
function athlete_find(string $lic): ?array {
    $GLOBALS['lic_error'] = '';
    $lic = trim($lic); if ($lic === '' || !athletes_available()) return null;
    $src = lic_source();
    if ($src === 'local') {
        $a = athlete_by_license($lic); if (!$a) return null;
        $a['sex'] = ($a['sex'] ?? null) === null ? null : (int)$a['sex'];
        return $a + ['src' => 'local', 'club_name' => ''];
    }
    $r = $src === 'sql' ? sql_licence_lookup($lic) : api_licence_lookup($lic);
    $GLOBALS['lic_error'] = $r['error'];
    if (!$r['found'] || !$r['data']) return null;
    $d = $r['data'];
    return ['license' => $lic, 'lastname' => $d['last'], 'firstname' => $d['first'], 'club_code' => $d['club_code'], 'club_name' => $d['club'],
            'sex' => $d['sex'] ?? null, 'classes' => (string)($d['classes'] ?? ''), 'src' => $src];
}

// Vereinsvergleich: Groß-/Kleinschreibung, Akzente und Leerzeichen werden ignoriert
function club_matches(array $a, array $f): bool {
    if (in_array($a['src'] ?? '', ['api', 'sql'], true) && empty(($a['src'] === 'sql' ? sql_cfg() : api_cfg())['check_club'])) return true;     // Vereinscodes externer Quellen können abweichen
    if ($a['club_code'] === '') {
        $nm = (string)($a['club_name'] ?? ''); if ($nm === '') return true;
        $given = $f['club_code'] !== '' ? (club_by_code($f['club_code'])['name'] ?? $f['club']) : $f['club'];
        return trim((string)$given) === '' || norm_name((string)$given) === norm_name($nm);
    }
    if ($f['club_code'] !== '') return mb_strtolower(trim($f['club_code'])) === mb_strtolower(trim($a['club_code']));
    if (trim($f['club']) === '') return true;                                   // wird aus der Schützenliste ergänzt
    $c = club_by_code($a['club_code']);
    return !$c || norm_name($f['club']) === norm_name($c['name']);
}
// Bei der Anmeldung: Lizenz (Name UND Verein) prüfen bzw. aus der Schützenliste ergänzen. Rückgabe: Fehlertext oder null.
function athlete_check(array &$f): ?string {
    $f['lic_check'] = '';
    if (!athletes_available()) return null;
    $a = null;
    if ($f['license'] !== '') {
        $a = athlete_find($f['license']);
        if (!$a) { $f['lic_check'] = 'unbekannt'; return null; }
        if ($a['lastname'] !== '' && !same_person($a, $f['lastname'], $f['firstname'])) return t('Die Lizenznummer gehört zu einer anderen Person. Bitte Lizenznummer sowie Vor- und Nachname prüfen.');
        $f['lic_check'] = 'ok';
        if (($a['sex'] ?? null) !== null && isset($f['sex']) && (int)$f['sex'] !== (int)$a['sex']) { $f['lic_check'] = 'geschlecht'; return t('Das Geschlecht passt nicht zur Lizenznummer. Bitte die Angabe prüfen.'); }
        if (!club_matches($a, $f)) $f['lic_check'] = 'verein';   // Vereinswechsel erlaubt, im Backend markiert
    } else {
        if (lic_source() !== 'local') return null;          // Zuordnung über den Namen nur mit Stammdaten
        $m = athletes_by_name($f['lastname'], $f['firstname']);
        if (isset($f['sex'])) $m = array_values(array_filter($m, fn($x) => ($x['sex'] ?? null) === null || (int)$x['sex'] === (int)$f['sex']));
        if (count($m) !== 1) return null;
        if ($f['club_code'] !== '' && $m[0]['club_code'] !== '' && !club_matches($m[0], $f)) return null;
        $a = $m[0]; $f['license'] = $a['license']; $f['lic_check'] = 'auto';
    }
    $sex = ($a['sex'] ?? null) !== null ? (int)$a['sex'] : (isset($f['sex']) ? (int)$f['sex'] : null);
    $allowed = allowed_classes((string)($a['classes'] ?? ''), $sex);
    if ($allowed && ($f['class'] ?? '') !== '' && mb_strtoupper($f['class']) !== GUEST_CLASS && !in_array(mb_strtoupper($f['class']), $allowed, true)) {
        $f['lic_check'] = 'klasse';
        return t('Diese Altersklasse ist für diese Lizenz nicht erlaubt. Erlaubt: %s', implode(', ', $allowed));
    }
    if ($f['club'] === '' && $f['club_code'] === '' && $a['club_code'] !== '' && ($c = club_by_code($a['club_code']))) { $f['club_code'] = $c['code']; $f['club'] = $c['name']; }
    return null;
}
// Ohne "Lizenzfreie Teilnahme möglich" muss die Lizenz anhand der Stammdaten (lokale Liste, SQL, API) zuordenbar sein. Rückgabe: Fehlertext oder null.
// Without "licence-free participation" the licence must be assignable from the master data (local list, SQL, API). Returns: error text or null.
// Ist gar keine Lizenzquelle eingerichtet, wird nichts blockiert / if no licence source is set up nothing is blocked.
function licence_required_error(array $ev, array $f): ?string {
    if (!empty($ev['allow_nolic']) || !athletes_available()) return null;
    if (in_array($f['lic_check'] ?? '', ['ok', 'auto', 'verein'], true)) return null;
    return t('%s kann keiner Lizenz zugeordnet werden, bitte wenden Sie sich an die Organisationsleitung.', trim($f['firstname'] . ' ' . $f['lastname']));
}
// Für das automatische Ausfüllen in der Anmeldemaske (nur Name und Verein)
function athlete_lookup(string $lic): ?array {
    $a = athlete_find($lic); if (!$a) return null;
    $c = club_by_code((string)$a['club_code']);
    return ['classes' => allowed_classes((string)($a['classes'] ?? ''), isset($a['sex']) ? (int)$a['sex'] : null), 'first' => $a['firstname'], 'last' => $a['lastname'], 'sex' => $a['sex'] ?? null, 'club_code' => $c ? $a['club_code'] : '', 'club' => $c['name'] ?? (string)($a['club_name'] ?? '')];
}
// Backend: Schützenabgleich für alle Anmeldungen eines Turniers (nur wenn eine Schützenliste eingespielt ist)
function athlete_sync_event(int $eid): string {
    if (!athletes_available()) return t('Keine Lizenzquelle eingerichtet.');
    @set_time_limit(300); $failed = 0;
    $ev = q("SELECT * FROM reg_events WHERE id=?", [$eid])->fetch(); $cnt = ['ok' => 0, 'auto' => 0, 'unbekannt' => 0, 'abweichend' => 0, 'verein' => 0, 'geschlecht' => 0, 'klasse' => 0, 'frei' => 0, '' => 0];
    foreach (q("SELECT * FROM reg_entries WHERE event_id=?", [$eid])->fetchAll() as $r) {
        if (in_array($r['lic_check'], ['frei', 'ausland'], true)) { $cnt['frei']++; continue; }                    // lizenzfreie Teilnehmer nicht anfassen
        $f = ['license' => $r['license'], 'lastname' => $r['lastname'], 'firstname' => $r['firstname'], 'club' => $r['club'], 'club_code' => $r['club_code'], 'sex' => (int)$r['sex'], 'class' => $r['class']];
        $a = $f['license'] !== '' ? athlete_find($f['license']) : null;
        if ($f['license'] !== '' && !$a && $GLOBALS['lic_error'] !== '') { $failed++; continue; }   // Quelle nicht erreichbar: Status behalten
        if ($a && $a['lastname'] !== '' && !same_person($a, $f['lastname'], $f['firstname'])) $f['lic_check'] = 'abweichend';
        else athlete_check($f);
        $cnt[$f['lic_check']]++;
        if ($f['lic_check'] !== $r['lic_check'] || $f['license'] !== $r['license'] || $f['club_code'] !== $r['club_code']) {
            $before = $ev ? entry_snapshot($ev, (int)$r['id']) : null;
            q("UPDATE reg_entries SET license=?,club=?,club_code=?,lic_check=? WHERE id=?", [$f['license'], $f['club'], $f['club_code'], $f['lic_check'], $r['id']]);
            if ($r['en_id'] && $ev) { try { ianseo_update((int)$ev['to_id'], q("SELECT * FROM reg_entries WHERE id=?", [$r['id']])->fetch()); } catch (Throwable $x) {} }
            if ($before) notify_change($ev, (int)$r['id'], $before);
        }
    }
    return ($failed ? t('%d nicht geprüft (Lizenzquelle nicht erreichbar), bitte später wiederholen.', $failed) . ' ' : '') . t('Abgleich fertig: %d geprüft, %d Lizenz automatisch zugeordnet, %d Lizenz nicht in Liste, %d Name abweicht, %d Verein abweicht, %d Geschlecht abweicht, %d lizenzfrei/Ausland.', $cnt['ok'], $cnt['auto'], $cnt['unbekannt'], $cnt['abweichend'], $cnt['verein'], $cnt['geschlecht'], $cnt['frei']) . ($cnt['klasse'] ? ' ' . t('%d Altersklasse nicht erlaubt.', $cnt['klasse']) : '');
}
// Nach dem Lizenzabgleich: nicht mehr gelistete (und nicht händisch bestätigte) Starter aus ianseo nehmen.
// Wer dort schon Ergebnisse hat, bleibt und wird gemeldet. Rückgabe: [Anzahl, Meldungen]
function remove_unlisted(array $ev): array {
    $n = 0; $msg = [];
    foreach (q("SELECT * FROM reg_entries WHERE event_id=? AND en_id IS NOT NULL AND lic_check='unbekannt' AND lic_ok=0", [$ev['id']])->fetchAll() as $r) {
        try {
            ianseo_remove((int)$ev['to_id'], (int)$r['en_id']);
            q("UPDATE reg_entries SET en_id=NULL WHERE id=?", [$r['id']]);
            log_event('ianseo_entfernt', (int)$ev['id'], (int)$r['id'], $r['lastname'] . ' ' . $r['firstname'] . ' (nicht in Schützenliste)');
            $n++;
        } catch (Throwable $x) { $msg[] = $r['lastname'] . ' ' . $r['firstname'] . ': ' . $x->getMessage(); }
    }
    return [$n, $msg];
}
// Verein der Anmeldung durch den Verein der Schützenliste ersetzen (nur nach Bestätigung im Backend), ianseo wird mit aktualisiert.
// Rückgabe: true, wenn etwas geändert wurde.
// Replace the club of a registration with the one from the athlete list (back office, after confirmation), ianseo is updated too.
// Returns: true if something changed.
function entry_take_club(array $r): bool {
    $athlete = $r['license'] !== '' ? athlete_find((string)$r['license']) : null;
    $club = $athlete ? club_by_code((string)$athlete['club_code']) : null;
    if (!$athlete || !$club || (string)$r['club_code'] === (string)$club['code']) return false;
    $f = [
        'license' => $r['license'], 'lastname' => $r['lastname'], 'firstname' => $r['firstname'],
        'club' => $club['name'], 'club_code' => $club['code'], 'sex' => (int)$r['sex'], 'class' => $r['class'],
    ];
    athlete_check($f);
    $ev = q("SELECT * FROM reg_events WHERE id=?", [$r['event_id']])->fetch();
    $before = $ev ? entry_snapshot($ev, (int)$r['id']) : null;
    q("UPDATE reg_entries SET club=?,club_code=?,lic_check=? WHERE id=?", [$f['club'], $f['club_code'], $f['lic_check'], $r['id']]);
    if ($r['en_id'] && $ev) {
        try {
            $fresh = q("SELECT * FROM reg_entries WHERE id=?", [$r['id']])->fetch();
            ianseo_update((int)$ev['to_id'], $fresh);
        } catch (Throwable $x) {
            error_log('[anmeldung] ianseo Verein: ' . $x->getMessage());
        }
    }
    if ($before) notify_change($ev, (int)$r['id'], $before);
    log_event('verein_uebernommen', (int)$r['event_id'], (int)$r['id'], $r['lastname'] . ' ' . $r['firstname'] . ': ' . $r['club'] . ' -> ' . $club['name']);
    return true;
}
function lic_tag(string $s): string {
    $m = ['ok' => ['paid', t('geprüft')], 'auto' => ['', t('automatisch zugeordnet')], 'unbekannt' => ['open', t('nicht in Schützenliste')], 'abweichend' => ['open', t('Name weicht ab')], 'verein' => ['open', t('Verein weicht ab')], 'geschlecht' => ['open', t('Geschlecht weicht ab')], 'klasse' => ['open', t('Altersklasse nicht erlaubt')], 'frei' => ['', t('lizenzfrei')], 'ausland' => ['', t('Ausland')]];
    return isset($m[$s]) ? ' <span class="tag ' . $m[$s][0] . '">' . $m[$s][1] . '</span>' : '';
}

// ---- Filter, Statistik und Rundmail (Backend) ---------------------------------------------------------
// Filter aus GET/POST: q Suche, ses Durchgang, div Bogenklasse, cls Altersklasse, z Zahlung (1/0), st Starter/Warteliste, nw Nachweis (1/0)
// Filters from GET/POST: q search, ses session, div division, cls age class, z payment (1/0), st starter/waiting list, nw evidence (1/0)
function entry_filter_params(array $g): array {
    $z = (string)($g['z'] ?? '');
    $st = (string)($g['st'] ?? '');
    $nw = (string)($g['nw'] ?? '');
    return [
        'q' => trim((string)($g['q'] ?? '')),
        'ses' => (int)($g['ses'] ?? 0),
        'div' => (string)($g['div'] ?? ''),
        'cls' => (string)($g['cls'] ?? ''),
        'z' => in_array($z, ['1', '0'], true) ? $z : '',
        'st' => in_array($st, ['Starter', 'Warteliste'], true) ? $st : '',
        'nw' => in_array($nw, ['1', '0'], true) ? $nw : '',
        'lc' => isset(lic_filter_options()[(string)($g['lc'] ?? '')]) ? (string)$g['lc'] : '',
    ];
}
// Auswahl für den Filter "Lizenz" / options of the licence filter
function lic_filter_options(): array {
    return ['ok' => t('geprüft'), 'auto' => t('automatisch zugeordnet'), 'unbekannt' => t('nicht in Schützenliste'), 'abweichend' => t('Name weicht ab'),
        'verein' => t('Verein weicht ab'), 'geschlecht' => t('Geschlecht weicht ab'), 'klasse' => t('Altersklasse nicht erlaubt'), 'frei' => t('lizenzfrei'),
        'ausland' => t('Ausland'), 'leer' => t('ohne Lizenznummer')];
}
// Filter als URL-Query, leere Werte weglassen / filters as URL query, empty values skipped
function entry_filter_query(array $f): string {
    $keep = array_filter($f, fn($v) => $v !== '' && $v !== 0);
    return http_build_query($keep);
}
// Alle Anmeldungen eines Turniers inkl. Durchgang / all registrations of a tournament including the session
function event_entries(array $ev): array {
    $sql = "SELECT e.*,s.no,s.name AS sname FROM reg_entries e JOIN reg_sessions s ON s.id=e.session_id WHERE e.event_id=? ORDER BY s.no, e.paid DESC, e.paid_at, e.id";
    return q($sql, [$ev['id']])->fetchAll();
}
// Anmeldungen filtern. Die Suche ignoriert Groß-/Kleinschreibung und Akzente, alle Suchwörter müssen passen.
// Filter registrations. The search ignores case and accents, every search word must match.
function filter_entries(array $ev, array $rows, array $f): array {
    $status = [];
    if (($f['st'] ?? '') !== '') {
        $sessions = q("SELECT id FROM reg_sessions WHERE event_id=?", [$ev['id']])->fetchAll();
        foreach ($sessions as $s) {
            [$starter, $wait] = lists((int)$s['id']);
            foreach ($starter as $r) $status[$r['id']] = 'Starter';
            foreach ($wait as $r) $status[$r['id']] = 'Warteliste';
        }
    }
    $terms = [];
    foreach (preg_split('/\s+/', trim((string)($f['q'] ?? ''))) ?: [] as $w) {
        $w = norm_name($w);
        if ($w !== '') $terms[] = $w;
    }
    $out = [];
    foreach ($rows as $r) {
        if (!empty($f['ses']) && (int)$r['session_id'] !== (int)$f['ses']) continue;
        if (($f['div'] ?? '') !== '' && (string)$r['division'] !== (string)$f['div']) continue;
        if (($f['cls'] ?? '') !== '' && (string)$r['class'] !== (string)$f['cls']) continue;
        if (($f['z'] ?? '') !== '' && (int)$r['paid'] !== (int)$f['z']) continue;
        if (($f['st'] ?? '') !== '' && ($status[$r['id']] ?? '') !== $f['st']) continue;
        if (($f['nw'] ?? '') !== '' && (int)($r['qual_ok'] ?? 0) !== (int)$f['nw']) continue;
        $lc = (string)($f['lc'] ?? '');
        if ($lc === 'leer') { if ((string)$r['license'] !== '') continue; }
        elseif ($lc !== '' && (string)$r['lic_check'] !== $lc) continue;
        if ($terms) {
            $name = $r['firstname'] . ' ' . $r['lastname'] . ' ' . $r['lastname'] . ' ' . $r['firstname'];
            $ref = ref_code((int)$ev['id'], (int)$r['id']);
            $hay = norm_name($name . ' ' . $r['club'] . ' ' . $r['license'] . ' ' . $r['email'] . ' ' . $ref);
            foreach ($terms as $t) {
                if (!str_contains($hay, $t)) continue 2;
            }
        }
        $out[] = $r;
    }
    return $out;
}
// Zähler je Gruppe: n Anmeldungen, paid bezahlt, open offen, starter/wait Starter-/Warteliste, nw Nachweis verifiziert
// Counters per group: n registrations, paid, open (unpaid), starter/wait list, nw evidence verified
function event_stats(array $rows, array $status): array {
    $blank = fn() => ['n' => 0, 'paid' => 0, 'open' => 0, 'starter' => 0, 'wait' => 0, 'nw' => 0];
    $count = function (array &$c, array $r) use ($status) {
        $c['n']++;
        if ($r['paid']) $c['paid']++; else $c['open']++;
        if (!empty($r['qual_ok'])) $c['nw']++;
        if (($status[$r['id']] ?? '') === 'Starter') $c['starter']++; else $c['wait']++;
    };
    $s = ['total' => $blank(), 'ses' => [], 'div' => [], 'cls' => [], 'combo' => []];
    foreach ($rows as $r) {
        $sid = (int)$r['session_id'];
        $div = (string)$r['division'];
        $cls = (string)$r['class'];
        if (!isset($s['ses'][$sid])) $s['ses'][$sid] = $blank();
        if (!isset($s['div'][$div])) $s['div'][$div] = $blank();
        if (!isset($s['cls'][$cls])) $s['cls'][$cls] = $blank();
        if (!isset($s['combo'][$div][$cls])) $s['combo'][$div][$cls] = $blank();
        $count($s['total'], $r);
        $count($s['ses'][$sid], $r);
        $count($s['div'][$div], $r);
        $count($s['cls'][$cls], $r);
        $count($s['combo'][$div][$cls], $r);
    }
    return $s;
}
// Schlüssel in der Reihenfolge von ianseo, unbekannte am Ende / keys in ianseo order, unknown ones last
function stat_keys(array $have, array $order): array {
    $have = array_map('strval', $have);
    $keys = array_map('strval', array_keys($order));
    foreach ($have as $x) {
        if (!in_array($x, $keys, true)) $keys[] = $x;
    }
    $out = [];
    foreach ($keys as $k) {
        if (in_array($k, $have, true)) $out[] = $k;
    }
    return $out;
}
function stat_label(string $k, array $map): string {
    if (isset($map[$k]) && (string)$map[$k] !== '') return $k . ' – ' . $map[$k];
    return $k;
}
// Freitext mit Platzhaltern füllen / fill free text with placeholders
function mail_free(string $tpl, array $vars): string {
    return fill_vars($tpl, $vars);
}
// Rundmail senden. $tpl = ['de' => ['s' => Betreff, 'b' => Text], 'en' => [...]], Englisch ist optional.
// Rückgabe: [Anzahl gesendet, Fehlerliste].
// Send a bulk mail. The English text is optional and only used for registrations in English.
// Returns: [number sent, list of errors].
function send_mass(array $ev, array $entries, array $tpl, ?string $replyTo, bool $dedupe = true): array {
    @set_time_limit(0);
    ignore_user_abort(true);
    $sent = 0;
    $errors = [];
    $seen = [];
    $hasEn = trim((string)($tpl['en']['s'] ?? '')) !== '' && trim((string)($tpl['en']['b'] ?? '')) !== '';
    foreach ($entries as $e) {
        $name = $e['lastname'] . ' ' . $e['firstname'];
        $to = trim((string)$e['email']);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            $errors[] = $name . ': ' . t('ungültige E-Mail-Adresse');
            continue;
        }
        if ($dedupe) {
            $key = mb_strtolower($to);
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
        }
        $lang = (($e['lang'] ?? 'de') === 'en' && $hasEn) ? 'en' : 'de';
        $session = ['name' => (string)($e['sname'] ?? ''), 'no' => $e['no'] ?? ''];
        $vars = mail_vars($ev, $e, $session, ref_code((int)$ev['id'], (int)$e['id']), $lang);
        $subject = mail_free((string)$tpl[$lang]['s'], $vars);
        $subject = trim(str_replace(["\r", "\n"], ' ', $subject));
        $err = send_mail($to, $subject, mail_free((string)$tpl[$lang]['b'], $vars), $replyTo, (int)$ev['id']);
        $ok = $err === null || str_starts_with($err, t('Mail wurde per mail() gesendet')) || str_starts_with($err, t('Mail gesendet, aber'));
        if ($ok) $sent++;
        else $errors[] = $name . ' (' . $to . '): ' . $err;
    }
    return [$sent, $errors];
}

if (!defined('INSTALLING')) { app_db_migrate(); ensure_schema(); auto_open_events(); }