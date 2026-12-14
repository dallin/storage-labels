# Storage labels

Prints 5" x 3" labels (for 3x5 clear sleeves), 4 per landscape letter sheet, from the Hitchcock family "Storage Inventory" Notion database.

Each label has the crest graphic, the tote number (Notion `ID` unique ID, zero-padded to 3), a QR code to the tote's Notion page, a one-line title (the database's title column), and the contents list (the tote page's body, one line per bullet).

## Setup

1. Copy `.env.example` to `.env` and paste the Notion integration secret as `NOTION_TOKEN`.
2. In Notion, share the Storage Inventory database with that integration (⋯ → Connections).
3. Put the label graphic in this folder as `graphic.png`.
4. `herd link storage-labels` and open http://storage-labels.test (or `php -S localhost:8080`).

## How it works

- `index.php` shows the last saved copy (`cache.json`) instantly, then fetches `?data=1` in the background. That call queries the database and only re-reads the bodies of totes edited since the last save, 3 at a time.
- Search filters by title and contents; numbers or ranges like `12, 15-18` jump straight to those totes. Enter selects everything shown.
- Settings (which properties feed the label, zero padding) are at the top of `index.php`.

## Printing

Landscape, Letter, scale 100%, headers and footers off. Cut on the dashed lines.

## Running on the home server

A Docker image is built on every push to `main` and published as `ghcr.io/dallin/storage-labels` (amd64 and arm64). `docker-compose.yml` runs it on port 8095: set `NOTION_TOKEN` in the stack's environment, and the cache lives in the `storage-labels-data` volume (`CACHE_DIR=/data`). Nothing secret is baked into the image.
