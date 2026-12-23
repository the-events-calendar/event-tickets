<?php
/**
 * Encrypts the stored Stripe credentials and decrypts them for use.
 *
 * @since 5.31.3.1
 *
 * @package TEC\Tickets\Commerce\Gateways\Stripe\Key_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\Commerce\Gateways\Stripe\Key_Storage;

use TEC\Common\Encryption\Encryption;
use TEC\Common\Encryption\Secrets\Field;
use TEC\Common\Encryption\Secrets\Option;
use TEC\Common\Encryption\Secrets\Registry;
use TEC\Tickets\Commerce\Gateways\Stripe\Merchant;
use TEC\Tickets\Commerce\Gateways\Stripe\Webhooks;
use Tribe__Main as Tribe_Main;

/**
 * Declares where the Stripe credentials are stored: the access and refresh tokens in the signup data, and the webhook
 * signing secret and the known webhook secrets in the Tribe options. Common's secret registry keeps them encrypted and
 * gives every reader the plain values.
 *
 * When the loaded common has the encryption class but no registry, nothing is encrypted, and the credentials an earlier
 * version encrypted are decrypted on read here; one that cannot be decrypted reads as an empty string, so Stripe reads
 * as not connected.
 *
 * @since 5.31.3.1
 * @since 5.31.4 Declares the credentials to the secret registry of common instead of encrypting them itself.
 */
final class Storage {
	/**
	 * Modes the signup data holds credentials for.
	 *
	 * @since 5.31.3.1
	 *
	 * @var string[]
	 */
	private const MODES = [ 'live', 'sandbox' ];

	/**
	 * Fields of each mode in the signup data that hold a credential.
	 *
	 * @since 5.31.3.1
	 *
	 * @var string[]
	 */
	private const TOKEN_FIELDS = [ 'access_token', 'refresh_token' ];

	/**
	 * The Stripe merchant.
	 *
	 * @since 5.31.3.1
	 *
	 * @var Merchant
	 */
	private Merchant $merchant;

	/**
	 * Storage constructor.
	 *
	 * @since 5.31.3.1
	 *
	 * @param Merchant $merchant The Stripe merchant.
	 */
	public function __construct( Merchant $merchant ) {
		$this->merchant = $merchant;
	}

	/**
	 * Declares the locations of the Stripe credentials, with the contexts they were first encrypted with.
	 *
	 * @since 5.31.4
	 *
	 * @param Registry $registry The secret registry.
	 *
	 * @return void
	 */
	public function declare_secrets( Registry $registry ): void {
		foreach ( $this->get_secrets() as [ $location, $fields ] ) {
			$registry->add( $location, ...$fields );
		}
	}

	/**
	 * Removes the declarations of the Stripe credentials. The stored values stay as they are.
	 *
	 * @since 5.31.4
	 *
	 * @param Registry $registry The secret registry.
	 *
	 * @return void
	 */
	public function remove_secrets( Registry $registry ): void {
		foreach ( $this->get_secrets() as [ $location, $fields ] ) {
			$registry->remove( $location, ...$fields );
		}
	}

	/**
	 * Returns the signup data with each access and refresh token encrypted.
	 *
	 * @since 5.31.3.1
	 * @deprecated 5.31.4 Common's secret registry encrypts the signup data as it is stored. Use `Registry::encrypt()`.
	 *
	 * @param mixed $signup_data The signup data about to be stored.
	 *
	 * @return mixed
	 */
	public function encrypt_signup_data( $signup_data ) {
		_deprecated_function( __METHOD__, '5.31.4', 'TEC\Common\Encryption\Secrets\Registry::encrypt' );

		if ( ! class_exists( Registry::class ) ) {
			return $signup_data;
		}

		$name = $this->merchant->get_signup_data_key();

		// The value is not compared with the stored one, so it is encrypted as it is.
		return tribe( Registry::class )->encrypt( new Option( $name ), $name, $signup_data, null, true );
	}

	/**
	 * Returns the Tribe options with the webhook signing secret and the known webhook secrets encrypted.
	 *
	 * A signing secret or known webhooks stored with a secret that cannot be decrypted are kept, unless the new options
	 * replace them or drop them altogether, so restoring the key that encrypted them makes them readable again. An
	 * empty signing secret does not replace one that cannot be decrypted.
	 *
	 * @since 5.31.3.1
	 * @deprecated 5.31.4 Common's secret registry encrypts the Tribe options as they are stored. Use `Registry::encrypt()`.
	 *
	 * @param mixed $settings     The Tribe options about to be stored.
	 * @param mixed $old_settings The Tribe options stored now.
	 *
	 * @return mixed
	 */
	public function encrypt_settings( $settings, $old_settings = [] ) {
		_deprecated_function( __METHOD__, '5.31.4', 'TEC\Common\Encryption\Secrets\Registry::encrypt' );

		if ( ! class_exists( Registry::class ) ) {
			return $settings;
		}

		return tribe( Registry::class )->encrypt( new Option( Tribe_Main::OPTIONNAME ), Tribe_Main::OPTIONNAME, $settings, $old_settings );
	}

	/**
	 * Returns a Tribe option decrypted when it is the webhook signing secret or the known webhooks.
	 *
	 * A known webhook whose secret cannot be decrypted is left out, so its ID is not sent to WhoDat as one whose secret
	 * this site holds, and WhoDat creates a webhook with a new secret instead.
	 *
	 * @since 5.31.3.1
	 *
	 * @param mixed  $value         The option value.
	 * @param mixed  $default_value The option default.
	 * @param string $option_name   The option name.
	 *
	 * @return mixed
	 */
	public function decrypt_setting( $value, $default_value, $option_name ) {
		if ( Webhooks::$option_webhooks_signing_key === $option_name && is_string( $value ) ) {
			return $this->decrypt( $value, $option_name );
		}

		if ( Webhooks::OPTION_KNOWN_WEBHOOKS === $option_name && is_array( $value ) ) {
			foreach ( $value as $id => $secret ) {
				if ( ! is_string( $secret ) ) {
					continue;
				}

				if ( $this->is_unreadable( $secret, $option_name ) ) {
					unset( $value[ $id ] );
					continue;
				}

				$value[ $id ] = $this->decrypt( $secret, $option_name );
			}
		}

		return $value;
	}

	/**
	 * Returns a stored access token decrypted.
	 *
	 * @since 5.31.3.1
	 *
	 * @param string $access_token The stored access token.
	 * @param string $mode         The mode the access token is for, live or sandbox.
	 *
	 * @return string
	 */
	public function decrypt_access_token( string $access_token, string $mode ): string {
		return $this->decrypt( $access_token, $this->get_token_context( $mode, 'access_token' ) );
	}

	/**
	 * Returns whether the access token of the active mode is encrypted but cannot be decrypted.
	 *
	 * @since 5.31.3.1
	 * @since 5.31.4 Asks the secret registry of common when it has one.
	 *
	 * @return bool
	 */
	public function is_access_token_unreadable(): bool {
		if ( ! class_exists( Registry::class ) ) {
			$mode = $this->merchant->get_mode();
			$keys = get_option( $this->merchant->get_signup_data_key() );

			return isset( $keys[ $mode ]->access_token )
				&& is_string( $keys[ $mode ]->access_token )
				&& $this->is_unreadable( $keys[ $mode ]->access_token, $this->get_token_context( $mode, 'access_token' ) );
		}

		return tribe( Registry::class )->is_unreadable( $this->merchant->get_signup_data_key(), $this->merchant->get_mode() . '.access_token' );
	}

	/**
	 * Saves the signup data and the Tribe options again when they hold a credential stored without encryption, or one
	 * stored encrypted while TEC_DISABLE_ENCRYPTION is true.
	 *
	 * @since 5.31.3.1
	 * @deprecated 5.31.4 Common's secret registry converts stored values on an admin request. Use `Registry::convert()`.
	 *
	 * @return void
	 */
	public function encrypt_stored_values(): void {
		_deprecated_function( __METHOD__, '5.31.4', 'TEC\Common\Encryption\Secrets\Registry::convert' );

		if ( ! class_exists( Registry::class ) ) {
			return;
		}

		foreach ( [ $this->merchant->get_signup_data_key(), Tribe_Main::OPTIONNAME ] as $name ) {
			tribe( Registry::class )->convert( new Option( $name ), $name );
		}
	}

	/**
	 * Returns a stored value decrypted.
	 *
	 * @since 5.31.3.1
	 *
	 * @param string $value   The stored value.
	 * @param string $context The field the value is stored in.
	 *
	 * @return string
	 */
	private function decrypt( string $value, string $context ): string {
		$encryption = new Encryption( $value, $context );

		if ( ! $encryption->is_encrypted() ) {
			return $value;
		}

		return $encryption->decrypt() ?? '';
	}

	/**
	 * Returns whether a stored value is encrypted but cannot be decrypted.
	 *
	 * @since 5.31.3.1
	 *
	 * @param string $value   The stored value.
	 * @param string $context The field the value is stored in.
	 *
	 * @return bool
	 */
	private function is_unreadable( string $value, string $context ): bool {
		$encryption = new Encryption( $value, $context );

		return $encryption->is_encrypted() && null === $encryption->decrypt();
	}

	/**
	 * Returns the locations of the Stripe credentials and their fields.
	 *
	 * @since 5.31.4
	 *
	 * @return array<array{0: Option, 1: Field[]}>
	 */
	private function get_secrets(): array {
		$token_fields = [];

		foreach ( self::MODES as $mode ) {
			foreach ( self::TOKEN_FIELDS as $field ) {
				$token_fields[] = new Field( $mode . '.' . $field, $this->get_token_context( $mode, $field ) );
			}
		}

		return [
			[ new Option( $this->merchant->get_signup_data_key() ), $token_fields ],
			[
				new Option( Tribe_Main::OPTIONNAME ),
				[
					new Field( Webhooks::$option_webhooks_signing_key, Webhooks::$option_webhooks_signing_key ),
					// A known webhook that cannot be decrypted is left out, so WhoDat creates a webhook with a new secret.
					new Field( Webhooks::OPTION_KNOWN_WEBHOOKS . '.*', Webhooks::OPTION_KNOWN_WEBHOOKS, Field::UNREADABLE_DROP ),
				],
			],
		];
	}

	/**
	 * Returns the context a token of the signup data is encrypted with.
	 *
	 * @since 5.31.3.1
	 *
	 * @param string $mode  The mode, live or sandbox.
	 * @param string $field The token field.
	 *
	 * @return string
	 */
	private function get_token_context( string $mode, string $field ): string {
		return $mode . '_' . $field;
	}
}
