<?php
/**
 * Starts the conversion of the stored PaymentIntents and remembers how far it got.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\Commerce\Gateways\Stripe\Client_Secret_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\Commerce\Gateways\Stripe\Client_Secret_Storage;

use Throwable;
use TEC\Common\StellarWP\Shepherd\Config;

use function TEC\Common\StellarWP\Shepherd\shepherd;

/**
 * Schedules the task that converts the stored rows, from an administrator's request or a WP-Cron run only, and records
 * its progress from what Shepherd reports.
 *
 * Shepherd swallows its own scheduling errors and defers a dispatch until Action Scheduler is ready, so a marker set
 * when a task is dispatched could say "started" for a task that was never scheduled. The marker is set when Shepherd
 * says the task exists, and read back with the actions of the task's group when it may have died.
 *
 * @since 5.31.4
 */
final class Conversion {
	/**
	 * The option that holds the marker: the status, the cursor to go on from, and until when a stopped conversion waits.
	 *
	 * @since 5.31.4
	 *
	 * @var string
	 */
	public const OPTION = 'tec_tickets_commerce_stripe_client_secret_conversion';

	/**
	 * A task is scheduled or running.
	 *
	 * @since 5.31.4
	 *
	 * @var string
	 */
	private const STARTED = 'started';

	/**
	 * The conversion has to be started again from its cursor.
	 *
	 * @since 5.31.4
	 *
	 * @var string
	 */
	private const STOPPED = 'stopped';

	/**
	 * How long a stopped conversion waits before it starts again, so a batch that keeps failing is not scheduled
	 * again on every request.
	 *
	 * @since 5.31.4
	 *
	 * @var int
	 */
	private const BACKOFF = 6 * HOUR_IN_SECONDS;

	/**
	 * Every stored row was converted.
	 *
	 * @since 5.31.4
	 *
	 * @var string
	 */
	private const DONE = 'done';

	/**
	 * Starts the conversion from a request in wp-admin by someone who manages options, never from an AJAX request.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	public function start_from_admin(): void {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->start();
	}

	/**
	 * Starts the conversion from a WP-Cron run, never from a visitor's request.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	public function start_from_cron(): void {
		if ( ! wp_doing_cron() ) {
			return;
		}

		$this->start();
	}

	/**
	 * Records that every stored row was converted.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	public function done(): void {
		$this->save( self::DONE, '', 0 );
	}

	/**
	 * Records that the conversion stopped at a cursor, to go on from there at the next start.
	 *
	 * @since 5.31.4
	 *
	 * @param string $meta_key The meta key the conversion stopped at.
	 * @param int    $after    The meta ID it stopped after.
	 *
	 * @return void
	 */
	public function stopped( string $meta_key, int $after ): void {
		$this->save( self::STOPPED, $meta_key, $after );
	}

	/**
	 * Records that Shepherd scheduled a task of the conversion.
	 *
	 * @since 5.31.4
	 *
	 * @param mixed $task The task Shepherd scheduled.
	 *
	 * @return void
	 */
	public function on_task_created( $task ): void {
		$this->record( $task, self::STARTED );
	}

	/**
	 * Records that a task of the conversion was already scheduled.
	 *
	 * @since 5.31.4
	 *
	 * @param mixed $task The task Shepherd did not schedule again.
	 *
	 * @return void
	 */
	public function on_task_already_scheduled( $task ): void {
		$this->record( $task, self::STARTED );
	}

	/**
	 * Records that Shepherd could not schedule a task of the conversion, so the next start goes on from its cursor.
	 *
	 * @since 5.31.4
	 *
	 * @param mixed $task The task Shepherd could not schedule.
	 *
	 * @return void
	 */
	public function on_task_scheduling_failed( $task ): void {
		$this->record( $task, self::STOPPED );
	}

	/**
	 * Records that a task of the conversion failed and has no try left. Shepherd reports a failure before it
	 * counts the try, so a task on its last try is the one that will not run again.
	 *
	 * @since 5.31.4
	 *
	 * @param mixed $task The task that failed.
	 *
	 * @return void
	 */
	public function on_task_failed( $task ): void {
		if ( $task instanceof Scrub_Task && $task->get_current_try() >= $task->get_max_retries() ) {
			$this->record( $task, self::STOPPED );
		}
	}

	/**
	 * Records that a task of the conversion failed in a way Shepherd does not retry. Shepherd reports it twice, which
	 * writes the same marker twice.
	 *
	 * @since 5.31.4
	 *
	 * @param mixed $task The task that failed.
	 *
	 * @return void
	 */
	public function on_task_failed_without_retry( $task ): void {
		$this->record( $task, self::STOPPED );
	}

	/**
	 * Schedules the task from the cursor of the marker, unless the conversion is done or a task is alive.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	private function start(): void {
		// Without Shepherd's tables a task would run inside this request, or a delayed one would be dropped.
		if ( ! did_action( 'shepherd_' . Config::get_hook_prefix() . '_tables_registered' ) ) {
			return;
		}

		$marker = $this->get_marker();

		if ( self::DONE === $marker['status'] ) {
			return;
		}

		if ( self::STOPPED === $marker['status'] && time() < $marker['not_before'] ) {
			return;
		}

		// Action Scheduler answers "no action" before it started, which would read as a dead task.
		if ( self::STARTED === $marker['status'] && ( ! did_action( 'action_scheduler_init' ) || $this->has_live_task() ) ) {
			return;
		}

		try {
			shepherd()->dispatch( new Scrub_Task( $marker['meta_key'], $marker['after'] ) );
		} catch ( Throwable $e ) {
			// A later request tries again; nothing here may break the page.
			do_action( 'tribe_log', 'warning', __METHOD__, [ 'message' => 'The Stripe client secret conversion could not be scheduled.' ] );
		}
	}

	/**
	 * Tells whether a task of the conversion is pending or running.
	 *
	 * @since 5.31.4
	 *
	 * @return bool
	 */
	private function has_live_task(): bool {
		return as_has_scheduled_action( sprintf( 'shepherd_%s_process_task', Config::get_hook_prefix() ), null, Scrub_Task::GROUP );
	}

	/**
	 * Saves the status and the cursor of a task of the conversion.
	 *
	 * @since 5.31.4
	 *
	 * @param mixed  $task   The task Shepherd reported, which is ignored unless it is a task of the conversion.
	 * @param string $status The status to save.
	 *
	 * @return void
	 */
	private function record( $task, string $status ): void {
		if ( ! $task instanceof Scrub_Task ) {
			return;
		}

		[ $meta_key, $after ] = $task->get_args();

		$this->save( $status, $meta_key, $after );
	}

	/**
	 * Saves the marker. A stopped conversion carries the time before which it does not start again.
	 *
	 * @since 5.31.4
	 *
	 * @param string $status   The status.
	 * @param string $meta_key The meta key.
	 * @param int    $after    The meta ID.
	 *
	 * @return void
	 */
	private function save( string $status, string $meta_key, int $after ): void {
		update_option(
			self::OPTION,
			[
				'status'     => $status,
				'meta_key'   => $meta_key,
				'after'      => $after,
				'not_before' => self::STOPPED === $status ? time() + self::BACKOFF : 0,
			],
			true
		);
	}

	/**
	 * Reads the marker. A site that never started the conversion has none.
	 *
	 * @since 5.31.4
	 *
	 * @return array{status:string,meta_key:string,after:int,not_before:int}
	 */
	private function get_marker(): array {
		$marker = get_option( self::OPTION );
		$marker = is_array( $marker ) ? $marker : [];

		return [
			'status'     => is_string( $marker['status'] ?? null ) ? $marker['status'] : self::STOPPED,
			'meta_key'   => is_string( $marker['meta_key'] ?? null ) ? $marker['meta_key'] : '',
			'after'      => max( 0, (int) ( $marker['after'] ?? 0 ) ),
			'not_before' => max( 0, (int) ( $marker['not_before'] ?? 0 ) ),
		];
	}
}
