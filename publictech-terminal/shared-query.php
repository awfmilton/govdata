<?php
/**
 * Permanent shareable query page (/q/{code}/).
 *
 * Loaded by \PublicTech\Core\Shared_Queries via template_include.
 * Renders a server-side snapshot of the query, charts, data table, attribution,
 * share links, and signed-in / owner / staff controls.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

$pt_sq  = class_exists( \PublicTech\Core\Shared_Queries::class ) ? \PublicTech\Core\Shared_Queries::instance() : null;
$pt_rec = $pt_sq ? $pt_sq->current() : null;

if ( ! is_array( $pt_rec ) ) {
	if ( '' !== locate_template( '404.php' ) ) {
		get_template_part( '404' );
	} else {
		get_header();
		echo '<main id="pt-main" tabindex="-1" class="pt-shell"><div class="pt-error">' . esc_html__( 'Shared query not found.', 'publictech-terminal' ) . '</div></main>';
		get_footer();
	}
	return;
}

$pt_status = (string) ( $pt_rec['status'] ?? 'live' );

// Removed or unshared records: show only the status message (server sends HTTP 410).
if ( 'unshared' === $pt_status || 'removed' === $pt_status ) {
	get_header();
	$pt_gone_msg = ( 'removed' === $pt_status )
		? __( 'This page was removed by govdata.ca for breaking the site rules.', 'publictech-terminal' )
		: __( 'This page was removed by the person who shared it.', 'publictech-terminal' );
	?>
	<main id="pt-main" tabindex="-1">
		<section class="view active" data-pt-view="shared-query">
			<div class="panel corner">
				<div class="bd">
					<p style="margin:0;font-size:14px;line-height:1.6"><?php echo esc_html( $pt_gone_msg ); ?></p>
				</div>
			</div>
		</section>
	</main>
	<?php
	get_footer();
	return;
}

// Helper: accept already-decoded arrays or JSON strings defensively.
$pt_decode_list = static function ( $val ): array {
	if ( is_array( $val ) ) {
		return $val;
	}
	if ( is_string( $val ) && '' !== $val ) {
		$dec = json_decode( $val, true );
		if ( is_array( $dec ) ) {
			return $dec;
		}
	}
	return [];
};

$pt_code       = (string) ( $pt_rec['code'] ?? '' );
$pt_kind       = (string) ( $pt_rec['kind'] ?? '' );
$pt_title      = (string) ( $pt_rec['title'] ?? __( 'Shared query', 'publictech-terminal' ) );
$pt_question   = (string) ( $pt_rec['question'] ?? '' );
$pt_answer     = (string) ( $pt_rec['answer'] ?? '' );
$pt_caveats    = $pt_decode_list( $pt_rec['caveats'] ?? [] );
$pt_columns    = $pt_decode_list( $pt_rec['columns'] ?? [] );
$pt_sql        = (string) ( $pt_rec['sql_text'] ?? '' );
$pt_charts     = $pt_decode_list( $pt_rec['charts'] ?? [] );
$pt_fields     = $pt_decode_list( $pt_rec['fields'] ?? [] );
$pt_rows       = $pt_decode_list( $pt_rec['rows'] ?? [] );
$pt_row_count  = (int) ( $pt_rec['row_count'] ?? count( $pt_rows ) );
$pt_row_limit  = (int) ( $pt_rec['row_limit'] ?? 0 );
$pt_versions   = $pt_decode_list( $pt_rec['versions'] ?? [] );
$pt_sharer     = (string) ( $pt_rec['sharer_name'] ?? '' );
$pt_created_at = (string) ( $pt_rec['created_at'] ?? '' );
$pt_indexable  = ! empty( $pt_rec['indexable'] );
$pt_nc_scope   = (string) ( $pt_rec['nc_scope'] ?? '' );
$pt_nc_sources = $pt_decode_list( $pt_rec['nc_sources'] ?? [] );

$pt_rest_ns  = defined( 'PUBLICTECH_CORE_REST_NS' ) ? PUBLICTECH_CORE_REST_NS : 'publictech/v1';
$pt_page_url = \PublicTech\Core\Shared_Queries::url( $pt_code );
$pt_csv_url  = ! empty( $pt_rec['csv_url'] )
	? (string) $pt_rec['csv_url']
	: rest_url( $pt_rest_ns . '/q/' . rawurlencode( $pt_code ) . '/csv' );

$pt_uid       = get_current_user_id();
$pt_is_owner  = $pt_uid > 0 && $pt_uid === (int) ( $pt_rec['user_id'] ?? 0 );
$pt_is_staff  = current_user_can( 'moderate_comments' );
$pt_logged_in = is_user_logged_in();

$pt_kind_labels = [
	'ai'    => __( 'AI search', 'publictech-terminal' ),
	'nlp'   => __( 'Plain-English search', 'publictech-terminal' ),
	'qb'    => __( 'Query builder', 'publictech-terminal' ),
	'chart' => __( 'Saved chart', 'publictech-terminal' ),
];
$pt_kind_label = $pt_kind_labels[ $pt_kind ] ?? $pt_kind;

$pt_created_ts  = '' !== $pt_created_at ? strtotime( $pt_created_at ) : false;
$pt_created_str = false !== $pt_created_ts ? date_i18n( 'F j, Y', $pt_created_ts ) : $pt_created_at;

$pt_as_of = (string) ( $pt_rec['as_of'] ?? '' );   // Shared_Queries::current(): versions, else the record's date
if ( '' === $pt_as_of && ! empty( $pt_versions ) && class_exists( \PublicTech\Core\Data_Versions::class ) && method_exists( \PublicTech\Core\Data_Versions::class, 'as_of' ) ) {
	$pt_as_of = (string) \PublicTech\Core\Data_Versions::as_of( $pt_versions );
}

// Non-commercial notice when applicable.
$pt_nc_html = '';
if ( '' !== $pt_nc_scope ) {
	if ( ! empty( $pt_nc_sources ) && class_exists( \PublicTech\Core\Access_Tiers::class ) && method_exists( \PublicTech\Core\Access_Tiers::class, 'nc_notice_for_sources' ) ) {
		$pt_nc_html = (string) \PublicTech\Core\Access_Tiers::nc_notice_for_sources( $pt_nc_sources, 'pt-nc-shared' );
	} elseif ( ! empty( $pt_rec['nc_notice'] ) && is_string( $pt_rec['nc_notice'] ) ) {
		$pt_nc_html = $pt_rec['nc_notice'];
	}
}

// Normalise field list and ensure rows are associative maps for rendering and JS.
if ( empty( $pt_fields ) && ! empty( $pt_rows ) && is_array( $pt_rows[0] ) ) {
	$pt_fields = array_keys( $pt_rows[0] );
}
$pt_norm_rows = [];
foreach ( $pt_rows as $pt_r ) {
	if ( ! is_array( $pt_r ) ) {
		continue;
	}
	if ( array_is_list( $pt_r ) && ! empty( $pt_fields ) ) {
		$pt_assoc = [];
		foreach ( $pt_fields as $pt_idx => $pt_col ) {
			$pt_assoc[ (string) $pt_col ] = $pt_r[ $pt_idx ] ?? null;
		}
		$pt_norm_rows[] = $pt_assoc;
	} else {
		$pt_norm_rows[] = $pt_r;
	}
}

// Column type detection for server-side number alignment and formatting.
$pt_no_sum_re = '/(avg|average|mean|median|rate|pct|percent|share|ratio|per_|_per|min_|max_|^min|^max|year|fiscal|quarter|month|date|_id$|^id$|rank|number_code|code$|riding_number|postal)/i';
$pt_plain_re  = '/year|fiscal|quarter|_id$|^id$|code|postal|riding_number/i';
$pt_money_re  = '/(^|_)(cad|usd|dollars?|amount|amt|value|spend|spent|spending|cost|costs|disbursed|disbursement|funding|budget|price|revenue|salary|wage|wages|grants?|contributions?|aid|oda|expenses?|expenditures?|paid|payments?)(_|$)/i';
$pt_count_re  = '/(^|_)(count|n|num|number|projects|rows|votes|bills|positions|lmias|employers|agreements|recipients|claims|people|persons|admissions|permits|mps|members|speeches|statements|records)(_|$)/i';

$pt_col_kinds = [];
foreach ( $pt_fields as $pt_f ) {
	$pt_fname = (string) $pt_f;
	$pt_vals  = [];
	foreach ( $pt_norm_rows as $pt_r ) {
		$pt_v = $pt_r[ $pt_fname ] ?? null;
		if ( null !== $pt_v && '' !== $pt_v ) {
			$pt_vals[] = $pt_v;
		}
	}
	$pt_all_num = ! empty( $pt_vals );
	if ( $pt_all_num ) {
		foreach ( $pt_vals as $pt_v ) {
			if ( ! is_scalar( $pt_v ) || ! preg_match( '/^-?\d+(\.\d+)?$/', trim( (string) $pt_v ) ) ) {
				$pt_all_num = false;
				break;
			}
		}
	}
	if ( ! $pt_all_num ) {
		$pt_col_kinds[ $pt_fname ] = 'text';
	} elseif ( preg_match( $pt_no_sum_re, $pt_fname ) ) {
		$pt_col_kinds[ $pt_fname ] = preg_match( $pt_plain_re, $pt_fname ) ? 'plain' : 'number';
	} elseif ( preg_match( $pt_money_re, $pt_fname ) ) {
		$pt_col_kinds[ $pt_fname ] = 'money';
	} else {
		$pt_all_int = true;
		foreach ( $pt_vals as $pt_v ) {
			if ( ! preg_match( '/^-?\d+$/', trim( (string) $pt_v ) ) ) {
				$pt_all_int = false;
				break;
			}
		}
		$pt_col_kinds[ $pt_fname ] = ( $pt_all_int && preg_match( $pt_count_re, $pt_fname ) ) ? 'count' : 'number';
	}
}

$pt_format_cell = static function ( $val, string $kind ): string {
	if ( null === $val || '' === $val ) {
		return '<span class="dim">-</span>';
	}
	if ( 'money' === $kind ) {
		$n   = (float) $val;
		$abs = abs( $n );
		$dec = $abs >= 1000 ? 0 : ( floor( $abs ) === $abs ? 0 : 2 );
		$out = ( $n < 0 ? '-$' : '$' ) . number_format( $abs, $dec );
		return esc_html( $out );
	}
	if ( 'count' === $kind ) {
		return esc_html( number_format( (float) $val, 0 ) );
	}
	if ( 'number' === $kind ) {
		$n   = (float) $val;
		$str = ( floor( $n ) === $n )
			? number_format( $n, 0 )
			: rtrim( rtrim( number_format( $n, 4 ), '0' ), '.' );
		return esc_html( $str );
	}
	$s = is_scalar( $val ) ? (string) $val : wp_json_encode( $val );
	if ( preg_match( '#^https://(hansard\.govdata\.ca|www\.govdata\.ca)/#', $s ) ) {
		$label = preg_replace( '#^https://#', '', $s );
		return '<a style="color:var(--accent)" href="' . esc_url( $s ) . '">' . esc_html( (string) $label ) . '</a>';
	}
	if ( mb_strlen( $s ) > 300 ) {
		$s = mb_substr( $s, 0, 300 ) . '...';
	}
	return esc_html( $s );
};

// Enqueue q-page.js after theme/plugin scripts have registered so billboard-bridge dependency is detected.
add_action(
	'wp_enqueue_scripts',
	static function () {
		$path = get_stylesheet_directory() . '/assets/js/q-page.js';
		$deps = wp_script_is( 'publictech-billboard-bridge', 'registered' ) ? [ 'publictech-billboard-bridge' ] : [];
		$ver  = file_exists( $path ) ? (string) filemtime( $path ) : '1';
		wp_enqueue_script(
			'publictech-q-page',
			get_stylesheet_directory_uri() . '/assets/js/q-page.js',
			$deps,
			$ver,
			true
		);
	},
	99
);

// Social share intents (all point to the /q/ page URL, which carries the card tags).
$pt_share_text = $pt_title;
$pt_eu         = rawurlencode( $pt_page_url );
$pt_et         = rawurlencode( $pt_share_text );
$pt_social     = [
	[
		'label'    => __( 'X', 'publictech-terminal' ),
		'href'     => 'https://twitter.com/intent/tweet?url=' . $pt_eu . '&text=' . $pt_et,
		'external' => true,
	],
	[
		'label'    => __( 'Facebook', 'publictech-terminal' ),
		'href'     => 'https://www.facebook.com/sharer/sharer.php?u=' . $pt_eu,
		'external' => true,
	],
	[
		'label'    => __( 'LinkedIn', 'publictech-terminal' ),
		'href'     => 'https://www.linkedin.com/sharing/share-offsite/?url=' . $pt_eu,
		'external' => true,
	],
	[
		'label'    => __( 'Bluesky', 'publictech-terminal' ),
		'href'     => 'https://bsky.app/intent/compose?text=' . rawurlencode( $pt_share_text . ' ' . $pt_page_url ),
		'external' => true,
	],
	[
		'label'    => __( 'Reddit', 'publictech-terminal' ),
		'href'     => 'https://www.reddit.com/submit?url=' . $pt_eu . '&title=' . $pt_et,
		'external' => true,
	],
	[
		'label'    => __( 'Email', 'publictech-terminal' ),
		'href'     => 'mailto:?subject=' . $pt_et . '&body=' . rawurlencode( $pt_share_text . "\n\n" . $pt_page_url ),
		'external' => false,
	],
];

$pt_q_payload = [
	'code'      => $pt_code,
	'url'       => $pt_page_url,
	'rest'      => esc_url_raw( rest_url( $pt_rest_ns ) ),
	'fields'    => array_values( array_map( 'strval', $pt_fields ) ),
	'rows'      => $pt_norm_rows,
	'row_count' => $pt_row_count,
	'row_limit' => $pt_row_limit,
	'charts'    => array_values( $pt_charts ),
	'as_of'     => $pt_as_of,
];

$pt_th_style = 'padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);color:var(--ink-2);font-weight:normal;white-space:nowrap';
$pt_td_style = 'padding:4px 8px 4px 0;border-bottom:1px solid var(--ink-3);vertical-align:top';

get_header(); ?>

<main id="pt-main" tabindex="-1">
	<section class="view active" data-pt-view="shared-query">

		<header class="hero corner" style="margin-bottom:18px">
			<div style="position:relative;z-index:1">
				<div class="mono uc" style="color:var(--accent);font-size:10px;letter-spacing:0.22em;margin-bottom:10px">
					◇ <?php esc_html_e( 'Shared query', 'publictech-terminal' ); ?>
					<?php if ( '' !== $pt_kind_label ) : ?>
						· <?php echo esc_html( $pt_kind_label ); ?>
					<?php endif; ?>
				</div>
				<h1 style="margin:0 0 10px;font-size:26px;font-weight:700;letter-spacing:0.02em">
					<?php echo esc_html( $pt_title ); ?>
				</h1>
				<?php if ( '' !== $pt_question ) : ?>
					<p style="color:var(--ink-1);font-size:14px;line-height:1.6;max-width:760px;margin:0 0 10px">
						<?php echo esc_html( $pt_question ); ?>
					</p>
				<?php endif; ?>
				<div class="mono dim" style="font-size:11px;line-height:1.6;display:flex;flex-wrap:wrap;gap:6px 14px">
					<?php if ( '' !== $pt_sharer && '' !== $pt_created_str ) : ?>
						<span>
							<?php
							/* translators: 1: sharer display name, 2: formatted date */
							printf( esc_html__( 'Shared by %1$s on %2$s', 'publictech-terminal' ), esc_html( $pt_sharer ), esc_html( $pt_created_str ) );
							?>
						</span>
					<?php elseif ( '' !== $pt_sharer ) : ?>
						<span>
							<?php
							/* translators: %s: sharer display name */
							printf( esc_html__( 'Shared by %s', 'publictech-terminal' ), esc_html( $pt_sharer ) );
							?>
						</span>
					<?php endif; ?>
					<?php if ( '' !== $pt_as_of ) : ?>
						<span>
							<?php
							/* translators: %s: data as-of date */
							printf( esc_html__( 'Data as of %s', 'publictech-terminal' ), esc_html( $pt_as_of ) );
							?>
						</span>
					<?php endif; ?>
				</div>
			</div>
		</header>

		<?php if ( '' !== $pt_nc_html ) : ?>
			<div style="margin-bottom:14px">
				<?php echo $pt_nc_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside Access_Tiers::nc_notice_for_sources ?>
			</div>
		<?php endif; ?>

		<?php if ( '' !== $pt_answer || ! empty( $pt_caveats ) || ! empty( $pt_columns ) || '' !== $pt_sql || $pt_row_count > 0 ) : ?>
			<div class="panel corner" style="margin-bottom:14px">
				<div class="hd">
					<h3>◇ <?php esc_html_e( 'Summary and notes', 'publictech-terminal' ); ?></h3>
				</div>
				<div class="bd">
					<?php if ( '' !== $pt_answer ) : ?>
						<p style="margin:0 0 10px;line-height:1.6;font-size:14px"><?php echo nl2br( esc_html( $pt_answer ) ); ?></p>
					<?php endif; ?>

					<?php if ( ! empty( $pt_columns ) ) : ?>
						<details style="margin:0 0 10px">
							<summary class="dim" style="cursor:pointer;font-size:12px"><?php esc_html_e( 'What each column means', 'publictech-terminal' ); ?></summary>
							<ul style="margin:6px 0 0;padding-left:18px;font-size:12px;line-height:1.6">
								<?php foreach ( $pt_columns as $pt_col_info ) :
									if ( ! is_array( $pt_col_info ) ) {
										continue;
									}
									$pt_cname    = (string) ( $pt_col_info['name'] ?? '' );
									$pt_cmeaning = (string) ( $pt_col_info['meaning'] ?? '' );
									if ( '' === $pt_cname && '' === $pt_cmeaning ) {
										continue;
									}
									?>
									<li><strong><?php echo esc_html( $pt_cname ); ?></strong><?php echo '' !== $pt_cmeaning ? ': ' . esc_html( $pt_cmeaning ) : ''; ?></li>
								<?php endforeach; ?>
							</ul>
						</details>
					<?php endif; ?>

					<?php if ( ! empty( $pt_caveats ) ) : ?>
						<p class="dim" style="font-size:12px;margin:0 0 10px;line-height:1.6">
							<strong><?php esc_html_e( 'Limits:', 'publictech-terminal' ); ?></strong>
							<?php echo esc_html( implode( ' · ', array_map( 'strval', $pt_caveats ) ) ); ?>
						</p>
					<?php endif; ?>

					<p class="dim" style="font-size:12px;margin:0;line-height:1.6">
						<?php
						$pt_row_word = _n( 'row', 'rows', $pt_row_count, 'publictech-terminal' );
						if ( $pt_row_limit > 0 && '' !== $pt_as_of ) {
							printf(
								/* translators: 1: row count, 2: row/rows, 3: row limit, 4: data as-of date */
								esc_html__( 'This page keeps a snapshot of %1$s %2$s (the most this query shows is %3$s). The data may have changed since; Data as of %4$s.', 'publictech-terminal' ),
								esc_html( number_format_i18n( $pt_row_count ) ),
								esc_html( $pt_row_word ),
								esc_html( number_format_i18n( $pt_row_limit ) ),
								esc_html( $pt_as_of )
							);
						} elseif ( $pt_row_limit > 0 ) {
							printf(
								/* translators: 1: row count, 2: row/rows, 3: row limit */
								esc_html__( 'This page keeps a snapshot of %1$s %2$s (the most this query shows is %3$s). The data may have changed since.', 'publictech-terminal' ),
								esc_html( number_format_i18n( $pt_row_count ) ),
								esc_html( $pt_row_word ),
								esc_html( number_format_i18n( $pt_row_limit ) )
							);
						} elseif ( '' !== $pt_as_of ) {
							printf(
								/* translators: 1: row count, 2: row/rows, 3: data as-of date */
								esc_html__( 'This page keeps a snapshot of %1$s %2$s. The data may have changed since; Data as of %3$s.', 'publictech-terminal' ),
								esc_html( number_format_i18n( $pt_row_count ) ),
								esc_html( $pt_row_word ),
								esc_html( $pt_as_of )
							);
						} else {
							printf(
								/* translators: 1: row count, 2: row/rows */
								esc_html__( 'This page keeps a snapshot of %1$s %2$s. The data may have changed since.', 'publictech-terminal' ),
								esc_html( number_format_i18n( $pt_row_count ) ),
								esc_html( $pt_row_word )
							);
						}
						?>
					</p>

					<?php if ( '' !== $pt_sql ) : ?>
						<details style="margin:10px 0 0">
							<summary class="dim" style="cursor:pointer;font-size:12px"><?php esc_html_e( 'The query', 'publictech-terminal' ); ?></summary>
							<pre style="white-space:pre-wrap;font-size:11px;margin:6px 0 0;overflow-x:auto"><?php echo esc_html( $pt_sql ); ?></pre>
						</details>
					<?php endif; ?>
				</div>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $pt_charts ) ) : ?>
			<?php foreach ( array_values( $pt_charts ) as $pt_ci => $pt_chart_item ) :
				$pt_chart_id    = 0 === $pt_ci ? 'q-chart' : 'q-chart-' . ( $pt_ci + 1 );
				$pt_chart_title = ( is_array( $pt_chart_item ) && ! empty( $pt_chart_item['title'] ) )
					? (string) $pt_chart_item['title']
					: __( 'Chart', 'publictech-terminal' );
				?>
				<div class="panel corner" style="margin-bottom:14px">
					<div class="hd">
						<h3>◇ <?php echo esc_html( $pt_chart_title ); ?></h3>
					</div>
					<div class="bd">
						<div class="chart-host" id="<?php echo esc_attr( $pt_chart_id ); ?>" data-q-chart-index="<?php echo (int) $pt_ci; ?>" style="min-height:360px"></div>
					</div>
				</div>
			<?php endforeach; ?>
		<?php endif; ?>

		<div class="panel corner" style="margin-bottom:14px">
			<div class="hd">
				<h3>◇ <?php esc_html_e( 'Data', 'publictech-terminal' ); ?></h3>
				<span class="meta" id="q-row-meta">
					<?php
					printf(
						/* translators: %s: number of rows */
						esc_html( _n( '%s ROW', '%s ROWS', $pt_row_count, 'publictech-terminal' ) ),
						esc_html( number_format_i18n( $pt_row_count ) )
					);
					?>
				</span>
			</div>
			<div class="bd">
				<div id="q-rerun-banner" hidden style="margin:0 0 12px;padding:8px 10px;border:1px solid var(--accent);font-size:12px;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap">
					<span id="q-rerun-banner-text"></span>
					<button type="button" class="btn ghost" id="q-show-snapshot"><?php esc_html_e( 'Show the shared snapshot', 'publictech-terminal' ); ?></button>
				</div>

				<div style="display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin:0 0 10px">
					<div class="dim mono" style="font-size:11px">
						<?php
						if ( $pt_row_count > count( $pt_norm_rows ) ) {
							printf(
								/* translators: 1: displayed rows, 2: total snapshot rows */
								esc_html__( 'Showing the first %1$s of %2$s rows. Download the CSV for all rows.', 'publictech-terminal' ),
								esc_html( number_format_i18n( count( $pt_norm_rows ) ) ),
								esc_html( number_format_i18n( $pt_row_count ) )
							);
						} else {
							esc_html_e( 'Amounts are formatted for reading. The CSV has the exact values.', 'publictech-terminal' );
						}
						?>
					</div>
					<?php if ( $pt_row_count > 0 || ! empty( $pt_norm_rows ) ) : ?>
						<a class="btn ghost" href="<?php echo esc_url( $pt_csv_url ); ?>" download><?php esc_html_e( 'Download CSV', 'publictech-terminal' ); ?></a>
					<?php endif; ?>
				</div>

				<?php if ( empty( $pt_norm_rows ) || empty( $pt_fields ) ) : ?>
					<div style="overflow-x:auto">
						<table id="q-table" class="pt-data-table" style="width:100%;border-collapse:collapse;font-size:12px">
							<thead><tr></tr></thead>
							<tbody></tbody>
						</table>
					</div>
					<p class="dim" id="q-empty-note" style="font-size:12px;margin:8px 0 0"><?php esc_html_e( 'No rows in this snapshot.', 'publictech-terminal' ); ?></p>
				<?php else : ?>
					<div style="overflow-x:auto">
						<table id="q-table" class="pt-data-table" style="width:100%;border-collapse:collapse;font-size:12px">
							<thead>
								<tr>
									<?php foreach ( $pt_fields as $pt_f ) :
										$pt_fname  = (string) $pt_f;
										$pt_fkind  = $pt_col_kinds[ $pt_fname ] ?? 'text';
										$pt_is_num = in_array( $pt_fkind, [ 'money', 'count', 'number' ], true );
										$pt_align  = $pt_is_num ? ';text-align:right;font-variant-numeric:tabular-nums' : ';text-align:left';
										?>
										<th style="<?php echo esc_attr( $pt_th_style . $pt_align ); ?>"><?php echo esc_html( $pt_fname ); ?></th>
									<?php endforeach; ?>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $pt_norm_rows as $pt_r ) : ?>
									<tr>
										<?php foreach ( $pt_fields as $pt_f ) :
											$pt_fname  = (string) $pt_f;
											$pt_fkind  = $pt_col_kinds[ $pt_fname ] ?? 'text';
											$pt_is_num = in_array( $pt_fkind, [ 'money', 'count', 'number' ], true );
											$pt_align  = $pt_is_num ? ';text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap' : ';text-align:left';
											?>
											<td style="<?php echo esc_attr( $pt_td_style . $pt_align ); ?>"><?php echo $pt_format_cell( $pt_r[ $pt_fname ] ?? null, $pt_fkind ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in $pt_format_cell ?></td>
										<?php endforeach; ?>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</div>
		</div>

		<div class="panel corner" style="margin-bottom:14px">
			<div class="hd">
				<h3>◇ <?php esc_html_e( 'Share this page', 'publictech-terminal' ); ?></h3>
			</div>
			<div class="bd">
				<div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
					<button type="button" class="btn btn-primary" id="q-copy-link" data-url="<?php echo esc_attr( $pt_page_url ); ?>"><?php esc_html_e( 'Copy link', 'publictech-terminal' ); ?></button>
					<?php foreach ( $pt_social as $pt_soc ) : ?>
						<a class="btn ghost" href="<?php echo esc_url( $pt_soc['href'] ); ?>"<?php echo $pt_soc['external'] ? ' target="_blank" rel="noopener noreferrer"' : ''; ?>><?php echo esc_html( $pt_soc['label'] ); ?></a>
					<?php endforeach; ?>
				</div>
				<div id="q-copy-status" class="dim" role="status" aria-live="polite" style="margin-top:8px;font-size:12px"></div>
			</div>
		</div>

		<?php if ( $pt_logged_in || $pt_is_owner || $pt_is_staff ) : ?>
			<div class="panel corner" style="margin-bottom:14px">
				<div class="hd">
					<h3>◇ <?php esc_html_e( 'Page controls', 'publictech-terminal' ); ?></h3>
				</div>
				<div class="bd">
					<div style="display:flex;flex-wrap:wrap;gap:10px 14px;align-items:center">
						<?php if ( $pt_logged_in ) : ?>
							<button type="button" class="btn" id="q-rerun"><?php esc_html_e( 'Run this again with current data', 'publictech-terminal' ); ?></button>
						<?php endif; ?>

						<?php if ( $pt_is_owner ) : ?>
							<label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;font-size:13px">
								<input type="checkbox" id="q-indexable" <?php checked( $pt_indexable ); ?>>
								<span><?php esc_html_e( 'Let search engines list this page', 'publictech-terminal' ); ?></span>
							</label>
							<button type="button" class="btn ghost" id="q-unshare"><?php esc_html_e( 'Unshare', 'publictech-terminal' ); ?></button>
						<?php endif; ?>

						<?php if ( $pt_is_staff ) : ?>
							<button type="button" class="btn ghost" id="q-remove" style="color:var(--neg,var(--warn))"><?php esc_html_e( 'Remove', 'publictech-terminal' ); ?></button>
						<?php endif; ?>
					</div>
					<div id="q-rerun-status" class="dim" role="status" aria-live="polite" style="margin-top:8px;font-size:12px"></div>
					<div id="q-action-status" class="dim" role="status" aria-live="polite" style="margin-top:6px;font-size:12px"></div>
				</div>
			</div>
		<?php endif; ?>

	</section>
</main>

<script type="application/json" id="q-data"><?php echo wp_json_encode( $pt_q_payload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?></script>

<?php get_footer();
