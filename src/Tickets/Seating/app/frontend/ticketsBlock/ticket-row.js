import { decodeEntities, isCssColor } from '../../utils';

/**
 * @typedef {Object} TicketRowProps
 * @property {string} seatTypeId     The seat type ID.
 * @property {string} ticketId       The ticket ID.
 * @property {number} price          The price of the ticket in the provider currency.
 * @property {string} color          The color of the seat type, valid CSS color, e.g. "#d02697".
 * @property {string} ticketName     The name of the ticket, e.g. "VIP".
 * @property {string} seatLabel      The label of the seat, e.g. "C7".
 * @property {string} formattedPrice The formatted price of the ticket, e.g. "$40.00".
 */

/**
 * Creates a div with a class, setting its text through `textContent`.
 *
 * @since 5.31.3
 *
 * @param {string}      className The CSS class.
 * @param {string|null} text      The text, or null for an empty element.
 *
 * @return {HTMLElement} The element.
 */
function createDiv( className, text = null ) {
	const element = document.createElement( 'div' );
	element.className = className;

	if ( text !== null ) {
		element.textContent = text;
	}

	return element;
}

/**
 * Create a Ticket Row component for the Seat Selection modal ticket block.
 *
 * @since 5.16.0
 * @since 5.31.3 Builds the row through DOM APIs and applies the seat color only when it is a CSS color.
 *
 * @param {TicketRowProps} props The props for the Ticket Row component.
 *
 * @return {HTMLElement} The HTML element for the Ticket Row component.
 */
export function TicketRow( props ) {
	const row = createDiv( 'tec-tickets-seating__ticket-row' );
	row.dataset.seatTypeId = String( props.seatTypeId ?? '' );
	row.dataset.ticketId = String( props.ticketId ?? '' );
	row.dataset.price = String( props.price ?? '' );
	row.dataset.seatLabel = String( props.seatLabel ?? '' );

	const seatColor = createDiv( 'tec-tickets-seating__seat-color' );
	if ( isCssColor( props.color ) ) {
		seatColor.style.backgroundColor = props.color;
	}

	const label = createDiv( 'tec-tickets-seating__label' );
	label.append(
		createDiv( 'tec-tickets-seating__ticket-name', decodeEntities( props.ticketName ) ),
		createDiv( 'tec-tickets-seating__seat-label', String( props.seatLabel ?? '' ) )
	);

	row.append(
		seatColor,
		label,
		createDiv( 'tec-tickets-seating__ticket-price', decodeEntities( props.formattedPrice ) )
	);

	return row;
}
