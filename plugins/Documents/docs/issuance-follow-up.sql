-- One read-only result grid. Counts only. Run against the same pre-upgrade copy.
-- A group can appear in more than one section. The 05 rows partition the amount flags.
SELECT '02_counter' AS area, CONCAT(kind, ' / ', reason, ' / ', overlap_status) AS detail, COUNT(*) AS findings
FROM (
    SELECT r.kind,
           CASE WHEN NOT (r.owner_id <=> c.owner_id) THEN 'different owner'
                WHEN LOWER(c.kind) = 'documents' THEN 'uses Documents counter'
                WHEN LOWER(c.kind) = 'invoices' THEN 'uses Invoices counter'
                ELSE 'other kind mismatch' END AS reason,
           COALESCE(o.match_type, 'no shared ID') AS overlap_status
    FROM (
        SELECT 'Invoices' AS kind, id, owner_id, counter_id FROM invoices
        UNION ALL SELECT 'Documents', id, owner_id, counter_id FROM documents
        UNION ALL SELECT 'TravelOrders', id, owner_id, counter_id FROM travel_orders
    ) r JOIN documents_counters c ON c.id = r.counter_id
    LEFT JOIN (
        SELECT i.id,
               CASE WHEN NOT (i.owner_id <=> d.owner_id) THEN 'different owners'
                    WHEN i.counter_id = d.counter_id AND i.counter = d.counter
                        AND (i.no <=> d.no) AND (i.dat_issue <=> d.dat_issue)
                        THEN 'same owner, counter, sequence, number and date'
                    ELSE 'same ID, different details' END AS match_type
        FROM invoices i JOIN documents d ON d.id = i.id
    ) o ON o.id = r.id AND r.kind IN ('Invoices','Documents')
    WHERE NOT (r.owner_id <=> c.owner_id) OR NOT (LOWER(c.kind) <=> LOWER(r.kind))
) mismatch GROUP BY kind, reason, overlap_status

UNION ALL SELECT '04_repeated', CONCAT(kind, ' / ', COALESCE(issue_year, 0), ' / ', uses_count,
    ' records / ', numbers, ' distinct printed numbers / ', confirmations, ' fiscal records'), 1
FROM (
    SELECT r.kind, YEAR(r.dat_issue) AS issue_year, COUNT(*) AS uses_count,
           COUNT(DISTINCT r.no) AS numbers, COUNT(f.id) AS confirmations
    FROM (
        SELECT 'Invoices' AS kind, id, counter_id, counter, dat_issue, no FROM invoices
        UNION ALL SELECT 'Documents', id, counter_id, counter, dat_issue, no FROM documents
        UNION ALL SELECT 'TravelOrders', id, counter_id, counter, dat_issue, no FROM travel_orders
    ) r LEFT JOIN invoices_tax_confirmations f ON r.kind = 'Invoices' AND r.id = f.invoice_id
    GROUP BY r.kind, r.counter_id, YEAR(r.dat_issue), r.counter HAVING COUNT(*) > 1
) repeated

UNION ALL SELECT '05_amounts', CONCAT(direction_group, ' / ', reason, ' / ', protection), COUNT(*)
FROM (
    SELECT CASE WHEN LOWER(c.kind) <> 'invoices' THEN 'other counter kind'
                WHEN c.direction = 'received' THEN 'received' ELSE 'issued' END AS direction_group,
           CASE WHEN i.total IS NULL OR i.net_total IS NULL THEN 'missing total'
                WHEN i.inversed_tax THEN 'reverse charge'
                WHEN l.net = i.net_total AND l.net + l.vat = i.total AND l.unknown_rates = 0
                    THEN 'stored figures agree with lines'
                WHEN ABS(t.net - i.net_total) < 0.01 AND ABS(t.net + t.vat - i.total) <= 0.02
                    THEN 'gross differs by at most 2 cents'
                WHEN ABS(t.net - i.net_total) >= 0.01 THEN 'tax bases disagree with net'
                ELSE 'other gross discrepancy' END AS reason,
           CASE WHEN f.id IS NOT NULL THEN 'with fiscal record'
                WHEN NULLIF(i.signed, '') IS NOT NULL OR NULLIF(i.signed_eslog20, '') IS NOT NULL
                    THEN 'signed' ELSE 'no signature or fiscal record' END AS protection
    FROM invoices i LEFT JOIN documents_counters c ON i.counter_id = c.id
    LEFT JOIN (
        SELECT invoice_id, SUM(base) AS net, SUM(ROUND(base * vat_percent / 100, 2)) AS vat
        FROM invoices_taxes GROUP BY invoice_id
    ) t ON t.invoice_id = i.id
    LEFT JOIN (
        SELECT invoice_id, SUM(net) AS net, SUM(ROUND(net * vat_percent / 100, 2)) AS vat,
               SUM(vat_percent IS NULL) AS unknown_rates
        FROM (
            SELECT invoice_id, vat_percent,
                   ROUND(ROUND(qty * price, 4) - ROUND(ROUND(qty * price, 4) * COALESCE(discount, 0) / 100, 4), 2) AS net
            FROM invoices_items
        ) line_net GROUP BY invoice_id
    ) l ON l.invoice_id = i.id
    LEFT JOIN invoices_tax_confirmations f ON f.invoice_id = i.id
    WHERE i.total IS NULL OR i.net_total IS NULL OR ABS(t.net - i.net_total) >= 0.01
       OR ABS(t.net + IF(i.inversed_tax, 0, t.vat) - i.total) >= 0.01
) flags GROUP BY direction_group, reason, protection

UNION ALL SELECT '06_orphan_rows', CONCAT(source_type, ' / ', COUNT(DISTINCT invoice_id), ' missing parent IDs'), COUNT(*)
FROM (
    SELECT 'lines' AS source_type, t.invoice_id FROM invoices_items t LEFT JOIN invoices i ON i.id = t.invoice_id WHERE i.id IS NULL
    UNION ALL SELECT 'taxes', t.invoice_id FROM invoices_taxes t LEFT JOIN invoices i ON i.id = t.invoice_id WHERE i.id IS NULL
    UNION ALL SELECT 'confirmation', t.invoice_id FROM invoices_tax_confirmations t LEFT JOIN invoices i ON i.id = t.invoice_id WHERE i.id IS NULL
    UNION ALL SELECT 'invoice attachment', a.foreign_id FROM attachments a LEFT JOIN invoices i ON i.id = a.foreign_id
        WHERE a.model = 'Invoice' AND i.id IS NULL
) orphans GROUP BY source_type

UNION ALL SELECT '08_orphan_confirmation',
    CONCAT(IF(NULLIF(f.eor, '') IS NULL, 'no EOR', 'has EOR'), ' / ',
           IF(NULLIF(f.last_request, '') IS NULL, 'no XML', 'has XML'), ' / ',
           IF(NULLIF(f.zoi, '') IS NULL, 'no ZOI', 'has ZOI'), ' / ',
           (SELECT COUNT(*) FROM invoices_items l WHERE l.invoice_id = f.invoice_id)
           + (SELECT COUNT(*) FROM invoices_taxes t WHERE t.invoice_id = f.invoice_id)
           + (SELECT COUNT(*) FROM attachments a WHERE a.model = 'Invoice' AND a.foreign_id = f.invoice_id),
           ' related orphan rows'), 1
    FROM invoices_tax_confirmations f LEFT JOIN invoices i ON i.id = f.invoice_id WHERE i.id IS NULL

UNION ALL SELECT '09_link', CONCAT(members, ' members / ', distinct_members, ' distinct / ', resolved,
    ' resolved / ', owners, ' owners'), 1
FROM (
    SELECT l.link_id, COUNT(*) AS members, COUNT(DISTINCT l.model, l.document_id) AS distinct_members,
        COUNT(COALESCE(i.id,d.id,t.id)) AS resolved, COUNT(DISTINCT COALESCE(i.owner_id,d.owner_id,t.owner_id)) AS owners
    FROM documents_links l
    LEFT JOIN invoices i ON l.model = 'Invoice' AND i.id = l.document_id
    LEFT JOIN documents d ON l.model = 'Document' AND d.id = l.document_id
    LEFT JOIN travel_orders t ON l.model = 'TravelOrder' AND t.id = l.document_id
    GROUP BY l.link_id
) link_groups
WHERE members < 2 OR members <> distinct_members OR members <> resolved OR owners > 1

UNION ALL SELECT '10_attachments', 'missing Document parent', COUNT(*) FROM attachments a
    LEFT JOIN documents d ON d.id = a.foreign_id WHERE a.model = 'Document' AND d.id IS NULL

UNION ALL SELECT '11_shared_IDs', CONCAT(match_type, ' / ', evidence), COUNT(*)
FROM (
    SELECT i.id,
           CASE WHEN NOT (i.owner_id <=> d.owner_id) THEN 'different owners'
                WHEN i.counter_id = d.counter_id AND i.counter = d.counter
                    AND (i.no <=> d.no) AND (i.dat_issue <=> d.dat_issue)
                    THEN 'same owner, counter, sequence, number and date'
                ELSE 'same ID, different details' END AS match_type,
           CASE WHEN EXISTS (SELECT 1 FROM invoices_tax_confirmations f WHERE f.invoice_id = i.id)
                     OR NULLIF(i.signed, '') IS NOT NULL OR NULLIF(i.signed_eslog20, '') IS NOT NULL
                THEN 'signed or fiscal record'
                WHEN EXISTS (SELECT 1 FROM invoices_items l WHERE l.invoice_id = i.id)
                     OR EXISTS (SELECT 1 FROM invoices_taxes t WHERE t.invoice_id = i.id)
                THEN 'has invoice lines or tax rows' ELSE 'no lines, taxes, signature or confirmation' END AS evidence
    FROM invoices i JOIN documents d ON d.id = i.id
) shared_ids GROUP BY match_type, evidence

UNION ALL SELECT '11_client_rows', CONCAT(IF(c.model = 'Document','Document', IF(c.model = 'Invoice','Invoice','other')),
    ' / ', IF(c.kind = 'II','issuer','receiver'), ' / ', o.match_type), COUNT(*)
FROM documents_clients c JOIN (
    SELECT i.id,
           CASE WHEN NOT (i.owner_id <=> d.owner_id) THEN 'different owners'
                WHEN i.counter_id = d.counter_id AND i.counter = d.counter
                    AND (i.no <=> d.no) AND (i.dat_issue <=> d.dat_issue)
                    THEN 'same owner, counter, sequence, number and date'
                ELSE 'same ID, different details' END AS match_type
    FROM invoices i JOIN documents d ON d.id = i.id
) o ON o.id = c.document_id
    WHERE c.kind IN ('II','IV') GROUP BY c.model, c.kind, o.match_type
ORDER BY area, detail;
