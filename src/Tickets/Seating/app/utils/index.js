/**
 * The HTML character references each special character is escaped to.
 *
 * @since 5.31.3
 *
 * @type {Object<string, string>}
 */
const htmlEscapes = {
	'&': '&amp;',
	'<': '&lt;',
	'>': '&gt;',
	'"': '&quot;',
	"'": '&#39;',
};

/**
 * Returns a link pulled from the scoped window object.
 *
 * @param {string} link The slug of the link to return.
 *
 * @return {string} The link URL, or an empty string if it does not exist.
 */
export function getLink( link ) {
	return window?.tec?.tickets?.seating?.utilsData?.links?.[ link ] || '';
}

/**
 * Returns a localized string pulled from the scoped window object.
 *
 * @param {string}      slug  The slug of the string to return.
 * @param {string|null} group Optional, the group of the string to return.
 *
 * @return {string} The localized string, or an empty string if it does not exist.
 */
export function getLocalizedString( slug, group ) {
	if ( group ) {
		return window?.tec?.tickets?.seating?.utilsData?.localizedStrings?.[ group ]?.[ slug ] || '';
	}
	return window?.tec?.tickets?.seating?.utilsData?.localizedStrings?.[ slug ] || '';
}

/**
 * Creates an HTMl Element from an HTML template and replaces the placeholders with the props.
 *
 * Resist the temptation to add complex logic to the template.
 * If you need something more elaborate, use React.
 *
 * The props are escaped for element text and quoted attribute values only; do not use a placeholder anywhere
 * else, such as an inline script or a style.
 *
 * @since 5.16.0
 * @since 5.31.3 The props are escaped before they replace the placeholders.
 * @deprecated 5.31.3 Build the element with DOM APIs, setting values through `textContent` and `dataset`.
 *
 * @param {string} htmlTemplate The HTML template to use. Properties placeholder have the form `{propertyName}`.
 * @param {Object} props        The props to replace in the template.
 *
 * @return {HTMLElement} The HTML Element.
 */
export function createHtmlComponentFromTemplateString( htmlTemplate, props ) {
	const html = htmlTemplate.replace( /{(\w*)}/g, function ( match, key ) {
		return escapeHtml( props?.[ key ] || '' );
	} );
	const template = document.createElement( 'template' );
	template.innerHTML = html.trim();
	return template.content.children[ 0 ];
}

/**
 * Creates an HTMl Element from a template and replaces the placeholders with the props.
 *
 * The function will replace each occurrence of `{key}` with the value of the `key` property in the props object.
 * If the key is not found, it will be replaced with an empty string.
 *
 * @since 5.16.0
 * @since 5.31.3 The props are escaped before they replace the placeholders.
 * @deprecated 5.31.3 Build the element with DOM APIs, setting values through `textContent` and `dataset`.
 *
 * @param {string} templateId The ID of the template to use.
 * @param {Object} props      The props to replace in the template.
 * @return {HTMLElement|null} The HTML Element, or `null` if the template is not found.
 */
export function createHtmlComponentFromTemplateElement( templateId, props ) {
	const template = document.getElementById( templateId );

	if ( ! template ) {
		return null;
	}

	return createHtmlComponentFromTemplateString( template.innerHTML, props );
}

/**
 * Calls a callback when the DOM is ready.
 *
 * @since 5.16.0
 *
 * @param {Function} domReadyCallback The callback to call when the DOM is ready.
 *
 * @return {void}
 */
export const onReady = ( domReadyCallback ) => {
	if ( document.readyState !== 'loading' ) {
		domReadyCallback();
	} else {
		document.addEventListener( 'DOMContentLoaded', domReadyCallback );
	}
};

/**
 * Redirects to a URL.
 *
 * @since 5.16.0
 *
 * @param {string}  url            The URL to relocate to.
 * @param {boolean} [newTab=false] Whether to open the URL in a new tab.
 *
 * @return {void}
 */
export function redirectTo( url, newTab = false ) {
	if ( newTab ) {
		window.open( url, '_blank', 'noopener,noreferrer' );
	} else {
		window.location.href = url;
	}
}

/**
 * The CSS colors a seat type can use: hex, `rgb()`/`rgba()`/`hsl()`/`hsla()` with numeric arguments, or a named
 * color.
 *
 * @since 5.31.3
 *
 * @type {RegExp[]}
 */
const cssColorPatterns = [
	/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i,
	/^(?:rgba?|hsla?)\(\s*[0-9.,%/\s]+\)$/i,
	/^[a-z]+$/i,
];

/**
 * Checks a color against an allow-list, so it can be assigned to a style property without carrying other
 * declarations.
 *
 * @since 5.31.3
 *
 * @param {*} value The value to check.
 *
 * @return {boolean} True if the value is an allowed CSS color.
 */
export function isCssColor( value ) {
	return typeof value === 'string' && cssColorPatterns.some( ( pattern ) => pattern.test( value ) );
}

/**
 * Decodes the HTML entities of a string that the server localized for display, e.g. a currency symbol sent as `&#36;`.
 * Parsed with `DOMParser` so the markup stays inert; only the text is kept.
 *
 * @since 5.31.3
 *
 * @param {*} value The string to decode.
 *
 * @return {string} The decoded text.
 */
export function decodeEntities( value ) {
	return new DOMParser().parseFromString( String( value ?? '' ), 'text/html' ).documentElement.textContent;
}

/**
 * Escapes a value for use in HTML text or in a quoted HTML attribute.
 *
 * @since 5.31.3
 *
 * @param {*} value The value to escape.
 *
 * @return {string} The escaped value.
 */
function escapeHtml( value ) {
	return String( value ).replace( /[&<>"']/g, ( character ) => htmlEscapes[ character ] );
}
