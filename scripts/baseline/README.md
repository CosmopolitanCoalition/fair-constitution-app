# Map baseline and node archive tools

Made 2026-12-15 on the owner's order. A map baseline is the community map system with no people: jurisdictions and
their geometry, population rasters, adjacency, district maps and districts, Type B panels, the apportionment
results, the constitutional settings rows, and the empty legislature, executive, judiciary and bootstrap board
of each place. A fresh node loads it and has every place ready.

| File | Job |
|---|---|
| `spec.json` | The ruling for each of the 151 tables that held data on the demo box: keep all rows, keep some rows (with the filter), or leave out, with the reason and the columns that are reset. Made by reading the code that writes each table. |
| `gen_export.py` | Writes `baseline_spec.tsv` from `spec.json` and the column list `cols.tsv`. |
| `gen_sample_spec.py` | Writes the same list for one country only, to try the USB stick or a copy between boxes with small files. |
| `baseline_spec.tsv` | Load order, table, columns, and the SELECT that exports the kept rows with the resets applied. |
| `export_baseline.sh` | Runs on the node. One unit per table, from one database snapshot. Writes `NN_table.copy.zst` files and `MANIFEST.tsv` (rows, bytes, sha256). The source database is only read. |
| `load_baseline.sh` | Creates a second database, runs the same migrate a fresh install runs, loads the tables in foreign-key order, then checks row counts against the manifest and every foreign key. It refuses the live database as target. |
| `archive_snapshot.sh` | Full archive of a node to another box over SSH: one unit per table and per folder, checksums, a read-back check. Set `DEST`, `ARCHIVE_KEY`, `ARCHIVE_HOST`. |

All three programs are safe to run again: finished units are skipped. Streams derive from the host: a single
spinning disk gets one read stream.

## Folder and container names (W-0794)

Both programs take the folder and the container names from the environment. The defaults are the values of
2026-12-15.

| Setting | Default | Use |
|---|---|---|
| `B` (or `CGA_BASELINE_DIR`) | `$HOME/statecraft-baseline` | The baseline folder. `out/` holds the files, `load/` the load marks. |
| `OUT` | `$B/out` | The folder of the files and `MANIFEST.tsv`. |
| `L` | `$B/load` | The load marks (`<table>.loaded`, `<table>.indexed`). Load only. |
| `PG_CONTAINER` | `fc_postgres` | The database container. |
| `APP_CONTAINER` | `fc_app` | The app container. Load only. |
| `SRC_REPO` | `/srv/wos/app` | The folder whose commit the manifest names. Export only. |
| `CHECK_ONLY=1` | off | Load only: check every file against the manifest, then stop. |

The app reads the same folder from `CGA_BASELINE_DIR` (config `cga.baseline.dir`, default `storage/app/baseline`,
relative to the application folder). The application folder is the same folder on the host and in the app
container, so a relative path names the same files for both. The folder is kept out of git. For the app and the
host step, `CGA_BASELINE_DIR` must be one folder under `storage/app` (`storage/app/<name>`, the name in lower-case
letters, digits, `-` and `_`). Any other value gives `storage/app/baseline` in both, and the host step names the
value it did not take.

## The load checks every file first

`load_baseline.sh` checks the sha256 of every file of a table that is not loaded yet against `MANIFEST.tsv`
before it loads anything. A missing or changed file refuses the load with exit 5 and names the file. The load
ends with exit 0 when every table is loaded and the counts and keys check clean, and with exit 4 when not.
`tests/deploy/test_baseline_sha.sh` proves the refusal with docker stubbed.

## Node to node (W-0794)

A node that holds a baseline in `<CGA_BASELINE_DIR>/out` serves it to a trusted linked node:

- `GET /api/federation/baseline/list` gives the manifest text, `baseline_spec.tsv`, the manifest sha256 and the
  source commit, signed by the node.
- `GET /api/federation/baseline/file?name=&offset=&len=` gives one byte range of one file. The name must be a
  line of the manifest; anything else is refused. The page size is one sixty-fourth of the container memory
  limit, at most one eighth of the PHP memory limit, from 1 MB to 16 MB (`CGA_BASELINE_PAGE_BYTES` overrides).

The map data answer of a node (`RemoteRead` kind `map_data`) says whether it holds the files
(`baseline_files`, `manifest_sha256`, `commit`) and names the linked nodes it knows hold them (`serve_from`).

A fresh box fetches them. The node operator starts it on the map data section of the "What runs where" page,
or on the host: `docker compose exec app php artisan baseline:fetch <server_id>`. Only a trusted linked node is
fetched from. When the asked node names a holder this box is not linked to, nothing is fetched and the state
says to link to that node first. One file is one unit; within a file the fetch resumes from the size of the
partial file, so a stop costs one page. Each file is checked against the manifest sha256; a wrong file is
fetched again once, then the run fails and names the file. The finished files move into `out/`, the manifest
last. Stop always works: on the page, or `php artisan baseline:fetch --stop`.

The load is the fixed host action `baseline_load` of `scripts/ops/bundle_supervisor.py`. It runs
`load_baseline.sh` with `FRESH=1` on the baseline folder, ends the program when the operator stops the run, and
reports back. When the load ends well the map is accepted (manual mode, the same as a restore) and one audit
entry `baseline.loaded` names the manifest sha256.

A load that was stopped or failed starts again from the files already here and from its own marks, also after
its first tables hold rows: the "Go on with the load" button on the page, or
`php artisan baseline:fetch` with no node. A load left in `loading` (for example after the host step restarted)
is stopped first, then started again.

On a node whose baseline was exported to `$HOME/statecraft-baseline/out`, the files are served once that folder
is moved or copied to `<application folder>/storage/app/baseline/out`, or once the export runs with
`B=<application folder>/storage/app/baseline`.

## The published bundle (W-0779)

A box with no linked box downloads a published bundle instead.

1. On a box that holds the baseline in `out/`: `docker compose exec app php artisan baseline:publish`. It checks
   every file against the manifest, measures the bytes on disk and writes `BUNDLE.json` beside the files (the
   manifest sha256, the number of files, the measured bytes, the source commit).
2. Copy the whole `out/` folder to a web host that answers byte ranges (HTTP 206). The folder holds map tables
   only, no person data.
3. On the fresh box set `CGA_BASELINE_BUNDLE_URL=https://data.example.org/community` (https only). Set
   `CGA_BASELINE_BUNDLE_SHA256` to the manifest sha256 that `baseline:publish` printed, so a changed bundle is
   refused.

The download card of the first start (step S4.1) then shows the measured size, and "Download" starts the
download when no linked box holds the files. The command is `php artisan baseline:fetch` with no node. The
download runs in pages with a byte cursor, the same as a fetch from a linked node: a stop costs one page, each
file is checked against the manifest, and the spec must equal this repository's own. The load and the map
acceptance are the same as above.

## Any box offers the files, and a box gets them by itself (W-0779, W-0793)

The page Tools to add (`/node/bundles`) has the card "Map data and communities of Earth".

- **The offer.** The owner switches on "Other boxes may download these files". The box checks every file
  (`PublishBaselineJob`), writes `BUNDLE.json` and answers `GET /map-bundle/<file>` with no sign-in. Only the
  names of the manifest answer. nginx sends the bytes (`X-Accel-Redirect`, location `/_map_bundle/`), with byte
  ranges and a speed limit for each download (`CGA_BASELINE_PUBLIC_RATE_BYTES`). All downloads together stay
  under `CGA_BASELINE_PUBLIC_TOTAL_BYTES`; above it the answer is 429 with `Retry-After`.
- **The address.** The card holds the address of the bundle and its check number. A saved address wins over
  `CGA_BASELINE_BUNDLE_URL`.
- **The background download.** `CGA_MAP_DATA` in `.env` is written by the installer: `hold` gets missing files
  without a question, `leave_out` (a light install) waits until the owner asks. Every five minutes
  `MapFilesKeeper` looks for what is missing. It asks the linked trusted boxes, then the address, then the
  first boxes of this software (`cga.federation_bootstrap_urls`), then other public boxes. A box that is not
  trusted gives files only when its list has a sha256 this box trusts already. A source that fails waits ten
  minutes, then longer, up to one day. A download that stopped goes on from the bytes on disk, also from
  another box. A file that no longer matches the list is downloaded again alone.
- A stop by the owner holds until the owner asks again. During the first setup only the files arrive; the load
  starts after the setup, or when the owner asks.
