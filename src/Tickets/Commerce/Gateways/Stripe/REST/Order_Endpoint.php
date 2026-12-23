<?php

namespace TEC\Tickets\Commerce\Gateways\Stripe\REST;

use TEC\Tickets\Commerce\Cart;
use TEC\Tickets\Commerce\Checkout;
use TEC\Tickets\Commerce\Gateways\Contracts\Abstract_REST_Endpoint;
use TEC\Tickets\Commerce\Gateways\Contracts\Traits\Requires_Login_To_Purchase;
use TEC\Tickets\Commerce\Gateways\Stripe\Client_Secret_Storage\Storage;
use TEC\Tickets\Commerce\Gateways\Stripe\Gateway;
use TEC\Tickets\Commerce\Gateways\Stripe\Payment_Intent;
use TEC\Tickets\Commerce\Gateways\Stripe\Payment_Intent_Handler;
use TEC\Tickets\Commerce\Gateways\Stripe\Status;
use TEC\Tickets\Commerce\Order;
use TEC\Tickets\Commerce\Sale_Window_Validator;

use TEC\Tickets\Commerce\Status\Completed;
use TEC\Tickets\Commerce\Status\Created;
use TEC\Tickets\Commerce\Status\Pending;
use TEC\Tickets\Commerce\Success;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Post;

/**
 * Class Order Endpoint.
 *
 * @since 5.3.0
 *
 * @package TEC\Tickets\Commerce\Gateways\Stripe\REST
 */
class Order_Endpoint extends Abstract_REST_Endpoint {
	use Requires_Login_To_Purchase;


	/**
	 * The REST API endpoint path.
	 *
	 * @since 5.3.0
	 *
	 * @var string
	 */
	protected string $path = '/commerce/stripe/order';

	/**
	 * Register the actual endpoint on WP Rest API.
	 *
	 * @since 5.3.0
	 */
	public function register() {
		$namespace     = tribe( 'tickets.rest-v1.main' )->get_events_route_namespace();
		$documentation = tribe( 'tickets.rest-v1.endpoints.documentation' );

		register_rest_route(
			$namespace,
			$this->get_endpoint_path(),
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'args'                => $this->create_order_args(),
				'callback'            => [ $this, 'handle_create_order' ],
				'permission_callback' => [ $this, 'can_purchase' ],
			]
		);

		register_rest_route(
			$namespace,
			$this->get_endpoint_path() . '/(?P<order_id>[0-9a-zA-Z_-]+)',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'args'                => $this->update_order_args(),
				'callback'            => [ $this, 'handle_update_order' ],
				'permission_callback' => [ $this, 'current_user_can_edit_order' ],
			]
		);

		$documentation->register_documentation_provider( $this->get_endpoint_path(), $this );
	}

	/**
	 * Arguments used for the endpoint.
	 *
	 * @since 5.3.0
	 *
	 * @return array
	 */
	public function create_order_args() {
		return [];
	}

	/**
	 * Authorizes the request with the Payment Intent client secret this site issued for the order.
	 *
	 * The cart-bound check in the parent class is still the preferred path. It needs the visitor's cart
	 * cookie, which does not always survive the round trip to Stripe: edge caches, proxies and
	 * www/non-www mismatches can all drop it. Since the buyer has already been charged by the time this
	 * route is called, losing the cookie must not strand the order.
	 *
	 * The client secret is a per-Payment-Intent credential Stripe issues to the buyer's browser, and we
	 * store its digest on the order when we create the intent, so possessing it is proof the caller is the
	 * buyer checking out. It is compared against what is stored on that specific order, never against the
	 * request's own claims, and it travels in the request body rather than the URL.
	 *
	 * @since 5.29.3
	 * @since 5.31.4 Compares the secret with the digest stored on the order, or with the secret an order saved by an earlier version still holds.
	 *
	 * @param WP_REST_Request $request          The REST Request instance.
	 * @param string          $gateway_order_id The Payment Intent ID.
	 *
	 * @return bool
	 */
	protected function request_carries_order_credential( WP_REST_Request $request, string $gateway_order_id ): bool {
		$client_secret = $request->get_param( 'client_secret' );

		if ( ! is_string( $client_secret ) || '' === $client_secret ) {
			return false;
		}

		$order = tec_tc_orders()->by_args(
			[
				'gateway_order_id' => $gateway_order_id,
				'gateway'          => Gateway::get_key(),
				'status'           => 'any',
			]
		)->first();

		// The status is verified here rather than in the query above; see order_is_in_flight().
		if ( ! $this->order_is_in_flight( $order ) ) {
			return false;
		}

		return $this->order_stores_client_secret( (int) $order->ID, $gateway_order_id, $client_secret );
	}

	/**
	 * Tells whether the payload stored on an order for a given Payment Intent matches a client secret.
	 *
	 * The Payment Intent is saved to the order's gateway payload when the intent is created, and again
	 * on every status change, so the same intent can appear under more than one status bucket, and an order
	 * saved before the digest was introduced can hold the secret in some of them. Only a payload whose own id
	 * matches the requested Payment Intent is considered.
	 *
	 * @since 5.31.4
	 *
	 * @param int    $order_id         The Tickets Commerce order post ID.
	 * @param string $gateway_order_id The Payment Intent ID.
	 * @param string $client_secret    The client secret in the request.
	 *
	 * @return bool
	 */
	private function order_stores_client_secret( int $order_id, string $gateway_order_id, string $client_secret ): bool {
		$order = tec_tc_get_order( $order_id );

		if ( empty( $order->gateway_payload ) || ! is_array( $order->gateway_payload ) ) {
			return false;
		}

		$storage = tribe( Storage::class );

		foreach ( $order->gateway_payload as $status_payloads ) {
			foreach ( (array) $status_payloads as $payload ) {
				if ( is_array( $payload ) && ( $payload['id'] ?? '' ) === $gateway_order_id && $storage->matches( $payload, $client_secret ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Reads the client secret stored on an order for a given Payment Intent.
	 *
	 * The Payment Intent is saved to the order's gateway payload when the intent is created, and again
	 * on every status change, so the same intent can appear under more than one status bucket. Only a
	 * payload whose own id matches the requested Payment Intent is considered.
	 *
	 * @since 5.29.3
	 * @deprecated 5.31.4 The order stores a digest of the client secret, not the secret. Use the `Client_Secret_Storage\Storage` class to compare one.
	 *
	 * @param int    $order_id         The Tickets Commerce order post ID.
	 * @param string $gateway_order_id The Payment Intent ID.
	 *
	 * @return string The stored client secret, or an empty string when there is none.
	 */
	protected function get_stored_client_secret( int $order_id, string $gateway_order_id ): string {
		_deprecated_function( __METHOD__, '5.31.4' );

		$order = tec_tc_get_order( $order_id );

		if ( empty( $order->gateway_payload ) || ! is_array( $order->gateway_payload ) ) {
			return '';
		}

		foreach ( $order->gateway_payload as $status_payloads ) {
			foreach ( (array) $status_payloads as $payload ) {
				if ( ! is_array( $payload ) ) {
					continue;
				}

				if ( ( $payload['id'] ?? '' ) !== $gateway_order_id ) {
					continue;
				}

				$stored_secret = $payload['client_secret'] ?? '';

				if ( is_string( $stored_secret ) && '' !== $stored_secret ) {
					return $stored_secret;
				}
			}
		}

		return '';
	}

	/**
	 * Handles the request that creates an order with Tickets Commerce and the Stripe gateway.
	 *
	 * @since 5.3.0
	 * @since 5.29.0.1 Removed the cart hash query param from the return URL. See SVUL-L34.
	 * @since 5.30.3.1 Return the handler's own error code and message, without its data, so the buyer sees how to recover.
	 * @since 5.31.2 Holds the order's stock before the payment intent, so concurrent checkouts cannot pay for the same seats.
	 * @since 5.31.2 Returns an error when a ticket in the cart is outside its sale window.
	 * @since 5.31.4 Returned errors without the order, the purchaser or the request as error data.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_Error|WP_REST_Response An array containing the data on success or a WP_Error instance on failure.
	 */
	public function handle_create_order( WP_REST_Request $request ) {
		$response = [
			'success' => false,
		];

		$orders    = tribe( Order::class );
		$messages  = $this->get_error_messages();
		$data      = $request->get_json_params();
		$purchaser = $orders->get_purchaser_data( $data );

		if ( is_wp_error( $purchaser ) ) {
			return $purchaser;
		}

		if ( ! tribe( Cart::class )->has_items() ) {
			return new WP_Error( 'tec-tc-empty-cart', $messages['empty-cart'] );
		}

		$cart = tribe( Cart::class );

		$sale_window_validation = tribe( Sale_Window_Validator::class )->validate_items( $cart->get_items_in_cart() );

		if ( is_wp_error( $sale_window_validation ) ) {
			return $sale_window_validation;
		}

		// Create the order and hold its stock before the payment intent: concurrent checkouts see the hold.
		$order = $orders->create_from_cart_holding_stock( tribe( Gateway::class ), $purchaser );

		if ( is_wp_error( $order ) ) {
			return $order;
		}

		if ( ! $order instanceof WP_Post ) {
			return new WP_Error( 'tec-tc-gateway-stripe-order-creation-failed', $messages['failed-order-creation'] );
		}

		$payment_intent = tribe( Payment_Intent_Handler::class )->update_payment_intent( $data, $order );

		if ( is_wp_error( $payment_intent ) ) {
			$code    = $payment_intent->get_error_code();
			$message = $payment_intent->get_error_message();

			/*
			 * Only the handler's own errors are written for the buyer. Stripe's messages are written for
			 * the merchant and can name the account's keys, and an error's data can carry the request,
			 * Authorization header included, so neither is passed on.
			 */
			if ( ! is_string( $code ) || 0 !== strpos( $code, 'tec-tc-gateway-stripe-' ) || ! $message ) {
				return new WP_Error( 'tec-tc-gateway-stripe-failed-creating-payment-intent', $messages['failed-creating-payment-intent'] );
			}

			return new WP_Error( $code, $message );
		}

		if ( empty( $payment_intent['id'] ) || empty( $payment_intent['created'] ) ) {
			return new WP_Error( 'tec-tc-gateway-stripe-failed-creating-order', $messages['failed-creating-order'] );
		}

		tec_tc_orders()
			->by_args(
				[
					'id' => $order->ID,
				]
			)
			->set_args(
				[
					'gateway_payload'  => $payment_intent,
					'gateway_order_id' => $payment_intent['id'],
				]
			)
			->save();

		$status = tribe( Status::class )->convert_to_commerce_status( $payment_intent['status'] );

		if ( ! in_array( $status->get_slug(), [ Created::SLUG, Pending::SLUG ], true ) ) {
			$orders->unlock_order( $order->ID );

			return new WP_Error( 'tec-tc-gateway-stripe-failed-payment', $messages['failed-payment'] );
		}

		// We will attempt to update the order status to the one returned by Stripe.
		$orders->modify_status(
			$order->ID,
			$status->get_slug(),
			[
				'gateway_payload'  => $payment_intent,
				'gateway_order_id' => $payment_intent['id'],
			]
		);

		$orders->unlock_order( $order->ID );

		// Respond with the client_secret for Stripe Usage.
		$response['success']       = true;
		$response['order_id']      = $order->ID;
		$response['client_secret'] = $payment_intent['client_secret'];
		$response['return_url']    = tribe( Checkout::class )->get_url();

		if ( $status->get_slug() === Pending::SLUG ) {
			$response['redirect_url'] = add_query_arg( [ 'tc-order-id' => $payment_intent['id'] ], tribe( Success::class )->get_url() );
		}

		$this->pending_order->set( $payment_intent['id'] );

		return new WP_REST_Response( $response );
	}

	/**
	 * Arguments used for the updating order endpoint.
	 *
	 * @since 5.3.0
	 *
	 * @return array
	 */
	public function update_order_args() {
		return [
			'order_id'      => [
				'description'       => __( 'Order ID (Payment Intent ID) in Stripe', 'event-tickets' ),
				'required'          => true,
				'type'              => 'string',
				'validate_callback' => static function ( $value ) {
					if ( ! is_string( $value ) ) {
						return new WP_Error( 'rest_invalid_param', 'The Order ID (Payment Intent ID) argument must be a string.', [ 'status' => 400 ] );
					}

					return $value;
				},
				'sanitize_callback' => [ $this, 'sanitize_callback' ],
			],
			'client_secret' => [
				'description'       => __( 'Client Secret from Stripe', 'event-tickets' ),
				'required'          => false,
				'type'              => 'string',
				'validate_callback' => static function ( $value ) {
					if ( ! is_string( $value ) ) {
						return new WP_Error( 'rest_invalid_param', 'The Client Secret argument must be a string.', [ 'status' => 400 ] );
					}

					return $value;
				},
				'sanitize_callback' => [ $this, 'sanitize_callback' ],
			],
		];
	}

	/**
	 * Handles the request that creates an order with Tickets Commerce and the Stripe gateway.
	 *
	 * @since 5.3.0
	 * @since 5.30.3.1 Refuse to complete a gateway order id held by more than one local order.
	 * @since 5.31.2 Returns an error, not a success, when the order refuses the paid status, e.g. because the stock is gone.
	 * @since 5.31.4 Returned errors without the order or the payment intent as error data.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_Error|WP_REST_Response An array containing the data on success or a WP_Error instance on failure.
	 */
	public function handle_update_order( WP_REST_Request $request ) {
		$response = [
			'success' => false,
		];

		$messages         = $this->get_error_messages();
		$gateway_order_id = $request->get_param( 'order_id' );

		$order = tec_tc_orders()->by_args(
			[
				'status'           => [
					tribe( Created::class )->get_wp_slug(),
					tribe( Pending::class )->get_wp_slug(),
				], // Potentially change this to method that fetch all non-final statuses.
				'gateway_order_id' => $gateway_order_id,
			]
		)->first();

		if ( is_wp_error( $order ) || empty( $order ) ) {
			return new WP_Error( 'tec-tc-gateway-stripe-order-not-found', $messages['order-not-found'] );
		}

		$orders = tribe( Order::class );

		// A gateway order id must map to exactly one local order; never complete one of several sharing it.
		if ( 1 !== count( $orders->get_order_ids_from_gateway_order_id( $gateway_order_id ) ) ) {
			return new WP_Error( 'tec-tc-gateway-stripe-payment-intent-order-mismatch', $messages['payment-intent-order-mismatch'] );
		}

		// Flag the order as on checkout screen hold.
		$orders->set_on_checkout_screen_hold( $order->ID );

		$client_secret  = $request->get_param( 'client_secret' );
		$payment_intent = Payment_Intent::get( $gateway_order_id );

		if ( is_wp_error( $payment_intent ) ) {
			return new WP_Error( 'tec-tc-gateway-stripe-failed-getting-payment-intent', $messages['failed-getting-payment-intent'] );
		}

		if ( empty( $payment_intent['id'] ) || $payment_intent['id'] !== $gateway_order_id ) {
			return new WP_Error( 'tec-tc-gateway-stripe-failed-payment-intent-id', $messages['failed-getting-payment-intent'] );
		}

		if ( $payment_intent['client_secret'] !== $client_secret ) {
			return new WP_Error( 'tec-tc-gateway-stripe-failed-payment-intent-secret', $messages['failed-payment-intent-secret'] );
		}

		/*
		 * Security: confirm the Payment Intent's amount matches this order's total before
		 * completing it, so a Payment Intent created for a different (e.g. lower-value) order
		 * cannot be used to mark this one paid.
		 */
		if ( ! Payment_Intent::is_valid_for_order( $payment_intent, $order ) ) {
			return new WP_Error( 'tec-tc-gateway-stripe-payment-intent-order-mismatch', $messages['payment-intent-order-mismatch'] );
		}

		$status = tribe( Status::class )->convert_payment_intent_to_commerce_status( $payment_intent );

		if ( ! $status ) {
			return new WP_Error( 'tec-tc-gateway-stripe-invalid-payment-intent-status', $messages['invalid-payment-intent-status'], [ 'status' => $status ] );
		}

		$updated = $orders->modify_status(
			$order->ID,
			$status->get_slug(),
			[
				'gateway_payload'  => $payment_intent,
				'gateway_order_id' => $payment_intent['id'],
			]
		);

		if ( ! in_array( $status->get_slug(), [ Completed::SLUG, Pending::SLUG ], true ) ) {
			return new WP_Error( 'tec-tc-gateway-stripe-failed-payment', $messages['failed-payment'] );
		}

		/*
		 * A refused paid status, e.g. a buyer who paid after their stock hold expired and lost the seat, must not
		 * be reported as a success. The order keeps its Payment Intent id for a refund. An order a webhook already
		 * moved to this status is not a refusal.
		 */
		if ( ! $updated && $status->get_wp_slug() !== get_post_status( $order->ID ) ) {
			do_action(
				'tribe_log',
				'error',
				__METHOD__,
				[
					'message'          => 'The buyer paid, but the order refused the paid status.',
					'order_id'         => $order->ID,
					'gateway_order_id' => $gateway_order_id,
					'status'           => $status->get_slug(),
				]
			);

			return new WP_Error(
				'tec-tc-gateway-stripe-unconfirmed-order',
				$messages['unconfirmed-order'],
				[ 'status' => 409 ]
			);
		}

		// Respond with the client_secret for Stripe Usage.
		$response['success']          = true;
		$response['status']           = $status->get_slug();
		$response['order_id']         = $order->ID;
		$response['gateway_order_id'] = $gateway_order_id;

		// When we have success we clear the cart.
		tribe( Cart::class )->clear_cart();

		$response['redirect_url'] = add_query_arg( [ 'tc-order-id' => $gateway_order_id ], tribe( Success::class )->get_url() );

		return new WP_REST_Response( $response );
	}

	/**
	 * Arguments used for the fail order endpoint.e
	 *
	 * @since 5.3.0
	 *
	 * @return array
	 */
	public function fail_order_args() {
		return [
			'order_id'      => [
				'description'       => __( 'Order ID in Stripe', 'event-tickets' ),
				'required'          => true,
				'type'              => 'string',
				'validate_callback' => static function ( $value ) {
					if ( ! is_string( $value ) ) {
						return new WP_Error( 'rest_invalid_param', 'The order ID argument must be a string.', [ 'status' => 400 ] );
					}

					return $value;
				},
				'sanitize_callback' => [ $this, 'sanitize_callback' ],
			],
			'failed_status' => [
				'description'       => __( 'To which status the failing should change this order to', 'event-tickets' ),
				'required'          => false,
				'type'              => 'string',
				'validate_callback' => static function ( $value ) {
					if ( ! is_string( $value ) ) {
						return new WP_Error( 'rest_invalid_param', 'The failed status argument must be a string.', [ 'status' => 400 ] );
					}

					return $value;
				},
				'sanitize_callback' => [ $this, 'sanitize_callback' ],
			],
			'failed_reason' => [
				'description'       => __( 'Why this particular order has failed.', 'event-tickets' ),
				'required'          => false,
				'type'              => 'string',
				'validate_callback' => static function ( $value ) {
					if ( ! is_string( $value ) ) {
						return new WP_Error( 'rest_invalid_param', 'The failed reason argument must be a string.', [ 'status' => 400 ] );
					}

					return $value;
				},
				'sanitize_callback' => [ $this, 'sanitize_callback' ],
			],
		];
	}

	/**
	 * Handles the request that creates an order with Tickets Commerce and the Stripe gateway.
	 *
	 * @since 5.3.0
	 *
	 * @deprecated 5.29.0.1
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return WP_Error|WP_REST_Response An array containing the data on success or a WP_Error instance on failure.
	 */
	public function handle_fail_order( WP_REST_Request $request ) {
		_deprecated_function( __METHOD__, '5.29.0.1', 'This method has been deprecated without a replacement.' );
	}

	/**
	 * Returns an array of error messages that are used by the API responses.
	 *
	 * @since 5.3.0
	 *
	 * @return array $messages Array of error messages.
	 */
	public function get_error_messages() {
		$messages = [
			'failed-order-creation'            => __( 'Creating new order failed, please refresh your checkout page.', 'event-tickets' ),
			'failed-completing-payment-intent' => __( 'Completing the Stripe PaymentIntent failed. Please try again.', 'event-tickets' ),
			'failed-creating-payment-intent'   => __( 'Creating new Stripe PaymentIntent failed. Please try again.', 'event-tickets' ),
			'failed-creating-order'            => __( 'Creating new Stripe order failed. Please try again.', 'event-tickets' ),
			'order-not-found'                  => __( 'Order not found, please restart your checkout process.', 'event-tickets' ),
			'failed-getting-payment-intent'    => __( 'Your payment is invalid. Please try again.', 'event-tickets' ),
			'failed-payment-intent-secret'     => __( 'Your payment failed security verification with Gateway. Please try again.', 'event-tickets' ),
			'payment-intent-order-mismatch'    => __( 'Your payment does not match this order. Please restart your checkout process.', 'event-tickets' ),
			'failed-payment'                   => __( 'Your payment method has failed. Please try again.', 'event-tickets' ),
			'invalid-payment-intent-status'    => __( 'Your payment status was not recognized. Please try again.', 'event-tickets' ),
			'empty-cart'                       => __( 'Cannot generate an order for an empty cart, please select new items to checkout.', 'event-tickets' ),
			'unconfirmed-order'                => __( 'Your payment went through, but the tickets you selected are no longer available. Do not pay again: contact the site for a refund.', 'event-tickets' ),
		];
		/**
		 * Filter the error messages for Stripe checkout.
		 *
		 * @since 5.3.0
		 *
		 * @param array $messages Array of error messages.
		 */
		return apply_filters( 'tec_tickets_commerce_stripe_order_endpoint_error_messages', $messages );
	}
}
