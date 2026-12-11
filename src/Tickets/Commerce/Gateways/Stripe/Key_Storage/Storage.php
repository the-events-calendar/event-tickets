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
use TEC\Tickets\Commerce\Gateways\Stripe\Merchant;
use TEC\Tickets\Commerce\Gateways\Stripe\Webhooks;
use Tribe__Main as Tribe_Main;

/**
 * Encrypts the Stripe access tokens in the signup data and the webhook secrets in the Tribe options, and decrypts them.
 *
 * A value that is empty or already encrypted is stored as it is. A value that cannot be encrypted is stored as it is
 * too, so payments keep working. A value stored without encryption reads as it is; one that cannot be decrypted reads
 * as an empty string, so Stripe reads as not connected.
 *
 * Defining TEC_DISABLE_ENCRYPTION as true stores the credentials decrypted.
 *
 * @since 5.31.3.1
 */
final class Storage {
	/**
	 * Name of the constant that, defined as true, stores the credentials decrypted. Values encrypted before it was
	 * defined are stored decrypted on the next admin request; removing it encrypts them again the same way. Values
	 * that cannot be decrypted are kept as they are.
	 *
	 * @since 5.31.3.1
	 *
	 * @var string
	 */
	private const DISABLE_CONSTANT = 'TEC_DISABLE_ENCRYPTION';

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
	 * Returns the signup data with each access and refresh token encrypted.
	 *
	 * @since 5.31.3.1
	 *
	 * @param mixed $signup_data The signup data about to be stored.
	 *
	 * @return mixed
	 */
	public function encrypt_signup_data( $signup_data ) {
		if ( ! is_array( $signup_data ) ) {
			return $signup_data;
		}

		foreach ( self::MODES as $mode ) {
			if ( ! isset( $signup_data[ $mode ] ) || ! is_object( $signup_data[ $mode ] ) ) {
				continue;
			}

			$credentials = clone $signup_data[ $mode ];

			foreach ( self::TOKEN_FIELDS as $field ) {
				if ( isset( $credentials->{$field} ) ) {
					$credentials->{$field} = $this->encrypt( $credentials->{$field}, $this->get_token_context( $mode, $field ) );
				}
			}

			$signup_data[ $mode ] = $credentials;
		}

		return $signup_data;
	}

	/**
	 * Returns the Tribe options with the webhook signing secret and the known webhook secrets encrypted.
	 *
	 * A signing secret or known webhooks stored with a secret that cannot be decrypted are kept, unless the new options
	 * replace them or drop them altogether, so restoring the key that encrypted them makes them readable again. An
	 * empty signing secret does not replace one that cannot be decrypted.
	 *
	 * @since 5.31.3.1
	 *
	 * @param mixed $settings     The Tribe options about to be stored.
	 * @param mixed $old_settings The Tribe options stored now.
	 *
	 * @return mixed
	 */
	public function encrypt_settings( $settings, $old_settings = [] ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		$signing_key = Webhooks::$option_webhooks_signing_key;

		if ( isset( $settings[ $signing_key ] ) ) {
			$settings[ $signing_key ] = $this->encrypt( $settings[ $signing_key ], $signing_key );
			$stored_signing_key       = is_array( $old_settings ) ? ( $old_settings[ $signing_key ] ?? null ) : null;

			if (
				'' === $settings[ $signing_key ]
				&& is_string( $stored_signing_key )
				&& $this->is_unreadable( $stored_signing_key, $signing_key )
			) {
				$settings[ $signing_key ] = $stored_signing_key;
			}
		}

		$known_webhooks = Webhooks::OPTION_KNOWN_WEBHOOKS;

		if ( isset( $settings[ $known_webhooks ] ) && is_array( $settings[ $known_webhooks ] ) ) {
			foreach ( $settings[ $known_webhooks ] as $id => $secret ) {
				$settings[ $known_webhooks ][ $id ] = $this->encrypt( $secret, $known_webhooks );
			}

			$settings[ $known_webhooks ] += $this->get_unreadable_known_webhooks( $old_settings );
		}

		return $settings;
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
	 *
	 * @return bool
	 */
	public function is_access_token_unreadable(): bool {
		$mode         = $this->merchant->get_mode();
		$signup_data  = get_option( $this->merchant->get_signup_data_key() );
		$access_token = $signup_data[ $mode ]->access_token ?? null;

		if ( ! is_string( $access_token ) ) {
			return false;
		}

		return $this->is_unreadable( $access_token, $this->get_token_context( $mode, 'access_token' ) );
	}

	/**
	 * Saves the signup data and the Tribe options again when they hold a credential stored without encryption, or one
	 * stored encrypted while TEC_DISABLE_ENCRYPTION is true.
	 *
	 * The check reads autoloaded options only, so it can run on every admin request until no such credential is left.
	 *
	 * @since 5.31.3.1
	 *
	 * @return void
	 */
	public function encrypt_stored_values(): void {
		$signup_data_key = $this->merchant->get_signup_data_key();
		$signup_data     = get_option( $signup_data_key );

		if ( maybe_serialize( $this->encrypt_signup_data( $signup_data ) ) !== maybe_serialize( $signup_data ) ) {
			update_option( $signup_data_key, $signup_data );
		}

		$settings = get_option( Tribe_Main::OPTIONNAME );

		if ( $this->encrypt_settings( $settings ) !== $settings ) {
			update_option( Tribe_Main::OPTIONNAME, $settings );
		}
	}

	/**
	 * Returns a value encrypted when it is a non-empty string stored without encryption. While TEC_DISABLE_ENCRYPTION
	 * is true, returns it decrypted instead, or as it is when it cannot be decrypted.
	 *
	 * @since 5.31.3.1
	 *
	 * @param mixed  $value   The value about to be stored.
	 * @param string $context The field the value is stored in.
	 *
	 * @return mixed
	 */
	private function encrypt( $value, string $context ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return $value;
		}

		$encryption = new Encryption( $value, $context );

		if ( $this->is_disabled() ) {
			return $encryption->is_encrypted() ? ( $encryption->decrypt() ?? $value ) : $value;
		}

		if ( $encryption->is_encrypted() ) {
			return $value;
		}

		return $encryption->encrypt() ?? $value;
	}

	/**
	 * Returns whether TEC_DISABLE_ENCRYPTION is defined as true.
	 *
	 * @since 5.31.3.1
	 *
	 * @return bool
	 */
	private function is_disabled(): bool {
		return defined( self::DISABLE_CONSTANT ) && true === constant( self::DISABLE_CONSTANT );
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
	 * Returns the known webhooks of the Tribe options whose secret cannot be decrypted.
	 *
	 * @since 5.31.3.1
	 *
	 * @param mixed $settings The Tribe options.
	 *
	 * @return array<string, string>
	 */
	private function get_unreadable_known_webhooks( $settings ): array {
		$known_webhooks = Webhooks::OPTION_KNOWN_WEBHOOKS;

		if ( ! is_array( $settings ) || ! isset( $settings[ $known_webhooks ] ) || ! is_array( $settings[ $known_webhooks ] ) ) {
			return [];
		}

		$unreadable = [];

		foreach ( $settings[ $known_webhooks ] as $id => $secret ) {
			if ( is_string( $secret ) && $this->is_unreadable( $secret, $known_webhooks ) ) {
				$unreadable[ $id ] = $secret;
			}
		}

		return $unreadable;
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
