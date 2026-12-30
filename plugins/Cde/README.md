# SimpleCDE

This CakePHP plugin adds live WIP browsing, export indexing and formal revisions to Projects. Files remain on the Synology. The portal uses the [Synology File Station API](https://global.download.synology.com/download/Document/Software/DeveloperGuide/Package/FileStation/All/enu/Synology_File_Station_API_Guide.pdf) through the PHP server. Browsers receive application URLs and never receive the NAS login or session ID.

## Moving a linked project

Pause portal writes and scheduled tasks during the move. Withdraw managed grants on the old NAS before disconnecting it. Back up the database, project tree and agent state. Copy the full project including protected storage and update the company root or File Station URL. From the repository root, preview the move using the project's UUID and its exact old URL with the original folder name.

```sh
bin/cake cde relocate PROJECT_UUID 'https://old-host:5001/Projects/Building' --folder Building
```

This checks the previous location key, destination folders and every recorded snapshot. Confirm the destination and WIP files independently, especially for a project without revisions. Repeat with `--apply` to update only the specified project, invalidate the scan index, queue a full scan and disable managed SMB. The command never moves NAS files or transfers DSM identities. After a server address change, verify and link the accounts for the new server in **Team and permissions**. Run `bin/cake cde verify PROJECT_UUID`, review the SMB preview, then re-enable access and resume the schedules.

## Installation

From the repository root, update Composer's autoloader and apply both sets of migrations to the intended database.

```sh
composer dump-autoload
bin/cake migrations migrate -p Projects
bin/cake migrations migrate -p Cde
bin/cake cache clear_all
```

Projects adds nullable `cde_role`, `cde_discipline` and `cde_stages` to `projects_users`. Existing project memberships keep their previous permissions. The plugin owns `cde_spaces` for project links, `cde_entries` for the export index, `cde_documents` for permanent registrations, `cde_revisions` for submission and approval records, `cde_review_events` for assignments, comments and decisions, `cde_synology_accounts` for identity links and `cde_smb_assignments` for project opt-ins.

## Synology connection

Add this top-level key inside the array returned by `config/app_local.php`. This file is ignored by Git. Set the three environment variables for both PHP and the scheduled task, or replace each `env(...)` call with a quoted local value. Do not put credentials in the tracked example file.

```php
'Cde' => [
    'url' => env('CDE_URL'),           // https://nas.example.com:5001
    'account' => env('CDE_ACCOUNT'),   // cde-service
    'password' => env('CDE_PASSWORD'),
    'roots' => [
        'your-company-uuid' => '/Projects',
    ],
],
```

- Use the HTTPS base URL reachable by PHP. Omit `/webapi`, share paths and credentials from the URL. The server certificate must be trusted by PHP. The client uses `SYNO.API.Auth` v3 and File Station v2 endpoints with password login. It does not answer interactive MFA prompts.
- The root is a File Station path starting at a shared folder. The company UUID is the project's `owner_id`. For `/Projects`, the folder picker offers direct projects and groups projects one level down under four-digit years, such as `2025/Building` and `2026/Building`. Year folders are group headings.
- To include folders like `_p2026`, set the company's value in `Cde.roots` to `'/Projects/_p{{year}}'` or `['path' => '/Projects', 'template' => '_p{{year}}']`. The template matches the entire folder name and `{{year}}` matches four digits. Plain years remain available. The base path, existing links and automatic creation of new projects stay unchanged. Update the [DSM agent](nas/README.md) before using nested paths with SMB sync.
- Use separate, non-overlapping roots for each company. The dedicated account needs list, read, folder creation and upload permissions. Only the application should write to `_CDE_STORAGE`, `02_SHARED` and `03_PUBLISHED`. Restrict `_CDE_STORAGE` to the service account and trusted administrators. Grant eligible SMB users read-only access to the release folders. Verify inherited access separately. The WIP sync task does not configure these protected ACLs. Keep it separate from NAS administration. The optional [DSM task](nas/README.md) manages dedicated CDE groups and folder ACLs. Use a test project to verify the permissions before inviting collaborators.

## Link and scan

1. As a company administrator, open an active project's dashboard and select **Create CDE**. The portal creates a new project folder under the configured company root and opens stage selection. It converts the project number and title to an ASCII folder name, for example `2026-01_Hisa_Cebelica`. Renaming the project later does not rename its NAS folder. To use a folder that already exists, choose **Link project folder** and select its relative path.
2. Setup creates `00_PROJECT`, `04_CONSTRUCTION` and `06_HANDOVER` plus the selected documentation stages. Defaults are `01_DPP`, `02_DGD`, `03_PZI` and `05_PID`. Each stage contains `01_WIP`, `02_SHARED` and `03_PUBLISHED`. Setup adds `_CDE_STORAGE` at the project root. Export folders are selected in WIP. Archive is virtual. Existing physical `04_ARCHIVE` folders are left untouched. Existing files are kept. If provisioning fails, correct the permissions and retry. A partially completed run can leave empty folders on the NAS.
3. In the project's Users panel, add or edit a member. Assign a CDE role, at least one stage and a discipline for contributors. The assignment applies to the selected stages that exist in the linked project. The usual Projects and Documents plugin grants still apply, including for external collaborators.
4. Schedule `bin/cake cde scan` every minute with the [supplied timer](../../README.md#cde-scheduled-tasks). Use `bin/cake cde scan PROJECT_UUID` for one project. The administrator can also choose **Project settings → Storage and synchronization → Scan exports**. Scanning is independent of page visits. Run two successful scans at least 60 seconds apart to verify a new export. Live browsing needs no scheduled task.
5. Open `/cde` or use the CDE link on the project dashboard. The CDE project selector lists only accessible active projects with a CDE. Choose a stage, browse folders or search, and select a filename to open its viewer. In WIP, select **Name**, **Date** (last modified) or **Size** to sort the list. Select the same heading again to reverse the order. Folders stay above files. **WIP → Models** filters the live WIP tree to IFC and IFCZIP files. To upload, open the destination in **WIP → Folders**, select **+ Upload**, then drop one file on the card or click it to choose a file. The file uploads immediately to the displayed folder without overwriting existing files. At the WIP root and in All files, Models or search results, **+ Upload** explains how to open a writable folder.

| Role | WIP access |
| --- | --- |
| Company administrator | All company projects, setup, membership management and manual scans |
| CDE administrator or manager | Read and upload across disciplines in assigned stages |
| Contributor | Read and upload only inside the assigned discipline in assigned stages |
| Reviewer | No private WIP. Can review assigned submissions and approve sharing in assigned stages. Publication requires a manager or administrator |
| Site viewer | No private WIP. Only current PZI releases explicitly authorized for construction |
| No CDE role | No portal access unless already a company administrator |

## Portal navigation

Click the project name to return to the landing page for the current stage. The header groups the project and stage selectors, notifications, settings, construction site and account menu on the right. Available actions depend on your role. The account menu shows your role and discipline. Project information is under the gear for managers and administrators and in the account menu for other members.

The [CDE tools on the MCP server](../../docs/MCP.md#cde) use the same access rules for files, reviews, releases and administration.

- Contributors open in **WIP**. They also have **Register**, **Annotations**, **Shared** and **Published**. Managers and administrators also have **My reviews**.
- Reviewers open in **My reviews** and can use **Register**, **Annotations**, **Shared** and **Published**.
- Site users open directly in **Authorized for construction**. The site view hides the workflow tabs and groups current authorized PZI releases by discipline in the order configured for the stage. Each group lists the latest publications first. Files without a discipline appear last. Expand **Search** to search or filter by discipline and document type. **Refresh** below the list keeps the current filters.
- **Register** groups documents, revision history and the archive. Filtering the two revision lists searches each visible submission separately. The last scan time appears in **Register → Documents** and **Storage and synchronization**.

## File actions and Trash

The **WIP** tab and the **WIP** breadcrumb open the only accessible top-level folder directly when there is just one. Contributors start in their assigned discipline. Managers and administrators can find loose files saved directly in the WIP root through **All files**. Portal uploads require a subfolder.

In **WIP** and **Register**, click a file row to preview its contents. The row highlights when you point to it. Click an outlined revision button such as **R02 · Shared** to open the review for that submission. A revision that is both shared and published has one button with both statuses. Folder rows open the folder.

The register previews the working copy when available. Rows showing a specific revision, including **Revision history** and **Archive**, preview that exact snapshot. When the working copy is unavailable, the row shows the latest visible revision number and previews that snapshot. If neither copy is available, the row opens **Document details**. The info icon also opens document details.

Right-click a file for actions such as **Register file** and **Download file**. On a keyboard, focus the filename and press Shift+F10. On touchscreens, press and hold the row.

Choose **Submit revision** from the row menu or the working preview to select a purpose and reviewer. For a registered WIP file outside the export index, the menu fetches its size and modification time when the action opens. A stable indexed export uses the scanned checksum. The server verifies the selected file again on submission.

After a successful submission, the portal opens the review of that exact revision. If you have permission to approve and publish it directly, select **Approve for publication** and save the review. Construction issues also require explicit authorization for construction.

**Shared**, **Published**, **Revision history** and **Archive** each show one row per visible revision. Click a row to open the exact revision shown. Right-click, use the three-dot button or press Shift+F10 for actions including downloading that revision and viewing its submission and release details.

**Move to Trash** moves a single file to `_CDE_STORAGE/_TRASH/<stage folder>/<relative WIP path>`. The File Station account needs permission to create folders and move files between WIP and this private directory. Keep direct access to the storage directory restricted. The portal applies the same project, stage and discipline checks in **WIP → Trash** as in WIP.

Choose **Restore** to return a file to its original location. A repeated move to Trash stores the new copy under a unique `_CDE_TRASH_<id>` directory next to the first copy. Select the desired copy to restore it. Restore resolves the original WIP folder and stops if the filename is occupied. Registrations and submitted revisions are retained. Restored exports need a fresh scan before submission. The portal has no permanent delete action.

## Changing disciplines

Open the **gear beside the stage selector → Stages and disciplines** as a company administrator. Check the stages to enable. Use **Add discipline** on the target stage to add a project-specific code (for example `GEO`). Enter the code inline. Press Enter to select it in that stage and offer it in the others, or save the settings directly. Save the settings to create the folders and make the code available for project membership. This uses the existing JSON column in `cde_spaces` and requires no schema migration.

Adding a discipline provisions its WIP, export and Shared folders. Removing a stage or discipline hides it from the portal, blocks direct downloads and uploads and excludes it from subsequent scans. Membership assignments remain in place. Managers still have access to unclassified WIP files and unrelated folders.

Setup creates only missing folders and records the standard paths it created for each stage. Cleanup checks only those paths, starting with discipline directories, and requests non-recursive removal only for an empty listing. Pre-existing folders and older projects without creation records are protected. Files, custom subfolders, nonempty directories and project-wide folders stay on the NAS. If cleanup fails, the new settings remain in effect and the administrator sees a warning.

Without the scheduled DSM task, reconcile NAS group membership and folder ACLs separately whenever changing a project assignment. Synology Drive configuration is outside this plugin.

## Link a Synology account and preview SMB access

1. As a company administrator, open the project gear → **Team and permissions**. The project must have a linked CDE folder. Use **Manage project members** to edit the underlying roles, stages and disciplines.
2. Verify the person's existing local DSM username and enter it beside their Arhint account. Alternatively, [export the DSM user list](https://kb.synology.com/index.php/en-nz/DSM/help/DSM/AdminCenter/file_user_export?version=7) and select the CSV to suggest usernames. Use UTF-8, a header row and usernames in the first column. Comma, semicolon and tab separators are supported. The browser reads the file locally for this page only. Arhint receives the chosen username and never needs the user's password.
3. Check **Include in this SMB plan** for the current project if desired. Click **Link account**. The link can be reused across projects on this NAS. A case-insensitive DSM name can belong to only one Arhint user. Reserved and configured service accounts cannot be linked.
4. Review the proposed group names and relative WIP paths under each user. On another project, check the box and choose **Save changes** to include the same account there. To remove the user from one plan, uncheck the box and save. **Unlink from all projects** clears the mapping and its project choices before you can link a replacement account.

The preview computes desired access from saved Arhint data. The [scheduled DSM task](nas/README.md) verifies local accounts on the NAS and reports to Arhint via HTTPS. Once a recent preflight succeeds for the current plan, an administrator can enable automatic updates for that project. The task must also run with `--apply`. The two fields `cde_spaces.smb_sync` and `cde_spaces.smb_report` hold this choice and the most recent report. The preview does not inventory effective access from other ACLs or groups.

Company administrators have all enabled stages. Other managers use assigned stages only. SMB access covers enabled discipline directories. Managers can still use the portal for loose files and unrelated WIP folders. Contributors only receive their assigned discipline in matching stages. Reviewers, viewers, users without Projects access, inactive users and inactive projects receive no grants. Removing and re-adding a member requires opting in again. Changes to roles or enabled stages on an existing membership recalculate the plan without clearing its saved choice.

## Working files and formal submissions

1. **WIP** opens the selected folder live. All files, search and Models request a recursive listing. Filename, relative path, byte size and modification time come from File Station. Ordinary saves have no CDE history. Configure Synology snapshots or Drive versioning separately for recovery. **Register file** assigns a permanent document UUID without copying content. Registration is scoped to the project, stage and relative path. After a move or rename, use the existing document card to relink the working path before registering or submitting the new file.
2. The scanner indexes selected WIP folders recursively. In an active stage, managers and administrators can open a folder menu in WIP and choose **Set as export folder**. Multiple selections can overlap. Removing a selection keeps files, documents and revisions. Descendants remain included if a parent is selected. The first scan or folder change after upgrade detects existing `05_EXPORT` and `EXPORT` directories directly under WIP and each active discipline. New stages start with no selections. Protect the project-level `_CDE_STORAGE` before the first submission. The first successful scan replaces the legacy WIP index. No scan deletes NAS files. Temporary, hidden and zero-byte files are skipped.
3. New and modified exports must have unchanged size and modification time for `stableSeconds` (default 60) across scans. This is a stability heuristic. A paused copy can appear stable. The scheduler hashes new or changed stable candidates. The Scan exports button queues a full checksum refresh for the next `cde scan` run, including files with unchanged size and modification time. The stability interval uses local observation time, so clock skew on the NAS does not block registration. The register compares checksums with the latest formal submission. An incomplete directory listing preserves the previous index. An unreadable export is flagged in the register and retried on the next scan. Other exports continue normally. After three consecutive connection failures the scan stops with an error, keeps the previous index and leaves a queued full scan pending. No SMB editor identity is inferred.
4. **Submit revision** requires a purpose. CDE checks the selected export against its scanned metadata and SHA-256, registers it if necessary and assigns the next revision number. It writes and verifies a new protected copy such as `_CDE_STORAGE/PZI/ARC/A101/R01/A101.pdf`. MariaDB stores the path, checksum, size, source modification time, purpose, submitter ID and submission time. No ordinary upload creates a revision. Allow enough PHP temporary space for two copies of the largest file.
5. **Register → Revision history** shows submitted revisions and authorization history. The assigned reviewer can approve sharing. A manager or administrator can authorize publication for the recorded purpose directly during review or after sharing. Each action records the actor and time. Shared and Published advance independently using verified protected contents and stable SMB paths such as `03_PZI/02_SHARED/ARC/A101.pdf` and `03_PZI/03_PUBLISHED/ARC/A101.pdf`. Contributors can read current releases across disciplines within assigned stages. **Register → Archive** shows superseded revisions that are no longer current in either view. No duplicate archive folder is required.

Back up MariaDB and the project tree consistently, including `_CDE_STORAGE`. Retain protected contents with their audit records under the project's retention policy. The application never overwrites or purges a protected revision. NAS uploads and database commits are separate operations. A retry can reuse a leftover protected file or first release mirror only after verifying its size and SHA-256. If verification fails, reconcile the reported relative path before retrying. Never overwrite an unexpected protected file.

Optional `Cde` settings include `stages` (code to directory map), `disciplines` (defaults to ARC, STR, MEC, ELE), `stableSeconds`, `extensions` and `maxUploadBytes` (default 256 MiB). Use distinct directory names and uppercase codes. Align PHP and reverse proxy request size and timeout limits. Upload validation checks the extension, size and filename and does not perform malware scanning.

## Document register

**Register → Documents** lists one row per registered UUID in the selected stage. In active stages the next successful scan registers stable PDF, IFC, IFCZIP and DWG exports, including files indexed before the upgrade. The audit trail credits SimpleCDE. A repeated scan of the same path preserves the UUID, edited metadata and revision history. For other files, right-click a file in WIP and select **Register file**. An explicit submission also registers the selected file. A normal WIP save never creates a revision. The initial number and title come from the filename. A PDF floor plan may be classified as a drawing, while an IFC is classified as a model. Document numbers are display labels and may repeat across formats.

When a missing export matches a new file by latest checksum, stage, discipline and extension, the register offers **Possible move**. Check the proposed path and save the old card to keep the UUID. A match does not establish identity. Register a separate document explicitly in WIP if appropriate. An untouched scanner registration without revisions or source links may be absorbed during relinking. Manual registrations and edited cards are protected. The register flags duplicate release names before submission. Rename one of the files and relink it before issuing both.

Use the **State** filter to find documents in preparation (no submission yet), changed exports (different from the last submission), revisions in review, shared revisions and published revisions. A missing working file stays registered. Changes and missing files reflect the latest successful export scan. Select **Submit revision** on a stable export in the register to start a review. Registering a file alone sends no review notification.

- Open the card to set the number, title, type, location and responsible designer. Discipline follows the WIP folder. Editing requires working access. A user with only revision access sees the metadata of the newest revision they may read. Search by label, title, location, filename, responsible person or UUID. Filtering by state uses the corresponding revision's metadata.
- On an export card, select a registered source in the same project, stage and discipline. One source, such as a PLN, can have several independently versioned outputs. A reference can also link to one exact accessible shared or published revision in another stage of the same project.
- **Relink a moved or renamed file** updates the working path in MariaDB after checking the new path on Synology. It must remain in the same stage, discipline and working area (ordinary WIP or export), keep the extension and have no existing registration. The UUID, history, protected contents and release names remain intact. Relinking does not move bytes on the NAS.
- Each new submission records the document metadata at that time. Pre-migration revisions use their stored filenames as fallback labels. Editing metadata alone never changes a release or creates a new revision.

## Document annotations and BCF export

The main **Annotations** tab counts open discussions across all readable revisions in the project, including earlier revisions and other stages. Site users can reach the same list from **Authorized for construction**, limited to revisions they can read. The list starts with open discussions. Filter by state or stage, or search for a file, comment, reply or author. WIP and Register revision buttons count open discussions on that revision. Replies never increase these counts.

Select a row to open the discussion on its revision. Each card shows the author, date and comment. Expand **Replies** to see the conversation, newest first. Cards follow the latest activity. In active projects and stages, users with working access and the assigned reviewer can reply, resolve or reopen a discussion. **Cancel reply** discards the unsent draft. Changing the discussion state leaves the review decision unchanged.

The filter beside **Export BCF** controls both cards and pins. The default is open discussions. A link to a specific resolved discussion selects the resolved filter. Open pins are blue and turn red when selected. Select the same pin or card again to clear the selection. Resolved pins and cards stay grey and have a green status badge.

Open a pending revision in **My reviews**. In the **Annotations** tab choose **New annotation**. Click the drawing, image or a surface of the submitted IFC or IFCZIP model, enter a comment beside the preview and choose **Save annotation**. Use **Move pin** to adjust the location before saving. Repeat for each issue. Each save records a separate review comment and uses the existing comment notification rules.

While you can still decide the review, open **⋮** on your own annotation to edit its text, move the pin or confirm removal. When placing or moving a pin, click as many times as needed. **Save annotation** records only the last position and snapshot. **Esc** cancels the entire edit, including text changes, and closes the editor. Edits and moves preserve the pin number and BCF topic ID. Removed pins disappear from the document and future exports. Their numbers stay reserved and previous entries remain in **History**.

**Decision** contains the review or publication form for eligible users. **Details** shows document metadata and the available administrative actions. **History** lists review events in order. Switching tabs preserves drafts on the open page. Save annotations before submitting a final decision.

Select a pin to read it. Use **Annotations** or **Show on document** in the review history to jump to a different page or focus a model point. PDF coordinates are relative to the displayed page. Model coordinates are in metres in the original IFC coordinate system. Marking a model isolates the submitted revision so other coordination layers stay out of the snapshot. Anyone who can read the revision can see its comments, pins and replies. The full decision history and BCF export are restricted to review participants. A new revision starts without pins.

**Export BCF** downloads a [BCF XML 2.1](https://github.com/buildingSMART/BCF-XML/tree/release_2_1) archive with one topic per marked comment. Topic IDs remain stable across downloads. Each topic includes the revision, author, date, comment, replies, status and location. The display filter does not restrict the export. IFC topics include a perspective viewpoint focused on the point, the section plane if active and the element GlobalId when available. Open the corresponding model in the receiving application. For PDFs and images the topic describes the page and percentages from the top left. With PHP GD enabled, the archive also contains a marked PNG snapshot for each new annotation. The original documents and unmarked comments are excluded. The downloaded archive contains internal information.

Apply the CDE migration `20261229090000` before using the feature. Back up the nullable `anchor` and `snapshot` fields with `cde_review_events`.

## PDF preview and reviews

Document cards request a first-page PNG for PDFs. Install Poppler's `pdftoppm` alongside `pdftotext` or set `Poppler.pdftoppm` to its full path. If rendering fails, the browser falls back to PDF.js. JPG, JPEG, JFIF, PNG, GIF, WebP, BMP and AVIF use PHP GD for thumbnails with a browser fallback. WIP and revision views can also display these images directly, subject to browser codec support.

Opening an IFC or IFCZIP preview captures the first fitted view of the primary model. The viewer sends a PNG of at most 480 pixels on its longest side using a short-lived ticket. The server validates and re-encodes the image with GD. Captures are private to the user who generated them. Until a capture is available, the document card offers a direct link to open the model without downloading it in the background.

The server caches successful thumbnails in `tmp/cache/cde_thumbnails` for one day. Each request checks access and compares the live WIP size and modification time or the stored revision checksum. Use `bin/cake cache clear cde_thumbnails` to clear the images, for example after restoring WIP files with unchanged sizes and timestamps.

Select a filename to open its working copy or the exact listed revision. PDFs open in the local PDF.js reader. Other formats show a **Download file** button without fetching the contents automatically. The reader and the download use the same permission checks. A working preview can change. A review always reads the checksum-verified snapshot from protected storage. Archived copies display a warning. A currently published revision stays current even when a newer revision is in review or shared. The reader loads the entire PDF and renders one page at a time. Use the download link for unsupported or password-protected PDFs.

In **Stages and disciplines**, turn on independent review to prevent the submitter from approving sharing or publication, including direct publication. The default allows self-approval. Assign a different reviewer or leave the review for another coordinator. Once rejected, returned or fully withdrawn, the latest content can be submitted again for the same purpose as a new revision. A pending review or a current release still blocks a duplicate.

1. Choose a reviewer when submitting a working file or stable export, or leave it with the project coordinators. Only active eligible users in the project and stage appear. Existing unassigned submissions are available to managers and administrators. They can reassign an open review from the revision page.
2. **My reviews** shows pending submissions in the selected stage assigned to the signed-in user. Managers and administrators also see unassigned work. A reviewer can access assigned snapshots and current releases without WIP access. Reassignment removes the previous assignment's access.
3. Open a revision to see its purpose, author, timestamps, state and checksum. Add comments without closing the review. Return for correction or reject with a required reason. Both decisions close that review and block release. Submit changed content from WIP or the register to start a new review. Earlier snapshots, comments and decisions remain available in history. A newer submission supersedes an earlier pending review.
4. Select **Approve for sharing** to update Shared. Managers and administrators can then authorize publication of the current shared revision. Alternatively, a manager or administrator handling an unassigned review or a review assigned to them can select **Approve for publication** and **Save review**. This publishes the protected snapshot and closes the review without changing Shared. An older shared revision cannot replace a current newer publication. After revocation, publishing an older shared drawing requires acknowledgment of the newer publication number and, for construction, a separate construction confirmation. Assignments, comments and decisions are recorded against the revision with actor and time. Only users with working access and the assigned reviewer can see the internal decision history. Readers of a release can see its authorization details.

## Public download links

In **Shared**, project managers and administrators can open the row menu and choose **Public link → Create public link → Copy link**. Anyone with the URL can download the verified file without signing in. The same URL follows each new approval for sharing. Pending revisions, WIP edits and separate publication decisions leave the download unchanged.

**Revoke public link** keeps the document in Shared. Withdrawing it from Shared also invalidates the link. Creating a link again produces a different URL. Downloads require an active project and stage with the document's discipline enabled. The audit trail records link creation, revocation and anonymous downloads. Configure the public HTTPS address in `App.fullBaseUrl` and treat URLs in access logs as sensitive.

## Withdrawing releases

Use the row menu in **Shared** or **Published**, or open the revision. In an active stage, project managers and administrators can withdraw either release. A reviewer can withdraw their own sharing decision. Revoking publication requires a reason. The internal review history records the decision, time, actor and reason. Release recipients receive a notice through the existing notification queue without the internal comment or a file link.

Withdrawal clears only the selected release. It keeps the original approval, protected revision, receipts and the other release. It never restores an earlier version. When neither release remains, the revision appears in **Archive** for authorized readers. Revocation ends site access and printed QR codes show a warning. Previously downloaded files and paper copies remain with their recipients.

The service account needs permission to move verified release copies into `_CDE_STORAGE/_WITHDRAWN/<revision UUID>/<channel>`. Restrict this folder like the other protected storage. If File Station is unavailable or the mirror differs from the snapshot, CDE still withdraws access, warns the operator and logs the failed move. Immediately restrict access to the affected SMB copy and reconcile it with the audit log before issuing a replacement. The integrity check reports remaining live copies without an active release.

## Purpose and permitted use

The submission form offers stage-specific purposes. DPP adds project conditions, DGD opinions and permit, PZI tender and construction, and PID as-built verification, occupancy and handover. Coordination, review and reference are available in every stage. A release to Shared allows coordination. Publication grants the submitted purpose. A PZI construction release requires the manager's explicit confirmation. Site viewers only see the current published PZI revision with that grant. Publishing a later tender therefore removes the earlier construction release from site access. A later working or shared revision on its own does not.

Existing free-text purposes are preserved and grant no site access. In the register use **Reissue for another purpose** to submit identical content under a new purpose. This makes a new immutable snapshot and starts review again. It cannot change a previous authorization. Portal restrictions do not change NAS permissions. Do not give site-only users direct SMB access to a mixed-purpose Published folder.

## Notifications and audit trail

The **Notifications** bell in the header shows relevant notices for the signed-in user and stage. A review request goes to the assigned reviewer or, when unassigned, the coordinators. Comments and negative decisions notify the submitter and responsible designer with working access. New shared and published releases notify eligible stage readers, including readers of revised references. References keep their original revision ID. The actor is excluded. Each notification links to an authenticated revision. The application does not send files, private comments or NAS links by email.

The bell counts unread items for this stage. Opening the feed marks the displayed notices as read. This is separate from mail delivery and publication acknowledgement. Discussion notices link to the original comment. Replies and status changes notify eligible authors and responsible designers, plus the assigned reviewer or the coordinators for unassigned reviews. Migration `20261230110000` adds the read timestamp and the discussion link to the activity log and notification tables.

Schedule `bin/cake cde notify` every minute with the [supplied timer](../../README.md#cde-scheduled-tasks) after configuring the default CakePHP mail transport, `App.fromEmail` and the trusted public `App.fullBaseUrl` in the CLI environment. The command processes up to 100 due messages per run and rechecks access before delivery. Obsolete notices are skipped. Delivery failures retry with increasing delays up to five attempts. A worker claim expires after 15 minutes. A crash after SMTP acceptance but before marking a message sent can result in a duplicate. Stop the worker during restores and review the queue before resuming.

Publication recipients can acknowledge receipt on the exact revision page. Managers can inspect the recipient list, sending status and receipt time. Acknowledgement does not authorize or modify a revision. Managers and administrators can open **Project settings → Audit trail** for the selected stage. It records registration, metadata changes, relinks, uploads, review events, releases, receipt and successful portal file responses. A download entry means the application prepared the response. It cannot certify transfer completion, reading, or SMB activity. The log starts at deployment. Earlier review decisions remain on the revision card. Include `cde_activity_logs` and `cde_notifications` in the same backup as the revision tables.

## Direct submission from WIP

Open the context menu on an individual WIP file and select **Submit revision**. Choose the purpose and reviewer. The portal checks size and modification time against the listing before and after the read, hashes the resulting stream and verifies the protected snapshot. The user should finish saving before submission. The explicit action does not move the file or index other WIP files. An overwrite in WIP after submission leaves the review, published copy and all earlier revisions intact. Submission from the register checks the current file against the scanned SHA-256. A repeated submission of the same bytes for the same purpose is blocked.

The status links on WIP and register rows identify the formal revisions currently under review, shared or published. These can be different revisions. They do not assert that the current WIP bytes match a release.

## Integrity and stage transitions

Run `bin/cake cde verify` for all linked projects or add one project UUID. Schedule during low traffic. The [supplied timer](../../README.md#cde-scheduled-tasks) runs nightly at 02:30. Administrators may also use **Storage and synchronization → Verify files**. The report checks SHA-256 and size for protected copies and both current release mirrors, revision pointers, missing files and unexpected files. It excludes the separate WIP trash area. The report contains up to 100 example issues. A large project can exceed a web request timeout. Use the command for full checks. Check incomplete or concurrent runs again before investigating discrepancies. Do not repair a mismatch by overwriting protected storage. Restore matching database and NAS backups in isolation and reconcile the issue first. Install the updated [DSM agent](nas/README.md) to report protected folder ACLs.

Inactive linked projects remain readable to authorized members through existing links. Portal writes and automatic export scans are disabled. Disabling a stage preserves its settings for reactivation. Use Completed for stages with current releases. Removing these stages is blocked.

**Stages and disciplines** includes planned, active, on hold and completed. Existing stages default to active. Other states are read-only for file and review changes. They are excluded from managed WIP grants on the next applied sync. Existing SMB permissions outside the managed sync require separate administration. IDZ, IDP and PZR are optional templates. **Use in another stage** on a shared or published revision lets a coordinator pin a reference in the target stage's project information, or start a separate registered WIP document with a verified copy. The source remains recorded on its card. Source access is rechecked when following a link.

## Construction and models

**Construction site** shows only current PZI releases explicitly authorized for construction. Each such revision has a downloadable QR code in its review details. Use a configured public HTTPS base URL reachable by the field team before printing. The code targets a sign-in protected check of that exact revision. A superseded code warns and points to the current authorized revision if one exists. Verification requires a connection. No outdated document download is granted by a QR link.

Open an IFC or single-model IFCZIP from WIP or a revision. The local web-ifc and Three.js viewer supports orbit, zoom, element selection, property sets, axis sections, and additional accessible shared or published layers in the same stage. Layers assume compatible project coordinates. The browser needs WebGL 2 and sufficient memory. Compressed models are limited to 256 MiB uncompressed. Run `npm run build:ifc` after updating the viewer sources or dependencies. Serve JavaScript modules and WASM from the same origin. Run `node plugins/Cde/tests/ifc.mjs` to check geometry and properties.

Colours are always enhanced. **Show edges** is on by default. **Translucent** can be combined with edges and a section. Choose X, Y or Z, adjust the section position and reverse the direction to see the other side.

Frame the model before choosing **Distance** or **Area**. The camera stays fixed while measuring. The pointer snaps to visible vertices (square) and edge midpoints (triangle), even when edges are hidden. Elsewhere it picks the surface under the pointer. Select two points for a 3D distance in metres. For an area in square metres, select corners in order on one plane, then click the first point, press Enter or select **Finish**. The outline may be concave and must not cross itself.

**Undo** removes the last point or the last completed measurement. Esc cancels the current outline and returns to orbit, keeping completed measurements. **Clear** removes all measurements and exits measuring. Measurements are temporary and reset when the set of visible models changes.

Select **Walk** or press **R** to start 1.65 m above the nearest surface below the camera, or above project elevation zero if no surface is found. During a walk, **R** resets only the eye height, preserving the direction and tilt of the view.

Click a visible floor to move towards it. Drag to look around. Move with WASD or the arrow keys, hold Shift to move faster and use Q to raise or E to lower the camera. Touch controls are also available. Walking follows floors and climbs steps up to 40 cm. Doors, windows and their nested IFC parts remain visible and allow passage. Align the camera with the opening to cross a window sill. The viewer also recognises horizontal sills in walls exported as proxies without a separate window. Solid walls and lintels still block movement.

Select **Orbit** or press Esc to keep the current camera position and direction. Orbit pivots around the surface at the centre of the view, or 3 m ahead if the centre is empty. **Default view** frames all visible models and restores the original field of view.

## Development

The standalone layout uses selected Pico CSS Sass modules. Run `npm ci` and `npm run build:cde` to rebuild `webroot/css/portal.css` from `webroot/sass/portal.scss` within the plugin. The normal `npm run build:css` includes this build. Run `npm run lint:css` and `vendor/bin/phpunit plugins/Cde/tests plugins/Projects/tests`. The integration tests use a mock HTTP client and the application's test database.
