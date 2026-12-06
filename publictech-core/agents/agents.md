# govdata.ca for AI agents

govdata.ca makes Canadian public data linked and searchable: federal grants and contributions, Members of Parliament (expenses, votes, bills, lobbying), Hansard (House of Commons debates since 1994, English and French), immigration since 1964, foreign aid and country pages. It is a product of tbay.tk LLC, Helena, Montana.

This file is the one place that lists what govdata.ca tells AI agents. The same text is the web page {{base}}/agents/. Terms version in force: {{terms_version}}.

## Read this first

1. Reading the documentation is open to everyone: no key, no account.
2. Getting data needs an API key AND accepted terms (version {{terms_version}}). Any account, free included, can make a key for the pre-computed page tools; live data tools come with Analyst, Newsroom and Institutional.
3. Your user accepts the terms on the website. The MCP is read-only: it never accepts terms or changes anything about any account.
4. Use the MCP server first, then the REST API. Do not scrape web pages.
5. No bulk export, ever. Credit govdata.ca wherever its data is shown or used.

## Connect with MCP (preferred)

- Endpoint: `{{base}}/wp-json/publictech-mcp/v1/rpc`
- Transport: JSON-RPC 2.0 over HTTP POST (streamable HTTP). Protocol version 2024-11-05.
- Server description: `GET {{base}}/wp-json/publictech-mcp/v1/manifest`
- Authentication: header `Authorization: Bearer <your API key>`. The key is only needed for page and data tools. Every call with a key counts toward the account's daily MCP limit.

Without a key you can call `initialize`, `ping`, `tools/list` and the open tools:

| Open tool | What it does |
|---|---|
| `list_docs` | Lists the documentation and policies |
| `get_doc` | Returns one document as Markdown (argument `slug`) |
| `get_terms` | Returns the terms and policies, with the version to accept |
| `get_policy` | One policy: terms, acceptable-use, privacy, ai-usage, attribution, advertising, data-licences, tiers, api-and-mcp, store |
| `get_agents_guide` | This guide |

With a key from any account (free included), after the terms are accepted: the pre-computed page tools, read-only.

| Tool | What it does |
|---|---|
| `account.limits` | Your tier, the tools on your plan, MCP calls today and the daily limit |
| `pages.list` | The keys, slugs and ids the page tools take |
| `page.immigration`, `page.country`, `page.countries`, `page.foreign_aid`, `page.lmia`, `page.mp` | The data behind those pages, as the site shows it |
| `charts.public`, `chart.public` | Published charts and their data |

With a key from Analyst (100 calls a month), Newsroom (500 a month) or Institutional, also the live data tools (rows capped by the tier):

| Tool | What it does |
|---|---|
| `mp.search` | Searches Members of Parliament by name, party, region or postal-code prefix |
| `mp.spending` | Spending of one Member of Parliament by fiscal year and category |
| `grants.search` | Searches federal grants and contributions (recipient, region, category, amount, dates) |
| `schemas.health` | Status of the connected databases |
| `transactions.stream` | Raw rows from a table, only on tiers with access to all tables, and capped by the tier's row limit |

MCP resources (`resources/list`, `resources/read`): `publictech://schemas`, `publictech://tier`, `publictech://glossary`.

Steps for a new session:

1. Call `initialize`. Its instructions repeat the rules on this page.
2. Call `get_terms`. Show the summary and the link {{base}}/docs/terms-of-use/ to your user and ask them to accept them on the website (Profile, Security, Developer Settings). Again whenever the version changes.
3. Call the page or data tools. If one answers "terms not accepted" (MCP error code `-32010`), go back to step 2. Do not try another route.

## Use the REST API

Base: `{{base}}/wp-json/publictech/v1/`

Open, no key (any origin allowed, cacheable for an hour):

| Request | What you get |
|---|---|
| `GET /docs` | Index of the documentation (slug, title, summary, updated, urls) |
| `GET /docs/<slug>` | One document, Markdown inside JSON |
| `GET /terms` | The terms to accept, with the version |
| `GET {{base}}/docs/<slug>.md` | One document as raw Markdown |
| `GET {{base}}/llms.txt` | Short plain-text guide for AI clients |
| `GET {{base}}/agents.md` | This file |

With an API key (`Authorization: Bearer <key>`):

| Request | What you get |
|---|---|
| `POST /terms/accept` with `{"version":"{{terms_version}}"}` | Records acceptance of the terms |
| `GET /stream/<schema>/<table>` | Rows from a table, within your tier's row limit |
| `GET /export/<id>` | A saved query's result, within your tier's limits |
| `GET /schema/<schema>/<table>` | Column names of a table (no data) |

Other endpoints exist for the website itself (for example MP search and charts). They are for the pages, not for programs. Use MCP or the endpoints above.

## AI search and plain-English search

These are features of the AI page on the website, for people. Agents must not call their page endpoints. Use MCP instead. This is what they do, so you can explain them to your user.

**Plain-English search** looks for your words in every public table at once: names, organisations, places, bill numbers such as C-69, postal codes, topic words and a year. It does not use an AI model. It is free, has no question limit, and shows up to 20 rows per section (100 when you open one table). Normal rate limits apply.

**AI search** answers questions that need totals, rankings or comparisons:

- A question has up to 600 characters.
- An AI model (Google Gemini) sees the question and a description of the tables (names, columns, indexes, category codes). It never sees data rows.
- The model writes one read-only query. govdata.ca checks it (one SELECT, known tables only, no changes) and runs it on its own servers with a 12-second limit.
- At most 100 rows come back per question.
- Questions about what was said in Parliament go to the Hansard search instead.
- Do not put personal information in a question: the question text is sent to Google.

AI questions per day, by tier (limits reset at midnight UTC):

| Who | AI questions |
|---|---|
| Not signed in, or Free | 1 free question per IP address or account, ever |
| All free questions together | 50 a day across the whole site |
| Free trial of a paid tier | 10 a day |
| Analyst | 10 a day |
| Newsroom | 50 a day |
| Institutional | No daily limit |

## No bulk export

This rule applies to every tier and every route: MCP, REST, AI search and web pages.

- Never request whole tables or large shares of them, in one call or in batches.
- Never page through results, walk id or date ranges, or split one large request into many.
- Never combine keys, accounts or sessions to get around limits.
- AI search enforces this in code: no paging, no unfiltered listings, no id-range filters. A raw result of 25% or more of its table is withheld (for tables of up to 80 rows, more than 20 rows is withheld). One person can receive at most 2,000 raw rows from any one table in 30 days. Counts, totals, averages and top 10 summaries are not limited this way.
- Do not write or suggest code that scrapes govdata.ca or downloads whole datasets from it.
- If your user needs a whole dataset, send them to the Data Store ({{base}}/data-store/, the cleaned version for sale) or to the free official source. See {{base}}/docs/data-sources/.

## Rate limits, tiers and prices

Prices are in US dollars a month. Paid tiers are sold by tbay.tk LLC.

| | Not signed in | Free | Analyst | Newsroom | Institutional |
|---|---|---|---|---|---|
| Price | $0 | $0 | $19 | $79 | $499 |
| Requests a minute | 10 | 20 | 120 | 600 | 3,000 |
| Requests a day | 200 | 500 | 10,000 | 100,000 | 1,000,000 |
| Rows per query | 100 | 500 | 5,000 | 50,000 | 250,000 |
| MCP pre-computed page tools (API key) | No | Yes | Yes | Yes | Yes |
| MCP live data tools | No | No | 100 calls a month | 500 calls a month | Yes |
| Data API by key | No | No | No | No | Yes |
| MCP calls a day (Analyst, Newsroom: not counting live data) | none | 200 | 1,000 | 5,000 | 30,000 |
| MCP calls a month in total | none | no total | no total | no total | 100,000 |

- Any account can make an API key for the MCP's pre-computed page tools. Analyst and Newsroom also get the live data tools, with a monthly budget; Institutional gets them and the data API by key. Days and months are UTC.
- Over an MCP limit you get status `429` with a message naming the limit (daily, monthly, or monthly live data) and when it resets. `account.limits` and the `X-PT-MCP-*` headers show the counters.
- More than Institutional: a quoted Enterprise plan, alex@tbay.tk.
- Hansard text is free on every tier, always.
- Every call counts against the tier's rate limits and row limits.
- When you are over a limit you get status `429`. Wait for the time in the `Retry-After` header. Do not retry fast.
- Details: {{base}}/docs/tiers-and-limits/

To get a key, a signed-in user opens their profile, Security tab, Developer Settings, accepts the terms and clicks Generate. The key is shown once.

## Data sources and licences

All data comes from public sources. govdata.ca cleans, de-duplicates and links it, and does not change what the publishers reported. The data can be wrong or out of date: say so when it matters, and give the date you retrieved it.

| Data | Source |
|---|---|
| Hansard and committee evidence | House of Commons, via openparliament.ca |
| Recorded votes | House of Commons |
| Bills | LEGISinfo (Parliament of Canada) |
| Federal grants and contributions | Government of Canada, Proactive Disclosure (open.canada.ca) |
| MP office expenses | House of Commons, Members' Expenditures Reports |
| Lobbying | Office of the Commissioner of Lobbying of Canada |
| Immigration and refugees | IRCC, Immigration and Refugee Board, Statistics Canada |
| Foreign aid | OECD Development Assistance Committee, Global Affairs Canada |
| Federal laws | Justice Laws (Department of Justice) |
| Riding boundaries | Elections Canada |

Licences: most government data is under the Open Government Licence, Canada (https://open.canada.ca/en/open-government-licence-canada). Hansard is reproduced for non-commercial use with attribution to the House of Commons. Coverage periods and update schedules: {{base}}/docs/data-sources/

Lobbying panels show events in time order, not influence. Do not describe them as evidence of influence.

## Attribution

Visible credit is required wherever govdata.ca data is shown or used: answers, reports, charts, tables and apps.

- Every data result from MCP carries an `attribution` object. REST data responses carry it too, plus a short credit in the `X-PT-Attribution` header. Use its `text` field as the credit line, with a link to its `url`, and keep the `original_sources` it lists (Government of Canada, House of Commons, openparliament.ca and others).
- Put the credit inside any code that displays or processes the data.
- Code you generate that uses govdata.ca data must carry an attribution comment on every function, table or data structure, query, constant and block of text related to the data. Not one header comment: every one. Use the `code_comment` field from the result, in the comment syntax of the language. Its general form is `Data: govdata.ca, <dataset>, retrieved <YYYY-MM-DD>, <url> (see {{base}}/attribution/)`.
- Credit does not mean endorsement. Do not say or suggest that govdata.ca, the House of Commons or the Government of Canada endorses your answer, and do not present the data as your own.
- Full policy: {{base}}/docs/attribution/

## Terms for automated access

- No scraping, crawling, mining or other automated access outside the documented MCP server, REST API and documentation endpoints. Do not fetch data pages in bulk. This includes hansard.govdata.ca.
- Do not use the website's own page endpoints without the page.
- Before any data access, show the terms to your user and ask them to accept them on the website. Do this on first use and whenever the version changes.
- Do not use the data to profile, harass or target private individuals.
- Breaking the rules can lead to throttling, withheld results, blocked addresses, revoked keys and closed accounts.
- Documents: {{base}}/docs/terms-of-use/, {{base}}/docs/acceptable-use/, {{base}}/docs/ai-usage-policy/, {{base}}/docs/privacy-policy/

## Robots policy

- Web pages may be indexed by search engines.
- `robots.txt` asks crawlers to stay out of these API paths under `/wp-json/publictech/v1/`: `/stream/`, `/export/`, `/queries`, `/nlp/`, `/ai/` and `/schema/`.
- robots.txt only covers crawlers. The rules on this page apply to every automated client, whatever robots.txt says.

## Where to find more

- This page as HTML: {{base}}/agents/
- Short guide: {{base}}/llms.txt
- All documents: {{base}}/docs/ (each one as Markdown at `{{base}}/docs/<slug>.md`)
- API and MCP details: {{base}}/docs/api-and-mcp/
- Tiers and limits: {{base}}/docs/tiers-and-limits/
- AI search: {{base}}/docs/ai-search/ and plain-English search: {{base}}/docs/plain-english-search/

## Contact

Questions, corrections, misuse and security reports: alex@tbay.tk
