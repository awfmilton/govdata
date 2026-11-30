<?php
/**
 * Bolt billing: webhook signature, plan map, event parsing and the tier decision.
 */

declare(strict_types=1);

namespace PublicTech\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PublicTech\Core\Billing;

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
require_once dirname( __DIR__, 3 ) . '/publictech-core/inc/class-billing.php';

final class BillingTest extends TestCase {

	public function test_signature_is_base64_hmac_sha256_of_the_raw_body(): void {
		$raw = '{"type":"subscription_created"}';
		$sig = base64_encode( hash_hmac( 'sha256', $raw, 'shh', true ) );
		$this->assertTrue( Billing::signature_valid( $raw, $sig, 'shh' ) );
		$this->assertTrue( Billing::signature_valid( $raw, " $sig ", 'shh' ), 'surrounding spaces in the header are ignored' );
		$this->assertFalse( Billing::signature_valid( $raw . ' ', $sig, 'shh' ), 'a changed body fails' );
		$this->assertFalse( Billing::signature_valid( $raw, $sig, 'other' ), 'another secret fails' );
		$this->assertFalse( Billing::signature_valid( $raw, '', 'shh' ), 'no header fails' );
		$this->assertFalse( Billing::signature_valid( $raw, $sig, '' ), 'no secret installed fails closed' );
		$this->assertFalse( Billing::signature_valid( $raw, bin2hex( hash_hmac( 'sha256', $raw, 'shh', true ) ), 'shh' ), 'hex is not accepted' );
	}

	public function test_plan_map_accepts_only_paid_tiers(): void {
		$m = Billing::parse_plan_map( "plan_123 = analyst\n# comment\nGOV-NEWS=newsroom\nplan_9 = institutional\nplan_x = admin\nbad line" );
		$this->assertSame( [ 'plan_123' => 'analyst', 'GOV-NEWS' => 'newsroom', 'plan_9' => 'institutional' ], $m );
	}

	public function test_parse_event_reads_the_documented_shapes(): void {
		$a = Billing::parse_event( [ 'type' => 'subscription_created', 'id' => 'evt1', 'data' => [ 'subscription' => [ 'id' => 'sub_1', 'email' => 'A@Example.com ', 'status' => 'trialing', 'plan' => [ 'id' => 'plan_123', 'product' => [ 'sku' => 'GOV-AN' ] ] ] ] ] );
		$this->assertSame( 'subscription_created', $a['type'] );
		$this->assertSame( 'a@example.com', $a['email'] );
		$this->assertSame( [ 'plan_123', 'GOV-AN' ], $a['plan_keys'] );
		$this->assertSame( 'sub_1', $a['subscription_id'] );
		$this->assertSame( 'trialing', $a['status'] );
		$b = Billing::parse_event( [ 'event' => 'subscription_renewed', 'object' => [ 'id' => 'sub_2', 'plan_id' => 'plan_9', 'consumer' => [ 'email' => 'b@example.com' ] ] ] );
		$this->assertSame( [ 'subscription_renewed', 'b@example.com', [ 'plan_9' ], 'sub_2' ], [ $b['type'], $b['email'], $b['plan_keys'], $b['subscription_id'] ] );
		$c = Billing::parse_event( [] );
		$this->assertSame( '', $c['type'] );
		$this->assertSame( [], $c['plan_keys'] );
	}

	public function test_decide_maps_events_to_account_changes(): void {
		$map = [ 'plan_123' => 'analyst', 'plan_9' => 'institutional' ];
		$ev  = static fn( string $t, array $k = [ 'plan_123' ] ) => [ 'type' => $t, 'plan_keys' => $k, 'email' => 'a@example.com', 'event_id' => '', 'subscription_id' => 's', 'status' => '' ];
		$this->assertSame( [ 'grant', 'analyst' ], Billing::decide( $ev( 'subscription_created' ), $map ) );
		$this->assertSame( [ 'grant', 'institutional' ], Billing::decide( $ev( 'subscription_renewed', [ 'x', 'plan_9' ] ), $map ) );
		$this->assertSame( [ 'grant', 'analyst' ], Billing::decide( $ev( 'subscription_unpaused' ), $map ) );
		$this->assertSame( [ 'none', '' ], Billing::decide( $ev( 'subscription_created', [ 'unknown_plan' ] ), $map ), 'an unmapped plan grants nothing' );
		$this->assertSame( 'grace', Billing::decide( $ev( 'subscription_payment_failed' ), $map )[0] );
		$this->assertSame( [ 'suspend', '' ], Billing::decide( $ev( 'subscription_paused' ), $map ) );
		$this->assertSame( [ 'end', '' ], Billing::decide( $ev( 'subscription_ended' ), $map ) );
		$this->assertSame( [ 'none', '' ], Billing::decide( $ev( 'subscription_canceled' ), $map ), 'cancel keeps access until the period ends' );
		$this->assertSame( [ 'none', '' ], Billing::decide( $ev( 'payment' ), $map ) );
	}
}
