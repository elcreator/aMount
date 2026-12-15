# aMount

aMount helps Evolution CMS site owners keep backups and big media off the web server by mounting any Flysystem storage (S3, Google Drive, Dropbox, SFTP…) into the manager and offloading files in the background.

[![Copy rule with live progress](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/07-offload-copy.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/07-offload-copy.mp4)

Mount cloud and remote storage into the manager and offload big files to it in the background: database backups, media, anything a manager can see in the file manager.

- **Any store Flysystem can talk to.** Amazon S3 and compatible (R2, MinIO, Wasabi, Backblaze B2), Google Drive,
  Dropbox, OneDrive, Google Cloud Storage, Azure Blob, SFTP, FTP/FTPS, WebDAV (Nextcloud, ownCloud), Bunny, Alibaba OSS,
  Tencent COS, Qiniu, MongoDB GridFS, a ZIP archive, or a folder on the server. Drivers whose package is missing are
  listed with the exact command to install them.
- **Background transfers.** Pick a folder, choose copy or move, optionally a schedule. Uploads, downloads back and
  "how much space does this take?" counts run in a queue; the page shows progress and can cancel.
- **Both directions.** Bring a file back into the site when you need it (a backup, for example), optionally deleting the
  remote copy afterwards.
- **Public files keep their URL.** An offloaded public file that is gone from disk is redirected to, or streamed from,
  the store when its old URL is requested. Private files (backups) are downloadable only through the manager.
- **For AI agents too.** With [eMCP](https://github.com/evolution-cms/emcp) installed, agents get tools to list mounts,
  browse, deliver a file ("put the result on my Google Drive") and fetch one back, with exactly the rights of the
  manager they act for. Other packages use the same thing through `Elcreator\aMount\Services\Delivery`.

## Requirements

- Evolution CMS 3.5.2+, PHP 8.3+
- A queue worker and the scheduler's cron line (see [Queue](docs/queue.md))
- The driver package for each store you use (see [Install](#install))

## Install

```sh
cd core
php artisan package:installrequire elcreator/amount "*"
php artisan migrate
```

The module appears in the manager menu as **aMount**. Only the local folder driver comes with it; every storage
driver is an optional package, so a site carries just the ones it uses (the AWS SDK alone is about 77 MB). Run
`php artisan amount:drivers` to see which drivers are installed, and install missing ones by id, e.g. S3, SFTP and
WebDAV (each package goes through the CMS's `package:installrequire`, which undoes a failed install):

```sh
php artisan amount:drivers --install=s3,sftp,webdav
```

Administrators can also install a missing driver from the manager: see
[Installing drivers from the manager](docs/drivers.md), which also covers upgrading from a version that
required S3, SFTP and WebDAV.

The ready-made zip and Docker images include the S3, SFTP and WebDAV drivers. `php artisan amount:demo --run` seeds a demo on a local
disk (no account needed).

## Quick start

1. Grant `amount` to a role in *Users -> Roles* (administrators already have it) and open **aMount**.
2. Add a mount and press **Test** on its card.
3. Add a rule: pick a folder, choose copy or move, optionally a schedule. The page shows progress and can cancel.

## Videos

All demo clips: [docs/videos.md](docs/videos.md).

## Documentation

- [Installing drivers from the manager](docs/drivers.md) - the Install button and the upgrade note
- [Connecting Google Drive, OneDrive and Dropbox](docs/connect-drives.md) - one folder, without keys or tokens
- [Permissions and security](docs/security.md) - the two permissions and the security model, in plain words
- [Serving offloaded public files](docs/serving.md) - nginx, Apache and Caddy setup, the Server tab
- [My computer (LendSpare)](docs/computers.md) - mounting folders shared from a person's own computer
- [AI agents (MCP)](docs/mcp.md) - `amount.*` tools on eMCP and the agent skill
- [Queue and scheduler](docs/queue.md) - workers, `queue.driver`, the cron line
- [Videos](docs/videos.md) - every demo clip

## Configuration

Override any key in `core/custom/config/cms/settings/aMount.php`; defaults are in `config/aMount.php` (`enable`, `queue`,
`limits`, `serve`, `apps`, `server`, `mounts`).

## Development

The suite borrows an Evolution CMS core's autoloader. Point `EVO_CORE_PATH_TEST` at a core with dev dependencies
installed and run `php $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage` from this directory. See
`AGENTS.md` for the architecture and `ci/README.md` for building a full CMS with the plugin inside (Docker).

Licence: see `LICENSE`.
