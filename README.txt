Turnier-Anmeldeplattform für ianseo / Tournament registration platform for ianseo
Copyright (C) 2026 Peter Führer – Version 2026.12.17-3

Dieses Projekt ist freie Software und wird unter der GNU AGPLv3 veröffentlicht. Die AGPLv3 ist eine von der
Open Source Initiative (OSI) anerkannte Lizenz; das Projekt entspricht den Kriterien der Open Source Definition. Lizenztext: Datei LICENSE.
This project is free software released under the GNU AGPLv3, an OSI-approved licence; the project meets the
criteria of the Open Source Definition. Licence text: file LICENSE.

=== DEUTSCH =====================================================================================================

INSTALLATION (grafischer Assistent)
1. Ordner auf den Webserver kopieren (PHP 8.1+, MySQL/MariaDB mit der ianseo-Datenbank). Ordner "uploads" muss beschreibbar sein.
2. install.php im Browser öffnen: Systemprüfung -> Datenbank-Verbindung (wird getestet, config.php wird automatisch geschrieben)
   -> Administrator anlegen -> fertig. Danach install.php löschen (Button im Assistenten).
3. Backend (admin.php) -> Einstellungen: Mailserver, Impressum, Datenschutz, Logo. -> Stammdaten (CSV) -> Turnier anlegen.

UPDATE
- Alle Dateien ersetzen, AUSSER config.php und uploads/. Danach einmal admin.php aufrufen: neue Tabellen/Spalten werden automatisch angelegt.
- Der Mailserver wird jetzt im Backend unter Einstellungen gepflegt (Passwörter verschlüsselt). Eine alte Mail-Konfiguration in config.php wird weiter
  verwendet, solange dort nichts gespeichert ist.

ROLLEN
- Administrator: alles. Organisationsleitung: Turnieranmeldungen anlegen, EIGENE Turniere bearbeiten/löschen, Kassier:innen freigeben (höchstens 2 je Turnier), Auswertung vergeben (höchstens 3 je Turnier), Kassier:in-Rechte für eigene Turniere.
- Kassier:in: nur für freigegebene Turniere – bezahlt setzen, zurücksetzen, Anmeldungen bearbeiten, verschieben, löschen.
- Vereinswechsel / Stammdaten-Änderungen: Anmeldeliste -> "Schützenabgleich (Lizenzen)" markiert Anmeldungen, deren Verein von der Schützenliste abweicht ("Verein weicht ab"). Pro Zeile "Verein übernehmen" oder oben "Abweichende Vereine übernehmen (n)" - jeweils nach Bestätigung; bereits in ianseo stehende Starter werden mitaktualisiert (Verein und Bundesland). Turnier-Einstellungen -> Vereine -> "Vereine und Bundesländer in ianseo aktualisieren": zieht Namensänderungen der Vereinsliste nach ianseo und ordnet alle übertragenen Starter neu zu.
- ianseo-Übertragung: Beim Übertragen eines Starters werden Mannschaftsfinale (EnTeamFEvent) und Mixed Team (EnTeamMixEvent) auf "ja" gesetzt. Das Bundesland des Vereins (Kürzel und Langname aus der Vereinsliste) wird als eigener Eintrag in ianseo (Countries) angelegt und dem Starter als zweite Zugehörigkeit (EnCountry2) zugeordnet; der Verein bleibt in EnCountry. Bereits übertragene Starter erhalten das Bundesland bei der nächsten Bearbeitung des Eintrags, die Team-Haken werden bei ihnen nicht verändert.
- Turnierart (Turnier-Einstellungen -> Grunddaten -> Art): "Normales Turnier", "ÖM/ÖSTM" und "Mannschaftsturnier". Ein Mannschaftsturnier nimmt NUR Mannschaftsanmeldungen an, alle anderen Arten NUR Einzelanmeldungen (kein Umschalter mehr). Die Art kann nur gewechselt werden, solange es keine Anmeldungen der anderen Art gibt; der CSV-Import ist bei Mannschaftsturnieren gesperrt, der CSV-Export enthält die Spalte "Mannschaft". Alte Turniere mit dem früheren Haken "Mannschaftsanmeldung möglich" werden automatisch zu Mannschaftsturnieren (ÖM/ÖSTM-Turniere mit diesem Haken bleiben ÖM/ÖSTM, die Mannschaftsanmeldung entfällt dort). Mannschaftsanmeldung: Mannschaftsname, Durchgang, Kontakt-E-Mail und genau 3 Schützen (Lizenznummer Pflicht, Lizenzabgleich wie bei der Einzelanmeldung: Name, Verein und Geschlecht gegen Schützenliste/SQL/API, optional automatisches Ausfüllen nach Eingabe der Lizenznummer, keine Ausländer/Keine-Lizenz-Option) (Lizenznummer Pflicht, Prüfung gegen die Schützenliste, keine Ausländer/Keine-Lizenz-Option). Jeder Schütze ist eine normale Anmeldung (eigener Verwendungszweck, eigene Zahlung); bei ÖM/ÖSTM ist für Mannschaftsschützen kein Nachweis nötig. Beim Übertrag nach ianseo erhält die Mannschaft eine fortlaufende Nummer je Turnier (Code M01, M02, ..., Name "1 - Mannschaftsname"); alle 3 Schützen bekommen sie in ianseo als Bundesland (EnCountry2) eingetragen. Der Mannschaftsname lässt sich im Backend über "Bearbeiten" ändern, "Vereine und Bundesländer in ianseo aktualisieren" zieht ihn nach ianseo nach.
- ÖM/ÖSTM-Nachweis: Anmeldungen zu ÖM/ÖSTM-Turnieren stehen erst auf der Startliste, wenn die Zahlung bestätigt UND der angegebene Nachweis (3 Turniere bzw. frühere ÖM/ÖSTM-Teilnahme) verifiziert ist. Verifizieren dürfen alle außer Kassier:innen (Anmeldeliste -> Nachweis bestätigen). Wird der Nachweis nachträglich geändert, muss er neu verifiziert werden. Anmeldungen, die schon vor dieser Funktion bestanden, gelten als verifiziert.
- Turnierorganisation: bis zu 3 Personen je Turnier (Turnier-Einstellungen -> Verantwortliche), gleiche Rechte wie die Organisationsleitung für die zugewiesenen Turniere, aber ohne neue Turniere anzulegen. Auf der öffentlichen Seite wird nur die Organisationsleitung genannt.
- Auswertung: gleiche Rechte wie die Organisationsleitung (Turniere anlegen und bearbeiten, Kassier:innen und Auswertung vergeben); zusätzlich bis zu 3 Personen je Turnier zuweisbar (Turnier-Einstellungen -> Verantwortliche). Auf der öffentlichen Seite wird nur der Inhaber eines Turniers genannt, zugewiesene Auswertung nie.

STAMMDATEN-CSV (Backend -> Stammdaten): Lizenznummer; Vorname; Nachname; Vereinsnummer; Vereinsname; Bundeslandkürzel; Bundeslandname
- Daraus entstehen Schützen- und Vereinsliste. Anmeldung: Lizenznummer wird geprüft (Name UND Verein; Groß-/Kleinschreibung, Akzente und Leerzeichen
  werden ignoriert). Optional (Einstellungen -> Funktionen): Name und Verein nach Eingabe der Lizenznummer automatisch ergänzen.
- Vereine werden in ianseo mit dem Namen aus der Vereinsliste (ohne automatisch ergänztes Bundesland-Kürzel) und der Vereinsnummer als Code angelegt.

LIZENZPFLICHT: Ist "Lizenzfreie Teilnahme möglich" nicht angehakt, wird eine Anmeldung nur angenommen, wenn die Lizenz anhand der Stammdaten (lokale Liste, SQL, API) einer Person zugeordnet werden kann; sonst erscheint "... kann keiner Lizenz zugeordnet werden, bitte wenden Sie sich an die Organisationsleitung." Gilt auch für Mannschaften; ausländische Schützen (falls zugelassen) sind ausgenommen; ohne eingerichtete Lizenzquelle wird nichts blockiert.
SCHRIFT: Fira Sans (SIL OFL 1.1), lokal in assets/ – keine externen Dienste, Lizenztext assets/fira-sans-LICENSE.txt.
ANMELDUNGEN: Export/Import je Turnier (CSV, gleiches Format). Lizenzfreie Teilnahme (LL1, LL2 …) je Turnier aktivierbar. Ausländische Schützen: Haken im Formular, Land (IOC-Code). Je Turnier abschaltbar (Turnier-Einstellungen -> Grunddaten -> "Ausländische Schützen zulassen", Standard: ein).
PAYPAL (optional): je Turnier "PayPal.Me-Name" und Startgeld – es wird nur ein Link angezeigt (keine Skripte, keine Cookies).
SPRACHE: DE | EN (Flaggen rechts oben, auch im Backend). Übersetzungen: lang_en.php (öffentliche Seite) und lang_admin_en.php (Backend). Protokolleinträge, CSV-Spaltenköpfe des Anmelde-Exports und Mails an die Organisation bleiben deutsch.
DATENSCHUTZ: datenschutz.php zeigt ausschließlich den im Backend eingetragenen Text (kein Standardtext; Einstellungen -> Impressum und Datenschutz), Cookie-Hinweis mit Akzeptieren/Ablehnen (Cookies für Sitzung und Sprache nur nach Zustimmung; ohne Zustimmung keine Cookies – Anmeldung zu Turnieren funktioniert weiter, Backend und Installation brauchen Cookies), Impressum und Datenschutz-Zusätze (Markdown, Text oder HTML). Bitte rechtlich prüfen lassen.
LIZENZHINWEIS im Footer: Text mit Link zur AGPLv3 (ohne Logo). Für das OSI-Logo die Datei von https://opensource.org/osi-logo-files herunterladen und als
  assets/osi-approved-license.svg (oder .png) ablegen; es erscheint dann im Footer (Hinweise zur Markennutzung: https://opensource.org/trademark-guidelines).
QUELLCODE (AGPL §13): Footer-Link "Quellcode" (source.php, ZIP ohne config.php/Uploads) oder eigener Link unter Einstellungen.
ANMELDUNG SCHLIESSEN: Organisationsleitung und Administrator können die Anmeldung für das ganze Turnier und je Durchgang schließen/öffnen (Turnierliste und Seite "Anmeldungen");
  je Durchgang zusätzlich ein eigener, früherer Anmeldeschluss. Der Anmeldeschluss des Turniers schließt die Anmeldung automatisch (bis einschließlich 23:59 Uhr dieses Tages).
STAMMDATEN BEARBEITEN: Backend -> Stammdaten -> Lizenznummer anklicken = Schützen ändern oder löschen; "+ Schützen hinzufügen" legt einzelne Schützen an.
LIZENZ BEI DER INSTALLATION: Der Installationsassistent verlangt die ausdrückliche Zustimmung zur GNU AGPLv3 (Zeitpunkt wird gespeichert).
EXTERNE LIZENZPRÜFUNG (API, optional): Backend -> Einstellungen -> "Externe Lizenzprüfung (API)": Basis-URL, Client-ID und -Geheimnis (OAuth2 client_credentials, z. B.
  Archery Austria "API-Zugänge für Anwendungen"), Pfad, Parametername und Feldnamen der Antwort. Der Test zeigt die Rohantwort. Wirkt in der Anmeldung und im Autofill (lookup.php).
  Limits (5/s, 100/min) werden eingehalten, Antworten 24 h zwischengespeichert, das Geheimnis liegt verschlüsselt in der Datenbank.
SCHUTZ DER ZUGANGSDATEN: (1) Der Installer legt die Konfiguration bevorzugt EINE EBENE ÜBER dem Plattform-Ordner ab (anmeldung-config-xxxx.php, Rechte 0640). Bestehende config.php: Datei dorthin verschieben.
  (2) Die mitgelieferte .htaccess sperrt config.php, lib.php u. a. für den Abruf per Browser. (3) Eigenen Datenbank-Benutzer mit minimalen Rechten nur für diese Datenbank verwenden.
  (4) HTTPS erzwingen. (5) diag.php zeigt unter "Abruf von außen", ob die Dateien lesbar wären – danach diag.php löschen.
GESCHLECHT IM ABGLEICH: Die Stammdaten-CSV kann optional die Spalte "Geschlecht" (M/W, männlich/weiblich) enthalten; auch API (Feld "Geschlecht") und SQL-Datenbank (Spalte) liefern es.
  Bei der Anmeldung wird das Geschlecht gegen die Lizenz geprüft (Abweichung = Fehlermeldung), beim Autofill wird es übernommen.
EXTERNE SQL-DATENBANK (optional, nur Lesen): Backend -> Einstellungen -> "Externe SQL-Datenbank": Typ (MySQL/MariaDB, PostgreSQL, SQL Server), Server, Datenbank, Benutzer, Passwort, Tabelle/View und Spalten
  (Lizenznummer, Vor-/Nachname, Verein, Geschlecht, gültig). Reihenfolge der Quellen: lokale Stammdaten -> SQL -> API. Nur ein SELECT mit gebundenem Parameter; Bezeichner werden geprüft. Eigenen Lese-Benutzer verwenden!
PROTOKOLL: Backend -> Protokoll: Anmeldungen, Zahlungen, Änderungen, Verschiebungen, Löschungen, Importe, ianseo-Übertragungen, Öffnen/Schließen (mit Zeit und Benutzer). Filter, CSV-Export, automatische Löschung nach 24 Monaten.
  Sichtbar: Administrator (alles), Organisationsleitung, Auswertung und Kassier:in (nur eigene bzw. freigegebene Turniere).
E-MAIL-TEXTE JE TURNIER: Turnier-Einstellungen -> "E-Mail-Texte": eigener Betreff und Text (Deutsch/Englisch) für die Eingangsbestätigung und die Startplatz-Bestätigung, mit Platzhaltern wie {vorname}, {turnier}, {verwendungszweck}, {paypal}. Leer = Standardtext. Testmail-Knopf vorhanden.
ANMELDESTART: Turnier-Einstellungen -> "Anmeldestart": Anmeldung erst ab diesem Tag möglich; optional "Zum Anmeldestart automatisch auf Anmeldung offen schalten" (einmalig, ein späteres manuelles Schließen bleibt bestehen). Platzhalter {nenngeld} und {anmeldestart} in E-Mails (Groß-/Kleinschreibung egal).
STATISTIK, FILTER, RUNDMAIL (Backend): Turnierliste -> "Statistik": je Turnier Anzahl Anmeldungen bezahlt/nicht bezahlt, Starter/Warteliste, je Durchgang, je Bogenklasse, je Altersklasse sowie Bogenklasse x Altersklasse (Matrix und Detailliste mit bezahlt/offen);
  filterbar nach Durchgang und Zahlung, Export als CSV. Seite "Anmeldungen": Suche (Name, Verein, Lizenz, E-Mail, Referenz; Groß-/Kleinschreibung, Akzente egal) und Filter nach Durchgang, Bogenklasse, Altersklasse, Zahlung und Status; der CSV-Export gilt für die Filterauswahl.
  Rundmail (Administrator, Organisationsleitung, freigegebene Kassier:in): Empfänger über dieselben Filter wählen (alle, je Durchgang, je Bogen-/Altersklasse, bezahlt, nicht bezahlt), Einzelne abwählen, Text mit Platzhaltern ({vorname}, {turnier}, {verwendungszweck} ...), optional englische Fassung,
  Testmail an sich selbst, Kopie an sich selbst. Antworten gehen an die E-Mail-Adresse des Absenders (Mein Konto). Jede Rundmail steht im Protokoll. Voraussetzung: Mailserver ist unter Einstellungen aktiviert. Höchstens 500 Anmeldungen pro Versand.

=== ENGLISH =====================================================================================================

INSTALLATION (graphical wizard)
1. Copy the folder to the web server (PHP 8.1+, MySQL/MariaDB holding the ianseo database). The "uploads" folder must be writable.
2. Open install.php in the browser: system check -> database connection (tested, config.php is written automatically) -> create administrator -> done.
   Then delete install.php (button in the wizard).
3. Back office (admin.php) -> Settings: mail server, legal notice, privacy, logo. -> Master data (CSV) -> create a tournament.

UPDATE
- Replace all files EXCEPT config.php and uploads/. Then open admin.php once: new tables/columns are created automatically.
- The mail server is now managed in the back office under Settings (passwords encrypted). An old mail configuration in config.php keeps working until settings are saved.

ROLES
- Administrator: everything. Organiser: create registrations, edit/delete OWN tournaments, release treasurers, treasurer rights for own tournaments.
- Treasurer: only released tournaments – mark paid, reset, edit, move, delete registrations.
- Club changes / master-data changes: registrations list -> "Schützenabgleich (Lizenzen)" flags registrations whose club differs from the licence list ("Verein weicht ab"). Use "Verein übernehmen" per row or "Abweichende Vereine übernehmen (n)" at the top - each after confirmation; archers already in ianseo are updated as well (club and state). Tournament settings -> Vereine -> "Vereine und Bundesländer in ianseo aktualisieren": pushes club-list name changes to ianseo and reassigns all transferred archers.
- ianseo transfer: when an archer is transferred, team final (EnTeamFEvent) and mixed team (EnTeamMixEvent) are set to "yes". The club's federal state (code and long name from the club list) is created as its own entry in ianseo (Countries) and assigned to the archer as second affiliation (EnCountry2); the club stays in EnCountry. Archers transferred earlier get the state at the next edit of the entry; their team flags are not changed.
- Tournament type (tournament settings -> basic data -> type): "normal tournament", "Austrian championship (ÖM/ÖSTM)" and "team tournament". A team tournament accepts ONLY team registrations, all other types ONLY individual registrations (no switch any more). The type can only be changed while there are no registrations of the other kind; CSV import is blocked for team tournaments, the CSV export has a "Mannschaft" (team) column. Old tournaments with the former checkbox are converted to team tournaments automatically (ÖM/ÖSTM tournaments with the old checkbox stay ÖM/ÖSTM and lose team registration). Team registration: team name, session, contact e-mail and exactly 3 archers (licence number required, licence check as for individual registration: name, club and gender against athlete list/SQL/API, optional auto-fill after entering the licence number, no foreign/no-licence option) (licence number required, checked against the athlete list, no foreigners / no-licence option). Each archer is a normal registration (own payment reference, own payment); at Austrian championships team archers need no evidence. When transferred to ianseo the team gets a running number per tournament (code M01, M02, ..., name "1 - team name"); all 3 archers get it as federal state (EnCountry2) in ianseo. The team name can be changed in the back office via "Bearbeiten"; "Vereine und Bundesländer in ianseo aktualisieren" pushes it to ianseo.
- Austrian Championships qualification: registrations for ÖM/ÖSTM tournaments only reach the starting list once payment is confirmed AND the stated qualification (3 tournaments or previous participation) is verified. Everyone except treasurers can verify it (registrations list -> Nachweis bestätigen). If the qualification is edited later it must be verified again. Registrations that existed before this feature count as verified.
- Tournament organisation ("Turnierorganisation"): up to 3 people per tournament (tournament settings -> responsible persons), same rights as the organiser for the assigned tournaments, but cannot create tournaments. Public pages only name the organiser ("Organisationsleitung").
- Evaluation ("Auswertung"): same rights as the organiser (create and edit tournaments, assign treasurers and evaluation); additionally up to 3 people can be assigned per tournament (tournament settings -> responsible persons). Public pages only name the owner of a tournament, never assigned evaluators.

MASTER DATA CSV: licence number; first name; last name; club number; club name; state code; state name. Registration checks licence number, name AND club
(case, accents and spaces are ignored). Optional auto-fill of name and club after entering the licence number (Settings -> Features).
LICENCE REQUIRED: unless "Lizenzfreie Teilnahme möglich" is ticked, a registration is only accepted if the licence can be matched to a person in the master data (local list, SQL, API); otherwise the message "... cannot be matched to a licence, please contact the organiser" is shown. Applies to teams too; foreign archers (if allowed) are exempt; nothing is blocked if no licence source is set up.
FONT: Fira Sans (SIL OFL 1.1), self-hosted in assets/ – no external services, licence text assets/fira-sans-LICENSE.txt.
Registrations: export/import per tournament (CSV). Licence-free participation (LL1, LL2 …) per tournament. Foreign archers: tick-box, country (IOC code). Can be switched off per tournament (tournament settings -> basic data, default: on).
PayPal (optional): per tournament "PayPal.Me name" and entry fee – a plain link only (no scripts, no cookies).
LANGUAGE: DE | EN (flags top right, also in the back office). Translations: lang_en.php (public site) and lang_admin_en.php (back office). Log entry details, CSV column headers of the registration export and mails to the organiser stay German.
PRIVACY: datenschutz.php shows only the text entered in the back office (no default text; Settings -> Legal notice and privacy), cookie notice with Accept/Decline (session and language cookies only after consent; without consent no cookies – tournament registration keeps working, back office and installer need cookies), legal notice and privacy additions (Markdown, plain text or HTML). Please have it reviewed legally.
LICENCE NOTICE in the footer: text with link to the AGPLv3 (no logo). For the OSI logo download the file from https://opensource.org/osi-logo-files and save it as
  assets/osi-approved-license.svg (or .png); it then appears in the footer (trademark guidelines: https://opensource.org/trademark-guidelines).
SOURCE CODE (AGPL §13): footer link "Source code" (source.php, ZIP without config.php/uploads) or your own link under Settings.
CLOSING REGISTRATION: Organisers and administrators can close/open registration for the whole tournament and per session (tournament list and "Registrations" page);
  each session can also have its own, earlier deadline. The tournament deadline closes registration automatically (up to and including 23:59 on that day).
EDITING MASTER DATA: Back office -> Master data -> click the licence number = edit or delete an archer; "+ Add archer" creates single archers.
LICENCE DURING INSTALLATION: The installation wizard requires explicit agreement to the GNU AGPLv3 (the time is stored).
EXTERNAL LICENCE CHECK (API, optional): Back office -> Settings -> "External licence check (API)": base URL, client ID and secret (OAuth2 client_credentials, e.g. Archery Austria
  "API access for applications"), path, parameter name and response field names. The test shows the raw response. Used in registration and autofill (lookup.php).
  Limits (5/s, 100/min) are respected, responses cached for 24 h, the secret is stored encrypted in the database.
PROTECTING CREDENTIALS: (1) The installer stores the configuration preferably ONE LEVEL ABOVE the platform folder (anmeldung-config-xxxx.php, permissions 0640). Existing config.php: move the file there.
  (2) The supplied .htaccess blocks browser access to config.php, lib.php etc. (3) Use a dedicated database user with minimal privileges for this database only.
  (4) Enforce HTTPS. (5) diag.php shows under "Request from outside" whether the files would be readable – delete diag.php afterwards.
GENDER IN THE CHECK: The master data CSV may optionally contain a "Gender" column (M/W, male/female); the API (field "Gender") and the SQL database (column) can supply it too.
  Registration checks the gender against the licence (mismatch = error message); autofill takes it over.
EXTERNAL SQL DATABASE (optional, read only): Back office -> Settings -> "External SQL database": type (MySQL/MariaDB, PostgreSQL, SQL Server), server, database, user, password, table/view and columns
  (licence number, first/last name, club, gender, valid). Source order: local master data -> SQL -> API. A single SELECT with a bound parameter; identifiers are validated. Use a dedicated read-only user!
LOG: Back office -> Log: registrations, payments, changes, moves, deletions, imports, ianseo transfers, opening/closing (with time and user). Filters, CSV export, automatic deletion after 24 months.
  Visible: administrator (all), organiser and treasurer (own or released tournaments only).
E-MAIL TEXTS PER TOURNAMENT: Tournament settings -> "E-mail texts": own subject and text (German/English) for the registration confirmation and the starting-place confirmation, with placeholders such as {vorname}, {turnier}, {verwendungszweck}, {paypal}. Empty = default text. A test-mail button is provided.
REGISTRATION START: tournament settings -> "Anmeldestart": registration is only possible from that day; optionally "Zum Anmeldestart automatisch auf Anmeldung offen schalten" (once, a later manual close stays). Placeholders {nenngeld} (entry fee) and {anmeldestart} in e-mails (case-insensitive).
STATISTICS, FILTER, BULK MAIL (back office): tournament list -> "Statistik": per tournament number of registrations paid/unpaid, starters/waiting list, per session, per division, per age class and division x age class (matrix and detail list with paid/open);
  filterable by session and payment, CSV export. "Registrations" page: search (name, club, licence, e-mail, reference; case and accents ignored) and filters for session, division, age class, payment and status; the CSV export follows the filter.
  Bulk mail (administrator, organiser, released treasurer): choose recipients with the same filters (all, per session, per division/age class, paid, unpaid), untick single people, text with placeholders ({vorname}, {turnier}, {verwendungszweck} ...), optional English version,
  test mail to yourself, copy to yourself. Replies go to the sender's e-mail address (My account). Every bulk mail is logged. Requires the mail server to be enabled under Settings. At most 500 registrations per send.
