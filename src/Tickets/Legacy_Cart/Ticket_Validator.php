<?php
/**
 * Decides whether the current visitor can buy a ticket through the legacy cart.
 *
 * @since 5.31.3
 *
 * @package TEC\Tickets\Legacy_Cart
 */

namespace TEC\Tickets\Legacy_Cart;

use Tribe__Tickets__Ticket_Object as Ticket_Object;
use Tribe__Tickets__Tickets as Tickets;
use Tribe__Tickets__Tickets_Handler as Tickets_Handler;
use WP_Error;

/**
 * Class Ticket_Validator
 *
 * A ticket is accepted only when the visitor can read it and see its post, and the post and provider the request
 * names are the ticket's own.
 *
 * @since 5.31.3
 *
 * @package TEC\Tickets\Legacy_Cart
 */
final class Ticket_Validator {

	/**
	 * The error code of a ticket that cannot be bought from the cart.
	 *
	 * @since 5.31.3
	 *
	 * @var string
	 */
	private const NOT_ACCESSIBLE = 'ticket-not-accessible';

	/**
	 * Checks that the current visitor can buy a ticket from a post through a provider.
	 *
	 * @since 5.31.3
	 *
	 * @param int    $ticket_id The ticket ID.
	 * @param int    $post_id   The post the cart is for; `0` when the request names none.
	 * @param string $provider  The provider the ticket is bought through, as a slug, attendee type or class name; empty
	 *                          when the request names none, which no provider's cart answers to.
	 *
	 * @return WP_Error|null The reason the ticket cannot be bought, or `null` when it can or does not exist.
	 */
	public function validate( int $ticket_id, int $post_id, string $provider ): ?WP_Error {
		// A missing ticket is the provider's to reject: the cart endpoint answers it with the provider's own error.
		if ( ! get_post( $ticket_id ) ) {
			return null;
		}

		/** @var Tickets_Handler $handler */
		$handler  = tribe( 'tickets.handler' );
		$readable = $handler->is_ticket_readable( $ticket_id );

		if ( true !== $readable ) {
			return $readable;
		}

		$ticket_post = tribe_events_get_ticket_event( $ticket_id );

		if ( post_password_required( $ticket_post ) ) {
			return $this->not_accessible();
		}

		$ticket = $this->find_ticket( $ticket_id, $post_id ?: $ticket_post->ID );

		if ( null === $ticket || ( '' !== $provider && ! $this->is_sold_by( $ticket, $provider ) ) ) {
			return $this->not_accessible();
		}

		return null;
	}

	/**
	 * Finds a ticket among the tickets a post offers, a Series Pass on an event of its Series included.
	 *
	 * @since 5.31.3
	 *
	 * @param int $ticket_id The ticket ID.
	 * @param int $post_id   The post ID.
	 *
	 * @return Ticket_Object|null The ticket, or `null` when the post does not offer it.
	 */
	private function find_ticket( int $ticket_id, int $post_id ): ?Ticket_Object {
		foreach ( Tickets::get_all_event_tickets( $post_id ) as $ticket ) {
			if ( $ticket instanceof Ticket_Object && absint( $ticket->ID ) === $ticket_id ) {
				return $ticket;
			}
		}

		return null;
	}

	/**
	 * Whether a provider name, in any of the forms the cart hooks are named after, is the ticket's own provider.
	 *
	 * @since 5.31.3
	 *
	 * @param Ticket_Object $ticket   The ticket.
	 * @param string        $provider The provider name from the request.
	 *
	 * @return bool Whether the ticket is sold by that provider.
	 */
	private function is_sold_by( Ticket_Object $ticket, string $provider ): bool {
		$instance = $ticket->get_provider();

		if ( ! $instance instanceof Tickets ) {
			return false;
		}

		$names = [ $instance->orm_provider, $instance->attendee_object, get_class( $instance ) ];

		// Tribe Commerce's cart also answers to its legacy `tpp` slug.
		if ( 'tribe-commerce' === $instance->orm_provider ) {
			$names[] = 'tpp';
		}

		return in_array( $provider, $names, true );
	}

	/**
	 * Builds the error of a ticket the visitor cannot buy, without saying why.
	 *
	 * @since 5.31.3
	 *
	 * @return WP_Error The error.
	 */
	private function not_accessible(): WP_Error {
		return new WP_Error( self::NOT_ACCESSIBLE, self::NOT_ACCESSIBLE, [ 'status' => 401 ] );
	}
}
