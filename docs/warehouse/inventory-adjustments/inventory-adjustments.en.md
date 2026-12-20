---
title: "Inventory adjustments"
description: "Create and approve an inventory adjustment to write off goods."
---

# Inventory adjustments

[Back to the warehouse guides](../README.en.md)

Use an inventory adjustment to record damaged, broken, or missing goods, or a shortage identified during a stock count.

## Create a draft

1. Open **Inventory Adjustment** from the **Invoices** menu, then select **New inventory adjustment**.
2. Enter the **Date**, then choose the **Warehouse** and **Adjustment reason** for the invoice. Add a row for each product, enter its **Quantity**, and optionally describe the loss on the row. The **Unit Cost** defaults to the product average cost on the selected invoice date. If the calculated average cost is incorrect, you can enter the corrected unit cost. Enter the per-unit **Recovery cost** for any recoverable scrap, or leave it at zero. The row total is the net scrap expense, with a minimum of zero.
3. All adjustments recognize final loss using the expense account configured in the active fiscal year’s **Inventory adjustment** setting. Configure a separate permanent asset account in **Scrap inventory** when recording recovery.
4. If you have evidence, attach a JPG, PNG, or PDF file up to 10 MB. Then select **Save draft**.

## Approve the adjustment

Use **Start date** and **End date** to filter the list by invoice date. Select **Approve** in the **Actions** column if you have permission. The draft affects inventory and accounting only after approval. The source warehouse must have enough stock for every row, and the invoice date must fall within the open fiscal year. Approval uses the product average on the invoice date for an untouched unit cost and the entered cost for a manual correction. Clear an entered unit cost to return to the automatic average. If rounding the average cost to two decimal places causes a small inventory value difference, the app shows a warning before posting and proceeds after confirmation.

- **Recognize final loss** reduces both warehouse stock and the product's total stock. The amount debited to the expense account is the unit cost minus the recovery cost, floored at zero and multiplied by quantity. The full recovery amount is debited to **Scrap inventory**. Product inventory is credited with the combined debit amount. For two units at a unit cost of 100 and a recovery cost of 40, the expense is 120, scrap inventory is 80, and product inventory is credited 200. If recovery exceeds unit cost, expense is zero and the inventory reduction equals the recovery amount; the remaining stock value must stay valid.

**Average cost rounding warning.** Permanent losses can cause a small rounding difference in product inventory value. The app warns before posting and proceeds after confirmation. Insufficient stock, a negative remaining product value, or nonzero product value with zero quantity blocks approval.

Open the approved adjustment to see the approval details, and accounting document. Ordinary warehouse transfers have their own history. Adjustments appear in each product’s transaction history. Approved adjustments also appear in the warehouse report and the product movement tool.

## Editing and unapproval

Use **Edit** or **Delete** in the **Actions** column for a draft or unapproved invoice. To edit or delete an approved invoice, select **Unapprove** first. Unapproval reverses the inventory and accounting effects. If later invoices block unapproval, open **Fix Conflict** to review them and use the invoice group action to deactivate them in reverse order. The inactive invoices page can reactivate them in invoice order. Manage the generated accounting document through the invoice.

Approval, unapproval, and group operations that change an adjustment's status require the corresponding inventory adjustment permission. If reactivating inactive invoices produces a rounding warning, the entire batch waits for confirmation. Select **Confirm and approve all** to proceed.
