---
title: "Invoice payments"
description: "Review invoice payments, payment methods, settlement statuses, and linked documents."
---

# Invoice payments

Open **Invoices → Payments** to see invoice payments and independent cheques for the active fiscal year. A cheque linked to an invoice appears on its invoice payment row. To act on a cheque, select **Manage in Cheques** and follow the [cheque guide](../../accounting/cheque-management/cheques.en.md).

## Record and review a regular payment

1. Open an approved invoice with an outstanding balance and select **Record Payment**.
2. Enter a positive amount and choose a settlement account. Leave the date blank to use today's date. To record a bank service fee, first configure the fee expense account for the active fiscal year.
3. Save the payment and check its status on the invoice or the Payments page.

## Where the payment Approve button is

The **Approve** button is in the **Action** column, on the row of that payment. You find it in two places:

- **Invoices → Payments**, on the payment row;
- the detail page of the invoice, in its **Payments** section.

It is not a menu item. It appears only with the permission to change payment status and is disabled in a closed fiscal year. A cheque payment does not have this button: the **Payments** page shows **Manage in Cheques** instead, and on the invoice page you select the cheque title.

| Status | Effect on the invoice and accounts |
|---|---|
| Pending | The payment awaits review. It has no accounting document and does not count toward the paid amount. |
| Approved | The payment has a balanced, approved accounting document and counts toward the paid amount. |
| Not approved | The payment was rejected or its approval was cancelled. The record remains without an active accounting document and does not count toward the paid amount. |

Use **Approve**, **Reject**, or **Unapprove** with the separate payment status permission. For example, recording a payment of 400 against an invoice for 1,000 leaves the outstanding balance at 1,000 until approval. After approval, it drops to 600. Check the payment document number and balance separately from the invoice document.

## Payment status and invoice edits

The icon beside the invoice status shows whether the invoice is **Unpaid**, **Partially paid**, **Paid**, or **Overpaid**. It compares posted payments with the payable amount. For a purchase invoice, the payable amount includes approved ancillary costs.

To edit an approved invoice, select **Unapprove**, then **Edit invoice**. Existing payment records and their accounting documents stay in place. If you save a total below the amount already paid, the invoice shows **Overpaid**. With the appropriate permission, you can edit or delete an existing payment in the **Payments** section.

Saving leaves the invoice unapproved. Select **Save and approve** to start its approval workflow again. A sales invoice moves to **Ready to approve** and requires final approval.
