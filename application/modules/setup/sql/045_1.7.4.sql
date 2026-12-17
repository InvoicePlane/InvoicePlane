# Added for versioning
-- E-invoicing (Factur-X / ZUGFeRD) payment means mapping, see issue #1650.
--
-- payment_method_typecode stores the UNTDID 4461 code of the payment method
-- (10 cash, 20 cheque, 30 bank transfer, 42 payment to bank account, 48 card
-- payment, 49 direct debit, 57 standing order, 58 SEPA credit transfer,
-- 59 SEPA direct debit, 97 report). The XML generators write it into
-- SpecifiedTradeSettlementPaymentMeans/TypeCode (BT-81).
-- NULL/empty keeps the previous behaviour and falls back to 30 (bank transfer).
ALTER TABLE `ip_payment_methods`
    ADD COLUMN `payment_method_typecode` INT(4) NULL DEFAULT NULL AFTER `payment_method_name`;

-- SEPA creditor identifier (Glaeubiger-Identifikationsnummer) of the user.
-- Written to ApplicableHeaderTradeSettlement/CreditorReferenceID (BT-90)
-- for direct debit payment means (codes 49/59).
ALTER TABLE `ip_users`
    ADD COLUMN `user_creditor_id` VARCHAR(35) NULL DEFAULT NULL AFTER `user_bic`;

-- IBAN of the client (payer account).
-- Written to SpecifiedTradeSettlementPaymentMeans/PayerPartyDebtorFinancialAccount/IBANID (BG-18)
-- for direct debit payment means (codes 49/59).
ALTER TABLE `ip_clients`
    ADD COLUMN `client_iban` VARCHAR(34) NULL DEFAULT NULL AFTER `client_einvoicing_version`;
