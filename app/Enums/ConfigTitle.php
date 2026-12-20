<?php

namespace App\Enums;

enum ConfigTitle: string
{
    case CUST_SUBJECT = 'CUST_SUBJECT';
    case PARTNERS_CURRENT = 'PARTNERS_CURRENT';
    case CASH_BOOK = 'CASH_BOOK';
    case BANK = 'BANK';
    case BANK_SERVICE_FEE = 'BANK_SERVICE_FEE';
    case INCOME = 'INCOME';
    case COST = 'COST';
    case INVENTORY_ADJUSTMENT = 'INVENTORY_ADJUSTMENT';
    case SCRAP_INVENTORY = 'SCRAP_INVENTORY';
    case SUNDRY_COST = 'SUNDRY_COST';
    case PAYROLL = 'PAYROLL';
    case SELL_DISCOUNT = 'SELL_DISCOUNT';
    case BUY_DISCOUNT = 'BUY_DISCOUNT';
    case SELL_VAT = 'SELL_VAT';
    case BUY_VAT = 'BUY_VAT';
    case INVENTORY = 'INVENTORY';
    case BEGINNING_INVENTORY = 'BEGINNING_INVENTORY';
    case SALES_REVENUE = 'SALES_REVENUE';
    case COST_OF_GOODS_SOLD = 'COST_OF_GOODS_SOLD';
    case SALES_RETURNS = 'SALES_RETURNS';
    case SERVICE_REVENUE = 'SERVICE_REVENUE';
    case COGS_SERVICE = 'COGS_SERVICE';
    case CHEQUE_DOCUMENTS_RECEIVABLE = 'CHEQUE_DOCUMENTS_RECEIVABLE';
    case CHEQUE_DOCUMENTS_IN_COLLECTION = 'CHEQUE_DOCUMENTS_IN_COLLECTION';
    case CHEQUE_DOCUMENTS_PAYABLE = 'CHEQUE_DOCUMENTS_PAYABLE';

    // Get translated label
    public function label(): string
    {
        return match ($this) {
            self::CUST_SUBJECT => __('Customers'),
            self::PARTNERS_CURRENT => __('Partner current accounts'),
            self::CASH_BOOK => __('Cash balances'),
            self::SUNDRY_COST => __('Sundry cost'),
            self::BANK => __('Banks'),
            self::BANK_SERVICE_FEE => __('Bank service fee'),
            self::INCOME => __('Income'),
            self::COST => __('Cost'),
            self::INVENTORY_ADJUSTMENT => __('Inventory adjustment'),
            self::SCRAP_INVENTORY => __('Scrap inventory'),
            self::PAYROLL => __('Payroll'),
            self::SELL_DISCOUNT => __('Sell Discount'),
            self::BUY_DISCOUNT => __('Buy Discount'),
            self::SELL_VAT => __('Sell Vat'),
            self::BUY_VAT => __('Buy Vat'),
            self::INVENTORY => __('Inventory'),
            self::BEGINNING_INVENTORY => __('Beginning Inventory'),
            self::COST_OF_GOODS_SOLD => __('Cost of Goods Sold'),
            self::SALES_RETURNS => __('Sales Returns'),
            self::SALES_REVENUE => __('Sales Revenue'),
            self::SERVICE_REVENUE => __('Service Revenue'),
            self::COGS_SERVICE => __('Cost of Services'),
            self::CHEQUE_DOCUMENTS_RECEIVABLE => __('Documents receivable'),
            self::CHEQUE_DOCUMENTS_IN_COLLECTION => __('Documents in collection'),
            self::CHEQUE_DOCUMENTS_PAYABLE => __('Documents payable'),
        };
    }
}
