import './style.pcss';
import { getIframeElement, initServiceIframe } from '../../service/iframe';
import {
	INBOUND_APP_READY_FOR_DATA,
	INBOUND_SEATS_SELECTED,
	OUTBOUND_SEAT_TYPE_TICKETS,
	OUTBOUND_REMOVE_RESERVATIONS,
	removeAction,
	registerAction,
	sendPostMessage,
	getToken,
} from '../../service/api';
import { TicketRow } from './ticket-row';
import { localizedData } from './localized-data';
import { formatWithCurrency } from '../../currency';
import { getCheckoutHandlerForProvider } from './checkout-handlers';
import { start as startTimer, reset as resetTimer } from '@tec/tickets/seating/frontend/session'; // eslint-disable-line import/no-unresolved
import './filters';

const {
	objectName,
	seatTypeMap,
	labels,
	providerClass,
	postId,
	ajaxUrl,
	ajaxNonce,
	ACTION_POST_RESERVATIONS,
	ACTION_CLEAR_RESERVATIONS,
	sessionTimeout,
} = localizedData;

/**
 * The total price element.
 *
 * @since 5.16.0
 *
 * @type {HTMLElement|null}
 */
let totalPriceElement = null;

/**
 * The total tickets element.
 *
 * @since 5.16.0
 *
 * @type {HTMLElement|null}
 */
let totalTicketsElement = null;

/**
 * The empty ticket list message element.
 *
 * @since 5.16.0
 *
 * @type {HTMLElement|null}
 */
let emptyTicketMessageElement = null;

/**
 * The Confirm button selector.
 *
 * @since 5.16.0
 *
 * @type {string}
 */
const confirmSelector = '.tec-tickets-seating__modal .tec-tickets-seating__sidebar-control--confirm';

/**
 * Whether the unload event has been registered or not.
 */
let unloadEventRegistered = false;

/**
 * @typedef {Object} SeatMapTicketEntry
 * @property {string} ticketId    The ticket ID.
 * @property {string} name        The ticket name.
 * @property {string} price       The ticket price localized and including the currency symbol.
 * @property {number} priceValue  The ticket price as a float value.
 * @property {string} description The ticket description.
 * @property {number} maxLimit    The maximum number of tickets that can be selected.
 */

/**
 * @typedef {Object} A11yDialog
 * @property {HTMLElement} node The dialog element.
 */

/**
 * The tickets map.
 *
 * @since 5.16.0
 *
 * @type {Object<string, SeatMapTicketEntry>}
 */
const tickets = Object.values( seatTypeMap ).reduce( ( map, seatType ) => {
	seatType.tickets.forEach( ( ticket ) => {
		map[ ticket.ticketId ] = ticket;
	} );
	return map;
}, {} );

/**
 * The current fetch signal handler.
 *
 * @since 5.16.0
 *
 * @type {AbortController}
 */
let currentController = new AbortController();

/**
 * Whether the reservations should be cancelled on hide or destroy of the seat selection modal or not.
 * By default, the reservations will be cancelled, but this flag will be set to `false` during checkout.
 *
 * @since 5.16.0
 *
 * @type {boolean}
 */
let shouldCancelReservations = true;

/**
 * Formats the text representing the total number of tickets selected.
 *
 * @since 5.16.0
 *
 * @param {number} value The value to format.
 *
 * @return {string} The formatted value.
 */
function formatTicketNumber( value ) {
	return value === 1 ? labels.oneTicket : labels.multipleTickets.replace( '{count}', value );
}

/**
 * Disable the Checkout confirmation button(s).
 *
 * @since 5.16.0
 *
 * @param {HTMLElement|null} parentElement The parent element to disable the checkout button for.
 *
 * @return {void}
 */
function enableCheckout( parentElement ) {
	parentElement = parentElement || document;
	Array.from( parentElement.querySelectorAll( confirmSelector ) ).forEach( ( confirm ) => {
		confirm.disabled = false;
	} );
}

/**
 * Enables the Checkout confirmation button(s).
 *
 * @since 5.16.0
 *
 * @param {HTMLElement|null} parentElement The parent element to enable the checkout button for.
 *
 * @return {void}
 */
function disableCheckout( parentElement ) {
	parentElement = parentElement || document;
	Array.from( parentElement.querySelectorAll( confirmSelector ) ).forEach( ( confirm ) => {
		confirm.disabled = true;
	} );
}

/**
 * Updates the total prices and number of tickets in the block.
 *
 * @since 5.16.0
 *
 * @param {HTMLElement|null} parentElement The parent element to update the totals for.
 *
 * @return {void} The total prices and number of tickets are updated.
 */
function updateTotals( parentElement ) {
	parentElement = parentElement || document;
	const rows = Array.from( parentElement.querySelectorAll( '.tec-tickets-seating__ticket-row' ) );

	if ( rows.length ) {
		enableCheckout( parentElement );
	} else {
		disableCheckout( parentElement );
	}

	totalPriceElement.innerText = formatWithCurrency(
		rows.reduce( function ( acc, row ) {
			return acc + Number( row.dataset.price );
		}, 0 )
	);
	totalTicketsElement.innerText = formatTicketNumber( rows.length );

	const totalsWrapper = parentElement.querySelector( '.tec-tickets-seating__total' );
	if ( rows.length === 0 ) {
		totalsWrapper.classList.add( 'tec-tickets-seating__total-hidden' );
	} else {
		totalsWrapper.classList.remove( 'tec-tickets-seating__total-hidden' );
	}
}

/**
 * @typedef {Object} TicketSelectionProps
 * @property {string} reservationId The reservation UUID.
 * @property {string} seatColor     The seat type color.
 * @property {string} seatLabel     The seat type label.
 * @property {string} seatTypeId    The seat type ID.
 * @property {string} ticketId      The ticket ID.
 */

/**
 * Add a ticket to the selection.
 *
 * @since 5.16.0
 *
 * @param {HTMLElement|null}     parentElement The parent element to add the ticket to.
 * @param {TicketSelectionProps} props         The props for the Ticket Row component.
 *
 * @return {void} The ticket row is added to the DOM.
 */
function addTicketToSelection( parentElement, props ) {
	parentElement = parentElement || document;
	const priceValue = tickets?.[ props.ticketId ]?.priceValue ?? null;
	const formattedPrice = tickets?.[ props.ticketId ]?.price ?? null;
	const ticketName = tickets?.[ props.ticketId ]?.name ?? null;

	if ( priceValue === null || ticketName === null ) {
		return;
	}

	const ticketRowProps = {
		seatTypeId: props.seatTypeId,
		ticketId: props.ticketId,
		price: priceValue,
		color: props.seatColor,
		ticketName,
		seatLabel: props.seatLabel,
		formattedPrice,
	};

	parentElement.querySelector( '.tec-tickets-seating__ticket-rows' ).appendChild( TicketRow( ticketRowProps ) );
}

/**
 * Posts the reservations to the backend replacing the existing ones.
 *
 * @since 5.16.0
 *
 * @param {Object} reservations The reservation IDs to post to the backend.
 */
async function postReservationsToBackend( reservations ) {
	// First of all, cancel any similar requests that might be in progress.
	await currentController.abort( 'New reservations data' );
	const newController = new AbortController();

	const requestUrl = new URL( ajaxUrl );
	requestUrl.searchParams.set( '_ajax_nonce', ajaxNonce );
	requestUrl.searchParams.set( 'action', ACTION_POST_RESERVATIONS );
	requestUrl.searchParams.set( 'postId', postId );
	let response = null;

	response = await fetch( requestUrl.toString(), {
		method: 'POST',
		signal: newController.signal,
		body: JSON.stringify( {
			token: getToken(),
			reservations,
		} ),
	} );

	currentController = newController;

	if ( ! response.ok ) {
		console.error( 'Failed to post reservations to backend' ); // eslint-disable-line no-console
		return false;
	}

	return true;
}

/**
 * Updates the tickets selection.
 *
 * @since 5.16.0
 *
 * @param {HTMLElement|null}       parentElement The parent element to add the tickets to.
 * @param {TicketSelectionProps[]} items         The items to add to the selection.
 */
function updateTicketsSelection( parentElement, items ) {
	parentElement = parentElement || document;
	parentElement.querySelector( '.tec-tickets-seating__ticket-rows' ).innerHTML = '';

	items.forEach( ( item ) => {
		addTicketToSelection( parentElement, item );
	} );

	const reservations = items.reduce( ( acc, item ) => {
		acc[ item.ticketId ] = acc[ item.ticketId ] || [];
		acc[ item.ticketId ].push( {
			reservationId: item.reservationId,
			seatTypeId: item.seatTypeId,
			seatLabel: item.seatLabel,
		} );
		return acc;
	}, {} );

	postReservationsToBackend( reservations );

	updateTotals( parentElement );
}

/**
 * Updates the empty tickets message.
 *
 * @since 5.16.0
 *
 * @param {number|null} ticketCount The number of selected tickets.
 */
function updateEmptyTicketsMessage( ticketCount ) {
	if ( ! ticketCount ) {
		emptyTicketMessageElement.classList.remove( 'tec-tickets-seating__empty-tickets-message-hidden' );
	} else {
		emptyTicketMessageElement.classList.add( 'tec-tickets-seating__empty-tickets-message-hidden' );
	}
}

/**
 * Rejects the non-string and empty values a malformed service message could carry.
 *
 * @since 5.31.3
 *
 * @param {*} value The value to check.
 *
 * @return {boolean} True if the value is a non-empty string.
 */
function isNonEmptyString( value ) {
	return typeof value === 'string' && value !== '';
}

/**
 * Validates a selection item received from the service is valid.
 *
 * @since 5.16.0
 * @since 5.31.3 Checks the type of each field.
 *
 * @param {Object} item The item to validate.
 *
 * @return {boolean} True if the item is valid, false otherwise.
 */
function validateSelectionItemFromService( item ) {
	if ( ! item || typeof item !== 'object' ) {
		return false;
	}

	const hasTicketId = isNonEmptyString( item.ticketId ) || Number.isInteger( item.ticketId );

	return (
		hasTicketId &&
		isNonEmptyString( item.seatTypeId ) &&
		isNonEmptyString( item.seatLabel ) &&
		isNonEmptyString( item.reservationId ) &&
		isNonEmptyString( item.seatColor )
	);
}

/**
 * Registers the handlers for the msssages received from the service.
 *
 * @since 5.16.0
 * @since 5.31.3 Ignores a seat selection message that is not a list.
 *
 * @param {HTMLElement} iframe The service iframe element to listen to.
 */
function registerActions( iframe ) {
	// When the service is ready for data, send the seat type map to the iframe.
	registerAction( INBOUND_APP_READY_FOR_DATA, () => {
		removeAction( INBOUND_APP_READY_FOR_DATA );
		sendPostMessage( iframe, OUTBOUND_SEAT_TYPE_TICKETS, seatTypeMap );
	} );

	// When a seat is selected, add it to the selection.
	registerAction( INBOUND_SEATS_SELECTED, ( items ) => {
		if ( ! Array.isArray( items ) ) {
			return;
		}

		const validItems = items.filter( ( item ) => validateSelectionItemFromService( item ) );

		updateTicketsSelection( iframe.closest( '.event-tickets' ), validItems );

		updateEmptyTicketsMessage( validItems.length );
	} );
}

/**
 * Watches for click events on the sidebar arrow to toggle it up and down
 *
 * @since 5.16.0
 *
 *
 * @param {HTMLElement} dom The dom or document
 */
function toggleMobileSidebarOpen( dom ) {
	dom = dom || document;

	dom.querySelector( '.tec-tickets-seating__sidebar-arrow' ).addEventListener( 'click', () => {
		const sidebar = dom.querySelector( '.tec-tickets-seating__modal-sidebar' );
		if ( sidebar ) {
			sidebar.classList.toggle( 'tec-tickets-seating__modal-sidebar-open' );
		}
	} );
}

/**
 * Setups up the mobile version of the ticket drawer and iframe.
 *
 * @since 5.16.0
 *
 *
 * @param {HTMLElement} dom The dom or document
 */
function setupMobileTicketsDrawer( dom ) {
	dom = dom || document;

	if ( window && window.innerWidth <= 960 ) {
		const iframeContainer = dom.querySelector( '.tec-tickets-seating__iframe-container' );
		iframeContainer.style.height = iframeContainer.clientHeight + 'px';
		iframeContainer.style.maxHeight = iframeContainer.clientHeight + 'px';

		const sidebarContainer = dom.querySelector( '.tec-tickets-seating__modal-sidebar_container' );
		sidebarContainer.style.height = sidebarContainer.clientHeight + 'px';
		sidebarContainer.style.minHeight = sidebarContainer.clientHeight + 'px';
		sidebarContainer.style.maxHeight = sidebarContainer.clientHeight + 'px';

		const sidebar = sidebarContainer.querySelector( '.tec-tickets-seating__modal-sidebar' );
		if ( sidebar ) {
			sidebar.style.position = 'absolute';
		}
	}
}

/**
 * Bootstraps the service iframe starting the communication with the service.
 *
 * @since 5.16.0
 *
 * @param {HTMLDocument|null} dom The document to use to bootstrap the iframe.
 *
 * @return {Promise<boolean>} A promise that resolves to true if the iframe is ready to communicate with the service.
 */
export async function bootstrapIframe( dom ) {
	dom = dom || document;
	const iframe = getIframeElement( dom );

	if ( ! iframe ) {
		console.error( 'Iframe element not found.' ); // eslint-disable-line no-console
		return false;
	}

	// Register the actions before initializing the iframe to avoid race conditions.
	registerActions( iframe );

	try {
		await initServiceIframe( iframe );
	} catch ( err ) {
		// Reload the page: the server will render a tickets block explaining what is happening.
		window.location.reload();
		return false;
	}

	toggleMobileSidebarOpen( dom );
	setupMobileTicketsDrawer( dom );

	totalPriceElement = dom.querySelector( '.tec-tickets-seating__total-price' );

	totalTicketsElement = dom.querySelector( '.tec-tickets-seating__total-text' );

	emptyTicketMessageElement = dom.querySelector( '.tec-tickets-seating__empty-tickets-message' );
}

/**
 * Creates a URL for the reservation cancel request.
 *
 * @since 5.25.0
 *
 * @return {URL} The URL for the reservation cancel request.
 */
export function getReservationCancelRequest() {
	const requestUrl = new URL( ajaxUrl );
	requestUrl.searchParams.set( '_ajax_nonce', ajaxNonce );
	requestUrl.searchParams.set( 'action', ACTION_CLEAR_RESERVATIONS );
	requestUrl.searchParams.set( 'token', getToken() );
	requestUrl.searchParams.set( 'postId', postId );

	return requestUrl;
}

/**
 * Prompts the backend to cancel the reservations.
 *
 * @since 5.16.0
 *
 * @return {Promise<boolean>} A promise that resolves to `true` if the reservations were removed successfully,
 *                            `false` otherwise.
 */
async function cancelReservationsOnBackend() {
	// First of all, cancel any similar requests that might be in progress.
	await currentController.abort( 'New reservations data' );
	const newController = new AbortController();

	const requestUrl = getReservationCancelRequest();
	const response = await fetch( requestUrl.toString(), {
		signal: newController.signal,
		method: 'POST',
	} );

	currentController = newController;

	if ( ! response.ok ) {
		console.error( 'Failed to remove reservations from backend' ); // eslint-disable-line no-console
		return false;
	}

	return true;
}

/**
 * Sends a request to the backend to cancel the reservations using the Beacon API.
 *
 * This function is called when the page is unloaded, and it sends a request to the backend to cancel
 * the reservations made by the user. It uses the Beacon API to ensure that the request is sent even
 * if the page is being unloaded (closed or navigated away from).
 *
 * @since 5.25.0
 *
 * @return {void} The request is sent to the backend using the Beacon API.
 */
export function cancelReservationsViaBeacon() {
	if ( ! shouldCancelReservations ) {
		return;
	}

	const requestUrl = getReservationCancelRequest();
	window.navigator.sendBeacon( requestUrl.toString() );
}

/**
 * Registers the unload event listener to send a request to cancel reservations
 * when the page is unloaded.
 *
 * @since 5.25.0
 *
 * @return {void} The unload event listener is registered.
 */
function registerUnloadEvent() {
	if ( unloadEventRegistered ) {
		return;
	}

	window.addEventListener( 'beforeunload', cancelReservationsViaBeacon );
	unloadEventRegistered = true;
}

/**
 * Unregisters the unload event listener to prevent sending a request to cancel
 * reservations when the page is unloaded.
 *
 * @since 5.25.0
 *
 * @return {void} The unload event listener is unregistered.
 */
function unregisterUnloadEvent() {
	if ( ! unloadEventRegistered ) {
		return;
	}

	window.removeEventListener( 'beforeunload', cancelReservationsViaBeacon );
	unloadEventRegistered = false;
}

/**
 * Clears the ticket selection from the DOM.
 *
 * @since 5.16.0
 *
 * @return {void} The ticket selection is cleared.
 */
function clearTicketSelection() {
	Array.from(
		document.querySelectorAll( '.tec-tickets-seating__ticket-rows .tec-tickets-seating__ticket-row' )
	).forEach( ( row ) => {
		row.remove();
	} );
}

/**
 * Dispatches a clear reservations message to the service through the iframe.
 *
 * @since 5.16.0
 *
 * @param {HTMLElement|null} dialogElement The dialog element the iframe element that should be used to communicate with the service.
 */
export async function cancelReservations( dialogElement ) {
	if ( ! shouldCancelReservations ) {
		return;
	}

	const iframe = dialogElement
		? dialogElement.querySelector( '.tec-tickets-seating__iframe-container iframe.tec-tickets-seating__iframe' )
		: null;

	if ( iframe ) {
		sendPostMessage( iframe, OUTBOUND_REMOVE_RESERVATIONS );
	}

	await cancelReservationsOnBackend();
	resetTimer();
	clearTicketSelection();
	unregisterUnloadEvent();
}

/**
 * Closes the modal element using its reference on the window object.
 *
 * @since 5.16.0
 *
 * @return {void} The modal is closed.
 */
export function closeModal() {
	const modal = window?.[ objectName ];

	if ( ! modal ) {
		return;
	}

	modal._hide();
}

/**
 * @typedef {Object} SelectedTicket
 * @property {string} ticket_id The ticket ID.
 * @property {number} quantity  The quantity of the ticket.
 * @property {string} optout    Whether the ticket is opted out or not.
 */

/**
 * Reads and compiles a list of the selected tickets from the DOM
 *
 * @since 5.16.0
 *
 * @return {SelectedTicket[]} A list of the selected tickets.
 */
function readTicketsFromSelection() {
	const ticketsFromSelection = Array.from(
		document.querySelectorAll( '.tec-tickets-seating__ticket-rows .tec-tickets-seating__ticket-row' )
	).reduce( ( acc, row ) => {
		const ticketId = row.dataset.ticketId;

		if ( ! acc?.[ ticketId ] ) {
			acc[ ticketId ] = {
				ticket_id: ticketId,
				quantity: 1,
				optout: '1', // @todo: actually pull this from the Attendee data collection.
				seat_labels: [ row.dataset.seatLabel ],
			};
		} else {
			acc[ ticketId ].quantity++;
			acc[ ticketId ].seat_labels = [ ...acc[ ticketId ].seat_labels, row.dataset.seatLabel ];
		}

		return acc;
	}, {} );

	return Object.values( ticketsFromSelection );
}

/**
 * Proceeds to the checkout phase according to the provider.
 *
 * @since 5.16.0
 *
 * @return {Promise<void>} A promise that resolves to void. Note that, most likely, the checkout will redirect to the
 *                          provider's checkout page.
 */
async function proceedToCheckout() {
	// The seat selection modal will be hidden or destroyed, so we should not cancel the reservations.
	shouldCancelReservations = false;
	const checkoutHandler = getCheckoutHandlerForProvider( providerClass );

	if ( ! checkoutHandler ) {
		console.error( `No checkout handler found for provider ${ providerClass }` ); // eslint-disable-line no-console
		return;
	}

	// Ensure the unload event is unregistered to avoid sending a request to cancel reservations.
	unregisterUnloadEvent();

	const data = new FormData();
	data.append( 'provider', providerClass );
	data.append( 'attendee[optout]', '1' );
	data.append( 'tickets_tickets_ar', '1' );

	const selectedTickets = readTicketsFromSelection();

	data.append( 'tribe_tickets_saving_attendees', '1' );
	data.append(
		'tribe_tickets_ar_data',
		JSON.stringify( {
			tribe_tickets_tickets: selectedTickets,
			tribe_tickets_meta: [],
			tribe_tickets_post_id: postId,
		} )
	);

	const ok = await checkoutHandler( data );

	if ( ! ok ) {
		console.error( 'Failed to proceed to checkout.' ); // eslint-disable-line no-console
	}

	shouldCancelReservations = true;
}

/**
 * Append the expire date to the iframe src.
 *
 * @since 5.16.0
 *
 * @param {A11yDialog} dialogElement The A11y dialog element.
 */
export function setExpireDate( dialogElement ) {
	const iframe = dialogElement
		? dialogElement?.node?.querySelector(
				'.tec-tickets-seating__iframe-container iframe.tec-tickets-seating__iframe'
		  )
		: null;

	if ( ! iframe ) {
		return;
	}

	// If the session timeout is not set then use the default value of 15 minutes.
	const sessionTimeoutInSeconds = sessionTimeout ? Number( sessionTimeout ) : 15 * 60;

	iframe.src = iframe.src + '&expireDate=' + ( Date.now() + sessionTimeoutInSeconds * 1000 );
}

/**
 * Adds event listeners to the modal element once it's loaded.
 *
 * @since 5.16.0
 *
 * @return {void} Adds event listeners to the modal element once it's loaded.
 */
export function addModalEventListeners() {
	document
		.querySelector( '.tec-tickets-seating__modal .tec-tickets-seating__sidebar-control--cancel' )
		?.addEventListener( 'click', closeModal );
	document.querySelector( confirmSelector )?.addEventListener( 'click', proceedToCheckout );

	startTimer();

	const modal = window[ objectName ];

	if ( ! modal ) {
		return;
	}

	modal.on( 'hide', cancelReservations );
	modal.on( 'destroy', cancelReservations );
	registerUnloadEvent();
}

/**
 * Waits for the modal element to be present in the DOM.
 *
 * @return {Promise<Element>} A promise that resolves to the modal element.
 */
async function waitForModalElement() {
	return new Promise( ( resolve ) => {
		const check = () => {
			if ( window[ objectName ] ) {
				resolve( window[ objectName ] );
				return;
			}
			setTimeout( check, 50 );
		};

		check();
	} );
}

/**
 * The query argument checkout adds when it sends the buyer back because their seats were not held.
 *
 * Mirrors `Cart::SEATS_NOT_HELD_QUERY_ARG` in PHP.
 *
 * @since 5.31.1
 *
 * @type {string}
 */
const seatsNotHeldQueryArg = 'tec-tickets-seating-seats-not-held';

/**
 * Removes the query argument from the address bar so a reload does not show the notice again.
 *
 * @since 5.31.1
 *
 * @return {void} The address bar no longer carries the argument.
 */
export function stripSeatsNotHeldQueryArg() {
	const url = new URL( window.location.href );

	if ( ! url.searchParams.has( seatsNotHeldQueryArg ) ) {
		return;
	}

	url.searchParams.delete( seatsNotHeldQueryArg );
	window.history.replaceState( window.history.state, '', url.toString() );
}

/**
 * Removes the notice telling the buyer their seats were not held.
 *
 * @since 5.31.1
 *
 * @return {void} The notice is removed from the DOM.
 */
export function dismissSeatsNotHeldNotice() {
	document.querySelector( '.tec-tickets-seating__notice' )?.remove();
}

stripSeatsNotHeldQueryArg();

waitForModalElement().then( ( modalElement ) => {
	modalElement.on( 'show', () => {
		dismissSeatsNotHeldNotice();
		disableCheckout();
		bootstrapIframe( document );
		addModalEventListeners();
		setExpireDate( modalElement );
	} );
} );
