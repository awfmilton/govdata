<?php
/**
 * Riding section: overview, foreign worker approvals (LMIA), federal grants
 * and contributions, and uncertain postal codes for a 2023-order federal riding.
 *
 * Rendered on the current MP's profile and on the vacant riding page.
 *
 * Expects the including template to set:
 *   $pt_riding          array   Row from \PublicTech\Core\Ridings::get().
 *   $pt_riding_holder   int     Sitting MP post ID, or 0 when vacant.
 *   $pt_riding_context  string  'mp' or 'vacant'.
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

/** @var array<string,mixed>|null $pt_riding */
$pt_riding = isset( $pt_riding ) && is_array( $pt_riding ) ? $pt_riding : null;
if ( ! $pt_riding || empty( $pt_riding['code'] ) ) {
	return;
}

require_once PUBLICTECH_TERMINAL_DIR . 'parts/lmia-lib.php';

$pt_riding_holder  = isset( $pt_riding_holder ) ? (int) $pt_riding_holder : 0;
$pt_riding_context = ( isset( $pt_riding_context ) && 'vacant' === $pt_riding_context ) ? 'vacant' : 'mp';

$pt_r_code     = (string) $pt_riding['code'];
$pt_r_name     = (string) ( $pt_riding['name_en'] ?? '' );
$pt_r_prov     = (string) ( $pt_riding['province'] ?? '' );
$pt_r_pop      = isset( $pt_riding['population'] ) ? (int) $pt_riding['population'] : 0;
$pt_r_boundary = (string) ( $pt_riding['boundary'] ?? '' );
$pt_r_url      = ! empty( $pt_riding['url'] )
	? (string) $pt_riding['url']
	: ( class_exists( \PublicTech\Core\Ridings::class )
		? \PublicTech\Core\Ridings::url( $pt_r_code )
		: home_url( '/riding/' . $pt_r_code . '/' ) );

$pt_mp_row_val = '';
$pt_last_term  = null;

if ( 'mp' === $pt_riding_context ) {
	if ( $pt_riding_holder > 0 ) {
		$pt_holder_title = html_entity_decode( (string) get_the_title( $pt_riding_holder ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$pt_since        = '';
		if ( class_exists( \PublicTech\Core\Ridings::class ) ) {
			foreach ( \PublicTech\Core\Ridings::instance()->terms_for_riding( $pt_r_code ) as $pt_rt ) {
				if ( '' === (string) ( $pt_rt['end_date'] ?? '' ) && ! empty( $pt_rt['start_date'] ) ) {
					$pt_ts = strtotime( (string) $pt_rt['start_date'] );
					if ( false !== $pt_ts ) {
						$pt_since = date_i18n( 'F j, Y', $pt_ts );
					}
					break;
				}
			}
		}
		if ( '' !== $pt_holder_title ) {
			$pt_mp_row_val = '' !== $pt_since
				/* translators: 1: member name, 2: formatted start date */
				? sprintf( __( '%1$s, since %2$s', 'publictech-terminal' ), $pt_holder_title, $pt_since )
				: $pt_holder_title;
		}
	}
} else {
	$pt_mp_row_val = __( 'Vacant', 'publictech-terminal' );
	if ( class_exists( \PublicTech\Core\Ridings::class ) ) {
		$pt_last_term = \PublicTech\Core\Ridings::instance()->last_term( $pt_r_code );
	}
}

$pt_kv_rows = [
	[ __( 'Province', 'publictech-terminal' ), '' !== $pt_r_prov ? pt_lmia_prov( $pt_r_prov ) : '' ],
	[ __( 'Population (2021 census)', 'publictech-terminal' ), $pt_r_pop > 0 ? number_format_i18n( $pt_r_pop ) : '' ],
	[ __( 'Boundaries', 'publictech-terminal' ), $pt_r_boundary ],
	[ __( 'Riding code', 'publictech-terminal' ), $pt_r_code ],
	[ __( 'Member of Parliament', 'publictech-terminal' ), $pt_mp_row_val ],
];

$pt_lmia = class_exists( \PublicTech\Core\Lmia_Pages::class )
	? \PublicTech\Core\Lmia_Pages::instance()->riding( $pt_r_code )
	: null;
?>
<section id="riding" class="pt-riding" aria-labelledby="pt-riding-h" style="margin-top:18px;scroll-margin-top:80px">

	<div class="panel corner">
		<div class="hd">
			<h3 id="pt-riding-h">◇ <?php
				/* translators: %s: riding name */
				printf( esc_html__( 'Riding: %s', 'publictech-terminal' ), esc_html( $pt_r_name ) );
			?></h3>
			<span class="meta"><?php
				/* translators: %s: 5-digit riding code */
				printf( esc_html__( '2023 ORDER · %s', 'publictech-terminal' ), esc_html( $pt_r_code ) );
			?></span>
		</div>
		<div class="bd" style="font-size:12px;color:var(--ink-2);line-height:1.6">
			<?php if ( 'vacant' === $pt_riding_context ) : ?>
				<p style="margin:0;color:var(--ink-1)"><strong><?php esc_html_e( 'This seat is currently vacant.', 'publictech-terminal' ); ?></strong></p>
			<?php else : ?>
				<p style="margin:0"><?php esc_html_e( 'This section belongs to the riding, not to the member. It stays with the riding when its MP changes.', 'publictech-terminal' ); ?></p>
			<?php endif; ?>
			<?php
			$pt_r_summary = ( class_exists( \PublicTech\Core\Public_Summary::class ) && method_exists( \PublicTech\Core\Public_Summary::class, 'for_key' ) )
				? \PublicTech\Core\Public_Summary::for_key( 'riding:' . $pt_r_code )
				: '';
			if ( '' !== $pt_r_summary ) :
				?>
				<p style="margin:8px 0 0;color:var(--ink-1)"><?php echo esc_html( $pt_r_summary ); ?></p>
			<?php endif; ?>
		</div>
		<div class="kvs">
			<?php foreach ( $pt_kv_rows as $pt_row ) :
				if ( '' === trim( (string) $pt_row[1] ) ) {
					continue;
				}
				?>
				<div class="kv">
					<span class="k"><?php echo esc_html( $pt_row[0] ); ?></span>
					<span class="v"><?php echo esc_html( $pt_row[1] ); ?></span>
				</div>
			<?php endforeach; ?>
			<?php if ( 'vacant' === $pt_riding_context && is_array( $pt_last_term ) && ! empty( $pt_last_term['mp_name'] ) ) :
				$pt_last_name = (string) $pt_last_term['mp_name'];
				$pt_last_url  = (string) ( $pt_last_term['mp_url'] ?? '' );
				$pt_last_end  = '';
				if ( ! empty( $pt_last_term['end_date'] ) ) {
					$pt_end_ts = strtotime( (string) $pt_last_term['end_date'] );
					if ( false !== $pt_end_ts ) {
						$pt_last_end = date_i18n( 'F j, Y', $pt_end_ts );
					}
				}
				?>
				<div class="kv">
					<span class="k"><?php esc_html_e( 'Last represented by', 'publictech-terminal' ); ?></span>
					<span class="v">
						<?php
						if ( '' !== $pt_last_url ) {
							echo '<a style="color:var(--accent)" href="' . esc_url( $pt_last_url ) . '">' . esc_html( $pt_last_name ) . '</a>';
						} else {
							echo esc_html( $pt_last_name );
						}
						if ( '' !== $pt_last_end ) {
							/* translators: %s: formatted end date */
							echo esc_html( sprintf( __( ', until %s', 'publictech-terminal' ), $pt_last_end ) );
						}
						?>
					</span>
				</div>
			<?php endif; ?>
		</div>
		<div class="bd" style="font-size:11px;color:var(--ink-2);line-height:1.6">
			<p style="margin:0">
				<?php
				printf(
					/* translators: %s: linked permanent URL to the riding */
					esc_html__( 'Permanent link to this riding: %s. It always leads to the riding\'s current MP, or to this riding page while the seat is vacant.', 'publictech-terminal' ),
					'<a style="color:var(--accent)" href="' . esc_url( $pt_r_url ) . '">' . esc_html( 'govdata.ca/riding/' . $pt_r_code . '/' ) . '</a>'
				);
				?>
			</p>
		</div>
	</div>

	<div class="panel corner" style="margin-top:14px">
		<div class="hd">
			<h3>◇ <?php esc_html_e( 'Foreign worker approvals (LMIA)', 'publictech-terminal' ); ?></h3>
			<span class="meta">ESDC</span>
		</div>
		<div class="bd">
			<?php if ( is_array( $pt_lmia ) ) :
				$pt_lmia_full = array_map( 'intval', (array) ( $pt_lmia['full_years'] ?? [] ) );
				$pt_lmia_ly   = $pt_lmia_full ? max( $pt_lmia_full ) : 0;
				$pt_lmia_by   = (array) ( $pt_lmia['by_year'] ?? [] );
				$pt_lmia_ly_n = $pt_lmia_ly ? (int) ( ( (array) ( $pt_lmia_by[ (string) $pt_lmia_ly ] ?? [] ) )[0] ?? 0 ) : 0;
				$pt_lmia_pop  = $pt_r_pop > 0 ? $pt_r_pop : (int) ( $pt_lmia['pop'] ?? 0 );
				$pt_lmia_slug = '' !== (string) ( $pt_riding['lmia_slug'] ?? '' )
					? (string) $pt_riding['lmia_slug']
					: (string) ( $pt_lmia['slug'] ?? '' );
				$pt_lmia_url  = \PublicTech\Core\Lmia_Pages::riding_url( $pt_r_code, $pt_lmia_slug );
				?>
				<div class="kpis" style="margin-bottom:12px">
					<div class="kpi corner">
						<div class="lab"><?php esc_html_e( 'Positions approved since 2014', 'publictech-terminal' ); ?></div>
						<div class="val"><?php echo esc_html( pt_lmia_n( $pt_lmia['approved'] ?? 0 ) ); ?></div>
					</div>
					<?php if ( $pt_lmia_ly > 0 ) : ?>
						<div class="kpi">
							<div class="lab"><?php
								/* translators: %d: year */
								printf( esc_html__( 'Positions approved in %d', 'publictech-terminal' ), (int) $pt_lmia_ly );
							?></div>
							<div class="val"><?php echo esc_html( pt_lmia_n( $pt_lmia_ly_n ) ); ?></div>
						</div>
						<?php if ( $pt_lmia_pop > 0 ) : ?>
							<div class="kpi">
								<div class="lab"><?php
									/* translators: %d: year */
									printf( esc_html__( 'Per 1,000 residents, %d', 'publictech-terminal' ), (int) $pt_lmia_ly );
								?></div>
								<div class="val"><?php echo esc_html( pt_lmia_rate( $pt_lmia_ly_n * 1000 / $pt_lmia_pop ) ); ?></div>
							</div>
						<?php endif; ?>
					<?php endif; ?>
				</div>
				<p style="font-size:12px;margin:0">
					<a style="color:var(--accent)" href="<?php echo esc_url( $pt_lmia_url ); ?>"><?php
						/* translators: %s: riding name */
						printf( esc_html__( 'See every LMIA approval in %s →', 'publictech-terminal' ), esc_html( $pt_r_name ) );
					?></a>
				</p>
			<?php else : ?>
				<p class="dim" style="font-size:12px;margin:0"><?php esc_html_e( 'No foreign worker approval figures are available for this riding yet.', 'publictech-terminal' ); ?></p>
			<?php endif; ?>
		</div>
	</div>

	<?php
	$pt_riding_payload = class_exists( \PublicTech\Core\Riding_Cache::class )
		? \PublicTech\Core\Riding_Cache::instance()->report_by_number( $pt_r_code )
		: null;
	$pt_riding_label   = $pt_r_name;
	require PUBLICTECH_TERMINAL_DIR . 'parts/riding-spending.php';

	$pt_review_riding = $pt_r_code;
	require PUBLICTECH_TERMINAL_DIR . 'parts/postal-review-notice.php';
	?>

</section>
