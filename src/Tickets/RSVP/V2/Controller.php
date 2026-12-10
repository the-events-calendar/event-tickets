<?php
/**
 * V2 RSVP Controller - TC-based implementation.
 *
 * @since 5.30.0
 *
 * @package TEC\Tickets\RSVP\V2
 */

namespace TEC\Tickets\RSVP\V2;

use TEC\Common\Contracts\Provider\Controller as Controller_Contract;
use TEC\Tickets\RSVP\RSVP_Controller_Methods;
use Tribe__Template as Template;

/**
 * Class Controller
 *
 * @since 5.30.0
 *
 * @package TEC\Tickets\RSVP\V2
 */
class Controller extends Controller_Contract {
	use RSVP_Controller_Methods;

	/**
	 * The action that will be fired after the successful registration of this controller.
	 *
	 * @since 5.30.0
	 *
	 * @var string
	 */
	public static string $registration_action = 'tec_tickets_rsvp_v2_registered';

	/**
	 * Register the controller.
	 *
	 * @since 5.30.0
	 * @since 5.31.3 Removes the RSVP from the Tickets metabox list panel context.
	 *
	 * @return void
	 */
	protected function do_register(): void {
		$this->container->singleton( Metabox::class );
		$this->container->singleton( Classic_Editor::class );
		$this->container->singleton( Block_Editor::class );
		$block_editor = $this->container->get( Block_Editor::class );
		$block_editor->register();
		$this->container->singleton( Frontend::class );
		$this->container->singleton( Repository_Filters::class );
		$this->container->singleton( Cart\Repository_Filter::class );
		$this->container->singleton( REST\Order_Endpoint::class );
		$this->container->singleton( REST\Ticket_Endpoint::class );
		$this->container->singleton( Cart\RSVP_Cart::class );
		$this->container->singleton( Meta_Fields::class );
		$this->container->singleton( REST_Properties::class );

		$this->container->get( Assets::class )->register();

		$this->register_common_rsvp_implementations();

		// Bind the repositories as factories to make sure each instance is different.
		$this->container->bind(
			'tickets.ticket-repository.rsvp',
			Repositories\Ticket_Repository::class
		);
		$this->container->bind(
			'tickets.attendee-repository.rsvp',
			Repositories\Attendee_Repository::class
		);

		// Settings.
		add_filter(
			'tec_tickets_commerce_settings_top_level',
			$this->container->callback( Settings::class, 'change_tickets_commerce_settings' )
		);

		// Classic Editor.
		add_action( 'add_meta_boxes', $this->container->callback( Metabox::class, 'add' ) );
		add_action(
			'tec_event_tickets_rsvp_form__start',
			$this->container->callback( Metabox::class, 'display_responses_info' ),
			10,
			3
		);
		// Reposition the RSVP metabox to sit directly after the Tickets metabox.
		// Runs late (priority 100) so every metabox is registered before reordering.
		add_action( 'add_meta_boxes', $this->container->callback( Metabox::class, 'reorder_after_tickets_metabox' ), 100 );
		add_filter(
			'tec_tickets_enabled_ticket_forms',
			$this->container->callback( Classic_Editor::class, 'do_not_render_rsvp_form_toggle' )
		);
		add_filter(
			'tec_tickets_editor_list_ticket_types',
			$this->container->callback( Classic_Editor::class, 'do_not_show_rsvp_in_tickets_metabox' )
		);
		add_filter(
			'tribe_template_context:tickets/admin-views/editor/panel/list',
			$this->container->callback( Classic_Editor::class, 'remove_rsvp_from_tickets_metabox_context' )
		);

		add_action(
			'save_post',
			$this->container->callback( Classic_Editor::class, 'save_rsvp_on_post_save' ),
			20
		);

		// Hide the ticket header image option from the settings panel for posts with TC-RSVP tickets.
		add_filter(
			'tribe_template_pre_html:tickets/admin-views/editor/panel/header-image',
			[ $this, 'hide_header_image_from_ticket_settings' ],
			10,
			5
		);

		// Block Editor.
		add_filter(
			'tribe_editor_config',
			$this->container->callback( Block_Editor::class, 'add_rsvp_v2_editor_config' )
		);
		add_filter(
			'pre_render_block',
			$this->container->callback( Block_Editor::class, 'enqueue_tickets_block_assets' ),
			10,
			2
		);
		// Load in editor chrome (WP < 6.3 non-iframe) AND canvas iframe (WP 6.3+).
		add_action(
			'enqueue_block_editor_assets',
			$this->container->callback( Block_Editor::class, 'enqueue_rsvp_block_editor_styles' ),
			20
		);
		add_action(
			'enqueue_block_assets',
			$this->container->callback( Block_Editor::class, 'enqueue_rsvp_block_editor_styles' ),
			20
		);

		// Frontend.
		add_action( 'wp_enqueue_scripts', $this->container->callback( Frontend::class, 'enqueue_rsvp_assets' ) );
		add_filter(
			'tec_tickets_front_end_rsvp_form_template_content',
			$this->container->callback( Frontend::class, 'render_rsvp_template' ),
			10,
			5
		);

		add_action(
			'event_tickets_attendee_update',
			$this->container->callback( Frontend::class, 'update_attendee_data' ),
			10,
			2
		);
		add_action(
			'tec_tickets_my_tickets_ticket_information_after_ticket_name',
			$this->container->callback( Frontend::class, 'render_my_tickets_ticket_status' )
		);
		add_filter(
			'tribe_template_pre_html',
			$this->container->callback( Frontend::class, 'render_my_tickets_user_details' ),
			10,
			5
		);
		add_action(
			'tribe_tickets_tickets_hook',
			$this->container->callback( Frontend::class, 'do_not_display_rsvp_v1_tickets_form' ),
			10,
			2
		);

		// Repository.
		add_filter(
			'tec_tickets_commerce_repository_ticket_query_args',
			$this->container->callback( Repository_Filters::class, 'exclude_rsvp_tickets_from_repository_queries' ),
			10,
			2
		);
		add_filter(
			'tec_tickets_commerce_is_ticket',
			$this->container->callback( Repository_Filters::class, 'rsvp_are_tickets' ),
			10,
			2
		);
		add_filter(
			'tribe_repository_tc_tickets_query_args',
			$this->container->callback( Repository_Filters::class, 'maybe_include_rsvp_tickets' ),
			10,
			3
		);

		add_filter(
			'tec_tickets_commerce_cart_repository',
			$this->container->callback( Cart\Repository_Filter::class, 'use_rsvp_cart_when_needed' ),
			10,
			2
		);

		// REST.
		add_action( 'rest_api_init', $this->container->callback( REST\Order_Endpoint::class, 'register' ) );
		add_action( 'rest_api_init', $this->container->callback( REST\Ticket_Endpoint::class, 'register' ) );
		add_action( 'rest_api_init', $this->container->callback( REST\Ticket_Meta_Endpoint::class, 'register' ) );

		// RSVP-specific meta saving.
		add_action(
			'tec_tickets_commerce_after_save_ticket',
			$this->container->callback( Meta_Fields::class, 'save_show_not_going' ),
			10,
			3
		);

		add_filter(
			'tec_rest_ticket_properties_to_add',
			$this->container->callback( REST_Properties::class, 'add_show_not_going_to_rest_properties' )
		);

		// Add show_not_going to REST API documentation.
		add_filter(
			'tec_rest_swagger_ticket_request_body_definition',
			$this->container->callback( REST_Properties::class, 'add_show_not_going_to_request_body_docs' )
		);
		add_filter(
			'tec_rest_swagger_ticket_definition',
			$this->container->callback( REST_Properties::class, 'add_show_not_going_to_response_docs' )
		);

		add_filter(
			'tec_tickets_rsvp_get_attendees_by_id_pre',
			$this->container->callback( Attendees::class, 'get_rsvp_attendees_by_id' ),
			10,
			2
		);
		add_filter(
			'tec_tickets_rsvp_get_attendees_by_user_id_pre',
			$this->container->callback( Attendees::class, 'get_rsvp_attendees_by_user_id' ),
			10,
			3
		);

		// Attendees report: show Going/Not Going status and hide check-in for "not going" RSVPs.
		add_filter(
			'tribe_tickets_attendees_table_order_status',
			$this->container->callback( Attendees::class, 'modify_status_display' ),
			10,
			2
		);
		add_filter(
			'tec_tickets_attendees_table_column_check_in',
			$this->container->callback( Attendees::class, 'modify_checkin_display' ),
			10,
			2
		);
		add_filter(
			'event_tickets_attendees_table_row_actions',
			$this->container->callback( Attendees::class, 'modify_row_actions' ),
			10,
			2
		);
		add_filter(
			'tec_tickets_attendees_page_render_context',
			$this->container->callback( Attendees::class, 'add_ticket_overview_type_labels' )
		);

		// Both Attendance Totals classes exclude RSVPs by provider class alone; TC-RSVP needs the type.
		add_filter(
			'tribe_tickets_should_use_ticket_in_sales_counts',
			$this->container->callback( Attendees::class, 'exclude_rsvp_from_sales_counts' ),
			10,
			2
		);
		add_filter(
			'tribe_tickets_plus_should_use_ticket_in_sales_counts',
			$this->container->callback( Attendees::class, 'exclude_rsvp_from_sales_counts' ),
			10,
			2
		);
		add_action(
			'tec_tickets_commerce_attendee_after_create',
			$this->container->callback( Attendees::class, 'ensure_rsvp_status_on_create' ),
			10,
			3
		);

		add_action(
			'tec_tickets_commerce_single_order_details_metabox_after',
			$this->container->callback( Metabox::class, 'add_rsvp_status_to_single_order_details_metabox' )
		);

		// Void the hidden TC-RSVP Order once its last Attendee is deleted.
		add_action(
			'tec_tickets_commerce_attendee_before_delete',
			$this->container->callback( Attendees::class, 'void_order_after_last_attendee_deleted' )
		);

		// Add show_not_going property to REST responses for RSVP tickets.
		$this->hook_add_show_not_going_to_properties();

		add_filter(
			'tec_tickets_view_count_ticket_attendees_args',
			$this->container->callback( Attendees::class, 'exclude_rsvp_tickets_from_tickets_view_data_link_count' ),
			10,
			4
		);

		// RSVPs have no description; migrated ones would otherwise render their stale V1 excerpt.
		add_filter(
			'tribe_tickets_show_description',
			$this->container->callback( Ticket::class, 'hide_description' ),
			10,
			2
		);
	}

	/**
	 * Unregister the controller.
	 *
	 * @since 5.30.0
	 * @since 5.31.3 Removes the Tickets metabox list panel context filter.
	 *
	 * @return void
	 */
	public function unregister(): void {
		remove_filter(
			'tec_tickets_commerce_settings_top_level',
			$this->container->callback( Settings::class, 'change_tickets_commerce_settings' )
		);
		remove_action( 'add_meta_boxes', $this->container->callback( Metabox::class, 'add' ) );
		remove_action(
			'tec_event_tickets_rsvp_form__start',
			$this->container->callback( Metabox::class, 'display_responses_info' ),
			10
		);
		remove_action( 'add_meta_boxes', $this->container->callback( Metabox::class, 'reorder_after_tickets_metabox' ), 100 );
		remove_filter(
			'tec_tickets_enabled_ticket_forms',
			$this->container->callback( Classic_Editor::class, 'do_not_render_rsvp_form_toggle' )
		);
		remove_filter(
			'tec_tickets_editor_list_ticket_types',
			$this->container->callback( Classic_Editor::class, 'do_not_show_rsvp_in_tickets_metabox' )
		);
		remove_filter(
			'tribe_template_context:tickets/admin-views/editor/panel/list',
			$this->container->callback( Classic_Editor::class, 'remove_rsvp_from_tickets_metabox_context' )
		);
		remove_action(
			'save_post',
			$this->container->callback( Classic_Editor::class, 'save_rsvp_on_post_save' ),
			20
		);
		remove_filter(
			'tribe_template_pre_html:tickets/admin-views/editor/panel/header-image',
			[ $this, 'hide_header_image_from_ticket_settings' ],
			10
		);
		remove_filter(
			'tribe_editor_config',
			$this->container->callback( Block_Editor::class, 'add_rsvp_v2_editor_config' )
		);
		remove_filter(
			'pre_render_block',
			$this->container->callback( Block_Editor::class, 'enqueue_tickets_block_assets' )
		);
		remove_filter(
			'register_block_type_args',
			$this->container->callback( Block_Editor::class, 'add_rsvp_block_editor_style_args' ),
			10
		);
		remove_action(
			'enqueue_block_editor_assets',
			$this->container->callback( Block_Editor::class, 'enqueue_rsvp_block_editor_styles' ),
			20
		);
		remove_action(
			'enqueue_block_assets',
			$this->container->callback( Block_Editor::class, 'enqueue_rsvp_block_editor_styles' ),
			20
		);
		remove_action( 'wp_enqueue_scripts', $this->container->callback( Frontend::class, 'enqueue_rsvp_assets' ) );
		remove_filter(
			'tec_tickets_front_end_rsvp_form_template_content',
			$this->container->callback( Frontend::class, 'render_rsvp_template' )
		);
		remove_action(
			'event_tickets_attendee_update',
			$this->container->callback( Frontend::class, 'update_attendee_data' ),
		);
		remove_action(
			'tec_tickets_my_tickets_ticket_information_after_ticket_name',
			$this->container->callback( Frontend::class, 'render_my_tickets_ticket_status' ),
		);
		remove_filter(
			'tribe_template_pre_html',
			$this->container->callback( Frontend::class, 'render_my_tickets_user_details' ),
			10
		);
		remove_action(
			'tribe_tickets_tickets_hook',
			$this->container->callback( Frontend::class, 'do_not_display_rsvp_v1_tickets_form' )
		);
		remove_filter(
			'tec_tickets_commerce_repository_ticket_query_args',
			$this->container->callback( Repository_Filters::class, 'exclude_rsvp_tickets_from_repository_queries' )
		);
		remove_filter(
			'tec_tickets_commerce_is_ticket',
			$this->container->callback( Repository_Filters::class, 'rsvp_are_tickets' )
		);
		remove_filter(
			'tribe_repository_tc_tickets_query_args',
			$this->container->callback( Repository_Filters::class, 'maybe_include_rsvp_tickets' ),
			10
		);
		remove_filter(
			'tec_tickets_commerce_cart_repository',
			$this->container->callback( Cart\Repository_Filter::class, 'use_rsvp_cart_when_needed' )
		);
		remove_action( 'rest_api_init', $this->container->callback( REST\Order_Endpoint::class, 'register' ) );
		remove_action( 'rest_api_init', $this->container->callback( REST\Ticket_Endpoint::class, 'register' ) );
		remove_action( 'rest_api_init', $this->container->callback( REST\Ticket_Meta_Endpoint::class, 'register' ) );
		remove_action(
			'tec_tickets_commerce_after_save_ticket',
			$this->container->callback( Meta_Fields::class, 'save_show_not_going' )
		);

		$this->unhook_add_show_not_going_to_properties();

		remove_filter(
			'tec_rest_ticket_properties_to_add',
			$this->container->callback( REST_Properties::class, 'add_show_not_going_to_rest_properties' )
		);
		remove_filter(
			'tec_rest_swagger_ticket_request_body_definition',
			$this->container->callback( REST_Properties::class, 'add_show_not_going_to_request_body_docs' )
		);
		remove_filter(
			'tec_rest_swagger_ticket_definition',
			$this->container->callback( REST_Properties::class, 'add_show_not_going_to_response_docs' )
		);
		remove_filter(
			'tec_tickets_rsvp_get_attendees_by_id_pre',
			$this->container->callback( Attendees::class, 'get_rsvp_attendees_by_id' )
		);
		remove_filter(
			'tec_tickets_rsvp_get_attendees_by_user_id_pre',
			$this->container->callback( Attendees::class, 'get_rsvp_attendees_by_user_id' )
		);
		remove_filter(
			'tribe_tickets_attendees_table_order_status',
			$this->container->callback( Attendees::class, 'modify_status_display' )
		);
		remove_filter(
			'tec_tickets_attendees_table_column_check_in',
			$this->container->callback( Attendees::class, 'modify_checkin_display' )
		);
		remove_filter(
			'event_tickets_attendees_table_row_actions',
			$this->container->callback( Attendees::class, 'modify_row_actions' )
		);
		remove_filter(
			'tec_tickets_attendees_page_render_context',
			$this->container->callback( Attendees::class, 'add_ticket_overview_type_labels' )
		);
		remove_filter(
			'tribe_tickets_should_use_ticket_in_sales_counts',
			$this->container->callback( Attendees::class, 'exclude_rsvp_from_sales_counts' )
		);
		remove_filter(
			'tribe_tickets_plus_should_use_ticket_in_sales_counts',
			$this->container->callback( Attendees::class, 'exclude_rsvp_from_sales_counts' )
		);
		remove_action(
			'tec_tickets_commerce_attendee_after_create',
			$this->container->callback( Attendees::class, 'ensure_rsvp_status_on_create' )
		);
		remove_action(
			'tec_tickets_commerce_single_order_details_metabox_after',
			$this->container->callback( Metabox::class, 'add_rsvp_status_to_single_order_details_metabox' ),
		);
		remove_action(
			'tec_tickets_commerce_attendee_before_delete',
			$this->container->callback( Attendees::class, 'void_order_after_last_attendee_deleted' )
		);
		remove_filter(
			'tec_tickets_view_count_ticket_attendees_args',
			$this->container->callback( Attendees::class, 'exclude_rsvp_tickets_from_tickets_view_data_link_count' )
		);
		remove_filter(
			'tribe_tickets_show_description',
			$this->container->callback( Ticket::class, 'hide_description' )
		);
	}

	/**
	 * Filters the fields rendered in the Payments tab to replace the toggle to deactivate Tickets Commerce
	 * with one that will not allow the user to do that.
	 *
	 * @since 5.30.0
	 *
	 * @param array<string,mixed> $fields The fields to render in the tab.
	 *
	 * @return array<string,mixed> The filtered fields to render in the tab.
	 */
	public function change_tickets_commerce_settings( array $fields ): array {
		if ( ! isset( $fields['tec-settings-payment-enable'] ) ) {
			return $fields;
		}

		$is_tickets_commerce_enabled = tec_tickets_commerce_is_enabled();

		$fields['tec-settings-payment-enable'] = [
			'type' => 'html',
			'html' => '<div>
                  <input
                      type="hidden"
                      name="' . Settings::$tickets_commerce_enabled . '"
                      ' . checked( $is_tickets_commerce_enabled, true, false ) . '
                      id="tickets-commerce-enable-input"
                      class="tribe-dependency tribe-dependency-verified">
              </div>
              <h2 class="tec-tickets__admin-settings-tab-heading">' . esc_html__( 'Tickets Commerce', 'event-tickets' ) . '</h2>',
		];

		return $fields;
	}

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

		return $ticket_types;
	}

	/**
	 * Render V2 RSVP template for TC-RSVP tickets on the frontend.
	 *
	 * Hooks into `tec_tickets_front_end_rsvp_form_template_content` to render
	 * the V2 commerce RSVP template instead of the generic RSVP block template.
	 *
	 * @since 5.30.0
	 *
	 * @param string                  $content  The template content to be rendered.
	 * @param array<string,mixed>     $args     The RSVP block arguments.
	 * @param Tickets_Editor_Template $template The template object.
	 * @param WP_Post                 $post     The post object.
	 * @param bool                    $echo_output Whether to echo the output.
	 *
	 * @return string The modified HTML or original if not TC-RSVP.
	 */
	public function render_rsvp_template(
		string $content,
		array $args,
		Tickets_Editor_Template $template,
		WP_Post $post,
		bool $echo_output
	): string {
		$active_rsvps = $args['active_rsvps'] ?? [];

		// Find the first TC-RSVP ticket in the active RSVPs.
		$rsvp = null;
		foreach ( $active_rsvps as $ticket ) {
			if ( $ticket->type() === Constants::TC_RSVP_TYPE ) {
				$rsvp = $ticket;
				break;
			}
		}

		// Only process if we have a TC-RSVP ticket.
		if ( $rsvp === null ) {
			return $content;
		}

		$rsvp_template_args = [
			'rsvp'          => $rsvp,
			'post_id'       => $post->ID,
			'block_html_id' => Constants::TC_RSVP_TYPE . uniqid( '', true ),
			'step'          => '',
			'active_rsvps'  => $rsvp->date_in_range() ? [ $rsvp ] : [],
			'must_login'    => ! is_user_logged_in() && $this->login_required(),
		];

		$content .= $template->template( 'v2/commerce/rsvp', $rsvp_template_args, $echo_output );

		return $content;
	}

	/**
	 * Enqueue RSVP assets on the frontend.
	 *
	 * Assets are only enqueued when viewing a single post/event that has TC-RSVP tickets.
	 *
	 * @since 5.30.0
	 *
	 * @return void
	 */
	public function enqueue_rsvp_assets(): void {
		// Only enqueue on singular posts.
		if ( ! is_singular() ) {
			return;
		}

		$post_id = get_the_ID();

		// Only enqueue if the post has TC-RSVP tickets.
		if ( ! $this->post_has_tc_rsvp_tickets( $post_id ) ) {
			return;
		}

		// Enqueue the asset group.
		tribe_asset_enqueue_group( 'tec-tickets-commerce-rsvp' );
	}

	/**
	 * Check if a post has TC-RSVP tickets.
	 *
	 * @since 5.30.0
	 *
	 * @param int $post_id The post ID to check.
	 *
	 * @return bool True if the post has TC-RSVP tickets, false otherwise.
	 */
	protected function post_has_tc_rsvp_tickets( int $post_id ): bool {
		$module  = $this->container->make( Module::class );
		$tickets = $module->get_tickets( $post_id );

		foreach ( $tickets as $ticket ) {
			$ticket_type = get_post_meta( $ticket->ID, '_type', true );

			if ( Constants::TC_RSVP_TYPE === $ticket_type ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hides the ticket header image option from the settings panel when the post has TC-RSVP tickets.
	 *
	 * @since 5.30.0
	 *
	 * @param null|string         $html     The initial HTML.
	 * @param string              $file     Complete path to include the PHP File.
	 * @param string[]            $name     Template name.
	 * @param ?Template           $template Current instance of the Tribe__Template.
	 * @param array<string,mixed> $context  The context data passed to the template.
	 *
	 * @return null|string|false The initial HTML, or `false` to prevent the template from rendering.
	 */
	public function hide_header_image_from_ticket_settings( ?string $html = null, string $file = '', array $name = [], ?Template $template = null, array $context = [] ) {
		if ( ! isset( $context['post_id'] ) ) {
			return $html;
		}

		$repository = tribe( 'tickets.ticket-repository.rsvp' );
		$has_rsvp   = $repository->by( 'event', (int) $context['post_id'] )->found();

		return $has_rsvp ? false : $html;
	}

	/**
	 * Returns whether the RSVP form requires login.
	 *
	 * @since 5.30.0
	 *
	 * @return bool Whether the RSVP form requires login.
	 */
	private function login_required(): bool {
		$requirements = (array) tribe_get_option( 'ticket-authentication-requirements', [] );

		return in_array( 'event-tickets_rsvp', $requirements, true );
	}

	/**
	 * Add V2 RSVP configuration to the block editor config.
	 *
	 * @since 5.30.0
	 *
	 * @param array<string,mixed> $config The editor configuration.
	 *
	 * @return array<string,mixed> The modified editor configuration.
	 */
	public function add_rsvp_v2_editor_config( array $config ): array {
		$config['tickets']         ??= [];
		$config['tickets']['rsvpV2'] = [
			'enabled'         => true,
			'ticketsEndpoint' => '/tec/v1/tickets',
			'ticketType'      => Constants::TC_RSVP_TYPE,
		];

		return $config;
	}

	/**
	 * Filters the Tickets Commerce repository query args to exclude RSVP tickets from the list.
	 *
	 * @since 5.30.0
	 *
	 * @param Repository_Interface $repository The repository instance, unused.
	 * @param array<string,mixed>  $query_args The query args to be used to fetch the tickets.
	 *
	 * @return array<string,mixed> The modified query args.
	 */
	public function exclude_rsvp_tickets_from_repository_queries( Repository_Interface $repository, array $query_args ): array {
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- The meta query is filtered, not executed, by this method.
		$query_args['meta_query'] = isset( $query_args['meta_query'] ) && is_array( $query_args['meta_query'] ) ?
			$query_args['meta_query']
			: [];
		$context                  = $repository->get_request_context();

		// Let's make sure the meta query is not being added twice.
		foreach ( $query_args['meta_query'] as $meta_query ) {
			if (
				isset( $meta_query['key'], $meta_query['value'] )
				&& $meta_query['key'] === '_type'
				&& $meta_query['value'] === Constants::TC_RSVP_TYPE
			) {
				// The meta query has already been filtered to either exclude or include RSVP tickets, bail.
				return $query_args;
			}
		}

		if ( $context === Constants::FRONT_END_TICKETS_FORM_CONTEXT ) {
			// Include RSVP tickets from the list.
			return $query_args;
		}

		// Exclude RSVP tickets from the list.
		$query_args['meta_query'][ Constants::TYPE_META_QUERY_KEY ] = [
			'key'     => '_type',
			'compare' => '!=',
			'value'   => Constants::TC_RSVP_TYPE,
		];

		return $query_args;
	}

	/**
	 * Marks RSVP tickets as property tickets in the ticket detection logic in Tickets Commerce.
	 *
	 * @since 5.30.0
	 *
	 * @param bool  $is_ticket Whether the thing is a ticket.
	 * @param array $thing     The thing to check.
	 *
	 * @return bool Whether the thing is a ticket.
	 */
	public function rsvp_are_tickets( bool $is_ticket, array $thing ): bool {
		return isset( $thing['type'] ) && $thing['type'] === Constants::TC_RSVP_TYPE ? true : $is_ticket;
	}

	/**
	 * Filter the arguments used to fetch Tickets Commerce tickets to remove the RSVP tickets
	 * default exclusion if the request is for a specific ticket by ID.
	 *
	 * @since 5.30.0
	 *
	 * @param array<string,mixed> $query_args The arguments used to fetch tickets.
	 *
	 * @return array<string,mixed> The modified arguments.
	 */
	public function include_rsvp_tickets_by_id( array $query_args ): array {
		if ( isset( $query_args['p'] ) ) {
			unset( $query_args['meta_query'][ Constants::TYPE_META_QUERY_KEY ] );
		}

		return $query_args;
	}

	/**
	 * Hooks the filter that adds the show_not_going property to REST responses for RSVP tickets.
	 *
	 * Hooked to `tec_tickets_build_ticket_properties`.
	 *
	 * @since 5.30.0
	 *
	 * @return void
	 */
	private function hook_add_show_not_going_to_properties(): void {
		add_filter(
			'tec_tickets_build_ticket_properties',
			$this->container->callback( REST_Properties::class, 'add_show_not_going_to_properties' ),
			10,
			2
		);
	}

	/**
	 * Unhooks the filter that adds the show_not_going property to REST responses for RSVP tickets.
	 *
	 * Unhooks `tec_tickets_build_ticket_properties`.
	 *
	 * @since 5.30.0
	 *
	 * @return void
	 */
	private function unhook_add_show_not_going_to_properties(): void {
		remove_filter(
			'tec_tickets_build_ticket_properties',
			$this->container->callback( REST_Properties::class, 'add_show_not_going_to_properties' ),
			10
		);
	}
}
