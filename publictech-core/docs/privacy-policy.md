---
title: Privacy policy
slug: privacy-policy
summary: What govdata.ca records when you use it (pages, searches, questions, a masked or hashed IP address, account details, API and MCP use), why, who processes it, how long we keep it, and your rights under Canadian law.
updated: 2026-12-06
audience: everyone
section: policies
order: 530
status: published
---

# Privacy policy

This policy explains what personal information govdata.ca collects, why, and what you can do about it.

**Who we are.** govdata.ca is operated by tbay.tk LLC, 55 W 14th Street, Helena, MT 59601, United States ("we", "us"). Our privacy officer is reachable at [alex@tbay.tk](mailto:alex@tbay.tk).

## The short version

- We record what you do on govdata.ca: the pages you open, your searches and questions, and how you use the API and MCP server.
- We use it to run the service, apply limits, prevent abuse, and for our own analytics to improve the site.
- We **never sell or rent** your information to anyone.
- We share it only with the service providers named below, who process it for us.
- You can ask to see, correct or delete your information.

## What we collect

### When you visit (with or without an account)

| What | Details | How it is stored |
|---|---|---|
| Pages you view | Which data pages you opened, to apply the 5-pages-a-day limit for visitors who are not signed in | A random visitor id in a cookie, and counts keyed by a hash of your IP address; kept 24 hours |
| Usage events | Pages viewed, searches run, charts drawn, CSV exports, limits reached, end of visit; the page and the page you came from | Analytics table |
| Browser details | Browser and system name, language, screen and window size, time zone, device memory and processor count, connection type, whether "do not track" is on | Analytics table |
| IP address (analytics) | Masked before storage: the last part of an IPv4 address is set to 0; for IPv6, everything after the first 48 bits | Analytics table |
| Rate-limit counters | Number of requests per minute and per day | Keyed by a salted hash of your account and IP address; kept up to a day |
| Web server logs | Our hosting providers keep standard access logs (IP address, time, page, browser) | Kept indefinitely |

### When you search or ask

| What | Details | How it is stored |
|---|---|---|
| AI and plain-English search | Your question, the query that was run, the number of rows returned, the main table, time taken, your tier and account (if signed in) | AI usage log |
| IP address (search) | Stored only as a keyed hash (HMAC-SHA-256), used to apply the one-free-question rule and the 30-day raw-row budget | AI usage log |
| Hansard search on hansard.govdata.ca | Not stored. A hash of your IP address is kept for a few minutes to apply the 60-searches-a-minute limit | Rate-limit file |

### When you have an account

| What | Details |
|---|---|
| Account | User name, email address, password (stored hashed by WordPress), display name, short bio, email preferences |
| Tier and billing status | Your tier, trial dates, and whether you have used your trial |
| Your content | Saved queries, charts (public or private), forum posts, preferences such as theme and chart colours |
| API key | Only a SHA-256 hash of the key; we never keep the key itself |
| API and MCP use | Requests counted per minute and per day for your tier; the terms version you accepted, when, and through which channel (REST or MCP) |
| Payments | Bolt handles card details on its own checkout pages; we never see or store card numbers. We receive the subscription status, plan, email address and amounts. |
| Ad purchases | WooCommerce records your ad plan orders (plan, price, date, name, email and country). Payment details are handled by the payment provider at checkout; we never see or store card numbers. |

### Advertising

If ads are shown on the site, they are served by our own ad system (GovData Ad Services), not by an outside ad network. Ad images are stored on our server; we remove hidden data such as location before storing them. When an ad is shown or clicked, it records the ad, the placement, the page, the page you came from, the link clicked (for clicks), your browser name and a masked IP address (using the same masking as analytics). It does not record your account or a visitor id, and it sets no cookie. To count each ad at most once per visitor per hour, it keeps for up to an hour a short-lived key made from a keyed hash of your IP address, browser and the date; this key is never stored with the ad records. If you use **Stop tracking**, or your browser sends Global Privacy Control or Do Not Track, ads may still appear but nothing is recorded. Ads never appear on pages with non-commercial government data. Advertiser accounts hold the advertiser's name, email, company, ads, campaigns and policy confirmations. Once an ad runs, the advertiser's name or company and their ads are published in our [public ad archive](/ad-archive/). See our [Advertising policy](/docs/advertising-policy/) for full rules.

## Why we use it

- To provide the service and the features you ask for.
- To apply tier limits, the daily page allowance, the AI question allowance and the no-bulk-export rules.
- To protect the service from scraping, abuse and attacks.
- For our own analytics: to understand which pages and data are used and to improve them.
- To manage accounts, trials and subscriptions, and to answer your messages.
- To meet legal obligations.

We do not use your information for any other purpose without your consent, unless the law allows or requires it.

## We never sell your information

We do not sell, rent or trade personal information, and we do not share it with advertisers or data brokers.

## Service providers (processors)

These companies process information for us, under contract, only to provide their service:

| Provider | What they do | What they receive |
|---|---|---|
| DreamHost | Hosts the website and hansard.govdata.ca | Everything the website stores, and server logs |
| DigitalOcean | Hosts our database server | The public datasets only; no personal information is stored there |
| Google (Gemini API) | Runs AI search | Your AI search question and a description of our tables. **Never** the query results, and never your account details or IP address |
| Google Fonts | Supplies the site's fonts | Your browser loads fonts from Google, which sees your IP address and browser |
| jsDelivr | Supplies some open-source page scripts | Your browser loads them from jsDelivr, which sees your IP address and browser |
| Google reCAPTCHA (only if switched on) | Checks that a visitor is not a bot in the Data Explorer | Information Google collects about your browser and use of the page, under Google's terms. It is used only when the site owner configures it |
| APIFlash and a Google Cloud screenshot service | Make preview images of public pages and charts for social media | Addresses of public pages only, no visitor information |
| Bolt (Bolt Financial, Inc.) | Checkout, subscriptions and billing for tbay.tk LLC | Name, email, payment details, purchase history |
| DreamHost | Sends account emails | Your email address and the message |

## Where your information is stored

Our providers store information outside Quebec and outside Canada, including in the United States (DreamHost in Virginia; DigitalOcean in New York; Google, various). Information stored outside Canada is subject to the laws of that country and may be accessed by its authorities.

## How long we keep it

| Information | Kept for |
|---|---|
| Analytics events | 90 days, then deleted automatically |
| Ad impression and click records | 90 days, then deleted automatically; daily totals per ad are kept for advertiser reports |
| Ad dedup keys | Up to 1 hour |
| Page-count and rate-limit counters | Up to 24 hours |
| Hansard rate-limit hashes | About 5 minutes |
| AI usage log | Kept indefinitely. The 30-day raw-row budget uses the last 30 days |
| Account and your content | Kept indefinitely, including after you close your account, unless you ask us to delete it |
| Forum posts | While public; you can ask us to remove them |
| Server logs | Kept indefinitely |
| Backups | Kept indefinitely |

## Cookies and similar storage

**Stop tracking.** The **Stop tracking** link at the bottom of every page turns off usage tracking for our analytics and ad measurement in that browser (it sets a `pt_no_track` cookie for one year; **Resume tracking** turns it back on). Records needed to run the service still apply: sign-in, the page limit for visitors who are not signed in, AI search limits, and abuse prevention.

| Name | Purpose | Lasts |
|---|---|---|
| `pt_vid` | Signed random visitor id, to count data pages for visitors who are not signed in | 30 days |
| `pt_no_track` | Remembers that you turned tracking off | 1 year |
| WordPress sign-in cookies (`wordpress_logged_in_*`, `wordpress_sec_*`, `wordpress_test_cookie`) | Keep you signed in | Your session, or 14 days if you choose "remember me" |
| `pt-theme` (browser storage) | Remembers light or dark theme | Until you clear it |
| `pt_session_id` (browser session storage) | Groups usage events from one visit | Until you close the tab |
| reCAPTCHA cookies (only if switched on) | Bot check, set by Google | Google's terms |

Our ads set no cookies, and we do not use third-party tracking cookies. Blocking cookies may stop you from signing in, and visitors without the `pt_vid` cookie are counted by IP address instead.

## Your rights

You can ask us to:

- tell you what personal information we hold about you, and give you a copy;
- correct it if it is wrong;
- delete it, or close your account;
- stop using it for analytics (or use **Stop tracking** at the bottom of every page, which stops it at once);
- explain how we use it and who we share it with.

Write to [alex@tbay.tk](mailto:alex@tbay.tk). We will answer within 30 days. We may need to confirm who you are. Some information we must keep by law, or to prevent fraud and abuse.

If you are not satisfied, you can complain to the Office of the Privacy Commissioner of Canada (priv.gc.ca). If you live in Quebec, you can also complain to the Commission d'accès à l'information du Québec (cai.gouv.qc.ca).

## Canadian law

We handle personal information under the *Personal Information Protection and Electronic Documents Act* (PIPEDA).

govdata.ca is operated from outside Quebec. **If you are in Quebec:** usage tracking for our analytics is on by default. You can turn it off at any time with **Stop tracking** at the bottom of every page, or you can stop using the site. You may also ask us for your information in a structured, commonly used format, and complain to the Commission d'accès à l'information du Québec (see below).

## Children

govdata.ca is not directed at children. You must be at least 18 to create an account.

## Security

We protect information with access controls, encryption in transit (HTTPS), hashed passwords and keys, masked or hashed IP addresses, and read-only database access for searches. No system is perfectly secure. If a breach creates a real risk of significant harm, we will tell you and the regulators as the law requires.

## Changes

We will post changes here, with a new date. For significant changes, we will tell account holders by email or on the site.

## Contact

tbay.tk LLC, 55 W 14th Street, Helena, MT 59601, United States, [alex@tbay.tk](mailto:alex@tbay.tk).
