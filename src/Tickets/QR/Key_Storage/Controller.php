<?php
/**
 * Stores the API key of the Event Tickets Plus app encrypted.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\QR\Key_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\QR\Key_Storage;

use TEC\Common\Contracts\Provider\Controller as Controller_Contract;
use TEC\Common\Encryption\Secrets\Field;
use TEC\Common\Encryption\Secrets\Option;
use TEC\Common\Encryption\Secrets\Registry;
use TEC\Tickets\QR\Settings;
use Tribe__Main as Tribe_Main;

/**
 * Declares the API key of the app to the secret registry of common, which keeps it encrypted.
 *
 * It is registered on every request, not by the QR controller, which loads only when the QR code library can be used:
 * the routes that read the key exist either way.
 *
 * @since 5.31.4
 */
final class Controller extends Controller_Contract {
	/**
	 * Returns whether the loaded common has the secret registry. Without it the key is stored and read as it is.
	 *
	 * @since 5.31.4
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return class_exists( Registry::class );
	}

	/**
	 * Registers the controller.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	protected function do_register(): void {
		$this->container->singleton( Unreadable_Notice::class );
		$this->container->get( Registry::class )->add( $this->get_location(), $this->get_field() );

		add_action( 'admin_init', $this->container->callback( Unreadable_Notice::class, 'register' ) );
	}

	/**
	 * Unregisters the controller.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	public function unregister(): void {
		remove_action( 'admin_init', $this->container->callback( Unreadable_Notice::class, 'register' ) );

		if ( class_exists( Registry::class ) ) {
			$this->container->get( Registry::class )->remove( $this->get_location(), $this->get_field() );
		}
	}

	/**
	 * Returns the location the key is stored in: the Tribe options.
	 *
	 * @since 5.31.4
	 *
	 * @return Option
	 */
	private function get_location(): Option {
		return new Option( Tribe_Main::OPTIONNAME );
	}

	/**
	 * Returns the field of the Tribe options that holds the key.
	 *
	 * @since 5.31.4
	 *
	 * @return Field
	 */
	private function get_field(): Field {
		return new Field( Settings::API_KEY_OPTION_SLUG );
	}
}
