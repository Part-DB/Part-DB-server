---
title: MCP Server
layout: default
parent: API
nav_order: 4
---

# MCP Server

{: .new }
> This feature was added recently and might still change in future versions.

Part-DB ships a [Model Context Protocol (MCP)](https://modelcontextprotocol.io/) server, which allows AI assistants and
agents (like Claude, ChatGPT, or AI-powered coding tools) to directly interact with your Part-DB inventory: they can
search for parts, look up categories, footprints, manufacturers, storage locations, suppliers, and projects, query
external info providers like Digikey, Mouser or LCSC, and create or edit parts and their stock levels, all using
natural language, without you having to write any code against the [REST API]({% link api/intro.md %}).

MCP is a standardized, widely supported protocol, so once your Part-DB MCP endpoint is set up, you can connect it to
many different AI clients and applications.

{: .warning }
> Giving an AI assistant access to your inventory means it can read everything the connected user account is allowed
> to see, and - for the tools listed under "Parts" below - create and change parts and stock levels on your behalf.
> Only connect trusted AI clients and keep your API token secret, just like you would for the
> [REST API]({% link api/authentication.md %}). If you only want an assistant to look things up, connect it with a
> **Read-Only** scoped token or OAuth2 grant (see [Permissions](#permissions) below) - this blocks it from calling any
> of the create/edit/stock-adjustment tools, regardless of what it is asked to do.

## Enabling the MCP server

The MCP server is disabled by default and has to be enabled by an administrator first:

1. Open the system settings and go to the **AI** tab.
2. In the **MCP (Model Context Protocol) Server** section, enable the **Enable MCP endpoint** checkbox.

This can also be controlled via the `MCP_ENABLED` environment variable.

Once enabled, the MCP server is reachable under the `/mcp` path of your Part-DB instance (e.g.
`https://your-part-db.local/mcp`). Unlike most other Part-DB pages, this path is **not** locale-prefixed (so it is
`/mcp`, not `/en/mcp`).

{: .warning }
> All write tools (parts, master data like categories/footprints/manufacturers/storage locations/suppliers, and
> stock adjustments) are additionally gated by their own **Enable part-editing MCP tools** switch, right below
> **Enable MCP endpoint** in the same settings section (env var `MCP_EDITING_ENABLED`). It is **off by default**,
> even after enabling the MCP endpoint itself: with it off, every write tool call is rejected for every user,
> regardless of their permissions or the connected token's scope - the MCP server behaves as if only the
> read-only tools existed. Turn it on only once you're comfortable letting connected AI assistants create, edit
> and delete data on your behalf.

{: .note }
> If your MCP client gets a `Forbidden: Invalid Host header` response, set the `TRUSTED_HOSTS` environment variable
> (see the comments in `.env`) to include your Part-DB domain name. The MCP endpoint validates the `Host` header
> against this setting, just like the rest of Part-DB.

## Permissions

Users which should be allowed to use the MCP tools additionally need the **Use MCP tools (for AI agents)** permission
(under the **API** permission group). Granting it automatically also grants the base **Access API** permission.

Like the REST API, authentication against the MCP endpoint is done using an [API token]({% link
api/authentication.md %}) or an [OAuth2 access token]({% link api/oauth.md %}). A **Read-Only** scope is enough for
every tool that only looks up data. All write tools - parts, master data, and stock adjustments - additionally
require an **Edit** scope (or higher) - with a Read-Only token or grant, those tool calls are rejected regardless
of the underlying user account's own permissions.

## Connecting an AI client

To connect an AI client to Part-DB, you need two things:

* The **MCP endpoint URL**, e.g. `https://your-part-db.local/mcp`. Once you have the required permission, you can
  also find it on the **API** panel of your user settings page, under "MCP endpoint", together with a
  copy-to-clipboard button.
* An **API token**. Create one on the same **API** panel of your user settings page (see
  [Authentication]({% link api/authentication.md %}) for details about tokens and scopes). A token with the
  **Read-Only** scope is sufficient. If the MCP client itself supports OAuth2 (many do, since it lets the client
  provision its own credentials interactively), you can instead let it connect via [OAuth2]({% link
  api/oauth.md %}) and skip creating an API token manually.

The client has to send this token as a bearer token in the `Authorization` header of every request:
`Authorization: Bearer tcp_<your-token>`. How exactly you configure this depends on the AI client you use; some
examples for common clients are shown below.

{: .note }
> Part-DB's MCP server only supports the **Streamable HTTP** transport (no stdio, no plain SSE). Most modern MCP
> clients support this transport directly. Clients that only support local, stdio-based MCP servers can be bridged to
> a remote HTTP server with a small proxy tool like [`mcp-remote`](https://www.npmjs.com/package/mcp-remote), as shown
> in the Claude Desktop example below.

MCP client configuration formats change frequently, so if the examples below don't quite match what you see in your
client, check the client's own documentation for how to add a remote MCP server with a custom `Authorization` header.

### Claude Code

Add the server with the Claude Code CLI:

```bash
claude mcp add part-db https://your-part-db.local/mcp \
  --transport http \
  --header "Authorization: Bearer tcp_<your-token>"
```

### Claude Desktop

Claude Desktop currently only launches local (stdio) MCP servers directly from its config file, so a remote server
like Part-DB's has to be bridged with the [`mcp-remote`](https://www.npmjs.com/package/mcp-remote) proxy. Open
Claude Desktop's configuration file (**Settings → Developer → Edit Config**) and add:

```json
{
  "mcpServers": {
    "part-db": {
      "command": "npx",
      "args": [
        "-y",
        "mcp-remote",
        "https://your-part-db.local/mcp",
        "--header",
        "Authorization:${AUTH_HEADER}"
      ],
      "env": {
        "AUTH_HEADER": "Bearer tcp_<your-token>"
      }
    }
  }
}
```

{: .note }
> The header is split into `--header "Authorization:${AUTH_HEADER}"` plus an `env` entry, instead of the more obvious
> `--header "Authorization: Bearer tcp_<your-token>"`, to avoid a
> [known `mcp-remote`/Claude Desktop bug on Windows](https://github.com/Part-DB/Part-DB-server/issues/1480): Claude
> Desktop passes `args` to `npx.cmd` via `cmd /C`, which mishandles quoting when an argument contains a space. Since
> `npx` on Windows resolves to a `.cmd` file, this breaks whenever Node.js is installed at its default location
> (`C:\Program Files\nodejs`), because that path also contains a space. Keeping every argument space-free avoids the
> bug; `${AUTH_HEADER}` is expanded by `mcp-remote` itself from the `env` block, not by the shell, and the missing
> space after `Authorization:` is intentional — `mcp-remote` re-adds it when parsing the header. This form also works
> unchanged on macOS and Linux.

### Claude.ai (remote connector)

Unlike Claude Desktop's local-only config file (see above), Claude.ai (the web app, and the Claude mobile/desktop
apps once signed in) can add Part-DB directly as a **remote connector** over Streamable HTTP, with no `mcp-remote`
proxy and no manually created API token. Instead, Claude authenticates via [OAuth2]({% link api/oauth.md %}), so
this method requires the OAuth2 server to be enabled (`OAUTH_SERVER_ENABLED=1`).

{: .note }
> Custom connectors are only available on paid Claude plans (Pro, Max, Team or Enterprise), not the free plan.

1. In Claude, go to **Settings → Connectors → Add custom connector**.
2. Enter your Part-DB MCP endpoint URL, e.g. `https://your-part-db.local/mcp`, and confirm.
3. Claude redirects you to Part-DB's `/oauth/authorize` login-and-consent screen. If Dynamic Client Registration
   (`OAUTH_DCR_ENABLED=1`) is enabled, Claude registers itself as an OAuth client on the fly; otherwise an
   administrator first needs to register Claude as a client by hand on the `/tools/oauth_clients` admin page, using
   the redirect URI Claude shows at this step.
4. Log in (if you aren't already) and approve the requested scope — **Read-Only** is enough. Claude then obtains and
   manages its own access and refresh tokens, so there is nothing further to configure.

### ChatGPT (remote connector)

Similar to Claude.ai, ChatGPT can add Part-DB as a remote connector over Streamable HTTP, authenticating via
[OAuth2]({% link api/oauth.md %}) instead of a manually pasted token. Full, unrestricted tool access currently
requires enabling ChatGPT's **Developer mode**, since ChatGPT's regular built-in connectors restrict custom MCP
servers to search/fetch-style actions.

{: .note }
> Custom connectors require a paid ChatGPT plan (Plus, Pro, Team, Enterprise or Edu) and are not available on the
> free plan.

1. In ChatGPT, go to **Settings → Connectors**, open **Advanced settings**, and enable **Developer mode** (needed to
   use the full set of Part-DB's MCP tools, rather than only the restricted search/fetch actions regular connectors
   get).
2. Back on the **Connectors** page, choose **Create** and enter your Part-DB MCP endpoint URL, e.g.
   `https://your-part-db.local/mcp`, together with a name for the connector.
3. Select **OAuth** as the authentication method and save. ChatGPT redirects you to Part-DB's `/oauth/authorize`
   login-and-consent screen. As with Claude.ai, this requires the OAuth2 server to be enabled
   (`OAUTH_SERVER_ENABLED=1`); if Dynamic Client Registration (`OAUTH_DCR_ENABLED=1`) is off, an administrator first
   needs to register ChatGPT as a client by hand on the `/tools/oauth_clients` admin page, using the redirect URI
   ChatGPT shows at this step.
4. Log in (if you aren't already) and approve the requested scope — **Read-Only** is enough. ChatGPT then obtains
   and manages its own access and refresh tokens.
5. Enable the Part-DB connector for a chat via the tools/**+** menu to start using it.

### Google Antigravity

Open **Manage MCP Servers** and add the server via its JSON configuration:

```json
{
  "mcpServers": {
    "part-db": {
      "serverUrl": "https://your-part-db.local/mcp",
      "headers": {
        "Authorization": "Bearer tcp_<your-token>"
      }
    }
  }
}
```

### Cursor

Add the following to your `.cursor/mcp.json` (project-specific) or global Cursor MCP settings:

```json
{
  "mcpServers": {
    "part-db": {
      "url": "https://your-part-db.local/mcp",
      "headers": {
        "Authorization": "Bearer tcp_<your-token>"
      }
    }
  }
}
```

### VS Code (MCP support / GitHub Copilot)

Add the following to your `.vscode/mcp.json` (or use the **MCP: Add Server** command from the command palette):

```json
{
  "servers": {
    "part-db": {
      "type": "http",
      "url": "https://your-part-db.local/mcp",
      "headers": {
        "Authorization": "Bearer tcp_<your-token>"
      }
    }
  }
}
```

### Other clients

Any MCP client that supports the Streamable HTTP transport with custom headers can connect to Part-DB, you generally
just need to provide:

* **URL**: `https://your-part-db.local/mcp`
* **Transport**: Streamable HTTP
* **Header**: `Authorization: Bearer tcp_<your-token>`

## Available tools

All tools reject calls with unknown arguments, so that misspelled fields are not ignored silently.

The following MCP tools are currently available. Unless noted otherwise, a tool only reads data; the part-creation,
part-editing, part-deletion, attachment and stock-adjustment tools marked *(write)* below are the exception and
require both an **Edit**-scoped API token/OAuth2 grant (see [Permissions](#permissions) above) and the corresponding
permission (`parts.create`, `parts.edit`, `parts.delete`, or `parts_stock.withdraw`/`add`/`move`/`stocktake`) on the
underlying user account.

### Parts

* **search_parts** – Search for parts by a keyword, with toggles to control which fields are searched (name,
  description, comment, tags, storage location, supplier order number, MPN, IPN, supplier, manufacturer, footprint,
  category, database ID), and an optional regex mode. Returns at most `limit` parts (default 50, maximum 200), sorted by
  name.
* **advanced_search_parts** – Search for parts using precise, structured filter criteria instead of a single
  free-text keyword, similar to the "Filters" tab of the part table in the web UI. All given constraints are
  combined with AND: text fields (name, description, comment, IPN, GTIN, manufacturer product number/URL, stock lot
  description, attachment name) support operators like `CONTAINS`/`STARTS`/`ENDS`/`=`/`!=`/`REGEX`; numeric fields
  (minimum amount, mass, total stock amount, lot/orderdetails/attachments/parameters count) support
  `<`/`>`/`<=`/`>=`/`=`/`!=`/`BETWEEN`; date fields (last modified, added date, lot expiration date) use the same
  operators; booleans (favorite, needs review, obsolete, less-than-desired stock, lot needs refill/has unknown
  amount) are simple true/false toggles; tags support `ANY`/`ALL`/`NONE` of a given list; manufacturing status
  supports `ANY`/`NONE` of `announced`/`active`/`nrfnd`/`eol`/`discontinued`; relations (category, footprint,
  manufacturer, storage location, supplier, measurement unit, part custom state, attachment type, project) are
  matched by database ID with `=`/`!=`, and additionally `INCLUDING_CHILDREN`/`EXCLUDING_CHILDREN` for the
  hierarchical ones to match an entire subtree; and a `parameters` list matches parts having at least one parameter
  satisfying each given name/symbol/unit/value constraint. Results can be sorted (`orderBy`/`orderDirection`) and
  are capped at `limit` (default 50, max 200).
* **get_part_details** – Get full details about a specific part by its database ID, including stock, prices,
  order details, attachments, parameters and EDA info.
* **get_part_preview_image** – Get the preview/thumbnail picture for a part by its database ID. Uses the same
  fallback logic as the part list in the web UI: the part's own master picture if set, otherwise the picture of its
  footprint, and otherwise the picture of the project it is built from. Returns a short text message instead of an
  image if no preview picture is available.
* **create_part** *(write)* – Create a new part. Only the name is required; every other field (category, footprint,
  manufacturer, stock lots, parameters, orderdetails with price breaks, associated parts, EDA info, the external
  info provider it was sourced from, ...) is optional. Attachments can not be set here - use
  **add_part_attachment** after creating the part.
* **update_part** *(write)* – Update an existing part by its database ID. Only the fields you actually provide are
  changed; anything you omit - including nested collections like stock lots or parameters - is left untouched. If you
  provide a nested collection, existing items are matched by their `id`: the fields you omit stay unchanged (including
  the price breaks of an orderdetail), and existing items which are not contained in the list are removed. Pass `null` to
  clear a value.
  Stock amounts can only be set here when adding a brand-new lot; to change an *existing* lot's amount, use one of
  the stock-adjustment tools below instead. `providerKey`/`providerId` link or unlink the part to an external info
  provider (e.g. Digikey) - set both to link it, both to null to unlink; they must be changed together.
* **delete_part** *(write)* – Permanently delete a part by its database ID, including its stock lots, parameters,
  orderdetails and associations. This cannot be undone and there is no confirmation step.
* **withdraw_part_stock** / **add_part_stock** / **move_part_stock** / **stocktake_part_lot** *(write)* – Adjust the
  stock of a part lot by its database ID: remove or add a given amount, move it to another lot of the same part, or set
  a lot's stock to a known actual amount (a stocktake/inventory count). These mirror the same
  withdraw/add/move/stocktake actions available in the web UI, including their logging and lot-ownership checks.

### Master data

Categories, footprints, manufacturers, storage locations, measurement units, suppliers and part custom states all
expose the same pair of read-only tools:

* **list_categories** / **get_category_details**
* **list_footprints** / **get_footprint_details**
* **list_manufacturers** / **get_manufacturer_details**
* **list_storage_locations** / **get_storage_location_details**
* **list_measurement_units** / **get_measurement_unit_details**
* **list_suppliers** / **get_supplier_details**
* **list_part_custom_states** / **get_part_custom_state_details**

Each `list_*` tool accepts an optional `keyword`, matched against the name and comment. Without a keyword, all
elements are returned in hierarchical tree order; with a keyword, matching results are sorted by their full path, so
parent/child relationships can still be derived from the flat list. Each `get_*_details` tool takes the element's
database `id` and returns its full details.

Categories, footprints, manufacturers, storage locations and suppliers additionally expose a `create_*`/`update_*`/
`delete_*` triple *(write)* - e.g. **create_category** / **update_category** / **delete_category**, and likewise for
`footprint`/`manufacturer`/`storage_location`/`supplier`. These cover the fields every such element shares: `name`,
`comment`, `notSelectable`, `parentId` (its position in the tree), and `alternativeNames` (a list of names
used for searching, e.g. by the info provider system) - entity-specific fields (like a category's part-name regex,
or a manufacturer's address) aren't editable via MCP yet. `delete_*` fails if the element still directly contains
parts, and moves any child elements up to the deleted element's own parent rather than deleting them too.
Measurement units and part custom states don't have write tools yet.

### Projects

* **list_projects** / **get_project_details** – Same behavior as the master data tools above.
  `get_project_details` additionally returns the project's BOM entries, status, description and associated build
  part.

### Attachments

* **get_attachment_content** – Retrieve the actual file content of an attachment (e.g. a datasheet or picture) by its
  database `id`, as returned in the `attachments` field of `get_part_details` and the other `get_*_details` tools.
  Pictures are returned as an image, other files as a text or binary resource depending on their mime type. Only
  works for attachments whose file is stored internally (not for attachments that only reference an external URL),
  and files larger than 10 MB are rejected.
* **add_part_attachment** *(write)* – Add an attachment (e.g. a picture or datasheet) to a part by its database ID,
  either from a `url` or from base64-encoded `data` plus a `filename`. A URL attachment only links to the file,
  unless `download` is true, in which case Part-DB downloads and stores a local copy (only if downloading external
  files is allowed in the attachment settings). The file is handled exactly like an upload in the web UI or REST API,
  so the configured maximum file size, local network protection and SVG sanitizing apply. `attachmentTypeId` is
  required. A picture becomes the part's main picture if the part has none yet; `setAsMainPicture` replaces an
  existing one, e.g. a low-resolution thumbnail from an info provider. Requires the `parts.edit` permission.
* **list_attachment_types** – List the attachment types (e.g. "Image", "Datasheet"), with the same `keyword`
  filtering and ordering as the master data `list_*` tools above.

### Info Provider System

These tools query external part information providers (e.g. Digikey, Mouser, LCSC), see the
[Information provider system]({% link usage/information_provider_system.md %}) page for background:

* **list_info_providers** – List the info providers that are currently active and can be used with the two tools
  below.
* **search_info_providers** – Search one or more external info providers (or the configured default providers, if
  none are specified) for parts matching a keyword.
* **get_info_provider_part_details** – Get full details (datasheets, images, parameters, prices, ...) for a specific
  search result, identified by the `provider_key` and `provider_id` returned by `search_info_providers`.
