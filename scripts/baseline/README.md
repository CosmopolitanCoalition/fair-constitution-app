# Map baseline and node archive tools

Made 2026-12-15 on the owner's order. A map baseline is the community map system with no people: jurisdictions and
their geometry, population rasters, adjacency, district maps and districts, Type B panels, the apportionment
results, the constitutional settings rows, and the empty legislature, executive, judiciary and bootstrap board
of each place. A fresh node loads it and has every place ready.

| File | Job |
|---|---|
| `spec.json` | The ruling for each of the 151 tables that held data on the demo box: keep all rows, keep some rows (with the filter), or leave out, with the reason and the columns that are reset. Made by reading the code that writes each table. |
| `gen_export.py` | Writes `baseline_spec.tsv` from `spec.json` and the column list `cols.tsv`. |
| `baseline_spec.tsv` | Load order, table, columns, and the SELECT that exports the kept rows with the resets applied. |
| `export_baseline.sh` | Runs on the node. One unit per table, from one database snapshot. Writes `NN_table.copy.zst` files and `MANIFEST.tsv` (rows, bytes, sha256). The source database is only read. |
| `load_baseline.sh` | Creates a second database, runs the same migrate a fresh install runs, loads the tables in foreign-key order, then checks row counts against the manifest and every foreign key. It refuses the live database as target. |
| `archive_snapshot.sh` | Full archive of a node to another box over SSH: one unit per table and per folder, checksums, a read-back check. Set `DEST`, `ARCHIVE_KEY`, `ARCHIVE_HOST`. |

All three programs are safe to run again: finished units are skipped. Streams derive from the host: a single
spinning disk gets one read stream.

Not done yet: a loader inside the app (a setup step that downloads and loads the baseline and writes one audit
entry that names the baseline and its checksum), and a public place to download the baseline from.
