# aMount

Mount cloud and remote storage into the **Evolution CMS 3.5+** manager and offload big files to it in the
background: database backups, media, anything a manager can see in the file manager.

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

## See it in action

[![Copy rule with live progress](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/07-offload-copy.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/07-offload-copy.mp4)

More: [all 22 demo clips](https://github.com/elcreator/videoassets/blob/main/aMount/README.md)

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

[![Driver list grouped by kind](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/03-driver-list.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/03-driver-list.mp4)

Administrators can also click **Install** next to a missing driver in the manager. The page doesn't run Composer
itself: it queues a task for the CMS task worker (the same queue the Extras module installs through) and shows its
progress. That needs a running `system:task-worker` (the CMS cron line starts it) and a `core/vendor` directory the
worker can write to. Other managers see the command to pass on.

[![Installing a driver from the page](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/18-driver-install.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/18-driver-install.mp4)

> **Upgrading from a version that required S3, SFTP and WebDAV:** `composer update` removes those packages if nothing
> else needs them, and mounts using them then report the install command instead of connecting. Install the drivers
> you use as above before or after updating.

The ready-made zip and Docker images include the S3, SFTP and WebDAV drivers. `php artisan amount:demo --run` seeds a demo on a local
disk (no account needed).

## Permissions

| Permission | Lets a manager |
|---|---|
| `amount` | Use the module: connect **their own** accounts (a personal Google Drive, Dropbox...) and offload folders they can see in the file manager. |
| `amount_manage` | Administer: site-wide mounts (shared credentials, optionally limited to chosen user groups), everybody's rules, the server configuration. |

Administrators (role 1) get both. Nobody else gets anything by default: grant `amount` to a role in
*Users -> Roles*. Holding `amount` never widens what a manager may see.

[![aMount permissions on the Editor role](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/19-permissions-roles.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/19-permissions-roles.mp4)

## Queue

Uploads need a worker. Two are supported, chosen with `queue.driver` in `core/custom/config/cms/settings/aMount.php`
(or `AMOUNT_QUEUE`):

- `auto` (default): [sTask](https://github.com/Seiger/sTask) when installed, otherwise the CMS task queue.
- `system`: the CMS task queue. Keep `php artisan system:task-worker` running (or let the scheduler start it).
- `stask`: sTask. Keep `php artisan stask:worker` running.

Scheduled rules and housekeeping are started by `amount:tick`, which aMount adds to the Laravel scheduler every minute.
That needs the usual one-line cron entry:

```
* * * * * cd /path/to/core && php artisan schedule:run >> /dev/null 2>&1
```

The Mounts tab shows which queue is active and whether it looks healthy. A run whose worker died is queued again
automatically after `limits.stale_after` seconds; every step is safe to repeat.

[![Queue warning, then a healthy queue](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/02-queue-health.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/02-queue-health.mp4)

[![Scheduled rule started by the scheduler](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/10-scheduled-rule.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/10-scheduled-rule.mp4)

## Serving offloaded public files

When a public rule offloads `assets/images` and the local copy is removed (`mode = move`), the browser still asks for
`/assets/images/photo.jpg`. aMount answers when the CMS is asked, so the **web server must hand missing files to the
CMS** instead of answering 404 itself. The Server tab (and `php artisan amount:server`) generates exactly what is needed
for the folders your public rules use; the *Probe* button checks that it works.

- **nginx** (`ng.inx`): static-file locations answer 404 for missing files before the CMS is asked. Include the generated
  file (`core/custom/amount/amount.nginx.conf`) in the server block **after the deny rules and before the static-files
  location**, then reload nginx:

  ```nginx
  location ~ ^/(assets/(?!cache/|backup/|export/|import/)|uploads/) {
      try_files $uri @rewrite;
      expires max;
      access_log off;
  }
  ```
- **Apache** (`.htaccess`): `RewriteRule ^(manager|assets|js|css|images|img)/.*$ - [L]` stops friendly URLs for `/assets`.
  aMount maintains a block between `# BEGIN aMount` and `# END aMount` in front of that line (and keeps a backup,
  `.htaccess.amount.bak`):

  ```apache
  RewriteCond %{REQUEST_FILENAME} !-f
  RewriteRule ^(assets/(?!cache/|backup/|export/|import/)|uploads/).+$ index.php?q=$0 [L,QSA]
  ```
- **FrankenPHP / Caddy** (Salo `Caddyfile`): nothing to change, missing paths already go to the CMS.

`php artisan amount:server nginx --write` writes the file; `--probe` tests it. Serving can be switched off with
`serve.enabled = false`; `serve.mode` chooses redirect, proxy or auto (redirect when the mount has a public URL).

[![Old URL still shows a moved photo](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/14-serve-public-file.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/14-serve-public-file.mp4)

[![Old URL redirects to the bucket](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/15-serve-redirect.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/15-serve-redirect.mp4)

[![Server tab with rules and a passing check](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/16-server-tab.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/16-server-tab.mp4)

## My computer (LendSpare)

The driver **My computer (LendSpare)** (`ai-computer`) mounts the folders a person shares
from their own computer - Windows, macOS or Linux, behind any NAT - with the
[LendSpare](https://lendspare.com) application (formerly ai.artur.work's `mesh-daemon`). An agent can then say *"upload sqlbackups 2025/08 from my computer mypc
to backups"*: `amount.fetch` with `mount="mypc"`, `remote="sqlbackups/2025/08"`, `to="backups"`,
`recursive=true` - a computer's name needs no prepared mount, the manager's own is made on first
use. `amount.computers` lists the account's computers, their folders, quotas and this site's
access, and **this site's code**.

- **The computer decides.** It shares only folders its person picked, and asks them to allow this
  site the first time (on the desktop and in its settings page) - they compare the code shown
  there with the one on the aMount page (*My computers*). Nothing on the site or on
  LendSpare can grant access.
- **Sealed end to end** (X25519 + AES-256-GCM, `src/Computer/Seal.php`, the daemon's own test
  vector in `tests/fixtures/`): LendSpare relays bytes it cannot read or forge. The
  computer's key is pinned on first contact; a changed key is refused until an administrator
  confirms it (*Trust its new key*).
- **Fastest path first**: straight to the computer on the same network (when its owner allows
  direct transfers), the computer connecting to **this site** (`<site>/amount-mesh/v1/...`,
  answered by the `OnPageNotFound` listener - needs a public or reachable address, see
  `computers.public_url`), the owner's own relay (`relay_url`, `mesh-daemon --relay`), else the
  gateway's relay.
- **Conflicts**: an existing file is kept unless replacing is allowed - for an agent, only when
  eMCP allows destructive tools for the call (`on_conflict=newer`; asking for it without that
  permission is refused); on the computer, only when its folder setting or its person agrees. A
  newer file replaces an older one, never the reverse. Every file not written is listed with its
  reason in the run (`amount.status`): a name this server cannot hold (`CON`, two names that
  differ only in case on Windows/macOS), a conflict, a quota.
- **Quotas, both sides**: the computer's folders have quotas (shown, checked before an upload);
  files from a computer fill a site folder only up to the mount's `site_quota_mb`, checked for
  the whole batch before anything moves.
- **Connect LendSpare**: the button on the aMount page (and in the mount form) sends the manager to
  LendSpare, they sign in and allow this site (read, or read and write), and come back with a key
  of their own - the form then offers their computers in a list instead of a name to type. OAuth2
  code + PKCE (`Computer\Connect`); the way back passes the public `/amount/lendspare-return`
  relay because the manager refuses a foreign Referer. The key is kept per manager, encrypted, in
  `amount_state` (`Computer\ConnectedKey`); a shared mount uses the key of the manager who set it up.
- **Key**: a LendSpare key - the mount's own, else its manager's from *Connect LendSpare*, else
  `cms.settings.aMount.computers.api_key` / `AMOUNT_GATEWAY_KEY` (aIMage's ai.artur.work key does
  not reach computers any more). A pasted key needs "Shared folders on your computers" allowed on
  LendSpare. Another LendSpare address
  (a local one, for tests): `computers.url` / `AMOUNT_LENDSPARE_URL`. Needs ext-sodium, or PHP 8.4's OpenSSL.
- **Which site**: `Computer\SiteAddress` knows the installation's domains (sMultisite rows,
  `EVO_SITE_HOSTNAMES`, a pinned `EVO_SITE_URL`) and its public address even in the CLI worker
  (`computers.public_url`, sMultisite's `server_protocol://domain`, or the address the aMount
  page was opened at); `amount.fetch`/`deliver` take `site` and refuse a domain this
  installation does not serve.

[![My computers box and Connect LendSpare](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/22-my-computers.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/22-my-computers.mp4)

## AI agents (MCP)

With [eMCP](https://github.com/evolution-cms/evo-mcp) installed, agents get `amount.*` tools on
eMCP's `content` server, acting as the manager whose token they hold. The `amount` skill in
`skills/amount/` teaches them the safe order (resolve the mount, transfer, poll, confirm before
deleting); install it as a Claude Code plugin from the eMCP marketplace:

```bash
claude plugin marketplace add evolution-cms/evo-mcp
claude plugin install amount@evolution-cms
```

## Security model, in plain words

- **A manager can only offload what they can see in the file manager.** Every folder and file is checked against that
  manager's file root, the permission-protected folders and, with `use_udperms`, the file groups; links are refused.
  This is checked when a rule is saved and **again for every file on every run**, as the account stands at that moment:
  revoke a permission, block the account or narrow their file root, and the next run notices and stops.
- **Personal mounts are private.** Only their owner can open or use them, not even an administrator (who may delete
  them). Credentials are encrypted in the database and never sent to the browser: forms show `********` and a blank
  secret field means "keep the stored value". Credentials that must not live in the database can be defined in
  configuration (`mounts` in `aMount.php`); such mounts are read-only in the manager.
- **Site mounts** are usable by managers with `amount` (optionally only members of chosen user groups). A manager
  without `amount_manage` is confined to `u<their id>/` on a site mount, so one manager's uploads cannot land in or
  overwrite another's.
- **Only an administrator can point a mount at this server or the internal network.** The local folder and ZIP drivers
  read and write wherever PHP can, so they are offered to administrators only. Everyone else may connect a WebDAV URL,
  S3 endpoint, FTP/SFTP host or computer gateway only when it resolves to public addresses; the address that was checked
  is the one connected to, and WebDAV redirects are not followed. This is checked when the mount is saved or tested and
  again on every connection, for whoever last changed its connection settings. Mounts from configuration are trusted.
- **Only an administrator can install a driver from the manager**, since that changes the site's code. Composer runs in
  the CMS task worker, never in a web request, and only for the packages the chosen driver lists.
- **SFTP needs a pinned host key** (`ssh-keyscan HOST | ssh-keygen -lf -` prints it as `SHA256:...`); a connection to
  a server presenting another key is refused. Several keys may be pinned, so a key can be rotated without downtime.
- **Downloads back are cautious.** The destination must be a folder the user can write to; nothing is overwritten unless
  asked and allowed; executable and server-configuration file names are refused unless the user may edit code (an agent
  additionally needs eMCP to allow code for the call: code tools on and the `mcp:code` scope); files are
  written to `<name>.amount-part`, size-checked, then renamed. A database dump downloaded back is restored with the CMS's
  own Backup manager (there is no queued restore).
- **Private files are never served by URL.** Only public rules answer anonymous requests; backups are downloaded through
  the authenticated manager endpoint, which re-checks that the manager may see the original.
- Every POST carries the manager's CSRF token; secrets never appear in responses, logs or error messages.

[![Editor confined to her own folder](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/20-editor-confined.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/20-editor-confined.mp4)

[![Private file downloaded through the manager](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/17-private-download.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/17-private-download.mp4)

[![Download back of two videos](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/13-download-back.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/13-download-back.mp4)

## Configuration

Override any key in `core/custom/config/cms/settings/aMount.php`; defaults are in `config/aMount.php` (`enable`, `queue`,
`limits`, `serve`, `server`, `mounts`).

## Development

The suite borrows an Evolution CMS core's autoloader. Point `EVO_CORE_PATH_TEST` at a core with dev dependencies
installed and run `php $EVO_CORE_PATH_TEST/vendor/pestphp/pest/bin/pest --no-coverage` from this directory. See
`AGENTS.md` for the architecture and `ci/README.md` for building a full CMS with the plugin inside (Docker).

## Demo clips

- [Opening aMount from the Modules menu](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/01-open-module.mp4)
- [Adding a site-wide local folder mount](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/04-add-local-mount.mp4)
- [Adding a personal S3 mount](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/05-add-s3-mount.mp4)
- [Testing a saved mount and a failing draft](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/06-test-mount.mp4)
- [Move rule removing local copies](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/08-offload-move.mp4)
- [Cancelling a running transfer](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/09-cancel-run.mp4)
- [Calculating store usage](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/11-how-much-space.mp4)
- [Browsing the bucket folders](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/12-browse-mount.mp4)
- [amount:drivers and amount:server output](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/21-artisan-commands.mp4)

Licence: see `LICENSE`.
