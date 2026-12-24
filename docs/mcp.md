# AI agents (MCP)

With [eMCP](https://github.com/evolution-cms/evo-mcp) installed, agents get `amount.*` tools on
eMCP's `content` server, acting as the manager whose token they hold; a manager without the `amount` permission does not see
them. The `amount` skill in
`skills/amount/` teaches them the safe order (resolve the mount, transfer, poll, confirm before
deleting); install it as a Claude Code plugin from the eMCP marketplace:

```bash
claude plugin marketplace add evolution-cms/evo-mcp
claude plugin install amount@evolution-cms
```

## When a name is already taken on the site

`amount.fetch` and `amount.recall` take `on_conflict`:

| Value | What happens |
|---|---|
| `rename` | the new file is stored under a free name, `photo(1).jpg`; `amount.status` lists it in `renamed` |
| `skip` | the file already here is kept |
| `newer` | it is replaced only by a newer one (needs eMCP's destructive permission) |
| `overwrite` | it is replaced (needs eMCP's destructive permission) |

Without `on_conflict` a taken name refuses the whole call before anything is written: the `conflict` error names the files
and these values, so the agent can ask the person and call again. From PHP pass the same values in `'on_conflict'`.

## Recreating a cloud folder on the site

`amount.fetch` with `recursive=true` (or `Delivery::for($userId)->fetch(...)` from PHP) makes the same folder tree under
the site folder, empty folders included, with the permissions set for new folders and files in the CMS settings.

- aMount does not watch the cloud folder. Repeat the call with `on_conflict=skip` to bring files added there later: what
  is here already is kept.
- Google documents, spreadsheets, presentations and drawings arrive as `.docx`, `.xlsx`, `.pptx` and `.pdf`. Items with no
  file form, such as forms, are reported as failed.
- Google Drive allows two files of one name in a folder; the second one is listed in `skipped`.
