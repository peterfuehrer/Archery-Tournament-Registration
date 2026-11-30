<?php
/* Turnier-Anmeldeplattform für ianseo – Copyright (C) 2026 Peter Führer – GNU AGPLv3 (OSI-approved), siehe LICENSE – Version 2026.11.30-7 */
require __DIR__ . '/lib.php';
page_head(t('Datenschutzerklärung'), '<a class="navl" href="index.php">' . e(t('Zur Anmeldung')) . '</a>');
// Es gibt keinen Standardtext: angezeigt wird der im Backend hinterlegte Text (Einstellungen → Impressum und Datenschutz), darunter nur die Cookie-Tabelle.
// Übergang: Solange dort noch nichts steht, werden die früheren Felder „Verantwortlicher“ und „Ergänzende Hinweise“ angezeigt.
$tx = trim(setting('privacy_text'));
$html = $tx !== '' ? sanitize_html($tx) : sanitize_html(setting('privacy_controller')) . sanitize_html(setting('privacy_extra'));
if (trim($html) === '') echo '<h2>' . e(t('Datenschutzerklärung')) . '</h2><p class="info">' . e(t('Die Datenschutzerklärung wurde noch nicht hinterlegt.')) . '</p>';
else echo '<div class="box prose">' . $html . '</div>';
// Cookie-Hinweis: fest eingebaut, weil er genau die Cookies dieser Plattform beschreibt (Deutsch/Englisch).
$en = lang() === 'en';
$ck = [
    ['PHPSESSID', $en ? 'Session; protection against form abuse (CSRF), login in the back office – only with your consent' : 'Sitzung; Schutz vor Formularmissbrauch (CSRF), Anmeldung im Backend – nur mit Ihrer Zustimmung', $en ? 'until the browser is closed' : 'bis zum Schließen des Browsers'],
    ['lang', $en ? 'chosen language (DE/EN) – only with your consent' : 'gewählte Sprache (DE/EN) – nur mit Ihrer Zustimmung', $en ? '12 months' : '12 Monate'],
    ['cookie_consent', $en ? 'stores your decision (consent or refusal)' : 'speichert Ihre Entscheidung (Zustimmung oder Ablehnung)', $en ? '12 months' : '12 Monate'],
];
echo '<div class="box prose"><h3>Cookies</h3>';
echo $en
    ? '<p>We use <strong>no tracking, analytics or advertising cookies</strong> and do not embed social media plugins, external fonts or content delivery networks. The cookies for session and language are set <strong>only with your consent</strong>. If you decline, no such cookies are set: tournament registration still works, but your language choice is not saved and back-office login for staff is not possible. Your decision is stored in a cookie (cookie_consent) so that you are not asked on every visit. You can change your decision at any time via “Cookie settings” in the footer; you can also delete cookies in your browser settings.</p>'
    : '<p>Wir setzen <strong>keine Tracking-, Analyse- oder Werbe-Cookies</strong> ein und binden keine Social-Media-Plugins, externen Schriftarten oder Content-Delivery-Netzwerke ein. Die Cookies für Sitzung und Sprache werden <strong>nur mit Ihrer Zustimmung</strong> gesetzt. Wenn Sie ablehnen, werden dafür keine Cookies gesetzt: Die Turnier-Anmeldung funktioniert weiterhin, Ihre Sprachwahl wird aber nicht gespeichert, und die Anmeldung im Backend (Mitarbeitende) ist nicht möglich. Ihre Entscheidung wird in einem Cookie (cookie_consent) gespeichert, damit Sie nicht bei jedem Aufruf erneut gefragt werden. Über „Cookie-Einstellungen“ im Seitenfuß können Sie Ihre Entscheidung jederzeit ändern; Cookies können Sie außerdem in den Browser-Einstellungen löschen.</p>';
echo '<div class="scroll"><table><thead><tr><th>Name</th><th>' . ($en ? 'Purpose' : 'Zweck') . '</th><th>' . ($en ? 'Duration' : 'Dauer') . '</th></tr></thead><tbody>';
foreach ($ck as $r) echo '<tr><td>' . e($r[0]) . '</td><td>' . e($r[1]) . '</td><td>' . e($r[2]) . '</td></tr>';
echo '</tbody></table></div>';
echo $en
    ? '<p>In addition, solely to protect the licence look-up against abuse, a shortened hash of your IP address is stored in the database for at most one hour; it cannot be traced back.</p>'
    : '<p>Zusätzlich wird – nur für den Missbrauchsschutz der Lizenz-Abfrage – eine gekürzte Prüfsumme (Hash) Ihrer IP-Adresse höchstens eine Stunde in der Datenbank gespeichert; sie ist nicht rückführbar.</p>';
echo '</div>';
page_foot();
