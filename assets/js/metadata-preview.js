/**
 * RankKernel shared social preview resolver.
 *
 * Pure in-memory resolution for the Classic and Block editors. This file
 * never touches the DOM, the network, storage or editor state: it accepts a
 * plain value object and the localized defaults and returns the effective
 * Open Graph image, Twitter image and Twitter card. It also resolves the
 * general description fallback, which the frontend treats as literal text.
 *
 * The chains mirror the frontend metadata engine:
 * - Open Graph: custom URL, matching attachment URL, current featured image,
 *   sitewide default image.
 * - Twitter: custom URL, matching attachment URL, resolved Open Graph image.
 * - Card: an explicit summary stays summary; every other stored value follows
 *   image availability.
 *
 * Attachment URLs are bound to the exact id they were localized for. A stale
 * URL is never reused after the id changes or is cleared.
 */
( function () {
	'use strict';

	function text( value ) {
		return String( value == null ? '' : value );
	}

	/**
	 * Whether a value is a usable image URL for the preview.
	 *
	 * Accepts absolute http(s), protocol relative and root relative URLs.
	 * Rejects other schemes, scheme-less strings and values containing
	 * whitespace. This mirrors the media picker guard; it is stricter than
	 * esc_url() for scheme-less values and non-http schemes.
	 *
	 * @param {*} value Candidate value.
	 * @return {string} Usable URL or an empty string.
	 */
	function usableImageUrl( value ) {
		if ( 'string' !== typeof value ) {
			return '';
		}

		var url = value.trim();

		if ( '' === url || /\s/.test( url ) ) {
			return '';
		}

		if ( /^https?:\/\//i.test( url ) ) {
			return url.replace( /^https?:\/\//i, '' ).length > 0 ? url : '';
		}

		if ( '/' === url.charAt( 0 ) ) {
			var minimum = '/' === url.charAt( 1 ) ? 3 : 2;

			return url.length >= minimum ? url : '';
		}

		return '';
	}

	/**
	 * Normalize a positive attachment id.
	 *
	 * @param {*} value Raw id.
	 * @return {number} Positive integer or 0.
	 */
	function positiveId( value ) {
		var id = parseInt( value, 10 );

		return isFinite( id ) && id > 0 ? id : 0;
	}

	/**
	 * Resolve a localized attachment URL only when its id matches.
	 *
	 * @param {number}           id       Current attachment id.
	 * @param {Object|undefined} localized Localized { id, url } pair.
	 * @return {string} Usable URL or an empty string.
	 */
	function matchingAttachmentUrl( id, localized ) {
		if ( ! id || ! localized || positiveId( localized.id ) !== id ) {
			return '';
		}

		return usableImageUrl( localized.url );
	}

	/**
	 * Resolve the current featured image URL without reusing a stale value.
	 *
	 * The current editor state may supply its own { id, url } pair. It is
	 * accepted only when its id matches the current featured id. Otherwise the
	 * localized featured pair is used only when its id also matches.
	 *
	 * @param {number}           id          Current featured id.
	 * @param {Object|undefined} localized   Localized featured { id, url }.
	 * @param {Object|undefined} current     Current editor featured { id, url }.
	 * @return {string} Usable URL or an empty string.
	 */
	function featuredUrl( id, localized, current ) {
		if ( ! id ) {
			return '';
		}

		if ( current && positiveId( current.id ) === id ) {
			var currentUrl = usableImageUrl( current.url );

			if ( '' !== currentUrl ) {
				return currentUrl;
			}
		}

		return matchingAttachmentUrl( id, localized );
	}

	/**
	 * Resolve the general description fallback for a social preview.
	 *
	 * The frontend treats a stored description override as literal text and
	 * only resolves tokens in the description template. The editor must do
	 * the same, or a token-bearing override would preview differently from
	 * the emitted metadata.
	 *
	 * @param {*}      generalDescription  Stored or unsaved general description.
	 * @param {string} fallbackDescription Server-resolved template description.
	 * @return {string} Effective description.
	 */
	function resolveSocialDescription( generalDescription, fallbackDescription ) {
		var value = text( generalDescription ).trim();

		return '' !== value ? value : text( fallbackDescription );
	}

	/**
	 * Resolve the effective social preview.
	 *
	 * @param {Object} values   Flat editor values.
	 * @param {Object} defaults Localized defaults.
	 * @return {{ogImage: string, twitterImage: string, card: string}} Preview.
	 */
	function resolveSocialPreview( values, defaults ) {
		values   = values && 'object' === typeof values ? values : {};
		defaults = defaults && 'object' === typeof defaults ? defaults : {};

		var featuredId = positiveId( values.featuredId );
		var ogId       = positiveId( values.ogImageId );
		var twId       = positiveId( values.twImageId );
		var siteDefault = usableImageUrl( defaults.siteDefaultImage );

		var ogImage = usableImageUrl( values.ogImage );

		if ( '' === ogImage ) {
			ogImage = matchingAttachmentUrl( ogId, defaults.ogAttachmentImage );
		}

		if ( '' === ogImage ) {
			ogImage = featuredUrl( featuredId, defaults.featuredImage, values.featuredImage );
		}

		if ( '' === ogImage ) {
			ogImage = siteDefault;
		}

		var twitterImage = usableImageUrl( values.twImage );

		if ( '' === twitterImage ) {
			twitterImage = matchingAttachmentUrl( twId, defaults.twitterAttachmentImage );
		}

		if ( '' === twitterImage ) {
			twitterImage = ogImage;
		}

		var storedCard = text( values.twCard );
		var card       = 'summary' === storedCard ? 'summary' : ( '' !== twitterImage ? 'summary_large_image' : 'summary' );

		return {
			ogImage: ogImage,
			twitterImage: twitterImage,
			card: card
		};
	}

	window.rankkernelMetaEditorPreview = window.rankkernelMetaEditorPreview || {};
	window.rankkernelMetaEditorPreview.resolveSocialPreview = resolveSocialPreview;
	window.rankkernelMetaEditorPreview.resolveSocialDescription = resolveSocialDescription;
} )();
