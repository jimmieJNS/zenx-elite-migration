# zenX Elite Shipper Migration Script

Standalone migration script that copies shipping configuration into
**zenX Elite Shipper** from either **zenX Shipping** (`zenx_shipping_*`
tables) or legacy **Advanced Shipper** (`advshipper_*` tables).

This script is **separate from the Elite package**. It is not part of
the plugin, is never loaded by the store, and should be deleted from
the server after use.

## Safety

- **Read-only source:** source tables are only ever `SELECT`ed.
- **Dry-run by default:** nothing is written until `--apply`.
- **Backup first:** `--apply` refuses to run without `--backup-dir`
  and writes an INSERT-only SQL snapshot of the Elite target tables
  before changing anything. If the backup cannot be written, nothing
  is changed.
- **Idempotent:** a migration ledger
  (`zenx_elite_shipping_migrations`) plus natural-key matching mean
  re-running inserts no duplicates. Existing Elite methods that are
  not part of the migration are never deleted, and blank source
  values never erase existing Elite data.
- **No credentials copied:** API keys, secrets, tokens, passwords,
  client ids, account/customer codes and maps keys are stripped and
  never printed or written to the backup. Enter carrier credentials
  in Elite's own settings after migrating.
- **CLI only:** the script refuses to run through a web browser.

## Quick start

1. Install and enable zenX Elite Shipper first (leave the old module
   installed; do not uninstall anything yet).
2. Copy `zenx-elite-migration.php` to the store root.
3. Dry run and read the report:

   ```bash
   php zenx-elite-migration.php
   ```

4. Apply, with a backup folder **outside the webroot**:

   ```bash
   php zenx-elite-migration.php --apply --backup-dir=/home/you/backups
   ```

5. Check the migrated methods in **Admin → Modules → zenX Elite
   Shipper**, enter carrier credentials in **Modules → Shipping →
   zenX Elite Shipper**, and test quotes before disabling the old
   module.
6. Delete `zenx-elite-migration.php` from the server.

See `INSTRUCTIONS.md` for options, exactly what is mapped from each
source, warnings to expect, and how to restore from the backup.

## Requirements

- Zen Cart store with Elite Shipper tables (created by its installer;
  the script also creates them if missing).
- PHP CLI with mysqli (standard on Zen Cart hosting), PHP 7.4+.
- Shell/SSH access. There is no web interface, by design.

## License

GPL — see `LICENSE`.
