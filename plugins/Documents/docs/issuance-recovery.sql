-- Local investigation only. Run on a pre-upgrade copy. Keep the IDs and amounts private.
-- Search the backup for invoices.id = missing_invoice_id. Never POST this order again.
-- XML fields are hints for matching the original document. Verify them against the saved request.
WITH missing AS (
    SELECT f.* FROM invoices_tax_confirmations f
    LEFT JOIN invoices i ON i.id = f.invoice_id
    WHERE i.id IS NULL
)
SELECT f.invoice_id AS missing_invoice_id, f.id AS confirmation_id, f.issued_at,
       f.bp_no, f.device_no,
       CASE WHEN LOCATE('InvoiceNumber>', f.last_request) > 0
            THEN SUBSTRING_INDEX(SUBSTRING(f.last_request, LOCATE('InvoiceNumber>', f.last_request) + LENGTH('InvoiceNumber>')), '<', 1)
       END AS xml_sequence_hint,
       CASE WHEN LOCATE('InvoiceAmount>', f.last_request) > 0
            THEN SUBSTRING_INDEX(SUBSTRING(f.last_request, LOCATE('InvoiceAmount>', f.last_request) + LENGTH('InvoiceAmount>')), '<', 1)
       END AS xml_amount_hint,
       (SELECT COUNT(*) FROM invoices_items l WHERE l.invoice_id = f.invoice_id) AS items_found,
       (SELECT COUNT(*) FROM invoices_taxes t WHERE t.invoice_id = f.invoice_id) AS taxes_found,
       (SELECT COUNT(*) FROM documents_clients c WHERE c.model = 'Invoice' AND c.document_id = f.invoice_id) AS parties_found,
       (SELECT COUNT(*) FROM attachments a WHERE a.model = 'Invoice' AND a.foreign_id = f.invoice_id) AS files_indexed,
       (SELECT COUNT(*) FROM documents_links l WHERE l.model = 'Invoice' AND l.document_id = f.invoice_id) AS links_found,
       (SELECT COUNT(*) FROM documents_api_requests r WHERE r.invoice_id = f.invoice_id) AS api_keys_found,
       (SELECT COUNT(*) FROM documents d WHERE d.id = f.invoice_id) AS same_id_in_documents,
       (SELECT COUNT(*) FROM invoices_tax_confirmations other_f
            JOIN invoices other_i ON other_i.id = other_f.invoice_id
            WHERE (other_f.eor = f.eor AND NULLIF(f.eor, '') IS NOT NULL)
               OR (other_f.zoi = f.zoi AND NULLIF(f.zoi, '') IS NOT NULL)) AS matching_confirmations_with_parent
FROM missing f ORDER BY f.issued_at;
