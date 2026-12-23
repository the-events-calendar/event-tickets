<?php
/**
 * Asks administrators to refresh the API key of the Event Tickets Plus app when the stored one cannot be decrypted.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\QR\Key_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\QR\Key_Storage;

use TEC\Common\QR\Controller as Common_Controller;
use TEC\Tickets\Admin\Abstract_Unreadable_Secret_Notice;
use TEC\Tickets\QR\Settings;
use Tribe\Tickets\Admin\Settings as Plugin_Settings;

/**
 * Shows an error notice while the stored API key cannot be decrypted and the settings that refresh it are available.
 *
 * @since 5.31.4
 */
final class Unreadable_Notice extends Abstract_Unreadable_Secret_Notice {
	/**
	 * The notice ID.
	 *
	 * @since 5.31.4
	 *
	 * @var string
	 */
	private const ID = 'tec-tickets-qr-api-key-unreadable';

	/**
	 * The QR settings.
	 *
	 * @since 5.31.4
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Unreadable_Notice constructor.
	 *
	 * @since 5.31.4
	 *
	 * @param Settings $settings The QR settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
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
	 * Returns whether the stored API key cannot be decrypted while the settings that refresh it are available.
	 *
	 * @since 5.31.4
	 *
	 * @return bool
	 */
	protected function should_show(): bool {
		return $this->is_fix_reachable() && $this->settings->is_api_key_unreadable();
	}

	/**
	 * Returns whether the settings that refresh the key are available: the banner that holds the Refresh link belongs
	 * to Event Tickets Plus and shows only while the QR codes can be used.
	 *
	 * @since 5.31.4
	 *
	 * @return bool
	 */
	private function is_fix_reachable(): bool {
		return class_exists( 'Tribe__Tickets_Plus__Main' ) && tribe( Common_Controller::class )->can_use();
	}

	/**
	 * Returns the notice message, escaped.
	 *
	 * @since 5.31.4
	 *
	 * @return string
	 */
	protected function get_message(): string {
		$url = tribe( Plugin_Settings::class )->get_url(
			[
				'tab'  => 'integrations',
				'page' => Plugin_Settings::$settings_page_id,
			]
		);

		return '<p>' . esc_html__( 'The Event Tickets Plus app cannot check attendees in because Event Tickets cannot read the saved API key. This happens when the security keys in wp-config.php change after the key was saved.', 'event-tickets' ) . '</p><p>' . sprintf(
			// Translators: %1$s is the opening link tag to the Integrations settings, %2$s is the closing link tag.
			esc_html__( 'To check attendees in again, open the %1$sIntegrations settings%2$s, refresh the API key and scan the new QR code in the app.', 'event-tickets' ),
			'<a href="' . esc_url( $url ) . '">',
			'</a>'
		) . '</p>';
	}
}
