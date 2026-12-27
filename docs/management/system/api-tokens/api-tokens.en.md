---
title: "Managing API Tokens for MCP"
description: "Create and revoke API tokens, copy the MCP server URL, apply two-layer permissions, and follow security best practices for external clients."
---

# Managing API Tokens for MCP

Menu path: **\<User name\> menu (top bar) → API Tokens**. Visible to users with `api-tokens.index`. Tokens let external MCP clients (such as Claude Desktop, Cursor, VS Code, and Antigravity) connect securely to FreeAmir's MCP server.

## 1. Copying the MCP Server URL

At the top of the **API Tokens** page, the **MCP Server URL** box displays the full `POST /api/mcp` endpoint. Click **Copy URL** to copy it in one click. If automatic clipboard copy is unavailable, the input selects automatically for manual copying.

## 2. Creating a Token & Two-Layer Authorization

1. Click **Create token**.
2. Enter a descriptive token name (for example, the client or integration name).
3. Choose how to grant abilities:
   - **Select specific permissions:** Search and check only the permissions the client actually needs (least privilege).
   - **Full access (`*`):** Matches every permission you hold, including `invoices.approve` and future abilities.

> [!IMPORTANT]
> **Two-layer security:** Each MCP tool is exposed and executable only when **both** the token owner holds the required Spatie permission (plus base `api.access`) **and** the token holds the matching ability. A token—even with `*` full access—never exceeds its owner's current permissions.

### Common restricted-token examples
- **Recording invoice payments:** Select both `payments.store` and `invoices.show` so the client can verify recorded payments before retrying.
- **Invoice approval (`invoices.approve`):** Posts accounting documents and updates inventory. Enable only when needed; the client must obtain explicit user confirmation before approving.
- **External reconciliation fields:** Grant `invoices.edit` for `update_invoice` and `products.edit` for `update_product`.

## 3. One-Time Display & Security Practices

- The plain-text token is shown **only once** immediately after creation. Copy it right away into secure storage (such as the `FREEAMIR_MCP_TOKEN` environment variable or your client's secret configuration).
- Never commit or paste tokens into source repositories, issues, logs, or public chats.
- Create one least-privilege token per client or integration so it can be revoked independently with **Delete**.
- HTTP requests are rate-limited to **60 requests per minute per user** (shared across that user's tokens), returning HTTP `429` with `Retry-After` when exceeded.
- Changes made via MCP are recorded in the activity log with channel `mcp`, distinguishing them from web UI actions. On `stdio`, revocation and permission changes are revalidated on every message.

For protocol details and the full reference of all 41 MCP tools, see the [MCP server developer guide](../../../developer/mcp.en.md).

[Back to Management guide](../../README.en.md)
