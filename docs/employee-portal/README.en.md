---
title: "Employee Portal Guide"
description: "Find employee self-service pages for personal details, attendance, payroll slips, requests, and AI assistant self-service tools."
---

# Employee Portal Guide

[Documentation index](../menu/documentation.en.md) · [فارسی](README.md)

My Portal is for viewing your own employee information. Access requires a signed-in user account linked to an employee record and the email-verification feature to be enabled. These pages show only that employee's data; managers process requests in [HR](../hr/README.en.md).

## Guides in menu order

1. [Dashboard](dashboard/dashboard.en.md): summary of attendance, requests, monthly attendance, and payroll.
2. [My Attendance](attendance-logs/attendance-logs.en.md): daily logs and date search.
3. [Monthly Attendance](monthly-attendances/monthly-attendances.en.md): monthly figures and daily details.
4. [My Payrolls](payrolls/payrolls.en.md): amounts, status, and payroll items.
5. [My Requests](personnel-requests/personnel-requests.en.md): submit and follow leave and other requests.
6. [My Information](employee/employee.en.md): view your record and make limited account edits.

If the portal returns HTTP 403, ask support to check the account-to-employee link. If a list is empty, ask the responsible team whether records exist for your employee, company, and fiscal period. The current information form changes only your first name, last name, email, and password; ask HR to correct phone numbers, address, or other employee details.

## Employee self-service in the AI assistant

When your account is linked to an employee record and has `ai.use`, the home-page [Accounting AI Assistant](../management/system/ai-assistant/ai-assistant.en.md) offers up to 7 self-service tools scoped strictly to **your own** record. Each tool is available only if you also hold its corresponding employee-portal permission:

- `get_my_employee_profile`: employee details, work shift, and remaining paid leave (`employee-portal.employee.show`).
- `list_my_attendance_logs`: daily attendance logs (`employee-portal.attendance-logs`).
- `list_my_monthly_attendances`: monthly attendance summaries (`employee-portal.monthly-attendances`).
- `list_my_payrolls`: payslip list — **period, status, and issue date only** (`employee-portal.payrolls`).
- `list_my_personnel_requests`: your own personnel requests (`employee-portal.personnel-requests.index`).
- `create_my_personnel_request`: submits a pending request after explicit confirmation of type, date, and times in chat (`employee-portal.personnel-requests.store`).
- `cancel_my_personnel_request`: cancels a pending request after explicit confirmation (`employee-portal.personnel-requests.destroy`).

> [!IMPORTANT]
> **Payslip amounts and details are never displayed in chat.** Open **My Portal → My Payrolls** ([My Payrolls guide](payrolls/payrolls.en.md)) to view earnings, deductions, net pay, and payroll line items. Managers always approve or reject submitted personnel requests.
