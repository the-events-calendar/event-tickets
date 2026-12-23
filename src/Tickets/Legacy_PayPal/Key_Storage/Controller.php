<?php
/**
 * Stores the legacy PayPal gateway's PDT identity token encrypted.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\Legacy_PayPal\Key_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\Legacy_PayPal\Key_Storage;

use TEC\Common\Contracts\Provider\Controller as Controller_Contract;
use TEC\Common\Encryption\Secrets\Field;
use TEC\Common\Encryption\Secrets\Option;
use TEC\Common\Encryption\Secrets\Registry;
use Tribe__Main as Tribe_Main;

/**
 * Declares the PDT identity token, a Tribe option, to the secret registry of common, which keeps it encrypted and
 * gives every reader the plain token.
 *
 * It is registered whether or not Tickets Commerce is on, before the legacy gateway reads the token. With a common that
 * has no registry nothing is declared, and the token is stored and read as it is.
 *
 * @since 5.31.4
 */
final class Controller extends Controller_Contract {
	/**
	 * The Tribe option key of the token.
	 *
	 * @since 5.31.4
	 *
	 * @var string
	 */
	private const TOKEN_KEY = 'ticket-paypal-identity-token';

	/**
	 * Returns whether the loaded common has the secret registry.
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
		$this->container->get( Registry::class )->add( new Option( Tribe_Main::OPTIONNAME ), new Field( self::TOKEN_KEY ) );
	}

	/**
	 * Unregisters the controller. The stored token stays as it is.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	public function unregister(): void {
		if ( ! class_exists( Registry::class ) ) {
			return;
		}

		$this->container->get( Registry::class )->remove( new Option( Tribe_Main::OPTIONNAME ), new Field( self::TOKEN_KEY ) );
	}
}
