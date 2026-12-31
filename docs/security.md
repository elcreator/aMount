# Permissions and security

## See it in action

[![aMount permissions on the Editor role](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/19-permissions-roles.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/19-permissions-roles.mp4)

[![Editor confined to her own folder](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/20-editor-confined.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/20-editor-confined.mp4)

[![Private file downloaded through the manager](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/17-private-download.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/17-private-download.mp4)

## Permissions

| Permission | Lets a manager |
|---|---|
| `amount` | Use the module: connect **their own** accounts (a personal Google Drive, Dropbox...) and offload folders they can see in the file manager. |
| `amount_manage` | Administer: site-wide mounts (shared credentials, optionally limited to chosen user groups), everybody's rules, the server configuration. |

Administrators (role 1) get both. Nobody else gets anything by default: grant `amount` to a role in
*Users -> Roles*. Holding `amount` never widens what a manager may see.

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
- **Cloud drives are opened one folder at a time** unless the whole drive is chosen, with a warning
  ([Connecting drives](connect-drives.md)). "Connect" asks Google for the files aMount creates and Microsoft for the app's own
  folder; for Dropbox the app's type decides. The permission belongs to the manager who gave it, is stored encrypted, and is
  proved by a one-time state and PKCE. A refused or forged answer changes nothing.
- **A Google service account of the site is shared access.** It reads every folder shared with it, whoever shared it. One open to
  all managers lets a manager who knows the link to a colleague's folder mount that folder, so accounts start as "administrators
  only" and can be given to one manager. Who may use an account is asked again on every connection. Only role 1 can add
  accounts or change that; the person who holds its JSON key can read those folders outside aMount too.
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
  written to `<name>.amount-part`, size-checked, then renamed (a file from a computer arrives in the site's storage, never
  in a web folder, because its part may wait there for days). A database dump downloaded back is restored with the CMS's
  own Backup manager (there is no queued restore).
- **Private files are never served by URL.** Only public rules answer anonymous requests; backups are downloaded through
  the authenticated manager endpoint, which re-checks that the manager may see the original.
- Every POST carries the manager's CSRF token; secrets never appear in responses, logs or error messages.
