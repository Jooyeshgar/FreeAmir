---
title: "External MCP Servers"
description: "Connect Amir's AI assistant to external MCP servers and manage tools and access for each user and fiscal year."
---

# External MCP Servers

**[نسخه فارسی](external-mcp.md)** · **[Management guide](../../README.en.md)**

A super administrator can connect Amir's built-in AI assistant to tools offered by other services through the MCP protocol. For example, the assistant can use an external order-status lookup alongside Amir's accounting tools.

## Before you begin

- Open **External MCP Servers** in the super administrator panel. Server management requires `access-super-admin-panel`.
- Configure Amir's AI assistant. The assistant user needs `ai.use` and access to an open fiscal year.
- Obtain the external Streamable HTTP endpoint (HTTP or HTTPS) and its credentials, if required. Stdio and OAuth authentication are unsupported in this version.

## Add or edit a server

1. Select **Add MCP server** and enter its name and endpoint, such as `https://example.com/mcp`. The URL must have no embedded username, password, query parameters, or fragment.
2. Check **Enabled**. New servers are enabled by default.
3. Under **Authentication**, select **Scoped MCP authentication** for a compatible server that needs the active user and fiscal-year identity. Otherwise, use either **Bearer token** or **Custom headers (JSON object)**, for example `{"X-API-Key": "YOUR_API_KEY"}`. Leave both fields blank for a server that requires no authentication.
4. Save the server and open its details from the list.

Credentials are encrypted on the server definition. In shared authentication mode, the credentials are shared across all users granted access to that server. When editing a server, leave the authentication fields blank to retain its credentials. In shared mode, use **Clear saved credentials** to remove them. In scoped mode, provide a replacement signing key or explicitly disable scoped authentication before removing the key. Changing the endpoint removes existing tools, grants, and previous credentials unless replacement credentials are provided. Synchronize tools and grant access again after changing the endpoint.

## Scoped MCP authentication

For an external memory server or any service that needs to distinguish users and fiscal years, enable **Scoped MCP authentication** and use an HTTPS endpoint. Generate a unique signing key for each server (`openssl rand -hex 32`), configure the same key on the external server, and enter it in **MCP signing key**. Amir enforces key uniqueness across server definitions during creation and rotation using a stored fingerprint (never exposed in responses or logs). Scoped mode replaces the shared Bearer token/custom headers. Changing the endpoint requires entering a key again. To rotate the key, update it on both services. The key is encrypted at rest and is never placed in the model prompt.

FreeAmir sends a signed JWT in `Authorization: Bearer <token>` during every HTTP request in an individual MCP operation, including session initialization. Its lifetime is 120 seconds. The external server must implement the following verification contract before using it as an authentication or data-isolation boundary.

| Claim or header | Expected value |
|---|---|
| `alg`, `typ` | `HS256`, `freeamir-mcp+jwt` |
| `iss` | FreeAmir's configured `APP_URL` |
| `aud` | Exact configured HTTPS MCP endpoint |
| `mcp_server_id` | ID of the server definition in FreeAmir |
| `iat`, `exp`, `jti` | Issued-at and expiration timestamps and random token ID |
| `purpose` | `discovery` for manual tool synchronization or `tool` for a tool invocation |
| `sub` | `freeamir-tool-discovery` or `user:<user_id>` |
| `user_id`, `fiscal_year_id`, `company_id` | Integer identities from the authorized active context. Present only in tool tokens. |

The remote service must verify the HMAC-SHA256 signature with the binary key obtained by hexadecimal decoding, require the expected algorithm and token type, validate issuer, audience, server ID and timestamps, and reject absent, malformed or expired tokens. Discovery tokens have no user scope and may initialize, list tools, and perform session housekeeping only. Reject any tool invocation using a discovery token. Validate the token on each request, bind sessions to the verified scope, and use that scope for every read and write. Ignore any model-supplied identity when deciding data access. See [JWT Best Current Practices](https://www.rfc-editor.org/rfc/rfc8725.html).

FreeAmir checks the user's fiscal-year and server grants before issuing a tool token. Revoking a grant stops future invocations in FreeAmir; previously issued tokens have a maximum remaining lifetime of two minutes. Any external service using scoped tokens must enforce the verified `(user_id, fiscal_year_id)` scope, including the issuer when serving multiple installations.

## Synchronize and select tools

1. Select **Sync tools** on the server details page.
2. Review tool names, descriptions, and input schemas under **Discovered tools**.
3. Use **Enable** or **Disable** to determine which tools are available. The tool selection applies to every authorized user of that server.

Amir stores the tool list and input schemas. Subsequent synchronization preserves the enabled status of existing tools, removes tools no longer listed by the external server, and enables newly discovered tools by default. Review the last synchronization time and enabled tool count on the server page.

## Grant or revoke access

1. Under **User and fiscal year access**, select the user and the fiscal year, identified by company name.
2. Select **Grant access**. Repeat for each combination of user and fiscal year that needs access.
3. To remove an individual grant, select **Revoke access** on its row.

For example, granting Ali access to an order lookup in company A's fiscal year 1405 makes the enabled tools available in his chat for that year. Ali's access in 1404 or another user's access in 1405 requires a separate grant. The user must already have access to the fiscal year. An MCP grant does not itself assign fiscal-year access.

The assistant can execute authorized external tools without a separate confirmation step. Operations and data available on the external service depend on its authentication mode and its own authorization logic. Grant access only to trusted servers and review tools that create or change records before enabling them. Disable a server to temporarily stop all its tools. Deleting a server also removes its tools and grants.

## Copy access to a new fiscal year

Individual MCP server definitions and access grants remain restricted to super administrators (`access-super-admin-panel`). As an explicit delegated copy exception for #545, after selecting a source year in the fiscal-year creation form, or during new-year creation in the closing wizard, a user with the manually assigned `copy_mcp_grants` permission can select **Copy external MCP access from the source fiscal year**. This option is unchecked by default and copies MCP grants within the same company. It is not automatically assigned to any role during seeding.

After creating the year, check the user's access to the destination fiscal year and the MCP grant. If the option was left unchecked, a super administrator can grant access separately from each server's details page. Persistent AI memory is never copied to a new fiscal year; every new year starts with empty memory.

## Built-in persistent AI memory

Amir stores persistent assistant memory per `(user_id, fiscal_year_id)` so working rules and preferences persist across conversations within the same fiscal year without leaking into other users or fiscal years:

- **Assistant tools**: During open fiscal years, the assistant provides `add_my_memory`, `update_my_memory`, and `delete_my_memory` scoped to the active user and fiscal year.
- **User chat widget**: Click **Memory** in the assistant widget header to view, add, edit, or delete items for the active fiscal year.
- **Super administrator panel**: Open **AI Memory** (`/management/ai-memory`) to view totals, filter by user and fiscal year, open dedicated create/edit forms, or delete memory items. All changes are recorded in `activity_log`.
- **Optional toggle**: Super administrators can enable or disable built-in DB memory at runtime in **AI Settings** (`/management/ai-settings`), or set the default via `AI_MEMORY_ENABLED` in `.env` (default `true`). Disabling it removes the assistant memory tools, prompt injection, and chat widget memory button/panel (and returns `403` for `/ai/chat/memory*`).
- **Limits**: Configure `AI_MEMORY_MAX_ITEMS` (default `50`) and `AI_MEMORY_MAX_ITEM_LENGTH` (default `500`) in `.env`.
- **Isolation**: Memory is never copied when creating or closing a fiscal year.

## Configuration and troubleshooting

The system administrator can change these global settings in `.env`. If configuration is cached, rebuild it after changes (`php artisan config:cache`).

| Setting | Default | Effect |
|---|---|---|
| `EXTERNAL_MCP_AUTO_ENABLE_TOOLS` | `true` | Set to `false` to store newly discovered tools as disabled until a super administrator enables them. |
| `EXTERNAL_MCP_ALLOW_PRIVATE_NETWORK` | `false` | Set to `true` if the system administrator needs to allow connections to trusted private-network endpoints. |
| `AI_MEMORY_ENABLED` | `true` | Default state for built-in DB-backed AI memory (can be toggled in **AI Settings**). |
| `AI_MEMORY_MAX_ITEMS` | `50` | Maximum number of persistent memory items per user and fiscal year. |
| `AI_MEMORY_MAX_ITEM_LENGTH` | `500` | Maximum character length of each persistent memory item. |

- If synchronization fails, check the endpoint, network connectivity from the Amir server, credentials, and MCP compatibility. A temporary outage preserves the previously cached list of tools.
- If a tool is missing from the assistant, check the server and tool enabled states, the user/fiscal-year grant, and whether the active fiscal year is open.
- If the assistant reports **The external MCP tool is temporarily unavailable**, check the remote service status. The dashboard reads its tool count from stored information and does not require a live connection to the external server.

For connecting external clients to Amir's accounting MCP server, see the [MCP server guide](../../../developer/mcp.en.md).
