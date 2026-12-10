<?php
/**
 * Classic Editor delegate for RSVP V2.
 *
 * @since 5.30.0
 *
 * @package TEC\Tickets\RSVP\V2
 */

namespace TEC\Tickets\RSVP\V2;

use TEC\Tickets\Commerce\Module;
use TEC\Tickets\Event;
use TEC\Tickets\RSVP\V2\Data_Transfer_Objects\Classic_Editor_Post_Data;
use Tribe__Tickets__Ticket_Object as Ticket_Object;

/**
 * Class Classic_Editor
 *
 * Handles Classic Editor integration for RSVP V2.
 *
 * @since 5.30.0
 *
 * @package TEC\Tickets\RSVP\V2
 *
 * @phpstan-import-type Post_Data from Classic_Editor_Post_Data
 * @phpstan-import-type Ticket_Add_Data from Classic_Editor_Post_Data
 */
class Classic_Editor {
	/**
	 * Filters the enabled form toggles that would render in the default Tickets metabox to
	 * remove the RSVP one.
	 *
	 * @since 5.30.0
	 *
	 * @param array<string,bool> $enabled A map from ticket types to their enabled status.
	 *
	 * @return array<string,bool> The filtered map of ticket types to their enabled status.
	 */
	public function do_not_render_rsvp_form_toggle( array $enabled ): array {
		$enabled['rsvp'] = false;

		return $enabled;
	}

	/**
	 * Filters the list table data to remove the RSVP tickets from the list.
	 *
	 * @since 5.30.0
	 *
	 * @param array<string,array<Ticket_Object>> $ticket_types The ticket types and their tickets.
	 *
	 * @return array<string,array<Ticket_Object>> The filtered ticket types and their tickets.
	 */
	public function do_not_show_rsvp_in_tickets_metabox( array $ticket_types ): array {
		$ticket_types['rsvp'] = [];

		// TC-RSVP tickets carry the Tickets Commerce provider, so they are bucketed under their own type.
		$ticket_types[ Constants::TC_RSVP_TYPE ] = [];

		return $ticket_types;
	}

	/**
	 * Filters the Tickets metabox list panel context to remove the TC-RSVP tickets from it.
	 *
	 * The RSVP is managed in its own metabox. Left in the list, it made the Tickets metabox
	 * show the attendees link, capacity and settings controls of a post that has tickets.
	 *
	 * @since 5.31.3
	 *
	 * @param array<string,mixed> $context The list panel template context.
	 *
	 * @return array<string,mixed> The filtered list panel template context.
	 */
	public function remove_rsvp_from_tickets_metabox_context( array $context ): array {
		if ( empty( $context['tickets'] ) || ! is_array( $context['tickets'] ) ) {
			return $context;
		}

		$context['tickets'] = array_values(
			array_filter(
				$context['tickets'],
				static function ( $ticket ): bool {
					return ! ( $ticket instanceof Ticket_Object && Constants::TC_RSVP_TYPE === $ticket->type() );
				}
			)
		);

		return $context;
	}

	/**
	 * Saves TC-RSVP ticket data when the parent post is saved in the Classic Editor.
	 *
	 * Hooked on the generic `save_post` action and guarded to only run for ticket-able
	 * post types, so we register a single hook instead of one per post type.
	 *
	 * @since 5.30.0
	 *
	 * @param int $post_id The post ID being saved.
	 *
	 * @return void
	 */
	public function save_rsvp_on_post_save( int $post_id ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( ! tribe_tickets_post_type_enabled( get_post_type( $post_id ) ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$post_data = wp_unslash( $_POST );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$this->process_rsvp_post_save( $post_id, $post_data );
	}

	/**
	 * Processes TC-RSVP ticket data from metabox POST values.
	 *
	 * @since 5.30.0
	 * @since 5.30.3 No longer changes the event's ticket provider to Tickets Commerce.
	 *
	 * @param int                 $post_id   The post ID being saved.
	 * @param array<string,mixed> $post_data The unslashed $_POST data from the metabox.
	 * @phpstan-param Post_Data   $post_data
	 *
	 * @return void
	 */
	private function process_rsvp_post_save( int $post_id, array $post_data ): void {
		if ( empty( $post_data['tec_tickets_rsvp_ticket_type'] ) || Constants::TC_RSVP_TYPE !== $post_data['tec_tickets_rsvp_ticket_type'] ) {
			return;
		}

		if ( ! isset( $post_data['tec_tickets_rsvp_enable'] ) ) {
			return;
		}

		$data = Classic_Editor_Post_Data::from_post_data( $post_data )->to_ticket_add_data();

		/**
		 * Filters the ticket data before saving TC-RSVP from the Classic Editor post save.
		 *
		 * @since 5.30.0
		 *
		 * @param Ticket_Add_Data $data      The serialized ticket data for ticket_add().
		 * @param int             $post_id   The parent post ID.
		 * @param Post_Data       $post_data The raw POST data from the metabox.
		 */
		$data = apply_filters( 'tec_tickets_rsvp_v2_classic_save_data', $data, $post_id, $post_data );

		unset( $data['ticket_provider'] );

		$event_id = Event::filter_event_id( $post_id, 'tickets-rsvp-classic-save' ) ?? $post_id;

		Module::get_instance()->ticket_add( $event_id, $data );
	}
}
