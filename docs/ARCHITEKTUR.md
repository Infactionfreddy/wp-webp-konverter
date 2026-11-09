# Architektur

[← Zurück zur README](../README.md)

## Überblick

Das Plugin besteht aus einer Hauptdatei und drei Klassen-Dateien sowie einem Browser-Teil für Videos. Annahme: Die Hauptklasse `Royals_WebP_Converter` (in `royals-webp-converter.php`) bindet die Teilklassen ein; die Uploads-Klasse bekommt sie im Konstruktor übergeben.

| Komponente | Datei | Aufgabe |
|---|---|---|
| Konverter, Admin-Seite, CLI | `royals-webp-converter.php` | Einstellungen, Bestandsumstellung, URL-Ersetzung, Admin-Seite, WP-CLI |
| Uploads | `includes/class-royals-webp-uploads.php` | Umwandlung neuer Uploads, Bildgrößen, Feld „Bildgrößen“, fehlende Größen |
| Duplikate | `includes/class-royals-webp-duplicates.php` | Erkennung, Zusammenführen, Alias-Verwaltung, Rückgängig |
| Videos (PHP) | `includes/class-royals-webp-videos.php` | Annahme von Chunks, Anhänge, Fassungen, Standbild, Bestand |
| Videos (Browser) | `assets/video.js`, `assets/video.css` | Transcoding mit Mediabunny, Plupload-Anbindung, Auswahlfenster |
| Bibliothek | `assets/vendor/mediabunny/` | Mediabunny (MPL-2.0) |

## Datenfluss: Bild-Upload

```mermaid
flowchart TD
  A[Upload: Mediathek / REST / sideload] --> B[Filter wp_handle_upload, Priorität 5]
  B --> C{JPEG, PNG oder unbewegtes GIF im Upload-Ordner?}
  C -- nein --> Z[Datei unverändert]
  C -- ja --> D{Filter royals_webp_convert_upload}
  D -- false --> Z
  D -- true --> E[Original beiseite legen]
  E --> F[Palette zu Truecolor, EXIF-Drehung, max. 2560 px, WebP speichern]
  F --> G{WebP gültig?}
  G -- nein --> H[Ausgangsdatei zurückbenennen]
  G -- ja --> I[Original löschen, Metadaten merken]
  I --> J[WordPress erzeugt Größen als WebP]
```

## Datenfluss: Video-Upload

```mermaid
sequenceDiagram
  participant B as Browser (video.js)
  participant P as Plupload
  participant S as Server (PHP)
  B->>P: Video abfangen (Filter max_file_size ersetzt)
  B->>B: Mediabunny: Transcoding zu MP4 (H.264/AAC)
  B->>P: MP4 wieder einreihen
  alt MP4 über Upload-Limit
    P->>S: Stücke an async-upload.php (maybe_chunk)
    S->>S: Zusammensetzen in uploads/royals-webp-tmp/
    S->>S: media_handle_sideload()
  else darunter
    P->>S: normaler Upload
  end
  B->>S: royals_webp_video_attach (Standbild, Werte)
```

## Speicher und Metadaten

- Optionen und Postmeta siehe [KONFIGURATION.md](KONFIGURATION.md).
- Sicherungen unter `uploads/royals-webp-backup/` (Umstellung, `duplikate/`, `videos/`).
- Duplikate: Kopie wird zum unsichtbaren Alias (`_royals_alias_of`), das Original führt `_royals_aliases`; Änderungen werden in `_royals_merge_log` protokolliert.

## Rechte

Alle Seiten und Ajax-Aktionen prüfen `royals_webp_capability` (Standard `manage_options`) mit Nonce. Ausnahme: Verkleinern beim Upload und `royals_webp_video_attach` für Nutzer mit `upload_files`, die den Anhang bearbeiten dürfen.

## Integrationen

- Theme Royals Light: `royals_webp_video_sources()`, `royals_webp_video_extras()`.
- Plugin Royals Medien-Ordner: Klasse `RMF_Folders`.
- Royals Gruppen & Rechte: Filter `royals_webp_capability`.
- Yoast SEO: Tabelle wird bei URL-Ersetzungen mitgeführt.
