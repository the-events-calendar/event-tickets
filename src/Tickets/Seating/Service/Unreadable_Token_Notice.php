<?php
/**
 * Asks administrators to connect Seating again when its stored token cannot be decrypted.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\Seating\Service
 */

declare( strict_types=1 );

namespace TEC\Tickets\Seating\Service;

use TEC\Common\Encryption\Secrets\Network_Option;
use TEC\Common\Libraries\Provider as Libraries_Provider;
use TEC\Common\StellarWP\AdminNotices\AdminNotices;
use TEC\Common\StellarWP\Uplink\Auth\Token\Contracts\Token_Manager;
use Throwable;

/**
 * Shows an error notice while the stored Seating token cannot be decrypted, since seated ticket sales are paused until
 * Seating is connected again. The option holds a token per product, so only Seating's own token is checked.
 *
 * @since 5.31.4
 */
final class Unreadable_Token_Notice {
	/**
	 * The notice ID.
	 *
	 * @since 5.31.4
	 *
	 * @var string
	 */
	public const ID = 'tec-tickets-seating-unreadable-token';

	/**
	 * The slug Uplink stores the Seating token under.
	 *
	 * @since 5.31.4
	 *
	 * @var string
	 */
	private const SLUG = 'tec-seating';

	/**
	 * The provider of the hook prefix Uplink builds the token option name from.
	 *
	 * @since 5.31.4
	 *
	 * @var Libraries_Provider
	 */
	private Libraries_Provider $libraries;

	/**
	 * Unreadable_Token_Notice constructor.
	 *
	 * @since 5.31.4
	 *
	 * @param Libraries_Provider $libraries The provider of the hook prefix Uplink builds the token option name from.
	 */
	public function __construct( Libraries_Provider $libraries ) {
		$this->libraries = $libraries;
	}

	/**
	 * Registers the notice.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	public function register(): void {
		// `admin_init` can fire more than once in a process: replace the notice rather than collide with it.
		AdminNotices::removeNotice( self::ID );
		AdminNotices::show( self::ID, fn(): string => $this->get_message() )
			->when( fn(): bool => $this->is_token_unreadable() )
			->ifUserCan( 'manage_options' )
			->asError()
			->notDismissible()
			->withoutAutoParagraph();
	}

	/**
	 * Returns whether the Seating token is stored but reads empty, which is how a token that cannot be decrypted reads.
	 * The token is the Seating element of the array of tokens, or the single string an older Uplink stored.
	 *
	 * The option name is built as Uplink builds it, since Uplink binds its token manager only when it is enabled.
	 * A failed read of the stored row shows no notice, as the registry's own check does.
	 *
	 * @since 5.31.4
	 *
	 * @return bool
	 */
	private function is_token_unreadable(): bool {
		$name = $this->libraries->get_hook_prefix() . '_' . Token_Manager::TOKEN_SUFFIX;

		try {
			$stored = ( new Network_Option( $name ) )->read( $name );
		} catch ( Throwable $exception ) {
			return false;
		}

		return null !== $stored
			&& '' !== $this->get_token( maybe_unserialize( $stored ) )
			&& '' === $this->get_token( get_network_option( get_current_network_id(), $name, [] ) );
	}

	/**
	 * Returns the Seating token of an option value, or an empty string when it holds none.
	 *
	 * @since 5.31.4
	 *
	 * @param mixed $value The option value: the array of tokens by product slug, or the single legacy string.
	 *
	 * @return string
	 */
	private function get_token( $value ): string {
		$token = is_array( $value ) ? ( $value[ self::SLUG ] ?? '' ) : $value;

		return is_string( $token ) ? $token : '';
	}

	/**
	 * Returns the notice message, escaped.
	 *
	 * @since 5.31.4
	 *
	 * @return string
	 */
	private function get_message(): string {
		$url = tribe( Service::class )->get_status()->get_connect_url();

		return '<p>' . esc_html__( 'Event Tickets cannot read the saved Seating connection, so seated ticket sales are paused. This happens when the security keys in wp-config.php change after Seating was connected.', 'event-tickets' ) . '</p><p>' . sprintf(
			// Translators: %1$s is the opening link tag to the Licenses settings, %2$s is the closing link tag.
			esc_html__( 'To sell seated tickets again, open the %1$sLicenses settings%2$s and connect Seating again.', 'event-tickets' ),
			'<a href="' . esc_url( $url ) . '">',
			'</a>'
		) . '</p>';
	}
}
