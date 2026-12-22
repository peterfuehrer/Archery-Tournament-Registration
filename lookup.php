<?php
/* Turnier-Anmeldeplattform für ianseo – Copyright (C) 2026 Peter Führer – GNU AGPLv3 (OSI-approved), siehe LICENSE – Version 2026.12.21-3 */
// Automatisches Ausfüllen: liefert zu einer Lizenznummer NUR Vorname, Nachname und Verein (nur wenn in den Einstellungen aktiviert; Abfragen sind je IP begrenzt).
require __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$out = ['ok' => false, 'msg' => ''];
// ÖM/ÖSTM: Vorab-Anzeige, ob der Nachweis erfüllt ist (nur ja/nein, keine Turnierdaten)
if (isset($_GET['qual'])) {
    $ev = q("SELECT * FROM reg_events WHERE id=? AND published=1 AND kind='oem'", [(int)$_GET['qual']])->fetch();
    $lic = trim((string)($_GET['lic'] ?? ''));
    if ($ev && qual_enabled() && $lic !== '' && strlen($lic) <= 25) {
        if (!rate_limit('qual', 15, 600)) $out['msg'] = t('Zu viele Anfragen – bitte später erneut versuchen.');
        else {
            $out['ok'] = qual_lookup($lic, $ev)['ok'];
            $out['msg'] = $out['ok'] ? t('Nachweis erfüllt – unten ist keine Eingabe nötig.') : t('Kein automatischer Nachweis möglich – bitte unten eine Option ausfüllen.');
        }
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE); exit;
}
if (setting('autofill') !== '1' || !athletes_available()) { echo json_encode($out); exit; }
$lic = trim((string)($_GET['lic'] ?? ''));
if ($lic === '' || strlen($lic) > 25) { echo json_encode($out); exit; }
if (!rate_limit('lookup', 15, 600)) { $out['msg'] = t('Zu viele Anfragen – bitte später erneut versuchen.'); http_response_code(429); echo json_encode($out, JSON_UNESCAPED_UNICODE); exit; }
$a = athlete_lookup($lic);
if (!$a) { $out['msg'] = t('Lizenznummer nicht in der Lizenzliste gefunden. Bitte Daten selbst eingeben.'); echo json_encode($out, JSON_UNESCAPED_UNICODE); exit; }
echo json_encode(['ok' => true, 'msg' => t('Daten aus der Lizenzliste übernommen – bitte prüfen.')] + $a, JSON_UNESCAPED_UNICODE);
