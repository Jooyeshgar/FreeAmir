---
title: "AI Settings & Usage Reporting"
description: "Configure 15 AI providers, encrypted API keys, connection testing, daily token and RPM limits, and review usage and conversations as super admin."
---

# AI Settings & Usage Reporting

Super-admin menu paths: **Management → AI Settings** and **Management → AI Usage & Conversations**. Both pages require the `access-super-admin-panel` permission (with email verification enabled).

## 1. Enabling & Choosing a Provider

At the top of **AI Settings**, toggle the assistant on or off. Amir supports **15 text providers** configured in `laravel/ai`:

| Key | Provider Label | Default Model | API Key Required | Custom Base URL |
|---|---|---|---|---|
| `openai` | OpenAI | `gpt-4.1-mini` | Yes | Yes |
| `anthropic` | Anthropic (Claude) | `claude-sonnet-4-5` | Yes | Yes |
| `gemini` | Google Gemini | `gemini-2.5-flash` | Yes | Yes |
| `openrouter` | OpenRouter | `openai/gpt-4.1-mini` | Yes | Yes |
| `openai-compatible` | OpenAI-Compatible | `gpt-4.1-mini` | No | Yes (**required**) |
| `open-responses` | Open Responses | `gpt-4.1-mini` | No | Yes (**required**) |
| `deepseek` | DeepSeek | `deepseek-chat` | Yes | No |
| `groq` | Groq | `llama-3.3-70b-versatile` | Yes | No |
| `mistral` | Mistral | `mistral-small-latest` | Yes | No |
| `ollama` | Ollama (Local) | `llama3.2` | No | Yes |
| `xai` | xAI (Grok) | `grok-3-mini` | Yes | No |
| `cohere` | Cohere | `command-a-03-2025` | Yes | Yes |
| `azure` | Azure OpenAI | `gpt-4.1-mini` | Yes | Yes |
| `bedrock` | AWS Bedrock | `anthropic.claude-3-5-sonnet-20241022-v2:0` | Yes | No |
| `laravel-cloud` | Laravel Cloud | `openai/gpt-4.1-mini` | Yes | Yes |

- `openai-compatible` and `open-responses` **require** a Base URL.
- `ollama` (default URL `http://localhost:11434`) does not require an API key.

## 2. Privacy & Data Egress

- When using **cloud providers** (OpenAI, Anthropic, Gemini, and other external APIs), user prompts, active fiscal-year context, and authorized tool outputs are sent to that provider to generate responses.
- To keep data inside your own network, use local **Ollama** or a self-hosted **OpenAI-Compatible** / **Open Responses** endpoint.

## 3. Encrypted Token Storage & Connection Testing

- **API tokens** are encrypted with `Crypt::encryptString` in the database and displayed masked. Leaving the field empty preserves the currently saved encrypted token.
- **Test Connection** runs a streaming check (15-second timeout) and reports success or error along with latency in milliseconds. It evaluates unsaved form overrides directly.

## 4. Daily Token Limits & RPM Quotas

Default limits apply to every user and company without a custom override:

- **Default User Daily Token Limit:** `50,000`
- **Default Company Daily Token Limit:** `500,000`
- **Default Requests Per Minute (RPM):** `15` (allowed range: `1–1000`)

Under **Per-User & Per-Company Token Limits**, create overrides (or disable access) scoped to a **Company**, a **User**, or a **User in Company**. For a user, a user-in-company override takes precedence over a global user override; company limits check the company override.

## 5. AI Usage & Conversations

Open **Management → AI Usage & Conversations** to:

- Filter by date range (**Today**, **Last 7 days**, **Last 30 days**, **All time**), company, and user.
- Inspect totals for requests, prompt tokens, completion tokens, and total tokens.
- Review **Usage by User** and **Usage by Day** tables. (When an upstream stream omits usage metadata, token counts are estimated.)
- Browse **Conversations** and read stored transcripts.

> [!NOTE]
> Assistant conversations are persisted for history resumption and management review. See the [Accounting AI Assistant guide](../ai-assistant/ai-assistant.en.md) for the user workflow.

[Back to Management guide](../../README.en.md)
