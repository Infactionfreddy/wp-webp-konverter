# Royals WebP-Konverter

WordPress-Plugin für potsdamroyals.de: Es wandelt Bilder beim Upload und im Bestand nach WebP um, verkleinert Videos im Browser zu MP4 und findet und führt doppelte Mediendateien zusammen.

![PHP](https://img.shields.io/badge/PHP-8.2-777BB4?logo=php&logoColor=white)
![WordPress](https://img.shields.io/badge/WordPress-Plugin-21759B?logo=wordpress&logoColor=white)
![Lizenz Mediabunny](https://img.shields.io/badge/Mediabunny-MPL--2.0-blue)

> Eigenes Plugin ohne externe Aufrufe. Die einzige Fremdbibliothek ist Mediabunny (MPL-2.0, lokal unter `assets/vendor/mediabunny/`) für die Videoverarbeitung im Browser. Bedien-Doku für das Team: `PRO Wordpress/Doku/Handbuch/Medien-WebP-Duplikate-Suche.md` (liegt nicht in diesem Repo).

## Features

- **Neue Uploads** (Mediathek, Block-Editor/REST, `media_handle_sideload`): JPEG, PNG und unbewegte GIFs werden direkt nach dem Hochladen zu WebP (Qualität aus den Einstellungen, Standard 90; EXIF-Drehung; lange Kante max. 2560 px; IPTC/EXIF-Titel, Bildunterschrift, Fotograf und Copyright bleiben erhalten). Bewegte GIFs und SVG bleiben unverändert.
- **Videos** (ab 1.2.0): Der Browser verkleinert Videos beim Upload zu MP4 (H.264 + AAC), da der Hoster kein ffmpeg hat. Auswahl je Video (Auflösung, Qualität, Ton) mit Größenschätzung, Upload in Stücken bis 1 GB, zusätzliche Fassungen (Handy, AV1), Standbild als Beitragsbild, Verkleinern und Wiederherstellen im Bestand.
- **Bildgrößen:** Alle Größen als WebP mit Qualität 90, deutsche Bezeichnungen im Medien-Dialog und Bild-Block, Feld „Bildgrößen“ in den Dateidetails.
- **Bestand** (Medien › WebP-Konverter): Umstellung auf WebP mit URL-Ersetzung in Inhalten, Postmeta, Optionen, Termmeta und Yoast-Tabelle; Originale werden gesichert und sind wiederherstellbar; fehlende Größen nachziehen.
- **Duplikate** (Medien › Duplikate): Erkennung identischer Dateien (MD5) und gleicher Motive, Zusammenführen mit Alias-Mechanismus und exakt zurücknehmbarem Protokoll.
- **WP-CLI:** Befehle `wp royals-webp ...` für Analyse, Umstellung, Größen, Videos, Yoast-Reparatur und Duplikate.
- Clientseitige Medienverarbeitung von WordPress 7.1 ist abgeschaltet, damit alle Uploads einheitlich über den Server laufen.

## Tech-Stack

- PHP (CI mit 8.2), WordPress-Plugin-API, GD/Image-Editor von WordPress
- JavaScript im Browser (`assets/video.js`) mit [Mediabunny](assets/vendor/mediabunny/) für Video-Transcoding
- GitHub Actions: PHP-Syntaxprüfung, WordPress Coding Standards (Sicherheitsregeln), Release-Paket

## Schnellstart

**Voraussetzungen**

- WordPress mit PHP-Unterstützung für WebP (GD oder Imagick mit WebP; ohne WebP-Unterstützung wird nicht umgewandelt)
- Für Videos: moderner Browser mit WebCodecs (Chrome getestet; Firefox mit Einschränkungen)

**Installation**

1. Den Plugin-Ordner `royals-webp-converter` komplett (inkl. `assets/`) nach `wp-content/plugins/` legen oder das Release-Zip `royals-webp-converter.zip` verwenden.
2. Plugin im WordPress-Backend aktivieren.
3. Unter *Medien › WebP-Konverter* Einstellungen prüfen.

**Start:** Es ist kein eigener Prozess nötig; das Plugin arbeitet nach der Aktivierung bei jedem Upload automatisch.

## Konfiguration

Das Plugin nutzt keine Umgebungsvariablen. Einstellungen liegen in WordPress-Optionen und werden im Backend gepflegt:

| Option | Inhalt |
|---|---|
| `royals_webp_settings` | `quality`, `only_smaller`, `batch` |
| `royals_webp_video` | `max_res`, `quality`, `audio`, `auto` |
| `royals_webp_log` | Protokoll der Umstellungen |
| `royals_webp_dupes` / `royals_webp_dupes_ignore` | Duplikat-Gruppen / „kein Duplikat“ |
| `royals_webp_version` | installierte Version |

Filter: `royals_webp_capability`, `royals_webp_convert_upload`. Details: [docs/KONFIGURATION.md](docs/KONFIGURATION.md).

## Projektstruktur

```
.github/
  phpcs-grenze.txt          # erlaubte Anzahl an PHPCS-Funden
  workflows/pruefen.yml     # PHP-Lint + WPCS-Sicherheitsregeln
  workflows/release.yml     # Release-Zip bei Tag
assets/
  video.js, video.css       # Video-Verkleinerung im Browser
  vendor/mediabunny/        # Mediabunny (MPL-2.0)
includes/
  class-royals-webp-uploads.php     # Upload, Größen, Dateidetails
  class-royals-webp-duplicates.php  # Duplikate
  class-royals-webp-videos.php      # Videos
royals-webp-converter.php   # Konverter, Admin-Seite, CLI
```

## Dokumentation

- [Architektur](docs/ARCHITEKTUR.md)
- [Installation](docs/INSTALLATION.md)
- [Konfiguration](docs/KONFIGURATION.md)
- [Entwicklung](docs/ENTWICKLUNG.md)
- [API](docs/API.md)

## Änderungen

### 1.2.0 (09.10.2026)

- Videos: Verkleinern im Browser beim Upload und im Bestand, Auswahl je Video (Countdown), Upload in Stücken bis 1 GB, Standbild, Abschnitt „Videos“, Feld „Video“, Wiederherstellen, WP-CLI `videos`. Tests: `_testserver/tests/royals-webp/run.sh` (88 + 27 + 19 Prüfungen) und Browser-Tests in Chrome (liegen nicht in diesem Repo).
- Grenzen: Block-Editor (REST) und WP-CLI laden Videos unverändert hoch. Firefox kann keinen AAC-Ton erzeugen (Videos mit AAC-Ton gehen, der Ton wird kopiert); HEVC nur, wo der Browser es dekodiert.
- Livegang: ganzen Plugin-Ordner hochladen (inkl. `assets/`); keine Datenänderung nötig. Der Server liefert `.js` als JavaScript aus (die Bibliothek heißt deshalb `mediabunny.min.js`, nicht `.mjs`).

### 1.1.0 (07.10.2026)

- Upload-Umwandlung des Originals, Qualität 90, 2560 px, EXIF-Drehung, statische GIFs; Größenliste und Feld „Bildgrößen“.
- Bestand: unbewegte GIFs umstellbar, „Fehlende Größen nachziehen“.
- Neue Seite *Duplikate*.
- Yoast-Tabelle wird bei jeder Ersetzung mitgeführt; einmalige Reparatur alter Vorschaubilder beim Update.
- `unserialize` nur noch mit `allowed_classes => ['stdClass']`.
- Behoben: GD speicherte 8-Bit-Bilder (Palette) als leere WebP-Datei; jede erzeugte Datei wird jetzt geprüft.

## Repo und Verweise

Privates Repo: https://github.com/Infactionfreddy/royals-webp-converter. Tag je Version: `royals-webp-converter-<version>`; Tags setzt nur Freddy. Ein Tag baut über `release.yml` ein Release mit `<slug>.zip` (Update-Kanal, mu-Plugin `royals-updater` im Repo `royals-light`). Das Theme Royals Light ruft `royals_webp_video_sources()` und `royals_webp_video_extras()` für Hero-Videos auf. Das Plugin nutzt die Klasse `RMF_Folders` aus Royals Medien-Ordner (`royals-media-folders`); Rechte kommen über den Filter `royals_webp_capability` aus Royals Gruppen & Rechte. Theme und gebundene Plugins: https://github.com/Infactionfreddy/royals-light.
