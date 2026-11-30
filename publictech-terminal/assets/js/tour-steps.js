/**
 * Product tour content: the overview tour across the site and one tour per page (engine: tour.js).
 *
 * Copy rules: short plain sentences; say what a feature does and its limits; claim nothing the code does not do.
 * Targets fall back gracefully: a step whose element is missing on a page is skipped.
 *
 * AI examples never call the AI: the question is typed into the box and a recorded answer (assets/data/tour-demo.json)
 * is rendered with ask.js's own renderer, clearly labelled "Example answer". Plain-English and Hansard examples run
 * live: they are free.
 *
 * @package PublicTech\Terminal
 */
(function () {
	'use strict';

	var T = window.PT && window.PT.tour;
	if (!T) return;
	var D = document, CFG = T.cfg || {};
	var $ = function (s) { return D.querySelector(s); };

	/* ------------------------------------------------------------ helpers */

	function fire(node, type) { node.dispatchEvent(new Event(type, { bubbles: true })); }

	/* Put the AI page back as it was when the tour ends (the example answer must never look like a real one). */
	var aiSnap = null;
	function snapAi() {
		var out = $('#askOut'), input = $('#askInput');
		if (!out || !input || aiSnap) return;
		aiSnap = { html: out.innerHTML, value: input.value };
		T.onStop(function () {
			var o = $('#askOut'), i = $('#askInput');
			if (o && aiSnap) o.innerHTML = aiSnap.html;
			if (i && aiSnap) i.value = aiSnap.value;
			aiSnap = null;
		});
	}

	var demoData = null;
	function loadDemo() {
		if (demoData) return Promise.resolve(demoData);
		if (!CFG.demo) return Promise.resolve(null);
		return fetch(CFG.demo, { credentials: 'same-origin' }).then(function (r) { return r.json(); })
			.then(function (j) { demoData = j; return j; }).catch(function () { return null; });
	}

	/* Render recorded answer n into #askOut, exactly as ask.js renders a live answer, under an "Example answer" label. */
	function showExample(n) {
		snapAi();
		return loadDemo().then(function (d) {
			var out = $('#askOut'), input = $('#askInput'), R = window.PT_ASK_RENDER;
			var a = d && d.answers && d.answers[n];
			if (!out || !a || !R || !R.renderAi) return;
			if (input) input.value = a.question;
			out.innerHTML = '<div class="pt-tour-example" role="note"><b>Example answer</b> · recorded on ' + R.esc(d.recorded || '') +
				'. The tour shows this instead of asking the AI, so no AI question was used. Question: “' + R.esc(a.question) + '”</div>' +
				'<div data-pt-tour-example="' + n + '">' + R.renderAi(a) + '</div>';
		});
	}
	function exampleShown() { return !!$('[data-pt-tour-example]'); }

	/* Type a plain-English example into the AI page's box and run the free search. */
	function runNlp(q) {
		var input = $('#askInput'), btn = $('#askNlp');
		if (!input || !btn) return;
		snapAi();
		input.value = q;
		fire(input, 'input');
		btn.click();
	}

	function resetField(sel) {
		T.onStop(function () { var f = $(sel); if (f && f.value) { f.value = ''; fire(f, 'input'); } });
	}

	/* ---------------------------------------------------------- page tours */

	var PAGE = {};

	PAGE.home = { title: 'Home', steps: [
		{ target: '.hero', title: 'Start here', text: '<p>govdata.ca puts Canadian public records in one place: federal grants and contributions, MPs’ office spending, votes, lobbying, Hansard, immigration and foreign aid.</p>' },
		{ target: '.hero .ctas', title: 'Shortcuts', text: '<p>Jump straight to AI search, the MP directory or the transaction stream.</p>' },
		{ target: '.dash-kpis', title: 'The totals', text: '<p>Every federal grant and contribution agreement in the database: total value, number of agreements and the average size.</p><p>Hover over or tap a box to see exactly what it counts.</p>' },
		{ target: '.viz-row', title: 'Spending at a glance', text: '<p>Spending by year since 2010, by province, and the largest recipients.</p>' },
		{ target: { panel: 'Featured Queries' }, title: 'Featured questions', text: '<p>Example questions about spending, contracts, grants and travel. Each one opens the AI search page.</p>' },
		{ target: '#tabs', title: 'The main menu', text: '<p>Every section of the site: Data Explorer and AI search, Funding Reports, World (countries, map, foreign aid), Chart Builder, Forum, your Profile, the MP Directory and Hansard.</p>' },
		{ target: '#pt-theme-btn', title: 'Light or dark', text: '<p>Switch between the dark and light themes. Your choice is remembered on this device.</p>' },
		{ target: '#pt-customizer-btn', title: 'Chart customizer', text: '<p>Restyle the charts on the site: accent colour, curves, grid, fonts and motion. Changes preview live.</p>' },
		{ target: '#pt-tour-btn', title: 'Tours, any time', text: '<p>Open the overview tour again, or a tour of the page you are on.</p>' }
	] };

	PAGE.explorer = { title: 'Data Explorer', steps: [
		{ target: '.pt-tier-badge', title: 'Data Explorer', text: '<p>Filter the federal grants and contributions table (one row per agreement) without writing code.</p><p>This badge shows how many rows a query can return on your account. Anonymous visitors get up to 100.</p>' },
		{ target: '#de-mode-tabs', title: 'Two ways to filter', text: '<p><b>Filter Builder</b>: pick a column, a comparison and a value.</p><p><b>Natural Language</b>: describe what you want in words. It is rule-based: phrases it recognises become filters.</p>' },
		{ target: '#pt-qb-add-condition', title: 'Add conditions', text: '<p>Add one condition per rule, for example “Province is ON” or “Agreement value greater than 1,000,000”. Rows must match all of them.</p>' },
		{ target: { panel: 'Sort' }, title: 'Sort and limit', text: '<p>Sort by any column, and choose how many rows to return, up to your limit.</p>' },
		{ target: '#de-run-btn', title: 'Run the query', text: '<p>Run shows the matching rows. With no conditions, it shows the first rows of the table.</p><span class="pt-tour-do">Press <b>Run</b> now, or press Next and the tour will do it.</span>',
			action: { event: 'click', wait: '#de-results-area table, #pt-qb-results-wrap table', timeout: 12000 } },
		{ target: '#de-results-area', timeout: 6000, title: 'Results and chart', text: '<p>The rows appear in a table. A chart is drawn from them below; choose Bar, Line, Area or Spline.</p>' },
		{ target: '#pt-qb-export', title: 'Export CSV', text: '<p>Download the rows you are looking at as a spreadsheet file (CSV), up to your row limit.</p>' }
	] };

	PAGE.ai = { title: 'AI search', steps: [
		{ target: '#askInput', title: 'Ask the data', before: snapAi, text: '<p>Type a question or a few words. The two buttons search in two different ways, and both only read the data.</p>' },
		{ target: '#askInput', title: 'Plain-English search', demo: { into: '#askInput', text: 'Unifor lobbying' }, video: { src: 'plain-english-search.webm', label: 'Watch: a plain-English search (13 s)', alt: 'Typing “Melanie Joly travel”, pressing Search (free), and results from several tables appearing: travel claims, statements in the House, votes and lobbying records.' },
			text: '<p>Plain-English search finds names, bill numbers, postal codes and topics in every table. Watch the example being typed.</p>' },
		{ target: '#askNlp', title: 'Search (free)', text: '<p>This search does not use AI. It is free and takes a second or two.</p><span class="pt-tour-do">Press <b>Search (free)</b>, or press Next and the tour will do it.</span>',
			action: { event: 'click', wait: '#askOut h4, #askOut p', timeout: 12000, auto: function () { runNlp(($('#askInput') || {}).value || 'Unifor lobbying'); } } },
		{ target: '#askOut', timeout: 12000, title: 'Results from every table', text: '<p>Each block is one table that matched, with up to 20 rows. “Show up to 100 rows” opens more from that table.</p>',
			alt: { label: 'Try “Bill C-69”', run: function () { runNlp('Bill C-69'); } } },
		{ target: '.suggestions', title: 'Suggested questions', text: '<p>Click one to put it in the box. Nothing runs until you press a button.</p><p>More plain-English searches to try: <code>Haiti immigration 2020</code> · <code>Melanie Joly travel</code> · <code>P7B 5E1</code> · <code>Impact Assessment Act</code>.</p>' },
		{ target: '#askAi', title: 'Ask AI', demo: { into: '#askInput', text: 'Which ten departments gave the most in grants to Ontario recipients in 2024-2025?', speed: 25 },
			text: '<p>Ask AI answers full questions. The AI reads a description of every table, writes one read-only database query and explains how to read it. It never sees the results.</p><p>AI questions cost money to run: everyone can try one for free. <b>This tour will not use yours.</b></p>' },
		{ target: '#askOut', before: function () { return showExample(0); }, title: 'Example answer', text: '<p>A real answer, recorded earlier: a title, what it shows, what each column means, its limits, the rows straight from the database, and the query itself.</p>',
			alt: { label: 'Another example', run: function () { showExample(exampleShown() && $('[data-pt-tour-example="1"]') ? 0 : 1); } } },
		{ target: '#askOut', before: function () { return showExample(2); }, title: 'Questions about what was said', text: '<p>For questions about what MPs said, Ask AI searches Hansard instead of the database, and links each statement to its transcript.</p>' },
		{ target: '.ai-side .panel', title: 'How it works, and its limits', text: '<ul><li>Read-only: nothing can be changed.</li><li>At most 100 rows per answer.</li><li>For insights, not downloads: it will not return a whole table or large parts of one.</li><li>Hansard text is free for personal use, always.</li></ul>' }
	] };

	PAGE.stream = { title: 'Stream', steps: [
		{ target: '.stream-bar', title: 'Stream a table', text: '<p>Page through a database table, 25 rows at a time. Choose a database and type a table name, then Load.</p>' },
		{ target: 'input[data-stream-filter]', title: 'Filter the rows', text: '<p>Type any word to keep matching rows, or an amount such as <code>&gt;5000</code> or <code>&lt;100</code>.</p>' },
		{ target: 'table.stream', title: 'Sort by any column', text: '<p>Click a column heading to sort. Streaming tables needs a free account; without one, a note appears here.</p>' }
	] };

	PAGE.groups = { title: 'Funding Reports', steps: [
		{ target: '#pt-main .panel, #pt-main article', title: 'Funding Reports', text: '<p>One page per organisation, with the federal grants and contributions matched to it, from Government of Canada open data.</p>' },
		{ target: '#tabs a[href$="/groups/"]', title: 'Pick an organisation', text: '<p>Choose an organisation from the Funding Reports menu.</p>',
			alt: { label: 'Open an example', run: function () { location.href = T.url('/groups/pride-toronto/?tour=page'); } } }
	] };

	PAGE.group = { title: 'Funding report', steps: [
		{ target: '.hero', title: 'One organisation', text: '<p>Every federal grant and contribution agreement matched to this organisation, from search.open.canada.ca.</p>' },
		{ target: '.kpis', title: 'Key figures', text: '<p>Total funding (net of amendments), number of agreements, the peak year and the yearly average.</p>' },
		{ target: '#ptEntSearchForm', title: 'Search its agreements', text: '<p>Search the titles, programs, departments and descriptions of this organisation’s agreements.</p>' },
		{ target: { panel: 'Funding by Agreement Start Year' }, title: 'Over time', text: '<p>Funding by the year each agreement started, and the running total below.</p>' },
		{ target: { panel: 'Funding by Department' }, title: 'Who paid', text: '<p>Funding by department, by program and by keyword. Keywords can overlap, so their totals do not add up.</p>' },
		{ target: { panel: 'Data Notes' }, title: 'How it is matched', text: '<p>Agreements are matched by recipient name, so near-name matches can include or miss edge cases. Check the official portal before relying on a figure.</p>' },
		{ target: { panel: 'Largest Agreements' }, title: 'Largest agreements', text: '<p>The 25 largest agreements, by value.</p>' }
	] };

	PAGE.countries = { title: 'Countries', steps: [
		{ target: '.hero', title: 'Canada and the world', text: '<p>For every country: immigrants to Canada since 1964, Canadian aid since 1960, federal grants paid there, the laws and bills that name it, and the parliamentarians born there.</p>' },
		{ target: '#ptCtyFilter', title: 'Find a country', demo: { into: '#ptCtyFilter', text: 'Haiti' }, before: function () { resetField('#ptCtyFilter'); },
			text: '<p>Type to filter the table. Click a column heading to sort, and a country’s name to open its page.</p>' },
		{ target: '#current-mps', title: 'Where today’s MPs were born', text: '<p>From Library of Parliament biographies, otherwise Wikidata. No public source records citizenship by naturalisation; birthplace is the closest public fact.</p>' },
		{ target: '#analysis', title: 'A statistical check', text: '<p>When an MP born in a country takes a seat, does Canada take more of its immigrants or send it more aid? The answer is an association, not a cause.</p>' }
	] };

	PAGE.country = { title: 'Country page', steps: [
		{ target: '.hero', title: 'One country', text: '<p>Immigration, aid, laws and bills, and the parliamentarians born there, on one page.</p>',
			video: { src: 'country-page.webm', label: 'Watch: a country page (18 s)', alt: 'Scrolling the Haiti page: the summary figures, permits and refugee claims by year, Canada’s aid to Haiti since 1960, Canadian spending there by department, and what changed after an MP born in Haiti took a seat.' } },
		{ target: '.kpis', title: 'Key figures', text: '<p>Permanent residents over ten years, aid over ten years, parliamentarians born there, and the laws and bills that name the country.</p>' },
		{ target: { panel: 'Immigrants to Canada' }, title: 'Immigrants, since 1964', text: '<p>Permanent residents from this country each year. Students, temporary workers and refugee claimants are counted separately, in the next panel.</p>' },
		{ target: '#temporary', title: 'Permits and refugee claims', text: '<p>Study and work permits, and refugee claims with how many were accepted.</p>' },
		{ target: { panel: 'Canada’s aid to this country' }, title: 'Canadian aid, since 1960', text: '<p>Development aid Canada sent, from the OECD.</p>' },
		{ target: '#aid-cad', title: 'Spending by department', text: '<p>Canadian spending in the country by fiscal year, department and project.</p>' },
		{ target: { panel: 'born here' }, title: 'Born here', text: '<p>Members of Parliament and senators born in this country.</p>' },
		{ target: { panel: 'Mentioned in the House' }, title: 'In Parliament', text: '<p>Federal laws and House bills that name the country, and a link to what was said about it in the House.</p>' },
		{ target: { panel: 'Sources' }, title: 'Sources', text: '<p>Where every figure on the page comes from.</p>' }
	] };

	PAGE.map = { title: 'Global map', steps: [
		{ target: '#ptMapWrap', timeout: 6000, title: 'Federal spending map', text: '<p>The world, with Canada divided into federal ridings, shaded by federal funding. Scroll or pinch to zoom, and drag to move.</p>' },
		{ target: '.pt-map-controls', title: 'Two views', text: '<p><b>Choropleth</b> shades each area by total funding; <b>Heat Map</b> shows where it concentrates. <b>Reset</b> returns to the full view.</p>' },
		{ target: '#ptMapSvg', title: 'Click for details', text: '<p>Hover over a riding or country for its total, and click it to open the breakdown in a side panel.</p>' }
	] };

	PAGE.aid = { title: 'Foreign aid', steps: [
		{ target: '.hero', title: 'Canada’s foreign aid', text: '<p>How much aid Canada gives, compared with the size of the economy, where it goes, and the laws that govern it.</p>' },
		{ target: '.kpis', title: 'Key figures', text: '<p>Aid in the latest year, its share of national income (the UN target is 0.7%), the part spent on refugees in Canada, and Global Affairs Canada’s agreements.</p>' },
		{ target: { panel: 'How much, since 1960' }, title: 'Since 1960', text: '<p>Switch between Canadian dollars, inflation-adjusted dollars and share of national income.</p>' },
		{ target: '#departments', title: 'Every department', text: '<p>International assistance by department, sector, partner, country and project.</p>' },
		{ target: '#refugees', title: 'Spent inside Canada', text: '<p>OECD rules let a donor count first-year support for refugees in its own country as aid. This shows how much Canada counts.</p>' },
		{ target: { panel: 'Where it goes' }, title: 'Where it goes', text: '<p>The regions and countries that receive the most.</p>' },
		{ target: { panel: 'Laws and bills about aid' }, title: 'Laws and bills', text: '<p>The federal laws and House bills about aid.</p>' }
	] };

	PAGE.chartbuilder = { title: 'Chart Builder', steps: [
		{ target: '.pt-tier-locked', title: 'Chart Builder', when: function () { return !!$('.pt-tier-locked'); },
			text: '<p>The Chart Builder comes with paid plans: compose your own charts from the data, save them privately, or publish them to the public gallery.</p>' },
		{ target: '.pt-tier-locked a[href*="/charts"]', title: 'Browse the gallery', text: '<p>Anyone can browse the charts people have published.</p>' },
		{ target: '.pt-builder-source-picker', title: 'Choose the data', text: '<p>Paste data, load it from the site’s data API, or use an AI search or Stream result.</p>' },
		{ target: '.pt-builder-side', title: 'Chart type and data', text: '<p>Choose a chart type and set up the data source.</p>' },
		{ target: '.pt-builder-canvas', title: 'Live preview', text: '<p>The chart updates as you change it.</p>' }
	] };

	PAGE.charts = { title: 'User Creations', steps: [
		{ target: '.pt-gallery-grid, [data-pt-view="chart-gallery"], #pt-main > *', title: 'User Creations', text: '<p>Charts people have built with the Chart Builder and published. Each has its own page with share links. When nobody has published one yet, this page is empty.</p>' }
	] };

	PAGE.forum = { title: 'Forum', steps: [
		{ target: '#bbp-search-form', title: 'Search the forum', text: '<p>Search every thread and reply.</p>' },
		{ target: '.pt-forum-cats, #bbpress-forums', title: 'Forums', text: '<p>Report a bug, flag a data discrepancy, or discuss what you found. Open a forum to read its threads.</p>' }
	] };

	PAGE.profile = { title: 'Your profile', steps: [
		{ target: '.user-hero', title: 'Your account', text: '<p>Your name, plan and account details.</p>' },
		{ target: { panel: 'Quota' }, title: 'Your limits', text: '<p>What your plan allows: requests per minute and per day, rows per call, and whether AI and the data API are unlocked.</p>' },
		{ target: '.settings-tabs', title: 'Settings', text: '<p>Edit your profile, set preferences, find your saved queries, and manage API keys for the data API and MCP under Security.</p>' }
	] };

	PAGE.directory = { title: 'MP Directory', steps: [
		{ target: '.search-bar', title: 'Find an MP', demo: { into: '#globalSearch', text: 'Joly' }, before: function () { resetField('#globalSearch'); },
			text: '<p>Search by name, riding, party, postal code or committee. Results update as you type.</p>' },
		{ target: '.facets', title: 'Narrow the list', text: '<p>Filter by party, region, office spending range or postal code.</p>' },
		{ target: '.res-meta', title: 'Sort', text: '<p>Sort by highest spending, name, riding or the year first elected.</p>' },
		{ target: '#mpResults .mp-card', timeout: 5000, title: 'Open a profile', text: '<p>Each card shows party, riding, office spending, recorded votes and open flags. Click it for the full profile.</p>' }
	] };

	PAGE.mp = { title: 'MP page', steps: [
		{ target: '.prof-hero', title: 'One member of Parliament', text: '<p>Everything on record for this member: office spending, the riding’s federal funding, votes, bills, lobbying and speeches.</p>' },
		{ target: { panel: 'Record' }, title: 'Record', text: '<p>Riding, region, postal codes, and the period the office spending data covers.</p>' },
		{ target: '.pt-mp-hansard', title: 'Speeches in the House', text: '<p>Everything this member said in the House and in committee, in the Hansard search. Free for personal use.</p>' },
		{ target: '.prof-main .kpis', title: 'Office spending', text: '<p>Office, travel and contract spending from the House of Commons expenditure reports. Hover over a box to see what it counts.</p>' },
		{ target: { panel: 'Spending Breakdown' }, title: 'Spending over time', text: '<p>By fiscal year, compared with the average of other members, and by vendor.</p>' },
		{ target: '.pt-riding-spending', title: 'Federal funding in the riding', text: '<p>Grants and contributions to recipients in this riding, matched to it by postal code with Statistics Canada’s riding file.</p>' },
		{ target: '#pt-parliament', timeout: 5000, title: 'Parliamentary activity', text: '<p>Terms in office, recorded votes, bills introduced, committees and election results.</p>' },
		{ target: '#bills-record', title: 'Bills: votes and words', text: '<p>For each bill: how this member voted in recorded divisions, whether that was against most of their own caucus, and how often they spoke about it.</p>',
			video: { src: 'mp-bills-lobbying.webm', label: 'Watch: the bills and lobbying panels (19 s)', alt: 'On Mélanie Joly’s page: the bills table (each bill, how she voted and when, and her statements on it), then the lobbying table (each organisation, the number and dates of communications, and her later statements that name it).' } },
		{ target: '#lobbying', title: 'Lobbying, then the House', text: '<p>Organisations whose lobbyists reported communicating with this member (Registry of Lobbyists), and how many of the member’s later statements name each one. A later mention does not by itself show influence.</p>' }
	] };

	PAGE.hansard = { title: 'Hansard search', steps: [
		{ target: '.pt-hs-free', title: 'Free, always', text: '<p>Hansard text is free for personal use: no account, no subscription and no page limit.</p>' },
		{ target: '.pt-hansard .hero', title: 'What was said in the House', text: '<p>Every House of Commons debate since January 1994, and committee evidence since 2006, in English and French.</p>',
			video: { src: 'hansard-search.webm', label: 'Watch: a Hansard search (12 s)', alt: 'Typing “carbon tax”, choosing the Conservative party, and the matching statements appearing (more than 10,000), each with the speaker, date and topic, and the words highlighted.' } },
		{ target: '#pt-hs-form .pt-hs-row', title: 'Search words', demo: { into: '#pt-hs-q', text: 'carbon tax' },
			text: '<p>Type words, or an “exact phrase” in quotes.</p>' },
		{ target: '#pt-hs-party', title: 'Narrow by party', text: '<p>The search runs as soon as you choose.</p><span class="pt-tour-do">Choose a party, or press Next and the tour will choose Conservative.</span>',
			action: { event: 'change', wait: '#pt-hs-results .pt-hs-r, #pt-hs-results .pt-hs-none', timeout: 12000, auto: function () {
				var s = $('#pt-hs-party'), q = $('#pt-hs-q');
				if (q && !q.value) q.value = 'carbon tax';
				if (s) { s.value = 'Conservative'; if (s.value !== 'Conservative') s.value = ''; fire(s, 'change'); }
			} } },
		{ target: '.pt-hs-filters', title: 'More filters', text: '<p>Language, speaker, dates, House or committees, and sort order. Each one narrows the search.</p>' },
		{ target: '#pt-hs-results .pt-hs-r', timeout: 10000, title: 'Results', text: '<p>Who spoke, when, their party and the topic, with your words highlighted. The name opens the full transcript of that sitting on hansard.govdata.ca, a separate site where this tour does not run.</p>' },
		{ target: '.pt-hs-tips', title: 'Search tips', text: '<p><code>"exact phrase"</code> · <code>immigra*</code> matches words that start that way · <code>OR</code> between two words · <code>-word</code> leaves it out.</p>' }
	] };

	PAGE.immigration = { title: 'Immigration', steps: [
		{ target: '.hero', title: 'Immigration to Canada', text: '<p>Permanent residents each year, by category and by country, with the headline figures for students, workers, refugee claims, Express Entry and the immigration laws.</p>' },
		{ target: '.pt-imm-nav', title: 'The Immigration pages', text: '<p>Each topic has its own page. The country pages are one click away too.</p>' },
		{ target: '.kpis', title: 'Key figures', text: '<p>The latest complete year, this year so far against the same months last year, study permits and refugee claims.</p>' },
		{ target: '#national', title: 'Since 1946', text: '<p>New permanent residents per year, from Statistics Canada. Hover over the line for each year. The table under the chart has every number.</p>' },
		{ target: '#categories', title: 'By category', text: '<p>Economic, family, refugee and other classes since 2015, as IRCC names them. Open the list for every program.</p>' },
		{ target: '#top-countries', title: 'Where people come from', text: '<p>The top countries in the latest year, against 10, 20 and 30 years earlier. Click a country for its page.</p>' }
	] };

	PAGE['immigration-countries'] = { title: 'Permanent residents by country', steps: [
		{ target: '#ptImmYear', title: 'Pick a year', text: '<p>The table ranks every country for the year you choose, from 1964 on. Click a heading to sort.</p>' },
		{ target: '#ptImmRankFilter', title: 'Find a country', demo: { into: '#ptImmRankFilter', text: 'Haiti' }, before: function () { resetField('#ptImmRankFilter'); },
			text: '<p>Type to filter the table.</p>' },
		{ target: '#country', title: 'One country over time', text: '<p>Choose a country to see its permanent residents every year since 1964, and open its own page.</p>' },
		{ target: '#decades', title: 'Decade by decade', text: '<p>The ten largest source countries of each decade.</p>' },
		{ target: '#gaps', title: 'What is missing', text: '<p>There are no per-country figures for 1960 to 1963, the printed reports of 1964 to 1979 list only the larger countries, and 1967 has no table by country of birth.</p>' }
	] };

	PAGE['immigration-temporary'] = { title: 'Students and temporary workers', steps: [
		{ target: '.kpis', title: 'Permits in the latest year', text: '<p>Study permits and the three kinds of work permit that took effect, and this year so far.</p>' },
		{ target: '#monthly', title: 'Month by month', text: '<p>Permits that took effect each month since 2015. One person can hold several permits, so the lines are not added together.</p>' },
		{ target: '#holders', title: 'Holders on 31 December', text: '<p>How many people held a permit at the end of each year since 2000.</p>' },
		{ target: '#all-countries', title: 'Every country', text: '<p>Permits by country of citizenship. Sort or filter the table; click a country for its page.</p>' }
	] };

	PAGE['immigration-refugees'] = { title: 'Refugee claims', steps: [
		{ target: '.kpis', title: 'The latest complete year', text: '<p>Claims sent to the Immigration and Refugee Board, claims it finalized, the acceptance rate and the claims waiting.</p>' },
		{ target: '#trend', title: 'Since 2013', text: '<p>Claims referred, finalized and pending each year, and two acceptance rates: of claims decided on the merits, and of all finalized claims.</p>' },
		{ target: '#countries', title: 'By country', text: '<p>Switch the period, sort or filter. Counts of 1 to 4 are not published by the Board.</p>' }
	] };

	PAGE['immigration-express-entry'] = { title: 'Express Entry rounds', steps: [
		{ target: '#cutoffs', title: 'Every round', text: '<p>Each dot is a round of invitations: its date, the lowest score invited, and its size. Hover over a dot for details.</p>' },
		{ target: '#per-year', title: 'Invitations per year', text: '<p>By round type: all programs, provincial nominees, Canadian experience, French speakers, occupations.</p>' },
		{ target: '#pool', title: 'Who is waiting', text: '<p>The candidates in the pool by score, as IRCC published with the latest round.</p>' },
		{ target: '#rounds', title: 'The full list', text: '<p>Every round with IRCC’s name for it. The number links to IRCC’s page.</p>' }
	] };

	PAGE['immigration-law'] = { title: 'Immigration law and Parliament', steps: [
		{ target: '#bills', title: 'Bills since 1994', text: '<p>Bills whose title names immigration, refugees or citizenship, with their outcome and a link to the debate in Hansard.</p>' },
		{ target: '#votes', title: 'How the House voted', text: '<p>Each recorded vote on these bills, with every caucus’s yeas and nays.</p>' },
		{ target: '#amendments', title: 'How often the laws change', text: '<p>The amendment history of the immigration acts and regulations, from Justice Laws.</p>' },
		{ target: '#hansard', title: 'Search the debates', text: '<p>Hansard text is free for personal use, always.</p>' }
	] };

	PAGE.advertise = { title: 'Advertise', steps: [
		{ target: '.hero', title: 'Advertise on govdata.ca', text: '<p>Self-serve ads for organisations that want to reach people researching federal spending, grants and MPs.</p>' },
		{ target: '#ads-pricing', title: 'Plans', text: '<p>The plans, what each includes and its price per month.</p>' },
		{ target: { panel: 'Available Ad Placements' }, title: 'Where ads appear', text: '<p>Every ad zone on the site and its size.</p>' }
	] };

	Object.keys(PAGE).forEach(function (k) {
		PAGE[k].label = PAGE[k].title;
		T.define('page:' + k, PAGE[k]);
	});

	/* ------------------------------------------------------- overview tour */

	// The data pages on this route (MP, country, Data Explorer) must match Tour_Pass::ROUTE in
	// publictech-core/inc/class-tour-pass.php: only those are exempt from the anonymous page allowance.

	var overview = [
		{ page: '*', id: 'welcome', title: 'Welcome to govdata.ca',
			text: '<p>This tour shows what you can do here, one feature at a time. It takes about four minutes and visits a few pages.</p><p>Leave whenever you like with <b>Exit</b> or the <kbd>Esc</kbd> key. Use <kbd>←</kbd> <kbd>→</kbd> to move. Restart it later from the <b>Tour</b> button at the top.</p>',
			alt: { label: 'Tour this page instead', when: function () { var p = T.pageTourId(); return !!p && p !== 'page:home'; }, run: function () { T.start('page'); } } },

		{ page: 'home', url: '/', pageName: 'Home', target: '.hero', title: 'The home page', text: '<p>A summary of the federal grants and contributions in the database, with links to the main tools.</p>' },
		{ page: 'home', url: '/', target: '.dash-kpis', title: 'The totals', text: '<p>Every federal grant and contribution agreement on record: total value, number of agreements, average size. Hover over or tap a box to see what it counts.</p>' },
		{ page: 'home', url: '/', target: '#tabs', title: 'The main menu', text: '<p>Every section of the site. The tour visits the most useful ones; each page also has its own tour.</p>' },
		{ page: 'home', url: '/', target: '#pt-tour-btn', title: 'Tours, any time', text: '<p>Restart this tour, or take a tour of the page you are on.</p>' },
		{ page: 'home', url: '/', target: '#pt-theme-btn', title: 'Light or dark', text: '<p>Switch themes. Your choice is remembered on this device.</p>' },

		{ page: 'ai', url: '/ai/', pageName: 'AI search', target: '#askInput', before: snapAi, title: 'Ask the data', text: '<p>One box, two ways to search every table. Both only read the data.</p>' },
		{ page: 'ai', url: '/ai/', target: '#askInput', demo: { into: '#askInput', text: 'Melanie Joly travel' }, title: 'Plain-English search', video: { src: 'plain-english-search.webm', label: 'Watch: a plain-English search (13 s)', alt: 'Typing “Melanie Joly travel”, pressing Search (free), and results from several tables appearing: travel claims, statements in the House, votes and lobbying records.' },
			text: '<p>Free and fast, with no AI: it finds names, bill numbers, postal codes and topics. Watch the example being typed.</p>' },
		{ page: 'ai', url: '/ai/', target: '#askNlp', title: 'Search (free)', text: '<p>Runs the plain-English search.</p><span class="pt-tour-do">Press <b>Search (free)</b>, or press Next and the tour will do it.</span>',
			action: { event: 'click', wait: '#askOut h4, #askOut p', timeout: 12000, auto: function () { runNlp(($('#askInput') || {}).value || 'Melanie Joly travel'); } } },
		{ page: 'ai', url: '/ai/', target: '#askOut', timeout: 12000, title: 'Results from every table', text: '<p>Each block is one table that matched, with up to 20 rows. Here: the member’s travel claims, statements, votes and lobbying records.</p>',
			alt: { label: 'Try “P7B 5E1”', run: function () { runNlp('P7B 5E1'); } } },
		{ page: 'ai', url: '/ai/', target: '#askAi', demo: { into: '#askInput', text: 'MPs who voted against their own caucus most often since 2021', speed: 30 }, title: 'Ask AI',
			text: '<p>For full questions. The AI writes one read-only query and explains it; it never sees the results. Everyone can try one AI question for free.</p><p><b>The tour will not use yours</b>: next, it shows a recorded answer.</p>' },
		{ page: 'ai', url: '/ai/', target: '#askOut', before: function () { return showExample(1); }, title: 'Example answer', text: '<p>A real answer recorded earlier: what it shows, what each column means, its limits, the rows straight from the database, and the query itself.</p>' },
		{ page: 'ai', url: '/ai/', target: '.ai-side .panel', title: 'Limits', text: '<ul><li>Read-only.</li><li>At most 100 rows per answer.</li><li>For insights, not downloads: no whole tables, no bulk export.</li></ul>' },

		{ page: 'hansard', url: '/hansard/', pageName: 'Hansard', target: '.pt-hs-free', title: 'Hansard: free, always', text: '<p>Search what was said in the House of Commons since 1994, and in committees since 2006. Free for personal use, with no account and no page limit.</p>' },
		{ page: 'hansard', url: '/hansard/', target: '#pt-hs-form .pt-hs-row', demo: { into: '#pt-hs-q', text: 'carbon tax' }, title: 'Search words', text: '<p>Words, or an “exact phrase” in quotes.</p>' },
		{ page: 'hansard', url: '/hansard/', target: '#pt-hs-party', title: 'Narrow by party', text: '<p>Filters run the search straight away.</p><span class="pt-tour-do">Choose a party, or press Next and the tour will choose Conservative.</span>',
			action: { event: 'change', wait: '#pt-hs-results .pt-hs-r, #pt-hs-results .pt-hs-none', timeout: 12000, auto: function () {
				var s = $('#pt-hs-party'), q = $('#pt-hs-q');
				if (q && !q.value) q.value = 'carbon tax';
				if (s) { s.value = 'Conservative'; if (s.value !== 'Conservative') s.value = ''; fire(s, 'change'); }
			} } },
		{ page: 'hansard', url: '/hansard/', target: '#pt-hs-results .pt-hs-r', timeout: 10000, title: 'Statements', text: '<p>Each result links to the full transcript on hansard.govdata.ca, a separate site where this tour does not run.</p>',
			video: { src: 'hansard-search.webm', label: 'Watch: a Hansard search (12 s)', alt: 'Typing “carbon tax”, choosing the Conservative party, and the matching statements appearing (more than 10,000), each with the speaker, date and topic, and the words highlighted.' } },

		{ page: 'directory', url: '/directory/', pageName: 'MP Directory', target: '.search-bar', demo: { into: '#globalSearch', text: 'Joly' }, before: function () { resetField('#globalSearch'); },
			title: 'Find any MP', text: '<p>Search by name, riding, party, postal code or committee, then filter by party, region or spending.</p>' },
		{ page: 'directory', url: '/directory/', target: '#mpResults .mp-card', timeout: 5000, title: 'MP cards', text: '<p>Party, riding, office spending and recorded votes. Next, the tour opens Mélanie Joly’s page.</p>' },

		{ page: 'mp', url: '/mp/melanie-joly/', pageName: 'an MP page', target: '.prof-hero', title: 'An MP’s page', text: '<p>Everything on record for one member: spending, funding in the riding, votes, bills, lobbying and speeches.</p>' },
		{ page: 'mp', url: '/mp/melanie-joly/', target: '.pt-mp-hansard', title: 'Speeches in the House', text: '<p>One click to everything this member has said, in the free Hansard search.</p>' },
		{ page: 'mp', url: '/mp/melanie-joly/', target: '.prof-main .kpis', title: 'Office spending', text: '<p>From the House of Commons expenditure reports, with charts by year, compared with other members, and by vendor.</p>' },
		{ page: 'mp', url: '/mp/melanie-joly/', target: '.pt-riding-spending', title: 'Funding in the riding', text: '<p>Federal grants and contributions to recipients in the riding, matched by postal code.</p>' },
		{ page: 'mp', url: '/mp/melanie-joly/', target: '#bills-record', title: 'Bills: votes and words', text: '<p>How the member voted on each bill, whether against most of their own caucus, and how often they spoke about it.</p>',
			video: { src: 'mp-bills-lobbying.webm', label: 'Watch: the bills and lobbying panels (19 s)', alt: 'On Mélanie Joly’s page: the bills table (each bill, how she voted and when, and her statements on it), then the lobbying table (each organisation, the number and dates of communications, and her later statements that name it).' } },
		{ page: 'mp', url: '/mp/melanie-joly/', target: '#lobbying', title: 'Lobbying, then the House', text: '<p>Organisations whose lobbyists reported talking to the member, and how many of the member’s later statements name each one. A mention does not by itself show influence.</p>' },

		{ page: 'country', url: '/country/haiti/', pageName: 'a country page', target: '.hero', title: 'Canada and the world', text: '<p>Each country has a page: immigrants to Canada since 1964, Canadian aid since 1960, laws and bills that name it, and parliamentarians born there. The World menu also has a global spending map and a foreign aid overview.</p>',
			video: { src: 'country-page.webm', label: 'Watch: a country page (18 s)', alt: 'Scrolling the Haiti page: the summary figures, permits and refugee claims by year, Canada’s aid to Haiti since 1960, Canadian spending there by department, and what changed after an MP born in Haiti took a seat.' } },
		{ page: 'country', url: '/country/haiti/', target: { panel: 'Immigrants to Canada' }, title: 'Immigration over time', text: '<p>Permanent residents each year. Students, workers and refugee claimants are counted separately below.</p>' },

		{ page: 'explorer', url: '/data-explorer/', pageName: 'Data Explorer', target: '#de-mode-tabs', title: 'Data Explorer', text: '<p>Filter the grants and contributions table yourself: with the Filter Builder, or by describing what you want in words.</p>' },
		{ page: 'explorer', url: '/data-explorer/', target: '#de-panel-filter', title: 'Conditions, sort, limit', text: '<p>Add conditions, sort, and choose how many rows to get. Anonymous visitors get up to 100 rows a query.</p>' },
		{ page: 'explorer', url: '/data-explorer/', target: '#de-run-btn', title: 'Run and export', text: '<p>Run shows the rows and a chart; Export CSV downloads them.</p>' },
		{ page: 'explorer', url: '/data-explorer/', id: 'end', title: 'That’s the tour',
			text: '<p>You have seen the main tools. There is more: Stream, Funding Reports for organisations, the global map, foreign aid, the Chart Builder and the Forum.</p><p>On any page, choose <b>Tour → Tour this page</b> for a closer look.</p>' }
	];
	T.define('overview', { title: 'Overview', label: 'Overview', multiPage: true, steps: overview });

	if (D.readyState === 'loading') D.addEventListener('DOMContentLoaded', T.boot);
	else T.boot();
})();
