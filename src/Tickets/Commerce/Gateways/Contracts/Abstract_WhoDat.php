<?php
/**
 * WhoDat Connection Contract.
 *
 * @since 5.3.0
 *
 * @package TEC\Tickets\Commerce\Gateways\Contracts
 */

namespace TEC\Tickets\Commerce\Gateways\Contracts; // phpcs:disable StellarWP.Classes.ValidClassName.NotSnakeCase

use Tribe__Utils__Array as Arr;

/**
 * Abstract class to handle WhoDat connections
 *
 * @since 5.3.0
 *
 * @package TEC\Tickets\Commerce\Gateways\PayPal
 */
abstract class Abstract_WhoDat implements WhoDat_Interface {
	/**
	 * The API endpoint.
	 *
	 * @since 5.24.0
	 *
	 * @var string
	 */
	protected const API_ENDPOINT = '';

	/**
	 * WhoDat URL, used to authenticate accounts with gateway payment providers
	 *
	 * @since 5.24.0
	 *
	 * @var string
	 */
	protected const API_BASE_URL = 'https://whodat.theeventscalendar.com/';

	/**
	 * @inheritDoc
	 */
	public function get_gateway_endpoint(): string {
		return static::API_ENDPOINT;
	}

	/**
	 * @inheritDoc
	 */
	public function get_api_base_url(): string {
		if ( defined( 'TEC_TC_WHODAT_DEV_URL' ) && TEC_TC_WHODAT_DEV_URL ) {
			return untrailingslashit( TEC_TC_WHODAT_DEV_URL );
		}

		return untrailingslashit( static::API_BASE_URL );
	}

	/**
	 * @inheritDoc
	 */
	public function get_api_url( $endpoint, array $query_args = [] ): string {
		return add_query_arg( $query_args, "{$this->get_api_base_url()}/{$this->get_gateway_endpoint()}/{$endpoint}" );
	}

	/**
	 * {@inheritdoc}
	 */
	public function get( $endpoint, array $query_args ) {
		return $this->get_with_request_args( $endpoint, $query_args );
	}

	/**
	 * Get a response from the WhoDat API with caching.
	 *
	 * @since 5.24.0
	 *
	 * @param string $endpoint          The endpoint path.
	 * @param array  $query_args        Query args appended to the URL.
	 * @param int    $expiration        Cache expiration in seconds.
	 *
	 * @return array|null The response array or null on failure.
	 */
	public function get_with_cache( string $endpoint, array $query_args = [], int $expiration = 10 * MINUTE_IN_SECONDS ): ?array {
		$cache_key = md5( wp_json_encode( [ $endpoint, $query_args ] ) );
		$cache     = tribe_cache();

		$cached_response = $cache[ $cache_key ] ?? $cache->get_transient( $cache_key );
		if ( is_array( $cached_response ) ) {
			return $cached_response;
		}

		$response = $this->get( $endpoint, $query_args );

		$cache[ $cache_key ] = $response;
		$cache->set_transient( $cache_key, $response, $expiration );

		return $response;
	}

	// phpcs:ignore Squiz.Commenting.FunctionComment.MissingParamTag
	/**
	 * @inheritDoc
	 *
	 * @since 5.31.2 Logged the size of an unexpected response instead of its body.
	 */
	public function post( $endpoint, array $query_args = [], array $request_arguments = [] ) {
		$url = $this->get_api_url( $endpoint, $query_args );

		$default_arguments = [
			'body'    => [],
			'headers' => [],
		];

		foreach ( $default_arguments as $key => $default_argument ) {
			$request_arguments[ $key ] = array_merge( $default_argument, Arr::get( $request_arguments, $key, [] ) );
		}

		// Check if headers indicate JSON content type.
		$is_json = false;
		if ( isset( $request_arguments['headers']['Content-Type'] ) && false !== strpos( $request_arguments['headers']['Content-Type'], 'application/json' ) ) {
			$is_json = true;
		} elseif ( isset( $request_arguments['headers']['content-type'] ) && false !== strpos( $request_arguments['headers']['content-type'], 'application/json' ) ) {
			$is_json = true;
		}

		// If JSON content type, convert body to JSON.
		if ( $is_json && ! empty( $request_arguments['body'] ) && is_array( $request_arguments['body'] ) ) {
			$request_arguments['body'] = wp_json_encode( $request_arguments['body'] );
		}

		$request_arguments = array_filter( $request_arguments );
		$response          = wp_remote_post( $url, $request_arguments );

		if ( is_wp_error( $response ) ) {
			$this->log_error( 'WhoDat request error:', $response->get_error_message(), $url );
			return null;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status_code ) {
			return null;
		}

		$body    = wp_remote_retrieve_body( $response );
		$decoded = json_decode( $body, true );

		if ( ! is_array( $decoded ) ) {
			// The body can carry credentials, so only its size is logged.
			$this->log_error( 'WhoDat unexpected response:', sprintf( 'a %d-byte body that is not JSON', strlen( $body ) ), $url );

			return null;
		}

		return $decoded;
	}

	/**
	 * Logs a failed WhoDat request.
	 *
	 * @since 5.1.9
	 * @since 5.3.0 Moved to Abstract_WhoDat and made public.
	 * @since 5.31.2 Logged URLs, in the URL and the message, without their query string, which carries access tokens and the webhook key.
	 *
	 * @param string $type    The error type.
	 * @param string $message The error message.
	 * @param string $url     The request URL.
	 */
	public function log_error( $type, $message, $url ) {
		$log = sprintf(
			'[%s] %s %s',
			explode( '?', $url, 2 )[0],
			$type,
			preg_replace( '/\?\S+/', '', $message )
		);
		do_action( 'tribe_log', 'error', __CLASS__, [ $log ] );
	}

	/**
	 * Sends a GET request to WhoDat, with control over the HTTP arguments.
	 *
	 * Deliberately absent from WhoDat_Interface: adding a parameter to an interface method, optional or
	 * not, is a fatal error for every implementer that does not declare it.
	 *
	 * @since 5.29.5
	 * @since 5.31.4 Sent the request through get_response().
	 *
	 * @param string $endpoint          The endpoint path.
	 * @param array  $query_args        Query args appended to the URL.
	 * @param array  $request_arguments Arguments passed on to wp_remote_get().
	 *
	 * @return mixed The decoded response body, or null when the request could not be made.
	 */
	protected function get_with_request_args( string $endpoint, array $query_args = [], array $request_arguments = [] ) {
		$response = $this->get_response( $endpoint, $query_args, $request_arguments );

		if ( null === $response ) {
			return null;
		}

		return json_decode( wp_remote_retrieve_body( $response ), true );
	}

	/**
	 * Sends a GET request to WhoDat and returns the whole response, so the caller can read its status.
	 *
	 * @since 5.31.4
	 *
	 * @param string               $endpoint          The endpoint path.
	 * @param array<string, mixed> $query_args        Query args appended to the URL.
	 * @param array<string, mixed> $request_arguments Arguments passed on to wp_remote_get().
	 *
	 * @return array<string, mixed>|null The wp_remote_get() response, or null when the request could not be made.
	 */
	protected function get_response( string $endpoint, array $query_args = [], array $request_arguments = [] ): ?array {
		$url = $this->get_api_url( $endpoint, $query_args );

		$response = wp_remote_get( $url, $request_arguments ); // phpcs:ignore WordPress.WP.AlternativeFunctions.remote_get_remote_get, WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get

		if ( is_wp_error( $response ) ) {
			$this->log_error( 'WhoDat request error:', $response->get_error_message(), $url );

			return null;
		}

		return $response;
	}
}
