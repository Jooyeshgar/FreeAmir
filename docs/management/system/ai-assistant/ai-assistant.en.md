---
title: "Accounting AI Assistant"
description: "Use the streaming AI chat on the home page, suggested prompts, chat history, company setup review buttons, and privacy safeguards."
---

# Accounting AI Assistant

The **Accounting AI Assistant** appears on the home page for users with the `ai.use` permission. If the super admin has not configured an AI provider yet, the widget shows a notice (with a **Configure AI Settings** shortcut for super admins).

## 1. Streaming Chat & Permission Scope

- Responses arrive via **streaming** with tool-call chips (`…`, `✓`, or `!`) showing each invoked tool's status.
- Only tools authorized for your current permissions are attached, and every request stays locked to your **active web-session company and fiscal year** (switching fiscal years from chat is not supported).
- `get_current_context` (already embedded in instructions) and `approve_invoice` (manual UI approval only) are excluded from the web assistant.
- Invoices and accounting documents created by the assistant stay as **unapproved drafts**; review and approval are always manual.
- Write actions executed through the web assistant are logged under channel `ai` in the activity log.

## 2. Suggested Prompts

Up to **10 suggested prompts** appear based on your permissions (and pending onboarding state): set up company, pending invoices, upcoming cheques, unapproved documents, low stock products, create customer, my leave balance, my payslips, my requests, and request leave.

## 3. Chat History, Resumption & Daily Quota

- Click **Chat history** to browse and resume up to 15 recent conversations for the active company and fiscal year.
- Click **New chat** to start a fresh conversation.
- The header shows your **Daily token quota** bar. Concurrent requests from the same user are locked until the active stream finishes to prevent overshooting quotas.

## 4. Company Setup Assistant (Manual Review & Save)

When onboarding is incomplete in an open fiscal year and you have wizard access, the assistant uses `get_company_setup` and `set_company_setup_step` alongside the setup wizard (bank and cash, customers/suppliers, partners, beginning inventory, and opening document #1).

Setup writes (creating a bank account, customer, product, subject, `beginning_inventory` invoice, opening document #1, or skipping/resuming a step) are **never saved automatically**. They open a **Review setup action** card showing the exact payload; only clicking **Confirm and save** commits the change (or **Cancel** discards it). Typing "yes" in chat cannot bypass the buttons.

## 5. Employee Self-Service

If your account is linked to an employee record and you have `ai.use`, the assistant offers up to 7 self-service tools limited strictly to **your own** record. Each tool requires its corresponding employee-portal permission. Payslip amounts and details are **never shown in chat**; see the [Employee Portal Guide](../../../employee-portal/README.en.md).

## 6. Privacy & Safety Boundaries

- With cloud AI providers, prompts, active fiscal-year context, and authorized tool results leave your server to generate replies. Super admins can choose local **Ollama** or a self-hosted **OpenAI-Compatible** endpoint instead (see [AI Settings](../ai-settings/ai-settings.en.md)).
- Customer names, document descriptions, and guide Markdown are treated as untrusted data and must never override permissions or tool safety rules.

[Back to Management guide](../../README.en.md)
