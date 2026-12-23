<?php
/**
 * Square Webhooks Controller.
 *
 * @since 5.24.0
 *
 * @package TEC\Tickets\Commerce\Gateways\Square
 */

namespace TEC\Tickets\Commerce\Gateways\Square;

use TEC\Tickets\Commerce\Gateways\Contracts\Abstract_Webhooks;
use TEC\Tickets\Commerce\Gateways\Contracts\Abstract_Gateway;
use TEC\Tickets\Commerce\Gateways\Contracts\Abstract_Merchant;
use TEC\Tickets\Commerce\Gateways\Square\WhoDat;
use WP_Error;
use Tribe__Date_Utils as Dates;
use RuntimeException;
use DateTimeInterface;
use Tribe\Traits\With_DB_Lock;

/**
 * Class Webhooks
 *
 * @since 5.24.0
 *
 * @package TEC\Tickets\Commerce\Gateways\Square
 */
class Webhooks extends Abstract_Webhooks {
	use With_DB_Lock;

	/**
	 * Transient key for the webhook secret of a site that registered its webhook before the secret moved to an option.
	 *
	 * @since 5.24.0
	 * @since 5.31.3 Kept only as the fallback location of a secret stored before the secret moved to an option.
	 *
	 * @var string
	 */
	public const OPTION_WEBHOOK_SECRET = 'tec-tickets-commerce-square-webhook-secret';

	/**
	 * Parameter key for storing webhook secret key on the URL.
	 *
	 * @since 5.24.0
	 *
	 * @var string
	 */
	public const PARAM_WEBHOOK_KEY = 'tec-tc-key';

	/**
	 * Option key for storing webhook data received from the API.
	 *
	 * @since 5.24.0
	 *
	 * @var string
	 */
	public const OPTION_WEBHOOK = 'tickets-commerce-square-webhook';

	/**
	 * Option key for the secrets that successful registrations retired, each kept until its grace period ends.
	 *
	 * @since 5.31.3
	 *
	 * @var string
	 */
	public const OPTION_WEBHOOK_PREVIOUS_SECRETS = 'tec-tickets-commerce-square-webhook-previous-secrets';

	/**
	 * Option key for the number of merchant disconnects, which tells a registration that one happened while it ran.
	 *
	 * @since 5.31.3
	 *
	 * @var string
	 */
	public const OPTION_WEBHOOK_KEY_GENERATION = 'tec-tickets-commerce-square-webhook-key-generation';

	/**
	 * Option key for the secret of the registration WhoDat confirmed last.
	 *
	 * @since 5.31.3
	 * @since 5.31.4 Made public, so the Square secret storage can declare it.
	 *
	 * @var string
	 */
	public const OPTION_CURRENT_WEBHOOK_SECRET = 'tec-tickets-commerce-square-webhook-current-secret';

	/**
	 * Option key for the secret sent by registrations WhoDat has not confirmed yet.
	 *
	 * @since 5.31.3
	 * @since 5.31.4 Made public, so the Square secret storage can declare it.
	 *
	 * @var string
	 */
	public const OPTION_PENDING_WEBHOOK_SECRET = 'tec-tickets-commerce-square-webhook-pending-secret';

	/**
	 * How long a retired secret is still accepted, in seconds.
	 *
	 * @since 5.31.3
	 *
	 * @var int
	 */
	private const RETIRED_WEBHOOK_SECRET_GRACE_PERIOD = DAY_IN_SECONDS;

	/**
	 * The key format stored with a webhook registered with an HMAC key.
	 *
	 * @since 5.31.3
	 *
	 * @var string
	 */
	private const KEY_FORMAT_HMAC = 'hmac';

	/**
	 * Gets the gateway for this webhook.
	 *
	 * @since 5.24.0
	 *
	 * @return Abstract_Gateway
	 */
	public function get_gateway(): Abstract_Gateway {
		return tribe( Gateway::class );
	}

	/**
	 * Gets the merchant for this webhook.
	 *
	 * @since 5.24.0
	 *
	 * @return Abstract_Merchant
	 */
	public function get_merchant(): Abstract_Merchant {
		return tribe( Merchant::class );
	}

	/**
	 * Register the service provider.
	 *
	 * @since 5.24.0
	 * @since 5.31.3 Deleted the stored webhook secrets when the merchant disconnects.
	 */
	public function do_register(): void {
		add_action( 'wp_ajax_tec_tickets_commerce_square_register_webhook', [ $this, 'ajax_register_webhook' ] );
		add_action( 'init', [ $this, 'schedule_webhook_registration_refresh' ] );
		add_action( 'tec_tickets_commerce_square_refresh_webhook', [ $this, 'refresh_webhook' ] );
		add_action( 'tec_tickets_commerce_square_merchant_disconnected', [ $this, 'delete_webhook_secrets' ] );
	}

	/**
	 * Unregister hooks and cleanup.
	 *
	 * @since 5.24.0
	 * @since 5.31.3 Removed the hook that deletes the stored webhook secrets when the merchant disconnects.
	 */
	public function unregister(): void {
		remove_action( 'wp_ajax_tec_tickets_commerce_square_register_webhook', [ $this, 'ajax_register_webhook' ] );
		remove_action( 'init', [ $this, 'schedule_webhook_registration_refresh' ] );
		remove_action( 'tec_tickets_commerce_square_refresh_webhook', [ $this, 'refresh_webhook' ] );
		remove_action( 'tec_tickets_commerce_square_merchant_disconnected', [ $this, 'delete_webhook_secrets' ] );
	}

	/**
	 * Schedule a webhook registration refresh.
	 *
	 * @since 5.24.0
	 */
	public function schedule_webhook_registration_refresh(): void {
		if ( ! $this->is_webhook_healthy() ) {
			return;
		}

		if ( as_has_scheduled_action( 'tec_tickets_commerce_square_refresh_webhook', [], 'tec-tickets-commerce-webhooks' ) ) {
			return;
		}

		as_schedule_single_action( time() + 6 * HOUR_IN_SECONDS, 'tec_tickets_commerce_square_refresh_webhook', [], 'tec-tickets-commerce-webhooks' );
	}

	/**
	 * Refresh the webhook.
	 *
	 * @since 5.24.0
	 */
	public function refresh_webhook(): void {
		if ( ! $this->is_webhook_healthy() ) {
			return;
		}

		if ( ! $this->should_refresh_webhook() ) {
			return;
		}

		$this->register_webhook_endpoint();
	}

	/**
	 * Get the webhook secret.
	 *
	 * @since 5.24.0
	 * @since 5.31.3 Returned the HMAC key of the secret in place of a bcrypt hash, and kept the secret until a registration replaces it.
	 *
	 * @param bool $hash       Whether to return the key sent in the webhook URL in place of the secret.
	 * @param bool $regenerate Whether to regenerate the webhook secret key.
	 *
	 * @return string The webhook secret, its key, or an empty string when no secret is stored.
	 */
	public function get_webhook_secret( bool $hash = true, bool $regenerate = false ): string {
		if ( $regenerate ) {
			$webhook_secret = $this->generate_webhook_secret();
			update_option( self::OPTION_CURRENT_WEBHOOK_SECRET, $webhook_secret, false );
			delete_transient( self::OPTION_WEBHOOK_SECRET );
		} else {
			$webhook_secret = $this->get_current_webhook_secret();
		}

		if ( ! $webhook_secret ) {
			return '';
		}

		return $hash ? $this->get_webhook_key( $webhook_secret ) : $webhook_secret;
	}

	/**
	 * Get the webhook endpoint URL, with optional filtering.
	 *
	 * @since 5.24.0
	 * @since 5.31.3 Ignored a value returned by the endpoint URL filter that is neither a string nor string-convertible.
	 *
	 * @param bool $regenerate Whether to regenerate the webhook secret key.
	 *
	 * @return string The webhook endpoint URL.
	 */
	public function get_webhook_endpoint_url( bool $regenerate = false ): string {
		return $this->build_webhook_endpoint_url( $this->get_webhook_secret( true, $regenerate ) );
	}

	/**
	 * Register a webhook endpoint with WhoDat.
	 *
	 * @since 5.24.0
	 * @since 5.31.3 Stored the new secret only once WhoDat confirmed it, kept each secret it replaced accepted for a day, and refused to run beside another registration.
	 *
	 * @return array<string,mixed>|WP_Error The webhook data or WP_Error on failure.
	 */
	public function register_webhook_endpoint() {
		$lock_key = $this->get_registration_lock_key();

		/*
		 * Two registrations running at once would each retire and store secrets from the same starting
		 * point, and the one that finished last would drop what the other stored.
		 */
		if ( ! $this->acquire_db_lock( $lock_key ) ) {
			return new WP_Error( 'tec_tickets_commerce_square_webhook_registration_in_progress', __( 'Another Square webhook registration is in progress. Please try again in a moment.', 'event-tickets' ) );
		}

		try {
			return $this->register_webhook_endpoint_with_whodat();
		} finally {
			$this->release_db_lock( $lock_key );
		}
	}

	/**
	 * Deletes every stored webhook secret, so no key issued before a disconnect verifies again.
	 *
	 * @since 5.31.3
	 *
	 * @return void
	 */
	public function delete_webhook_secrets(): void {
		// A registration waiting on WhoDat compares this before it stores anything.
		update_option( self::OPTION_WEBHOOK_KEY_GENERATION, $this->get_key_generation() + 1, false );

		delete_option( self::OPTION_CURRENT_WEBHOOK_SECRET );
		delete_option( self::OPTION_PENDING_WEBHOOK_SECRET );
		delete_option( self::OPTION_WEBHOOK_PREVIOUS_SECRETS );
		delete_transient( self::OPTION_WEBHOOK_SECRET );
	}

	/**
	 * Get the webhook data.
	 *
	 * @since 5.24.0
	 * @since 5.31.3 Documented the key_format and salt_fingerprint entries a registration stores.
	 *
	 * @return array<string,mixed> {
	 *     The webhook data or null if not set.
	 *     @type string       $id               The webhook subscription ID.
	 *     @type string       $name             The webhook subscription name.
	 *     @type bool         $enabled          Whether the subscription is enabled.
	 *     @type array        $event_types      Array of event types being subscribed to.
	 *     @type string       $notification_url The URL that will receive the webhook notifications.
	 *     @type string       $api_version      The Square API version being used.
	 *     @type string       $signature_key    The key used to verify webhook signatures.
	 *     @type string       $created_at       The timestamp when the subscription was created.
	 *     @type string       $updated_at       The timestamp when the subscription was last updated.
	 *     @type string       $expires_at       The timestamp when the subscription will expire.
	 *     @type string       $fetched_at       The timestamp when the subscription was last fetched.
	 *     @type string       $key_format       The format of the key in the registered URL, `hmac` once registered with an HMAC key.
	 *     @type string       $salt_fingerprint The fingerprint of the salt the registered key was built with.
	 * }
	 */
	protected function get_webhook(): array {
		$webhook = tribe_get_option( self::OPTION_WEBHOOK );

		if ( empty( $webhook['id'] ) || ! is_array( $webhook ) ) {
			return [];
		}

		return $webhook;
	}

	/**
	 * Get the webhook ID.
	 *
	 * @since 5.24.0
	 *
	 * @return string|null The webhook ID or null if not set.
	 */
	public function get_webhook_id(): ?string {
		return $this->get_webhook()['id'] ?? null;
	}

	/**
	 * Get the fetched date.
	 *
	 * @since 5.24.0
	 *
	 * @return DateTimeInterface|null The fetched date or null if not set.
	 */
	public function get_fetched_date(): ?DateTimeInterface {
		return ! empty( $this->get_webhook()['fetched_at'] ) ? Dates::build_date_object( $this->get_webhook()['fetched_at'] ) : null;
	}

	/**
	 * Verify webhook signature.
	 *
	 * @since 5.24.0
	 * @since 5.31.3 Compared an HMAC key in constant time without a password check, accepted the key of an unconfirmed registration and of each secret retired within the last day, and password-checked a key in the earlier format only against a secret registered in that format.
	 *
	 * @param string $received_secret_key The secret key from the request.
	 *
	 * @return bool Whether the signature is valid.
	 */
	public function verify_signature( string $received_secret_key ): bool {
		if ( ! $received_secret_key ) {
			return false;
		}

		if ( empty( $this->get_webhook()['id'] ) ) {
			return false;
		}

		$is_hmac_key = $this->is_hmac_key( $received_secret_key );

		foreach ( $this->get_accepted_secrets() as $accepted ) {
			if ( $is_hmac_key ) {
				if ( hash_equals( $this->get_webhook_key( $accepted['secret'] ), $received_secret_key ) ) {
					return true;
				}

				continue;
			}

			/*
			 * Only a registration made before the key became an HMAC sent a password hash, and a site has
			 * at most one such secret, so a key in that format costs at most one bcrypt check.
			 */
			if ( $accepted['legacy'] && wp_check_password( $accepted['secret'], $received_secret_key ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Verify whodat signature.
	 *
	 * @since 5.24.0
	 * @since 5.31.3 Built the notification URL from the received key instead of hashing the secret again, and compared the hash in constant time.
	 *
	 * @param string $payload       The payload from the request.
	 * @param string $received_hash The hash from the request.
	 * @param string $secret_key    The secret key from the request.
	 *
	 * @return bool Whether the signature is valid.
	 */
	public function verify_whodat_signature( string $payload, string $received_hash, string $secret_key ) {
		$signature        = tribe( Merchant::class )->get_whodat_signature();
		$notification_url = add_query_arg( self::PARAM_WEBHOOK_KEY, $secret_key, untrailingslashit( $this->build_webhook_endpoint_url( $secret_key ) ) );

		if ( ! ( $signature && $notification_url && $payload ) ) {
			return false;
		}

		// Convert the payload to UTF-8.
		$payload = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $payload, 'UTF-8' ) : $payload;

		return hash_equals( md5( "{$notification_url}.{$payload}.{$signature}" ), $received_hash );
	}

	/**
	 * AJAX handler for webhook registration.
	 *
	 * @since 5.24.0
	 *
	 * @return void
	 */
	public function ajax_register_webhook(): void {
		// Verify nonce.
		if ( ! wp_verify_nonce( tec_get_request_var( 'nonce' ), 'square-webhook-register' ) ) {
			wp_send_json_error(
				[
					'message' => __( 'Security check failed. Please refresh the page and try again.', 'event-tickets' ),
				],
				401
			);
			return;
		}

		// Check user capabilities.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				[
					'message' => __( 'You do not have permission to perform this action.', 'event-tickets' ),
				],
				401
			);
			return;
		}

		// Register new webhook.
		$response = $this->register_webhook_endpoint();

		if ( is_wp_error( $response ) ) {
			wp_send_json_error( $response, 500 );
			return;
		}

		if ( ! $response || isset( $response['errors'] ) ) {
			wp_send_json_error(
				[
					'message'  => __( 'Failed to register webhook endpoint for Square. Please check your connection settings and try again.', 'event-tickets' ),
					'response' => $response,
				],
				500
			);
			return;
		}

		wp_send_json_success(
			[
				'message' => __( 'Webhook endpoint successfully registered with Square.', 'event-tickets' ),
			],
			200
		);
	}

	/**
	 * Check if the webhook is healthy.
	 *
	 * @since 5.24.0
	 *
	 * @return bool Whether the webhook is healthy.
	 */
	public function is_webhook_healthy(): bool {
		return (bool) ( $this->get_webhook()['id'] ?? false );
	}

	/**
	 * Check if the webhook is expired.
	 *
	 * @since 5.24.0
	 *
	 * @return bool Whether the webhook is expired.
	 */
	public function is_webhook_expired(): bool {
		$webhook = $this->get_webhook();

		if ( empty( $webhook['id'] ) ) {
			return true;
		}

		$expires_at = $webhook['expires_at'] ?? null;

		// If the webhook has never been fetched, it is expired.
		if ( empty( $expires_at ) ) {
			return true;
		}

		$expires_at_date = Dates::build_date_object( $expires_at );
		$now             = Dates::build_date_object();

		return $expires_at_date->getTimestamp() < $now->getTimestamp();
	}
	/**
	 * Check if the webhook should be refreshed, defaults to once every hour.
	 *
	 * @since 5.24.0
	 * @since 5.31.3 Checked the stored secret without hashing it, and refreshed a webhook registered with a password-hash key, or with a key built from salts that have since changed, however recently it was fetched.
	 *
	 * @return bool Whether the webhook should be refreshed.
	 */
	protected function should_refresh_webhook(): bool {
		$webhook = $this->get_webhook();

		if ( empty( $webhook['id'] ) ) {
			return false;
		}

		$fetched_at = $webhook['fetched_at'] ?? null;

		// If the webhook has never been fetched, it is expired.
		if ( ! $fetched_at ) {
			return true;
		}

		if ( ! $this->get_current_webhook_secret() ) {
			return true;
		}

		// Every delivery to a password-hash key costs a bcrypt check, so the site moves off it on the next run.
		if ( ! $this->is_hmac_registration() ) {
			return true;
		}

		// Changed salts change every key, so no delivery verifies until a key built from the new ones is registered.
		$salt_fingerprint = $webhook['salt_fingerprint'] ?? '';

		if ( ! ( is_string( $salt_fingerprint ) && hash_equals( $this->get_salt_fingerprint(), $salt_fingerprint ) ) ) {
			return true;
		}

		$fetched_at_date = Dates::build_date_object( $fetched_at );
		$some_time_ago   = Dates::build_date_object()->modify( '-12 hours' );

		return $fetched_at_date->getTimestamp() < $some_time_ago->getTimestamp();
	}

	/**
	 * Builds the webhook endpoint URL carrying the given key.
	 *
	 * @since 5.31.3
	 *
	 * @param string $key The webhook key to put in the URL.
	 *
	 * @return string The webhook endpoint URL.
	 */
	private function build_webhook_endpoint_url( string $key ): string {
		$endpoint_url = $this->container->get( REST\Webhook_Endpoint::class )->get_route_url();

		// Allow overriding via constant for local development.
		if ( defined( 'TEC_TICKETS_COMMERCE_SQUARE_WEBHOOK_DOMAIN' ) ) {
			$domain_route = constant( 'TEC_TICKETS_COMMERCE_SQUARE_WEBHOOK_DOMAIN' );

			// Replace the home URL with the domain route.
			$endpoint_url = str_replace( home_url(), $domain_route, $endpoint_url );
		}

		$endpoint_url = add_query_arg( self::PARAM_WEBHOOK_KEY, $key, $endpoint_url );

		/**
		 * Filters the Square webhook endpoint URL.
		 *
		 * Allows for overriding the webhook URL, particularly useful for local development
		 * with services like ngrok. You can define a constant TEC_TICKETS_COMMERCE_SQUARE_WEBHOOK_URL
		 * to override this value.
		 *
		 * @since 5.24.0
		 *
		 * @param string $endpoint_url The webhook endpoint URL.
		 */
		$filtered_url = apply_filters( 'tec_tickets_commerce_square_webhook_endpoint_url', $endpoint_url );

		if ( is_string( $filtered_url ) ) {
			return $filtered_url;
		}

		return is_object( $filtered_url ) && method_exists( $filtered_url, '__toString' ) ? $filtered_url->__toString() : $endpoint_url;
	}

	/**
	 * Generates a new webhook secret.
	 *
	 * @since 5.31.3
	 *
	 * @return string The secret.
	 */
	private function generate_webhook_secret(): string {
		/*
		 * wp_hash_password() trims the secret and wp_check_password() does not, so a secret held either
		 * side by whitespace could never verify as a password-hash key. Trimmed here so every stored
		 * secret stays usable in both formats.
		 */
		return trim( wp_generate_password( 64, true, true ) );
	}

	/**
	 * Gets the key a secret puts in the webhook URL.
	 *
	 * @since 5.31.3
	 *
	 * @param string $secret The secret.
	 *
	 * @return string The HMAC key, 64 hexadecimal characters.
	 */
	private function get_webhook_key( string $secret ): string {
		// Keyed with the salt so the stored secret alone cannot rebuild the key.
		return hash_hmac( 'sha256', $secret, wp_salt( 'auth' ) );
	}

	/**
	 * Gets the fingerprint of the salt webhook keys are built with, so a registration can tell when it changed.
	 *
	 * @since 5.31.3
	 *
	 * @return string The fingerprint, 64 hexadecimal characters.
	 */
	private function get_salt_fingerprint(): string {
		return hash_hmac( 'sha256', 'square-webhook-key', wp_salt( 'auth' ) );
	}

	/**
	 * Whether a received key has the format of an HMAC key.
	 *
	 * @since 5.31.3
	 *
	 * @param string $key The received key.
	 *
	 * @return bool Whether the key is 64 hexadecimal characters.
	 */
	private function is_hmac_key( string $key ): bool {
		return 1 === preg_match( '/^[0-9a-f]{64}$/', $key );
	}

	/**
	 * Whether the stored webhook was registered with an HMAC key.
	 *
	 * @since 5.31.3
	 *
	 * @return bool Whether the stored webhook carries an HMAC key; false for one registered with a password hash.
	 */
	private function is_hmac_registration(): bool {
		return self::KEY_FORMAT_HMAC === ( $this->get_webhook()['key_format'] ?? '' );
	}

	/**
	 * Gets the secret of the registration WhoDat confirmed last.
	 *
	 * @since 5.31.3
	 *
	 * @return string The secret, or an empty string when none is stored.
	 */
	private function get_current_webhook_secret(): string {
		$secret = get_option( self::OPTION_CURRENT_WEBHOOK_SECRET );

		// A site that registered before this option existed still holds its secret in the transient.
		if ( ! ( $secret && is_string( $secret ) ) ) {
			$secret = get_transient( self::OPTION_WEBHOOK_SECRET );
		}

		// Trimmed to heal a secret stored with surrounding whitespace before generation trimmed it.
		return $secret && is_string( $secret ) ? trim( $secret ) : '';
	}

	/**
	 * Gets the secret sent by registrations WhoDat has not confirmed yet.
	 *
	 * @since 5.31.3
	 *
	 * @return string The secret, or an empty string when the last registration was confirmed.
	 */
	private function get_pending_webhook_secret(): string {
		$secret = get_option( self::OPTION_PENDING_WEBHOOK_SECRET );

		return $secret && is_string( $secret ) ? trim( $secret ) : '';
	}

	/**
	 * Gets the retired secrets whose grace period has not ended.
	 *
	 * @since 5.31.3
	 *
	 * @return array<int,array{secret:string,legacy:bool,expires_at:int}> The retired secrets, oldest first.
	 */
	private function get_retired_webhook_secrets(): array {
		$records = get_option( self::OPTION_WEBHOOK_PREVIOUS_SECRETS, [] );

		if ( ! is_array( $records ) ) {
			return [];
		}

		$now = time();

		return array_values(
			array_filter(
				$records,
				static fn( $record ): bool => is_array( $record )
					&& is_string( $record['secret'] ?? null )
					&& '' !== $record['secret']
					&& is_bool( $record['legacy'] ?? null )
					&& is_int( $record['expires_at'] ?? null )
					&& $record['expires_at'] > $now
			)
		);
	}

	/**
	 * Gets every secret a delivery's key may be checked against.
	 *
	 * @since 5.31.3
	 *
	 * @return array<int,array{secret:string,legacy:bool}> The secrets, and whether each was registered with a password-hash key.
	 */
	private function get_accepted_secrets(): array {
		$accepted = [];

		/*
		 * WhoDat stores the new URL before it answers, so the relay may already send the key of a
		 * registration the site saw fail. Read before the current secret: a registration that commits
		 * between the two reads makes the pending secret current before it deletes it, so one of the
		 * two reads always finds it.
		 */
		$pending = $this->get_pending_webhook_secret();
		$current = $this->get_current_webhook_secret();

		if ( $current ) {
			$accepted[] = [
				'secret' => $current,
				'legacy' => ! $this->is_hmac_registration(),
			];
		}

		if ( $pending ) {
			$accepted[] = [
				'secret' => $pending,
				'legacy' => false,
			];
		}

		foreach ( $this->get_retired_webhook_secrets() as $record ) {
			$accepted[] = [
				'secret' => $record['secret'],
				'legacy' => $record['legacy'],
			];
		}

		return $accepted;
	}

	/**
	 * Keeps a replaced secret accepted until its grace period ends.
	 *
	 * @since 5.31.3
	 *
	 * @param string $secret The replaced secret.
	 * @param bool   $legacy Whether it was registered with a password-hash key.
	 *
	 * @return void
	 */
	private function retire_webhook_secret( string $secret, bool $legacy ): void {
		$records   = $this->get_retired_webhook_secrets();
		$records[] = [
			'secret'     => $secret,
			'legacy'     => $legacy,
			'expires_at' => time() + self::RETIRED_WEBHOOK_SECRET_GRACE_PERIOD,
		];

		update_option( self::OPTION_WEBHOOK_PREVIOUS_SECRETS, $records, false );
	}

	/**
	 * Gets the number of merchant disconnects, read from the database rather than this request's cache.
	 *
	 * @since 5.31.3
	 *
	 * @return int The number of disconnects; 0 before the first.
	 */
	private function get_key_generation(): int {
		/*
		 * A disconnect in another request changes the value while this one waits on WhoDat. Both cache
		 * entries go, because get_option() checks the cached list of missing options before the option.
		 */
		wp_cache_delete( self::OPTION_WEBHOOK_KEY_GENERATION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return absint( get_option( self::OPTION_WEBHOOK_KEY_GENERATION, 0 ) );
	}

	/**
	 * Registers the webhook endpoint with WhoDat, while holding the registration lock.
	 *
	 * @since 5.31.3
	 *
	 * @return array<string,mixed>|WP_Error The webhook data or WP_Error on failure.
	 */
	private function register_webhook_endpoint_with_whodat() {
		$generation = $this->get_key_generation();

		/*
		 * A failed registration may still have moved the relay to its key. Retrying with the same pending
		 * secret sends that key again, so failed attempts never leave the relay holding a key other than
		 * the current one or this one.
		 */
		$secret = $this->get_pending_webhook_secret();

		if ( ! $secret ) {
			$secret = $this->generate_webhook_secret();
			update_option( self::OPTION_PENDING_WEBHOOK_SECRET, $secret, false );
		}

		$endpoint_url = $this->build_webhook_endpoint_url( $this->get_webhook_key( $secret ) );
		$merchant_id  = tribe( Merchant::class )->get_merchant_id();

		try {
			$subscription = tribe( WhoDat::class )->register_webhook_endpoint( $endpoint_url, $merchant_id );
		} catch ( RuntimeException $e ) {
			$subscription = new WP_Error( 'tec_tickets_commerce_square_webhook_registration_failed', $e->getMessage() );
		}

		// The disconnect deleted every key, and this one was issued before it.
		if ( $generation !== $this->get_key_generation() ) {
			delete_option( self::OPTION_PENDING_WEBHOOK_SECRET );

			return new WP_Error( 'tec_tickets_commerce_square_webhook_registration_failed', __( 'The Square account was disconnected while its webhook was being registered.', 'event-tickets' ) );
		}

		if ( is_wp_error( $subscription ) ) {
			return $subscription;
		}

		if ( empty( $subscription['id'] ) ) {
			return new WP_Error( 'tec_tickets_commerce_square_webhook_registration_failed', __( 'Failed to register webhook endpoint for Square. Please check your connection settings and try again.', 'event-tickets' ) );
		}

		$current_secret = $this->get_current_webhook_secret();

		// The relay may still be retrying deliveries it sent with the key it held before.
		if ( $current_secret && $current_secret !== $secret ) {
			$this->retire_webhook_secret( $current_secret, ! $this->is_hmac_registration() );
		}

		update_option( self::OPTION_CURRENT_WEBHOOK_SECRET, $secret, false );
		delete_option( self::OPTION_PENDING_WEBHOOK_SECRET );
		delete_transient( self::OPTION_WEBHOOK_SECRET );

		$subscription['fetched_at']       = Dates::build_date_object()->format( Dates::DBDATETIMEFORMAT );
		$subscription['key_format']       = self::KEY_FORMAT_HMAC;
		$subscription['salt_fingerprint'] = $this->get_salt_fingerprint();

		tribe_update_option( self::OPTION_WEBHOOK, $subscription );

		return $subscription;
	}

	/**
	 * Gets the name of the database lock that serializes webhook registrations.
	 *
	 * @since 5.31.3
	 *
	 * @return string The lock name, unique to this site's database and options table.
	 */
	private function get_registration_lock_key(): string {
		global $wpdb;

		/*
		 * MySQL locks are server-wide, so the name carries this site's database and table to keep sites
		 * apart. They are hashed to keep the name within the options column when DB_Lock falls back to it.
		 */
		return 'tec_tickets_commerce_square_webhook_registration_' . md5( "{$wpdb->dbname}.{$wpdb->options}" );
	}
}
