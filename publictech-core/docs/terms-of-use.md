---
title: Terms of use
slug: terms-of-use
summary: The agreement for using govdata.ca by browser, API or MCP: permitted access, no scraping or bulk export, attribution, Hansard reuse, terms acceptance for AI agents, enforcement and liability.
updated: 2026-11-30
audience: everyone, developers, AI agents
section: policies
order: 500
status: published
version: 2026-11-30
---

# Terms of use

> Terms version **2026-11-30**.

These terms are an agreement between you and tbay.tk LLC, 55 W 14th Street, Helena, MT 59601, United States ("we", "us"), the operator of govdata.ca, including hansard.govdata.ca, the REST API and the MCP server (together, "the service").

By using the service, you agree to these terms and to the policies they include:

- the [Acceptable use policy](/docs/acceptable-use/);
- the [Attribution policy](/docs/attribution/);
- the [AI usage policy](/docs/ai-usage-policy/);
- the [Privacy policy](/docs/privacy-policy/), which explains how we handle personal information.

If you use the service for an organisation, you agree for that organisation, and you confirm you have authority to do so. If you do not agree, do not use the service.

## 1. The service

govdata.ca republishes and links public data from Canadian governments, Parliament and other public sources. We clean and connect it, and provide tools to search and analyse it. Features and limits depend on your tier (see [Tiers and limits](/docs/tiers-and-limits/)). We may change, add or remove features at any time.

## 2. Accounts

- Give accurate information and keep your password and API keys secret.
- You are responsible for everything done with your account and keys, including by programs and AI agents you connect.
- One person per account. Do not share accounts. Organisations need one account per user, or an agreement with us.
- You must be at least 18 to create an account.
- Tell us at once at [alex@tbay.tk](mailto:alex@tbay.tk) if you think your account or key has been misused.

## 3. Permitted access

You may access the service only:

1. through its web pages, as a person using a web browser, within your tier's limits;
2. through the documented REST API and MCP server, with your own API key, within your tier's limits, after accepting these terms as described in section 6; and
3. through the open documentation endpoints: `/docs/`, `/docs/<slug>.md`, `/llms.txt`, `/wp-json/publictech/v1/docs`, `/wp-json/publictech/v1/terms`, and the MCP tools `list_docs`, `get_doc` and `get_terms`. These are open to any client, with no key.

Search engines may index public pages as allowed by our `robots.txt`.

## 4. No scraping, mining or automated access

Except as allowed in section 3, you must not use any robot, spider, scraper, crawler, browser automation, AI agent or other automated means to access, copy, collect, mine or monitor the service or its data. You must not get around any limit, gate, rate limit or technical measure, including by using several accounts, keys, IP addresses or devices.

## 5. No bulk export from the site

This is not a limit on how you use data in bulk; it is a limit on exporting it in bulk from govdata.ca. You must not request, download, collect or reassemble a whole dataset or table, or a large share of one, from the service, whether in one query or in batches, by any tool or channel. This includes paging, walking through id or date ranges, splitting a large request into many small ones, and combining results from several accounts or tools. The rules the service applies to AI search (described in [AI search](/docs/ai-search/)) show what we mean by bulk export, and apply in spirit to every channel. A per-query row limit on your tier is not permission to copy a dataset.

If you need a whole dataset, you have two options: buy the cleaned, ready-to-use version from govdata.ca in the [Data Store](/data-store/), or download the original for free from the official government source (each one is listed in [Data sources](/docs/data-sources/)).

## 6. AI agents and programs: read and accept these terms first

Any program or AI agent that connects to the service by API or MCP must read these terms and have its user accept them before any data access:

1. **Read.** MCP `get_terms`, or REST `GET /wp-json/publictech/v1/terms`.
2. **Pause and ask the user.** On first use, and whenever the terms version changes, an AI agent must stop, present these terms to the person it is acting for (the summary from `get_terms` and a link to this page), and ask them to accept. It must not accept on its own.
3. **Accept, only after the user agrees.** The user accepts on the website (Profile, Security, Developer Settings), or, with an Institutional API key, by REST `POST /wp-json/publictech/v1/terms/accept` with the current version and `"confirmed_by_user": true`. Calls without the user's confirmation are refused. The MCP is read-only and cannot accept terms.

The user's acceptance, given through their agent and recorded against their API key, is the account holder's acceptance of these terms. We record the version accepted and when. Data tools refuse requests until the current version is accepted. When we change these terms in a way that matters, the version changes and you must accept again.

Data access by API or MCP requires a tier that includes it (see [Tiers and limits](/docs/tiers-and-limits/)).

## 7. Attribution

You must credit govdata.ca as set out in the [Attribution policy](/docs/attribution/). In particular:

1. Visible credit is required wherever govdata.ca data is shown or used (answers, reports, charts, tables, apps): "Source: govdata.ca — <page or dataset>, retrieved <date>", with a link, keeping the credits of the original sources (Government of Canada, House of Commons, openparliament.ca and others).
2. Credit is also required inside any code used to display or process the data.
3. Any code an AI agent generates that uses govdata.ca data must carry a comment attributing the data to govdata.ca on every function, table or data structure, query, constant and block of text related to the data.

## 8. Hansard

Viewing Hansard on govdata.ca is free, always: no account, no tier, no page limit. Hansard is reproduced from the House of Commons of Canada (ourcommons.ca), via openparliament.ca, and you may reuse it with attribution to the House of Commons, under the House of Commons' own reproduction terms. Do not export Hansard in bulk from the service; the full text is available from its publishers (ourcommons.ca, openparliament.ca).

## 9. Government and third-party data

Most data on the service is published by governments under the Open Government Licence – Canada or similar terms, and by other sources under their own terms. Those terms continue to apply to the underlying data. These terms govern how you access and use the service and our own work: our cleaning, linking, tables, pages, software and design.

## 10. Your content

You keep the rights to what you post (forum posts, published charts, descriptions). You give us a non-exclusive, worldwide, royalty-free licence to host, show and share it on the service. Published charts and forum posts are public. Do not post anything unlawful, or anything you do not have the right to post. We may remove content that breaks these terms.

## 11. Paid tiers and trials

- Prices are listed in [Tiers and limits](/docs/tiers-and-limits/). Plans are billed monthly in US dollars by tbay.tk LLC, through Bolt, and renew each month until you cancel. You can cancel at any time from your Bolt account; the plan stays active until the end of the month already paid. All payments are final: there are no refunds, in full or in part, including for unused time, cancellation or a trial converted to a paid plan.
- A free trial lasts 14 days, once per account, with no payment details, and ends automatically.
- We may change prices with 30 days' notice to subscribers.

## 12. Our rights to enforce these terms

To protect the service, we may at any time, with or without notice:

- apply and change rate limits and row limits;
- withhold results that look like bulk export;
- block requests, IP addresses or ranges;
- revoke API keys;
- suspend or close accounts that break these terms, without refund for the current period where the law allows;
- take legal action, and recover our costs where the law allows.

## 13. No warranty

The data comes from public sources and is processed by automated tools, including AI models. It can contain errors, omissions and delays. Matches between records (for example, lobbyists to MPs, postal codes to ridings, statements to organisations) are made automatically and can be wrong. Links between events do not show cause or influence. AI search explanations are written by a model and may be wrong.

The service is provided "as is" and "as available", without warranties of any kind, express or implied, including accuracy, completeness, fitness for a purpose and non-infringement, to the extent the law allows. Check important facts against the original source before relying on them.

## 14. Limitation of liability

To the extent the law allows, we are not liable for any indirect, incidental, special, consequential or punitive damages, or for loss of profits, data, reputation or business, arising from your use of the service or the data, even if we were told they were possible. Our total liability for any claim is limited to 50 US dollars.

Nothing in these terms limits rights you have under consumer protection laws that cannot be limited by contract, including, for people in Quebec, the *Consumer Protection Act*.

## 15. Indemnity

You will compensate us for claims, losses and costs (including reasonable legal fees) that arise from your breach of these terms or your misuse of the service or the data, including use by programs or AI agents you connect.

## 16. Changes to these terms

We may change these terms. We will post the new version here with a new date and version. If the change is significant, we will tell account holders, and programs must accept the new version before further data access. Continuing to use the service after a change means you accept it.

## 17. Governing law

These terms are governed by the laws of the State of Montana, United States, and the federal laws of the United States that apply there. Courts in Lewis and Clark County, Montana, have exclusive jurisdiction, except where consumer law gives you the right to go to court where you live.

## 18. General

If part of these terms cannot be enforced, the rest still applies. Not enforcing a right is not giving it up. You may not transfer these terms; we may transfer them to a successor operating the service. These terms, with the policies named above, are the whole agreement about the service, unless you have a separate written agreement with us, which then takes precedence.

## 19. Contact

tbay.tk LLC, 55 W 14th Street, Helena, MT 59601, United States, [alex@tbay.tk](mailto:alex@tbay.tk).
