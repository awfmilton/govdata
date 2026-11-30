<?php
/**
 * A small, safe Markdown renderer for the site documentation (/docs/).
 *
 * Supports what the docs use: front matter, headings (#–####, with ids), paragraphs, bold, italics, inline code,
 * fenced code blocks, links, bullet and numbered lists (nested by indentation), block quotes, horizontal rules and
 * pipe tables. Everything else is plain text.
 *
 * Safety: the source is HTML-escaped before any markup is added, so raw HTML in a document is shown as text, never
 * run. Links are kept only for http(s), mailto and site-relative targets; anything else (javascript:, data:, ...)
 * is rendered as plain text. Pure PHP, no WordPress calls, so it is unit-tested directly.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Markdown {

	/**
	 * Split a document into its front matter and body.
	 *
	 * Front matter is a block of "key: value" lines between two "---" lines at the very top. Values may be quoted.
	 *
	 * @return array{0:array<string,string>,1:string} [meta, body]
	 */
	public static function front_matter( string $raw ): array {
		$raw = str_replace( [ "\r\n", "\r" ], "\n", $raw );
		$raw = preg_replace( '/^\xEF\xBB\xBF/', '', $raw ) ?? $raw;   // BOM
		if ( ! preg_match( '/\A---\n(.*?)\n---\n?/s', $raw, $m ) ) {
			return [ [], $raw ];
		}
		$meta = [];
		foreach ( explode( "\n", $m[1] ) as $line ) {
			if ( ! preg_match( '/^([A-Za-z_][A-Za-z0-9_\-]*)\s*:\s*(.*)$/', $line, $kv ) ) {
				continue;
			}
			$val = trim( $kv[2] );
			if ( strlen( $val ) >= 2 && ( ( '"' === $val[0] && '"' === substr( $val, -1 ) ) || ( "'" === $val[0] && "'" === substr( $val, -1 ) ) ) ) {
				$val = substr( $val, 1, -1 );
			}
			$meta[ strtolower( $kv[1] ) ] = $val;
		}
		return [ $meta, substr( $raw, strlen( $m[0] ) ) ];
	}

	/** Render a Markdown body (no front matter) to safe HTML. */
	public static function render( string $md ): string {
		$md    = str_replace( [ "\r\n", "\r", "\t" ], [ "\n", "\n", '    ' ], $md );
		$lines = explode( "\n", $md );
		$ids   = [];
		return self::blocks( $lines, $ids );
	}

	/** A URL-safe id for a heading. */
	public static function slugify( string $text ): string {
		$s = strtolower( trim( $text ) );
		$s = preg_replace( '/[^a-z0-9]+/', '-', $s ) ?? '';
		return trim( $s, '-' ) ?: 'section';
	}

	/* ---------- blocks ---------- */

	/**
	 * @param array<int,string>  $lines
	 * @param array<string,bool> $ids   heading ids used so far (kept unique)
	 */
	private static function blocks( array $lines, array &$ids ): string {
		$out = '';
		$n   = count( $lines );
		$i   = 0;
		while ( $i < $n ) {
			$line = $lines[ $i ];

			if ( '' === trim( $line ) ) {
				$i++;
				continue;
			}

			// Fenced code.
			if ( preg_match( '/^\s*(```|~~~)\s*([A-Za-z0-9_+\-]*)\s*$/', $line, $m ) ) {
				$fence = $m[1];
				$lang  = $m[2];
				$code  = [];
				$i++;
				while ( $i < $n && ! preg_match( '/^\s*' . preg_quote( $fence, '/' ) . '\s*$/', $lines[ $i ] ) ) {
					$code[] = $lines[ $i ];
					$i++;
				}
				$i++; // closing fence
				$cls  = '' !== $lang ? ' class="language-' . self::esc( $lang ) . '"' : '';
				$out .= '<pre class="pt-doc-code"><code' . $cls . '>' . self::esc( implode( "\n", $code ) ) . "</code></pre>\n";
				continue;
			}

			// Heading.
			if ( preg_match( '/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m ) ) {
				$level = min( 6, strlen( $m[1] ) );
				$id    = self::slugify( $m[2] );
				$base  = $id;
				$k     = 2;
				while ( isset( $ids[ $id ] ) ) {
					$id = $base . '-' . $k++;
				}
				$ids[ $id ] = true;
				$out       .= sprintf( "<h%d id=\"%s\">%s</h%d>\n", $level, self::esc( $id ), self::inline( $m[2] ), $level );
				$i++;
				continue;
			}

			// Horizontal rule.
			if ( preg_match( '/^\s*([-*_])(\s*\1){2,}\s*$/', $line ) ) {
				$out .= "<hr>\n";
				$i++;
				continue;
			}

			// Table: a pipe row followed by a separator row.
			if ( str_contains( $line, '|' ) && $i + 1 < $n && self::is_table_separator( $lines[ $i + 1 ] ) ) {
				$head  = self::table_cells( $line );
				$align = array_map( static function ( string $c ): string {
					$c = trim( $c );
					$l = str_starts_with( $c, ':' );
					$r = str_ends_with( $c, ':' );
					return $l && $r ? 'center' : ( $r ? 'right' : ( $l ? 'left' : '' ) );
				}, self::table_cells( $lines[ $i + 1 ] ) );
				$i   += 2;
				$rows = [];
				while ( $i < $n && '' !== trim( $lines[ $i ] ) && str_contains( $lines[ $i ], '|' ) ) {
					$rows[] = self::table_cells( $lines[ $i ] );
					$i++;
				}
				$out .= self::table( $head, $align, $rows );
				continue;
			}

			// Block quote.
			if ( preg_match( '/^\s*>/', $line ) ) {
				$inner = [];
				while ( $i < $n && preg_match( '/^\s*>\s?(.*)$/', $lines[ $i ], $m ) ) {
					$inner[] = $m[1];
					$i++;
				}
				$out .= "<blockquote>\n" . self::blocks( $inner, $ids ) . "</blockquote>\n";
				continue;
			}

			// List.
			if ( self::list_marker( $line ) ) {
				[ $html, $i ] = self::parse_list( $lines, $i, $ids );
				$out         .= $html;
				continue;
			}

			// Paragraph: consecutive lines up to a blank line or another block.
			$para = [];
			while ( $i < $n && '' !== trim( $lines[ $i ] ) && ! self::starts_block( $lines, $i ) ) {
				$para[] = trim( $lines[ $i ] );
				$i++;
			}
			if ( ! $para ) {          // a line that looked like a block but was not one: keep it as text
				$para[] = trim( $lines[ $i ] );
				$i++;
			}
			$out .= '<p>' . self::inline( implode( ' ', $para ) ) . "</p>\n";
		}
		return $out;
	}

	/** @param array<int,string> $lines */
	private static function starts_block( array $lines, int $i ): bool {
		$line = $lines[ $i ];
		return (bool) ( preg_match( '/^\s*(```|~~~)/', $line )
			|| preg_match( '/^#{1,6}\s+/', $line )
			|| preg_match( '/^\s*>/', $line )
			|| self::list_marker( $line )
			|| preg_match( '/^\s*([-*_])(\s*\1){2,}\s*$/', $line )
			|| ( str_contains( $line, '|' ) && isset( $lines[ $i + 1 ] ) && self::is_table_separator( $lines[ $i + 1 ] ) ) );
	}

	/** [indent, ordered, content] for a list item line, or null. */
	private static function list_marker( string $line ): ?array {
		if ( preg_match( '/^( *)([-*+])\s+(.*)$/', $line, $m ) ) {
			return [ strlen( $m[1] ), false, $m[3] ];
		}
		if ( preg_match( '/^( *)(\d{1,3})[.)]\s+(.*)$/', $line, $m ) ) {
			return [ strlen( $m[1] ), true, $m[3] ];
		}
		return null;
	}

	/**
	 * @param array<int,string>  $lines
	 * @param array<string,bool> $ids
	 * @return array{0:string,1:int}
	 */
	private static function parse_list( array $lines, int $i, array &$ids ): array {
		$first   = self::list_marker( $lines[ $i ] );
		$indent  = $first[0];
		$ordered = $first[1];
		$tag     = $ordered ? 'ol' : 'ul';
		$items   = [];
		$n       = count( $lines );
		while ( $i < $n ) {
			$mk = self::list_marker( $lines[ $i ] );
			if ( ! $mk || $mk[0] !== $indent || $mk[1] !== $ordered ) {
				break;
			}
			$text  = [ $mk[2] ];
			$child = '';
			$i++;
			while ( $i < $n ) {
				$line = $lines[ $i ];
				if ( '' === trim( $line ) ) {
					// A blank line ends the list unless the next line continues it.
					$next = $lines[ $i + 1 ] ?? '';
					$nm   = self::list_marker( $next );
					if ( $nm && $nm[0] >= $indent ) {
						$i++;
						continue;
					}
					break;
				}
				$sub = self::list_marker( $line );
				if ( $sub && $sub[0] > $indent ) {
					[ $html, $i ] = self::parse_list( $lines, $i, $ids );
					$child       .= $html;
					continue;
				}
				if ( $sub ) {
					break;   // a sibling or a shallower item
				}
				$lead = strlen( $line ) - strlen( ltrim( $line, ' ' ) );
				if ( $lead > $indent ) {
					$text[] = trim( $line );   // lazy continuation of this item
					$i++;
					continue;
				}
				break;
			}
			$items[] = '<li>' . self::inline( implode( ' ', $text ) ) . $child . '</li>';
		}
		return [ "<{$tag}>\n" . implode( "\n", $items ) . "\n</{$tag}>\n", $i ];
	}

	private static function is_table_separator( string $line ): bool {
		return (bool) preg_match( '/^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/', $line );
	}

	/** @return array<int,string> */
	private static function table_cells( string $line ): array {
		$line = trim( $line );
		if ( str_starts_with( $line, '|' ) ) {
			$line = substr( $line, 1 );
		}
		if ( str_ends_with( $line, '|' ) && ! str_ends_with( $line, '\\|' ) ) {
			$line = substr( $line, 0, -1 );
		}
		$cells = preg_split( '/(?<!\\\\)\|/', $line ) ?: [];
		return array_map( static fn( string $c ): string => trim( str_replace( '\\|', '|', $c ) ), $cells );
	}

	/**
	 * @param array<int,string>            $head
	 * @param array<int,string>            $align
	 * @param array<int,array<int,string>> $rows
	 */
	private static function table( array $head, array $align, array $rows ): string {
		$cell = static function ( string $tag, string $text, string $a ): string {
			$style = '' !== $a ? ' style="text-align:' . $a . '"' : '';
			return "<{$tag}{$style}>" . self::inline( $text ) . "</{$tag}>";
		};
		$h = '';
		foreach ( $head as $k => $c ) {
			$h .= $cell( 'th', $c, $align[ $k ] ?? '' );
		}
		$b = '';
		foreach ( $rows as $r ) {
			$b .= '<tr>';
			foreach ( array_keys( $head ) as $k ) {
				$b .= $cell( 'td', $r[ $k ] ?? '', $align[ $k ] ?? '' );
			}
			$b .= "</tr>\n";
		}
		return '<div class="pt-doc-table" role="region" tabindex="0"><table><thead><tr>' . $h . "</tr></thead>\n<tbody>\n" . $b . "</tbody></table></div>\n";
	}

	/* ---------- inline ---------- */

	/** Escape, then add inline markup. Code spans are protected from further processing. */
	public static function inline( string $text ): string {
		$codes = [];
		$text  = preg_replace_callback( '/`([^`]+)`/', static function ( array $m ) use ( &$codes ): string {
			$codes[] = '<code>' . self::esc( $m[1] ) . '</code>';
			return "\x01" . ( count( $codes ) - 1 ) . "\x02";
		}, $text ) ?? $text;

		$text = self::esc( $text );

		// Links: [label](target). The label may hold emphasis; the target must be a safe URL.
		$text = preg_replace_callback( '/\[([^\]]+)\]\(([^)\s]+)\)/', static function ( array $m ): string {
			$href = html_entity_decode( $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			if ( ! self::safe_url( $href ) ) {
				return $m[1];
			}
			$ext = (bool) preg_match( '#^https?://#i', $href );
			return '<a href="' . self::esc( $href ) . '"' . ( $ext ? ' rel="noopener"' : '' ) . '>' . $m[1] . '</a>';
		}, $text ) ?? $text;

		// Bare URLs in angle brackets: <https://...> (escaped to &lt;...&gt; above).
		$text = preg_replace_callback( '#&lt;(https?://[^\s&]+(?:&amp;[^\s&]+)*)&gt;#i', static function ( array $m ): string {
			$href = html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return self::safe_url( $href ) ? '<a href="' . self::esc( $href ) . '" rel="noopener">' . $m[1] . '</a>' : $m[0];
		}, $text ) ?? $text;

		$text = preg_replace( '/\*\*(?=\S)(.+?)(?<=\S)\*\*/', '<strong>$1</strong>', $text ) ?? $text;
		$text = preg_replace( '/(?<![\w*])\*(?=\S)(.+?)(?<=\S)\*(?![\w*])/', '<em>$1</em>', $text ) ?? $text;
		$text = preg_replace( '/(?<![\w])_(?=\S)(.+?)(?<=\S)_(?![\w])/', '<em>$1</em>', $text ) ?? $text;

		return preg_replace_callback( "/\x01(\d+)\x02/", static fn( array $m ): string => $codes[ (int) $m[1] ] ?? '', $text ) ?? $text;
	}

	/** http(s), mailto, site-relative paths and in-page anchors only. */
	public static function safe_url( string $url ): bool {
		$url = trim( $url );
		if ( '' === $url || preg_match( '/[\x00-\x20"<>`\\\\]/', $url ) ) {
			return false;
		}
		if ( preg_match( '#^(https?://|mailto:)#i', $url ) ) {
			return true;
		}
		// Relative: starts with "/" (not "//", which would be another host), "#", or a plain path segment.
		if ( str_starts_with( $url, '//' ) ) {
			return false;
		}
		return (bool) preg_match( '#^(/|\#|\.{0,2}/?[A-Za-z0-9_\-]+(?:[/.\#?][^:]*)?$)#', $url ) && ! preg_match( '/^[A-Za-z][A-Za-z0-9+.\-]*:/', $url );
	}

	private static function esc( string $s ): string {
		return htmlspecialchars( $s, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8' );
	}
}
