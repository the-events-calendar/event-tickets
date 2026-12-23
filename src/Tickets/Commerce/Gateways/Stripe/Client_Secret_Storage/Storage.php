<?php
/**
 * Keeps the client secret of a Stripe PaymentIntent out of the database.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\Commerce\Gateways\Stripe\Client_Secret_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\Commerce\Gateways\Stripe\Client_Secret_Storage;

use TEC\Tickets\Commerce\Gateways\Stripe\Webhooks;
use TEC\Tickets\Commerce\Order;
use TEC\Tickets\Commerce\Status\Status_Handler;
use TEC\Tickets\Commerce\Status\Trashed;
use TEC\Tickets\Commerce\Status\Unsupported;

/**
 * Replaces the client secret of a PaymentIntent with its digest, and checks a presented secret against what is stored.
 *
 * The order endpoint only ever compares the secret, so the digest is all an order needs to keep.
 *
 * @since 5.31.4
 */
final class Storage {
	/**
	 * The key of the payload that holds the digest of the client secret.
	 *
	 * @since 5.31.4
	 *
	 * @var string
	 */
	public const HASH_KEY = 'tec_client_secret_hash';

	/**
	 * Returns the digest of a client secret.
	 *
	 * @since 5.31.4
	 *
	 * @param string $secret The client secret.
	 *
	 * @return string The digest.
	 */
	public function hash( string $secret ): string {
		return hash( 'sha256', $secret );
	}

	/**
	 * Reshapes a value about to be saved under one of the payload meta keys.
	 *
	 * Hooked to the filter WordPress applies to every post meta value it saves, which passes the value first and
	 * its meta key second.
	 *
	 * @since 5.31.4
	 *
	 * @param mixed  $value    The value to save.
	 * @param string $meta_key The meta key it is saved under.
	 *
	 * @return mixed The value to save.
	 */
	public function for_meta( $value, $meta_key ) {
		return Webhooks::PENDING_WEBHOOKS_KEY === $meta_key ? $this->for_queued_webhook( $value ) : $this->for_storage( $value );
	}

	/**
	 * Replaces the client secret of a PaymentIntent with its digest and drops its next action.
	 *
	 * Anything that is not a PaymentIntent comes back as it came, and a payload that went through already does too.
	 *
	 * @since 5.31.4
	 *
	 * @param mixed $payload The payload to save.
	 *
	 * @return mixed The payload to save.
	 */
	public function for_storage( $payload ) {
		if ( ! is_array( $payload ) || ! isset( $payload['id'] ) || ! is_string( $payload['id'] ) || 0 !== strpos( $payload['id'], 'pi_' ) ) {
			return $payload;
		}

		$secret = $payload['client_secret'] ?? null;

		unset( $payload['client_secret'], $payload['next_action'] );

		if ( is_string( $secret ) && '' !== $secret ) {
			$payload[ self::HASH_KEY ] = $this->hash( $secret );
		}

		return $payload;
	}

	/**
	 * Reshapes a webhook queued for an order, which holds a PaymentIntent in its metadata.
	 *
	 * @since 5.31.4
	 *
	 * @param mixed $queued The queued webhook.
	 *
	 * @return mixed The queued webhook to save.
	 */
	public function for_queued_webhook( $queued ) {
		if ( ! is_array( $queued ) || ! isset( $queued['metadata']['gateway_payload'] ) ) {
			return $queued;
		}

		$queued['metadata']['gateway_payload'] = $this->for_storage( $queued['metadata']['gateway_payload'] );

		return $queued;
	}

	/**
	 * Tells whether a presented client secret is the one a stored payload was saved for.
	 *
	 * An order saved before the update still holds the secret in plain text, which stays valid until it is converted.
	 *
	 * @since 5.31.4
	 *
	 * @param mixed  $payload   The stored payload.
	 * @param string $presented The client secret in the request.
	 *
	 * @return bool
	 */
	public function matches( $payload, string $presented ): bool {
		if ( '' === $presented || ! is_array( $payload ) ) {
			return false;
		}

		$digest = $payload[ self::HASH_KEY ] ?? '';

		if ( is_string( $digest ) && '' !== $digest && hash_equals( $digest, $this->hash( $presented ) ) ) {
			return true;
		}

		$plain = $payload['client_secret'] ?? '';

		return is_string( $plain ) && '' !== $plain && hash_equals( $plain, $presented );
	}

	/**
	 * Lists the post meta keys that hold a Stripe PaymentIntent: the payload of each status, then the queue of
	 * webhooks held for an order.
	 *
	 * The statuses are the registered ones and the two the order repository falls back to for a trashed order and
	 * for a status it does not know.
	 *
	 * @since 5.31.4
	 *
	 * @return string[]
	 */
	public function payload_meta_keys(): array {
		$statuses = array_merge( tribe( Status_Handler::class )->get_all(), [ tribe( Trashed::class ), tribe( Unsupported::class ) ] );
		$keys     = [];

		foreach ( $statuses as $status ) {
			$keys[] = Order::get_gateway_payload_meta_key( $status );
		}

		$keys[] = Webhooks::PENDING_WEBHOOKS_KEY;

		return $keys;
	}
}
