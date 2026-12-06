<?php
/**
 * Federal bills index: search and filter bills introduced in the Parliament of Canada since 1994.
 *
 * Routed by \PublicTech\Core\Bill_Pages (/bills/, ?format=csv). Every row comes from the govdata_bills
 * database via Bill_Pages::list().
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Bill_Pages;

$pt_bp      = Bill_Pages::instance();
$pt_raw_get = (array) wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public GET filters
$pt_filters = Bill_Pages::sanitize_filters( $pt_raw_get );
$pt_list    = $pt_bp->list( $pt_filters );
$pt_opts    = $pt_bp->filter_options();

$pt_rows    = (array) ( $pt_list['rows'] ?? [] );
$pt_total   = (int) ( $pt_list['total'] ?? 0 );
$pt_page    = max( 1, (int) ( $pt_list['page'] ?? 1 ) );
$pt_pages   = max( 1, (int) ( $pt_list['pages'] ?? 1 ) );
$pt_filters = (array) ( $pt_list['filters'] ?? $pt_filters );

$pt_sessions = (array) ( $pt_opts['sessions'] ?? [] );
$pt_parties  = (array) ( $pt_opts['parties'] ?? [] );
$pt_tags     = (array) ( $pt_opts['tags'] ?? [] );

$pt_type_opts = [
	'government' => Bill_Pages::type_label( 'government' ),
	'private'    => Bill_Pages::type_label( 'private' ),
	'senate'     => Bill_Pages::type_label( 'senate' ),
];

$pt_status_opts = [
	'law'           => Bill_Pages::outcome_label( 'law' ),
	'active'        => Bill_Pages::outcome_label( 'active' ),
	'died'          => Bill_Pages::outcome_label( 'died' ),
	'defeated'      => Bill_Pages::outcome_label( 'defeated' ),
	'not_proceeded' => Bill_Pages::outcome_label( 'not_proceeded' ),
	'pro_forma'     => Bill_Pages::outcome_label( 'pro_forma' ),
];

$pt_sort_opts = [
	'introduced' => __( 'Introduced date', 'publictech-terminal' ),
	'number'     => __( 'Bill number', 'publictech-terminal' ),
	'session'    => __( 'Session', 'publictech-terminal' ),
	'title'      => __( 'Title', 'publictech-terminal' ),
	'outcome'    => __( 'Outcome', 'publictech-terminal' ),
	'votes'      => __( 'Recorded votes', 'publictech-terminal' ),
];

$pt_keep = array_filter(
	[
		'q'       => (string) ( $pt_filters['q'] ?? '' ),
		'session' => (string) ( $pt_filters['session'] ?? '' ),
		'type'    => (string) ( $pt_filters['type'] ?? '' ),
		'status'  => (string) ( $pt_filters['status'] ?? '' ),
		'party'   => ! empty( $pt_filters['party'] ) ? (int) $pt_filters['party'] : '',
		'tag'     => (string) ( $pt_filters['tag'] ?? '' ),
	],
	static fn( $v ) => '' !== $v && 0 !== $v
);

$pt_cur_sort  = (string) ( $pt_filters['sort'] ?? 'introduced' );
$pt_cur_dir   = 'asc' === ( $pt_filters['dir'] ?? 'desc' ) ? 'asc' : 'desc';
$pt_page_args = array_merge(
	$pt_keep,
	[
		'sort' => $pt_cur_sort,
		'dir'  => $pt_cur_dir,
	]
);

$pt_sort_url = static function ( string $col ) use ( $pt_keep, $pt_cur_sort, $pt_cur_dir ): string {
	if ( $pt_cur_sort === $col ) {
		$dir = 'asc' === $pt_cur_dir ? 'desc' : 'asc';
	} else {
		$dir = in_array( $col, [ 'introduced', 'session', 'votes' ], true ) ? 'desc' : 'asc';
	}
	return Bill_Pages::index_url(
		array_merge(
			$pt_keep,
			[
				'sort' => $col,
				'dir'  => $dir,
			]
		)
	);
};

$pt_aria_sort = static function ( string $col ) use ( $pt_cur_sort, $pt_cur_dir ): string {
	if ( $pt_cur_sort !== $col ) {
		return '';
	}
	return 'asc' === $pt_cur_dir ? 'ascending' : 'descending';
};

$pt_csv_url = Bill_Pages::index_url( array_merge( $pt_page_args, [ 'format' => 'csv' ] ) );

$pt_page_law    = count( array_filter( $pt_rows, static fn( $r ) => 'law' === ( $r['outcome'] ?? '' ) ) );
$pt_page_active = count( array_filter( $pt_rows, static fn( $r ) => 'active' === ( $r['outcome'] ?? '' ) ) );
$pt_page_votes  = count( array_filter( $pt_rows, static fn( $r ) => (int) ( $r['votes'] ?? 0 ) > 0 ) );

$pt_lmia_crumb = [
	[ __( 'Parliament', 'publictech-terminal' ), null ],
	[ __( 'Bills', 'publictech-terminal' ), null ],
];
$pt_lmia_title = __( 'Federal bills', 'publictech-terminal' );
$pt_lmia_tags  = [];
$pt_lmia_lede  = __( 'Search and filter bills introduced in the Parliament of Canada since 1994 by session, type, sponsor party, outcome or topic, with recorded House votes and links to Hansard debates.', 'publictech-terminal' );
/* translators: %s: formatted count of matching bills */
$pt_lmia_asof  = sprintf( __( 'LEGISINFO · %s MATCHING BILLS', 'publictech-terminal' ), number_format_i18n( $pt_total ) );

require PUBLICTECH_TERMINAL_DIR . 'parts/bills-assets.php';
get_header();
?>

<main id="pt-main" tabindex="-1">
<section class="view active pt-country pt-imm pt-bills" data-pt-view="bills-index">

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/lmia-hero.php'; ?>

	<div class="panel corner" id="bills-filter" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Filter bills', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php esc_html_e( 'SEARCH AND FILTERS', 'publictech-terminal' ); ?></span>
		</div>
		<div class="bd">
			<form class="pt-bills-form" method="get" action="<?php echo esc_url( Bill_Pages::index_url() ); ?>">
				<div>
					<label for="pt-bills-q"><?php esc_html_e( 'Search', 'publictech-terminal' ); ?></label>
					<input type="search" id="pt-bills-q" name="q" value="<?php echo esc_attr( (string) ( $pt_filters['q'] ?? '' ) ); ?>" maxlength="80" placeholder="<?php esc_attr_e( 'Bill number, title or keyword', 'publictech-terminal' ); ?>">
				</div>
				<div>
					<label for="pt-bills-session"><?php esc_html_e( 'Session', 'publictech-terminal' ); ?></label>
					<select id="pt-bills-session" name="session">
						<option value=""><?php esc_html_e( 'All sessions', 'publictech-terminal' ); ?></option>
						<?php foreach ( $pt_sessions as $pt_s ) : ?>
							<option value="<?php echo esc_attr( (string) $pt_s ); ?>" <?php selected( (string) ( $pt_filters['session'] ?? '' ), (string) $pt_s ); ?>><?php echo esc_html( (string) $pt_s ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div>
					<label for="pt-bills-type"><?php esc_html_e( 'Type', 'publictech-terminal' ); ?></label>
					<select id="pt-bills-type" name="type">
						<option value=""><?php esc_html_e( 'All types', 'publictech-terminal' ); ?></option>
						<?php foreach ( $pt_type_opts as $pt_tk => $pt_tl ) : ?>
							<option value="<?php echo esc_attr( $pt_tk ); ?>" <?php selected( (string) ( $pt_filters['type'] ?? '' ), $pt_tk ); ?>><?php echo esc_html( $pt_tl ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div>
					<label for="pt-bills-status"><?php esc_html_e( 'Outcome', 'publictech-terminal' ); ?></label>
					<select id="pt-bills-status" name="status">
						<option value=""><?php esc_html_e( 'All outcomes', 'publictech-terminal' ); ?></option>
						<?php foreach ( $pt_status_opts as $pt_sk => $pt_sl ) : ?>
							<option value="<?php echo esc_attr( $pt_sk ); ?>" <?php selected( (string) ( $pt_filters['status'] ?? '' ), $pt_sk ); ?>><?php echo esc_html( $pt_sl ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div>
					<label for="pt-bills-party"><?php esc_html_e( 'Sponsor party', 'publictech-terminal' ); ?></label>
					<select id="pt-bills-party" name="party">
						<option value=""><?php esc_html_e( 'All parties', 'publictech-terminal' ); ?></option>
						<?php foreach ( $pt_parties as $pt_p ) : ?>
							<option value="<?php echo (int) ( $pt_p['id'] ?? 0 ); ?>" <?php selected( (int) ( $pt_filters['party'] ?? 0 ), (int) ( $pt_p['id'] ?? 0 ) ); ?>><?php echo esc_html( (string) ( $pt_p['name'] ?? '' ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div>
					<label for="pt-bills-tag"><?php esc_html_e( 'Topic', 'publictech-terminal' ); ?></label>
					<select id="pt-bills-tag" name="tag">
						<option value=""><?php esc_html_e( 'All topics', 'publictech-terminal' ); ?></option>
						<?php foreach ( $pt_tags as $pt_t ) : ?>
							<option value="<?php echo esc_attr( (string) ( $pt_t['tag'] ?? '' ) ); ?>" <?php selected( (string) ( $pt_filters['tag'] ?? '' ), (string) ( $pt_t['tag'] ?? '' ) ); ?>><?php
								/* translators: 1: topic tag name, 2: count of bills */
								echo esc_html( sprintf( __( '%1$s (%2$s)', 'publictech-terminal' ), (string) ( $pt_t['tag'] ?? '' ), number_format_i18n( (int) ( $pt_t['n'] ?? 0 ) ) ) );
							?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div>
					<label for="pt-bills-sort"><?php esc_html_e( 'Sort by', 'publictech-terminal' ); ?></label>
					<select id="pt-bills-sort" name="sort">
						<?php foreach ( $pt_sort_opts as $pt_ok => $pt_ol ) : ?>
							<option value="<?php echo esc_attr( $pt_ok ); ?>" <?php selected( $pt_cur_sort, $pt_ok ); ?>><?php echo esc_html( $pt_ol ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div>
					<label for="pt-bills-dir"><?php esc_html_e( 'Order', 'publictech-terminal' ); ?></label>
					<select id="pt-bills-dir" name="dir">
						<option value="desc" <?php selected( $pt_cur_dir, 'desc' ); ?>><?php esc_html_e( 'Descending', 'publictech-terminal' ); ?></option>
						<option value="asc" <?php selected( $pt_cur_dir, 'asc' ); ?>><?php esc_html_e( 'Ascending', 'publictech-terminal' ); ?></option>
					</select>
				</div>
				<div class="pt-bills-actions">
					<button type="submit" class="pt-cty-tag"><?php esc_html_e( 'Show bills', 'publictech-terminal' ); ?></button>
					<a class="pt-cty-tag" href="<?php echo esc_url( Bill_Pages::index_url() ); ?>"><?php esc_html_e( 'Clear', 'publictech-terminal' ); ?></a>
				</div>
			</form>
		</div>
	</div>

	<div class="kpis" style="margin-bottom:14px">
		<div class="kpi corner">
			<div class="lab"><?php esc_html_e( 'Matching bills', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( number_format_i18n( $pt_total ) ); ?></div>
			<div class="delta dim"><?php
				/* translators: 1: current page number, 2: total number of pages */
				echo esc_html( sprintf( __( 'page %1$s of %2$s', 'publictech-terminal' ), number_format_i18n( $pt_page ), number_format_i18n( $pt_pages ) ) );
			?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php esc_html_e( 'Became law', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( number_format_i18n( $pt_page_law ) ); ?></div>
			<div class="delta dim"><?php esc_html_e( 'on this page', 'publictech-terminal' ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php esc_html_e( 'Before Parliament', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( number_format_i18n( $pt_page_active ) ); ?></div>
			<div class="delta dim"><?php esc_html_e( 'on this page', 'publictech-terminal' ); ?></div>
		</div>
		<div class="kpi">
			<div class="lab"><?php esc_html_e( 'With recorded votes', 'publictech-terminal' ); ?></div>
			<div class="val"><?php echo esc_html( number_format_i18n( $pt_page_votes ) ); ?></div>
			<div class="delta dim"><?php esc_html_e( 'on this page', 'publictech-terminal' ); ?></div>
		</div>
	</div>

	<div class="panel corner" id="bills-results" style="margin-bottom:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Bills', 'publictech-terminal' ); ?></h3>
			<span class="meta"><?php
				/* translators: %s: number of rows shown on this page */
				echo esc_html( sprintf( __( '%s ON THIS PAGE', 'publictech-terminal' ), number_format_i18n( count( $pt_rows ) ) ) );
			?></span>
		</div>
		<div class="bd">
			<div class="pt-imm-controls" style="margin-bottom:10px">
				<a class="pt-cty-tag pt-imm-csv" href="<?php echo esc_url( $pt_csv_url ); ?>"><?php esc_html_e( 'Download CSV (all matching bills)', 'publictech-terminal' ); ?></a>
			</div>

			<div class="pt-cty-scroll" style="max-height:none">
			<table class="pt-cty-table compact" id="ptBillsIndexTable">
				<thead>
					<tr>
						<th<?php echo $pt_aria_sort( 'number' ) ? ' aria-sort="' . esc_attr( $pt_aria_sort( 'number' ) ) . '"' : ''; ?>><a class="pt-bills-sortlink" href="<?php echo esc_url( $pt_sort_url( 'number' ) ); ?>"><?php esc_html_e( 'Bill', 'publictech-terminal' ); ?></a></th>
						<th<?php echo $pt_aria_sort( 'session' ) ? ' aria-sort="' . esc_attr( $pt_aria_sort( 'session' ) ) . '"' : ''; ?>><a class="pt-bills-sortlink" href="<?php echo esc_url( $pt_sort_url( 'session' ) ); ?>"><?php esc_html_e( 'Session', 'publictech-terminal' ); ?></a></th>
						<th<?php echo $pt_aria_sort( 'title' ) ? ' aria-sort="' . esc_attr( $pt_aria_sort( 'title' ) ) . '"' : ''; ?>><a class="pt-bills-sortlink" href="<?php echo esc_url( $pt_sort_url( 'title' ) ); ?>"><?php esc_html_e( 'Title', 'publictech-terminal' ); ?></a></th>
						<th><?php esc_html_e( 'Type', 'publictech-terminal' ); ?></th>
						<th><?php esc_html_e( 'Sponsor', 'publictech-terminal' ); ?></th>
						<th><?php esc_html_e( 'Party', 'publictech-terminal' ); ?></th>
						<th<?php echo $pt_aria_sort( 'introduced' ) ? ' aria-sort="' . esc_attr( $pt_aria_sort( 'introduced' ) ) . '"' : ''; ?>><a class="pt-bills-sortlink" href="<?php echo esc_url( $pt_sort_url( 'introduced' ) ); ?>"><?php esc_html_e( 'Introduced', 'publictech-terminal' ); ?></a></th>
						<th<?php echo $pt_aria_sort( 'outcome' ) ? ' aria-sort="' . esc_attr( $pt_aria_sort( 'outcome' ) ) . '"' : ''; ?>><a class="pt-bills-sortlink" href="<?php echo esc_url( $pt_sort_url( 'outcome' ) ); ?>"><?php esc_html_e( 'Outcome', 'publictech-terminal' ); ?></a></th>
						<th<?php echo $pt_aria_sort( 'votes' ) ? ' aria-sort="' . esc_attr( $pt_aria_sort( 'votes' ) ) . '"' : ''; ?>><a class="pt-bills-sortlink" href="<?php echo esc_url( $pt_sort_url( 'votes' ) ); ?>"><?php esc_html_e( 'Votes', 'publictech-terminal' ); ?></a></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( ! $pt_rows ) : ?>
					<tr><td colspan="9" class="pt-cty-empty"><?php esc_html_e( 'No bills match these filters.', 'publictech-terminal' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $pt_rows as $pt_r ) : ?>
						<tr>
							<td class="mono"><a href="<?php echo esc_url( (string) ( $pt_r['url'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $pt_r['number'] ?? '' ) ); ?></a></td>
							<td class="mono"><?php echo esc_html( (string) ( $pt_r['session'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $pt_r['title'] ?? '' ) ); ?></td>
							<td><?php echo esc_html( (string) ( $pt_r['type_label'] ?? '' ) ); ?></td>
							<td><?php if ( ! empty( $pt_r['sponsor_name'] ) && ! empty( $pt_r['sponsor_url'] ) ) : ?><a href="<?php echo esc_url( (string) $pt_r['sponsor_url'] ); ?>"><?php echo esc_html( (string) $pt_r['sponsor_name'] ); ?></a><?php elseif ( ! empty( $pt_r['sponsor_name'] ) ) : ?><?php echo esc_html( (string) $pt_r['sponsor_name'] ); ?><?php else : ?>-<?php endif; ?></td>
							<td><?php echo esc_html( '' !== (string) ( $pt_r['party'] ?? '' ) ? (string) $pt_r['party'] : '-' ); ?></td>
							<td class="mono"><?php echo esc_html( '' !== (string) ( $pt_r['introduced'] ?? '' ) ? (string) $pt_r['introduced'] : '-' ); ?></td>
							<td><?php if ( 'law' === ( $pt_r['outcome'] ?? '' ) ) : ?><span class="pt-cty-tag t-trade"><?php echo esc_html( (string) ( $pt_r['outcome_label'] ?? '' ) ); ?></span><?php else : ?><?php echo esc_html( (string) ( $pt_r['outcome_label'] ?? '' ) ); ?><?php endif; ?></td>
							<td class="mono"><?php echo (int) ( $pt_r['votes'] ?? 0 ) > 0 ? esc_html( number_format_i18n( (int) $pt_r['votes'] ) ) : '-'; ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
			</div>

			<?php if ( $pt_pages > 1 ) : ?>
				<nav class="pt-bills-pager" aria-label="<?php esc_attr_e( 'Bills pages', 'publictech-terminal' ); ?>">
					<?php if ( $pt_page > 1 ) : ?>
						<a class="pt-cty-tag" href="<?php echo esc_url( Bill_Pages::index_url( array_merge( $pt_page_args, $pt_page - 1 > 1 ? [ 'page' => $pt_page - 1 ] : [] ) ) ); ?>"><?php esc_html_e( 'Previous', 'publictech-terminal' ); ?></a>
					<?php else : ?>
						<span class="pt-cty-sub"><?php esc_html_e( 'Previous', 'publictech-terminal' ); ?></span>
					<?php endif; ?>
					<span class="mono pt-cty-sub"><?php
						/* translators: 1: current page number, 2: total number of pages */
						echo esc_html( sprintf( __( 'Page %1$s of %2$s', 'publictech-terminal' ), number_format_i18n( $pt_page ), number_format_i18n( $pt_pages ) ) );
					?></span>
					<?php if ( $pt_page < $pt_pages ) : ?>
						<a class="pt-cty-tag" href="<?php echo esc_url( Bill_Pages::index_url( array_merge( $pt_page_args, [ 'page' => $pt_page + 1 ] ) ) ); ?>"><?php esc_html_e( 'Next', 'publictech-terminal' ); ?></a>
					<?php else : ?>
						<span class="pt-cty-sub"><?php esc_html_e( 'Next', 'publictech-terminal' ); ?></span>
					<?php endif; ?>
				</nav>
			<?php endif; ?>
		</div>
	</div>

	<?php require PUBLICTECH_TERMINAL_DIR . 'parts/bills-notes.php'; ?>
</section>
</main>

<script id="ptBillsData" type="application/json"><?php
echo wp_json_encode( [ 'page' => 'index' ], JSON_HEX_TAG | JSON_HEX_AMP );
?></script>

<?php get_footer(); ?>
