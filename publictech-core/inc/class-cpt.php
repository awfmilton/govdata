<?php
/**
 * Custom post types and taxonomies.
 *
 *  - member-parliament : one row per MP, indexed by FacetWP.
 *  - audit-flag        : human-filed data-quality flags. A flag points at one record (txn_id + schema) or, for a
 *                        problem in a whole file, at the dataset (dataset, publisher, source_url, resource).
 *                        Listed at /flags/; flag_state "resolved" takes it out of the open count.
 *  - forum-thread      : forum threads (acts as bbPress fallback if no forum plugin).
 *  - pt_workspace      : saved analysis workspaces.
 *  - user-chart        : user-authored Billboard.js chart definitions.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class CPT {
	private static ?self $instance = null;
	public static function instance(): self { return self::$instance ??= new self(); }

	private function __construct() {
		add_action( 'init', [ $this, 'register' ] );
		add_action( 'save_post_audit-flag', [ self::class, 'flush_flag_counts' ] );
		add_action( 'pre_get_posts', [ $this, 'flag_archive_query' ] );
	}

	/** Open human-filed flags: published audit-flag posts not marked resolved. Cached five minutes. */
	public static function open_flag_count(): int {
		$n = wp_cache_get( 'pt_count_flags', 'publictech' );
		if ( false === $n ) {
			$n = get_transient( 'pt_count_flags' );
		}
		if ( false === $n ) {
			$q = new \WP_Query( [
				'post_type'      => 'audit-flag',
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'meta_query'     => [
					'relation' => 'OR',
					[ 'key' => 'flag_state', 'compare' => 'NOT EXISTS' ],
					[ 'key' => 'flag_state', 'value' => 'resolved', 'compare' => '!=' ],
				],
			] );
			$n = (int) $q->found_posts;
			set_transient( 'pt_count_flags', $n, 5 * MINUTE_IN_SECONDS );
		}
		wp_cache_set( 'pt_count_flags', (int) $n, 'publictech', 5 * MINUTE_IN_SECONDS );
		return (int) $n;
	}

	public static function flush_flag_counts(): void {
		wp_cache_delete( 'pt_count_flags', 'publictech' );
		delete_transient( 'pt_count_flags' );
		delete_transient( 'pt_activity_feed' );
	}

	/** /flags/ lists every flag on one page, in the order filed. */
	public function flag_archive_query( \WP_Query $q ): void {
		if ( ! is_admin() && $q->is_main_query() && $q->is_post_type_archive( 'audit-flag' ) ) {
			$q->set( 'posts_per_page', 100 );
			$q->set( 'orderby', [ 'ID' => 'ASC' ] );
		}
	}

	public function register(): void {
		register_post_type( 'member-parliament', [
			'labels' => [
				'name'          => __( 'Members of Parliament', 'publictech-core' ),
				'singular_name' => __( 'Member', 'publictech-core' ),
				'add_new_item'  => __( 'Add Member', 'publictech-core' ),
			],
			'public'              => true,
			'show_in_rest'        => true,
			'has_archive'         => 'directory',
			'menu_icon'           => 'dashicons-groups',
			'supports'            => [ 'title', 'editor', 'thumbnail', 'custom-fields', 'excerpt' ],
			'rewrite'             => [ 'slug' => 'mp', 'with_front' => false ],
			'capability_type'     => 'post',
			'taxonomies'          => [ 'mp_party', 'mp_region', 'mp_committee' ],
			'show_in_graphql'     => false,
		] );

		register_post_type( 'audit-flag', [
			'labels'       => [ 'name' => __( 'Audit Flags', 'publictech-core' ), 'singular_name' => __( 'Audit Flag', 'publictech-core' ) ],
			'public'       => true,
			'show_in_rest' => true,
			'menu_icon'    => 'dashicons-flag',
			'supports'     => [ 'title', 'editor', 'author', 'custom-fields', 'excerpt' ],
			'has_archive'  => 'flags',
			'rewrite'      => [ 'slug' => 'flag', 'with_front' => false ],
		] );

		// Flag fields. txn_id + schema point at one record; dataset, publisher, source_url and resource point at a
		// whole published file when the problem is in the file itself. flag_state: open (default) or resolved.
		foreach ( [ 'txn_id', 'schema', 'dataset', 'publisher', 'source_url', 'resource', 'flag_state', 'filed_by' ] as $key ) {
			register_post_meta( 'audit-flag', $key, [
				'single'            => true,
				'type'              => 'string',
				'show_in_rest'      => true,
				'sanitize_callback' => 'source_url' === $key ? 'esc_url_raw' : 'sanitize_text_field',
				'auth_callback'     => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			] );
		}

		register_post_type( 'forum-thread', [
			'labels'       => [ 'name' => __( 'Forum Threads', 'publictech-core' ), 'singular_name' => __( 'Thread', 'publictech-core' ) ],
			'public'       => true,
			'show_in_rest' => true,
			// When bbPress is active it owns /forum/ through its root page; the
			// forum-thread CPT archive would conflict with that URL and block
			// bbPress from rendering. Disable the archive so bbPress wins.
			'has_archive'  => function_exists( 'bbpress' ) ? false : 'forum',
			'menu_icon'    => 'dashicons-format-chat',
			'supports'     => [ 'title', 'editor', 'author', 'comments', 'custom-fields' ],
			'rewrite'      => [ 'slug' => 'thread', 'with_front' => false ],
			'taxonomies'   => [ 'forum_category', 'forum_tag' ],
		] );

		register_post_type( 'pt_workspace', [
			'labels' => [
				'name'          => __( 'Workspaces',   'publictech-core' ),
				'singular_name' => __( 'Workspace',    'publictech-core' ),
				'add_new_item'  => __( 'New Workspace','publictech-core' ),
			],
			'public'              => true,
			'publicly_queryable'  => true,
			'show_in_rest'        => true,
			'menu_icon'           => 'dashicons-portfolio',
			'supports'            => [ 'title', 'editor', 'author', 'thumbnail', 'custom-fields' ],
			'has_archive'         => 'workspaces',
			'rewrite'             => [ 'slug' => 'workspace', 'with_front' => false ],
			'capability_type'     => 'post',
		] );

		register_post_type( 'user-chart', [
			'labels' => [
				'name'          => __( 'User Charts',  'publictech-core' ),
				'singular_name' => __( 'Chart',         'publictech-core' ),
				'add_new_item'  => __( 'New Chart',     'publictech-core' ),
			],
			'public'              => true,
			'publicly_queryable'  => true,
			'show_in_rest'        => true,
			'menu_icon'           => 'dashicons-chart-pie',
			'supports'            => [ 'title', 'editor', 'author', 'excerpt', 'custom-fields' ],
			'has_archive'         => 'charts',
			'rewrite'             => [ 'slug' => 'chart', 'with_front' => false ],
			'capability_type'     => 'post',
			'taxonomies'          => [ 'chart_kind' ],
			'show_in_graphql'     => false,
		] );

		// Chart spec/source/counters exposed via REST so the builder UI can
		// hydrate without ad-hoc endpoints. Author-scoped auth is enforced
		// per-post by the auth_callback below.
		$owner_only = static function ( $allowed, $meta_key, $post_id ) {
			return current_user_can( 'edit_post', $post_id );
		};
		$reader_ok = '__return_true';
		foreach ( [
			'pt_spec'   => [ 'type' => 'string',  'auth' => $owner_only, 'show_in_rest' => true ],
			'pt_source' => [ 'type' => 'string',  'auth' => $owner_only, 'show_in_rest' => true ],
			'pt_views'  => [ 'type' => 'integer', 'auth' => $reader_ok,  'show_in_rest' => true ],
			'pt_forks'  => [ 'type' => 'integer', 'auth' => $reader_ok,  'show_in_rest' => true ],
		] as $key => $args ) {
			register_post_meta( 'user-chart', $key, [
				'single'        => true,
				'type'          => $args['type'],
				'show_in_rest'  => $args['show_in_rest'],
				'auth_callback' => $args['auth'],
			] );
		}

		// Structured workspace meta — saved query IDs, pinned chart IDs,
		// collaborator user IDs. Exposed via REST so the builder UI can
		// read/write without ad-hoc endpoints. Auth check is post-level.
		foreach ( [
			'pt_saved_query_ids' => [ 'type' => 'array', 'show_in_rest' => [ 'schema' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ] ] ],
			'pt_pinned_chart_ids'=> [ 'type' => 'array', 'show_in_rest' => [ 'schema' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ] ] ],
			'pt_collaborator_ids'=> [ 'type' => 'array', 'show_in_rest' => [ 'schema' => [ 'type' => 'array', 'items' => [ 'type' => 'integer' ] ] ] ],
		] as $key => $args ) {
			register_post_meta( 'pt_workspace', $key, array_merge( [
				'single'       => true,
				'show_in_rest' => true,
				'auth_callback' => static function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			], $args ) );
		}

		register_taxonomy( 'mp_party',       'member-parliament', $this->tax_args( __( 'Party',     'publictech-core' ), 'party' ) );
		register_taxonomy( 'mp_region',      'member-parliament', $this->tax_args( __( 'Region',    'publictech-core' ), 'region' ) );
		register_taxonomy( 'mp_committee',   'member-parliament', $this->tax_args( __( 'Committee', 'publictech-core' ), 'committee' ) );
		register_taxonomy( 'forum_category', 'forum-thread',      $this->tax_args( __( 'Category',  'publictech-core' ), 'forum-cat', true ) );
		register_taxonomy( 'forum_tag',      'forum-thread',      $this->tax_args( __( 'Tag',       'publictech-core' ), 'forum-tag', false ) );
		register_taxonomy( 'chart_kind',     'user-chart',        $this->tax_args( __( 'Chart Kind','publictech-core' ), 'chart-kind', false ) );
	}

	private function tax_args( string $label, string $slug, bool $hierarchical = false ): array {
		return [
			'labels'            => [ 'name' => $label ],
			'public'            => true,
			'hierarchical'      => $hierarchical,
			'show_in_rest'      => true,
			'show_admin_column' => true,
			'rewrite'           => [ 'slug' => $slug ],
		];
	}
}
