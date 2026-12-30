---
title: "Inventory adjustments"
description: "Create and approve an inventory adjustment to write off goods."
---

# Inventory adjustments

[Back to the warehouse guides](../README.en.md)

Use an inventory adjustment to record damaged, broken, or missing goods, or a shortage identified during a stock count.

## Create a draft

1. Open **Inventory Adjustment** from the **Invoices** menu, then select **New inventory adjustment**.
2. Enter the **Date**, then choose the **Warehouse** and **Adjustment reason** for the invoice. Add a row for each product, enter its **Quantity**, and optionally describe the loss on the row. The **Unit Cost** defaults to the product average cost on the selected invoice date. If the calculated average cost is incorrect, you can enter the corrected unit cost. Enter the per-unit **Recovery cost** for any recoverable scrap, or leave it at zero. The recovery cost cannot exceed the unit cost. The row total is the net scrap expense.
3. All adjustments recognize final loss using the expense account configured in the active fiscal year’s **Inventory adjustment** setting. Configure a separate permanent asset account in **Scrap inventory** when recording recovery.
4. If you have evidence, attach a JPG, PNG, or PDF file up to 10 MB. Then select **Save draft**.

Enter an **Invoice Number** manually when creating or editing a draft, or leave it blank on creation to generate a number automatically. This is the number shown in the adjustment list and conflict list. The accounting document has its own number. An adjustment number must be unique within the fiscal year for adjustments. Explicitly sorting invoice numbers previews the new ranges for each group before confirmation. Select Inventory Adjustment to renumber adjustments, including manual numbers, in date and ID order starting from the first invoice's number. You can also select other groups to sort at the same time.

Check the company and fiscal year in the preview before confirming. Reload the page if the active year has changed. Invoices sent to Moadian keep their numbers. If a group cannot be sorted while preserving date order and the order of related returns with those numbers fixed, you can still select other groups.

## Approve the adjustment

In the list and details, hover over a disabled operation or focus it with the keyboard to see why approval, unapproval, editing, deletion, or activation is blocked. Warnings that require confirmation allow the operation to continue after confirmation.

Use **Start date** and **End date** to filter the list by invoice date. Select **Approve** in the **Actions** column if you have permission. The draft affects inventory and accounting only after approval. The source warehouse must have enough stock for every row, and the invoice date must fall within the open fiscal year. Approval uses the product average on the invoice date for an untouched unit cost and the entered cost for a manual correction. Clear an entered unit cost to return to the automatic average. If rounding the average cost to two decimal places causes a small inventory value difference, the app shows a warning before posting and proceeds after confirmation.

- **Recognize final loss** reduces both warehouse stock and the product's total stock. The amount debited to the expense account is the unit cost minus the recovery cost, multiplied by quantity. The full recovery amount is debited to **Scrap inventory**. Product inventory is credited with the combined debit amount. For two units at a unit cost of 100 and a recovery cost of 40, the expense is 120, scrap inventory is 80, and product inventory is credited 200. The recovery cost cannot exceed the unit cost; the row is rejected otherwise. Recognize any gain when the scrap is sold.

**Average cost rounding warning.** Permanent losses can cause a small rounding difference in product inventory value. The app warns before posting and proceeds after confirmation. Insufficient stock, a negative remaining product value, or nonzero product value with zero quantity blocks approval.

Open the approved adjustment to see the approval details, and accounting document. Ordinary warehouse transfers have their own history. Adjustments appear in each product’s transaction history. Approved adjustments also appear in the warehouse report and the product movement tool.

## Editing and unapproval

Use **Edit** or **Delete** in the **Actions** column for a draft or unapproved invoice. To edit or delete an approved invoice, select **Unapprove** first. Unapproval reverses the inventory and accounting effects. If later invoices block unapproval, open **Fix Conflict** to review them and use the invoice group action to deactivate them in reverse order. The inactive invoices page can reactivate them in invoice order. Manage the generated accounting document through the invoice.

Approval, unapproval, and group operations that change an adjustment's status require the corresponding inventory adjustment permission. If reactivating inactive invoices produces a rounding warning, the entire batch waits for confirmation. Select **Confirm and approve all** to proceed.
