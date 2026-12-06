<?php
/**
 * Staff review queue and decision handler for bill immigration labels.
 *
 * Route:
 *   /bills/review/   staff-only queue of AI-assisted and human-reviewed immigration labels (template bills-review.php)
 *
 * Writes run exclusively over admin-post.php (action pt_bill_label, logged-in users with edit_others_posts and a
 * valid nonce). Every review decision updates bill_insights in a single transaction, preserves the AI's original
 * label in imm_ai_stance and imm_ai_direction, appends an audit row to bill_label_reviews, and purges cached bill
 * payloads.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Bill_Labels {

	public const QV              = 'pt_bills_review';
	public const CAP             = 'edit_others_posts';
	public const ACTION          = 'pt_bill_label';
	public const NONCE           = 'pt_bill_label';
	public const STANCES         = [ 'expands', 'restricts', 'mixed', 'procedural', 'unrelated' ];
	public const DIRECTIONS      = [ 'increase', 'decrease', 'both', 'none' ];
	public const DECISIONS       = [ 'confirm', 'change', 'remove' ];
	public const PER_PAGE        = 25;
	public const NOTE_MAX        = 500;
	public const REWRITE_VERSION = '1';

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'init', [ $this, 'register_rewrites' ] );
		add_filter( 'query_vars', [ $this, 'add_query_vars' ] );
		add_action( 'template_redirect', [ $this, 'resolve' ], 5 );
		add_filter( 'template_include', [ $this, 'template' ] );
		add_filter( 'wp_robots', [ $this, 'robots' ] );
		add_filter( 'document_title_parts', [ $this, 'title' ] );
		add_filter( 'redirect_canonical', [ $this, 'no_canonical_guess' ] );
		add_filter( 'publictech_force_assets', [ $this, 'force_assets' ] );
		add_filter( 'body_class', [ $this, 'body_class' ] );
		add_filter( 'publictech_gate_is_data_page', [ $this, 'not_data_page' ], 20 );
		add_action( 'admin_post_' . self::ACTION, [ $this, 'handle' ] );
	}

	/* ------------------------------------------------------------------ routing */

	public static function is_review(): bool {
		return function_exists( 'get_query_var' ) && '1' === (string) get_query_var( self::QV );
	}

	/**
	 * Build the review page URL with optional non-empty query arguments.
	 *
	 * @param array<string,mixed> $args Query arguments.
	 */
	public static function url( array $args = [] ): string {
		$base  = home_url( '/bills/review/' );
		$clean = [];
		foreach ( $args as $k => $v ) {
			if ( null !== $v && '' !== (string) $v ) {
				$clean[ $k ] = $v;
			}
		}
		if ( ! $clean ) {
			return $base;
		}
		return function_exists( 'add_query_arg' )
			? (string) add_query_arg( $clean, $base )
			: $base . '?' . http_build_query( $clean );
	}

	public function add_query_vars( array $vars ): array {
		$vars[] = self::QV;
		return $vars;
	}

	public function register_rewrites(): void {
		add_rewrite_rule( '^bills/review/?$', 'index.php?' . self::QV . '=1', 'top' );
		if ( get_option( 'pt_bill_labels_rewrite_v' ) !== self::REWRITE_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'pt_bill_labels_rewrite_v', self::REWRITE_VERSION, false );
		}
	}

	public function resolve(): void {
		if ( ! self::is_review() ) {
			return;
		}
		nocache_headers();
		if ( ! is_user_logged_in() ) {
			auth_redirect();
			exit;
		}
		if ( ! current_user_can( self::CAP ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			return;
		}
		$path       = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$canon_path = (string) wp_parse_url( self::url(), PHP_URL_PATH );
		if ( rawurldecode( $path ) !== $canon_path ) {
			$qs = (string) ( $_SERVER['QUERY_STRING'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			wp_safe_redirect( self::url() . ( '' !== $qs ? '?' . $qs : '' ), 301 );
			exit;
		}
	}

	public function template( string $template ): string {
		if ( self::is_review() && is_user_logged_in() && current_user_can( self::CAP ) ) {
			return locate_template( 'bills-review.php' ) ?: $template;
		}
		return $template;
	}

	public function robots( array $robots ): array {
		if ( self::is_review() ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
			unset( $robots['index'], $robots['follow'], $robots['max-image-preview'] );
		}
		return $robots;
	}

	public function title( array $parts ): array {
		if ( self::is_review() && is_user_logged_in() && current_user_can( self::CAP ) ) {
			$parts['title'] = __( 'Immigration label review', 'publictech-core' );
		}
		return $parts;
	}

	public function no_canonical_guess( $url ) {
		return self::is_review() ? false : $url;
	}

	public function force_assets( bool $force ): bool {
		return $force || self::is_review();
	}

	public function body_class( array $classes ): array {
		if ( self::is_review() && is_user_logged_in() && current_user_can( self::CAP ) ) {
			$classes[] = 'pt-country-page';
			$classes[] = 'pt-imm-page';
			$classes[] = 'pt-bills-page';
			$classes[] = 'pt-bills-review-page';
		}
		return $classes;
	}

	public function not_data_page( bool $is_data ): bool {
		return self::is_review() ? false : $is_data;
	}

	/* ------------------------------------------------------------------ validation */

	/**
	 * Pure validator for a review form submission.
	 *
	 * @param array<string,mixed> $in Raw input (bill_id, decision, stance, direction, note).
	 * @return array{bill_id:int,decision:string,stance:?string,direction:?string,note:string}|\WP_Error
	 */
	public static function validate( array $in ): array|\WP_Error {
		$raw_id  = $in['bill_id'] ?? 0;
		$bill_id = ( is_int( $raw_id ) || ( is_string( $raw_id ) && preg_match( '/^\d+$/', trim( $raw_id ) ) ) ) ? (int) $raw_id : 0;
		if ( $bill_id <= 0 ) {
			return new \WP_Error( 'bad_bill_id', __( 'Invalid bill ID.', 'publictech-core' ) );
		}

		$decision = is_string( $in['decision'] ?? null ) ? strtolower( trim( $in['decision'] ) ) : '';
		if ( ! in_array( $decision, self::DECISIONS, true ) ) {
			return new \WP_Error( 'bad_decision', __( 'Choose confirm, change or remove.', 'publictech-core' ) );
		}

		$stance    = null;
		$direction = null;
		if ( 'change' === $decision ) {
			$stance = is_string( $in['stance'] ?? null ) ? strtolower( trim( $in['stance'] ) ) : '';
			if ( ! in_array( $stance, self::STANCES, true ) ) {
				return new \WP_Error( 'bad_stance', __( 'Choose a valid immigration stance.', 'publictech-core' ) );
			}
			$direction = is_string( $in['direction'] ?? null ) ? strtolower( trim( $in['direction'] ) ) : '';
			if ( ! in_array( $direction, self::DIRECTIONS, true ) ) {
				return new \WP_Error( 'bad_direction', __( 'Choose a valid immigration direction.', 'publictech-core' ) );
			}
		}

		$raw_note = is_string( $in['note'] ?? null ) ? $in['note'] : '';
		$note     = trim( sanitize_textarea_field( $raw_note ) );
		if ( mb_strlen( $note, 'UTF-8' ) > self::NOTE_MAX ) {
			$note = mb_substr( $note, 0, self::NOTE_MAX, 'UTF-8' );
		}

		return [
			'bill_id'   => $bill_id,
			'decision'  => $decision,
			'stance'    => $stance,
			'direction' => $direction,
			'note'      => $note,
		];
	}

	/* ------------------------------------------------------------------ queue */

	/**
	 * Fetch one page of the label review queue.
	 *
	 * @param string $status 'pending', 'reviewed', or 'all'.
	 * @param int    $page   1-based page number.
	 * @return array{
	 *   rows:list<array<string,mixed>>,
	 *   total:int,
	 *   page:int,
	 *   pages:int,
	 *   counts:array{pending:int,reviewed:int},
	 *   schema_missing?:bool
	 * }
	 */
	public function queue( string $status = 'pending', int $page = 1 ): array {
		$status = in_array( $status, [ 'pending', 'reviewed', 'all' ], true ) ? $status : 'pending';
		$page   = max( 1, $page );

		$empty = [
			'rows'           => [],
			'total'          => 0,
			'page'           => $page,
			'pages'          => 1,
			'counts'         => [ 'pending' => 0, 'reviewed' => 0 ],
			'schema_missing' => false,
		];

		if ( ! class_exists( Bills_DB::class ) || ! Bills_DB::is_configured() ) {
			return $empty;
		}

		try {
			$pdo = Multi_DB::instance()->connection( Bills_DB::ALIAS )->pdo();

			$counts_st = $pdo->prepare(
				'SELECT
					SUM(CASE WHEN i.imm_reviewed = 0 AND i.imm_stance IS NOT NULL THEN 1 ELSE 0 END) AS pending,
					SUM(CASE WHEN i.imm_reviewed = 1 THEN 1 ELSE 0 END) AS reviewed
				 FROM bills b
				 JOIN bill_insights i ON i.bill_id = b.id'
			);
			$counts_st->execute();
			$c              = $counts_st->fetch( \PDO::FETCH_ASSOC ) ?: [];
			$pending_count  = (int) ( $c['pending'] ?? 0 );
			$reviewed_count = (int) ( $c['reviewed'] ?? 0 );

			if ( 'pending' === $status ) {
				$where = 'i.imm_reviewed = 0 AND i.imm_stance IS NOT NULL';
				$total = $pending_count;
			} elseif ( 'reviewed' === $status ) {
				$where = 'i.imm_reviewed = 1';
				$total = $reviewed_count;
			} else {
				$where = '(i.imm_reviewed = 1 OR i.imm_stance IS NOT NULL)';
				$total = $pending_count + $reviewed_count;
			}

			$pages  = max( 1, (int) ceil( $total / self::PER_PAGE ) );
			$page   = min( $page, $pages );
			$limit  = (int) self::PER_PAGE;
			$offset = (int) ( ( $page - 1 ) * self::PER_PAGE );

			$schema_missing = false;
			$raw_rows       = [];
			if ( $total > 0 ) {
				try {
					$st = $pdo->prepare(
						"SELECT b.id AS bill_id, b.slug, b.number, b.session_code,
								COALESCE(NULLIF(b.title_short, ''), b.title_long) AS title,
								b.outcome,
								i.ai_summary, i.ai_intent,
								i.imm_stance, i.imm_direction, i.imm_evidence, i.imm_method,
								i.imm_reviewed, i.imm_reviewed_at,
								i.imm_reviewer, i.imm_review_note, i.imm_ai_stance, i.imm_ai_direction
						 FROM bills b
						 JOIN bill_insights i ON i.bill_id = b.id
						 WHERE {$where}
						 ORDER BY i.imm_reviewed ASC, b.introduced DESC, b.id DESC
						 LIMIT {$limit} OFFSET {$offset}"
					);
					$st->execute();
					$raw_rows = $st->fetchAll( \PDO::FETCH_ASSOC );
				} catch ( \PDOException $e ) {
					$schema_missing = true;
					$st             = $pdo->prepare(
						"SELECT b.id AS bill_id, b.slug, b.number, b.session_code,
								COALESCE(NULLIF(b.title_short, ''), b.title_long) AS title,
								b.outcome,
								i.ai_summary, i.ai_intent,
								i.imm_stance, i.imm_direction, i.imm_evidence, i.imm_method,
								i.imm_reviewed, i.imm_reviewed_at
						 FROM bills b
						 JOIN bill_insights i ON i.bill_id = b.id
						 WHERE {$where}
						 ORDER BY i.imm_reviewed ASC, b.introduced DESC, b.id DESC
						 LIMIT {$limit} OFFSET {$offset}"
					);
					$st->execute();
					$raw_rows = $st->fetchAll( \PDO::FETCH_ASSOC );
				}
			}

			$history = [];
			if ( $raw_rows ) {
				$bill_ids = array_map( static fn( $r ) => (int) $r['bill_id'], $raw_rows );
				$in       = implode( ',', array_fill( 0, count( $bill_ids ), '?' ) );
				try {
					$hs = $pdo->prepare(
						"SELECT bill_id, decision, old_stance, old_direction, new_stance, new_direction, note, reviewer, at
						 FROM bill_label_reviews
						 WHERE bill_id IN ({$in})
						 ORDER BY at DESC, id DESC"
					);
					$hs->execute( $bill_ids );
					foreach ( $hs->fetchAll( \PDO::FETCH_ASSOC ) as $h ) {
						$bid = (int) $h['bill_id'];
						if ( count( $history[ $bid ] ?? [] ) < 5 ) {
							$history[ $bid ][] = [
								'decision'      => (string) $h['decision'],
								'old_stance'    => null !== $h['old_stance'] ? (string) $h['old_stance'] : '',
								'old_direction' => null !== $h['old_direction'] ? (string) $h['old_direction'] : '',
								'new_stance'    => null !== $h['new_stance'] ? (string) $h['new_stance'] : '',
								'new_direction' => null !== $h['new_direction'] ? (string) $h['new_direction'] : '',
								'note'          => null !== $h['note'] ? (string) $h['note'] : '',
								'reviewer'      => (string) $h['reviewer'],
								'at'            => (string) $h['at'],
							];
						}
					}
				} catch ( \PDOException $e ) {
					$schema_missing = true;
				}
			}

			$rows = [];
			foreach ( $raw_rows as $r ) {
				$bid    = (int) $r['bill_id'];
				$slug   = (string) $r['slug'];
				$rows[] = [
					'bill_id'       => $bid,
					'slug'          => $slug,
					'number'        => (string) $r['number'],
					'session'       => (string) $r['session_code'],
					'title'         => (string) ( $r['title'] ?? '' ),
					'url'           => class_exists( Bill_Pages::class ) ? Bill_Pages::url( $slug ) : home_url( '/bill/' . $slug . '/' ),
					'outcome_label' => class_exists( Bill_Pages::class ) ? Bill_Pages::outcome_label( (string) ( $r['outcome'] ?? '' ) ) : (string) ( $r['outcome'] ?? '' ),
					'ai_summary'    => (string) ( $r['ai_summary'] ?? '' ),
					'ai_intent'     => (string) ( $r['ai_intent'] ?? '' ),
					'stance'        => null !== $r['imm_stance'] ? (string) $r['imm_stance'] : '',
					'direction'     => null !== $r['imm_direction'] ? (string) $r['imm_direction'] : '',
					'evidence'      => (string) ( $r['imm_evidence'] ?? '' ),
					'method'        => (string) ( $r['imm_method'] ?? '' ),
					'reviewed'      => ! empty( $r['imm_reviewed'] ),
					'reviewed_at'   => (string) ( $r['imm_reviewed_at'] ?? '' ),
					'reviewer'      => (string) ( $r['imm_reviewer'] ?? '' ),
					'note'          => (string) ( $r['imm_review_note'] ?? '' ),
					'ai_stance'     => (string) ( $r['imm_ai_stance'] ?? '' ),
					'ai_direction'  => (string) ( $r['imm_ai_direction'] ?? '' ),
					'history'       => $history[ $bid ] ?? [],
				];
			}

			return [
				'rows'           => $rows,
				'total'          => $total,
				'page'           => $page,
				'pages'          => $pages,
				'counts'         => [ 'pending' => $pending_count, 'reviewed' => $reviewed_count ],
				'schema_missing' => $schema_missing,
			];
		} catch ( \Throwable $e ) {
			error_log( '[publictech] bill labels queue: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return $empty;
		}
	}

	/* ------------------------------------------------------------------ write */

	/**
	 * Record a staff review decision in a single database transaction.
	 *
	 * @param array{bill_id:int,decision:string,stance:?string,direction:?string,note:string} $v Validated input.
	 */
	public function decide( array $v, int $user_id, string $reviewer ): true|\WP_Error {
		$bill_id  = (int) ( $v['bill_id'] ?? 0 );
		$decision = (string) ( $v['decision'] ?? '' );
		$reviewer = mb_substr( trim( $reviewer ), 0, 100, 'UTF-8' );
		$note_str = mb_substr( trim( (string) ( $v['note'] ?? '' ) ), 0, self::NOTE_MAX, 'UTF-8' );
		$note_db  = '' !== $note_str ? $note_str : null;

		$pdo  = null;
		$slug = '';
		try {
			$pdo = Multi_DB::instance()->connection( Bills_DB::ALIAS )->pdo();
			$pdo->beginTransaction();

			$st = $pdo->prepare(
				'SELECT b.slug, i.*
				 FROM bill_insights i
				 JOIN bills b ON b.id = i.bill_id
				 WHERE i.bill_id = ?
				 FOR UPDATE'
			);
			$st->execute( [ $bill_id ] );
			$row = $st->fetch( \PDO::FETCH_ASSOC );
			if ( ! $row ) {
				$pdo->rollBack();
				return new \WP_Error( 'no_label', __( 'That bill has no immigration label record to review.', 'publictech-core' ) );
			}

			$slug          = (string) ( $row['slug'] ?? '' );
			$old_stance    = null !== $row['imm_stance'] ? (string) $row['imm_stance'] : null;
			$old_direction = null !== $row['imm_direction'] ? (string) $row['imm_direction'] : null;
			$old_method    = null !== $row['imm_method'] ? (string) $row['imm_method'] : null;

			$ai_stance    = null !== ( $row['imm_ai_stance'] ?? null ) ? (string) $row['imm_ai_stance'] : null;
			$ai_direction = null !== ( $row['imm_ai_direction'] ?? null ) ? (string) $row['imm_ai_direction'] : null;
			if ( null === $ai_stance && 'human' !== $old_method ) {
				$ai_stance    = $old_stance;
				$ai_direction = $old_direction;
			}

			if ( 'confirm' === $decision ) {
				$new_stance    = $old_stance;
				$new_direction = $old_direction;
			} elseif ( 'change' === $decision ) {
				$new_stance    = (string) $v['stance'];
				$new_direction = (string) $v['direction'];
			} else {
				$new_stance    = null;
				$new_direction = null;
			}

			$upd = $pdo->prepare(
				"UPDATE bill_insights
				 SET imm_stance = ?,
				     imm_direction = ?,
				     imm_method = 'human',
				     imm_reviewed = 1,
				     imm_reviewed_at = UTC_TIMESTAMP(),
				     imm_reviewed_by = ?,
				     imm_reviewer = ?,
				     imm_review_note = ?,
				     imm_ai_stance = ?,
				     imm_ai_direction = ?
				 WHERE bill_id = ?"
			);
			$upd->execute( [
				$new_stance,
				$new_direction,
				$user_id,
				$reviewer,
				$note_db,
				$ai_stance,
				$ai_direction,
				$bill_id,
			] );

			$ins = $pdo->prepare(
				'INSERT INTO bill_label_reviews
					(bill_id, decision, old_stance, old_direction, new_stance, new_direction, note, reviewer_id, reviewer, at)
				 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
			);
			$ins->execute( [
				$bill_id,
				$decision,
				$old_stance,
				$old_direction,
				$new_stance,
				$new_direction,
				$note_db,
				$user_id,
				$reviewer,
			] );

			$pdo->commit();
		} catch ( \Throwable $e ) {
			if ( $pdo instanceof \PDO && $pdo->inTransaction() ) {
				try {
					$pdo->rollBack();
				} catch ( \Throwable $ignored ) {
					// Transaction already closed.
				}
			}
			error_log( '[publictech] bill label decide: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return new \WP_Error( 'db_error', __( 'Could not save the review decision.', 'publictech-core' ) );
		}

		if ( class_exists( Bill_Pages::class ) ) {
			Bill_Pages::instance()->purge( $slug );
		}

		return true;
	}

	/**
	 * Handle POST /wp-admin/admin-post.php?action=pt_bill_label.
	 */
	public function handle(): void {
		if ( ! is_user_logged_in() || ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to review bill labels.', 'publictech-core' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::NONCE );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above by check_admin_referer().
		$post       = wp_unslash( $_POST );
		$raw_status = is_string( $post['status'] ?? null ) ? strtolower( trim( $post['status'] ) ) : 'pending';
		$status     = in_array( $raw_status, [ 'pending', 'reviewed', 'all' ], true ) ? $raw_status : 'pending';

		$v = self::validate( is_array( $post ) ? $post : [] );
		if ( is_wp_error( $v ) ) {
			wp_safe_redirect( self::url( [ 'status' => $status, 'error' => $v->get_error_code() ] ) );
			exit;
		}

		$user     = wp_get_current_user();
		$user_id  = (int) $user->ID;
		$reviewer = mb_substr( trim( (string) $user->display_name ), 0, 100, 'UTF-8' );
		if ( '' === $reviewer ) {
			$reviewer = mb_substr( trim( (string) $user->user_login ), 0, 100, 'UTF-8' );
		}

		$res = $this->decide( $v, $user_id, $reviewer );
		if ( is_wp_error( $res ) ) {
			wp_safe_redirect( self::url( [ 'status' => $status, 'error' => $res->get_error_code() ] ) );
			exit;
		}

		wp_safe_redirect( self::url( [ 'status' => $status, 'done' => $v['bill_id'] ] ) );
		exit;
	}
}
