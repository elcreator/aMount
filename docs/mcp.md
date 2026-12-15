# AI agents (MCP)

With [eMCP](https://github.com/evolution-cms/evo-mcp) installed, agents get `amount.*` tools on
eMCP's `content` server, acting as the manager whose token they hold. The `amount` skill in
`skills/amount/` teaches them the safe order (resolve the mount, transfer, poll, confirm before
deleting); install it as a Claude Code plugin from the eMCP marketplace:

```bash
claude plugin marketplace add evolution-cms/evo-mcp
claude plugin install amount@evolution-cms
```

## Recreating a cloud folder on the site

`amount.fetch` with `recursive=true` (or `Delivery::for($userId)->fetch(...)` from PHP) makes the same folder tree under
the site folder, empty folders included, with the permissions set for new folders and files in the CMS settings.

- aMount does not watch the cloud folder. Repeat the same call to bring files added there later: what is here already is
  kept. From PHP pass `'on_conflict' => 'skip'` (or `'newer'`), otherwise an existing file refuses the call.
- Google documents, spreadsheets, presentations and drawings arrive as `.docx`, `.xlsx`, `.pptx` and `.pdf`. Items with no
  file form, such as forms, are reported as failed.
- Google Drive allows two files of one name in a folder; the second one is listed in `skipped`.
