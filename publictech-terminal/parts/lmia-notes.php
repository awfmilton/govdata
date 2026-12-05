<?php
/**
 * Notes and sources panel shared by the foreign worker approvals (LMIA) pages.
 *
 * Expects: $pt_lmia_s (summary payload or []), $pt_lmia_extra (list of extra sentences, optional),
 * $pt_lmia_mail (mailto: URL for corrections).
 *
 * @package PublicTech\Terminal
 */

defined( 'ABSPATH' ) || exit;

use PublicTech\Core\Lmia_Pages;

$pt_ls    = (array) ( $pt_lmia_s ?? [] );
$pt_lc    = (array) ( $pt_ls['counts'] ?? [] );
$pt_ldate = substr( (string) ( $pt_ls['generated_at'] ?? gmdate( 'Y-m-d' ) ), 0, 10 );
$pt_dups  = array_values( array_filter( (array) ( $pt_ls['files'] ?? [] ), static fn( $f ) => 'duplicate' === ( $f['status'] ?? '' ) ) );
$pt_tiles = Lmia_Pages::tiles();
?>
<div class="panel corner" id="lmia-notes" style="margin-bottom:14px">
	<div class="hd"><h3>◇ <?php esc_html_e( 'What these numbers are, and sources', 'publictech-terminal' ); ?></h3><span class="meta"><?php esc_html_e( 'ESDC EMPLOYER LISTS', 'publictech-terminal' ); ?></span></div>
	<div class="bd">
		<h4 class="pt-lmia-h4"><?php esc_html_e( 'What an LMIA is, and is not', 'publictech-terminal' ); ?></h4>
		<ul class="pt-cty-note pt-cty-list" style="margin-top:0">
			<li><?php esc_html_e( 'A Labour Market Impact Assessment (LMIA) is a decision by Employment and Social Development Canada (ESDC) on a request from an employer to hire a temporary foreign worker. A positive LMIA (shown here as approved) lets the employer offer the job to a foreign worker. A negative LMIA (refused) means ESDC decided the job should not go to a foreign worker.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'The numbers are positions, not people. An approval is permission to hire, not a count of workers who arrived. The worker still needs a work permit from Immigration, Refugees and Citizenship Canada. Some approved positions are never filled, and one worker can fill a position approved more than once.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'The lists cover the Temporary Foreign Worker Program only. People who work in Canada without an LMIA, for example under the International Mobility Program or as students, are not in them.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'Streams are ESDC\'s categories: high-wage and low-wage (by the job\'s wage compared with the provincial median), primary agriculture, Global Talent, and permanent residence only (jobs offered to support an application for permanent residence). The 2014 to 2016 files do not give a stream.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'The address is the one ESDC published for the employer. It can be a head office rather than the place where the work is done.', 'publictech-terminal' ); ?></li>
		</ul>
		<h4 class="pt-lmia-h4"><?php esc_html_e( 'Problems in the ESDC files, and how they are handled', 'publictech-terminal' ); ?></h4>
		<ul class="pt-cty-note pt-cty-list" style="margin-top:0">
			<li><?php esc_html_e( 'ESDC published 2014, 2015 and 2016 as one file per year, and January to June 2017 as one file. Those periods cannot be split into quarters.', 'publictech-terminal' ); ?></li>
			<?php foreach ( $pt_dups as $pt_d ) : $pt_orig = preg_match( '/(\d{4}(?:Q[1-4]|H1)?) file/', (string) ( $pt_d['note'] ?? '' ), $pt_m ) ? pt_lmia_period( $pt_m[1] ) : __( 'an earlier quarter', 'publictech-terminal' ); ?>
				<li><?php echo esc_html( sprintf( __( 'ESDC\'s list of %1$s LMIAs for %2$s is a byte for byte copy of its list for %3$s. It was not loaded, so %2$s has no %1$s LMIAs here, rather than counting the %3$s ones twice.', 'publictech-terminal' ), 'negative' === $pt_d['outcome'] ? __( 'refused', 'publictech-terminal' ) : __( 'approved', 'publictech-terminal' ), pt_lmia_period( (string) $pt_d['period'] ), $pt_orig ) ); ?></li>
			<?php endforeach; ?>
			<li><?php esc_html_e( 'ESDC spells the same employer in different ways. Names are matched after removing capitals, accents, punctuation, legal endings (Inc., Ltd., Ltée) and store numbers. Two different businesses with the same name are therefore combined, and a business that changed its name appears twice.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'Some postal codes in the files are cut short to their first 3 characters (the postal area). Those employers are placed at the centre of the postal area, and in the riding that holds most of it.', 'publictech-terminal' ); ?></li>
			<?php if ( $pt_lc ) : ?>
				<li><?php echo esc_html( sprintf( __( 'ESDC lists employers with an address outside Canada under a province heading. They are counted in the Canada total but in no province or riding (%s approved positions in all years).', 'publictech-terminal' ), pt_lmia_n( $pt_lc['foreign_approved'] ?? 0 ) ) ); ?></li>
				<li><?php echo esc_html( sprintf( __( '%1$s rows (%2$s approved positions) have no postal code that can be placed, so they are in the Canada and province totals but in no riding and not on the map.', 'publictech-terminal' ), pt_lmia_n( $pt_lc['no_riding_rows'] ?? 0 ), pt_lmia_n( $pt_lc['no_riding_approved'] ?? 0 ) ) ); ?></li>
			<?php endif; ?>
			<li><?php esc_html_e( 'Rows ESDC adds as totals ("Total", "Other employers") are left out.', 'publictech-terminal' ); ?></li>
		</ul>
		<h4 class="pt-lmia-h4"><?php esc_html_e( 'Ridings and rates', 'publictech-terminal' ); ?></h4>
		<ul class="pt-cty-note pt-cty-list" style="margin-top:0">
			<li><?php esc_html_e( 'Ridings are the 343 federal ridings of the 2023 Representation Order, for every year shown, including years before those boundaries were used. An employer\'s riding comes from its postal code (Statistics Canada\'s postal code to riding file); a postal code that crosses riding lines is counted where most of its people live.', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'Rates are approved positions per 1,000 residents, using each riding\'s 2021 census population. The number of people employed in each riding would be a better base, but Statistics Canada\'s download service for census tables by riding refused our requests, so total population is used instead. A riding with many employers and few residents (a downtown or an industrial area) has a high rate for that reason alone.', 'publictech-terminal' ); ?></li>
		</ul>
		<h4 class="pt-lmia-h4"><?php esc_html_e( 'Sole proprietors', 'publictech-terminal' ); ?></h4>
		<p class="pt-cty-note" style="margin-top:0"><?php echo esc_html( sprintf( __( 'Some employers are people who run a business under their own name (%s are marked as such). They are shown by name, because ESDC publishes them by name. They are placed on the map at the centre of their postal area (the first 3 characters of the postal code), not at their address, and their pages are not offered to search engines.', 'publictech-terminal' ), pt_lmia_n( $pt_lc['sole_proprietors'] ?? null ) ) ); ?></p>
		<?php foreach ( (array) ( $pt_lmia_extra ?? [] ) as $pt_x ) : ?>
			<p class="pt-cty-note"><?php echo esc_html( (string) $pt_x ); ?></p>
		<?php endforeach; ?>
		<h4 class="pt-lmia-h4"><?php esc_html_e( 'Corrections', 'publictech-terminal' ); ?></h4>
		<p class="pt-cty-note" style="margin-top:0"><?php esc_html_e( 'If something here is wrong, for example two employers combined that should not be, or a business placed in the wrong riding, please email', 'publictech-terminal' ); ?> <a href="<?php echo esc_url( (string) ( $pt_lmia_mail ?? Lmia_Pages::mailto( 'LMIA pages: correction' ) ), [ 'mailto' ] ); ?>"><?php echo esc_html( Lmia_Pages::MAIL ); ?></a>. <?php esc_html_e( 'Nothing you send is stored on this site.', 'publictech-terminal' ); ?></p>
		<h4 class="pt-lmia-h4"><?php esc_html_e( 'Sources', 'publictech-terminal' ); ?></h4>
		<ul class="pt-cty-note pt-cty-list" style="margin-top:0">
			<li><a href="https://open.canada.ca/data/en/dataset/90fed587-1364-4f33-a9ee-208181dc0b97" rel="noopener"><?php esc_html_e( 'Temporary Foreign Worker Program: Positive Labour Market Impact Assessment (LMIA) Employers List', 'publictech-terminal' ); ?></a>, <?php esc_html_e( 'ESDC', 'publictech-terminal' ); ?></li>
			<li><a href="https://open.canada.ca/data/en/dataset/f82f66f2-a22b-4511-bccf-e1d74db39ae5" rel="noopener"><?php esc_html_e( 'Temporary Foreign Worker Program: Negative Labour Market Impact Assessment (LMIA) Employers List', 'publictech-terminal' ); ?></a>, <?php esc_html_e( 'ESDC', 'publictech-terminal' ); ?></li>
			<li><a href="https://open.canada.ca/data/en/dataset/18bf3ea7-1940-46ec-af52-9ba3f77ed708" rel="noopener"><?php esc_html_e( 'Federal Electoral Districts, 2023', 'publictech-terminal' ); ?></a>, <?php esc_html_e( 'Elections Canada (riding boundaries)', 'publictech-terminal' ); ?></li>
			<li><a href="https://laws-lois.justice.gc.ca/eng/regulations/SI-2023-57/" rel="noopener"><?php esc_html_e( 'Representation Order, 2023 (SI/2023-57)', 'publictech-terminal' ); ?></a>, <?php esc_html_e( 'riding populations from the 2021 census', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'Postal code to federal riding file (2023 boundaries), Statistics Canada; postal code locations from GeoNames (CC BY 4.0)', 'publictech-terminal' ); ?></li>
			<li><?php esc_html_e( 'Base map: Protomaps, from OpenStreetMap data (© OpenStreetMap contributors, ODbL); map fonts Noto Sans (SIL Open Font License) and icons from Protomaps basemap assets (MIT License), served from this site', 'publictech-terminal' ); ?><?php if ( ! empty( $pt_tiles['built_at'] ) ) : ?>. <?php echo esc_html( sprintf( __( 'Map tiles built %s.', 'publictech-terminal' ), substr( (string) $pt_tiles['built_at'], 0, 10 ) ) ); ?><?php endif; ?></li>
		</ul>
		<p class="pt-cty-note pt-imm-credit">
			<?php echo esc_html( sprintf( __( 'Source: govdata.ca, Foreign worker approvals (LMIA), retrieved %s', 'publictech-terminal' ), $pt_ldate ) ); ?>.
			<?php esc_html_e( 'Contains information licensed under the Open Government Licence - Canada (ESDC, Elections Canada, Statistics Canada).', 'publictech-terminal' ); ?>
			<a href="https://open.canada.ca/en/open-government-licence-canada" rel="noopener"><?php esc_html_e( 'Licence', 'publictech-terminal' ); ?></a> ·
			<a href="<?php echo esc_url( home_url( '/attribution/' ) ); ?>"><?php esc_html_e( 'How to credit this data', 'publictech-terminal' ); ?></a>
		</p>
	</div>
</div>
