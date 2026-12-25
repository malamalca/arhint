-- Read only. Run against a copy before upgrading. Issue year is a proxy for legacy allocation year.
WITH records AS (
    SELECT 'Invoices' AS kind, id, owner_id, counter_id, counter, dat_issue FROM invoices
    UNION ALL SELECT 'Documents', id, owner_id, counter_id, counter, dat_issue FROM documents
    UNION ALL SELECT 'TravelOrders', id, owner_id, counter_id, counter, dat_issue FROM travel_orders
)
SELECT r.kind, r.counter_id, YEAR(r.dat_issue) AS issue_year, r.counter, COUNT(*) AS uses_of_number,
       GROUP_CONCAT(r.id ORDER BY r.id) AS record_ids
FROM records r LEFT JOIN documents_counters c ON c.id = r.counter_id
GROUP BY r.kind, r.counter_id, YEAR(r.dat_issue), r.counter
HAVING COUNT(*) > 1 OR MIN(c.id) IS NULL OR MIN(c.owner_id = r.owner_id) = 0
    OR MIN(LOWER(c.kind) = LOWER(r.kind)) = 0
    OR (issue_year = YEAR(CURRENT_DATE) AND MAX(c.counter) < r.counter);

SELECT i.id, i.net_total, i.total, t.net, t.vat
FROM invoices i LEFT JOIN (
    SELECT invoice_id, SUM(base) AS net, SUM(ROUND(base * vat_percent / 100, 2)) AS vat
    FROM invoices_taxes GROUP BY invoice_id
) t ON i.id = t.invoice_id
WHERE i.total IS NULL OR i.net_total IS NULL OR ABS(t.net - i.net_total) >= 0.01
   OR ABS(t.net + IF(i.inversed_tax, 0, t.vat) - i.total) >= 0.01;

SELECT 'items' AS source, t.id, t.invoice_id FROM invoices_items t LEFT JOIN invoices i ON i.id = t.invoice_id WHERE i.id IS NULL
UNION ALL SELECT 'taxes', t.id, t.invoice_id FROM invoices_taxes t LEFT JOIN invoices i ON i.id = t.invoice_id WHERE i.id IS NULL
UNION ALL SELECT 'confirmations', t.id, t.invoice_id FROM invoices_tax_confirmations t LEFT JOIN invoices i ON i.id = t.invoice_id WHERE i.id IS NULL;

SELECT l.link_id, COUNT(*) AS members, COUNT(DISTINCT l.model, l.document_id) AS distinct_members
FROM documents_links l
LEFT JOIN invoices i ON l.model = 'Invoice' AND i.id = l.document_id
LEFT JOIN documents d ON l.model = 'Document' AND d.id = l.document_id
LEFT JOIN travel_orders t ON l.model = 'TravelOrder' AND t.id = l.document_id
GROUP BY l.link_id HAVING members < 2 OR members <> distinct_members
    OR COUNT(COALESCE(i.id, d.id, t.id)) < members OR COUNT(DISTINCT COALESCE(i.owner_id, d.owner_id, t.owner_id)) > 1;

SELECT a.id, a.model, a.foreign_id FROM attachments a
LEFT JOIN invoices i ON a.model = 'Invoice' AND i.id = a.foreign_id
LEFT JOIN documents d ON a.model = 'Document' AND d.id = a.foreign_id
WHERE a.model IN ('Invoice', 'Document') AND COALESCE(i.id, d.id) IS NULL;

-- Check these overlaps manually. The migration cannot infer the party's model
-- when both types of parent share the same historical ID.
SELECT c.id, c.document_id, c.model, c.kind
FROM documents_clients c
JOIN invoices i ON i.id = c.document_id
JOIN documents d ON d.id = c.document_id
WHERE c.kind IN ('II', 'IV');

-- Flag pending confirmations, missing XML and discrepancies against the stored FURS request.
-- Prefix or format variations can produce false positives. Compare the original XML before acting.
SELECT i.id, i.counter, i.total, c.error_code FROM invoices i
JOIN invoices_tax_confirmations c ON i.id = c.invoice_id
WHERE c.eor IS NULL OR c.last_request IS NULL
   OR LOCATE(CONCAT('InvoiceNumber>', i.counter, '<'), c.last_request) = 0
   OR LOCATE(CONCAT('InvoiceAmount>', CAST(i.total AS DECIMAL(17, 2)), '<'), c.last_request) = 0;
