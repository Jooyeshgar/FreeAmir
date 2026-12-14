---
title: "Opening document"
description: "What the opening document is, which balances it records, and how to register it with the regular document form."
---

# Opening document

The opening document is the first document of a fiscal year. It brings the starting balances of permanent (balance-sheet) accounts into the ledger. Without it, reports such as the trial balance and account ledgers do not start from the correct balance.

In Amir, **the opening document is the fiscal year's document number 1.** The app treats a document numbered 1 as the recorded opening document.

## Before you record it

Complete the setup steps so the accounts you need exist:

- Bank accounts; each bank account creates a sub-account.
- Customers and suppliers; each has a sub-account under the customers subject.
- Partners and shareholders; each gets a sub-account under the partners current account subject, which you choose in [configs](../../management/system/configs/configs.en.md).
- Create other accounts in [subjects](../../management/finance/subjects/subjects.en.md).

## What to record

The closing balance of the previous year (or the starting balance when the business begins) of every permanent account that has one:

| Item | Usually |
| --- | --- |
| Banks and cash | Debit |
| Customers (debit) and receivable documents and cheques | Debit |
| Suppliers and payable documents | Credit |
| Other assets (such as equipment) and prepayments | Debit |
| Loans, advances received, and other liabilities | Credit |
| Capital and partners' current accounts | Credit |
| Retained earnings (loss) | Credit (profit) or debit (loss) |

Temporary accounts (income and expense) have no opening balance.

**Do not enter inventory in the opening document.** Record stock quantities and costs with a [Beginning Inventory](../../invoices/beginning-inventory/beginning-inventory.en.md) invoice, which creates its own accounting document.

## How to record it

1. Open the "Opening document" step of the setup wizard, or go to **Accounting → Create Document**.
2. Use the title "Opening Document", number 1, and the first day of the fiscal year as the date. The wizard button pre-fills these.
3. Add one row per account with a description and a debit or credit amount.
4. Total debits must equal total credits; then save.

The form is described in [Create an accounting document](../create-document/documents.create.en.md). The document is saved as unapproved; approve it after you verify the balances.

## If it was recorded wrongly

The wizard only looks at number 1. If another document holds that number, the wizard shows it as the opening document; check its title, date, and total. If it is not your opening document, change its number and register the correct opening document with number 1. If you closed the previous year in Amir, the opening document is generated automatically; just [review it](../../management/system/companies/getting-started-fiscal-year.en.md).
