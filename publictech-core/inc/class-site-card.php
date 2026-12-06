<?php
/**
 * Default social card (Open Graph and X/Twitter tags) on every page that does not print its own, so a page link
 * shared on X, Facebook, LinkedIn, Slack and the like shows a picture, not a plain link. MP pages
 * (MP_Social_Cards), saved charts (Chart_Snapshots) and share links (Share_Cards, /s/{code}/) keep their own cards.
 *
 * Title: the page title. Description: the page's public summary, else its excerpt, else the site line. Picture: the
 * branded default card (publictech-terminal/assets/img/share-default.png, 2400x1260).
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Site_Card {

	public const LINE = 'Canadian public data, in one place: federal grants, MPs, Hansard, bills and votes, immigration and aid.';

	public static function register(): void {
		add_action( 'wp_head', [ self::class, 'head' ], 5 );
	}

	public static function head(): void {
		// Shared query pages (/q/<code>/) print their own card tags (Shared_Queries::head).
		$is_shared_q = class_exists( Shared_Queries::class ) && '' !== (string) get_query_var( Shared_Queries::QV );
		if ( is_admin() || is_feed() || is_singular( [ 'member-parliament', 'user-chart' ] ) || Share_Cards::is_capture() || $is_shared_q ) {
			return;
		}
		if ( isset( $_GET['pt_raw_render'] ) || isset( $_GET['pt_snap_sig'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$id    = is_singular() ? (int) get_queried_object_id() : 0;
		$title = html_entity_decode( wp_get_document_title(), ENT_QUOTES );
		$desc  = $id ? Public_Summary::summary( $id ) : Public_Summary::current();
		if ( '' === $desc && $id && has_excerpt( $id ) ) {
			$desc = wp_strip_all_tags( get_the_excerpt( $id ) );
		}
		$desc = (string) apply_filters( 'publictech_site_card_description', $desc );
		if ( '' === $desc ) {
			$desc = self::LINE;
		}
		$desc  = mb_substr( trim( preg_replace( '/\s+/', ' ', $desc ) ), 0, 300 );
		$url   = $id ? (string) get_permalink( $id ) : home_url( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), PHP_URL_PATH ) );
		$image = Share_Cards::default_image();
		$m     = static fn( string $k, string $v, string $a = 'property' ) => '<meta ' . $a . '="' . esc_attr( $k ) . '" content="' . esc_attr( $v ) . '">' . "\n";
		echo $m( 'og:type', is_front_page() ? 'website' : 'article' ) . $m( 'og:site_name', 'govdata.ca' ) . $m( 'og:title', $title ) // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in $m
			. $m( 'og:description', $desc ) . $m( 'og:url', $url ) . $m( 'og:image', $image ) . $m( 'og:image:width', '2400' )
			. $m( 'og:image:height', '1260' ) . $m( 'og:image:alt', 'govdata.ca' )
			. $m( 'twitter:card', 'summary_large_image', 'name' ) . $m( 'twitter:title', $title, 'name' )
			. $m( 'twitter:description', $desc, 'name' ) . $m( 'twitter:image', $image, 'name' );
	}
}
