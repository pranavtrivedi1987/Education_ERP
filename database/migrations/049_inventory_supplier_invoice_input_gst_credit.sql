-- Education ERP
-- Migration: 049_inventory_supplier_invoice_input_gst_credit
-- Adds controlled input-GST-credit classification to supplier invoices.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET time_zone = '+00:00';

ALTER TABLE inv_supplier_invoices
    ADD COLUMN itc_status ENUM('pending','eligible','ineligible') NOT NULL DEFAULT 'pending' AFTER igst_amount,
    ADD COLUMN eligible_itc_amount DECIMAL(13,2) NOT NULL DEFAULT 0.00 AFTER itc_status,
    ADD CONSTRAINT ck_inv_supplier_invoice_itc_amount
        CHECK (
            eligible_itc_amount >= 0
            AND eligible_itc_amount <= cgst_amount + sgst_amount + igst_amount
        ),
    ADD CONSTRAINT ck_inv_supplier_invoice_itc_status
        CHECK (
            (itc_status = 'eligible' AND eligible_itc_amount > 0)
            OR (itc_status IN ('pending','ineligible') AND eligible_itc_amount = 0.00)
        );
