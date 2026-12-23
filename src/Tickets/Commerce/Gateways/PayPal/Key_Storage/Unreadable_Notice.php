<?php
/**
 * Asks administrators to connect PayPal again when its stored client secret cannot be decrypted.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\Commerce\Gateways\PayPal\Key_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\Commerce\Gateways\PayPal\Key_Storage;

use TEC\Common\Encryption\Secrets\Registry;
use TEC\Common\StellarWP\AdminNotices\AdminNotices;
use TEC\Tickets\Commerce\Gateways\PayPal\Gateway;
use TEC\Tickets\Commerce\Gateways\PayPal\Merchant;
use TEC\Tickets\Commerce\Payments_Tab;
use Tribe\Tickets\Admin\Settings as Plugin_Settings;

/**
 * Shows an error notice while Tickets Commerce is on and the client secret of the active PayPal mode cannot be
 * decrypted. An access token that cannot be decrypted is fetched again with the client secret and needs no notice.
 *
 * @since 5.31.4
 */
final class Unreadable_Notice {
	/**
	 * The notice ID.
	 *
	 * @since 5.31.4
	 *
	 * @var string
	 */
	private const ID = 'tec-tickets-commerce-paypal-unreadable-keys';

	/**
	 * The secret registry.
	 *
	 * @since 5.31.4
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * Unreadable_Notice constructor.
	 *
	 * @since 5.31.4
	 *
	 * @param Registry $registry The secret registry.
	 */
	public function __construct( Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * Registers the notice. Its condition runs when the notice renders, so no merchant is built before then.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	public function register(): void {
		// `admin_init` can fire more than once in a process: replace the notice rather than collide with it.
		AdminNotices::removeNotice( self::ID );

		AdminNotices::show( self::ID, fn(): string => $this->get_message() )
			->when( fn(): bool => $this->is_client_secret_unreadable() )
			->ifUserCan( 'manage_options' )
			->asError()
			->notDismissible()
			->withoutAutoParagraph();
	}

	/**
	 * Returns whether Tickets Commerce is on and the client secret of its active mode cannot be decrypted.
	 *
	 * @since 5.31.4
	 *
	 * @return bool
	 */
	private function is_client_secret_unreadable(): bool {
		return tec_tickets_commerce_is_enabled()
			&& $this->registry->is_unreadable( tribe( Merchant::class )->get_account_key(), 'client_secret' );
	}

	/**
	 * Returns the notice message, escaped.
	 *
	 * @since 5.31.4
	 *
	 * @return string
	 */
	private function get_message(): string {
		$url = tribe( Plugin_Settings::class )->get_url(
			[
				'tab'                                      => Payments_Tab::$slug,
				Payments_Tab::$key_current_section_get_var => Gateway::get_key(),
			]
		);

		return '<p>' . esc_html__( 'Event Tickets cannot read the saved PayPal connection, so PayPal payments are paused. This happens when the security keys in wp-config.php change after PayPal was connected.', 'event-tickets' ) . '</p><p>' . sprintf(
			// Translators: %1$s is the opening link tag to the PayPal settings, %2$s is the closing link tag.
			esc_html__( 'To take payments again, open the %1$sPayPal settings%2$s and connect PayPal again.', 'event-tickets' ),
			'<a href="' . esc_url( $url ) . '">',
			'</a>'
		) . '</p>';
	}
}
