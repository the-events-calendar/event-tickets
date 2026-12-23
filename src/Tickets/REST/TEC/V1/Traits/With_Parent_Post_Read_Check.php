<?php
/**
 * Trait With_Parent_Post_Read_Check
 *
 * @since 5.26.0
 *
 * @package TEC\Tickets\REST\TEC\V1\Traits
 */

declare( strict_types=1 );

namespace TEC\Tickets\REST\TEC\V1\Traits;

use Tribe__Tickets__Tickets as Tickets;
use WP_Post;
use WP_REST_Request;
use WP_REST_Posts_Controller;

/**
 * Trait With_Parent_Post_Read_Check
 *
 * @since 5.26.0
 *
 * @package TEC\Tickets\REST\TEC\V1\Traits
 */
trait With_Parent_Post_Read_Check {
	/**
	 * Returns whether the user can read the ticket.
	 *
	 * @since 5.26.0
	 * @since 5.31.4    Refuses a ticket whose event no longer exists.
	 *
	 * @param WP_REST_Request $request The request object.
	 *
	 * @return bool
	 */
	public function can_read( WP_REST_Request $request ): bool {
		$id = $request['id'] ?? null;

		// If requesting a specific post, validate status/visibility/password access.
		if ( $id ) {
			$post = get_post( (int) $id );
			if ( ! $post || $post->post_type !== $this->get_post_type() ) {
				return false;
			}

			$parent_post = $this->get_parent_post( (int) $id );
			if ( ! $parent_post ) {
				return false;
			}

			$endpoint_allowed = $this->guest_can_read() || current_user_can( get_post_type_object( $parent_post->post_type )->cap->read_post, $parent_post->ID );
			if ( ! $endpoint_allowed ) {
				return false;
			}

			$rest_controller = new WP_REST_Posts_Controller( $parent_post->post_type );

			if ( empty( $parent_post->post_password ) ) {
				return $rest_controller->check_read_permission( $parent_post );
			}

			return $rest_controller->can_access_password_content( $parent_post, $request ) && $rest_controller->check_read_permission( $parent_post );
		}

		// Collection/list requests: allow if endpoint is publicly readable or user has capability.
		return $this->guest_can_read() || current_user_can( get_post_type_object( $this->get_post_type() )->cap->read );
	}

	/**
	 * Formats a collection of posts into a collection of post entities.
	 *
	 * @since 5.26.0
	 * @since 5.27.0 method has been renamed.
	 * @since 5.31.4    Leaves out a ticket whose event no longer exists.
	 *
	 * @param array $posts The posts to format.
	 *
	 * @return array
	 */
	protected function format_entity_collection( array $posts ): array {
		$formatted_posts = [];
		foreach ( $posts as $post ) {
			$parent_post = $this->get_parent_post( (int) $post->ID );
			if ( ! $parent_post ) {
				continue;
			}

			$rest_controller = new WP_REST_Posts_Controller( $parent_post->post_type );

			if ( ! $rest_controller->check_read_permission( $parent_post ) ) {
				continue;
			}

			if ( ! empty( $parent_post->post_password ) && ! $rest_controller->can_access_password_content( $parent_post, $this->get_request() ) ) {
				continue;
			}

			$formatted_posts[] = $this->get_formatted_entity( $post );
		}

		return $formatted_posts;
	}

	/**
	 * Returns the post a ticket belongs to.
	 *
	 * Deleting an event keeps its ticket posts, so a ticket can outlive the post it belongs to.
	 *
	 * @since 5.31.4
	 *
	 * @param int $ticket_id The ticket post ID.
	 *
	 * @return WP_Post|null The parent post, or null when the ticket or its parent post no longer exists.
	 */
	private function get_parent_post( int $ticket_id ): ?WP_Post {
		$ticket_object = Tickets::load_ticket_object( $ticket_id );
		if ( ! $ticket_object ) {
			return null;
		}

		$parent_post_id = (int) $ticket_object->get_event_id();

		// get_post( 0 ) would return the global post instead.
		return $parent_post_id ? get_post( $parent_post_id ) : null;
	}
}
