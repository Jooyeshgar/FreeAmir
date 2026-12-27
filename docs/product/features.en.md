---
title: "Features"
description: "Complete feature list for Amir, an open-source Iranian accounting and ERP platform"
---

# Amir Features

Amir is an open-source Iranian accounting and ERP platform offering a comprehensive set of capabilities for financial management, inventory, human resources, and tax compliance.


## Financial Management

Amir's double-entry accounting provides a solid foundation for recording all financial transactions.

- Double-entry accounting (debit/credit)
- Journal entries
- General ledger
- Trial balance
- Balance sheet
- Profit & loss
- Financial reports


## Purchasing & Sales

Complete sales and purchase cycle management from creation to tracking.

- Customer management
- Supplier management
- Sales and purchase invoicing
- Purchasing workflow
- Sales and purchase returns


## Inventory & Goods

Perpetual inventory system with moving weighted-average cost calculation.

- Warehouse management
- Inter-warehouse transfers
- Stock tracking
- Cost of goods calculation (weighted average)
- Product management


## Human Resources

Employee management, attendance, and payroll.

- Employee management
- Attendance
  - Clock-in and clock-out tracking
  - Daily and monthly work tracking
  - Data import from external sources
- Salary and payroll
  - Monthly payroll calculation
  - Deductions, bonuses, and benefits management
  - Payslips
  - Payroll reports


## Tax & Compliance

Full support for Iranian tax requirements and the Moadian system.

- Full Moadian system integration
- Each company has its own certificate and private key
- Tax reports
- [Moadian setup guide](../invoices/sells/moadian-histories/how-to-use-moadian.en.md)


## Administration

Management features for multi-branch organizations.

- Multi-company support
- Multiple fiscal years per company
- Role and permission system
- User management


## AI Assistant & MCP Integration

Amir offers two distinct tracks for AI workflows:

### Built-in Accounting AI Assistant (Business / Operational)
- Home-page streaming chat with up to 10 permission-aware suggested prompts
- Chat history, conversation resumption scoped to the active company and fiscal year, and live daily token quota display
- Guided company setup alongside the onboarding wizard, requiring manual **Confirm and save** / **Cancel** button review
- Up to 7 employee self-service tools based on permissions (payslip amounts and details are never shown in chat)
- Assistant-created invoices and documents stay as unapproved drafts for manual review
- 15 natively supported text providers (including local **Ollama** and self-hosted **OpenAI-Compatible** endpoints), encrypted API key storage, connection testing, daily token/RPM limits, and usage reporting
- [AI assistant guide](../management/system/ai-assistant/ai-assistant.en.md) · [AI settings & usage](../management/system/ai-settings/ai-settings.en.md)

### MCP Server (Technical / Integration)
- 41 structured tools covering financial reports, forecasts, invoices, customers, products, bank/cash accounts, chart of accounts, documents, cheques, chequebooks, audit logs, and user guides
- Connects via `POST /api/mcp` (60 requests/min/user) or `php artisan mcp:serve` (stdio)
- Two-layer authorization (user Spatie permissions + Sanctum token abilities) and dedicated `mcp` activity-log channel
- [API tokens guide](../management/system/api-tokens/api-tokens.en.md) · [MCP server reference](../developer/mcp.en.md)


## Technology & Deployment

- Laravel service-oriented architecture
- Docker and Docker Compose deployment
- Standard PHP and MariaDB installation
- Responsive user interface

