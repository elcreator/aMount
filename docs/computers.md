# My computer (LendSpare)

The driver **My computer (LendSpare)** (`ai-computer`) mounts the folders a person shares
from their own computer - Windows, macOS or Linux, behind any NAT - with the
[LendSpare](https://lendspare.com) application (formerly ai.artur.work's `mesh-daemon`). An agent can then say *"upload sqlbackups 2025/08 from my computer mypc
to backups"*: `amount.fetch` with `mount="mypc"`, `remote="sqlbackups/2025/08"`, `to="backups"`,
`recursive=true` - a computer's name needs no prepared mount, the manager's own is made on first
use. `amount.computers` lists the account's computers, their folders, quotas and this site's
access, and **this site's code**.

## See it in action

[![My computers box and Connect LendSpare](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/22-my-computers.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/22-my-computers.mp4)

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
  eMCP allows destructive tools for the call (asking for it without that permission is refused;
  what `on_conflict` can be is in [mcp.md](mcp.md)); on the computer, only when its folder setting or its person agrees. A
  newer file replaces an older one, never the reverse, unless a download asks for `overwrite`. Every file not written is listed with its
  reason in the run (`amount.status`): a name this server cannot hold (`CON`, two names that
  differ only in case on Windows/macOS), a conflict, a quota.
- **Quotas, both sides**: the computer's folders have quotas (shown, checked before an upload);
  files from a computer fill a site folder only up to the mount's `site_quota_mb`, checked for
  the whole batch before anything moves.
- **Interrupted transfers go on** from the last whole block (4 MB), in both directions, when the program on the
  computer is new enough; an older one starts the file again, as before. Each side asks the other whether the file is still
  the same version (size, date, and what the disk knows besides); another version starts from the beginning, and one
  that is different at every try ends with `source_changed`. A file changed less than two seconds ago is not offered for
  going on. After three quick tries the run waits for the computer without holding a worker, shown as *Waiting for the
  computer*, and tries again after 5, 15 and then every 60 minutes for as long as the part is kept: 7 days since it last grew.
  It does not wait any longer once the computer answers: to **Test**, to **Recalculate** or to another transfer of the same
  mount. **Try now** next to the run tries at once. Cancelling removes the part here. What the manager may do is asked again at every try. The scheduler (`amount:tick`)
  is what wakes a waiting run; `limits.computer_attempts` caps the tries of one file (500).
- **Parts** of files from a computer lie in the site's `storage/amount-parts/` under random names, readable by the web server's
  account only, and count toward the folder's quota. When storage and the destination are on different disks (or the disk knows
  no hard links) the finished file is first copied beside its destination, which needs room for it twice; that is
  checked before the download goes on.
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
