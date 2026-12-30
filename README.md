# DxQSO Sync for Cloudlog

A [Cloudlog](https://github.com/magicbug/Cloudlog) plugin that keeps your station locations in step
with [DxQSO](https://dxqso.org), in both directions:

- QSOs you log in Cloudlog are sent to DxQSO.
- QSOs added, changed or deleted on DxQSO come back into Cloudlog. That includes QSOs from LoTW®,
  QRZ, other logging programs and the DxQSO mobile app.
- Edits and deletes follow in both directions, and LoTW and QRZ confirmations flow back into
  Cloudlog.

It installs through Cloudlog's own **Plugin Manager**. **No Cloudlog files are changed.**

Works with **Cloudlog 3.1 or later** for the full two-way sync. It also runs on Cloudlog 2.8.19 to 3.0,
with the limits listed under *Older Cloudlog versions*.

> **You need a DxQSO membership.** The sync uses a DxQSO API key, and API keys come with a DxQSO
> membership. New DxQSO accounts get a **7-day trial**, so you can try the Cloudlog sync and the rest of
> DxQSO before you decide.

> ⚠️ **Sync works both ways, including deletes.** Deleting a synced QSO in Cloudlog deletes it on
> DxQSO too. Try it first with a new, empty DxQSO Station until you are happy with it.

## What is in this repository

| Path | What it is |
|---|---|
| `dxqso-sync/` | The plugin: `manifest.json`, `Plugin.php` (what Cloudlog calls) and `Dxqso_sync_model.php` (the sync) |
| `scripts/build-plugin-zip.sh` | Packs `dxqso-sync/` into the zip that Cloudlog's Plugin Manager installs |

## Install

1. Download `dxqso-sync-<version>.zip` from this repository's
   [Releases](https://github.com/sberry999/cloudlog-dxqso-sync/releases).
2. In Cloudlog, open **Admin → Plugin Manager**, upload the zip, then click **Enable**.
3. Open **Awards → DxQSO Sync**.

## Connect a station location

1. **Create a DxQSO account** at [dxqso.net](https://dxqso.net) if you don't have one. A new account
   starts with a 7-day trial that includes API keys; after the trial, the sync needs a DxQSO membership.
2. **Make a DxQSO Station.** On the [Stations page](https://dxqso.net/lotw/stations/), click
   **Create New Station** and give it the same callsign as your Cloudlog station location, with your
   usual grid, DXCC, zones and state.
3. **Copy its key.** On the Station's card, click the key icon (*Generate API token*), then the copy
   icon. You can use an **account API key** from the top of the Stations page instead: it covers
   every Station on your account. A read-only key brings QSOs into Cloudlog but never sends any.
4. **Paste it into Cloudlog.** On the **DxQSO Sync** page, in the row for your station location:
   - **DxQSO key:** paste the token or key;
   - **Send QSOs to DxQSO:** *As each QSO is saved*, *On the schedule or Sync now*, or *Paused*;
   - **Bring DxQSO changes here:** *Yes* or *No*.
5. Click **Save**, then **Sync now**. The first download brings everything already on DxQSO; after
   that, each download fetches only what changed.

The sync then also runs on a schedule, through Cloudlog's **plugins cron** job (hourly unless an admin
changes it under **Admin → Background job scheduler**). Make sure Cloudlog's cron is set up, as for its other background
jobs.

## How it behaves

- **A QSO typed in, or logged through the Cloudlog API,** is sent when it is saved (on a location set
  to *As each QSO is saved*). **ADIF imports** go with the next scheduled run or **Sync now**.
- **An edited QSO** is sent again with its DxQSO id, so DxQSO updates the same record.
- **A QSO deleted here** is deleted on DxQSO: at once on a location set to *As each QSO is saved*,
  otherwise with the next run.
- **A QSO deleted on DxQSO** is deleted here on the next download.
- **If you edit a QSO here** and DxQSO changed it too before your edit was sent, your edit wins.
- **A QSO you already had in Cloudlog** that matches one already on DxQSO (same call, band and mode,
  close in time) is linked to it, not duplicated.
- **If DxQSO refuses a key** (revoked or expired), that location is paused. Choose a send option
  again to resume it.
- **One callsign per location.** Cloudlog skips a downloaded QSO made under a different callsign
  than the location's.
- **Deletes Cloudlog does not announce,** such as a whole station location deleted at once, are listed
  on the DxQSO Sync page with a choice: delete them on DxQSO too, or keep them there.

## Older Cloudlog versions (2.8.19 to 3.0)

Plugins on these versions cannot run on a schedule or hear a QSO being deleted, so:

- changes from DxQSO arrive when you press **Sync now**;
- QSOs you delete in Cloudlog are listed on the DxQSO Sync page for you to delete on DxQSO too.

## Data

The plugin keeps its own tables, created the first time it runs: `dxqso_station` (keys and settings
per location), `dxqso_qso` (each QSO's DxQSO id and sync status) and `dxqso_pending_deletes`.
Cloudlog's own tables are only read and, for downloaded QSOs, written the way Cloudlog writes them.

## Building the zip

```bash
scripts/build-plugin-zip.sh 1.1.0
```

The zip lands in `dist/`. Each DxQSO-connected app carries a **vendor token** that identifies it to
the DxQSO API. It is not a password: your own key still controls access to your QSOs. Release zips
have it built in. If you build your own, [ask us for it](https://dxqso.org/contact) and add it to
Cloudlog's `application/config/config.php`:

```php
$config['dxqso_vendor_token'] = 'the-token-we-send-you';
```

## Help and feedback

Open an issue in this repository, or contact us through [dxqso.org](https://dxqso.org/contact).

## License

MIT, the same as Cloudlog. See [LICENSE](LICENSE).

LoTW® is a registered trademark of the ARRL. QRZ and QRZ.com are trademarks of QRZ, LLC. Cloudlog is
developed by Peter Goodhall (MM9SQL) and contributors. DxQSO is not affiliated with or endorsed by the
ARRL, QRZ, LLC or Cloudlog.
