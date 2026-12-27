# Amir: Free Open-Source Accounting & ERP for Iran

**[نسخه فارسی](README.md)**

**Project status:** Amir is under active development and is not yet recommended for production use without independent review and testing. Before using it in production, validate the workflows you need with test data.

## Introduction

**Amir** is an open-source accounting and ERP platform for Iranian businesses. The project focuses on double-entry bookkeeping, sales and purchase invoices, inventory cost flows, fiscal-year operations, payroll, and compliance with Iranian tax requirements including the Moadian system.

---

## Key Features

| Category | Capabilities |
|---|---|
| **Financial Accounting** | Double-entry accounting, journal entries, general ledger, balance sheet, profit & loss |
| **Purchasing & Sales** | Customers, suppliers, sales & purchase invoicing, returns |
| **Inventory** | Warehouse management, stock tracking, weighted average costing |
| **Human Resources** | Employees, attendance, payroll, payslips |
| **Tax** | Moadian integration, tax reports |
| **Administration** | Multi-company, multiple fiscal years, roles & permissions |
| **AI & MCP** | Built-in streaming AI assistant (15 providers including local Ollama), guided company setup with manual review, employee self-service, and a 41-tool MCP server with two-layer authorization |

---

## Quick Installation

### 1. Windows exe (not recommended for production)

Download the Windows executable from the [Releases](https://github.com/Jooyeshgar/FreeAmir/releases/) page.

### 2. Single Docker command (quick testing, not recommended for production)

```bash
docker run -d --name freeamir -p 80:80 ghcr.io/jooyeshgar/freeamir-all-in-one:latest
```

The application is available at http://localhost once running.

### 3. Docker Compose (production)

```bash
mkdir freeamir && cd freeamir
curl -O https://raw.githubusercontent.com/Jooyeshgar/FreeAmir/main/docker/production/docker-compose.prebuilt.yml
curl -O https://raw.githubusercontent.com/Jooyeshgar/FreeAmir/main/docker/production/.env.example
cp docker-compose.prebuilt.yml docker-compose.yml
cp .env.example .env
# Edit .env as needed
docker compose up -d
```

> The full installation guide is at [docs/deployment/INSTALLATION.en.md](docs/deployment/INSTALLATION.en.md).

### Default login credentials

| Email | Roles |
|---|---|
| `admin@example.com` | Super Admin |
| `accountant@example.com` | Accountant |
| `seller@example.com` | Seller |
| `warehouse@example.com` | Warehousekeeper |

Password for all accounts: `password`

---

## Development

### Using Laravel Sail

```bash
sail up -d
sail artisan test
sail npm run dev
```

Before changing accounting logic, read the [programmer guide](docs/developer/README.en.md). Changes that affect financial calculations must include tests.

---

## Documentation

| Section | Persian | English |
|---|---|---|
| Features | [features.md](docs/product/features.md) | [features.en.md](docs/product/features.en.md) |
| Comparison | [comparison.md](docs/product/comparison.md) | [comparison.en.md](docs/product/comparison.en.md) |
| FAQ | [faq.md](docs/product/faq.md) | [faq.en.md](docs/product/faq.en.md) |
| Roadmap | [roadmap.md](docs/product/roadmap.md) | [roadmap.en.md](docs/product/roadmap.en.md) |
| Screenshots | [screenshots.md](docs/product/screenshots.md) | [screenshots.en.md](docs/product/screenshots.en.md) |
| Documentation index | [docs/menu/documentation.md](docs/menu/documentation.md) | [docs/menu/documentation.en.md](docs/menu/documentation.en.md) |
| Installation guide | [docs/deployment/INSTALLATION.md](docs/deployment/INSTALLATION.md) | [docs/deployment/INSTALLATION.en.md](docs/deployment/INSTALLATION.en.md) |
| User guide | [docs/menu/documentation.md](docs/menu/documentation.md) | [docs/menu/documentation.en.md](docs/menu/documentation.en.md) |
| HR management | [docs/hr/README.md](docs/hr/README.md) | [docs/hr/README.en.md](docs/hr/README.en.md) |
| Accounting concepts | [docs/accounting/README.md](docs/accounting/README.md) | [docs/accounting/README.en.md](docs/accounting/README.en.md) |
| Accounting AI Assistant | [ai-assistant.md](docs/management/system/ai-assistant/ai-assistant.md) | [ai-assistant.en.md](docs/management/system/ai-assistant/ai-assistant.en.md) |
| AI Settings & Usage | [ai-settings.md](docs/management/system/ai-settings/ai-settings.md) | [ai-settings.en.md](docs/management/system/ai-settings/ai-settings.en.md) |
| API Tokens for MCP | [api-tokens.md](docs/management/system/api-tokens/api-tokens.md) | [api-tokens.en.md](docs/management/system/api-tokens/api-tokens.en.md) |
| MCP Server reference | [docs/developer/mcp.md](docs/developer/mcp.md) | [docs/developer/mcp.en.md](docs/developer/mcp.en.md) |
| Programmer guide | [docs/developer/README.md](docs/developer/README.md) | [docs/developer/README.en.md](docs/developer/README.en.md) |

---

## Contributing

Contributions are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md) for bug reports, feature requests, and pull requests.

### Ways to contribute

- **Bug reports:** Use GitHub Issues
- **Feature requests:** Create an Issue with the feature request label
- **Pull requests:** Fork, create a branch, add tests, and submit a PR

---

## Roadmap

- [x] Double-entry accounting
- [x] Sales & purchase invoicing
- [x] Inventory & cost of goods
- [x] Attendance tracking
- [x] Payroll
- [x] Multi-company support
- [x] Multiple fiscal years
- [x] Full Moadian integration
- [ ] Company-specific roles
- [ ] Workflow approvals
- [x] Audit logs
- [x] MCP server (41 tools with two-layer authorization and `mcp` audit channel)
- [x] Built-in web AI assistant (streaming chat, onboarding review, employee self-service)
- [ ] API expansion (REST)
- [ ] Mobile / PWA support

---

## FAQ

**Is Amir really free?**
Yes. Amir is released under the GPL-3 license with no license fees or subscriptions.

**Can I host it on my own server?**
Yes. Amir is designed for self-hosted deployment. Your data stays fully under your control.

**Does it support Moadian?**
Yes. Amir supports the Moadian system. Each company can configure its own certificate and private key. [Moadian setup guide](docs/invoices/sells/moadian-histories/how-to-use-moadian.en.md)

**Does it support multiple companies?**
Yes. Amir supports multiple companies with independent fiscal years.

**Does it support payroll?**
Yes. Salary calculation, attendance, payslips, and reports are all included.

**Does the AI assistant send financial data externally?**
When a super admin selects a cloud provider (such as OpenAI, Anthropic, or Gemini), prompts and authorized tool outputs leave your server to generate replies. To keep data inside your network, use local **Ollama** or a self-hosted **OpenAI-Compatible** endpoint. Assistant-created invoices and documents remain unapproved drafts, daily token and RPM limits are enforced, and payslip amounts are not shown in employee chat.

**Is it production-ready?**
Amir is under active development. Evaluate with test data before production use.

---

## License

This project is released under the GPL-3 license. See [LICENSE](LICENSE) for details.
