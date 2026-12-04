# Installation

[← Zurück zur README](../README.md)

## Voraussetzungen

- WordPress mit PHP; CI läuft mit PHP 8.2 (Mindestversion nicht im gesichteten Code angegeben).
- WebP-Unterstützung im Image-Editor (GD oder Imagick). Ohne sie wird beim Upload nicht umgewandelt.
- Schreibrechte im Upload-Ordner (Sicherungen und temporäre Dateien liegen dort).
- Für Videos: Browser mit WebCodecs (Chrome getestet). Der Server muss `.js` als JavaScript ausliefern.
- Optional: WP-CLI.

## Schritt für Schritt

1. Release-Zip `royals-webp-converter.zip` aus dem GitHub-Release laden (oder das Repo klonen).
2. Den **gesamten** Ordner `royals-webp-converter` inkl. `assets/` und `includes/` nach `wp-content/plugins/` legen.
3. Im Backend unter *Plugins* aktivieren.
4. Unter *Medien › WebP-Konverter* Qualität und Videoeinstellungen prüfen.
5. Optional: Bestand umstellen (Seite oder `wp royals-webp convert`).

## Update

- Über den Update-Kanal (mu-Plugin `royals-updater` aus dem Repo `royals-light`), der Releases aus diesem Repo bezieht, oder manuell durch Hochladen des kompletten Plugin-Ordners.
- Für 1.2.0 ist laut README keine Datenänderung nötig.

## Deinstallation

1. Vor dem Deaktivieren umgestellte Bilder und Videos ggf. wiederherstellen (Seite oder `wp royals-webp restore`, `wp royals-webp videos --restore=<id>`), da Originale sonst nur in der Sicherung liegen.
2. Duplikat-Zusammenführungen bei Bedarf zurücknehmen (`wp royals-webp dupes undo --all`).
3. Plugin deaktivieren und löschen.
4. Annahme: Optionen, Postmeta und Sicherungsordner (`uploads/royals-webp-backup/`, `uploads/royals-webp-tmp/`) bleiben bestehen und müssen bei Bedarf manuell entfernt werden; eine `uninstall.php` gibt es im Repo nicht.
