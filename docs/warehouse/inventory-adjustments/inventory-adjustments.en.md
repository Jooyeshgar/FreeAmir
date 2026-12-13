# Inventory adjustments

[Back to the warehouse guides](../README.en.md)

Use an inventory adjustment to record damaged, broken, or missing goods, or a shortage identified during a stock count.

## Create a draft

1. Open **Invoices → Inventory Adjustment Invoice** and select **New inventory adjustment**.
2. Search for the product, then choose its **Source Warehouse**, enter the **Quantity**, and select an **Adjustment reason**.
3. Choose a **Destination**. For **Recognize final loss**, search for the **Expense account** by name. Choose **Damaged warehouse** to move the goods to the warehouse with code `DAMAGED` in the active fiscal year.
4. If you have evidence, attach a JPG, PNG, or PDF file up to 10 MB. Then select **Save draft**.

## Approve the adjustment

Open the draft from the list and select **Approve** if you have permission. The draft affects inventory and accounting only after approval. The source warehouse must have enough stock, and the approval date must fall within the open fiscal year.

- **Recognize final loss** reduces both warehouse stock and the product's total stock. The accounting document debits the selected expense account and credits the product's inventory account at the product's moving average cost at approval. For example, writing off two of five units at a cost of 100 each leaves three units and records an expense of 200.
- **Damaged warehouse** transfers the quantity and its value to the damaged warehouse. Total product stock and value stay the same, and the transfer creates no expense entry.

Open the approved adjustment to see the approval details and the linked accounting document or warehouse transfer. Approved adjustments appear in the warehouse report and the product movement tool.

## Editing and unapproval

Use **Edit** on a draft or unapproved invoice. To edit an approved invoice, select **Unapprove** first. Unapproval reverses the inventory and accounting effects. Later stock movements can block unapproval to protect stock and cost history. Manage the generated accounting document through the invoice.
