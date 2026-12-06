---
title: Tiers and limits
slug: tiers-and-limits
summary: Every tier side by side, then one table per tier: price, rate limits, rows per query, AI questions, API and MCP access, charts. Trials, and why Hansard is always free.
updated: 2026-12-06
audience: everyone
section: access
order: 200
---

# Tiers and limits

govdata.ca has five tiers. The first two are free. Hansard text is free on every tier, always.

## At a glance

| | Not signed in | Free | Analyst | Newsroom | Institutional |
|---|---|---|---|---|---|
| Price per month (USD) | $0 | $0 | $19 | $79 | $499 |
| Data pages a day | 5 | No limit | No limit | No limit | No limit |
| Requests a minute | 10 | 20 | 120 | 600 | 3,000 |
| Requests a day | 200 | 500 | 10,000 | 100,000 | 1,000,000 |
| Rows per query (Data Explorer, API) | 100 | 500 | 5,000 | 50,000 | 250,000 |
| AI questions | 1 free, ever | 1 free, ever | 10 a day | 50 a day | No daily limit |
| AI questions about non-commercial data (Parliament, refugee claims, border data) | Free, 50 a day | Free, 50 a day | Free, 50 a day | Free, 50 a day | Free, 50 a day |
| Plain-English search | Yes | Yes | Yes | Yes | Yes |
| MCP: docs and policies (no key) | Yes | Yes | Yes | Yes | Yes |
| MCP: pre-computed page tools (API key from your profile) | No | Yes | Yes | Yes | Yes |
| MCP: live data tools (rows capped by the tier) | No | No | 100 calls a month | 500 calls a month | Yes |
| Data API by key | No | No | No | No | Yes |
| MCP calls a day (Analyst, Newsroom: not counting live data) | none | 200 | 1,000 | 5,000 | 30,000 |
| MCP calls a month in total | none | no total | no total | no total | 100,000 |
| Build and save charts | No | Yes | Yes | Yes | Yes |
| Hansard | Free, always | Free, always | Free, always | Free, always | Free, always |

Prices are in US dollars (USD). Paid tiers and data licences are sold by tbay.tk LLC, Helena, Montana. For more than Institutional, ask about a quoted [Enterprise](#enterprise) plan.

Every account, free included, can create an API key on its profile for the MCP's pre-computed page tools: the data behind the Immigration, country, foreign aid, LMIA and MP pages, and public charts, read-only. The MCP's live data tools come with Analyst (100 calls a month) and Newsroom (500 calls a month), counted apart from their daily limit, and with Institutional, where every MCP call counts toward 30,000 a day and 100,000 a month. The data API by key is for Institutional. Days and months are UTC. The documentation is open to everyone, people and AI agents alike.

AI questions that use non-commercial data (House of Commons, LEGISinfo, Immigration and Refugee Board, CBSA and IRCC web pages) never count toward your AI question limit, on any tier. Everyone gets up to 50 of them a day, to stop bots.

## Rules that apply to every tier

- **AI search** returns at most 100 rows per question, whatever your tier. Its no-bulk-export rules apply to everyone. See [AI search](/docs/ai-search/).
- **No bulk export.** A large per-query row limit is for analysis, not for copying whole tables. See the [Acceptable use policy](/docs/acceptable-use/).
- **Daily limits** reset at midnight UTC.
- When you go over a limit, the site answers "rate limit exceeded" and says when to try again.

## Not signed in

| | |
|---|---|
| Price | Free |
| Data pages | 5 a day, then a free sign-in prompt (Hansard pages, the home page and the docs never count) |
| Requests | 10 a minute, 200 a day |
| Rows per query | 100 |
| AI questions | 1 free question per IP address, ever (50 free questions a day across the site) |
| Data available | Grants and contributions, and MP finance tables |
| API and MCP | No key. The docs are open: see [API and MCP](/docs/api-and-mcp/) |
| Charts | View only |

## Free account

| | |
|---|---|
| Price | Free |
| Data pages | No limit |
| Requests | 20 a minute, 500 a day |
| Rows per query | 500 |
| AI questions | 1 free question per account, ever (shared 50 a day across the site) |
| Data available | As above, plus the grants database |
| API and MCP | API key for the MCP's pre-computed page tools, 200 MCP calls a day |
| Charts | Build, save, publish, fork |

## Analyst

| | |
|---|---|
| Price | $19 a month |
| Requests | 120 a minute, 10,000 a day |
| Rows per query | 5,000 |
| AI questions | 10 a day |
| Data available | All tables |
| API and MCP | API key for the MCP's pre-computed page tools, 1,000 MCP calls a day; MCP live data tools, 100 calls a month |
| Charts | Build, save, publish, fork |
| Free trial | 14 days |

## Newsroom

| | |
|---|---|
| Price | $79 a month |
| Requests | 600 a minute, 100,000 a day |
| Rows per query | 50,000 |
| AI questions | 50 a day |
| Data available | All tables |
| API and MCP | API key for the MCP's pre-computed page tools, 5,000 MCP calls a day; MCP live data tools, 500 calls a month |
| Charts | Build, save, publish, fork |
| Free trial | 14 days |

## Institutional

| | |
|---|---|
| Price | $499 a month |
| Requests | 3,000 a minute, 1,000,000 a day |
| Rows per query | 250,000 |
| AI questions | No daily limit |
| Data available | All tables |
| API and MCP | Yes: all MCP tools and the data API by key, with accepted terms; 30,000 MCP calls a day and 100,000 a month |
| Charts | Build, save, publish, fork |

## Enterprise

| | |
|---|---|
| Price | Quoted for each company |
| For | Organisations that need more than Institutional: more than 30,000 MCP or API calls a day or 100,000 a month, larger queries, or terms of their own |
| How | Write to [alex@tbay.tk](mailto:alex@tbay.tk). Enterprise is not sold online. |

## Free trials

- Analyst or Newsroom, 14 days, once per account (one trial in total, not one per tier).
- No card or payment details. The account returns to Free when the trial ends.
- During a trial you get the tier's limits, except AI search: **10 questions a day**, with a countdown after each answer.
- Start a trial from your [profile](/docs/profile/).

## Hansard is always free

Hansard text is always free for personal use, on every tier, with no account needed. Hansard pages never count toward the daily page limit. See [Hansard](/docs/hansard/).

## How to subscribe

Choose a plan on the [Pricing](/pricing/) page. Checkout is hosted by Bolt and payments are made to tbay.tk LLC, in US dollars; your plan is applied to your account as soon as Bolt confirms the payment. You can cancel at any time from your Bolt account.
