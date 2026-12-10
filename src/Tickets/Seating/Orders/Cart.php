<?php
/**
 * Handle cart data for assigned seat tickets.
 *
 * @since 5.16.0
 *
 * @package TEC/Tickets/Seating/Orders
 */

namespace TEC\Tickets\Seating\Orders;

use Generator;
use TEC\Tickets\Commerce\Ticket;
use TEC\Tickets\Seating\Frontend\Session;
use TEC\Tickets\Seating\Meta;
use TEC\Tickets\Seating\Tables\Sessions;
use Tribe__Tickets__Ticket_Object as Ticket_Object;
use TEC\Tickets\Commerce\Cart as TicketsCommerce_Cart;
use WP_Post;

/**
 * Class Cart
 *
 * @since 5.16.0
 *
 * @package TEC/Tickets/Seating/Orders
 */
class Cart {
	/**
	 * The query argument that tells the seat selection block the buyer's seats were not held.
	 *
	 * @since 5.31.1
	 *
	 * @var string
	 */
	public const SEATS_NOT_HELD_QUERY_ARG = 'tec-tickets-seating-seats-not-held';

	/**
	 * A reference to the Session handler.
	 *
	 * @since 5.16.0
	 *
	 * @var Session
	 */
	private Session $session;

	/**
	 * A reference to the Sessions table handler.
	 *
	 * @since 5.16.0
	 *
	 * @var Sessions
	 */
	private Sessions $sessions;

	/**
	 * A memoized list of reservation stack Generators from object ID to ticket ID to reservation data.
	 * We're storing Generators and not arrays to keep the pointer to the current reservation data across
	 * multiple calls to the same ticket.
	 *
	 * @since 5.16.0
	 *
	 * @var array<int,array<int,array<int,Generator<array{
	 *     reservation_id: string,
	 *     seat_type_id: string,
	 *     seat_label: string,
	 * }>>>>
	 */
	private array $session_stacks = [];

	/**
	 * Whether the cart left out a seated ticket the session holds no seats for.
	 *
	 * @since 5.31.1
	 *
	 * @var bool
	 */
	private bool $left_out_unheld_seats = false;

	/**
	 * The event of the first seated ticket the cart left out, to send the buyer back to.
	 *
	 * @since 5.31.3
	 *
	 * @var int
	 */
	private int $left_out_event_id = 0;

	/**
	 * Cart constructor.
	 *
	 * @since 5.16.0
	 *
	 * @param Session  $session A reference to the Session handler.
	 * @param Sessions $sessions A reference to the Sessions table handler.
	 */
	public function __construct( Session $session, Sessions $sessions ) {
		$this->sessions = $sessions;
		$this->session  = $session;
	}

	/**
	 * Handles the seat selection for the cart.
	 *
	 * @since 5.16.0
	 * @since 5.29.5.1 Cap each seated ticket's quantity, and its seat labels, at the number of seats the session holds.
	 * @since 5.31.1 Leave out a seated ticket the session holds no seats for, cap a seated ticket posted without seat labels, and read the session of the posted event.
	 * @since 5.31.3 Read the session of each ticket's own event when no event is posted.
	 *
	 * @param array $data The data to prepare for the cart.
	 *
	 * @return array The prepared data.
	 */
	public function handle_seat_selection( array $data ): array {
		$this->left_out_unheld_seats = false;
		$this->left_out_event_id     = 0;

		if ( ! array_key_exists( 'tickets', $data ) ) {
			return $data;
		}

		$entries        = $this->session->get_entries();
		$posted_post_id = $data['post_id'] ?? 0;
		$held_by_event  = [];

		foreach ( $data['tickets'] as $key => $ticket_data ) {
			$ticket_id  = $ticket_data['ticket_id'] ?? 0;
			$has_labels = isset( $ticket_data['seat_labels'] );

			if ( ! $has_labels && ! get_post_meta( $ticket_id, Meta::META_KEY_ENABLED, true ) ) {
				continue;
			}

			/*
			 * The Attendee Registration page posts no event ID, and its cart can hold tickets for
			 * several events, so fall back to the event each ticket belongs to.
			 */
			$event_id = $posted_post_id ?: absint( get_post_meta( $ticket_id, Ticket::$event_relation_meta_key, true ) );

			if ( ! array_key_exists( $event_id, $held_by_event ) ) {
				$held_by_event[ $event_id ] = $this->get_seats_held_for_event( $entries, $event_id );
			}

			$held       = $held_by_event[ $event_id ];
			$seats_held = null === $held ? null : count( $held[ $ticket_id ] ?? [] );

			/*
			 * Capping to 0 is not enough: the cart repository reads a quantity under 1 as 1, and the
			 * ticket would sell with no seat.
			 */
			if ( 0 === $seats_held ) {
				unset( $data['tickets'][ $key ] );
				$this->left_out_unheld_seats = true;
				$this->left_out_event_id     = $this->left_out_event_id ?: $event_id;
				continue;
			}

			if ( null !== $seats_held && isset( $ticket_data['quantity'] ) && $ticket_data['quantity'] > $seats_held ) {
				$ticket_data['quantity'] = $seats_held;

				if ( $has_labels ) {
					$ticket_data['seat_labels'] = array_slice( (array) $ticket_data['seat_labels'], 0, $seats_held );
				}
			}

			if ( $has_labels ) {
				$ticket_data['extra']['seats'] = $ticket_data['seat_labels'];
			}

			$data['tickets'][ $key ] = $ticket_data;
		}

		return $data;
	}

	/**
	 * Sends the buyer back to the event page, instead of checkout, when the cart left out a seated ticket.
	 *
	 * @since 5.31.1
	 * @since 5.31.3 Send the buyer to the left-out ticket's event when no event is posted.
	 *
	 * @param string|null $url  The URL the cart redirects to.
	 * @param array       $data The cart data that was processed. Unused, kept for the filter signature.
	 *
	 * @return string|null The URL the cart redirects to.
	 */
	public function filter_checkout_redirect_url( $url, $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Filter callback signature.
		if ( ! $this->left_out_unheld_seats || null === $url ) {
			return $url;
		}

		// `get_permalink( 0 )` returns the current global post, not the event.
		$permalink = $this->left_out_event_id ? get_permalink( $this->left_out_event_id ) : false;

		return $permalink ? add_query_arg( self::SEATS_NOT_HELD_QUERY_ARG, '1', $permalink ) : $url;
	}

	/**
	 * Returns a Generator for the reservation stack for the given object ID and ticket ID.
	 *
	 * The Generator is memoized at the class instance level, following calls to the same object ID and ticket ID
	 * will return the same Generator with `current()` pointing to the current reservation data. It's the caller's
	 * responsibility to call `next()` to advance the Generator.
	 *
	 * @since 5.16.0
	 *
	 * @param string $token     The ephemeral token used to secure the iframe communication with the service.
	 * @param int    $object_id The object ID of the post the tickets are attached to.
	 * @param int    $ticket_id The ticket ID the request is for.
	 *
	 * @return Generator<array{
	 *     reservation_id: string,
	 *     seat_type_id: string,
	 *     seat_label: string,
	 * }> The reservation stack for the given object ID and ticket ID.
	 */
	private function get_session_stack( string $token, int $object_id, int $ticket_id ): Generator {
		if ( ! isset( $this->session_stacks[ $object_id ][ $ticket_id ] ) ) {
			foreach ( $this->get_token_reservations( $token ) as $reservation_ticket_id => $reservation_data ) {
				$generator = static fn(): Generator => yield from $reservation_data;
				$this->session_stacks[ $object_id ][ $reservation_ticket_id ] = $generator();
			}
		}

		return $this->session_stacks[ $object_id ][ $ticket_id ] ?? ( static fn() => yield from [] )();
	}

	/**
	 * Returns the memoized session token and object ID.
	 *
	 * If the values are not memoized, they will be memoized and returned.
	 *
	 * @since 5.16.0
	 *
	 * @return array{0: string, 1: int} The memoized session token and object ID.
	 */
	private function get_session_token_object_id(): array {
		$cache                = tribe_cache();
		$cached_session_token = $cache['tec_tc_session_token_object_id_session_token'] ?? null;
		$cached_object_id     = $cache['tec_tc_session_token_object_id_object_id'] ?? null;

		if ( null === $cached_session_token || null === $cached_object_id ) {
			[ $token, $object_id ]                                 = $this->session->get_session_token_object_id();
			$cached_session_token                                  = $token;
			$cached_object_id                                      = $object_id;
			$cache['tec_tc_session_token_object_id_session_token'] = $cached_session_token;
			$cache['tec_tc_session_token_object_id_object_id']     = $cached_object_id;
		}

		return [ $cached_session_token, $cached_object_id ];
	}

	/**
	 * Saves the seat data for the attendee.
	 *
	 * @since 5.16.0
	 * @since 5.29.5 Sanitized the seat label.
	 * @since 5.31.1 Read the seats from the session of the attendee's event.
	 *
	 * @param WP_Post       $attendee   The generated attendee.
	 * @param Ticket_Object $ticket     The ticket the attendee is generated for.
	 */
	public function save_seat_data_for_attendee( WP_Post $attendee, Ticket_Object $ticket ): void {
		$event_id = (int) $attendee->event_id;
		$token    = $event_id ? ( $this->session->get_entries()[ $event_id ] ?? '' ) : '';

		if ( $token ) {
			$session_stack    = $this->get_session_stack( $token, $event_id, (int) $ticket->ID );
			$reservation_data = $session_stack->current();
			$session_stack->next();
			$reservation_id = $reservation_data['reservation_id'] ?? '';
			update_post_meta( $attendee->ID, Meta::META_KEY_RESERVATION_ID, $reservation_id );
			$seat_label = Meta::sanitize_seat_label( $reservation_data['seat_label'] ?? '' );
			update_post_meta( $attendee->ID, Meta::META_KEY_ATTENDEE_SEAT_LABEL, $seat_label );
			$seat_type_id = $reservation_data['seat_type_id'] ?? '';
			update_post_meta( $attendee->ID, Meta::META_KEY_SEAT_TYPE, $seat_type_id );
		}

		$layout_id = $attendee->product_id ? get_post_meta( $attendee->product_id, Meta::META_KEY_LAYOUT_ID, true ) : false;

		// Add the layout ID to the attendee if it exists for the attendee product.
		if ( $layout_id ) {
			update_post_meta( $attendee->ID, Meta::META_KEY_LAYOUT_ID, $layout_id );
		}
	}

	/**
	 * Maybe clear the cart if the session is expired or the session is empty but cart has seated tickets.
	 *
	 * @since 5.16.0
	 *
	 * @return void
	 */
	public function maybe_clear_cart_for_empty_session(): void {
		[ $token, $object_id ] = $this->get_session_token_object_id();
		$cart                  = tribe( TicketsCommerce_Cart::class );

		// Check if there are any seating sessions available.
		if ( ! empty( $token ) || ! empty( $object_id ) ) {
			/**
			 * If we have a valid session, we should check if the token is expired or not.
			 * This is to force clear cart for cases where AJAX request may have failed to delete an expired token.
			 */
			if ( $this->sessions->get_seconds_left( $token ) <= 0 ) {
				$cart->clear_cart();
			}

			return;
		}

		// If the cart has any item with seating enabled then we need to clear the cart.
		foreach ( $cart->get_items_in_cart() as $ticket_id => $item ) {
			if ( get_post_meta( $ticket_id, META::META_KEY_ENABLED, true ) ) {
				$cart->clear_cart();
				break;
			}
		}
	}

	/**
	 * Determines if the cart has seating tickets.
	 *
	 * @since 5.17.0
	 *
	 * @return bool
	 */
	public function cart_has_seating_tickets(): bool {
		$cart = tribe( TicketsCommerce_Cart::class );

		foreach ( $cart->get_items_in_cart() as $ticket_id => $item ) {
			if ( get_post_meta( $ticket_id, Meta::META_KEY_ENABLED, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Fetches the token reservations either from the cache or from the database.
	 *
	 * @since 5.17.0
	 * @since 5.31.1 Memoize the reservations per token.
	 *
	 * @param string $token The token to fetch the reservations for.
	 *
	 * @return array<int,array{
	 *     reservation_id: string,
	 *     seat_type_id: string,
	 *     seat_label: string,
	 * }> The list of reservations for the given token.
	 */
	private function get_token_reservations( string $token ): array {
		$cache        = tribe_cache();
		$memo_key     = 'tec_tc_session_token_reservations_' . $token;
		$reservations = $cache[ $memo_key ] ?? null;

		if ( ! is_array( $reservations ) ) {
			$reservations       = $this->sessions->get_reservations_for_token( $token );
			$cache[ $memo_key ] = $reservations;
		}

		return $reservations;
	}

	/**
	 * Warms up the session caches that might be needed later.
	 *
	 * @since 5.17.0
	 * @since 5.31.1 Warm up the reservations of every session in the cookie.
	 *
	 * @return void The method does not return a valued, the cache is warmed up.
	 */
	public function warmup_caches(): void {
		foreach ( $this->session->get_entries() as $token ) {
			/** @noinspection UnusedFunctionResultInspection */
			$this->get_token_reservations( $token );
		}
	}

	/**
	 * Returns the seats held by the session of an event.
	 *
	 * The earliest expiring session can belong to another event, so the seats are read from the
	 * session of this one. A session on another event keeps the checkout cleanup from clearing the
	 * cart, so this event having none means it holds no seats.
	 *
	 * @since 5.31.3
	 *
	 * @param array<int,string> $entries  The session entries, from event ID to token.
	 * @param int               $event_id The event ID.
	 *
	 * @return array<int,array<int,array{reservation_id: string, seat_type_id: string, seat_label: string}>>|null
	 *     The reservations by ticket ID, or `null` when there is no session at all.
	 */
	private function get_seats_held_for_event( array $entries, int $event_id ): ?array {
		$token = $entries[ $event_id ] ?? '';

		if ( $token ) {
			return $this->sessions->get_reservations_for_token( $token );
		}

		return $entries ? [] : null;
	}
}
