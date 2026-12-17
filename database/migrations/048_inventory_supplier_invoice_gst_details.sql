-- Education ERP
-- Migration: 048_inventory_supplier_invoice_gst_details
-- Adds supplier GST identification and an exact-cent invoice tax breakdown.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE inv_supplier_invoices
    ADD COLUMN supplier_gstin CHAR(15) NULL AFTER supplier_invoice_number,
    ADD COLUMN place_of_supply_state_code CHAR(2) NULL AFTER supplier_gstin,
    ADD COLUMN taxable_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00 AFTER invoice_amount,
    ADD COLUMN cgst_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00 AFTER taxable_amount,
    ADD COLUMN sgst_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00 AFTER cgst_amount,
    ADD COLUMN igst_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00 AFTER sgst_amount;

-- Existing registered invoices predate tax capture; preserve their recorded total
-- as taxable value and leave their tax split explicitly zero.
UPDATE inv_supplier_invoices
SET taxable_amount = invoice_amount
WHERE taxable_amount = 0.00 AND invoice_amount > 0.00;

ALTER TABLE inv_supplier_invoices
    ADD CONSTRAINT ck_inv_supplier_invoice_gst_amounts
        CHECK (taxable_amount >= 0 AND cgst_amount >= 0 AND sgst_amount >= 0 AND igst_amount >= 0),
    ADD CONSTRAINT ck_inv_supplier_invoice_gst_total
        CHECK (invoice_amount = taxable_amount + cgst_amount + sgst_amount + igst_amount),
    ADD CONSTRAINT ck_inv_supplier_invoice_gst_split
        CHECK (
            (igst_amount = 0.00 OR (cgst_amount = 0.00 AND sgst_amount = 0.00))
            AND cgst_amount = sgst_amount
        ),
    ADD CONSTRAINT ck_inv_supplier_invoice_gstin_format
        CHECK (supplier_gstin IS NULL OR supplier_gstin REGEXP '^[0-9A-Z]{15}$'),
    ADD CONSTRAINT ck_inv_supplier_invoice_state_code
        CHECK (place_of_supply_state_code IS NULL OR place_of_supply_state_code REGEXP '^(0[1-9]|[1-2][0-9]|3[0-8]|97)$');
