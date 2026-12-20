# zenX Elite Shipper Migration — Instructions

## What this does

Copies your existing shipping configuration into zenX Elite Shipper's
tables (`zenx_elite_shipping_*`) from one of two sources:

- **zenX Shipping** — `zenx_shipping_methods`, `..._regions`,
  `..._tag_methods`, `..._carrier_configs`, `..._origins`,
  `..._processing`, `..._boxes`, and `..._method_selections` /
  `..._postcode_geo` when present.
- **Legacy Advanced Shipper** — the `advshipper_*` tables: configs,
  method configs/titles, category/manufacturer/product/custom-field
  selections, region configs/titles, per-region UPS/FedEx/USPS/
  freight calculator configs, and the boxes manager.

The source is **read-only**: the script never updates, deletes, or
drops a source table, setting, or trigger. Both modules can stay
installed side by side; disable the old one only after Elite quotes
correctly.

This script is separate from the Elite package and is not loaded by
the store. Delete it from the server when you are done.

## Before you start

1. Install zenX Elite Shipper and enable it (Modules → Shipping).
   Leave zenX Shipping / the legacy module installed.
2. Take your normal store database backup as well. The script makes
   its own Elite-only backup, but a full backup is still the right
   habit before any migration.
3. Make sure you have shell/SSH access and PHP CLI with mysqli.
   The script is CLI-only and refuses web requests.

## Run it

Copy `zenx-elite-migration.php` to the store root (the folder with
`includes/configure.php`), then:

```bash
# 1. Dry run (default). Reads everything, writes nothing.
php zenx-elite-migration.php

# 2. Apply. A backup of the Elite tables is written first.
php zenx-elite-migration.php --apply --backup-dir=/home/you/backups
```

`--backup-dir` must be a folder **outside the webroot** so the backup
is not downloadable. The backup file is created mode 0600.

### Options

| Option | Meaning |
|---|---|
| `--source=auto` | Default. zenX Shipping if its tables exist, otherwise legacy Advanced Shipper. |
| `--source=zenx` | Migrate from zenX Shipping only. |
| `--source=advanced` | Migrate from legacy `advshipper_*` tables only. |
| `--source=both` | zenX first, then legacy. Only use this if the two hold *different* methods — if zenX was itself migrated from the legacy tables, `both` will duplicate methods under new refs. |
| `--apply` | Write changes. Without it, dry-run only. |
| `--backup-dir=PATH` | Required with `--apply`. |
| `--store-root=PATH` | Zen Cart root, if the script is not in it. |
| `--language-id=N` | Which language's legacy titles to use (default 1). |
| `--replace-selections` | Replace selections of migrated methods instead of merging. Default merge never deletes a selection. |
| `--json` | Machine-readable report. |
| `--help` | Usage. |

Exit codes: `0` ok, `1` usage/environment error, `2` no source data.

## What gets mapped

### From zenX Shipping

- Methods (titles, enabled, scheduling, fallover, source
  city/state/postcode, processing days, display flags).
- Regions (titles, countries/postcodes, rate tables, tax,
  inclusivity, packaging weights, surcharges, geolocation).
  The legacy `:freightquote` rate-table flag is renamed `:freight`.
  A pickup street address stored on a region is kept in the region
  admin title with a warning, because Elite has no region address
  column — check pickup method titles afterwards.
- Tag links become **custom-field selections** (field `Shipping`,
  value = former tag), provided the `products.Shipping` column
  exists. Existing method selections are copied as-is.
- Carrier configs (services, processing days, source, options JSON).
  Credential-looking values inside the JSON are stripped.
- Vendor origins fill blank method source city/state/postcode.
- Processing-days map raises method processing days.
- Boxes and postcode geolocation (missing rows only).

### From legacy Advanced Shipper

- Methods: admin/customer titles (chosen language), enabled,
  fallover (`select_products` = all products), usage limit,
  availability scheduling (once-only window or recurring weekly),
  shipping scheduling, weeks to show.
- Selections: categories, manufacturers, products (attribute sets
  resolved to option/value pairs via `products_attributes`), and
  custom product field values. The custom field name comes from
  `advshipper_configs`.
- Regions: titles, countries/postcodes, rate tables, definition
  (address matching or geolocation distance), tax class,
  rates-include-tax, limit inclusivity (inclusive/exclusive),
  price-including-tax, max package weight, packaging weights,
  surcharge and surcharge title.
- Calculator configs per region: UPS/FedEx/USPS service switches
  mapped to Elite service codes, source city/state/postcode/country,
  pickup/drop-off type, packaging type, residential flag, Saturday
  delivery, signature, and processing delay. Legacy "insurance
  value" becomes Elite **declared value** (passed to the carrier;
  Elite charges no separate insurance premium).
- Freight configs: liftgate, origin liftgate (inside pickup),
  delivery location, price modifier and handling.
- Boxes manager rows become Elite boxes.

### Never copied

API keys, client ids/secrets, account and shipper numbers, customer
codes, maps keys, passwords and tokens — from either source, in any
table or JSON blob. They are not printed and not written to the
backup. Enter carrier credentials in Elite's module settings after
migrating, and choose the Rate Source (direct carrier rates or
ShipStation) there.

### Known gaps (reported as warnings)

- Legacy region definitions using **zones, cities, or states**
  (expansion modules) have no Elite address-matching equivalent.
  Those regions migrate with their postcode definition only; the
  warning tells you which regions to re-define.
- Legacy **address-not-covered** behaviour and method
  **stock/dimension availability** have no Elite equivalent.
- If Elite's custom product field name is already set to something
  different from the source field, the script leaves the setting
  alone and warns — custom-field selections will not match until
  the names agree.

## Idempotency and existing Elite data

- A ledger table, `zenx_elite_shipping_migrations`, records each
  applied source fingerprint and the source→Elite method mapping.
  Re-running the same source reports `[already applied]` and inserts
  nothing new.
- If the ledger is missing, methods are matched naturally (same
  titles + region signature), then by free method ref; a ref
  collision with an unrelated Elite method is remapped to a new ref.
- Existing Elite methods outside the migration are untouched.
  Blank source values never erase existing Elite values.
- Selections merge by default; `--replace-selections` replaces the
  selections of migrated methods only.

## Backup and restore

With `--apply`, before any change the script writes
`zenx-elite-backup-YYYYMMDD-HHMMSS-<pid>.sql` into `--backup-dir`:
an INSERT-only snapshot of the Elite methods, regions, selections,
carrier configs, boxes, postcode geolocation, migration ledger, and
the Elite custom-field setting value. Credential-looking values are
blanked in the backup.

To restore: take a fresh backup first, clear the Elite tables named
in the file, then load it with your usual MySQL tool. Restoring is a
manual, deliberate step — the script never restores or deletes
anything itself.

Note on transactions: the script wraps the apply in a transaction,
but MyISAM tables cannot roll back. That is exactly why the backup
is mandatory and written before the first change.

## After migrating

1. Admin → Modules → zenX Elite Shipper: check methods, regions,
   selections, and sources. Resolve every warning from the report.
2. Modules → Shipping → zenX Elite Shipper: enter carrier
   credentials, choose Rate Source, confirm the custom product
   field name.
3. Test quotes (estimator + checkout) for a parcel item, a freight
   item, a pickup case, and a mixed cart.
4. Only then disable the old shipping module. Keep its tables until
   you are sure; the script never touches them.
5. Delete `zenx-elite-migration.php` from the server.

## Troubleshooting

- **"includes/configure.php not found"** — run from the store root
  or pass `--store-root=/path/to/store`.
- **"no source data found" (exit 2)** — the chosen source tables do
  not exist (or hold no methods). Try the other `--source`.
- **Custom field conflict warning** — set Elite's Custom Product
  Field Name to match the source, or rename the products column;
  then re-run (idempotent).
- **Carrier rates missing after migration** — credentials are never
  copied; enter them in Elite settings and check each region's
  rate table actually contains the carrier flag (`:ups`, `:usps`,
  `:fedex`, `:freight`).

## Tests

`tests/fixture-test.php` is a vanilla, database-free fixture test of
both source mappings, ref-collision remapping, secret stripping, and
idempotent re-runs:

```bash
php tests/fixture-test.php
```
