<?php
/**
 * Stores the PayPal credentials encrypted.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\Commerce\Gateways\PayPal\Key_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\Commerce\Gateways\PayPal\Key_Storage;

use TEC\Common\Contracts\Provider\Controller as Controller_Contract;
use TEC\Common\Encryption\Secrets\Field;
use TEC\Common\Encryption\Secrets\Option;
use TEC\Common\Encryption\Secrets\Registry;
use TEC\Tickets\Commerce\Gateways\PayPal\Merchant;

/**
 * Declares the PayPal client secret, access tokens and refresh token of both modes to the secret registry of common,
 * which keeps them encrypted and gives every reader the plain values.
 *
 * It is registered whether or not Tickets Commerce is on, before anything builds the merchant, so a site that turned
 * Tickets Commerce off keeps its credentials encrypted and the merchant never reads ciphertext. With a common that has
 * no registry nothing is declared, and the credentials are stored and read as they are.
 *
 * @since 5.31.4
 */
final class Controller extends Controller_Contract {
	/**
	 * Modes the credentials are stored for.
	 *
	 * @since 5.31.4
	 *
	 * @var string[]
	 */
	private const MODES = [ 'live', 'sandbox' ];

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
		$registry = $this->container->get( Registry::class );

		foreach ( $this->get_secrets() as [ $location, $fields ] ) {
			$registry->add( $location, ...$fields );
		}

		$this->container->singleton( Unreadable_Notice::class );

		add_action( 'admin_init', $this->container->callback( Unreadable_Notice::class, 'register' ) );
	}

	/**
	 * Unregisters the controller. The stored values stay as they are.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	public function unregister(): void {
		if ( ! class_exists( Registry::class ) ) {
			return;
		}

		$registry = $this->container->get( Registry::class );

		foreach ( $this->get_secrets() as [ $location, $fields ] ) {
			$registry->remove( $location, ...$fields );
		}

		remove_action( 'admin_init', $this->container->callback( Unreadable_Notice::class, 'register' ) );
	}

	/**
	 * Returns the options that hold credentials and the fields of each. They are the account and the access token data
	 * of each mode, by exact name: the signup data and user info of the merchant hold none. The access token data holds
	 * the whole token response, and the one the onboarding stores carries a refresh token.
	 *
	 * The names come from the merchant without building the one the container holds, which would read the account.
	 *
	 * @since 5.31.4
	 *
	 * @return array<array{0: Option, 1: Field[]}>
	 */
	private function get_secrets(): array {
		$secrets = [];

		foreach ( self::MODES as $mode ) {
			$merchant = ( new Merchant() )->set_mode( $mode );

			$secrets[] = [ new Option( $merchant->get_account_key() ), [ new Field( 'client_secret' ), new Field( 'access_token' ) ] ];
			$secrets[] = [ new Option( $merchant->get_access_token_data_key() ), [ new Field( 'access_token' ), new Field( 'refresh_token' ) ] ];
		}

		return $secrets;
	}
}
