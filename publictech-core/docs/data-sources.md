---
title: Data sources, coverage and updates
slug: data-sources
summary: Where every dataset comes from, what period it covers, and how often it is updated. Schedules follow the publishers, not the calendar.
updated: 2026-11-30
audience: everyone
section: data
order: 300
---

# Data sources, coverage and updates

All the data on govdata.ca comes from public sources. We clean it, remove duplicates and link it together. We do not change what the publishers reported. When a publisher corrects or deletes a record, we follow, and we keep a record of grant data the government deleted.

## Coverage

| Dataset | Source | Coverage |
|---|---|---|
| Hansard (House debates) | House of Commons, via openparliament.ca | 17 January 1994 to 30 October 2026; 3,888,727 statements in all, English and French |
| Committee evidence | House of Commons, via openparliament.ca | 2006 onward |
| Recorded votes (divisions) | House of Commons | 38th Parliament (2004) onward, with every MP's vote |
| Bills | LEGISinfo (Parliament of Canada) | 35th Parliament (1994) onward |
| Federal grants and contributions | Government of Canada, Proactive Disclosure (open.canada.ca) | About 1.2 million agreements |
| MP office expenses | House of Commons, Members' Expenditures Reports (ourcommons.ca) | As published by the House |
| Lobbying | Office of the Commissioner of Lobbying of Canada, Registry of Lobbyists | About 140,000 communications matched to 926 MPs |
| Permanent residents by country | IRCC; printed annual reports (MP22-1) for 1964 to 1979 | 1964 onward |
| Study and work permits | IRCC | Monthly from 2015; year-end holders from 2000 |
| Refugee claims | Immigration and Refugee Board | 2013 onward |
| Immigrants to Canada (national total) | Statistics Canada, table 17-10-0040-01 | 1946 onward, quarterly |
| Permanent residents by immigration category | IRCC | Monthly from 2015 |
| Express Entry rounds of invitations | IRCC | Every round since January 2015 |
| Immigration acts and regulations, amendment history | Justice Laws (Department of Justice) | As currently consolidated |
| Official development assistance | OECD Development Assistance Committee (DAC1, DAC2a) | From 1960, as published by the OECD |
| Canadian aid in Canadian dollars | Global Affairs Canada (Historical Project Data Set; Statistical Report on International Assistance) | As published by Global Affairs Canada |
| Laws naming a country or about aid | Justice Laws (Department of Justice), LEGISinfo | Current and amended acts |
| Birthplaces of parliamentarians | Library of Parliament (Parlinfo), Wikidata | MPs and senators since 1867, where known |
| Elections and candidates, committees | openparliament.ca | As published |
| Postal code to riding | govdata.ca's own table, checked against Elections Canada | 2023 federal boundaries |
| Riding boundaries | Elections Canada | 2023 boundaries (343 ridings) |

Most government data is published under the [Open Government Licence – Canada](https://open.canada.ca/en/open-government-licence-canada). Statistics Canada data is under the [Statistics Canada Open Licence](https://www.statcan.gc.ca/en/reference/licence), OECD data is reusable with credit to the OECD, and Wikidata is public domain (CC0).

Some publishers allow non-commercial use only: the [House of Commons](https://www.ourcommons.ca/en/important-notices) (Hansard, votes, committee evidence, members' expense reports), [LEGISinfo](https://www.parl.ca/ImportantNotices-e.html) (bills), the [Immigration and Refugee Board](https://irb-cisr.gc.ca/en/terms-conditions) (its statistics web pages), [IRCC web pages on Canada.ca](https://www.canada.ca/en/transparency/terms.html) and the [Canada Border Services Agency](https://www.cbsa-asfc.gc.ca/help-aide/in-ai-eng.html). Data from them is always free on govdata.ca, on every plan, and never behind a paywall. Pages that show it say so. You may be asked to create a free account; that only stops bots and automated scrapers. Hansard needs no account.

## Get the official data, free

govdata.ca does not export whole datasets (see [Acceptable use](/docs/acceptable-use/)). If you need one, you have two options: buy the cleaned, ready-to-use version in the govdata.ca [Data Store](/data-store/), or download the original for free from the official source:

| Dataset | Official source (free) |
| --- | --- |
| Federal grants and contributions | [Proactive Disclosure: Grants and Contributions (open.canada.ca)](https://open.canada.ca/data/en/dataset/432527ab-7aac-45b5-81d6-7597107a7013) |
| MP office expenses | [Members' Expenditures Reports (ourcommons.ca)](https://www.ourcommons.ca/ProactiveDisclosure/en/members) |
| Recorded votes | [House of Commons votes (ourcommons.ca)](https://www.ourcommons.ca/Members/en/votes/) |
| Bills | [LEGISinfo (parl.ca)](https://www.parl.ca/legisinfo/) |
| Hansard and committee evidence | [ourcommons.ca](https://www.ourcommons.ca), and the bulk download at [openparliament.ca](https://openparliament.ca/data-download/) |
| Lobbying | [Registry of Lobbyists open data (lobbycanada.gc.ca)](https://lobbycanada.gc.ca/en/open-data/) |
| Permanent residents, study and work permits | [IRCC open data (open.canada.ca)](https://open.canada.ca/data/en/dataset/f7e5498e-0ad8-4417-85c9-9b8aff9b9eda) |
| Refugee claims | [Immigration and Refugee Board statistics](https://www.irb-cisr.gc.ca/en/statistics/protection/Pages/index.aspx) |
| Immigrants to Canada (national total) | [Statistics Canada, table 17-10-0040-01](https://www150.statcan.gc.ca/t1/tbl1/en/tv.action?pid=1710004001) |
| Express Entry rounds | [IRCC, Express Entry rounds of invitations](https://www.canada.ca/en/immigration-refugees-citizenship/corporate/mandate/policies-operational-instructions-agreements/ministerial-instructions/express-entry-rounds.html) |
| Official development assistance | [OECD Data Explorer](https://data-explorer.oecd.org/) |
| Canadian aid in Canadian dollars | [Global Affairs Canada, international assistance data](https://international.canada.ca/en/global-affairs/corporate/reports/international-assistance-data) |
| Federal laws | [Justice Laws Website](https://laws-lois.justice.gc.ca/) |

## Update schedule

We check each source when its publisher usually releases new data, and download only what changed.

| What | When we check (UTC) | Notes |
|---|---|---|
| House votes, LEGISinfo bills, Justice Laws amendments, Express Entry rounds | Saturdays, 06:00 | Weekly |
| Hansard | Weekly, after the Saturday run | New sittings arrive about monthly, when openparliament.ca refreshes its data on the 1st of the month |
| MP links (bill record, lobbying panels) | Weekly, with Hansard | |
| Plain-English search dictionary | Weekly | |
| IRCC immigration and StatCan series | Mondays, 14:30 | IRCC publishes monthly, Statistics Canada quarterly |
| OECD aid, Global Affairs Canada, IRB, birthplaces, laws naming countries; country pages | 1st of each month, 07:30 | Monthly |
| [Immigration pages](/docs/immigration/) | After the Monday check when IRCC or Statistics Canada released new figures, after the Saturday run, and on the 1st of each month | |
| Grants and contributions | When the source publishes (checked by hand) | |
| MP office expenses | When the source publishes (checked by hand) | The House publishes quarterly |
| Lobbying registry | When the source publishes (checked by hand) | |

Pages that show summaries (the home dashboard, country pages, funding reports) are built from stored snapshots, so they can be a few hours to a few days behind the newest data.

## Known gaps

- Per-country immigration for 1960 to 1963 is not available, and 1967 by country of birth is missing.
- A few small territories have no country page.
- In-house lobbyist reports that do not name a client are not yet matched.
- Birthplaces are unknown or withheld for some parliamentarians.

## Corrections

If you find an error, tell us at [alex@tbay.tk](mailto:alex@tbay.tk), with a link to the page. For postal codes, use the Postal Code Review page.
