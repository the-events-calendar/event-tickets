<?php
/**
 * Stores the Square connection and webhook secrets encrypted.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\Commerce\Gateways\Square\Key_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\Commerce\Gateways\Square\Key_Storage;

use TEC\Common\Contracts\Provider\Controller as Controller_Contract;
use TEC\Common\Encryption\Secrets\Field;
use TEC\Common\Encryption\Secrets\Location;
use TEC\Common\Encryption\Secrets\Option;
use TEC\Common\Encryption\Secrets\Registry;
use TEC\Tickets\Commerce\Gateways\Square\Merchant;
use TEC\Tickets\Commerce\Gateways\Square\Webhooks;
use Tribe__Main as Tribe_Main;

/**
 * Declares where Square keeps its secrets to the secret registry of common, which keeps them encrypted.
 *
 * It is registered by the Tickets provider, not by Tickets Commerce, so the secrets of a site that switched Tickets
 * Commerce off are converted and read all the same. Without the registry, in an older common, nothing is declared and
 * the values are stored and read as they are.
 *
 * @since 5.31.4
 */
final class Controller extends Controller_Contract {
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
	 * Takes the declarations back.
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
	}

	/**
	 * Declares the secrets to the registry.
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
	}

	/**
	 * Returns the secrets: each location with the fields of it that hold secrets.
	 *
	 * @since 5.31.4
	 *
	 * @return array<int,array{0: Location, 1: Field[]}>
	 */
	private function get_secrets(): array {
		$secrets = [];

		/*
		 * The signup data of each mode is declared by its exact name: a prefix would hook every option read. The
		 * token reader that queries the database directly relies on this (see Merchant::get_access_token_uncached()).
		 */
		foreach ( Merchant::MODES as $mode ) {
			$secrets[] = [
				new Option( Merchant::get_signup_data_key_for_mode( $mode ) ),
				[ new Field( 'access_token' ), new Field( 'refresh_token' ), new Field( 'whodat_signature' ) ],
			];
		}

		return array_merge(
			$secrets,
			[
				[ new Option( Webhooks::OPTION_CURRENT_WEBHOOK_SECRET ), [ new Field() ] ],
				[ new Option( Webhooks::OPTION_PENDING_WEBHOOK_SECRET ), [ new Field() ] ],
				[ new Option( Webhooks::OPTION_WEBHOOK_PREVIOUS_SECRETS ), [ new Field( '*.secret' ) ] ],
				// The row a site that registered before the secret moved to an option still holds.
				[ new Option( '_transient_' . Webhooks::OPTION_WEBHOOK_SECRET ), [ new Field() ] ],
				// The key WhoDat may return with the subscription.
				[ new Option( Tribe_Main::OPTIONNAME ), [ new Field( Webhooks::OPTION_WEBHOOK . '.signature_key' ) ] ],
			]
		);
	}
}
