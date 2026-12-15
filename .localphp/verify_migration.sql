-- Migration öncesi/sonrası veri bütünlüğü parmak izi
SELECT 'quotes_hash' AS metric,
       MD5(GROUP_CONCAT(CONCAT_WS('|', id, quote_no, customer_id, quote_date, validity_date, status,
                                  subtotal, total_vat, grand_total, currency, COALESCE(notes,''), created_at)
                        ORDER BY id SEPARATOR '#')) AS value
FROM quotes
UNION ALL
SELECT 'items_hash',
       MD5(GROUP_CONCAT(CONCAT_WS('|', id, quote_id, COALESCE(product_id,0), product_name, unit_price,
                                  quantity, vat_rate, line_subtotal, line_vat, line_total)
                        ORDER BY id SEPARATOR '#'))
FROM quote_items
UNION ALL
SELECT 'customers_hash',
       MD5(GROUP_CONCAT(CONCAT_WS('|', id, customer_type, COALESCE(company_name,''), COALESCE(first_name,''),
                                  COALESCE(last_name,''), is_active)
                        ORDER BY id SEPARATOR '#'))
FROM customers
UNION ALL
SELECT 'footnote_links_hash',
       MD5(GROUP_CONCAT(CONCAT_WS('|', quote_id, footnote_id) ORDER BY quote_id, footnote_id SEPARATOR '#'))
FROM quote_footnotes
UNION ALL
SELECT 'document_links_hash',
       MD5(GROUP_CONCAT(CONCAT_WS('|', quote_id, document_id) ORDER BY quote_id, document_id SEPARATOR '#'))
FROM quote_documents
UNION ALL
SELECT 'quotes_rows', CAST(COUNT(*) AS CHAR) FROM quotes
UNION ALL
SELECT 'items_rows', CAST(COUNT(*) AS CHAR) FROM quote_items;
