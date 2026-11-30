<?php
/**
 * Who makes govdata.ca: tbay.tk LLC, Helena, Montana (owner, 2026-11-30). One place for the name, shown under every
 * GOVDATA title (header), in the footer, the policies, the Data Store, checkout and the machine-readable docs.
 *
 * @package PublicTech\Core
 */

namespace PublicTech\Core;

defined( 'ABSPATH' ) || exit;

final class Company {

	public const NAME     = 'tbay.tk LLC';
	public const CITY     = 'Helena, Montana';
	public const COUNTRY  = 'United States';
	public const ADDRESS  = '55 W 14th Street, Helena, MT 59601, United States';
	public const CURRENCY = 'USD';   // all prices (tiers, licences) are in US dollars

	/** "A product made by tbay.tk LLC, Helena, Montana" (under every GOVDATA title). */
	public static function byline(): string {
		/* translators: 1: company name, 2: city and state */
		return sprintf( __( 'A product made by %1$s, %2$s', 'publictech-core' ), self::NAME, self::CITY );
	}

	/** One plain sentence for footers, docs and machine-readable notices. */
	public static function sentence(): string {
		/* translators: 1: company name, 2: city and state */
		return sprintf( __( 'govdata.ca is a product made by %1$s, based in %2$s.', 'publictech-core' ), self::NAME, self::CITY );
	}
}
