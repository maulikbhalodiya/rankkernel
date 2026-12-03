/**
 * RankKernel metadata editor (Classic Editor metabox behaviour).
 *
 * Plain script, no build step. No network requests, no REST calls from this
 * path. All preview work is local and debounced. Token values are never
 * invented here: templates arrive resolved from the server and the token
 * picker only lists keys present in tokenLabels.
 */
( function () {
	'use strict';

	// Guarded wp.i18n lookup, mirroring metadata-sidebar.js. This screen has
	// no early return on a missing wp object, so the window.wp check comes
	// first: without it a missing handle would throw before init and break
	// the classic metabox. Falling back to the raw literal keeps the text
	// visible when translations are unavailable.
	var __ = window.wp && window.wp.i18n && window.wp.i18n.__ ? window.wp.i18n.__ : function ( text ) { return text; };

	var cfg = window.rankkernelMetaEditor || {};
	var templates = cfg.templates || {};
	var tokenLabels = cfg.tokenLabels || {};
	var limits = cfg.limits || {};
	var defaults = cfg.defaults || {};
	var strings = cfg.strings || {};
	var previewApi = window.rankkernelMetaEditorPreview || {};
	var TITLE_LIMIT = parseInt( limits.title, 10 ) || 60;
	var DESC_LIMIT = parseInt( limits.description, 10 ) || 160;
	var MEASURE_FONT = '16px Arial, sans-serif';
	var DEBOUNCE_MS = 150;

	var FIELD_NAMES = {
		title: 'rankkernel_meta_title',
		description: 'rankkernel_meta_description',
		canonical: 'rankkernel_meta_canonical',
		robotsIndex: 'rankkernel_meta_robots[noindex]',
		robotsNofollow: 'rankkernel_meta_robots[nofollow]',
		robotsNoarchive: 'rankkernel_meta_robots[noarchive]',
		robotsNosnippet: 'rankkernel_meta_robots[nosnippet]',
		robotsNoimageindex: 'rankkernel_meta_robots[noimageindex]',
		robotsMaxSnippet: 'rankkernel_meta_robots[max_snippet]',
		robotsMaxImage: 'rankkernel_meta_robots[max_image_preview]',
		robotsMaxVideo: 'rankkernel_meta_robots[max_video_preview]',
		ogTitle: 'rankkernel_meta_og[title]',
		ogDescription: 'rankkernel_meta_og[description]',
		ogImage: 'rankkernel_meta_og[image]',
		ogImageId: 'rankkernel_meta_og[image_id]',
		twCard: 'rankkernel_meta_twitter[card]',
		twTitle: 'rankkernel_meta_twitter[title]',
		twDescription: 'rankkernel_meta_twitter[description]',
		twImage: 'rankkernel_meta_twitter[image]',
		twImageId: 'rankkernel_meta_twitter[image_id]'
	};

	var TOKEN_TARGETS = [ 'title', 'description', 'ogTitle', 'ogDescription', 'twTitle', 'twDescription' ];

	function $( root, selector ) {
		return root.querySelector( selector );
	}

	function $all( root, selector ) {
		return Array.prototype.slice.call( root.querySelectorAll( selector ) );
	}

	/**
	 * Id lookup scoped to the editor root. The PHP view owns the stable ids,
	 * so binding through them keeps this working when class names change.
	 * Returns null when the node is missing or lives outside the root.
	 */
	function byId( root, id ) {
		var node = document.getElementById( id );
		return node && root.contains( node ) ? node : null;
	}

	function str( key, fallback ) {
		return 'string' === typeof strings[ key ] && '' !== strings[ key ] ? strings[ key ] : fallback;
	}

	function debounce( fn, wait ) {
		var timer = null;
		return function () {
			var args = arguments;
			var self = this;
			if ( timer ) {
				clearTimeout( timer );
			}
			timer = setTimeout( function () {
				timer = null;
				fn.apply( self, args );
			}, wait );
		};
	}

	function esc( value ) {
		return String( value == null ? '' : value )
			.replace( /&/g, '&amp;' )
			.replace( /</g, '&lt;' )
			.replace( />/g, '&gt;' )
			.replace( /"/g, '&quot;' );
	}

	/**
	 * Field lookup by name attribute, with id fallback. The PHP view names
	 * every input rankkernel_meta[...] so name binding keeps this working
	 * even when ids change. Pass an id when the PHP view provides a stable
	 * one and it will be preferred.
	 */
	function field( root, name, id ) {
		var found = id ? document.getElementById( id ) : null;
		if ( found && root.contains( found ) ) {
			return found;
		}
		return $( root, '[name="' + name + '"]' );
	}

	function fieldValue( root, name, id ) {
		var input = field( root, name, id );
		if ( ! input ) {
			return '';
		}
		if ( 'checkbox' === input.type ) {
			return input.checked ? input.value || '1' : '';
		}
		return input.value || '';
	}

	var tokenValues = cfg.tokens || null;

	/**
	 * Resolve every %%token%% through the server provided token map.
	 * Unknown tokens render as an empty string, never as raw text. When
	 * the map itself is absent every token is stripped, so a preview can
	 * never show a literal %%token%% string.
	 */
	function resolveTokens( text ) {
		var str = String( text == null ? '' : text );
		if ( str.indexOf( '%%' ) < 0 ) {
			return str;
		}
		if ( ! tokenValues || 'object' !== typeof tokenValues ) {
			return str.replace( /%%[A-Za-z_]+%%/g, '' );
		}
		return str.replace( /%%([A-Za-z_]+)%%/g, function ( match, name ) {
			var value = tokenValues[ name ];
			return value == null ? '' : String( value );
		} );
	}

	function effectiveValue( raw, templateKey ) {
		var value = String( raw == null ? '' : raw ).trim();
		if ( '' !== value ) {
			return { text: resolveTokens( String( raw ) ), inherited: false };
		}
		// Without a token map the raw template cannot be trusted: it may
		// hold unresolved tokens, so render empty rather than raw text.
		if ( ! tokenValues || 'object' !== typeof tokenValues ) {
			return { text: '', inherited: true };
		}
		return { text: resolveTokens( String( templates[ templateKey ] || '' ) ), inherited: true };
	}

	var measureCanvas = null;

	function measureWidth( text ) {
		try {
			if ( ! measureCanvas ) {
				measureCanvas = document.createElement( 'canvas' );
			}
			var ctx = measureCanvas.getContext( '2d' );
			if ( ! ctx ) {
				return -1;
			}
			ctx.font = MEASURE_FONT;
			return Math.round( ctx.measureText( String( text || '' ) ).width );
		} catch ( e ) {
			return -1;
		}
	}

	function counterStatus( length, limit ) {
		if ( length <= limit ) {
			return 'ok';
		}
		if ( length <= limit + 20 ) {
			return 'warn';
		}
		return 'over';
	}

	function statusWord( status ) {
		if ( 'warn' === status ) {
			return str( 'longLabel', __( 'Long', 'rankkernel' ) );
		}
		if ( 'over' === status ) {
			return str( 'tooLongLabel', __( 'Too long', 'rankkernel' ) );
		}
		return str( 'okLabel', __( 'OK', 'rankkernel' ) );
	}

	function shortUrl( permalink ) {
		var url = String( permalink || '' );
		url = url.replace( /^https?:\/\//, '' ).replace( /\/$/, '' );
		return url;
	}

	function insertAtCaret( input, text ) {
		if ( ! input || 'string' !== typeof text || '' === text ) {
			return;
		}
		if ( input.disabled || input.readOnly ) {
			return;
		}
		var start = typeof input.selectionStart === 'number' ? input.selectionStart : input.value.length;
		var end = typeof input.selectionEnd === 'number' ? input.selectionEnd : input.value.length;
		var before = input.value.slice( 0, start );
		var after = input.value.slice( end );
		input.value = before + text + after;
		var caret = start + text.length;
		try {
			input.focus();
			input.setSelectionRange( caret, caret );
		} catch ( e ) {
			input.focus();
		}
		var event;
		try {
			event = new Event( 'input', { bubbles: true } );
		} catch ( err ) {
			event = document.createEvent( 'Event' );
			event.initEvent( 'input', true, true );
		}
		input.dispatchEvent( event );
	}

	function initTabs( root ) {
		var tablist = $( root, '[role="tablist"]' );
		if ( ! tablist ) {
			return;
		}
		var tabs = $all( tablist, '[role="tab"]' );
		if ( ! tabs.length ) {
			return;
		}

		function panels() {
			return $all( root, '[role="tabpanel"]' );
		}

		function activate( tab, focus ) {
			tabs.forEach( function ( other ) {
				var selected = other === tab;
				other.setAttribute( 'aria-selected', selected ? 'true' : 'false' );
				other.classList.toggle( 'is-active', selected );
				other.tabIndex = selected ? 0 : -1;
			} );
			panels().forEach( function ( panel ) {
				var match = tab.getAttribute( 'aria-controls' ) === panel.id ||
					tab.getAttribute( 'data-rk-tab' ) === panel.getAttribute( 'data-rk-panel' );
				if ( match ) {
					panel.removeAttribute( 'hidden' );
				} else {
					panel.setAttribute( 'hidden', '' );
				}
			} );
			if ( focus ) {
				tab.focus();
			}
		}

		function focusAt( index ) {
			var next = tabs[ ( index + tabs.length ) % tabs.length ];
			activate( next, true );
		}

		tabs.forEach( function ( tab, index ) {
			tab.addEventListener( 'click', function () {
				activate( tab, false );
			} );
			tab.addEventListener( 'keydown', function ( event ) {
				if ( 'ArrowRight' === event.key || 'ArrowDown' === event.key ) {
					event.preventDefault();
					focusAt( index + 1 );
				} else if ( 'ArrowLeft' === event.key || 'ArrowUp' === event.key ) {
					event.preventDefault();
					focusAt( index - 1 );
				} else if ( 'Home' === event.key ) {
					event.preventDefault();
					focusAt( 0 );
				} else if ( 'End' === event.key ) {
					event.preventDefault();
					focusAt( tabs.length - 1 );
				} else if ( 'Enter' === event.key || ' ' === event.key ) {
					event.preventDefault();
					activate( tab, false );
				}
			} );
		} );

		var selected = tabs.filter( function ( tab ) {
			return 'true' === tab.getAttribute( 'aria-selected' );
		} )[ 0 ] || tabs[ 0 ];
		activate( selected, false );
	}

	function buildTokenPicker( root, getTarget ) {
		var lists = $all( root, '[data-rankkernel-tokens]' );
		if ( ! lists.length ) {
			return;
		}
		var tokens = Object.keys( tokenLabels );
		lists.forEach( function ( list ) {
			list.innerHTML = '';
			if ( ! tokens.length ) {
				var empty = document.createElement( 'p' );
				empty.className = 'description';
				empty.textContent = str( 'noTokens', __( 'No tokens available for this post type.', 'rankkernel' ) );
				list.appendChild( empty );
				return;
			}
			tokens.forEach( function ( token ) {
				var button = document.createElement( 'button' );
				button.type = 'button';
				button.className = 'button button-small';
				button.setAttribute( 'data-rk-token', token );
				button.textContent = tokenLabels[ token ] || token;
				button.title = token;
				button.setAttribute( 'aria-label', str( 'tokenInsert', __( 'Insert token', 'rankkernel' ) ) + ' ' + token + ' (' + ( tokenLabels[ token ] || token ) + ')' );
				button.addEventListener( 'click', function () {
					var target = getTarget();
					if ( target ) {
						insertAtCaret( target, token );
					}
				} );
				list.appendChild( button );
			} );
		} );
	}

	function updateCounter( root, key, text, limit ) {
		var node = $( root, '[data-rk-count-for="' + key + '"]' );
		if ( node ) {
			var chars = String( text || '' ).length;
			var px = measureWidth( text );
			var status = counterStatus( chars, limit );
			var pxLabel = px >= 0 ? String( px ) + 'px' : str( 'charsOnly', __( 'chars only', 'rankkernel' ) );
			node.textContent = chars + ' / ' + limit + ' ' + str( 'charsLabel', __( 'chars', 'rankkernel' ) ) + ', ' + pxLabel + ', ' + statusWord( status );
			node.setAttribute( 'data-rk-state', status );
			node.classList.remove( 'rk-is-ok', 'rk-is-warn', 'rk-is-over' );
			node.classList.add( 'ok' === status ? 'rk-is-ok' : ( 'warn' === status ? 'rk-is-warn' : 'rk-is-over' ) );
		}
		var bar = $( root, '[data-rk-bar-for="' + key + '"]' );
		if ( bar ) {
			var width = 0;
			if ( limit > 0 ) {
				width = Math.min( 100, Math.round( String( text || '' ).length / limit * 100 ) );
			}
			var fill = bar.querySelector( 'span' );
			if ( fill ) {
				fill.style.width = String( width ) + '%';
			}
			var barStatus = counterStatus( String( text || '' ).length, limit );
			bar.setAttribute( 'data-rk-state', barStatus );
		}
		var statusNode = $( root, '[data-rk-status-for="' + key + '"]' );
		if ( statusNode ) {
			var pillStatus = counterStatus( String( text || '' ).length, limit );
			statusNode.textContent = statusWord( pillStatus );
			statusNode.setAttribute( 'data-rk-state', pillStatus );
		}
	}

	function updateInheritedBadge( root, key, inherited ) {
		var badge = $( root, '[data-rankkernel-inherited-' + key + ']' );
		if ( badge ) {
			badge.textContent = inherited
				? str( 'inherited', __( 'Inherited from the template', 'rankkernel' ) )
				: str( 'customOverride', __( 'Custom override active', 'rankkernel' ) );
			badge.setAttribute( 'data-rk-state', inherited ? 'inherited' : 'custom' );
			badge.classList.toggle( 'rk-is-inherited', inherited );
			badge.classList.toggle( 'rk-is-custom', ! inherited );
		}
		// Disabled checkboxes are not submitted, which matches the inherited
		// state, so disabling the reset here never loses a stored override.
		var reset = $( root, '[data-rk-reset="' + key + '"]' );
		if ( reset ) {
			if ( 'INPUT' === reset.tagName && 'checkbox' === reset.type ) {
				reset.checked = false;
				reset.disabled = inherited;
			} else {
				reset.disabled = inherited;
			}
			reset.classList.toggle( 'is-disabled', inherited );
			var resetRow = reset.closest ? reset.closest( '.rk-classic-reset' ) : null;
			if ( resetRow ) {
				resetRow.classList.toggle( 'is-disabled', inherited );
			}
		}
	}

	function updateSerp( root, values ) {
		var box = $( root, '[data-rankkernel-preview]' );
		if ( ! box ) {
			return;
		}
		var titleNode = byId( root, 'rankkernel-meta-preview-title' );
		var urlNode = byId( root, 'rankkernel-meta-preview-url' );
		var descNode = byId( root, 'rankkernel-meta-preview-description' );
		var siteNode = byId( root, 'rankkernel-meta-preview-site' );
		var title = effectiveValue( values.title, 'title' );
		var desc = effectiveValue( values.description, 'description' );
		if ( titleNode ) {
			titleNode.textContent = title.text || str( 'untitledLabel', __( 'Untitled', 'rankkernel' ) );
		}
		if ( urlNode ) {
			urlNode.textContent = shortUrl( cfg.permalink || cfg.homeUrl || '' );
		}
		if ( descNode ) {
			descNode.textContent = desc.text || '';
		}
		if ( siteNode ) {
			siteNode.textContent = cfg.siteName || cfg.siteUrl || '';
		}
	}

	function socialTitle( values ) {
		if ( String( values.twTitle ).trim() !== '' ) {
			return String( values.twTitle );
		}
		if ( String( values.ogTitle ).trim() !== '' ) {
			return String( values.ogTitle );
		}
		return effectiveValue( values.title, 'title' ).text;
	}

	function socialDescription( values ) {
		if ( String( values.twDescription ).trim() !== '' ) {
			return String( values.twDescription );
		}
		if ( String( values.ogDescription ).trim() !== '' ) {
			return String( values.ogDescription );
		}
		if ( 'function' === typeof previewApi.resolveSocialDescription ) {
			return previewApi.resolveSocialDescription( values.description, String( templates.description || '' ) );
		}
		return effectiveValue( values.description, 'description' ).text;
	}

	/**
	 * Resolve the effective Twitter/X card through the shared resolver.
	 *
	 * Returns null when the shared asset is unavailable so the server-rendered
	 * preview stays intact instead of being replaced by a divergent copy.
	 */
	function socialPreview( values ) {
		if ( 'function' !== typeof previewApi.resolveSocialPreview ) {
			return null;
		}
		return previewApi.resolveSocialPreview( values, defaults );
	}

	function updateSocial( root, values ) {
		var box = $( root, '[data-rk-social]' );
		if ( ! box ) {
			return;
		}
		var preview = socialPreview( values );
		if ( ! preview ) {
			return;
		}
		var title = socialTitle( values );
		var desc = socialDescription( values );
		var image = preview.twitterImage;
		var card = preview.card;
		var titleNode = $( box, '[data-rk-social-title]' );
		var descNode = $( box, '[data-rk-social-desc]' );
		var siteNode = $( box, '[data-rk-social-site]' );
		var imgNode = $( box, '[data-rk-social-image]' );
		var cardNode = $( box, '[data-rk-social-card]' );
		if ( titleNode ) {
			titleNode.textContent = title || str( 'untitledLabel', __( 'Untitled', 'rankkernel' ) );
		}
		if ( descNode ) {
			descNode.textContent = desc || '';
		}
		if ( siteNode ) {
			siteNode.textContent = cfg.siteName || cfg.siteUrl || '';
		}
		if ( imgNode ) {
			if ( image ) {
				imgNode.setAttribute( 'src', image );
				imgNode.removeAttribute( 'hidden' );
			} else {
				imgNode.setAttribute( 'src', '' );
				imgNode.setAttribute( 'hidden', '' );
			}
			imgNode.setAttribute( 'alt', '' );
		}
		if ( cardNode ) {
			cardNode.textContent = 'summary' === card
				? str( 'smallCardLabel', __( 'Small image card', 'rankkernel' ) )
				: str( 'largeCardLabel', __( 'Large image card', 'rankkernel' ) );
		}
		box.setAttribute( 'data-rk-card', 'summary' === card ? 'summary' : 'summary_large_image' );
	}

	function updateThumbs( root, values ) {
		var rows = $all( root, '[data-rk-image-row]' );
		rows.forEach( function ( row ) {
			var kind = row.getAttribute( 'data-rk-image-row' );
			var isOg = 'twitter' !== kind;
			var url = isOg ? values.ogImage : values.twImage;
			var thumb = $( row, 'img' );
			var remove = $( row, '[data-rankkernel-remove-image]' );
			var select = $( row, '[data-rankkernel-select-image]' );
			var hasImage = String( url ).trim() !== '';
			if ( thumb ) {
				if ( hasImage ) {
					thumb.setAttribute( 'src', String( url ).trim() );
					thumb.removeAttribute( 'hidden' );
				} else {
					thumb.setAttribute( 'src', '' );
					thumb.setAttribute( 'hidden', '' );
				}
				thumb.setAttribute( 'alt', '' );
			}
			if ( remove ) {
				if ( hasImage ) {
					remove.removeAttribute( 'hidden' );
				} else {
					remove.setAttribute( 'hidden', '' );
				}
			}
			if ( select ) {
				select.textContent = hasImage
					? str( 'changeImage', __( 'Change image', 'rankkernel' ) )
					: str( 'selectImage', __( 'Select image', 'rankkernel' ) );
			}
		} );
	}

	function isCanonicalValid( raw ) {
		var value = String( raw == null ? '' : raw ).trim();
		if ( '' === value ) {
			return true;
		}
		try {
			var parsed = new URL( value );
			return 'http:' === parsed.protocol || 'https:' === parsed.protocol;
		} catch ( e ) {
			return false;
		}
	}

	function updateCanonical( root, values ) {
		var input = field( root, FIELD_NAMES.canonical, 'rankkernel-meta-canonical' );
		var badge = $( root, '[data-rk-canonical-state]' );
		var error = $( root, '[data-rk-canonical-error]' );
		var valid = isCanonicalValid( values.canonical );
		var custom = String( values.canonical ).trim() !== '';
		if ( badge ) {
			badge.textContent = custom
				? str( 'customLabel', __( 'Custom', 'rankkernel' ) )
				: str( 'defaultLabel', __( 'Default', 'rankkernel' ) );
			badge.setAttribute( 'data-rk-state', valid ? ( custom ? 'custom' : 'default' ) : 'invalid' );
		}
		if ( error ) {
			if ( valid ) {
				error.setAttribute( 'hidden', '' );
				error.textContent = '';
			} else {
				error.textContent = str( 'canonicalError', __( 'Enter a full URL starting with http:// or https://. Invalid input is ignored on save.', 'rankkernel' ) );
				error.removeAttribute( 'hidden' );
			}
		}
		if ( input ) {
			if ( valid ) {
				input.removeAttribute( 'aria-invalid' );
			} else {
				input.setAttribute( 'aria-invalid', 'true' );
			}
		}
	}

	function updateSchemaStatus( root ) {
		var node = $( root, '[data-rk-schema-status]' );
		if ( ! node ) {
			return;
		}
		var select = byId( root, 'rankkernel-meta-schema-type' );
		var disabled = byId( root, 'rankkernel-meta-schema-disabled' );
		if ( disabled && disabled.checked ) {
			node.textContent = str( 'schemaDisabled', __( 'Disabled for this post. No structured data prints.', 'rankkernel' ) );
			return;
		}
		var current = select ? String( select.value || '' ) : '';
		if ( '' !== current ) {
			var label = current;
			if ( select && select.selectedIndex >= 0 && select.options[ select.selectedIndex ] ) {
				label = select.options[ select.selectedIndex ].text || current;
			}
			node.textContent = str( 'schemaCustomPrefix', __( 'Custom type: ', 'rankkernel' ) ) + label + '.';
			return;
		}
		node.textContent = str( 'schemaStatusPrefix', __( 'Status: ', 'rankkernel' ) ) + String( node.getAttribute( 'data-rk-schema-auto' ) || '' ) + '.';
	}

	function filterSchemaRows( root ) {
		var select = byId( root, 'rankkernel-meta-schema-type' );
		var current = select ? String( select.value || '' ) : '';
		$all( root, '[data-rankkernel-field-types]' ).forEach( function ( row ) {
			var allowed = String( row.getAttribute( 'data-rankkernel-field-types' ) || '' ).split( ',' );
			var show = allowed.indexOf( '*' ) !== -1 || ( '' !== current && allowed.indexOf( current ) !== -1 );
			if ( show ) {
				row.removeAttribute( 'hidden' );
			} else {
				row.setAttribute( 'hidden', '' );
			}
		} );
	}

	/**
	 * Current featured image id from the existing editor integration.
	 *
	 * The hidden metabox input reflects the server-confirmed id and is read
	 * first, so a failed media request cannot leave the preview ahead of the
	 * saved state. wp.media settings are the fallback. No AJAX or REST
	 * request is made.
	 */
	function currentFeaturedId() {
		var id = 0;
		var input = document.getElementById( '_thumbnail_id' );

		if ( input ) {
			id = parseInt( input.value, 10 ) || 0;
		} else if ( window.wp && window.wp.media && window.wp.media.view && window.wp.media.view.settings && window.wp.media.view.settings.post ) {
			id = parseInt( window.wp.media.view.settings.post.featuredImageId, 10 ) || 0;
		}

		return id > 0 ? id : 0;
	}

	/**
	 * Current featured image identity and locally available URL.
	 *
	 * A localized URL is used only for the exact id it was built for. A
	 * replaced image may expose a URL through the existing media model or the
	 * featured image metabox; otherwise the URL stays empty so the resolver
	 * falls through instead of showing the previous image.
	 */
	function currentFeaturedImage( id ) {
		if ( id <= 0 ) {
			return { id: 0, url: '' };
		}

		if ( defaults.featuredImage && parseInt( defaults.featuredImage.id, 10 ) === id ) {
			return { id: id, url: String( defaults.featuredImage.url || '' ) };
		}

		var url = '';

		if ( window.wp && window.wp.media && 'function' === typeof window.wp.media.attachment ) {
			try {
				var model = window.wp.media.attachment( id );
				var json = model && 'function' === typeof model.toJSON ? model.toJSON() : null;
				var sizes = json && json.sizes ? json.sizes : null;
				url = ( sizes && sizes.large && sizes.large.url ) || ( json && json.url ) || '';
			} catch ( error ) {
				url = '';
			}
		}

		if ( '' === url ) {
			var box = document.getElementById( 'postimagediv' );
			var image = box ? box.querySelector( 'img' ) : null;
			url = image ? String( image.getAttribute( 'src' ) || '' ) : '';
		}

		return { id: id, url: url };
	}

	function readValues( root ) {
		var featuredId = currentFeaturedId();

		return {
			title: fieldValue( root, FIELD_NAMES.title, 'rankkernel-meta-title' ),
			description: fieldValue( root, FIELD_NAMES.description, 'rankkernel-meta-description' ),
			canonical: fieldValue( root, FIELD_NAMES.canonical, 'rankkernel-meta-canonical' ),
			ogTitle: fieldValue( root, FIELD_NAMES.ogTitle, 'rankkernel-meta-og-title' ),
			ogDescription: fieldValue( root, FIELD_NAMES.ogDescription, 'rankkernel-meta-og-description' ),
			ogImage: fieldValue( root, FIELD_NAMES.ogImage, 'rankkernel-meta-og-image' ),
			ogImageId: parseInt( fieldValue( root, FIELD_NAMES.ogImageId, 'rankkernel-meta-og-image-id' ), 10 ) || 0,
			twTitle: fieldValue( root, FIELD_NAMES.twTitle, 'rankkernel-meta-twitter-title' ),
			twDescription: fieldValue( root, FIELD_NAMES.twDescription, 'rankkernel-meta-twitter-description' ),
			twImage: fieldValue( root, FIELD_NAMES.twImage, 'rankkernel-meta-twitter-image' ),
			twImageId: parseInt( fieldValue( root, FIELD_NAMES.twImageId, 'rankkernel-meta-twitter-image-id' ), 10 ) || 0,
			twCard: fieldValue( root, FIELD_NAMES.twCard, 'rankkernel-meta-twitter-card' ),
			featuredId: featuredId,
			featuredImage: currentFeaturedImage( featuredId )
		};
	}

	function updateNoindexNotice( root ) {
		var box = $( root, '[data-rankkernel-preview]' );
		if ( ! box ) {
			return;
		}
		var radio = byId( root, 'rankkernel-meta-robots-noindex' );
		var hidden = Boolean( radio && radio.checked );
		var note = box.querySelector( '.rk-classic-noindex' );
		if ( ! hidden ) {
			if ( note && note.parentNode ) {
				note.parentNode.removeChild( note );
			}
			return;
		}
		if ( ! note ) {
			note = document.createElement( 'p' );
			note.className = 'rk-classic-noindex';
			note.setAttribute( 'role', 'status' );
			var desc = byId( root, 'rankkernel-meta-preview-description' );
			if ( desc && desc.parentNode ) {
				desc.parentNode.insertBefore( note, desc.nextSibling );
			} else {
				box.appendChild( note );
			}
		}
		note.textContent = str( 'noindexNotice', __( 'Noindex is on: this post is hidden from search results.', 'rankkernel' ) );
	}

	function refresh( root ) {
		var values = readValues( root );
		var title = effectiveValue( values.title, 'title' );
		var desc = effectiveValue( values.description, 'description' );
		updateCounter( root, 'title', title.text, TITLE_LIMIT );
		updateCounter( root, 'description', desc.text, DESC_LIMIT );
		updateInheritedBadge( root, 'title', title.inherited );
		updateInheritedBadge( root, 'description', desc.inherited );
		updateFieldResets( root, values );
		updateSerp( root, values );
		updateSocial( root, values );
		updateThumbs( root, values );
		updateCanonical( root, values );
		updateSchemaStatus( root );
		updateNoindexNotice( root );
	}

	function updateFieldResets( root, values ) {
		var states = {
			ogTitle: values.ogTitle,
			ogDescription: values.ogDescription,
			twTitle: values.twTitle,
			twDescription: values.twDescription,
			ogImage: values.ogImage,
			twImage: values.twImage
		};
		Object.keys( states ).forEach( function ( key ) {
			var reset = $( root, '[data-rk-reset="' + key + '"]' );
			if ( ! reset ) {
				return;
			}
			var empty = '' === String( states[ key ] == null ? '' : states[ key ] ).trim();
			reset.disabled = empty;
			reset.classList.toggle( 'is-disabled', empty );
		} );
	}

	function initResets( root, schedule ) {
		$all( root, '[data-rk-reset]' ).forEach( function ( button ) {
			var key = button.getAttribute( 'data-rk-reset' );
			var map = {
				title: [ FIELD_NAMES.title, 'rankkernel-meta-title' ],
				description: [ FIELD_NAMES.description, 'rankkernel-meta-description' ],
				ogTitle: [ FIELD_NAMES.ogTitle, 'rankkernel-meta-og-title' ],
				ogDescription: [ FIELD_NAMES.ogDescription, 'rankkernel-meta-og-description' ],
				twTitle: [ FIELD_NAMES.twTitle, 'rankkernel-meta-twitter-title' ],
				twDescription: [ FIELD_NAMES.twDescription, 'rankkernel-meta-twitter-description' ],
				ogImage: [ FIELD_NAMES.ogImage, 'rankkernel-meta-og-image' ],
				twImage: [ FIELD_NAMES.twImage, 'rankkernel-meta-twitter-image' ]
			};
			button.addEventListener( 'click', function () {
				var target = map[ key ];
				if ( ! target ) {
					return;
				}
				var input = field( root, target[ 0 ], target[ 1 ] );
				if ( ! input ) {
					return;
				}
				if ( 'checkbox' === input.type ) {
					input.checked = false;
				} else {
					input.value = '';
				}
				var idField = null;
				if ( 'ogImage' === key ) {
					idField = field( root, FIELD_NAMES.ogImageId, 'rankkernel-meta-og-image-id' );
				} else if ( 'twImage' === key ) {
					idField = field( root, FIELD_NAMES.twImageId, 'rankkernel-meta-twitter-image-id' );
				}
				if ( idField ) {
					idField.value = '';
				}
				schedule();
				if ( input.focus ) {
					input.focus();
				}
			} );
		} );
	}

	function initDeviceToggle( root ) {
		var box = $( root, '[data-rankkernel-preview]' );
		if ( ! box ) {
			return;
		}
		$all( root, '[data-rk-preview]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var device = button.getAttribute( 'data-rk-preview' );
				box.setAttribute( 'data-rk-device-view', 'mobile' === device ? 'mobile' : 'desktop' );
				box.classList.toggle( 'rk-is-mobile', 'mobile' === device );
				$all( root, '[data-rk-preview]' ).forEach( function ( other ) {
					other.setAttribute( 'aria-pressed', other === button ? 'true' : 'false' );
				} );
			} );
		} );
	}

	function openMedia( root, kind, schedule ) {
		var isOg = 'og' === kind;
		var urlField = field( root, isOg ? FIELD_NAMES.ogImage : FIELD_NAMES.twImage, isOg ? 'rankkernel-meta-og-image' : 'rankkernel-meta-twitter-image' );
		var idField = field( root, isOg ? FIELD_NAMES.ogImageId : FIELD_NAMES.twImageId, isOg ? 'rankkernel-meta-og-image-id' : 'rankkernel-meta-twitter-image-id' );
		if ( ! urlField ) {
			return;
		}
		if ( ! window.wp || ! window.wp.media ) {
			urlField.focus();
			return;
		}
		var frame = window.wp.media( {
			title: str( 'mediaTitle', __( 'Select preview image', 'rankkernel' ) ),
			button: { text: str( 'mediaButton', __( 'Use this image', 'rankkernel' ) ) },
			multiple: false
		} );
		frame.on( 'select', function () {
			var attachment = null;
			try {
				attachment = frame.state().get( 'selection' ).first();
			} catch ( error ) {
				attachment = null;
			}
			if ( ! attachment ) {
				urlField.focus();
				return;
			}
			var json = attachment.toJSON();
			var src = ( json.sizes && json.sizes.full && json.sizes.full.url ) || json.url || '';
			if ( '' === String( src ).trim() || ( ! /^https?:\/\//i.test( src ) && '/' !== String( src ).charAt( 0 ) ) ) {
				urlField.focus();
				return;
			}
			urlField.value = src;
			if ( idField ) {
				idField.value = json.id || '';
			}
			schedule();
		} );
		frame.open();
	}

	function initMedia( root, schedule ) {
		$all( root, '[data-rankkernel-select-image]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				openMedia( root, button.getAttribute( 'data-rankkernel-select-image' ), schedule );
			} );
		} );
		$all( root, '[data-rankkernel-remove-image]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var kind = button.getAttribute( 'data-rankkernel-remove-image' );
				var isOg = 'og' === kind;
				var urlField = field( root, isOg ? FIELD_NAMES.ogImage : FIELD_NAMES.twImage, isOg ? 'rankkernel-meta-og-image' : 'rankkernel-meta-twitter-image' );
				var idField = field( root, isOg ? FIELD_NAMES.ogImageId : FIELD_NAMES.twImageId, isOg ? 'rankkernel-meta-og-image-id' : 'rankkernel-meta-twitter-image-id' );
				if ( urlField ) {
					urlField.value = '';
				}
				if ( idField ) {
					idField.value = '';
				}
				schedule();
			} );
		} );
	}

	/**
	 * Follow featured image changes through the existing metabox integration.
	 *
	 * WordPress replaces the featured image metabox content and updates the
	 * hidden id without firing a custom event. One child-list observer covers
	 * selection, replacement and removal without polling or new requests.
	 */
	function initFeaturedImage( schedule ) {
		var box = document.getElementById( 'postimagediv' );

		if ( box && 'function' === typeof window.MutationObserver ) {
			var observer = new window.MutationObserver( function () {
				schedule();
			} );

			observer.observe( box, { childList: true, subtree: true } );
		}
	}

	function initSchema( root ) {
		var select = byId( root, 'rankkernel-meta-schema-type' );
		var disabled = byId( root, 'rankkernel-meta-schema-disabled' );
		if ( select ) {
			select.addEventListener( 'change', function () {
				filterSchemaRows( root );
				updateSchemaStatus( root );
			} );
			filterSchemaRows( root );
		}
		if ( disabled ) {
			disabled.addEventListener( 'change', function () {
				updateSchemaStatus( root );
			} );
		}
	}

	function initRoot( root ) {
		var schedule = debounce( function () {
			refresh( root );
		}, DEBOUNCE_MS );

		initTabs( root );

		var lastTarget = null;
		function currentTarget() {
			if ( lastTarget && root.contains( lastTarget ) ) {
				return lastTarget;
			}
			return field( root, FIELD_NAMES.title, 'rankkernel-meta-title' ) ||
				field( root, FIELD_NAMES.description, 'rankkernel-meta-description' );
		}

		TOKEN_TARGETS.forEach( function ( key ) {
			var map = {
				title: [ FIELD_NAMES.title, 'rankkernel-meta-title' ],
				description: [ FIELD_NAMES.description, 'rankkernel-meta-description' ],
				ogTitle: [ FIELD_NAMES.ogTitle, 'rankkernel-meta-og-title' ],
				ogDescription: [ FIELD_NAMES.ogDescription, 'rankkernel-meta-og-description' ],
				twTitle: [ FIELD_NAMES.twTitle, 'rankkernel-meta-twitter-title' ],
				twDescription: [ FIELD_NAMES.twDescription, 'rankkernel-meta-twitter-description' ]
			};
			var input = field( root, map[ key ][ 0 ], map[ key ][ 1 ] );
			if ( input ) {
				input.addEventListener( 'focus', function () {
					lastTarget = input;
				} );
			}
		} );

		buildTokenPicker( root, currentTarget );
		initResets( root, schedule );
		initDeviceToggle( root );
		initMedia( root, schedule );
		initFeaturedImage( schedule );
		initSchema( root );

		root.addEventListener( 'input', function ( event ) {
			var target = event.target;
			if ( ! target || ( 'INPUT' !== target.tagName && 'TEXTAREA' !== target.tagName && 'SELECT' !== target.tagName ) ) {
				return;
			}
			if ( target === field( root, FIELD_NAMES.title, 'rankkernel-meta-title' ) ) {
				var titleReset = byId( root, 'rankkernel-meta-reset-title' );
				if ( titleReset && titleReset.checked ) {
					titleReset.checked = false;
				}
			}
			if ( target === field( root, FIELD_NAMES.description, 'rankkernel-meta-description' ) ) {
				var descReset = byId( root, 'rankkernel-meta-reset-description' );
				if ( descReset && descReset.checked ) {
					descReset.checked = false;
				}
			}
			schedule();
		} );
		root.addEventListener( 'change', schedule );

		refresh( root );
	}

	// Shared preview helpers for the Gutenberg sidebar. Merge into the
	// namespace instead of replacing it so the shared resolver loaded as a
	// dependency survives when both editor scripts run on the same screen.
	window.rankkernelMetaEditorPreview = window.rankkernelMetaEditorPreview || {};
	window.rankkernelMetaEditorPreview.resolveTokens = resolveTokens;
	window.rankkernelMetaEditorPreview.effectiveValue = effectiveValue;
	window.rankkernelMetaEditorPreview.measureWidth = measureWidth;
	window.rankkernelMetaEditorPreview.counterStatus = counterStatus;
	window.rankkernelMetaEditorPreview.statusWord = statusWord;
	window.rankkernelMetaEditorPreview.shortUrl = shortUrl;
	window.rankkernelMetaEditorPreview.escape = esc;
	window.rankkernelMetaEditorPreview.fieldNames = FIELD_NAMES;
	window.rankkernelMetaEditorPreview.debounce = debounce;

	document.addEventListener( 'DOMContentLoaded', function () {
		$all( document, '[data-rankkernel-meta-editor]' ).forEach( initRoot );
	} );
} )();
