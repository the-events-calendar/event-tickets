<?php
/**
 * Square Notices Controller
 *
 * @since 5.24.0
 *
 * @package TEC\Tickets\Commerce\Gateways\Square\Notices
 */

namespace TEC\Tickets\Commerce\Gateways\Square;

use TEC\Common\Contracts\Provider\Controller as Controller_Contract;
use TEC\Common\Contracts\Container;
use TEC\Common\Encryption\Secrets\Registry;
use TEC\Tickets\Commerce\Gateways\Square\Token\Refresh_Status;
use TEC\Tickets\Commerce\Settings as Commerce_Settings;

/**
 * Class Controller
 *
 * @since 5.24.0
 *
 * @package TEC\Tickets\Commerce\Gateways\Square\Notices
 */
class Notices_Controller extends Controller_Contract {
	/**
	 * Webhook notice slug.
	 *
	 * @since 5.24.0
	 *
	 * @var string
	 */
	public const WEBHOOK_NOTICE_SLUG = 'tec-tickets-commerce-square-webhook-notice';

	/**
	 * Not ready to sell notice slug.
	 *
	 * @since 5.24.0
	 *
	 * @var string
	 */
	public const NOT_READY_TO_SELL_NOTICE_SLUG = 'tec-tickets-commerce-square-not-ready-to-sell-notice';

	/**
	 * Currency mismatch notice slug.
	 *
	 * @since 5.24.0
	 *
	 * @var string
	 */
	public const CURRENCY_MISMATCH_NOTICE_SLUG = 'tec-tickets-commerce-square-currency-mismatch-notice';

	/**
	 * Just onboarded notice slug.
	 *
	 * @since 5.24.0
	 *
	 * @var string
	 */
	public const JUST_ONBOARDED_NOTICE_SLUG = 'tec-tickets-commerce-square-just-onboarded-notice';

	/**
	 * Remotely disconnected notice slug.
	 *
	 * @since 5.24.0
	 *
	 * @var string
	 */
	public const REMOTELY_DISCONNECTED_NOTICE_SLUG = 'tec-tickets-commerce-square-remotely-disconnected-notice';

	/**
	 * Token rejected notice slug.
	 *
	 * @since 5.29.5
	 *
	 * @var string
	 */
	public const TOKEN_INVALID_NOTICE_SLUG = 'tec-tickets-commerce-square-token-invalid-notice';

	/**
	 * Token refresh failing notice slug.
	 *
	 * @since 5.29.5
	 *
	 * @var string
	 */
	public const TOKEN_REFRESH_FAILING_NOTICE_SLUG = 'tec-tickets-commerce-square-token-refresh-failing-notice';

	/**
	 * Unreadable credentials notice slug.
	 *
	 * @since 5.31.4
	 *
	 * @var string
	 */
	public const UNREADABLE_CREDENTIALS_NOTICE_SLUG = 'tec-tickets-commerce-square-unreadable-credentials-notice';

	/**
	 * How many consecutive refresh failures the notice waits for.
	 *
	 * Below the disconnect threshold in Refresh_Client, so the warning has room to appear while the
	 * connection is still working, but high enough that a single bad response does not raise it.
	 *
	 * @since 5.29.5
	 *
	 * @var int
	 */
	public const REFRESH_FAILURES_BEFORE_NOTICE = 3;

	/**
	 * Webhooks instance.
	 *
	 * @since 5.24.0
	 *
	 * @var Webhooks
	 */
	private Webhooks $webhooks;

	/**
	 * Gateway instance.
	 *
	 * @since 5.24.0
	 *
	 * @var Gateway
	 */
	private Gateway $gateway;

	/**
	 * Merchant instance.
	 *
	 * @since 5.24.0
	 *
	 * @var Merchant
	 */
	private Merchant $merchant;

	/**
	 * Token refresh status instance.
	 *
	 * @since 5.29.5
	 *
	 * @var Refresh_Status
	 */
	private Refresh_Status $refresh_status;

	/**
	 * Constructor.
	 *
	 * @since 5.24.0
	 * @since 5.29.5 Added the $refresh_status parameter.
	 *
	 * @param Container      $container      Container instance.
	 * @param Webhooks       $webhooks       Webhooks instance.
	 * @param Gateway        $gateway        Gateway instance.
	 * @param Merchant       $merchant       Merchant instance.
	 * @param Refresh_Status $refresh_status Token refresh status instance.
	 */
	public function __construct( Container $container, Webhooks $webhooks, Gateway $gateway, Merchant $merchant, Refresh_Status $refresh_status ) {
		parent::__construct( $container );
		$this->webhooks       = $webhooks;
		$this->gateway        = $gateway;
		$this->merchant       = $merchant;
		$this->refresh_status = $refresh_status;
	}

	/**
	 * Register the notice providers.
	 *
	 * @since 5.24.0
	 *
	 * @return void
	 */
	public function do_register(): void {
		tribe_notice(
			self::WEBHOOK_NOTICE_SLUG,
			[ $this, 'render_webhook_notice' ],
			[
				'type'     => 'error',
				'dismiss'  => false,
				'priority' => 10,
			],
			[ $this, 'should_display_webhook_notice' ]
		);

		tribe_notice(
			self::NOT_READY_TO_SELL_NOTICE_SLUG,
			[ $this, 'render_not_ready_to_sell_notice' ],
			[
				'type'     => 'error',
				'dismiss'  => false,
				'priority' => 10,
			],
			[ $this, 'should_display_not_ready_to_sell_notice' ]
		);

		tribe_notice(
			self::CURRENCY_MISMATCH_NOTICE_SLUG,
			[ $this, 'render_currency_mismatch_notice' ],
			[
				'type'     => 'error',
				'dismiss'  => false,
				'priority' => 10,
			],
			[ $this, 'should_display_currency_mismatch_notice' ]
		);

		tribe_notice(
			self::JUST_ONBOARDED_NOTICE_SLUG,
			[ $this, 'render_just_onboarded_notice' ],
			[
				'type'     => 'success',
				'dismiss'  => false,
				'priority' => 10,
			],
			[ $this, 'should_display_just_onboarded_notice' ]
		);

		tribe_notice(
			self::REMOTELY_DISCONNECTED_NOTICE_SLUG,
			[ $this, 'render_remotely_disconnected_notice' ],
			[
				'type'     => 'error',
				'dismiss'  => false,
				'priority' => 10,
			],
			[ $this, 'should_display_remotely_disconnected_notice' ]
		);

		tribe_notice(
			self::TOKEN_INVALID_NOTICE_SLUG,
			[ $this, 'render_token_invalid_notice' ],
			[
				'type'     => 'error',
				'dismiss'  => false,
				'priority' => 10,
			],
			[ $this, 'should_display_token_invalid_notice' ]
		);

		tribe_notice(
			self::TOKEN_REFRESH_FAILING_NOTICE_SLUG,
			[ $this, 'render_token_refresh_failing_notice' ],
			[
				'type'     => 'warning',
				'dismiss'  => false,
				'priority' => 10,
			],
			[ $this, 'should_display_token_refresh_failing_notice' ]
		);

		// Without the secret registry, in an older common, no value is stored encrypted, so none can be unreadable.
		if ( class_exists( Registry::class ) ) {
			tribe_notice(
				self::UNREADABLE_CREDENTIALS_NOTICE_SLUG,
				[ $this, 'render_unreadable_credentials_notice' ],
				[
					'type'     => 'error',
					'dismiss'  => false,
					'priority' => 10,
				],
				[ $this, 'should_display_unreadable_credentials_notice' ]
			);
		}
	}

	/**
	 * Unregisters the notice providers.
	 *
	 * @since 5.24.0
	 *
	 * @return void
	 */
	public function unregister(): void {
		foreach ( [
			self::WEBHOOK_NOTICE_SLUG,
			self::NOT_READY_TO_SELL_NOTICE_SLUG,
			self::CURRENCY_MISMATCH_NOTICE_SLUG,
			self::JUST_ONBOARDED_NOTICE_SLUG,
			self::REMOTELY_DISCONNECTED_NOTICE_SLUG,
			self::TOKEN_INVALID_NOTICE_SLUG,
			self::TOKEN_REFRESH_FAILING_NOTICE_SLUG,
			self::UNREADABLE_CREDENTIALS_NOTICE_SLUG,
		] as $slug ) {
			tec_remove_notice( $slug );
		}
	}

	/**
	 * Determines if the just onboarded notice should be displayed.
	 *
	 * @since 5.24.0
	 *
	 * @return bool
	 */
	public function should_display_just_onboarded_notice(): bool {
		if ( ! tribe( Assets::class )->is_square_section() ) {
			return false;
		}

		$onboarded_at = (int) Commerce_Settings::get( 'tickets_commerce_gateways_square_just_onboarded_%s', [], 0 );

		if ( ! $onboarded_at ) {
			return false;
		}

		return time() - $onboarded_at >= 0 && time() - $onboarded_at <= 20 * MINUTE_IN_SECONDS;
	}

	/**
	 * Determines if the webhook notice should be displayed.
	 *
	 * @since 5.24.0
	 *
	 * @return bool
	 */
	public function should_display_webhook_notice(): bool {
		// Only show on admin pages.
		if ( ! is_admin() ) {
			return false;
		}

		// If Square gateway is not enabled, don't show the notice.
		if ( ! $this->gateway->is_enabled() ) {
			return false;
		}

		// If Square gateway is not enabled, don't show the notice.
		if ( ! $this->gateway->is_active() ) {
			return false;
		}

		// Don't show on tickets admin pages where we already have inline notices.
		$screen = get_current_screen();
		if ( $screen && ! $this->is_tickets_admin_page( $screen->id ) ) {
			return false;
		}

		if ( $this->webhooks->is_webhook_expired() ) {
			return true;
		}

		return ! $this->webhooks->is_webhook_healthy();
	}

	/**
	 * Determines if the not ready to sell notice should be displayed.
	 *
	 * @since 5.24.0
	 *
	 * @return bool
	 */
	public function should_display_not_ready_to_sell_notice(): bool {
		if ( ! is_admin() ) {
			return false;
		}

		if ( ! $this->gateway->is_enabled() ) {
			return false;
		}

		if ( ! $this->gateway->is_active() ) {
			return false;
		}

		return ! (bool) $this->merchant->get_location_id();
	}

	/**
	 * Determines if the remotely disconnected notice should be displayed.
	 *
	 * @since 5.24.0
	 *
	 * @return bool
	 */
	public function should_display_remotely_disconnected_notice(): bool {
		if ( ! is_admin() ) {
			return false;
		}

		$remotely_disconnected_at = (int) Commerce_Settings::get( 'tickets_commerce_gateways_square_remotely_disconnected_%s', [], 0 );

		if ( ! $remotely_disconnected_at ) {
			return false;
		}

		$diff = time() - $remotely_disconnected_at;

		if ( $diff > 1 * MONTH_IN_SECONDS ) {
			// Delete the notice after 1 month.
			Commerce_Settings::delete( 'tickets_commerce_gateways_square_remotely_disconnected_%s' );
		}

		return $diff >= 0;
	}

	/**
	 * Determines if the not ready to sell notice should be displayed.
	 *
	 * @since 5.24.0
	 *
	 * @return bool
	 */
	public function should_display_currency_mismatch_notice(): bool {
		if ( ! is_admin() ) {
			return false;
		}

		if ( ! $this->gateway->is_enabled() ) {
			return false;
		}

		if ( ! $this->gateway->is_active() ) {
			return false;
		}

		return ! $this->merchant->is_currency_matching();
	}

	/**
	 * Render the webhook notice.
	 *
	 * @since 5.24.0
	 *
	 * @return string
	 */
	public function render_webhook_notice(): string {
		$webhook_id = $this->webhooks->get_webhook_id();

		$issues = [];

		// Check if webhook is missing.
		if ( empty( $webhook_id ) ) {
			$issues[] = esc_html__( 'Webhook not registered', 'event-tickets' );
		} elseif ( $this->webhooks->is_webhook_expired() ) {
			$issues[] = esc_html__( 'Webhook expired', 'event-tickets' );
		} else {
			$issues[] = esc_html__( 'Bad webhook configuration', 'event-tickets' );
		}

		// If there are no issues, don't show the notice.
		if ( empty( $issues ) ) {
			return '';
		}

		$issues_text = implode( ', ', $issues );

		// Create a URL to the ticket settings page.
		$settings_url = admin_url( 'admin.php?page=tec-tickets-settings&tab=square' );

		// Create the webhook nonce.
		$webhook_nonce = wp_create_nonce( 'square-webhook-register' );

		return sprintf(
			'<p><strong>%1$s</strong></p><p>%2$s</p><p><a href="%3$s" class="button button-primary" data-nonce="%5$s">%4$s</a></p><div class="tec-tickets__admin-settings-square-webhook-nonce" data-nonce="%5$s" style="display: none;"></div>',
			esc_html__( 'Square Webhook Issue', 'event-tickets' ),
			sprintf(
				/* translators: %s: List of webhook issues */
				esc_html__( 'The Square payment gateway has webhook issues: %s. This may affect payment updates and order processing.', 'event-tickets' ),
				$issues_text
			),
			esc_url( $settings_url ),
			esc_html__( 'Fix Webhook Configuration', 'event-tickets' ),
			esc_attr( $webhook_nonce )
		);
	}

	/**
	 * Render the webhook notice.
	 *
	 * @since 5.24.0
	 *
	 * @return string
	 */
	public function render_not_ready_to_sell_notice(): string {
		return sprintf(
			'<p><strong>%1$s</strong></p><p>%2$s</p><p><a href="%3$s" class="button button-primary">%4$s</a></p>',
			esc_html__( 'Square Location not configured', 'event-tickets' ),
			esc_html__( 'The Square payment gateway is not ready to sell until you configure a Business Location. .', 'event-tickets' ),
			esc_url( admin_url( 'admin.php?page=tec-tickets-settings&tab=square' ) ),
			esc_html__( 'Configure Business Location', 'event-tickets' )
		);
	}

	/**
	 * Render the just onboarded notice.
	 *
	 * @since 5.24.0
	 *
	 * @return string
	 */
	public function render_just_onboarded_notice(): string {
		Commerce_Settings::delete( 'tickets_commerce_gateways_square_just_onboarded_%s' );
		return sprintf(
			'<p><strong>%1$s</strong></p><p>%2$s</p>',
			esc_html__( 'Connected to Square!', 'event-tickets' ),
			esc_html__( 'You\'re all set up to finish configuring your payment settings and start selling tickets through Square.', 'event-tickets' )
		);
	}

	/**
	 * Render the just onboarded notice.
	 *
	 * @since 5.24.0
	 *
	 * @return string
	 */
	public function render_remotely_disconnected_notice(): string {
		return sprintf(
			'<p><strong>%1$s</strong></p><p>%2$s</p>',
			esc_html__( 'Square account disconnected!', 'event-tickets' ),
			esc_html__( 'Your Square account has been disconnected and it is not possible to sell tickets through Square. Please reconnect to enable Square gateway again.', 'event-tickets' )
		);
	}

	/**
	 * Render the not ready to sell notice.
	 *
	 * @since 5.24.0
	 *
	 * @return string
	 */
	public function render_currency_mismatch_notice(): string {
		$square_currency           = $this->merchant->get_merchant_currency();
		$tickets_commerce_currency = tribe_get_option( Commerce_Settings::$option_currency_code, 'USD' );

		return sprintf(
			'<p><strong>%1$s</strong></p><p>%2$s</p><p><a href="%3$s" class="button button-primary">%4$s</a></p>',
			esc_html__( 'Square Currency Mismatch', 'event-tickets' ),
			sprintf(
				/* translators: %1$s: Square currency. %2$s: TicketsCommerce currency. */
				esc_html__( 'The Square payment gateway is accepting payments in %1$s but your TicketsCommerce Currency is set to %2$s.', 'event-tickets' ),
				$square_currency,
				$tickets_commerce_currency
			),
			esc_url( admin_url( 'admin.php?page=tec-tickets-settings&tab=payments' ) ),
			esc_html__( 'Configure TicketsCommerce Currency', 'event-tickets' )
		);
	}

	/**
	 * Determines if the token rejected notice should be displayed.
	 *
	 * Deliberately checks neither is_active() nor is_enabled(): a rejected token is what makes the
	 * gateway inactive, and saving the Payments tab in that state clears the enabled flag, because the
	 * enable toggle renders disabled and so submits nothing. Gating on either would let the screen that
	 * explains the problem erase the notice explaining it.
	 *
	 * @since 5.29.5
	 *
	 * @return bool
	 */
	public function should_display_token_invalid_notice(): bool {
		if ( ! is_admin() ) {
			return false;
		}

		return $this->merchant->is_token_invalid();
	}

	/**
	 * Determines if the repeated refresh failure notice should be displayed.
	 *
	 * Failures only matter once the token is close enough to expiring for them to cost a sale. Warning
	 * about them on day 5 of a 30 day token would leave an undismissable banner up for weeks over
	 * something that has every chance of clearing up on its own.
	 *
	 * @since 5.29.5
	 *
	 * @return bool
	 */
	public function should_display_token_refresh_failing_notice(): bool {
		if ( ! is_admin() ) {
			return false;
		}

		if ( ! $this->gateway->is_enabled() ) {
			return false;
		}

		// The rejected notice covers this case with a clearer message.
		if ( $this->merchant->is_token_invalid() ) {
			return false;
		}

		if ( $this->refresh_status->get_failure_count() < self::REFRESH_FAILURES_BEFORE_NOTICE ) {
			return false;
		}

		// An expiration we never learned is treated as imminent, since it may already have passed.
		return null === $this->merchant->get_token_expiration()
			|| $this->merchant->is_token_expiring_within( 2 * DAY_IN_SECONDS );
	}

	/**
	 * Determines if the unreadable credentials notice should be displayed.
	 *
	 * Like the rejected token notice, it checks neither is_active() nor is_enabled(): unreadable credentials are
	 * what make the gateway inactive.
	 *
	 * @since 5.31.4
	 *
	 * @return bool
	 */
	public function should_display_unreadable_credentials_notice(): bool {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) || ! class_exists( Registry::class ) ) {
			return false;
		}

		// Only the active mode's token: the other mode's data is not used for selling.
		return tribe( Registry::class )->is_unreadable( $this->merchant->get_signup_data_key(), 'access_token' );
	}

	/**
	 * Render the token rejected notice.
	 *
	 * @since 5.29.5
	 *
	 * @return string
	 */
	public function render_token_invalid_notice(): string {
		return sprintf(
			'<p><strong>%1$s</strong></p><p>%2$s</p><p><a href="%3$s" class="button button-primary">%4$s</a></p>',
			esc_html__( 'Square connection expired', 'event-tickets' ),
			esc_html__( 'Square would not renew the credentials for this site, so ticket sales through Square are paused. Reconnect your Square account to start selling again.', 'event-tickets' ),
			esc_url( admin_url( 'admin.php?page=tec-tickets-settings&tab=square' ) ),
			esc_html__( 'Reconnect Square', 'event-tickets' )
		);
	}

	/**
	 * Render the unreadable credentials notice.
	 *
	 * @since 5.31.4
	 *
	 * @return string
	 */
	public function render_unreadable_credentials_notice(): string {
		return sprintf(
			'<p><strong>%1$s</strong></p><p>%2$s</p><p><a href="%3$s" class="button button-primary">%4$s</a></p>',
			esc_html__( 'Square connection cannot be read', 'event-tickets' ),
			esc_html__( 'Event Tickets cannot read the saved Square connection, so ticket sales through Square are paused. This happens when the security keys in wp-config.php change after Square was connected. Reconnect your Square account to start selling again.', 'event-tickets' ),
			esc_url( admin_url( 'admin.php?page=tec-tickets-settings&tab=square' ) ),
			esc_html__( 'Reconnect Square', 'event-tickets' )
		);
	}

	/**
	 * Render the repeated refresh failure notice.
	 *
	 * @since 5.29.5
	 *
	 * @return string
	 */
	public function render_token_refresh_failing_notice(): string {
		return sprintf(
			'<p><strong>%1$s</strong></p><p>%2$s</p>',
			esc_html__( 'Square connection could not be renewed', 'event-tickets' ),
			esc_html__( 'The last few attempts to renew your Square credentials did not go through. Ticket sales through Square still work for now, but they will stop once the current credentials expire.', 'event-tickets' )
		);
	}

	/**
	 * Check if the given screen ID is a Tickets admin page.
	 *
	 * @since 5.24.0
	 *
	 * @param string $screen_id The screen ID to check.
	 *
	 * @return bool Whether this is a Tickets admin page.
	 */
	protected function is_tickets_admin_page( $screen_id ): bool {
		$valid_screens = [
			'tickets_page_tec-tickets-settings',
			'tickets_page_tec-tickets-commerce-orders',
			'tickets_page_tickets-commerce-orders',
		];

		return in_array( $screen_id, $valid_screens, true );
	}
}
