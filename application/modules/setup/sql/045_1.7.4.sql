-- Optional address that receives the invoices of a client (#1502).
-- Only used when the email_invoice_to_client_invoice_email setting is enabled.
ALTER TABLE `ip_clients`
    ADD COLUMN `client_invoice_email` TEXT NULL AFTER `client_email`;
