---
title: AI search
slug: ai-search
summary: Ask a question in plain words; an AI model writes one read-only database query from the table descriptions, and you get the answer with an explanation. The AI never sees the results.
updated: 2026-11-30
audience: everyone
section: features
order: 30
---

# AI search

AI search answers questions that need a real query, such as totals, rankings and comparisons across tables. It is on the AI page (Ask AI), next to the free [plain-English search](/docs/plain-english-search/).

## How it works

1. You type a question of up to 600 characters.
2. The AI model (Google Gemini) receives **your question and a description of our tables**: table names, columns, indexes and category codes. It does **not** receive any data rows.
3. The model writes **one read-only query** and a short explanation.
4. govdata.ca checks the query and runs it on our own servers. The rows go to you. **They are never sent to the AI model.**
5. If the query fails, the model gets one chance to fix it. It sees only the error message, with any values hidden.

Questions about what was said in Parliament are sent to the [Hansard search](/docs/hansard/) instead of a database query.

## Examples that work

- "Which ten departments gave the most in grants to Ontario recipients in 2024-2025?"
- "MPs who voted against their own caucus most often since 2021"
- "What did MPs say about the carbon tax in 2019?" (answered from Hansard)

## Read-only, always

- The database account used by AI search can only read.
- Every query is checked before it runs: one SELECT statement, known tables only, no changes, no files, no system tables.
- It runs in a read-only transaction with a 12-second time limit.
- At most **100 rows** come back per question.

## No bulk export

AI search is for answers and the raw data behind them, not for downloading tables. These rules are enforced by the code, not just by asking the model:

- No paging (no OFFSET or "LIMIT a, b").
- No unfiltered listings of a table.
- No filters that only walk through id ranges, list 10 or more ids, or are always true.
- A raw (not summarised) result is withheld when it would be 25% or more of its table. For small tables (up to 80 rows), the limit is 20 rows.
- Each person (account or IP address) can receive at most **2,000 raw rows from any one table in 30 days**.

When a result is withheld, you see its size, and a suggestion to ask a narrower question or for a summary. Summaries (counts, totals, averages, top 10) are not limited this way.

## How many questions you can ask

AI search costs us money for every question, so it is limited.

| Who | AI questions |
|---|---|
| Not signed in, or free account | 1 free question per IP address or account, ever |
| All free questions together | 50 a day across the whole site |
| Free trial of a paid tier | 10 a day, with a countdown after each answer |
| Analyst | 10 a day |
| Newsroom | 50 a day |
| Institutional | No daily limit |

Daily limits reset at midnight UTC. A question that fails because the model could not plan a query is not counted.

Plain-English search is free and has no question limit (normal rate limits apply).

## What we keep

We record each question, the query, how many rows came back, your account (if signed in) and a scrambled form (a keyed hash) of your IP address. We use this to apply the limits above and to improve the service. See the [Privacy policy](/docs/privacy-policy/).

Do not type personal information about yourself or others into a question. The question text is sent to Google.
