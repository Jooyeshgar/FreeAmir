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

| Status | Effect on the invoice and accounts |
|---|---|
| Pending | The payment awaits review. It has no accounting document and does not count toward the paid amount. |
| Approved | The payment has a balanced, approved accounting document and counts toward the paid amount. |
| Not approved | The payment was rejected or its approval was cancelled. The record remains without an active accounting document and does not count toward the paid amount. |

Use **Approve**, **Reject**, or **Unapprove** with the separate payment status permission. For example, recording a payment of 400 against an invoice for 1,000 leaves the outstanding balance at 1,000 until approval. After approval, it drops to 600. Check the payment document number and balance separately from the invoice document.

## Unapprove an invoice

If the invoice has approved regular payments, read the warning and confirm the action. The app removes those payment documents and sets their payments to **Not approved**. Approving the invoice again restores the documents for the payments reversed in this step. Pending payments, payments rejected earlier, and the cheque workflow stay as they were.
