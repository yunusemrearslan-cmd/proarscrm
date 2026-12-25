/*
 * Add regular (B-tree) indexes on exact-match columns used in global search.
 * These columns are queried with LIKE '%value%' which cannot use indexes,
 * but exact equality lookups (WHERE column = 'value') and prefix searches
 * (WHERE column LIKE 'value%') can benefit from B-tree indexes.
 */

-- Customers (company_name, first_name, last_name searched with LIKE)
CREATE INDEX IF NOT EXISTS idx_customers_company_name ON customers(company_name);
CREATE INDEX IF NOT EXISTS idx_customers_first_name ON customers(first_name);
CREATE INDEX IF NOT EXISTS idx_customers_last_name ON customers(last_name);

-- Quotes
CREATE INDEX IF NOT EXISTS idx_quotes_quote_no ON quotes(quote_no);

-- Purchase orders
CREATE INDEX IF NOT EXISTS idx_purchase_orders_po_no ON purchase_orders(po_no);
CREATE INDEX IF NOT EXISTS idx_purchase_orders_supplier_name ON purchase_orders(supplier_name);

-- Tickets
CREATE INDEX IF NOT EXISTS idx_tickets_ticket_no ON tickets(ticket_no);
CREATE INDEX IF NOT EXISTS idx_tickets_subject ON tickets(subject(100));

-- Calls
CREATE INDEX IF NOT EXISTS idx_calls_call_no ON calls(call_no);

-- Orders
CREATE INDEX IF NOT EXISTS idx_orders_order_no ON orders(order_no);

-- Field jobs
CREATE INDEX IF NOT EXISTS idx_field_jobs_job_no ON field_jobs(job_no);

-- Customer devices
CREATE INDEX IF NOT EXISTS idx_customer_devices_serial_no ON customer_devices(serial_no);
CREATE INDEX IF NOT EXISTS idx_customer_devices_brand ON customer_devices(brand);
CREATE INDEX IF NOT EXISTS idx_customer_devices_model ON customer_devices(model);