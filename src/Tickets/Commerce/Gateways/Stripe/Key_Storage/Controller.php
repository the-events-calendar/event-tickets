<?php
/**
 * Stores the Stripe credentials encrypted.
 *
 * @since 5.31.3.1
 *
 * @package TEC\Tickets\Commerce\Gateways\Stripe\Key_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\Commerce\Gateways\Stripe\Key_Storage;

use TEC\Common\Contracts\Provider\Controller as Controller_Contract;
use TEC\Common\Encryption\Encryption;
use TEC\Common\Encryption\Secrets\Registry;

/**
 * Declares the Stripe credentials to the secret registry of common, which keeps them encrypted.
 *
 * When the loaded common has the encryption class but no registry, it decrypts on read the credentials an earlier
 * version encrypted instead, so they are never sent to Stripe encrypted.
 *
 * @since 5.31.3.1
 * @since 5.31.4 Declares the credentials to the secret registry of common.
 */
final class Controller extends Controller_Contract {
	/**
	 * Returns whether the loaded common has the encryption class. Without it the credentials are stored and read as
	 * they are.
	 *
	 * @since 5.31.3.1
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return class_exists( Encryption::class );
	}

	/**
	 * Registers the controller.
	 *
	 * @since 5.31.3.1
	 * @since 5.31.4 Declares the credentials to the secret registry, or only decrypts them on read without one.
	 *
	 * @return void
	 */
	protected function do_register(): void {
		$this->container->singleton( Storage::class );
		$this->container->singleton( Unreadable_Notice::class );

		add_action( 'admin_init', $this->container->callback( Unreadable_Notice::class, 'register' ) );

		if ( ! class_exists( Registry::class ) ) {
			add_filter( 'tribe_get_single_option', $this->container->callback( Storage::class, 'decrypt_setting' ), 10, 3 );

			return;
		}

		$this->container->get( Storage::class )->declare_secrets( $this->container->get( Registry::class ) );
	}

	/**
	 * Unregisters the controller.
	 *
	 * @since 5.31.3.1
	 * @since 5.31.4 Removes the declarations of the credentials from the secret registry.
	 *
	 * @return void
	 */
	public function unregister(): void {
		remove_filter( 'tribe_get_single_option', $this->container->callback( Storage::class, 'decrypt_setting' ), 10 );
		remove_action( 'admin_init', $this->container->callback( Unreadable_Notice::class, 'register' ) );

		if ( ! class_exists( Registry::class ) ) {
			return;
		}

		$this->container->get( Storage::class )->remove_secrets( $this->container->get( Registry::class ) );
	}
}
