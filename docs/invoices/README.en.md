---
title: "Invoices guide"
description: "Review invoice types, entry fields, and statuses for sales, purchases, returns, and beginning inventory."
---

# Invoices guide

**[Documentation index](../menu/documentation.en.md)** · **[نسخه فارسی](README.md)**

This page maps the invoice workflows. Each invoice type and related action has its own guide.

> A regular payment starts as **Pending**. Approving the payment creates its accounting document.

## Which guide should I read?

| Your task | Guide |
|---|---|
| Sell goods or services | [Sales invoice](sells/sell/sell.en.md) |
| Buy goods and receive stock | [Goods purchase invoice](purchases/buy/buy.en.md) |
| Buy services | [Service purchase invoice](purchases/buy-service/buy-service.en.md) |
| Return all or part of a sale or purchase | [Sales returns](sells/return-sell/return-sell.en.md) and [purchase returns](purchases/return-buy/return-buy.en.md) |
| Fully reverse an approved sale | [Void a sales invoice](sells/void/void.en.md) |
| Record a receipt or payment and its document | [Invoice payments](payments/payments.en.md) |
| Allocate freight, insurance, or another purchase cost | [Ancillary purchase costs](purchases/ancillary-costs/ancillary-costs.en.md) |
| Set up tax submission | [How to use Moadian](sells/moadian-histories/how-to-use-moadian.en.md) |
| Transfer an invoice or close a year | [Fiscal-year operations](../management/system/companies/fiscal-year-operations.en.md) |
| Check stock and product cost | [Inventory costing](../warehouse/products/inventory-costing.en.md) |

## Guides in invoice menu order

1. [Invoice Dashboard](dashboard/dashboard.en.md)
2. Sales:
   - [Sell List](sells/sell/sell.en.md)
   - [Return Sell List](sells/return-sell/return-sell.en.md)
   - [Voided Sell](sells/void/void.en.md)
   - [Moadian Histories](sells/moadian-histories/moadian-histories.en.md) and [how to use Moadian](sells/moadian-histories/how-to-use-moadian.en.md)
3. Purchases:
   - [Buy List](purchases/buy/buy.en.md)
   - [Buy Service](purchases/buy-service/buy-service.en.md)
   - [Return Buy List](purchases/return-buy/return-buy.en.md)
   - [Service Buy Return](purchases/service-buy-return/service-buy-return.en.md)
   - [Ancillary Cost List](purchases/ancillary-costs/ancillary-costs.en.md)
4. [Beginning Inventory](beginning-inventory/beginning-inventory.en.md)
5. [Activate Confirmed Invoices](inactive/inactive.en.md)
6. [Payments](payments/payments.en.md)
7. [Add Customer](../customers/customers/customers.en.md) — the same canonical customer guide; no duplicate route guide is needed.

## Before you start

Before entering an invoice, check that:

1. The correct company and fiscal year are active.
2. The invoice date falls within the fiscal year.
3. The customer or supplier and its accounting subject exist.
4. The product or service and its related subject exist.
5. The form's required warehouse has been selected.
6. Subjects for tax, discounts, deductions, inventory, and cost of goods sold are configured.
7. The user has permission for the intended action.

## Invoice creation routes

Open the creation form at `/invoices/sell/create`, `/invoices/buy/create`, `/invoices/return_sell/create`, `/invoices/return_buy/create`, or `/invoices/beginning_inventory/create`. For service purchases and service purchase returns, append `?service_buy=1` to the corresponding purchase or return route. The `/invoices/create` address displays a message asking you to select the invoice type.

The typed forms require `invoices.create` or `invoices.*`. The selection-message route is named `invoices.create.select` and also accepts those permissions through the application’s wildcard permission handling.

To void an approved sale, open the original invoice and use its void action as described in the [void invoice guide](sells/void/void.en.md).

## Header fields

| Field | Rule |
|---|---|
| Invoice type | Required; set by the menu path |
| Customer | Required for ordinary invoices in the active fiscal year. Beginning inventory has no customer. |
| Warehouse | Required except for service purchases and service purchase returns. |
| Title | Optional; at most 255 characters |
| Invoice number | Integer, unique for the invoice type within the fiscal year. |
| Document number | Required for ordinary invoices and unique within the fiscal year, with up to two decimal places. Beginning inventory does not require it. |
| Date | Required, Jalali, and within the fiscal year |
| Deductions | Nonnegative and no more than the line total before deductions |
| Description | Optional |

## Line fields and calculations

At least one line is required. Each line selects either one product or one service.

- Quantity: numeric, at least 1 for ordinary lines. Return lines allow zero.
- Unit price: nonnegative.
- Discount: nonnegative and no more than the gross amount.
- Tax: nonnegative.
- Description: optional, at most 500 characters.

Calculations:

- Gross amount = quantity × unit price.
- Amount after discount = gross amount − discount.
- Tax = amount after discount × tax rate ÷ 100.
- Line total = amount after discount + tax.
- Invoice total = sum of lines − deductions.

When editing, stored tax appears as an amount; do not mistake it for the percentage rate.

## Statuses

| Status | Meaning |
|---|---|
| Pending | Saved but not approved |
| Pro forma | Proposal before final posting |
| Ready for approval | Ready for final review |
| Approved | Accounting and, where applicable, inventory effects exist |
| Approval revoked | Earlier approval effects have been reversed |
| Approved inactive | Not deleted, but removed from the active list |
| Rejected | Invoice was rejected |

The payment icon is displayed beside the invoice status. See the [invoice payments guide](payments/payments.en.md).

A status change may depend on returns, ancillary costs, later documents, or fiscal-year transfer. An `HTTP 409` response is usually a conflict warning: read it instead of blindly repeating the action.

## Checks after saving

- [ ] Type, date, number, and counterparty are correct.
- [ ] Lines, discounts, tax, deductions, and final total have been checked.
- [ ] An approved invoice has a related balanced document. For beginning inventory, verify the opening stock by warehouse against that document.
- [ ] Inventory movement was created only for goods.
- [ ] The customer or supplier balance agrees with the document and payments.
- [ ] Print, CSV, and Moadian results were checked separately when used.
