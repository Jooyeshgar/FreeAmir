---
title: "FAQ"
description: "Frequently asked questions about Amir, an open-source Iranian accounting application"
---

# Frequently Asked Questions


## Is Amir really free?

Yes. Amir is released under the GPL-3 license. Using, modifying, and distributing it is completely free. There are no license fees or subscriptions.


## Can I host it on my own server?

Yes. Amir is designed for self-hosted deployment. You can set it up with Docker, Docker Compose, or a standard PHP and MariaDB installation on your own server. Your data stays fully under your control.


## Does it support Moadian?

Yes. Amir supports the Moadian system. Each company can configure its own certificate and private key. See the [Moadian setup guide](../invoices/sells/moadian-histories/how-to-use-moadian.en.md) for instructions.


## Does it support multiple companies?

Yes. Amir supports multiple companies simultaneously, and each company can have multiple separate fiscal years.


## Does it support payroll?

Yes. Amir includes a payroll module that covers monthly salary calculation based on attendance, deduction and benefit management, payslip generation, and related reports.


## Is it production-ready?

Amir is under active development and is not yet recommended for production use without independent review and testing. Before using it in production, validate the workflows you need with test data.


## Does Amir include an AI assistant and MCP server?

Yes. The built-in home-page assistant streams permission-scoped replies, guides company setup with manual button confirmation, and offers up to 7 employee self-service tools based on permissions (payslip amounts are never shown in chat). For technical integrations, Amir's MCP server exposes **41 tools** with two-layer authorization and a dedicated `mcp` audit-log channel. See the [AI assistant guide](../management/system/ai-assistant/ai-assistant.en.md) and [MCP server reference](../developer/mcp.en.md).


## How is data privacy handled in the AI features?

When a super admin selects a cloud provider (such as OpenAI, Anthropic, or Gemini), prompts, active fiscal-year context, and authorized tool results leave your server to generate replies. To keep data inside your own network, use local **Ollama** or a self-hosted **OpenAI-Compatible** / **Open Responses** endpoint. API keys are stored encrypted, daily token and RPM limits are enforced, and assistant-created invoices and documents stay unapproved drafts.


## Who can contribute to Amir's development?

Anyone! Amir is an open-source project and contributions from everyone are welcome. See the [contribution guide](https://github.com/Jooyeshgar/FreeAmir/blob/main/CONTRIBUTING.md) for details.


## What technologies does it use?

- **Backend:** Laravel 12 (PHP)
- **Database:** MariaDB
- **Frontend:** Tailwind CSS + Alpine.js
- **Deployment:** Docker / Docker Compose
- **License:** GPL-3.0
