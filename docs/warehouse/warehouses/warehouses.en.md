---
title: "Warehouses, Stock, and Transfers"
description: "Set up warehouses and review stock balances, movements, and transfers between warehouses."
---

<div dir="ltr">

# Warehouses, Stock, and Transfers

**[Back to the warehouse guides](../README.en.md)**

This guide distinguishes product-wide from per-warehouse stock and explains warehouse creation and transfers.

## Two stock levels

Amir tracks two amounts for each product:

| Stock | Meaning | What changes it? |
|---|---|---|
| Product stock | Total product quantity in the active fiscal year | Confirming or unconfirming goods invoices, CSV import, or direct product-stock edits |
| Warehouse stock | Quantity in one warehouse | Invoices selecting that warehouse, warehouse transfers, CSV import, or stock recalculation |

The sum across warehouses should equal product stock. A transfer changes neither product-wide quantity nor its total: it subtracts from the source and adds to the destination.

## Creating and maintaining warehouses

Warehouse name is required, at most 100 characters, and unique in the active fiscal year. Code is optional, at most 30 characters, and unique in that year. Description accepts up to 1,000 characters.

The warehouse list can be filtered by name, code, and exact stock quantity. A warehouse detail page shows products with their stock quantities.

Deletion is not permitted when the warehouse is the only one left in the fiscal year, has any positive stock, or appears as a source or destination in transfer history.

## Selecting a warehouse on an invoice

An invoice containing goods must use a warehouse from the same fiscal year. Once confirmed:

- Purchases, sales returns, sales voids, and opening stock increase warehouse stock.
- Sales and purchase returns decrease it.
- Unconfirming reverses the corresponding change.

When **Sell Beyond Stock** is off, the application checks the selected warehouse's quantity—not the total across the fiscal year. Ten units in the central warehouse do not permit a sale from an empty warehouse.

## Transfers

Under **Warehouse → Transfer Goods**, select the product, source and destination warehouses, transfer date, quantity, and optional description. The default date is within the active fiscal year. You can change it when stock on that date and subsequent movements permit the transfer.

The transfer is recorded only if the product and both warehouses belong to the same fiscal year, the warehouses differ, the quantity is greater than zero, and source stock covers it. **Sell Beyond Stock** does not affect transfers; sufficient source stock is always required.

A transfer moves quantity from the source warehouse to the destination. It creates no accounting document and preserves the product's total stock and moving average cost.

## Transfer history

History shows the product, source, destination, quantity, user, date, description, and active or inactive status. Filter by product name/ID, source, destination, and a Jalali date range.

### Delete and resolve conflicts

1. Choose **Delete** for a transfer without conflicts in the history. When dependent movements exist, select **Fix Conflict** to open the transfer deletion conflicts page.
2. Review the direct and indirect dependent transfers, invoices, inventory adjustments, and ancillary costs. Follow the links to inspect each record.
3. Select **Resolve conflicts and delete transfer** to deactivate the dependencies in reverse order, recheck destination stock, and delete the original transfer. If any step fails, all changes are rolled back.

Deleting an active transfer returns its quantity to the source warehouse. This requires an open fiscal year, sufficient destination stock after conflict resolution, and the relevant permissions. Restrictions on invoices sent to Moadian still apply.

### Reactivation

Inactive dependent transfers remain in history and have no stock effect. Select **Activate** to restore a transfer. Source stock must be sufficient on the transfer date, and the movement sequence must remain valid. With the relevant permission, bulk activation of inactive invoices also restores eligible transfers in dependency order. You can delete an inactive transfer from the history if it is no longer needed.

## Product/warehouse quantity differences

1. Open the product detail page and note its stock.
2. Sum its quantities in warehouses or the product report.
3. Check confirmed invoices and their selected warehouses.
4. Review transfer history and the latest imported CSV.
5. Consider direct product-stock edits as well.

**Recalculate Stock** on the product detail page rebuilds product and warehouse quantities and the product average cost from approved invoice lines, active warehouse transfers, and approved inventory adjustments. Purchases, sales returns, voids, and beginning inventory are receipts. Sales, purchase returns, and inventory losses are issues. Transfers move quantities between warehouses.

Record opening balances using beginning inventory invoices for each warehouse. Recalculation starts from zero and uses the recorded movement history.

## Purchase, transfer, and sale example

1. Create “Central” and “Store” warehouses.
2. Confirm a purchase of 10 units into Central. Product and Central stock become 10.
3. Transfer 4 units from Central to Store. Product stock stays 10; Central has 6, Store 4.
4. Confirm a sale of 3 units from Store. Product stock becomes 7; Central has 6, Store 1.
5. Check product and warehouse detail pages and the sales invoice document.

## Common errors

| Symptom | Likely cause | Action |
|---|---|---|
| Insufficient source stock | Transfer quantity exceeds stock in that warehouse | Select the right warehouse or first record a receipt |
| Sale rejected despite stock | Stock is in another warehouse | Transfer it or change the invoice's selected warehouse |
| Source/destination rejected | Same warehouse or different fiscal years | Select two different warehouses in the active year |
| Warehouse sum differs from product stock | Opening stock or movements missing from invoice history | Record beginning inventory and verify recorded movements |
| Warehouse cannot be deleted | Only warehouse, positive stock, or transfer history | Move stock and retain warehouses with history |

</div>
