<?php
/**
 * The Shepherd task that converts the PaymentIntents already stored on orders.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\Commerce\Gateways\Stripe\Client_Secret_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\Commerce\Gateways\Stripe\Client_Secret_Storage;

use InvalidArgumentException;
use TEC\Common\StellarWP\Shepherd\Abstracts\Task_Abstract;
use TEC\Tickets\Commerce\Status\Status_Handler;

use function TEC\Common\StellarWP\Shepherd\shepherd;

// The constructor only types the arguments, which is what makes Shepherd validate them.
// phpcs:disable Generic.CodeAnalysis.UselessOverridingMethod.Found

/**
 * Converts the stored rows for about ten seconds, then schedules the next task from where it stopped.
 *
 * @since 5.31.4
 */
final class Scrub_Task extends Task_Abstract {
	/**
	 * The Action Scheduler group of the task, which tells a task of the conversion from any other.
	 *
	 * @since 5.31.4
	 *
	 * @var string
	 */
	public const GROUP = 'tec_tickets_client_secret_scrub';

	/**
	 * How many rows one batch reads.
	 *
	 * @since 5.31.4
	 *
	 * @var int
	 */
	private const BATCH_SIZE = 200;

	/**
	 * How many seconds a task works before it hands over to the next.
	 *
	 * @since 5.31.4
	 *
	 * @var int
	 */
	private const TIME_BUDGET = 10;

	/**
	 * How many seconds the next task waits.
	 *
	 * @since 5.31.4
	 *
	 * @var int
	 */
	private const CHAIN_DELAY = 5;

	/**
	 * The task's constructor.
	 *
	 * @since 5.31.4
	 *
	 * @param string $meta_key      The meta key to work on, or an empty string for the first.
	 * @param int    $after_meta_id The meta ID the work goes on after.
	 *
	 * @throws InvalidArgumentException If the meta ID is negative.
	 */
	public function __construct( string $meta_key, int $after_meta_id ) {
		parent::__construct( $meta_key, $after_meta_id );
	}

	/**
	 * Converts the rows from the task's cursor, and schedules the next task when rows are left.
	 *
	 * A row that cannot be written makes the task throw, which Shepherd retries from this task's cursor and, when no
	 * retry is left, records as a stopped conversion, never as a finished one.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	public function process(): void {
		[ $meta_key, $after_meta_id ] = $this->get_args();

		$conversion = tribe( Conversion::class );

		// With no status listed, as when Tickets Commerce was turned off, the keys to work on are unknown.
		if ( [] === tribe( Status_Handler::class )->get_all() ) {
			$conversion->stopped( $meta_key, $after_meta_id );

			return;
		}

		$next = tribe( Scrubber::class )->scrub( $meta_key, $after_meta_id, self::BATCH_SIZE, microtime( true ) + self::TIME_BUDGET );

		if ( null === $next ) {
			$conversion->done();

			return;
		}

		shepherd()->dispatch( new self( ...$next ), self::CHAIN_DELAY );
	}

	/**
	 * Validates the task's arguments.
	 *
	 * @since 5.31.4
	 *
	 * @throws InvalidArgumentException If the meta ID is negative.
	 */
	protected function validate_args(): void {
		[ , $after_meta_id ] = $this->get_args();

		if ( $after_meta_id < 0 ) {
			throw new InvalidArgumentException( __( 'The Stripe client secret conversion task requires an unsigned integer meta ID.', 'event-tickets' ) );
		}
	}

	/**
	 * Gets the task's prefix, at most 15 characters.
	 *
	 * @since 5.31.4
	 *
	 * @return string
	 */
	public function get_task_prefix(): string {
		return 'tec_tic_scrub_';
	}

	/**
	 * Gets the maximum number of retries.
	 *
	 * @since 5.31.4
	 *
	 * @return int
	 */
	public function get_max_retries(): int {
		return 4;
	}

	/**
	 * Gets the task's group.
	 *
	 * @since 5.31.4
	 *
	 * @return string
	 */
	public function get_group(): string {
		return self::GROUP;
	}
}
