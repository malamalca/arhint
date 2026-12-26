-- Run this single read-only statement on a pre-upgrade database copy.
-- Copy the result grid, including zeros. No table exports or customer data are needed.
-- Compute the three counter checks in one pass, then return one row per check on MySQL 5.7.
SELECT labels.check_name, CASE labels.n
    WHEN 1 THEN totals.missing
    WHEN 2 THEN totals.mismatched
    WHEN 3 THEN totals.behind
END AS findings
FROM (
    SELECT COUNT(CASE WHEN c.id IS NULL THEN 1 END) AS missing,
           COUNT(CASE WHEN c.id IS NOT NULL AND
               (NOT (r.owner_id <=> c.owner_id) OR NOT (LOWER(r.kind) <=> LOWER(c.kind))) THEN 1 END) AS mismatched,
           COUNT(DISTINCT CASE WHEN YEAR(r.dat_issue) = YEAR(CURRENT_DATE) AND c.counter < r.counter
               THEN r.counter_id END) AS behind
    FROM (
        SELECT 'Invoices' AS kind, owner_id, counter_id, counter, dat_issue FROM invoices
        UNION ALL SELECT 'Documents', owner_id, counter_id, counter, dat_issue FROM documents
        UNION ALL SELECT 'TravelOrders', owner_id, counter_id, counter, dat_issue FROM travel_orders
    ) r LEFT JOIN documents_counters c ON c.id = r.counter_id
) totals
CROSS JOIN (
    SELECT 1 AS n, '01_missing_counter' AS check_name
    UNION ALL SELECT 2, '02_counter_owner_or_kind'
    UNION ALL SELECT 3, '03_counters_behind_this_year'
) labels
UNION ALL SELECT '04_repeated_numbers_by_issue_year', COUNT(*) FROM (
    SELECT 1 FROM (
        SELECT 'Invoices' AS kind, counter_id, counter, dat_issue FROM invoices
        UNION ALL SELECT 'Documents', counter_id, counter, dat_issue FROM documents
        UNION ALL SELECT 'TravelOrders', counter_id, counter, dat_issue FROM travel_orders
    ) r GROUP BY kind, counter_id, YEAR(dat_issue), counter HAVING COUNT(*) > 1
) duplicate_groups
UNION ALL SELECT '05_check_amounts', COUNT(*) FROM invoices i LEFT JOIN (
    SELECT invoice_id, SUM(base) AS net, SUM(ROUND(base * vat_percent / 100, 2)) AS vat
    FROM invoices_taxes GROUP BY invoice_id
) b ON i.id = b.invoice_id
    WHERE i.total IS NULL OR i.net_total IS NULL OR ABS(b.net - i.net_total) >= 0.01
       OR ABS(b.net + IF(i.inversed_tax, 0, b.vat) - i.total) >= 0.01
UNION ALL SELECT '06_orphan_items', COUNT(*) FROM invoices_items t LEFT JOIN invoices i ON i.id = t.invoice_id
    WHERE i.id IS NULL
UNION ALL SELECT '07_orphan_taxes', COUNT(*) FROM invoices_taxes t LEFT JOIN invoices i ON i.id = t.invoice_id
    WHERE i.id IS NULL
UNION ALL SELECT '08_orphan_confirmations', COUNT(*) FROM invoices_tax_confirmations t
    LEFT JOIN invoices i ON i.id = t.invoice_id WHERE i.id IS NULL
UNION ALL SELECT '09_inconsistent_link_groups', COUNT(*) FROM (
    SELECT l.link_id FROM documents_links l
    LEFT JOIN invoices i ON l.model = 'Invoice' AND i.id = l.document_id
    LEFT JOIN documents d ON l.model = 'Document' AND d.id = l.document_id
    LEFT JOIN travel_orders t ON l.model = 'TravelOrder' AND t.id = l.document_id
    GROUP BY l.link_id HAVING COUNT(*) < 2 OR COUNT(*) <> COUNT(DISTINCT l.model, l.document_id)
        OR COUNT(COALESCE(i.id, d.id, t.id)) < COUNT(*)
        OR COUNT(DISTINCT COALESCE(i.owner_id, d.owner_id, t.owner_id)) > 1
) bad_links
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
