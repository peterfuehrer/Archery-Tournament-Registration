TURNIER-ANMELDEPLATTFORM FÜR IANSEO
RevStand 20270102-v10.3
Copyright (C) 2026 Peter Führer - MIT-Lizenz, siehe LICENSE

Eigenständiges Projekt, nicht Teil von ianseo und nicht vom ianseo-Team betreut.

INHALT
 1 Funktionen              8 Verwaltung der Anmeldungen
 2 Voraussetzungen         9 Lizenzprüfung und Stammdaten
 3 Dateien                10 E-Mail
 4 Installation           11 Einstellungen
 5 Rollen                 12 Zusammenspiel mit ianseo
 6 Anmeldung              13 Sicherheit und Datenschutz
 7 Turnier einrichten     14 Update, Fehlersuche, Einschränkungen


1 FUNKTIONEN
- Einzelanmeldung, Mannschaftsanmeldung, ÖM/ÖSTM mit Nachweis
- Starter- und Warteliste je Durchgang, automatisches Nachrücken
- Händische Lizenzbestätigung vor der Übernahme nach ianseo
- Rollstuhlplätze, Zusatzfelder mit Sonderkosten, Nenngeld je Altersklasse
- Öffentliche Seite für Handy und Tablet
- Übertragung nach ianseo
- Lizenzprüfung über CSV-Stammdaten, externe SQL-Datenbank oder API
- Bestätigungsmails, eigene Mailtexte, Rundmail
- Statistik, CSV-Import und -Export, Ergebnisliste als ODS, Protokoll
- Deutsch und Englisch, für Mobilgeräte geeignet


2 VORAUSSETZUNGEN
- PHP 8.1 oder neuer mit pdo_mysql, mbstring, fileinfo
- Optional: openssl (verschlüsselte Passwörter), dom (HTML in Rechtstexten),
  zip (ODS und Quellcode-Download), curl (API), pdo_pgsql oder pdo_sqlsrv
- MySQL/MariaDB mit der ianseo-Datenbank
- Apache mit mod_rewrite (bei anderen Webservern die Regeln selbst nachbilden)
- HTTPS empfohlen


3 DATEIEN
install.php          Installations-Assistent
index.php            öffentliche Seite und Anmeldung
admin.php            Backend
lib.php              Kernfunktionen, Datenbankschema, ianseo-Zugriff, Mail
lookup.php           automatisches Ausfüllen per Lizenznummer
ods.php              Ergebnisliste
backup.php           Sicherung, Wiederherstellung, eigene Datenbank
impressum.php        Impressum
datenschutz.php      Datenschutzerklärung und Cookie-Tabelle
lang_en.php          Englisch (öffentliche Seite)
lang_admin_en.php    Englisch (Backend)
style.css            Gestaltung
source.php           Quellcode als ZIP (nur Administrator)
diag.php             Diagnose
ianseo_cleanup.php   Turniere aus ianseo löschen (nur bei Bedarf)
qual.php             automatische ÖM/ÖSTM-Nachweisprüfung
htaccess.txt         am Server in .htaccess umbenennen
user.ini             PHP-Einstellungen (am Server meist .user.ini)
README.txt, HANDBUCH.md, LICENSE

Nicht in diesem Paket: config.sample.php und der Ordner assets/
(Schriften, Länderflaggen unter assets/flags/<IOC>.svg, OSI-Logo).
uploads/ wird für Logos und PDF-Dateien angelegt.


4 INSTALLATION
1. Dateien und assets/ hochladen. uploads/ muss beschreibbar sein.
2. htaccess.txt in .htaccess umbenennen.
3. Konfiguration anlegen: mit install.php oder von Hand aus config.sample.php.
   Gesucht wird in dieser Reihenfolge:
   a) Pfad aus der Umgebungsvariable ANMELDUNG_CONFIG
   b) ../anmeldung-config-<Kennung>.php (außerhalb des Web-Ordners, empfohlen;
      den genauen Namen zeigt diag.php)
   c) config.php im Plattform-Ordner
   Inhalt: site_title, debug, secret, db (host, port, name, user, pass), mail.
4. Im Backend unter admin.php anmelden.
5. "Schema-Check" aufrufen.
6. Unter Einstellungen Mailserver, Impressum, Datenschutz, Lizenzquelle pflegen.
7. install.php löschen.

Eigene Tabellen beginnen mit reg_ und werden automatisch angelegt und ergänzt.

WICHTIG: Die gespeicherten Passwörter (SMTP, IMAP, SQL, API) sind mit "secret"
und dem Datenbankpasswort verschlüsselt. Ändert sich eines davon, müssen sie
neu eingegeben werden.


5 ROLLEN
Administrator        alles, auch Benutzer, Stammdaten, Einstellungen
Organisationsleitung Turniere anlegen, eigene verwalten
Turnierorganisation  zugewiesene Turniere verwalten (max. 3 je Turnier)
Auswertung           eigene und zugewiesene Turniere, darf anlegen (max. 3)
Kassier:in           freigegebene Turniere: Zahlung, Bearbeiten, Verschieben,
                     Löschen, Rundmail, Lizenzabgleich (max. 2)

Passwörter haben mindestens 6 Zeichen. "Passwort vergessen" sendet einen Link,
der eine Stunde gilt (E-Mail-Versand und Adresse im Konto nötig).
Das Backend benötigt Cookies.


6 ANMELDUNG (TEILNEHMER)
Einzel: Turnier wählen, "Jetzt anmelden", Lizenz, persönliche Daten, Verein,
Durchgang, Bogenklasse, Altersklasse, Zustimmungen.
- Lizenzfreie Teilnahme (falls erlaubt): Nummern LL1, LL2 ...
- Ausländer (falls erlaubt): IOC-Ländercode, keine Lizenzprüfung
- Rollstuhlfahrer:innen belegen 2 Plätze
- ÖM/ÖSTM: drei Turniere ODER Jahr und Turnier einer früheren Teilnahme

Mannschaft: Name, Durchgang, Kontakt-E-Mail, 3 Schützen mit Lizenz.
Mannschaftsturniere nehmen nur Mannschaften an, alle anderen nur Einzelne.

Mehrfachstart: Pro Turnier ist jede Person nur einmal je Bogen- UND
Altersklasse zugelassen, auch über verschiedene Durchgänge. Erkannt wird sie an
der Lizenznummer oder am Namen (Geburtsdatum nur, wenn beide Male angegeben).
Andere Bogen- oder Altersklassen sind erlaubt.
Gästewertung: Für einen weiteren Start die Altersklasse G wählen. Ist G in
ianseo als Altersklasse angelegt, steht sie allen Schützen offen. Auch in G
gilt: einmal je Bogenklasse. Jede Anmeldung wird einzeln bezahlt.

Warteliste: Jede Anmeldung beginnt dort. Starter wird, wer bezahlt hat (bei
ÖM/ÖSTM zusätzlich Nachweis bestätigt) und Platz findet, in der Reihenfolge
des Zahlungseingangs.

Lizenz: "geprüft", "automatisch zugeordnet", "lizenzfrei" und "Ausland" sind
bereit zur Übernahme. "nicht in Schützenliste", "Name/Verein/Geschlecht weicht
ab", "Altersklasse nicht erlaubt" und eine fehlende Zuordnung bleiben auf der
Warteliste, bis sie bestätigt sind (siehe 8).


7 TURNIER EINRICHTEN
1. Turnier mit Klassen und Durchgängen in ianseo anlegen.
2. Turniere > Turnieranmeldung anlegen; Art: Normal, ÖM/ÖSTM oder Mannschaft.
3. Einstellungen des Turniers:
   - Titel, Infotext, Anmeldestart, Anmeldeschluss (einschließlich)
   - offen, automatisch öffnen, öffentlich, lizenzfrei, Ausländer
   - Ausschreibung (PDF bis 10 MB oder Link), 4 weitere PDFs, Logo (2 MB)
   - Verantwortliche: je Platz ein Dropdown, "-" = unbesetzt
   - Verwendungszweck ({ref} {vorname} {nachname}), Zahlungsinfo, Nenngeld,
     PayPal.Me
4. Bis zu 10 Durchgänge: Nummer wie in ianseo, Plätze (0 = unbegrenzt),
   Bogenklassen (keine gewählt = alle), eigener früherer Anmeldeschluss.
5. Optional eigene Mailtexte, Testmail senden.
6. Speichern und mit ianseo abgleichen.

"Turnier entfernen" löscht nur Daten der Plattform, ianseo bleibt unverändert.
Vorher CSV exportieren.


8 VERWALTUNG DER ANMELDUNGEN
- Suche und Filter: Durchgang, Klassen, Zahlung, Status, Nachweis
- Als bezahlt markieren oder zurücksetzen
- Spalte Lizenz: "Lizenz bestätigen" gibt zur Übernahme frei, die Bestätigung
  kann zurückgenommen werden (dann wird aus ianseo entfernt, sofern noch keine
  Ergebnisse vorliegen). Bei "Verein weicht ab" wahlweise "Verein übernehmen"
  oder bestätigen. Bereits Übertragene bleiben auch nach neuem Listenimport.
  Eine neue Lizenznummer hebt die Bestätigung auf.
- ÖM/ÖSTM: Bestätigen Auswertung oder Administrator die Lizenz, wird ein
  automatisch gefundener Nachweis mitbestätigt. Händische Angaben und
  zurückgenommene Nachweise sind weiterhin einzeln zu bestätigen.
- Nachweis bestätigen oder zurücknehmen (nur Auswertung und Administrator)
- Bearbeiten, Verschieben, Löschen. Bei Ergebnissen in ianseo ist
  Verschieben und Löschen gesperrt.
- Anmeldung je Turnier oder Durchgang öffnen und schließen
- CSV-Export (auch gefiltert)
- CSV-Import (nur Einzelturniere, keine Mails). Pflichtspalten: Durchgang,
  Nachname, Vorname, Bogenklasse, Altersklasse; dazu Geschlecht M/W je Zeile
- Statistik mit CSV, Protokoll (Aufbewahrung höchstens 24 Monate)
- Ergebnisliste (ODS): Qualifikation, Mannschaften, Finale Einzel und
  Mannschaft, soweit in ianseo vorhanden


9 LIZENZPRÜFUNG UND STAMMDATEN
Genau eine Quelle ist aktiv: CSV, SQL oder API.
Schützen-CSV: Lizenznummer; Vorname; Nachname; Vereinsnummer;
Geschlecht (M/W, optional); Altersklassen (optional, z. B. "M,50M"; AK steht
für M bzw. W).
Vereinsliste: Vereinsnummer; Vereinsname; Bundeslandkürzel; Status;
Bundeslandname (optional). Vereinslogos als ZIP (Dateiname = Vereinsnummer).
Trennzeichen ; , oder Tab. UTF-8 oder Windows-1252.
Import: ergänzen oder komplett ersetzen.

SQL: nur Lesezugriff, eigenen Benutzer verwenden.
API: OAuth2 client_credentials über HTTPS, Antworten 24 Stunden gepuffert.

Geprüft werden Name, Geschlecht, Verein (bei SQL/API nur wenn aktiviert) und
Altersklasse. Ist lizenzfreie Teilnahme nicht erlaubt, wird eine nicht
zuordenbare Lizenz abgelehnt. Ohne eingerichtete Quelle wird nicht geprüft.


10 E-MAIL
SMTP (TLS, SSL) oder PHP mail(), optional Rückfall auf mail() und Ablage per
IMAP. Mails: Anmeldung eingegangen, Startplatz bestätigt, Änderung der Daten,
Nachricht an die Verantwortlichen, Rundmail (max. 500 je Versand).
Platzhalter: {vorname} {nachname} {name} {turnier} {durchgang} {ref}
{verwendungszweck} {zahlungsinfo} {paypal} {verein} {lizenz} {bogenklasse}
{altersklasse} {anmeldeschluss} {anmeldestart} {nenngeld} {organisation}


11 EINSTELLUNGEN
Allgemein (Titel, Logo), Funktionen (Lizenzquelle, automatisches Ausfüllen,
Pflicht zur Foto-/Filmzustimmung), API, SQL, Impressum und Datenschutz,
E-Mail-Server, Quellcode-Link.


12 ZUSAMMENSPIEL MIT IANSEO
- Nur Starter werden übertragen; wer auf die Warteliste zurückfällt, wird
  entfernt (nicht, wenn bereits Ergebnisse vorliegen).
- Vereine werden als Countries angelegt, das Bundesland als zweites Land.
- Mannschaften erhalten die Codes M01, M02 ... (zweites Land).
- Rollstuhl wird als Häkchen gesetzt.
- Nach Änderungen an gewerteten Startern Ranglisten in ianseo neu berechnen.
- Mehrfachstarter stehen mit derselben Lizenznummer mehrmals in ianseo.


13 SICHERHEIT UND DATENSCHUTZ
- display_errors = Off, error_log auf einen echten Pfad setzen
- diag.php und ianseo_cleanup.php nach Gebrauch löschen
- Konfiguration außerhalb des Web-Ordners
- Regelmäßig Datenbank und uploads/ sichern
- Cookies (Sitzung, Sprache) nur nach Zustimmung; kein Tracking
- Lizenzabfrage je IP begrenzt (15 in 10 Minuten)
- Impressum und Datenschutztext selbst hinterlegen und prüfen lassen
- MIT-Lizenz; Quellcode auf Anfrage


14 UPDATE, FEHLERSUCHE, EINSCHRÄNKUNGEN
Update: sichern, Dateien überschreiben, Konfiguration und uploads/ behalten.
Die Fußzeile zeigt den RevStand.

Keine E-Mails          Versand aktivieren, Testmail senden
Upload wirkt nicht     Diagnose > OPcache leeren
Starter fehlt          Zahlung, Nachweis, Plätze prüfen; abgleichen
"bereits angemeldet"   gleiche Person und Klassen im Turnier; G nutzen
ianseo aufräumen       Backup, ianseo_cleanup.php hochladen, als Administrator
                       aufrufen, danach löschen

EIGENE DATENBANK (optional)
1. Backup herunterladen (Einstellungen > Datensicherung).
2. Beim Anbieter eine leere zweite Datenbank anlegen.
3. In der Konfigurationsdatei neben 'db' (bleibt die ianseo-Datenbank!)
   ergänzen:
     'db_app' => ['host' => '...', 'name' => '...', 'user' => '...', 'pass' => '...'],
4. Eine Seite der Plattform aufrufen: die reg_-Tabellen werden einmalig
   kopiert. Kontrolle: diag.php, Zeile "Datenbank der Plattform".
Die alten reg_-Tabellen bleiben in der ianseo-Datenbank und werden nicht mehr
aktualisiert. Wird 'db_app' wieder entfernt, gilt deren alter Stand.

Änderungen 20270102-v10.3
- MIT-Lizenz; Footer "Quellcode auf Anfrage"
- Turniercode in der Turnierübersicht des Backends
- Lizenzabgleich entfernt nicht mehr gelistete Starter aus ianseo
- Button "In ianseo übernehmen"; Grund der Warteliste bei allen Turnieren

Änderungen 20270102-v10.1
- Eigener SMTP-Server je Turnier (optional), mit Testmail und Rückfall auf den zentralen Server
- Footer: eine Schriftgröße

Änderungen 20261229-v10.0
- Button "Lizenz bestätigen"; ungeklärte Lizenzen werden nicht übernommen
- Öffentliche Seite für Handy und Tablet überarbeitet
- Footer-Link heißt "Quellcode"; README und Handbuch aktualisiert

Änderungen 20261225-v9
- Backup einspielen, optionale eigene Datenbank, neue Datei backup.php

Änderungen 20261224-v6
- Backup-Download unter Einstellungen > Datensicherung
- Nachweis: Reihenfolge gleiche Disziplin, gleiche Bogenklasse, ÖSTM, ÖM, LM
- Automatische Bestätigung auch nach Import, Bearbeiten und Lizenzabgleich
- Filter "Lizenz", Altersklassen beim Bearbeiten nach Geschlecht
- Buttons Anmelden, Nachweis bestätigen, bezahlt markieren, Speichern grün

Änderungen 20261223-v5
- Stammdaten-CSV: Spaltenreihenfolge zählt, Überschriften beliebig
- ÖM/ÖSTM-Nachweis automatisch aus der Teilnahmen-CSV (Stammdaten-Seite):
  3 Turniere in den 12 Monaten vor Turnierbeginn oder eine Teilnahme an einer ÖM/ÖSTM.
  Sonst händische Eingabe; Bestätigung nur durch Auswertung/Administrator.

Änderungen 20261223-v4
- Doppelnennung in gleicher Bogen- und Altersklasse turnierweit gesperrt
- Gästewertung (Altersklasse G) für alle Schützen, falls in ianseo vorhanden

Änderungen 20261223-v3
- Mehrfachanmeldung bei anderer Bogen- oder Altersklasse
- Verantwortliche als Dropdowns


DANKE
Besonderer Dank an Helmut Pöll für den fachlichen Input, die Überlegungen zu
Usability und Optik und dafür, dass er während der Grundentwicklung Daten zur
Verfügung gestellt hat. Ohne ihn wäre das System so nicht zustande gekommen.
