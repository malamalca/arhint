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
| Projects | `search_projects`, `get_project`, `update_project`, `set_project_active`, `add_authority_case`, `add_authority_event`, `get_project_tasks`, `get_task`, `create_task`, `update_task`, `add_task_comment`, `add_project_log`, `log_workhours`, `create_milestone`, `get_project_logs`, `get_project_users`, `get_project_documents`, `get_project_knowledge_base`, `update_project_knowledge_base` |
| CDE — projects and files | `list_cde_projects`, `get_cde_project`, `list_cde_files`, `read_cde_file`, `upload_cde_file`, `move_cde_file`, `set_cde_export_folder`, `list_cde_exports`, `list_cde_documents`, `get_cde_document`, `register_cde_document`, `update_cde_document`, `list_cde_activity` |
| CDE — reviews and releases | `submit_cde_file`, `submit_cde_export`, `list_cde_revisions`, `get_cde_revision`, `read_cde_revision`, `review_cde_revision`, `share_cde_revision`, `publish_cde_revision`, `withdraw_cde_revision`, `acknowledge_cde_revision`, `transfer_cde_revision`, `check_cde_issue` |
| CDE — administrators | `get_cde_settings`, `create_cde_space`, `configure_cde_space`, `scan_cde_exports`, `verify_cde_storage`, `get_cde_permissions`, `set_cde_account`, `set_cde_sync` |
| Tasks | `list_tasks`, `list_task_folders`, `save_task`, `delete_task` |
| Marketing — campaigns | `list_marketing_campaigns`, `get_marketing_campaign`, `list_marketing_campaign_recipients`, `preview_marketing_campaign`, `preview_marketing_campaign_recipients`, `create_marketing_campaign`, `update_marketing_campaign`, `duplicate_marketing_campaign`, `archive_marketing_campaign`, `delete_marketing_campaign` |
| Marketing — templates | `list_marketing_templates`, `get_marketing_template`, `preview_marketing_template`, `create_marketing_template`, `update_marketing_template`, `delete_marketing_template` |
| Marketing — subscribers | `list_marketing_subscribers`, `get_marketing_subscriber`, `add_marketing_subscriber`, `update_marketing_subscriber`, `delete_marketing_subscriber`, `import_marketing_subscribers`, `bulk_marketing_subscribers` |
| Marketing — tags | `list_marketing_tags`, `get_marketing_tag`, `create_marketing_tag`, `update_marketing_tag`, `delete_marketing_tag` |
| Marketing — providers | `list_marketing_providers`, `get_marketing_provider` |
| Calendar | `search_events`, `get_event`, `get_upcoming_events`, `get_events_for_date`, `create_event`, `update_event`, `delete_event` |
| CRM contacts | `search_contacts`, `get_contact`, `get_contact_logs`, `lookup_company`, `create_contact`, `update_contact`, `add_contact_log`, and `add_/edit_/delete_contact_phone`, `_email`, `_address`, `_account` |

Expenses payments, partners and booking orders are not exposed yet.

### Project overview

`get_project_knowledge_base` returns the seven overview sections, review date and changed source groups.
For a project editor with a write grant, `update_project_knowledge_base` previews an atomic list of operations.
Pass the returned `version` as `expected_version` and include `source_version` from the same read.
After confirmation, submit the same operations with `dry_run=false`. A stale read requires a fresh review.
See [Project overview](../plugins/Projects/docs/knowledgeBase.md) for the schema and example.

### Project documents

`get_project_documents` takes `project_id` and an optional boolean `include_summaries` (default `false`).
With `true`, each entry in `documents` has a `summary` with the latest saved AI analysis or `null`
when unavailable. Invoices and travel orders keep their existing fields. Use `page` (starting at 1) and `limit`
(up to 50 per group) to page through results. It does not start a new analysis. Check requirements against the original via `read_attachment`.

### CDE

The [CDE portal](../plugins/Cde/README.md) and MCP use the same Projects access, company boundary,
project membership, CDE role, stage and discipline. Existing Projects grants gain the corresponding
CDE tools. A read grant can read files and authorized revisions. Downloads are audited. Admin tools
require a company administrator. No File Station credentials, raw NAS roots or agent tokens are accepted.

1. Find a linked project with `list_cde_projects`. Pass its `project_id` to `get_cde_project` for the
   permitted stages, purpose codes, reviewer IDs and links. List tools support `q`, `page` and `limit`
   (default 50, maximum 100). Activity uses `before` and `next_before` instead.
2. Use `list_cde_files` with `stage` and optionally `recursive=true` or `trash=true`. Pass the exact
   relative path, size and mtime to `read_cde_file`. Both file readers return base64 by default.
   Use `format=text` for UTF-8 files up to 16 MiB or PDF text extraction. Continue with `offset=next_offset`
   and the returned checksum until the next offset is null. Decode each binary chunk separately.
   Each request reopens and verifies the file. Uploads take a single base64 payload within the CDE and HTTP limits.
3. Submit WIP using the listed size and mtime or a stable export with its `entry_id` and checksum.
   Use `list_cde_revisions` with `state=mine` for the review queue. Read the protected snapshot with
   `read_cde_revision`. Get the current `review_version` from `get_cde_revision` before each decision.
   Assign, comment, return or reject using `review_cde_revision`. Approve coordination with
   `share_cde_revision`. Managers can publish a shared issue, or approve and publish a pending review
   with `direct=true`. Self-approval is allowed by default when the user has the required rights.
   An explicit project requirement for independent approval still applies. Construction issues require
   `construction=true`. Revocation requires a reason in `comment`.
4. Preview writes first. For external actions the preview checks inputs and permissions without writing
   to the NAS. File availability and contents are checked on execution. Repeat with `dry_run=false`
   only after approval. Re-read the project or revision if a version check fails.

For a new space use a project ID from `search_projects` and `get_cde_settings`. Create a new folder
or link an available one. Supply the returned settings version for stage changes. SMB sync requires
the verified plan version from `get_cde_permissions`. The NAS agent applies changes on its next run.

### Marketing

Only administrators can use Marketing tools, within their own company. Changes require a write grant
and default to `dry_run=true`. Use the web application to start, pause or cancel delivery, send test
messages or manage provider credentials. Provider details include hourly and 24-hour usage and omit secrets.

* `list_marketing_tags` returns the name-to-count map in `tags` and the company catalog in `items`.
  Each item has an ID, name, hex color, subscriber count and campaign count. The optional status
  filter affects only subscriber counts. Renaming a tag preserves its links. Only unused tags can be deleted.
* Supply comma-separated names in campaign and subscriber `tags`. New names create company tags.
  Campaigns and `list_marketing_subscribers` (filter `tag`) accept `tag_match` values `any` (default),
  `all` and `none`. For Marketing subscribers, an empty tag list includes every subscribed address.
* Set `crm_contacts` to `true` for a separate audience managed in CRM. This clears campaign tags.
  At start, the campaign uses the company's current primary email addresses for individuals, once per
  address. Unsubscribed, bounced and complaining addresses are excluded. Verify consent before sending.
  CRM recipients can have a `contact_id` and no `subscriber_id`. They are never automatically subscribed.
* Preview a draft or scheduled campaign's current audience with `preview_marketing_campaign_recipients`.
  For queued messages and delivery history use `list_marketing_campaign_recipients`. Pass a `link_id`
  from `get_marketing_campaign` to see who clicked that link. Content previews send no mail.
* Duplicating a campaign creates an unscheduled draft. Only unused drafts can be deleted.
  Archive completed campaigns to keep their history.
* Import up to 200 rows of `email;name;tags` CSV or select up to 200 CRM contacts by `contact_ids`
  for their primary email addresses. Supply `consent_source` and `consent_at` (`YYYY-MM-DD HH:MM`)
  for each batch. Imports preserve existing subscription status and consent. To unsubscribe or delete
  several subscribers, pass up to 200 explicit subscriber IDs to `bulk_marketing_subscribers`.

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

Expenses and Marketing use `App\Mcp\Tool\CallbackTool` with a closure `(array $args, User $user)`
returning data or `['error' => ...]`. Marketing's subclass also requires the admin role and validates arguments.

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
`plugins/Expenses/tests/TestCase/Event/ExpensesMcpEventsTest.php`,
`plugins/Marketing/tests/TestCase/Event/MarketingMcpEventsTest.php`.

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
