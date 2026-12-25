-- Run this single read-only statement on a pre-upgrade database copy.
-- Copy the result grid, including zeros. No table exports or customer data are needed.
WITH records AS (
    SELECT 'Invoices' AS kind, id, owner_id, counter_id, counter, dat_issue FROM invoices
    UNION ALL SELECT 'Documents', id, owner_id, counter_id, counter, dat_issue FROM documents
    UNION ALL SELECT 'TravelOrders', id, owner_id, counter_id, counter, dat_issue FROM travel_orders
), checked AS (
    SELECT r.*, c.id AS matched, c.owner_id AS counter_owner, c.kind AS counter_kind, c.counter AS last_number
    FROM records r LEFT JOIN documents_counters c ON c.id = r.counter_id
), duplicate_groups AS (
    SELECT kind, counter_id, YEAR(dat_issue), counter
    FROM records GROUP BY kind, counter_id, YEAR(dat_issue), counter HAVING COUNT(*) > 1
), breakdown AS (
    SELECT invoice_id, SUM(base) AS net, SUM(ROUND(base * vat_percent / 100, 2)) AS vat
    FROM invoices_taxes GROUP BY invoice_id
), bad_links AS (
    SELECT l.link_id FROM documents_links l
    LEFT JOIN invoices i ON l.model = 'Invoice' AND i.id = l.document_id
    LEFT JOIN documents d ON l.model = 'Document' AND d.id = l.document_id
    LEFT JOIN travel_orders t ON l.model = 'TravelOrder' AND t.id = l.document_id
    GROUP BY l.link_id HAVING COUNT(*) < 2 OR COUNT(*) <> COUNT(DISTINCT l.model, l.document_id)
        OR COUNT(COALESCE(i.id, d.id, t.id)) < COUNT(*)
        OR COUNT(DISTINCT COALESCE(i.owner_id, d.owner_id, t.owner_id)) > 1
)
SELECT '01_missing_counter' AS check_name, COUNT(*) AS findings FROM checked WHERE matched IS NULL
UNION ALL SELECT '02_counter_owner_or_kind', COUNT(*) FROM checked WHERE matched IS NOT NULL
    AND (NOT (owner_id <=> counter_owner) OR NOT (LOWER(kind) <=> LOWER(counter_kind)))
UNION ALL SELECT '03_counters_behind_this_year', COUNT(DISTINCT counter_id) FROM checked
    WHERE YEAR(dat_issue) = YEAR(CURRENT_DATE) AND last_number < counter
UNION ALL SELECT '04_repeated_numbers_by_issue_year', COUNT(*) FROM duplicate_groups
UNION ALL SELECT '05_check_amounts', COUNT(*) FROM invoices i LEFT JOIN breakdown b ON i.id = b.invoice_id
    WHERE i.total IS NULL OR i.net_total IS NULL OR ABS(b.net - i.net_total) >= 0.01
       OR ABS(b.net + IF(i.inversed_tax, 0, b.vat) - i.total) >= 0.01
UNION ALL SELECT '06_orphan_items', COUNT(*) FROM invoices_items t LEFT JOIN invoices i ON i.id = t.invoice_id
    WHERE i.id IS NULL
UNION ALL SELECT '07_orphan_taxes', COUNT(*) FROM invoices_taxes t LEFT JOIN invoices i ON i.id = t.invoice_id
    WHERE i.id IS NULL
UNION ALL SELECT '08_orphan_confirmations', COUNT(*) FROM invoices_tax_confirmations t
    LEFT JOIN invoices i ON i.id = t.invoice_id WHERE i.id IS NULL
UNION ALL SELECT '09_inconsistent_link_groups', COUNT(*) FROM bad_links
UNION ALL SELECT '10_orphan_attachments', COUNT(*) FROM attachments a
    LEFT JOIN invoices i ON a.model = 'Invoice' AND i.id = a.foreign_id
    LEFT JOIN documents d ON a.model = 'Document' AND d.id = a.foreign_id
    WHERE a.model IN ('Invoice', 'Document') AND COALESCE(i.id, d.id) IS NULL
UNION ALL SELECT '11_ambiguous_client_parents', COUNT(*) FROM documents_clients c
    JOIN invoices i ON i.id = c.document_id JOIN documents d ON d.id = c.document_id
    WHERE c.kind IN ('II','IV')
UNION ALL SELECT '12_unconfirmed_invoices', COUNT(*) FROM invoices_tax_confirmations c
    JOIN invoices i ON i.id = c.invoice_id WHERE c.eor IS NULL OR c.eor = ''
UNION ALL SELECT '13_check_confirmation_xml', COUNT(*) FROM invoices i
    JOIN invoices_tax_confirmations c ON i.id = c.invoice_id
    WHERE c.last_request IS NULL
       OR LOCATE(CONCAT('InvoiceNumber>', i.counter, '<'), c.last_request) = 0
       OR LOCATE(CONCAT('InvoiceAmount>', CAST(i.total AS DECIMAL(17, 2)), '<'), c.last_request) = 0
ORDER BY check_name;
