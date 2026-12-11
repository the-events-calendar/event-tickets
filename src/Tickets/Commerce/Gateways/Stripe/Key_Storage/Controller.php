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
use TEC\Tickets\Commerce\Gateways\Stripe\Merchant;
use Tribe__Main as Tribe_Main;

/**
 * Hooks the encryption of the Stripe credentials into every save and read of the options that hold them.
 *
 * @since 5.31.3.1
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
	 *
	 * @return void
	 */
	protected function do_register(): void {
		$this->container->singleton( Storage::class );
		$this->container->singleton( Unreadable_Notice::class );

		add_filter( $this->get_signup_data_hook(), $this->container->callback( Storage::class, 'encrypt_signup_data' ) );
		add_filter( 'pre_update_option_' . Tribe_Main::OPTIONNAME, $this->container->callback( Storage::class, 'encrypt_settings' ), 10, 2 );
		add_filter( 'tribe_get_single_option', $this->container->callback( Storage::class, 'decrypt_setting' ), 10, 3 );
		add_action( 'admin_init', $this->container->callback( Storage::class, 'encrypt_stored_values' ) );
		add_action( 'admin_init', $this->container->callback( Unreadable_Notice::class, 'register' ) );
	}

	/**
	 * Unregisters the controller.
	 *
	 * @since 5.31.3.1
	 *
	 * @return void
	 */
	public function unregister(): void {
		remove_filter( $this->get_signup_data_hook(), $this->container->callback( Storage::class, 'encrypt_signup_data' ) );
		remove_filter( 'pre_update_option_' . Tribe_Main::OPTIONNAME, $this->container->callback( Storage::class, 'encrypt_settings' ), 10 );
		remove_filter( 'tribe_get_single_option', $this->container->callback( Storage::class, 'decrypt_setting' ), 10 );
		remove_action( 'admin_init', $this->container->callback( Storage::class, 'encrypt_stored_values' ) );
		remove_action( 'admin_init', $this->container->callback( Unreadable_Notice::class, 'register' ) );
	}

	/**
	 * Returns the hook WordPress runs before it stores the Stripe signup data.
	 *
	 * @since 5.31.3.1
	 *
	 * @return string
	 */
	private function get_signup_data_hook(): string {
		return 'pre_update_option_' . $this->container->get( Merchant::class )->get_signup_data_key();
	}
}
