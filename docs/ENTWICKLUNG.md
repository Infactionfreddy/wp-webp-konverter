# Entwicklung

[← Zurück zur README](../README.md)

## Lokale Umgebung

1. Eine lokale WordPress-Installation mit PHP (empfohlen 8.2, wie in der CI) und WebP-fähigem GD/Imagick bereitstellen.
2. Das Repo nach `wp-content/plugins/royals-webp-converter` klonen oder verlinken.
3. Plugin aktivieren. Für Videotests einen Chromium-Browser nutzen.
4. Annahme: Das Plugin `royals-media-folders` ist optional für die Ordnerablage.

## Code-Struktur

- `royals-webp-converter.php`: Klasse `Royals_WebP_Converter`, Admin-Seite, CLI, Einstellungen.
- `includes/class-royals-webp-uploads.php`: Klasse `Royals_WebP_Uploads` (Upload-Umwandlung, Größen, Dateidetails).
- `includes/class-royals-webp-duplicates.php`: Duplikate.
- `includes/class-royals-webp-videos.php` + `assets/video.js`/`video.css`: Videos.
- `assets/vendor/mediabunny/`: Fremdbibliothek, nicht anpassen (Version in `VERSION.txt`).

## Tests

- Im Repo sind keine Tests enthalten.
- Laut README existieren externe Tests: `_testserver/tests/royals-webp/run.sh` sowie Browser-Tests in Chrome.
- Die CI (`pruefen.yml`) führt bei jedem Push und Pull-Request aus: `php -l` für alle PHP-Dateien und PHPCS mit WordPress-Sicherheitsregeln (Escaping, Nonces, Eingabebereinigung, SafeRedirect, vorbereitetes SQL).

## Coding-Standards

- WordPress Coding Standards; die Sicherheitsregeln werden gegen eine Obergrenze in `.github/phpcs-grenze.txt` geprüft. Mehr Funde als die Grenze lassen die CI fehlschlagen; nach dem Beheben die Grenze senken.
- Lokal prüfen: `phpcs --standard=WordPress --sniffs=WordPress.Security.EscapeOutput,WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput,WordPress.Security.SafeRedirect,WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders --extensions=php .`
- `unserialize` nur mit `allowed_classes => ['stdClass']`.
- Neue Dateien nur nach Prüfung auf GD-Eigenheiten schreiben (Palette-Bilder, leere WebP-Dateien).

## Release-Ablauf

1. Version im Plugin-Kopf von `royals-webp-converter.php` erhöhen (`Version:`; sollte eine `Update URI:` auf dieses Repo enthalten).
2. Änderungen in der README dokumentieren.
3. Tag `royals-webp-converter-<version>` setzen (nur Freddy).
4. `release.yml` prüft, dass die Version im Plugin-Kopf zum Tag passt, baut `royals-webp-converter.zip` (ohne `.github/` und `.gitignore`) und legt ein GitHub-Release an.
5. Das mu-Plugin `royals-updater` (Repo `royals-light`) verteilt das Release.
