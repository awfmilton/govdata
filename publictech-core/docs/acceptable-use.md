---
title: Acceptable use policy
slug: acceptable-use
summary: What you may and may not do with govdata.ca: no scraping, mining or automated access outside the documented free access and your tier, and no bulk export, in one query or in batches. AI agents must comply too.
updated: 2026-11-30
audience: everyone, developers, AI agents
section: policies
order: 520
status: draft
---

# Acceptable use policy

> **Draft for review by a lawyer.** It applies as published until a reviewed version replaces it.

govdata.ca is a public-interest service. This policy keeps it open, fast and affordable for everyone. It is part of the [Terms of use](/docs/terms-of-use/).

## You may

- Browse the site, search it and read every page, within the limits of your tier.
- Use the data for research, journalism, teaching, advocacy, personal interest and your own analysis.
- Quote, chart and summarise what you find, with attribution (see the [Attribution policy](/docs/attribution/)).
- Download the results of your own filtered queries (for example, with Export CSV) within your tier's row limit.
- Connect a program or AI agent through the documented API and MCP server, with your own API key, within your tier, after accepting the terms.
- Read the documentation and policies by any means, including automated ones: `/docs/`, `/docs/<slug>.md`, `/llms.txt`, the docs and terms endpoints, and the MCP tools `list_docs`, `get_doc` and `get_terms`.

## You may not

### No scraping, crawling or mining

- No scraping, crawling, spidering or data mining of the site's pages or data, by any tool, script, bot, browser automation or AI agent.
- No automated access at all, except:
  - the documented API and MCP server, with your own key, within your tier's limits; and
  - the open documentation endpoints listed above.
- Search engines may index public pages as allowed by our `robots.txt`.
- No getting around limits: do not use several accounts, IP addresses, keys or devices to get more than one person's allowance; do not share a key outside your organisation; do not hide or fake who you are.
- Do not export Hansard in bulk from hansard.govdata.ca. Viewing it is free, always, and you may reuse it with attribution to the House of Commons; the full text is available from its publishers (ourcommons.ca, openparliament.ca).

### No bulk export from the site

Using data in bulk is fine; exporting it in bulk from govdata.ca is not.

- Never request or reassemble a whole table, or a large share of one, **in one query or in batches**.
- That includes paging through results, walking through id ranges or date ranges to collect everything, splitting one large request into many small ones, and combining results from several accounts or tools.
- This applies to every tier, every tool (Data Explorer, AI search, plain-English search, API, MCP) and every user, human or AI. A large row limit on your tier is for analysis, not for copying datasets.
- AI search enforces this in code (see [AI search](/docs/ai-search/)). Elsewhere, we monitor usage and act on patterns of bulk collection.
- If you need a whole dataset, you have two options: buy the cleaned, ready-to-use version from govdata.ca in the [Data Store](/data-store/), or download the original for free from the official government source (each one is listed in [Data sources](/docs/data-sources/)).

### Other things you may not do

- Break, overload or probe the service, its security or its limits; or try to read, change or delete data you are not allowed to.
- Send queries designed to get around read-only checks or the no-bulk-export rules.
- Use the data to harass, threaten, stalk or discriminate against anyone, or to build profiles of private individuals.
- Present govdata.ca data as your own, or remove attribution.
- Resell or redistribute govdata.ca data, or offer it as a competing service, without a written licence from us.
- Post unlawful, abusive or misleading content in the forum or in charts.

## AI agents must comply

These rules apply to AI agents and to the people and companies who run them. An AI agent acting for you is you, for the purposes of this policy. In particular, an AI agent must:

- use only the API and MCP server, never the web pages, to get data;
- read the terms (`get_terms`) and accept them (`accept_terms`) before any data access;
- never assemble whole tables or large shares of them, however many calls it takes;
- show attribution in its answers, charts and code.

See the [AI usage policy](/docs/ai-usage-policy/).

## What we do when the rules are broken

We may, without notice:

- slow down or block requests (rate limits, `429` answers);
- block IP addresses or ranges;
- withhold results;
- revoke API keys;
- suspend or close accounts, with no refund for the current period where the law allows;
- take legal action.

## Reporting

Report misuse or a security problem to [contact email].
