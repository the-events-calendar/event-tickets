<?php
/**
 * Asks administrators to reconnect Stripe when its stored access token cannot be decrypted.
 *
 * @since 5.31.3.1
 *
 * @package TEC\Tickets\Commerce\Gateways\Stripe\Key_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\Commerce\Gateways\Stripe\Key_Storage;

use TEC\Tickets\Admin\Abstract_Unreadable_Secret_Notice;
use TEC\Tickets\Commerce\Gateways\Stripe\Gateway;
use Tribe\Tickets\Admin\Settings as Plugin_Settings;

/**
 * Shows an error notice while the access token of the active Stripe mode cannot be decrypted.
 *
 * @since 5.31.3.1
 * @since 5.31.4 Extends the shared unreadable secret notice.
 */
final class Unreadable_Notice extends Abstract_Unreadable_Secret_Notice {
	/**
	 * The notice ID.
	 *
	 * @since 5.31.3.1
	 *
	 * @var string
	 */
	private const ID = 'tec-tickets-commerce-stripe-unreadable-keys';

	/**
	 * The Stripe credential storage.
	 *
	 * @since 5.31.3.1
	 *
	 * @var Storage
	 */
	private Storage $storage;

	/**
	 * Unreadable_Notice constructor.
	 *
	 * @since 5.31.3.1
	 *
	 * @param Storage $storage The Stripe credential storage.
	 */
	public function __construct( Storage $storage ) {
		$this->storage = $storage;
	}

	/**
	 * Returns the notice ID.
	 *
	 * @since 5.31.4
	 *
	 * @return string
	 */
	protected function get_id(): string {
		return self::ID;
	}

	/**
	 * Returns whether the access token of the active Stripe mode cannot be decrypted.
	 *
	 * @since 5.31.4
	 *
	 * @return bool
	 */
	protected function should_show(): bool {
		return $this->storage->is_access_token_unreadable();
	}

	/**
	 * Returns the notice message, escaped.
	 *
	 * @since 5.31.3.1
	 * @since 5.31.4 Made protected, as the shared notice calls it.
	 *
	 * @return string
	 */
	protected function get_message(): string {
		$url = tribe( Plugin_Settings::class )->get_url(
			[
				'tab'  => Gateway::get_key(),
				'page' => Plugin_Settings::$settings_page_id,
			]
		);

		return '<p>' . esc_html__( 'Event Tickets cannot read the saved Stripe connection, so Stripe payments are paused. This happens when the security keys in wp-config.php change after Stripe was connected.', 'event-tickets' ) . '</p><p>' . sprintf(
			// Translators: %1$s is the opening link tag to the Stripe settings, %2$s is the closing link tag.
			esc_html__( 'To take payments again, open the %1$sStripe settings%2$s and connect Stripe again.', 'event-tickets' ),
			'<a href="' . esc_url( $url ) . '">',
			'</a>'
		) . '</p>';
	}
}
