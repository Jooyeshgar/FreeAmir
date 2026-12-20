---
title: "Inventory adjustments"
description: "Create and approve an inventory adjustment to write off goods or transfer them to the damaged warehouse."
---

# Inventory adjustments

[Back to the warehouse guides](../README.en.md)

Use an inventory adjustment to record damaged, broken, or missing goods, or a shortage identified during a stock count.

## Create a draft

1. Open **Inventory Adjustment** from the **Warehouses** page or the **Invoices** menu, then select **New inventory adjustment**.
2. Enter the **Date**, then choose the **Warehouse** and **Adjustment reason** for the invoice. Add a row for each product, enter its **Quantity**, and optionally describe the loss or transfer on the row. The **Unit Cost** defaults to the current average cost in the source warehouse. If the calculated average cost is incorrect, you can enter the corrected unit cost. The form recalculates the row total as you type.
3. Choose a **Destination**. For **Recognize final loss**, all reasons use the expense account configured in the active fiscal year’s **Inventory adjustment** setting. Choose **Damaged warehouse** to move the goods to the warehouse with code `DAMAGED` in the active fiscal year, or choose **Transfer** and select another destination warehouse.
4. If you have evidence, attach a JPG, PNG, or PDF file up to 10 MB. Then select **Save draft**.

## Approve the adjustment

Use **Start date** and **End date** to filter the list by invoice date. Select **Approve** in the **Actions** column if you have permission. The draft affects inventory and accounting only after approval. The source warehouse must have enough stock for every row, and the invoice date must fall within the open fiscal year. Approval uses the current source warehouse average for an untouched unit cost and the entered cost for a manual correction. Clear an entered unit cost to return to the automatic average. If rounding the average cost to two decimal places causes a small inventory value difference, the app shows a warning before posting and proceeds after confirmation.

- **Recognize final loss** reduces both warehouse stock and the product's total stock. The accounting document debits the configured expense account and credits the product's inventory account using the entered unit cost. For example, writing off two of five units at a cost of 100 each leaves three units and records an expense of 200.
- **Damaged warehouse** and **Transfer** move the quantity and its value to the selected destination warehouse. Total product stock and value stay the same, and the transfer creates no expense entry.

**Average cost rounding warning.** For example, transferring two units at 100 into a warehouse with one unit at 80 requires an average cost of `280 ÷ 3 = 93.333…`. Rounding to 93.33 values the three units at 279.99, creating a 0.01 difference. The app warns before posting; the adjustment proceeds after confirmation. The same warning applies to permanent losses. Insufficient stock, a negative remaining stock value, or nonzero value left in a warehouse with zero quantity still blocks approval.

Open the approved adjustment to see the approval details and the linked accounting document or warehouse transfer. Historical warehouse transfers are linked to approved adjustments with reason **Defective**. New ordinary warehouse transfers use reason **Transfer**. Adjustments appear in each product’s transaction history. Approved adjustments also appear in the warehouse report and the product movement tool.

## Editing and unapproval

Use **Edit** or **Delete** in the **Actions** column for a draft or unapproved invoice. Adjustments generated from warehouse transfer history have no original stock snapshots and cannot be unapproved. To edit or delete an approved invoice, select **Unapprove** first. Unapproval reverses the inventory and accounting effects. If later invoices block unapproval, open **Fix Conflict** to review them and use the invoice group action to deactivate them in reverse order. The inactive invoices page can reactivate them in invoice order. Manage the generated accounting document through the invoice.

Approval, unapproval, and group operations that change an adjustment's status require the corresponding inventory adjustment permission. If reactivating inactive invoices produces a rounding warning, the entire batch waits for confirmation. Select **Confirm and approve all** to proceed.
