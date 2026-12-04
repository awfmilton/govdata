<?php
/**
 * The site's main menu as JSON, for hansard.govdata.ca: its pages draw the same header as www.govdata.ca, so a menu
 * edit in WordPress (Appearance > Menus, location "Primary Terminal Tabs") shows there too.
 *
 *   GET /wp-json/publictech/v1/site-nav  ->  {"items":[{"title","url","children":[...]}]}
 *
 * Public, read-only, cached by browsers and proxies for an hour. Cross-origin reads are allowed for exactly
 * https://hansard.govdata.ca.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Site_Nav {

	public const ORIGIN = 'https://hansard.govdata.ca';

	public static function register(): void {
		add_action( 'rest_api_init', static function () {
			register_rest_route( PUBLICTECH_CORE_REST_NS, '/site-nav', [
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ self::class, 'get' ],
			] );
		} );
		add_filter( 'rest_pre_serve_request', [ self::class, 'cors' ], 20, 4 );
		add_action( 'wp_update_nav_menu', static fn() => delete_transient( 'pt_site_nav' ) );
	}

	/** @return list<array{title:string,url:string,children:list<array{title:string,url:string}>}> */
	public static function items(): array {
		$cached = get_transient( 'pt_site_nav' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$locs = get_nav_menu_locations();
		$menu = isset( $locs['primary'] ) ? wp_get_nav_menu_items( $locs['primary'] ) : [];
		$tree = [];
		$byid = [];
		foreach ( (array) $menu as $m ) {
			$node = [ 'title' => wp_strip_all_tags( html_entity_decode( (string) $m->title, ENT_QUOTES ) ), 'url' => esc_url_raw( (string) $m->url ), 'children' => [] ];
			if ( (int) $m->menu_item_parent && isset( $byid[ (int) $m->menu_item_parent ] ) ) {
				$byid[ (int) $m->menu_item_parent ]['children'][] = [ 'title' => $node['title'], 'url' => $node['url'] ];
			} elseif ( ! (int) $m->menu_item_parent ) {
				$tree[ (int) $m->ID ] = $node;
				$byid[ (int) $m->ID ] = &$tree[ (int) $m->ID ];
			}
		}
		$out = array_values( array_map( static fn( $n ) => $n, $tree ) );
		set_transient( 'pt_site_nav', $out, HOUR_IN_SECONDS );
		return $out;
	}

	public static function get(): \WP_REST_Response {
		$r = new \WP_REST_Response( [ 'items' => self::items() ] );
		$r->header( 'Cache-Control', 'public, max-age=3600' );
		return $r;
	}

	public static function cors( $served, $result, $request, $server ) {
		if ( ! $request instanceof \WP_REST_Request || '/' . PUBLICTECH_CORE_REST_NS . '/site-nav' !== $request->get_route() ) {
			return $served;
		}
		foreach ( [ 'Access-Control-Allow-Origin', 'Access-Control-Allow-Methods', 'Access-Control-Allow-Headers', 'Access-Control-Allow-Credentials' ] as $h ) {
			header_remove( $h );
		}
		header( 'Vary: Origin', false );
		if ( isset( $_SERVER['HTTP_ORIGIN'] ) && self::ORIGIN === (string) wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) {
			header( 'Access-Control-Allow-Origin: ' . self::ORIGIN );
			header( 'Access-Control-Allow-Methods: GET' );
		}
		return $served;
	}
}
