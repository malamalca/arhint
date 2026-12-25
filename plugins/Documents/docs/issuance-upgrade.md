# Documents upgrade

## Check a database copy

Start with [the summary query](issuance-summary.sql) on a recent pre-upgrade copy. In phpMyAdmin select the database, open SQL, run the statement and copy the result grid. An SQL export of a table contains actual records and can include private business data.

Use [the grouped follow-up](issuance-follow-up.sql) to classify nonzero counts. The amount groups partition the flagged invoices. The other sections can refer to the same parent IDs, so adding them together would overstate the number of affected records. Use [the detailed queries](issuance-audit.sql) locally to locate individual records.

| Check | Action before resuming writes |
| --- | --- |
| Missing counter | Restore the correct parent from trusted records before adding the foreign keys. A dangling reference blocks migration. |
| Owner or kind mismatch | Compare both owners and the original counter assignment. For a shared ID, check whether a historical conversion left a copy in each table. Reassigning a whole counter could change unrelated records. |
| Current counter behind or repeated sequence | Compare the printed numbers, counter masks, issue and creation dates, original PDFs, and fiscal evidence. The issue year only approximates the allocation year. Preserve issued numbers and verify the next unused position. |
| Amounts | Compare stored totals with original files, line-level VAT and grouped tax calculations. Determine which rounding was used. Keep any correction separate from the original signed or confirmed invoice. |
| Orphan fiscal record | Preserve the request, response, identifiers and timestamps. Look up the original invoice ID in backups and API request records. Reconcile linked rows before considering recovery. Never resubmit just because the parent is missing. |
| Orphan items, taxes, attachments or links | Inventory and reconcile by parent ID, including any historical copies and uploaded files. Retain the evidence while establishing which parent owns each record. |
| Shared invoice and document IDs | Check each party's model and role. A party for each model may be correct. The migration leaves ambiguous pairs unchanged. |
| Unconfirmed or mismatched XML | Compare the original request, confirmation, and invoice in the same environment. An XML format difference alone can cause a flag. |

[The local recovery query](issuance-recovery.sql) shows missing invoice IDs, timestamps, sequence and amount hints and counts of related records. Keep the result inside the organization. Search an isolated backup for the exact ID, verify the issuer, counter, amount, dates, EOR and ZOI against the original evidence, and check for a surviving invoice with matching confirmation data. If a parent is recoverable, rehearse restoring only the verified missing data with its original IDs in a disconnected copy. Preserve the existing confirmation and request mapping. Do not send an issuance request, rerun fiscal confirmation or reuse the number as a recovery method.

Record the disposition of each exception, rerun the checks, and rehearse the upgrade and rollback on a copy first. A clean foreign-key check alone does not establish that the business data is correct.

## Deployment

Back up the database and uploaded files, pause document writers and the mail job, and run `bin/cake migrations migrate -p Documents` from the application root. Deploy the application and its JavaScript together. Confirm the three counter foreign keys, unique indexes, prepaid and internal_note columns, invoice history and mail journal before resuming writes. Use the same database connection for all tables involved in issuing a document. The allocator and mail journal use MySQL or MariaDB locking semantics.

## Automatic orphan cleanup

The Documents migration `20261225210300` moves invoice lines, taxes and confirmations with no invoice, Invoice and Document attachment metadata with no matching parent, and broken link memberships into five `documents_orphan_20261225_*` archive tables. It checks each link against its declared Invoice, Document or TravelOrder parent. A group with one surviving member loses that membership too. The parent stays in place. Groups with at least two surviving members keep those links.

The migration requires InnoDB. Keep writes paused and protect the archive tables like the original invoice data. They include any orphaned fiscal XML, EOR and ZOI. The cleanup leaves uploaded files, client records, API retry keys and original document numbers untouched. It never contacts the tax service.

Rerun [the summary query](issuance-summary.sql) after migration. Checks 06, 07, 08 and 10 should be zero. Review any remaining groups in check 09 for duplicate memberships, unsupported models or different owners. The migration does not resolve those conflicts.

To undo this cleanup while it is the latest Documents migration, run `bin/cake migrations rollback -p Documents -t 20261225210200` with writers paused. Rollback restores the original rows and then drops the archives. A key collision stops the restore without overwriting newer rows. Resolve the conflict before retrying.

## Numbering and confirmation

New allocations use the server calendar year used by the number mask. Resetting the same counter within that year cannot reuse an allocated sequence. The application does not reset counters automatically. Historical allocation years are unknown and stay NULL. Before resuming, check each active counter against the last number issued in the current period, including manual allocations. Review other reset schedules before deploying.

The SeparateInvoiceNotesAndClients migration corrects the legacy Invoice default on parties belonging only to a Document. Review overlapping IDs in the audit before deploying. The migration leaves those parties with their existing discriminator.

A submitted or signed invoice cannot be deleted or have its parties, lines, printed description, taxes or links changed. Private notes now use internal_note. A confirmed invoice may receive its first pair of document signatures through the signing action. A used counter cannot change kind or direction. Record a correction separately and retain the original. The invoice_history table records permitted note and project changes as well as previous failed submissions before a retry. Treat these snapshots as sensitive invoice data. A 502 response can include an already stored invoice. For an uncertain result, retry using the original idempotency key and payload as described in [the API notes](api-invoices.md). Investigate explicit rejections before retrying. Unkeyed requests reuse an unresolved identical submission until PDF success. Only a client-supplied key covers a response lost after successful rendering. Preserve a unique key per order across deployments. Check pending confirmations after any interrupted deployment. A network timeout does not establish whether the remote service accepted the submission.

## Imports and delivery

Reopen old forms after deployment. Pending imports use a separate user and counter token for each tab and expire after 24 hours. Old pending sessions cannot be reused. Expired PDFs are cleared on subsequent imports. Mail import requires IMAP UIDVALIDITY. Failed attempts wait five minutes. Keep the journal when restarting a job, including for previously imported documents that have since been deleted.

Multiple XML documents download as a ZIP with one XML file per entry. Single XML and SEPA files keep their formats. Batch HTML renders documents separately. Enable PHP zip support. Payment exports use the outstanding amount after prepayments. SEPA includes only positive balances marked for manual payment. Check any declared received totals that differ from the VAT breakdown, especially rounding differences.

## Website compatibility

Keep HTTP Basic, the same issued counter and the original XML bytes for retries. Before deployment, run anonymized orders from each integration against staging with the intended PDF renderer and simulated FURS. Compare line discounts, tax, gross, amount due, reference and due date. Include an older paid order, an interrupted request, a replay and two identical but distinct orders. When no due date is provided, the API preserves the old eight-day fallback for zero-day counters. Supply a due date explicitly for same-day payment.

## Verification

Run the following checks from the repository root. PHPUnit uses the configured test database and resets its fixtures. Run one PHPUnit process at a time per test database. The suite includes a second connection that verifies the allocation lock, simulated FURS responses and a mail journal retry. No live mailbox or tax certificate is required for these checks.

```powershell
php vendor/bin/phpunit plugins/Documents/tests/TestCase tests/TestCase/Controller/AttachmentsControllerTest.php tests/TestCase/Model/Table/LogsTableTest.php
node plugins/Documents/tests/js/invoiceRows.test.js
php vendor/bin/phpstan analyse plugins/Documents/src --memory-limit=1G
```

For a deployment smoke test in staging, open two separate invoice imports and save them in reverse order. Check the original filenames and contents on both records. Remove the first row in each invoice editor, add two rows and verify all values after reloading. Open an invoice batch ZIP and confirm that the receiving system accepts each XML file individually.
