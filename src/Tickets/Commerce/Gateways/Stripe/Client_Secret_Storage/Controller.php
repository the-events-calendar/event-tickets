<?php
/**
 * Keeps the client secret of a Stripe PaymentIntent out of the order meta.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\Commerce\Gateways\Stripe\Client_Secret_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\Commerce\Gateways\Stripe\Client_Secret_Storage;

use TEC\Common\Contracts\Provider\Controller as Controller_Contract;
use TEC\Common\StellarWP\Shepherd\Config;

/**
 * Hooks the storage into every save of a payload meta key, and wires the conversion of the rows already stored.
 *
 * @since 5.31.4
 */
final class Controller extends Controller_Contract {
	/**
	 * Registers the controller.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	protected function do_register(): void {
		$this->container->singleton( Storage::class );
		$this->container->singleton( Scrubber::class );
		$this->container->singleton( Conversion::class );

		// WordPress applies this filter in add_metadata(), update_metadata() and update_metadata_by_mid().
		foreach ( $this->container->get( Storage::class )->payload_meta_keys() as $meta_key ) {
			add_filter( "sanitize_post_meta_{$meta_key}", $this->container->callback( Storage::class, 'for_meta' ), 10, 2 );
		}

		add_action( 'admin_init', $this->container->callback( Conversion::class, 'start_from_admin' ) );
		add_action( 'init', $this->container->callback( Conversion::class, 'start_from_cron' ), 20 );

		foreach ( $this->get_shepherd_outcomes() as $hook => $method ) {
			add_action( $hook, $this->container->callback( Conversion::class, $method ) );
		}
	}

	/**
	 * Unregisters the controller.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	public function unregister(): void {
		foreach ( $this->container->get( Storage::class )->payload_meta_keys() as $meta_key ) {
			remove_filter( "sanitize_post_meta_{$meta_key}", $this->container->callback( Storage::class, 'for_meta' ), 10 );
		}

		remove_action( 'admin_init', $this->container->callback( Conversion::class, 'start_from_admin' ) );
		remove_action( 'init', $this->container->callback( Conversion::class, 'start_from_cron' ), 20 );

		foreach ( $this->get_shepherd_outcomes() as $hook => $method ) {
			remove_action( $hook, $this->container->callback( Conversion::class, $method ) );
		}
	}

	/**
	 * Returns what Shepherd reports about a task, and the method of the conversion that records it.
	 *
	 * @since 5.31.4
	 *
	 * @return array<string,string>
	 */
	private function get_shepherd_outcomes(): array {
		$prefix = Config::get_hook_prefix();

		return [
			"shepherd_{$prefix}_task_created"              => 'on_task_created',
			"shepherd_{$prefix}_task_already_scheduled"    => 'on_task_already_scheduled',
			"shepherd_{$prefix}_task_scheduling_failed"    => 'on_task_scheduling_failed',
			"shepherd_{$prefix}_task_failed"               => 'on_task_failed',
			"shepherd_{$prefix}_task_failed_without_retry" => 'on_task_failed_without_retry',
		];
	}
}
