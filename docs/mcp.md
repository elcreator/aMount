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
