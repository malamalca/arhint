# MCP server

Arhint exposes its data to AI clients (Claude Desktop, claude.ai, Claude Code) through a
[Model Context Protocol](https://modelcontextprotocol.io) server. The design follows elaborat5: JSON-RPC 2.0 over
one HTTP endpoint (`POST /mcp`, Streamable HTTP, no session), OAuth 2.1 with PKCE for remote connectors and
personal tokens for Claude Code.

**The connection acts as the user who allowed it.** Every tool runs with that user's company scope, policies
and roles, exactly like the web application and the AI assistant. Tools of a module the user may not use
(`User::hasAccess()`, as in each plugin's `AppController`) are neither listed nor callable.

The user chooses what a connection may do: **read only** or **read and change** (`scope = read` / `write`), on
the consent page and when creating a personal token. A client that asks only for `scope=read` can never get
`write`. A read-only connection lists only reading tools and is refused any writing call.

## Tools

| Module | Tools |
|---|---|
| core | `whoami`, `list_users` |
| Documents (personal IMAP) | `list_mail_folders`, `search_emails`, `get_email`, `update_email_flag` |
| Documents | `list_document_counters`, `get_vat_rates`, `search_invoices`, `get_invoice`, `get_invoice_report`, `create_invoice` (parties from `*_contact_id`), `set_invoice_clients`, `add_invoice_item`, `update_invoice_item`, `delete_invoice_item`, `search_documents`, `get_document`, `read_counter_documents`, `create_document`, `update_document` (description, `project_id` and/or client from `contact_id`), `search_travel_orders`, `get_travel_order`, `create_travel_order`, `add_travel_expense`, `submit_travel_order`, `send_document_email` |
| Documents — attachments | `list_attachments`, `read_attachment` (text of PDF/text/CSV, paging, OCR), `add_attachment` (base64, at most 10 MB, editor role) |
| Expenses | `list_bank_accounts`, `search_bank_statements`, `get_bank_statement`, `search_bank_transactions`, `import_bank_statement` (camt.053 XML, editor role), `search_expenses` |
| Projects | `search_projects`, `get_project`, `update_project`, `set_project_active`, `add_authority_case`, `add_authority_event`, `get_project_tasks`, `get_task`, `create_task`, `update_task`, `add_task_comment`, `add_project_log`, `log_workhours`, `create_milestone`, `get_project_logs`, `get_project_users`, `get_project_documents` |
| Tasks | `list_tasks`, `list_task_folders`, `save_task`, `delete_task` |
| Calendar | `search_events`, `get_event`, `get_upcoming_events`, `get_events_for_date`, `create_event`, `update_event`, `delete_event` |
| CRM contacts | `search_contacts`, `get_contact`, `get_contact_logs`, `lookup_company`, `create_contact`, `update_contact`, `add_contact_log`, and `add_/edit_/delete_contact_phone`, `_email`, `_address`, `_account` |

Not exposed yet: the project knowledge base (`kb_*`, it reads the project from the assistant's conversation),
vector search, and of Expenses the payments, partners and booking orders.

### Writing tools and `dry_run`

Every writing tool has `dry_run`, **true by default**. The model shows the result to the user and repeats the
call with `dry_run=false` only after approval.

* A tool that only changes the database runs for real inside a transaction that is rolled back, so the dry
  run shows the true result (totals, errors) and stores nothing, not even the counter increment.
* During that run `App\Lib\DryRun::active()` is true. Code with effects a rollback cannot undo checks it and
  skips them: the FURS tax confirmation of a new issued invoice (`InvoicesTable::afterSave`), the queued AI
  jobs (`DocumentAiIndexer::queue`, `AppEvents` for logs) and the file of `add_attachment`. New code with such
  effects must do the same.
* `send_document_email` and the deletes (`delete_task`, `delete_event`) are not run at all in a dry run; the answer repeats what
  would be sent.
* `submit_travel_order` moves an order through its approval; the status rules and rights of the AI assistant
  tool apply.

### How the tools are built

The domain logic (counters, numbering, totals, authorization) is **shared with the AI assistant**: an MCP tool
is an `App\Mcp\Tool\AiBackedTool` that calls the executor of the matching AI tool through the event
`App.AIAssistant.executeTool`. The MCP layer adds its own schema and description, the annotations
(`readOnlyHint`, `destructiveHint`), the grant scope check, the module access check and `dry_run`. A tool
belongs to the module named by the prefix of its executor (`Documents.get_invoice`); `App.*` tools are core.

A module without AI assistant tools (Expenses) uses `App\Mcp\Tool\CallbackTool`: the same class with a
closure `(array $args, User $user)` as its logic, returning data or `['error' => ...]`.

A module adds tools by listening to two events (see `plugins/Documents/src/Event/DocumentsMcpEvents.php`):

* `App.Mcp.tools` — append `App\Mcp\Tool\ToolInterface` objects to the `ArrayObject`;
* `App.Mcp.instructions` — append lines to the instructions given to the model at the connection.

Tool names are `snake_case` (MCP clients reject dots).

## Switching it on

1. `composer install` (adds `league/oauth2-server`), `bin/cake migrations migrate` (tables `mcp_clients`,
   `mcp_grants`, `mcp_tokens`).
2. In `config/app_local.php`:

   ```php
   'Mcp' => [
       'enabled' => true,
       'oauth' => [
           'privateKey' => 'file://' . CONFIG . 'keys/mcp-private.key',
           'publicKey' => 'file://' . CONFIG . 'keys/mcp-public.key',
           'encryptionKey' => '<output of vendor/bin/generate-defuse-key>',
       ],
   ],
   ```

   Generate the RSA pair with `openssl genrsa -out config/keys/mcp-private.key 2048` and
   `openssl rsa -in config/keys/mcp-private.key -pubout -out config/keys/mcp-public.key`. `config/keys/` is
   ignored by git. Without the `oauth` keys only personal tokens work and the OAuth metadata answers 404.
3. The site must be served over **HTTPS** with `App.fullBaseUrl` set (the OAuth metadata and the
   `WWW-Authenticate` header contain it). `/.well-known/oauth-*` must reach the application, not a static
   `webroot/.well-known` directory.

Other settings (`config/app.php`, all from `env()`): `MCP_ALLOWED_ORIGINS` (browser origins besides the site
itself), `MCP_RATE_LIMIT` (requests a minute per connection, 120), `MCP_REGISTER_RATE_LIMIT`, `MCP_GRANT_DAYS`
(connection lifetime, 90), `MCP_ACCESS_TTL` (access token, 3600 s).

## Connecting

* **Claude Desktop / claude.ai:** add a custom connector with the URL `https://<host>/mcp`. The client
  registers itself (`/oauth/register`), sends the user to `/oauth/authorize` (login, then the consent page) and
  exchanges the code at `/oauth/token`.
* **Claude Code:** open *AI connections* in the user menu (`/mcp-grants`), create a personal token and run the
  shown command: `claude mcp add --transport http arhint https://<host>/mcp --header "Authorization: Bearer ahmcp_…"`.

The page *AI connections* lists the connections of the user and revokes them. A revoked connection stops
working at once (access tokens are checked against the grant on every call). A reused authorization code or
refresh token revokes its grant.

## Security notes

* Only hashes of tokens are stored; personal tokens start with `ahmcp_` so secret scanners recognise them.
* The name an OAuth client gives itself is shown on the consent page as unverified.
* Redirect URIs must be `https` (or `http` on loopback) and match exactly; PKCE `S256` is mandatory.
* `Origin` of browser requests must be the site or in `Mcp.allowedOrigins` (DNS rebinding).
* Content of documents and attachments returned by tools is data; the instructions tell the model not to
  follow it, but a connected model that also reads untrusted mail can still be misled, so keep write
  approvals (`dry_run`) in the conversation.

## Tests

`tests/TestCase/Mcp`, `tests/TestCase/Controller/Mcp` (endpoint, OAuth flow), `tests/TestCase/Controller/McpGrantsControllerTest.php`,
`plugins/Documents/tests/TestCase/Event/DocumentsMcpEventsTest.php`,
`plugins/Expenses/tests/TestCase/Event/ExpensesMcpEventsTest.php`.

## Personal IMAP and travel orders

Existing Documents grants can read the owner's mail using the same user property
`imap` (url, username, password) as CRM. Review existing grants before deployment.
No mailbox credentials are accepted as tool arguments. A write grant and explicit
`dry_run=false` are needed to mark a message read/unread or star/unstar it.

Example prompt — “Poišči vse emaile, ki se nanašajo na sklic sestanka, in jih vnesi kot potne naloge.”

The MCP client follows the server instructions to page through folders, read relevant
messages with folder, uidvalidity and uid, reconcile calendar revisions, check existing
orders and preview one draft per trip for approval. Duplicate checking is client-side.
Mail stays unread if it was unread before. Messages over 10 MiB require manual review.
Text and calendar data are each limited to 30,000 characters. Check the truncated flag.
