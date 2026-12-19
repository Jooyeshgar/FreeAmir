---
title: "Inventory adjustments"
description: "Create and approve an inventory adjustment to write off goods or transfer them to the damaged warehouse."
---

# Inventory adjustments

[Back to the warehouse guides](../README.en.md)

Use an inventory adjustment to record damaged, broken, or missing goods, or a shortage identified during a stock count.

## Create a draft

1. Open **Inventory Adjustment** from the **Warehouses** page or the **Invoices** menu, then select **New inventory adjustment**.
2. Enter the **Date**, then choose the **Warehouse** and **Adjustment reason** for the invoice. Add a row for each product, enter its **Quantity**, and optionally describe the loss or transfer on the row. The form shows the unit cost and recalculates the row total as you type.
3. Choose a **Destination**. For **Recognize final loss**, the expense account comes from the active fiscal year’s **Inventory adjustment document** setting. Choose **Damaged warehouse** to move the goods to the warehouse with code `DAMAGED` in the active fiscal year.
4. If you have evidence, attach a JPG, PNG, or PDF file up to 10 MB. Then select **Save draft**.

## Approve the adjustment

Use **Start date** and **End date** to filter the list by invoice date. Select **Approve** in the **Actions** column if you have permission. The draft affects inventory and accounting only after approval. The source warehouse must have enough stock for every row, and the invoice date must fall within the open fiscal year. Approval uses the cost available at posting and applies all rows together.

- **Recognize final loss** reduces both warehouse stock and the product's total stock. The accounting document debits the selected expense account and credits the product's inventory account at the source warehouse's moving average cost at approval. For example, writing off two of five units at a cost of 100 each leaves three units and records an expense of 200.
- **Damaged warehouse** transfers the quantity and its value to the damaged warehouse. Total product stock and value stay the same, and the transfer creates no expense entry.

Open the approved adjustment to see the approval details and the linked accounting document or warehouse transfer. Adjustments appear in each product’s transaction history. Approved adjustments also appear in the warehouse report and the product movement tool.

## Editing and unapproval

Use **Edit** or **Delete** in the **Actions** column for a draft or unapproved invoice. To edit or delete an approved invoice, select **Unapprove** first. Unapproval reverses the inventory and accounting effects. If later invoices block unapproval, open **Fix Conflict** to review them and use the invoice group action to deactivate them in reverse order. The inactive invoices page can reactivate them in invoice order. Manage the generated accounting document through the invoice.
