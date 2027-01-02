# Handbuch Turnier-Anmeldeplattform
RevStand 20270102-v10.3

## 1. Für Teilnehmer
1. Turnier in der Liste wählen und **Jetzt anmelden** öffnen.
2. Lizenznummer eingeben (Name und Verein werden ergänzt, wenn aktiviert). Ohne Lizenz oder aus dem Ausland den passenden Haken setzen, sofern angeboten.
3. Persönliche Daten, Verein, Durchgang, Bogen- und Altersklasse wählen. Rollstuhlfahrer:innen belegen 2 Plätze.
4. Bei ÖM/ÖSTM wird der Nachweis automatisch geprüft. Nur wenn das nicht gelingt, die fehlenden Turniere händisch eintragen.
5. Zustimmen und verbindlich anmelden.

Du stehst zuerst auf der **Warteliste**. Nach verbuchter Zahlung (bei ÖM/ÖSTM auch bestätigtem Nachweis) rückst du in die Starterliste, sofern Platz ist. „Lizenzprüfung offen“ heißt: Die Organisation muss deine Lizenz noch bestätigen.

Die Seite funktioniert auch am Handy und Tablet.

**Mehrfach starten:** Pro Turnier ist jede Bogen- und Altersklasse nur einmal möglich, auch in anderen Durchgängen. Für einen weiteren Start die Gästewertung (Altersklasse G) verwenden, sofern das Turnier sie anbietet. Jede Anmeldung ist einzeln zu bezahlen.

**Mannschaftsturnier:** Mannschaftsname, Durchgang, Kontakt-E-Mail und 3 Schützen mit Lizenz.

## 2. Rollen
| Rolle | Rechte |
|---|---|
| Administrator | alles, auch Benutzer, Stammdaten, Einstellungen |
| Organisationsleitung | eigene Turniere anlegen und verwalten |
| Turnierorganisation | zugewiesene Turniere verwalten (max. 3 Personen) |
| Auswertung | eigene und zugewiesene Turniere, kann Turniere anlegen |
| Kassier:in | Zahlungen, Bearbeiten, Löschen, Rundmail (max. 2 Personen) |

Anmelden unter `admin.php`; „Passwort vergessen“ sendet einen Link (1 Stunde gültig).

## 3. Turnier einrichten
1. Turnier samt Klassen und Durchgängen zuerst in ianseo anlegen.
2. **Turniere → Turnieranmeldung anlegen**, Art wählen (Normal, ÖM/ÖSTM, Mannschaft).
3. Unter **Einstellungen** des Turniers: Anmeldestart und -schluss, Sichtbarkeit, Ausschreibung, Logo, Verantwortliche (je Platz ein Dropdown, „–“ = unbesetzt), Zahlungsinfo, Nenngeld, PayPal.
4. Bis zu 10 Durchgänge aktivieren: Plätze (0 = unbegrenzt), Bogenklassen, eigener Schluss.
5. Optional eigene E-Mail-Texte mit Platzhaltern; Testmail senden.
6. **Speichern und mit ianseo abgleichen**.

## 4. Anmeldungen verwalten
- Suchen und filtern nach Durchgang, Klassen, Zahlung, Status.
- **Spalte Lizenz:** „geprüft“ ist bereit für die Übernahme. Bei anderen Hinweisen (z. B. „nicht in Schützenliste“) bleibt die Person trotz Zahlung auf der Warteliste:
  1. Daten prüfen; bei „Verein weicht ab“ gegebenenfalls **Verein übernehmen**.
  2. **Lizenz bestätigen**. Bei ÖM/ÖSTM wird ein automatisch gefundener Nachweis mitbestätigt (nur Auswertung/Administrator).
  3. Rückgängig: **bestätigt ✓ (zurücknehmen)**. Den Nachweis zurückzunehmen, um jemanden zurückzuhalten, ist nicht mehr nötig.
- **Als bezahlt markieren** rückt nach und überträgt Starter nach ianseo.
- **Nachweis bestätigen** (ÖM/ÖSTM, nur Auswertung und Administrator). **Nachweise automatisch prüfen** nach einem neuen Import.
- **Bearbeiten:** Teilnehmer erhalten bei Änderungen eine E-Mail.
- Durchgang wechseln oder löschen: nicht möglich bzw. nicht nach ianseo übertragbar, wenn dort schon Ergebnisse vorliegen.
- **Schützenabgleich** prüft alle Lizenzen; abweichende Vereine lassen sich übernehmen.
- CSV-Export und -Import (Import nur Einzelturniere, ohne E-Mails), Statistik, Rundmail (max. 500), Ergebnisliste (ODS), Protokoll.

## 5. Administration
- **Teilnahmen:** unter Stammdaten als CSV importieren (ÖM/ÖSTM-Nachweis).
- **Stammdaten:** CSV (feste Spaltenreihenfolge, Überschriften beliebig) mit Lizenznummer, Vorname, Nachname, Vereinsnummer, optional Geschlecht und Altersklassen. Vereine und Bundesländer kommen aus der eigenen Vereinsliste, Logos als ZIP.
- **Einstellungen:** Titel und Logo, Lizenzquelle (CSV, SQL, API), automatisches Ausfüllen, Foto-/Filmzustimmung, Impressum, Datenschutz, Mailserver, Quellcode-Link.
- **Benutzer:** anlegen, Rolle vergeben, löschen.

- **Datensicherung:** unter Einstellungen Backup herunterladen oder einspielen.

## 6. Hilfe bei Problemen
| Problem | Lösung |
|---|---|
| Keine E-Mails | Mailserver aktivieren, Testmail senden |
| Änderungen nach Upload nicht sichtbar | Diagnose → OPcache leeren |
| Starter fehlt in ianseo | Zahlung, Nachweis, Kapazität prüfen; abgleichen |
| „bereits angemeldet“ | gleiche Person, Bogen- und Altersklasse im Turnier; Klasse G nutzen |

## Danke
Besonderer Dank an **Helmut Pöll** für den fachlichen Input, die Überlegungen zu Usability und Optik und dafür, dass er während der Grundentwicklung Daten zur Verfügung gestellt hat. Ohne ihn wäre das System so nicht zustande gekommen.

## Neu in v10.3
- Die Turnierübersicht zeigt den ianseo-Turniercode.
- **Schützenabgleich:** Wer nicht mehr in der Liste steht (und nicht händisch bestätigt ist), wird aus ianseo entfernt, sofern noch keine Ergebnisse vorliegen.
- Starter ohne ianseo-Eintrag haben den Button **In ianseo übernehmen** (gleicht das ganze Turnier ab).
- Eigener Mailserver je Turnier: Turnier → Einstellungen → „Eigener Mailserver“, mit Testmail.
- Lizenz: MIT. Quellcode auf Anfrage.
