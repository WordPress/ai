<?php
/**
 * Tests for provider backoff.
 *
 * @package WordPress\AI\Tests\Integration\Includes\Embeddings\Sync
 */

namespace WordPress\AI\Tests\Integration\Includes\Embeddings\Sync;

use WP_UnitTestCase;
use WordPress\AI\Embeddings\Sync\Embedding_Client_Exception;
use WordPress\AI\Embeddings\Sync\Embedding_Target;
use WordPress\AI\Embeddings\Sync\Provider_Backoff;

/**
 * Provider_Backoff test case.
 *
 * @since 1.5.0
 *
 * @covers \WordPress\AI\Embeddings\Sync\Provider_Backoff
 */
class Provider_BackoffTest extends WP_UnitTestCase {

	/**
	 * Tests that rate limits double the delay up to the cap, and the pause state over time, between providers and after clearing.
	 *
	 * @since 1.5.0
	 */
	public function test_rate_limits_back_off_exponentially_and_pause_the_provider(): void {
		$backoff = new Provider_Backoff();
		$now     = 1000000;

		$this->assertSame( $now + 30, $backoff->record_rate_limit( 'openai', 'Too Many Requests (429)', $now ), 'First rate limit.' );
		$this->assertSame( $now + 60, $backoff->record_rate_limit( 'openai', 'Too Many Requests (429)', $now ), 'The delay doubles.' );
		$this->assertSame( $now + 120, $backoff->record_rate_limit( 'openai', 'Too Many Requests (429)', $now ), 'The delay doubles again.' );

		for ( $i = 0; $i < 10; $i++ ) {
			$until = $backoff->record_rate_limit( 'openai', 'Too Many Requests (429)', $now );
		}

		$this->assertSame( $now + Provider_Backoff::MAX_DELAY, $until, 'The delay is capped.' );

		$backoff->clear( 'openai' );

		$now = time();

		$backoff->record_rate_limit( 'openai', 'Too Many Requests (429)', $now );

		$this->assertTrue( $backoff->is_paused( 'openai', $now ), 'Paused during the delay.' );
		$this->assertFalse( $backoff->is_paused( 'openai', $now + 31 ), 'Not paused after the delay.' );
		$this->assertFalse( $backoff->is_paused( 'google', $now ), 'Other providers are not paused.' );

		$backoff->clear( 'openai' );

		$this->assertNull( $backoff->get( 'openai' ), 'Clearing removes the state.' );
		$this->assertSame( $now + 30, $backoff->record_rate_limit( 'openai', 'again', $now ), 'Clearing resets the delay.' );
	}

	/**
	 * Tests the hour-long provider error pause, that model-scoped pauses do not affect other models, that get_until_for() combines both scopes, and that stored errors are decoded.
	 *
	 * @since 1.5.0
	 */
	public function test_model_scoped_pause(): void {
		$backoff = new Provider_Backoff();
		$now     = time();
		$a       = new Embedding_Target( 'openai', 'model-a' );
		$b       = new Embedding_Target( 'openai', 'model-b' );

		$this->assertSame( $now + Provider_Backoff::PROVIDER_PAUSE, $backoff->record_provider_error( 'openai', 'Not Found (404)', $now, 'model-a' ) );

		$state = $backoff->get( 'openai', 'model-a' );

		$this->assertSame( Embedding_Client_Exception::PROVIDER, $state['error_class'] );
		$this->assertSame( 'Not Found (404)', $state['error'] );
		$this->assertSame( $now + Provider_Backoff::PROVIDER_PAUSE, $backoff->get_until_for( $a, $now ) );
		$this->assertNull( $backoff->get_until_for( $b, $now ) );
		$this->assertFalse( $backoff->is_paused( 'openai', $now ), 'Provider-wide state is untouched.' );

		$backoff->record_rate_limit( 'openai', 'Too Many Requests (429)', $now );

		$this->assertSame( $now + Provider_Backoff::MIN_DELAY, $backoff->get_until_for( $b, $now ), 'Rate limits stay provider-wide.' );
		$this->assertSame( $now + Provider_Backoff::PROVIDER_PAUSE, $backoff->get_until_for( $a, $now ), 'The later pause wins.' );

		$backoff->clear( 'openai', 'model-a' );

		$this->assertNull( $backoff->get( 'openai', 'model-a' ) );

		// A provider-wide error pauses for the same hour and records its error.
		$this->assertSame( $now + Provider_Backoff::PROVIDER_PAUSE, $backoff->record_provider_error( 'openai', 'Unauthorized (401)', $now ) );

		$state = $backoff->get( 'openai' );

		$this->assertSame( Embedding_Client_Exception::PROVIDER, $state['error_class'] );
		$this->assertSame( 'Unauthorized (401)', $state['error'] );

		// A stored error is decoded, so HTML-escaped text is kept raw.
		$backoff->record_provider_error( 'openai', esc_html( 'Model "a" & <b>' ), null, 'model-a' );

		$this->assertSame( 'Model "a" & <b>', $backoff->get( 'openai', 'model-a' )['error'] );
	}
}
