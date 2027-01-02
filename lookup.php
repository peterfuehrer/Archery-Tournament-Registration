<?php
/* Turnier-Anmeldeplattform für ianseo – Copyright (C) 2026 Peter Führer – MIT-Lizenz, siehe LICENSE – RevStand 20270102-v10.5 */
// Automatisches Ausfüllen: liefert zu einer Lizenznummer NUR Vorname, Nachname und Verein (nur wenn in den Einstellungen aktiviert; Abfragen sind je IP begrenzt).
require __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$out = ['ok' => false, 'msg' => ''];
// ÖM/ÖSTM: Vorab-Anzeige, ob der Nachweis erfüllt ist und welche Turniere dafür zählen
if (isset($_GET['qual'])) {
    $ev = q("SELECT * FROM reg_events WHERE id=? AND published=1 AND kind='oem'", [(int)$_GET['qual']])->fetch();
    $lic = trim((string)($_GET['lic'] ?? ''));
    if ($ev && qual_enabled() && $lic !== '' && strlen($lic) <= 25) {
        if (!rate_limit('qual', 30, 600)) $out['msg'] = t('Zu viele Anfragen – bitte später erneut versuchen.');
        else {
            $r = qual_lookup($lic, $ev, substr((string)($_GET['div'] ?? ''), 0, 10));
            $out['ok'] = $r['ok'];
            // Erfüllt über ÖM/ÖSTM: diese anzeigen, sonst die gefundenen Turniere (höchstens 3)
            $out['list'] = $r['ok'] && $r['data']['qtype'] === 2 ? ['ÖM/ÖSTM ' . $r['data']['qy'] . ': ' . $r['data']['qe']] : $r['found'];
            $out['msg'] = $out['ok'] ? (athletes_available() && athlete_find($lic) ? t('Nachweis erfüllt – unten ist keine Eingabe nötig.') : t('Frühere Teilnahmen gefunden – keine Eingabe nötig, die Organisation prüft den Nachweis.')) : ($r['found'] ? t('%d von 3 Turnieren gefunden – bitte nur die fehlenden eintragen.', count($r['found'])) : t('Kein automatischer Nachweis möglich – bitte unten eine Option ausfüllen.'));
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
