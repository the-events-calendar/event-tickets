import { createHtmlComponentFromTemplateString, redirectTo } from '../../utils';

/**
 * The redirect button's data-js selector.
 *
 * @since 5.31.3
 *
 * @type {string}
 */
const redirectButtonSelector = '[data-js="tec-tickets-seating-interrupt-redirect"]';

/**
 * @typedef {Object} InterruptDialogComponentProps
 * @property {string} dataJs      The data-js attribute to use for the dialog content.
 * @property {string} title       The title of the modal, as plain text.
 * @property {string} content     The content of the modal, as plain text.
 * @property {string} buttonLabel The label of the redirect button, as plain text.
 * @property {string} redirectUrl The URL to redirect the user to when the timer expires.
 */

/**
 * Builds and returns the interrupt dialog component.
 *
 * @since 5.16.0
 * @since 5.31.3 The redirect button no longer uses an inline handler and only redirects to the same origin.
 *
 * @param {InterruptDialogComponentProps} props The props to use to build the component.
 *
 * @return {HTMLElement|null} The interrupt dialog component, or `null` if the
 *                             template counld not be found or the element could not be created.
 */
export function InterruptDialogComponent( props ) {
	return createHtmlComponentFromTemplateString(
		`<script
		id="tec-tickets-seating-interrupt-dialog-template"
		type="text/template"
		data-js="{dataJs}"
	>
		<div class="tribe-tickets-seating__interrupt-dialog" role="dialog">
			<div class="tribe-tickets-seating__interrupt-header">
				<div class="dashicons dashicons-clock"></div>
				<div class="tribe-tickets-seating__interrupt-title">{title}</div>
			</div>
			<div class="tribe-dialog__content tribe-modal__content tribe-tickets-seating__interrupt-content">{content}</div>
			<div class="tribe-tickets-seating__interrupt-footer">
				<button
					type="button"
					data-js="tec-tickets-seating-interrupt-redirect"
					data-redirect-url="{redirectUrl}"
					class="tribe-common-c-btn tribe-common-c-btn--small"
				>
					{buttonLabel}
				</button>
		</div>
	</script>`,
		{
			...props,
			redirectUrl: getSafeRedirectUrl( props?.redirectUrl ),
		}
	);
}

/**
 * Redirects the user when the interrupt dialog's redirect button is clicked.
 *
 * The dialog library renders a copy of the template's markup, so the listener is delegated, not bound to the
 * button the component built.
 *
 * @since 5.31.3
 *
 * @param {MouseEvent} event The click event.
 *
 * @return {void}
 */
export function onInterruptRedirectClick( event ) {
	const button = event.target?.closest?.( redirectButtonSelector );

	if ( ! button ) {
		return;
	}

	redirectTo( getSafeRedirectUrl( button.dataset.redirectUrl ) );
}

/**
 * Returns the URL the user can be redirected to: the given one when it is a same-origin HTTP(S) URL, else the
 * current page. The fragment is dropped either way.
 *
 * @since 5.31.3
 *
 * @param {string} url The URL to check.
 *
 * @return {string} The URL to redirect to.
 */
function getSafeRedirectUrl( url ) {
	const currentUrl = new URL( window.location.href );
	let redirectUrl = currentUrl;

	try {
		const candidate = new URL( url, currentUrl );

		if ( [ 'http:', 'https:' ].includes( candidate.protocol ) && candidate.origin === currentUrl.origin ) {
			redirectUrl = candidate;
		}
	} catch ( error ) {
		/* Keep the current page. */
	}

	redirectUrl.hash = '';

	return redirectUrl.toString();
}
