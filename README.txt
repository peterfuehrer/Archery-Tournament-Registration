Anpassungspaket für Turnier-Anmeldeplattform (ianseo)
======================================================

Enthaltene Dateien:
- lookup.php : Angepasste Meldungen für Lizenzabgleich (Stammdaten / SQL / API)
- admin.php  : Altersklassen-Prüfung beim Speichern, Feld 'allowed_class' in Stammdaten, Schützenabgleich bei aktiver SQL/API
- lib.php    : Schema-Erweiterung (reg_athletes.allowed_class), athlete_class_error(), athlete_find(), athlete_check(), event_orga_recipients()

Installation:
1. Backup der bestehenden PHP-Dateien anlegen.
2. lookup.php, admin.php und lib.php in das Installationsverzeichnis kopieren.
3. Beim ersten Aufruf führt ensure_schema() die Spaltenerweiterung automatisch aus.
