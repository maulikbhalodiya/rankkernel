/**
 * RankKernel SEO for the Elementor editor.
 *
 * Plain classic script, no build step. Mounts only when the localized
 * `window.rankkernelElementor` config exists AND an Elementor editor API is
 * present (feature-detected `window.$e` or `window.elementor`). When either
 * is absent the script logs once and stops, it never throws.
 *
 * Save discipline mirrors the Gutenberg sidebar: each field keeps a local
 * draft, a 600 ms debounce coalesces drafts into one flush, the flush
 * re-reads the base state at write time and merges only changed fields, and
 * a generation counter drops stale in-flight responses. Every save goes to
 * `PUT {restRoot}wp/v2/{postTypeRestBase}/{documentId}` with both meta keys
 * in one payload: `_rankkernel_meta_data` (the full merged payload) and
 * `_rankkernel_primary_terms` (the merged map). An explicit `saveUrl` (or
 * `restPath`) in the config overrides the built URL.
 *
 * Live analysis reads the Elementor preview DOM on a 500 ms debounce and
 * feeds it into `window.RankKernelAnalysis` when present. The explicit
 * "Save SEO now" button is always rendered: it is the guaranteed save path
 * when no Elementor save hook is available.
 *
 * @package RankKernel
 */

(function () {
	'use strict';

	var DEBOUNCE_MS = 600;
	var ANALYSIS_DEBOUNCE_MS = 500;
	var MAX_TEXT_NODES = 2000;
	var META_KEY = '_rankkernel_meta_data';
	var PRIMARY_TERMS_KEY = '_rankkernel_primary_terms';
	var warned = false;

	function warnOnce( message ) {
		if ( warned ) {
			return;
		}

		warned = true;

		try {
			if ( typeof window !== 'undefined' && window.console && 'function' === typeof window.console.warn ) {
				window.console.warn( message );
			}
		} catch ( e ) {
			return;
		}
	}

	function translate( text ) {
		try {
			if ( window.wp && window.wp.i18n && 'function' === typeof window.wp.i18n.__ ) {
				return window.wp.i18n.__( text, 'rankkernel' );
			}
		} catch ( e ) {
			return text;
		}

		return text;
	}

	/* ------------------------------------------------------------------ */
	/* Pure metadata helpers (mirrors metadata-sidebar.js discipline).     */
	/* ------------------------------------------------------------------ */

	function strOrEmpty( value ) {
		return 'string' === typeof value ? value : '';
	}

	function defaultMeta() {
		return {
			title: '',
			description: '',
			canonical: '',
			robots: { index: true, follow: true, noarchive: false, nosnippet: false, noimageindex: false, max_snippet: '', max_image_preview: '', max_video_preview: '' },
			og: { title: '', description: '', image: '', image_id: 0, type: '' },
			twitter: { card: 'summary_large_image', title: '', description: '', image: '', image_id: 0 },
			focus_keywords: [],
			schema: {},
			flags: { pillar: false, cornerstone: false, breadcrumb_title: '' }
		};
	}

	function clonePlain( value ) {
		return JSON.parse( JSON.stringify( value ) );
	}

	function withMeta( meta ) {
		var base = defaultMeta();
		var input = meta && 'object' === typeof meta ? meta : {};
		var robots = input.robots && 'object' === typeof input.robots ? input.robots : {};
		var og = input.og && 'object' === typeof input.og ? input.og : {};
		var twitter = input.twitter && 'object' === typeof input.twitter ? input.twitter : {};
		var focusKeywords = Array.isArray( input.focus_keywords )
			? input.focus_keywords
			: ( 'string' === typeof input.focus_keywords && input.focus_keywords
				? input.focus_keywords.split( ',' ).map( function ( s ) { return s.trim(); } ).filter( Boolean )
				: [] );
		var schema = input.schema && 'object' === typeof input.schema ? input.schema : base.schema;
		var flags = input.flags && 'object' === typeof input.flags ? input.flags : {};

		return {
			title: strOrEmpty( input.title ),
			description: strOrEmpty( input.description ),
			canonical: strOrEmpty( input.canonical ),
			robots: {
				index: robots.index !== false,
				follow: robots.follow !== false,
				noarchive: true === robots.noarchive,
				nosnippet: true === robots.nosnippet,
				noimageindex: true === robots.noimageindex,
				max_snippet: robots.max_snippet == null ? '' : String( robots.max_snippet ),
				max_image_preview: robots.max_image_preview == null ? '' : String( robots.max_image_preview ),
				max_video_preview: robots.max_video_preview == null ? '' : String( robots.max_video_preview )
			},
			og: {
				title: strOrEmpty( og.title ),
				description: strOrEmpty( og.description ),
				image: strOrEmpty( og.image ),
				image_id: parseInt( og.image_id, 10 ) || 0,
				type: strOrEmpty( og.type )
			},
			twitter: {
				card: 'summary' === twitter.card ? 'summary' : 'summary_large_image',
				title: strOrEmpty( twitter.title ),
				description: strOrEmpty( twitter.description ),
				image: strOrEmpty( twitter.image ),
				image_id: parseInt( twitter.image_id, 10 ) || 0
			},
			focus_keywords: focusKeywords,
			schema: schema,
			flags: {
				pillar: true === flags.pillar,
				cornerstone: true === flags.cornerstone,
				breadcrumb_title: flags.breadcrumb_title == null ? '' : String( flags.breadcrumb_title )
			}
		};
	}

	function sanitizePrimaryTerms( value ) {
		var out = {};
		var count = 0;

		if ( ! value || 'object' !== typeof value || Array.isArray( value ) ) {
			return out;
		}

		Object.keys( value ).forEach( function ( taxonomy ) {
			if ( count >= 20 ) {
				return;
			}

			if ( ! /^[a-z0-9_\-]{1,32}$/.test( taxonomy ) ) {
				return;
			}

			var raw = value[ taxonomy ];

			if ( raw !== null && 'object' === typeof raw ) {
				return;
			}

			var id = parseInt( raw, 10 );

			if ( ! id || id <= 0 ) {
				return;
			}

			out[ taxonomy ] = id;
			count++;
		} );

		return out;
	}

	function robotsIntOrNull( value ) {
		if ( value === null || value === undefined ) {
			return null;
		}

		var text = String( value ).trim();

		if ( '' === text || ! /^-?\d+$/.test( text ) ) {
			return null;
		}

		return parseInt( text, 10 );
	}

	function robotsPreviewOrNull( value ) {
		if ( value === null || value === undefined ) {
			return null;
		}

		var text = String( value ).trim();

		if ( '' === text ) {
			return null;
		}

		return [ 'none', 'standard', 'large' ].indexOf( text ) >= 0 ? text : null;
	}

	function toRestMeta( meta ) {
		var next = withMeta( meta );

		next.robots.max_snippet = robotsIntOrNull( next.robots.max_snippet );
		next.robots.max_video_preview = robotsIntOrNull( next.robots.max_video_preview );
		next.robots.max_image_preview = robotsPreviewOrNull( next.robots.max_image_preview );

		if ( ! next.schema || 'object' !== typeof next.schema || Array.isArray( next.schema ) ) {
			next.schema = {};
		}

		return next;
	}

	function schemaObject( schema ) {
		return schema && 'object' === typeof schema && ! Array.isArray( schema ) ? schema : {};
	}

	function schemaTypeOf( schema ) {
		var obj = schemaObject( schema );

		return 'string' === typeof obj.type ? obj.type : '';
	}

	function schemaFieldsOf( schema ) {
		var obj = schemaObject( schema );

		return obj.fields && 'object' === typeof obj.fields && ! Array.isArray( obj.fields ) ? obj.fields : {};
	}

	function schemaCustomOf( schema ) {
		var obj = schemaObject( schema );

		return obj.custom && 'object' === typeof obj.custom && ! Array.isArray( obj.custom ) ? obj.custom : {};
	}

	/* Minimal visibility map: `*` always shows, other fields only for the
	 * listed types. Mirrors the sidebar contract without copying its labels. */
	var SCHEMA_FIELD_TYPES = {
		headline: [ '*' ],
		description: [ '*' ],
		author: [ '*' ],
		price: [ 'Product', 'Event', 'Service', 'SoftwareApplication' ],
		priceCurrency: [ 'Product', 'Event', 'Service', 'JobPosting', 'SoftwareApplication' ],
		sku: [ 'Product' ],
		availability: [ 'Product' ],
		ratingValue: [ 'Product', 'SoftwareApplication', 'Movie', 'Review' ],
		reviewCount: [ 'Product', 'SoftwareApplication', 'Movie' ],
		isbn: [ 'Book' ],
		startDate: [ 'Event' ],
		endDate: [ 'Event' ],
		locationName: [ 'Event', 'JobPosting' ],
		performer: [ 'Event' ],
		eventStatus: [ 'Event' ],
		ingredients: [ 'Recipe' ],
		instructions: [ 'Recipe' ],
		prepTime: [ 'Recipe' ],
		cookTime: [ 'Recipe' ],
		totalTime: [ 'Recipe' ],
		telephone: [ 'LocalBusiness' ],
		priceRange: [ 'LocalBusiness' ],
		question: [ 'QAPage' ],
		answer: [ 'QAPage' ],
		itemName: [ 'Review' ],
		reviewBody: [ 'Review' ]
	};

	var SCHEMA_TYPES = [
		'Article', 'BlogPosting', 'NewsArticle', 'WebPage', 'FAQPage',
		'HowTo', 'Product', 'Recipe', 'Event', 'Service', 'VideoObject',
		'ImageObject', 'Book', 'Course', 'JobPosting', 'SoftwareApplication',
		'MusicRecording', 'LocalBusiness', 'Review', 'Movie', 'Dataset',
		'QAPage', 'ItemList'
	];

	function schemaFieldVisible( key, selected ) {
		var types = SCHEMA_FIELD_TYPES[ key ] || [];

		if ( types.indexOf( '*' ) >= 0 ) {
			return true;
		}

		return '' !== selected && types.indexOf( selected ) >= 0;
	}

	function isEmpty( value ) {
		return '' === String( value == null ? '' : value ).trim();
	}

	function isValidHttpUrl( value ) {
		if ( '' === String( value == null ? '' : value ).trim() ) {
			return true;
		}

		return /^https?:\/\/\S+\.\S+/.test( String( value ).trim() );
	}

	function resolveTokens( text, tokenValues ) {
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

	function effectiveValue( raw, templateKey, templates, tokenValues ) {
		var value = String( raw == null ? '' : raw ).trim();

		if ( '' !== value ) {
			return { text: resolveTokens( String( raw ), tokenValues ), inherited: false };
		}

		if ( ! tokenValues || 'object' !== typeof tokenValues ) {
			return { text: '', inherited: true };
		}

		var template = templates && templates[ templateKey ] ? String( templates[ templateKey ] ) : '';

		return { text: resolveTokens( template, tokenValues ), inherited: true };
	}

	function shortUrl( permalink ) {
		return String( permalink || '' ).replace( /^https?:\/\//, '' ).replace( /\/$/, '' );
	}

	function hostOnly( permalink ) {
		var text = String( permalink || '' );

		if ( '' === text ) {
			return '';
		}

		try {
			return new URL( text, window.location.href ).host;
		} catch ( e ) {
			return shortUrl( text ).replace( /\/.*$/, '' );
		}
	}

	/* Minimal inline port of the shared social preview resolver. Kept local
	 * on purpose: this classic script must not import or depend on the
	 * Gutenberg bundle, only on window.wp.* and window.RankKernelAnalysis. */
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

	function positiveId( value ) {
		var id = parseInt( value, 10 );

		return isFinite( id ) && id > 0 ? id : 0;
	}

	function matchingAttachmentUrl( id, localized ) {
		if ( ! id || ! localized || positiveId( localized.id ) !== id ) {
			return '';
		}

		return usableImageUrl( localized.url );
	}

	function resolveSocialPreview( values, defaults ) {
		values = values && 'object' === typeof values ? values : {};
		defaults = defaults && 'object' === typeof defaults ? defaults : {};

		var featuredId = positiveId( values.featuredId );
		var ogId = positiveId( values.ogImageId );
		var twId = positiveId( values.twImageId );
		var ogImage = usableImageUrl( values.ogImage );

		if ( '' === ogImage ) {
			ogImage = matchingAttachmentUrl( ogId, defaults.ogAttachmentImage );
		}

		if ( '' === ogImage && featuredId ) {
			var current = values.featuredImage;

			if ( current && positiveId( current.id ) === featuredId ) {
				ogImage = usableImageUrl( current.url );
			}

			if ( '' === ogImage ) {
				ogImage = matchingAttachmentUrl( featuredId, defaults.featuredImage );
			}
		}

		if ( '' === ogImage ) {
			ogImage = usableImageUrl( defaults.siteDefaultImage );
		}

		var twitterImage = usableImageUrl( values.twImage );

		if ( '' === twitterImage ) {
			twitterImage = matchingAttachmentUrl( twId, defaults.twitterAttachmentImage );
		}

		if ( '' === twitterImage ) {
			twitterImage = ogImage;
		}

		var storedCard = String( values.twCard || '' );
		var card = 'summary' === storedCard ? 'summary' : ( '' !== twitterImage ? 'summary_large_image' : 'summary' );

		return { ogImage: ogImage, twitterImage: twitterImage, card: card };
	}

	/* ------------------------------------------------------------------ */
	/* Debounced REST store with generation guards.                        */
	/* ------------------------------------------------------------------ */

	function applyPath( meta, primaryTerms, path, value ) {
		if ( 'title' === path || 'description' === path || 'canonical' === path ) {
			meta[ path ] = strOrEmpty( value );
			return true;
		}

		if ( 'slug' === path ) {
			return true;
		}

		if ( 'focus_keywords' === path ) {
			meta.focus_keywords = Array.isArray( value )
				? value
				: ( 'string' === typeof value
					? value.split( ',' ).map( function ( s ) { return s.trim(); } ).filter( Boolean )
					: [] );
			return true;
		}

		if ( 0 === path.indexOf( 'robots.' ) ) {
			meta.robots[ path.slice( 7 ) ] = value;
			return true;
		}

		if ( 0 === path.indexOf( 'og.' ) ) {
			meta.og[ path.slice( 3 ) ] = value;
			return true;
		}

		if ( 0 === path.indexOf( 'twitter.' ) ) {
			meta.twitter[ path.slice( 8 ) ] = value;
			return true;
		}

		if ( 0 === path.indexOf( 'flags.' ) ) {
			meta.flags[ path.slice( 6 ) ] = value;
			return true;
		}

		if ( 0 === path.indexOf( 'schema.fields.' ) ) {
			var obj = schemaObject( meta.schema );
			var fields = {};
			var current = schemaFieldsOf( meta.schema );

			Object.keys( current ).forEach( function ( key ) {
				fields[ key ] = current[ key ];
			} );

			fields[ path.slice( 14 ) ] = value;

			var nextSchema = {};

			Object.keys( obj ).forEach( function ( key ) {
				nextSchema[ key ] = obj[ key ];
			} );

			nextSchema.fields = fields;
			meta.schema = nextSchema;

			return true;
		}

		if ( 'schema.type' === path ) {
			var typeObj = schemaObject( meta.schema );
			var nextType = {};

			Object.keys( typeObj ).forEach( function ( key ) {
				nextType[ key ] = typeObj[ key ];
			} );

			nextType.type = strOrEmpty( value );
			meta.schema = nextType;

			return true;
		}

		if ( 'schema.disabled' === path ) {
			var disabledObj = schemaObject( meta.schema );
			var nextDisabled = {};

			Object.keys( disabledObj ).forEach( function ( key ) {
				nextDisabled[ key ] = disabledObj[ key ];
			} );

			nextDisabled.disabled = true === value;
			meta.schema = nextDisabled;

			return true;
		}

		if ( 'schema.custom' === path ) {
			var customObj = schemaObject( meta.schema );
			var nextCustom = {};

			Object.keys( customObj ).forEach( function ( key ) {
				nextCustom[ key ] = customObj[ key ];
			} );

			nextCustom.custom = value && 'object' === typeof value ? value : {};
			meta.schema = nextCustom;

			return true;
		}

		if ( 0 === path.indexOf( 'primaryTerms.' ) ) {
			var taxonomy = path.slice( 13 );
			var id = parseInt( value, 10 );

			if ( ! id || id <= 0 ) {
				delete primaryTerms[ taxonomy ];
			} else {
				primaryTerms[ taxonomy ] = id;
			}

			return true;
		}

		return false;
	}

	/**
	 * Create an isolated per-document save store.
	 *
	 * Options: documentId, postTypeRestBase, restRoot, saveUrl, nonce,
	 * initialMeta, initialPrimaryTerms, initialSlug, debounceMs, fetchImpl,
	 * setTimeoutImpl, clearTimeoutImpl, readBase, readPrimaryTerms,
	 * onStatus.
	 */
	function createStore( options ) {
		options = options || {};

		var debounceMs = 'number' === typeof options.debounceMs ? options.debounceMs : DEBOUNCE_MS;
		var fetchImpl = options.fetchImpl || null;
		var setT = options.setTimeoutImpl || ( 'function' === typeof setTimeout ? setTimeout : null );
		var clearT = options.clearTimeoutImpl || ( 'function' === typeof clearTimeout ? clearTimeout : null );

		var state = {
			documentId: options.documentId || options.postId || 0,
			postTypeRestBase: options.postTypeRestBase || options.wpRestBase || options.restBase || 'posts',
			restRoot: options.restRoot || '/wp-json/',
			saveUrl: options.saveUrl || options.restPath || '',
			nonce: options.nonce || '',
			meta: withMeta( options.initialMeta ),
			primaryTerms: sanitizePrimaryTerms( options.initialPrimaryTerms ),
			slug: String( options.initialSlug == null ? ( options.slug || '' ) : options.initialSlug ),
			pending: {},
			status: 'saved',
			lastError: '',
			generation: 0,
			timer: null
		};

		/* The PHP lane localizes restBase as the plugin's own rankkernel/v1
		 * URL. That is never a post type slug, so only a bare slug is
		 * accepted here; anything URL shaped falls back to posts. */
		if ( /[:\/]/.test( state.postTypeRestBase ) ) {
			state.postTypeRestBase = 'posts';
		}

		if ( state.restRoot.slice( -1 ) !== '/' ) {
			state.restRoot = state.restRoot + '/';
		}

		function notify() {
			if ( 'function' === typeof options.onStatus ) {
				try {
					options.onStatus( state.status, state.lastError );
				} catch ( e ) {
					return;
				}
			}
		}

		function setStatus( status, error ) {
			state.status = status;
			state.lastError = error || '';
			notify();
		}

		function defaultFetch() {
			try {
				if ( typeof window !== 'undefined' && window.fetch ) {
					return window.fetch.bind( window );
				}
			} catch ( e ) {
				return null;
			}

			return null;
		}

		function readBaseMeta() {
			try {
				if ( 'function' === typeof options.readBase ) {
					return withMeta( options.readBase() );
				}
			} catch ( e ) {
				return withMeta( state.meta );
			}

			return withMeta( clonePlain( state.meta ) );
		}

		function readBasePrimary() {
			try {
				if ( 'function' === typeof options.readPrimaryTerms ) {
					return sanitizePrimaryTerms( options.readPrimaryTerms() );
				}
			} catch ( e ) {
				return sanitizePrimaryTerms( state.primaryTerms );
			}

			var copy = {};

			Object.keys( state.primaryTerms ).forEach( function ( key ) {
				copy[ key ] = state.primaryTerms[ key ];
			} );

			return copy;
		}

		function saveUrlFor( documentId ) {
			if ( state.saveUrl ) {
				if ( state.saveUrl.indexOf( '{id}' ) >= 0 ) {
					return state.saveUrl.replace( '{id}', String( documentId ) );
				}

				return state.saveUrl;
			}

			return state.restRoot + 'wp/v2/' + state.postTypeRestBase + '/' + documentId;
		}

		function requestHeaders() {
			var headers = { 'Content-Type': 'application/json' };

			if ( state.nonce ) {
				headers[ 'X-WP-Nonce' ] = state.nonce;
			}

			return headers;
		}

		function scheduleFlush() {
			if ( ! setT ) {
				flush();
				return;
			}

			if ( state.timer && clearT ) {
				clearT( state.timer );
			}

			state.timer = setT( function () {
				state.timer = null;
				flush();
			}, debounceMs );
		}

		function setDraft( path, value ) {
			if ( 'canonical' === path && ! isValidHttpUrl( value ) ) {
				return false;
			}

			if ( ( 'og.image' === path || 'twitter.image' === path ) && ! isValidHttpUrl( value ) ) {
				return false;
			}

			state.pending[ path ] = value;
			setStatus( 'unsaved' );
			scheduleFlush();

			return true;
		}

		function flush() {
			if ( state.timer && clearT ) {
				clearT( state.timer );
				state.timer = null;
			}

			var paths = Object.keys( state.pending );

			if ( ! paths.length ) {
				return Promise.resolve( { flushed: false } );
			}

			var inFlight = {};

			paths.forEach( function ( path ) {
				inFlight[ path ] = state.pending[ path ];
				delete state.pending[ path ];
			} );

			/* Re-read the base at flush time so two fields edited in quick
			 * succession merge instead of overwriting each other. */
			var base = readBaseMeta();
			var basePrimary = readBasePrimary();
			var next = withMeta( clonePlain( base ) );
			var nextPrimary = sanitizePrimaryTerms( clonePlain( basePrimary ) );
			var slugValue = state.slug;

			paths.forEach( function ( path ) {
				if ( 'slug' === path ) {
					slugValue = String( inFlight[ path ] == null ? '' : inFlight[ path ] );
					return;
				}

				applyPath( next, nextPrimary, path, inFlight[ path ] );
			} );

			var generation = state.generation + 1;
			state.generation = generation;
			var documentId = state.documentId;
			var payload = toRestMeta( next );
			var body = { meta: {} };

			body.meta[ META_KEY ] = payload;
			body.meta[ PRIMARY_TERMS_KEY ] = nextPrimary;

			if ( inFlight.hasOwnProperty( 'slug' ) ) {
				body.slug = slugValue;
			}

			setStatus( 'saving' );

			var impl = fetchImpl || defaultFetch();

			if ( ! impl ) {
				requeue( inFlight );
				setStatus( 'failed', translate( 'No save transport is available.' ) );

				return Promise.resolve( { saved: false, reason: 'no-transport' } );
			}

			return impl( saveUrlFor( documentId ), {
				method: 'PUT',
				headers: requestHeaders(),
				body: JSON.stringify( body )
			} ).then( function ( response ) {
				/* Ignore responses for older generations or other documents. */
				if ( generation !== state.generation || documentId !== state.documentId ) {
					return { ignored: true };
				}

				if ( ! response || false === response.ok ) {
					requeue( inFlight );
					setStatus( 'failed', translate( 'Saving failed. Try again.' ) );

					return { saved: false };
				}

				var parsed = response.json && 'function' === typeof response.json
					? response.json()
					: null;

				if ( parsed && 'function' === typeof parsed.then ) {
					return parsed.then( function ( data ) {
						if ( generation !== state.generation || documentId !== state.documentId ) {
							return { ignored: true };
						}

						applyServerState( data, next, nextPrimary, slugValue, inFlight );
						setStatus( Object.keys( state.pending ).length ? 'unsaved' : 'saved' );

						return { saved: true };
					}, function () {
						requeue( inFlight );
						setStatus( 'failed', translate( 'Saving failed. Try again.' ) );

						return { saved: false };
					} );
				}

				applyServerState( parsed, next, nextPrimary, slugValue, inFlight );
				setStatus( Object.keys( state.pending ).length ? 'unsaved' : 'saved' );

				return { saved: true };
			}, function () {
				if ( generation !== state.generation || documentId !== state.documentId ) {
					return { ignored: true };
				}

				requeue( inFlight );
				setStatus( 'failed', translate( 'Saving failed. Try again.' ) );

				return { saved: false };
			} );
		}

		function requeue( inFlight ) {
			Object.keys( inFlight ).forEach( function ( path ) {
				if ( ! state.pending.hasOwnProperty( path ) ) {
					state.pending[ path ] = inFlight[ path ];
				}
			} );
		}

		/* Slug travels via REST readback: prefer the server value, fall back
		 * to the value just sent, and keep the previous slug otherwise. */
		function applyServerState( data, next, nextPrimary, slugValue, inFlight ) {
			var serverMeta = data && data.meta && data.meta[ META_KEY ] ? data.meta[ META_KEY ] : null;
			var serverPrimary = data && data.meta && data.meta[ PRIMARY_TERMS_KEY ] ? data.meta[ PRIMARY_TERMS_KEY ] : null;

			state.meta = withMeta( serverMeta || next );
			state.primaryTerms = sanitizePrimaryTerms( serverPrimary || nextPrimary );

			if ( data && data.slug != null ) {
				state.slug = String( data.slug );
			} else if ( inFlight && inFlight.hasOwnProperty( 'slug' ) ) {
				state.slug = slugValue;
			}
		}

		function retry() {
			if ( 'failed' !== state.status ) {
				return Promise.resolve( { flushed: false } );
			}

			setStatus( 'unsaved' );

			return flush();
		}

		/* Switching documents clears drafts and timers and invalidates any
		 * in-flight save by bumping the generation. */
		function setDocument( document ) {
			document = document || {};

			if ( state.timer && clearT ) {
				clearT( state.timer );
				state.timer = null;
			}

			state.generation += 1;
			state.pending = {};

			if ( document.documentId || document.postId ) {
				state.documentId = document.documentId || document.postId;
			}

			if ( document.postTypeRestBase || document.wpRestBase ) {
				state.postTypeRestBase = document.postTypeRestBase || document.wpRestBase;
			}

			if ( document.saveUrl || document.restPath ) {
				state.saveUrl = document.saveUrl || document.restPath;
			}

			state.meta = withMeta( document.meta );
			state.primaryTerms = sanitizePrimaryTerms( document.primaryTerms );

			if ( document.slug != null ) {
				state.slug = String( document.slug );
			}

			setStatus( 'saved' );
		}

		function getState() {
			return {
				documentId: state.documentId,
				meta: withMeta( clonePlain( state.meta ) ),
				primaryTerms: sanitizePrimaryTerms( clonePlain( state.primaryTerms ) ),
				slug: state.slug,
				pending: clonePlain( state.pending ),
				status: state.status,
				lastError: state.lastError,
				generation: state.generation
			};
		}

		return {
			setDraft: setDraft,
			flush: flush,
			retry: retry,
			setDocument: setDocument,
			getStatus: function () { return state.status; },
			getGeneration: function () { return state.generation; },
			getPending: function () { return clonePlain( state.pending ); },
			getMeta: function () { return withMeta( clonePlain( state.meta ) ); },
			getSlug: function () { return state.slug; },
			getState: getState
		};
	}

	/* ------------------------------------------------------------------ */
	/* Editor DOM text collection for live analysis.                       */
	/* ------------------------------------------------------------------ */

	function previewRoot() {
		try {
			if ( typeof document === 'undefined' || ! document.getElementById ) {
				return null;
			}

			var frame = document.getElementById( 'elementor-preview-iframe' );

			if ( frame && frame.contentDocument && frame.contentDocument.body ) {
				return frame.contentDocument.body;
			}

			var preview = document.querySelector
				? document.querySelector( '.elementor-editor-preview' )
				: null;

			return preview || null;
		} catch ( e ) {
			return null;
		}
	}

	function isHiddenNode( node ) {
		try {
			if ( node && 1 === node.nodeType ) {
				if ( node.hasAttribute && ( node.hasAttribute( 'hidden' ) || 'true' === node.getAttribute( 'aria-hidden' ) ) ) {
					return true;
				}

				if ( 'INPUT' === node.tagName && 'hidden' === String( node.type || '' ).toLowerCase() ) {
					return true;
				}

				if ( node.style && 'none' === node.style.display ) {
					return true;
				}
			}
		} catch ( e ) {
			return false;
		}

		return false;
	}

	function hasExcludedAncestor( node, root ) {
		try {
			var current = node;

			while ( current && current !== root ) {
				if ( current.nodeType === 1 && current.matches ) {
					if ( current.matches( '.elementor-element-overlay' ) ) {
						return true;
					}
				}

				current = current.parentNode;

				if ( ! current || 9 === current.nodeType ) {
					break;
				}
			}
		} catch ( e ) {
			return false;
		}

		return false;
	}

	/**
	 * Collect visible editor text, capped at MAX_TEXT_NODES nodes.
	 * Overlay chrome and hidden nodes are excluded. Returns the text
	 * plus whether the node cap cut the collection short.
	 */
	function collectEditorText( root ) {
		var out = [];
		var truncated = false;

		if ( ! root ) {
			return { text: '', truncated: false };
		}

		try {
			var doc = root.ownerDocument || document;
			var walker = doc.createTreeWalker(
				root,
				4, /* NodeFilter.SHOW_TEXT */
				null
			);
			var count = 0;
			var node = walker.nextNode();

			while ( node && count < MAX_TEXT_NODES ) {
				count++;
				var parent = node.parentNode;
				var skip = false;

				if ( parent && ( 'SCRIPT' === parent.tagName || 'STYLE' === parent.tagName || 'TEXTAREA' === parent.tagName ) ) {
					skip = true;
				}

				if ( ! skip && parent && isHiddenNode( parent ) ) {
					skip = true;
				}

				if ( ! skip && hasExcludedAncestor( node, root ) ) {
					skip = true;
				}

				if ( ! skip ) {
					var text = String( node.nodeValue || '' ).replace( /\s+/g, ' ' ).trim();

					if ( '' !== text ) {
						out.push( text );
					}
				}

				node = walker.nextNode();
			}

			truncated = count >= MAX_TEXT_NODES && null !== node;
		} catch ( e ) {
			return { text: out.join( '\n' ), truncated: false };
		}

		return { text: out.join( '\n' ), truncated: truncated };
	}

	/* ------------------------------------------------------------------ */
	/* Panel rendering (vanilla DOM, dependency-free).                     */
	/* ------------------------------------------------------------------ */

	function h( tag, attrs, children ) {
		var node = document.createElement( tag );
		var i;

		attrs = attrs || {};

		Object.keys( attrs ).forEach( function ( name ) {
			var value = attrs[ name ];

			if ( 'className' === name ) {
				node.className = value;
			} else if ( 'text' === name ) {
				node.textContent = value;
			} else if ( 'html' === name ) {
				node.innerHTML = value;
			} else if ( 0 === name.indexOf( 'on' ) && 'function' === typeof value ) {
				node.addEventListener( name.slice( 2 ), value );
			} else if ( false === value || null == value ) {
				return;
			} else if ( true === value ) {
				node.setAttribute( name, '' );
			} else {
				node.setAttribute( name, String( value ) );
			}
		} );

		( children || [] ).forEach( function ( child ) {
			if ( null == child || false === child ) {
				return;
			}

			if ( 'string' === typeof child ) {
				node.appendChild( document.createTextNode( child ) );
				return;
			}

			node.appendChild( child );
		} );

		for ( i = 3; i < arguments.length; i++ ) {
			var extra = arguments[ i ];

			if ( 'string' === typeof extra ) {
				node.appendChild( document.createTextNode( extra ) );
			} else if ( extra ) {
				node.appendChild( extra );
			}
		}

		return node;
	}

	function textField( opts ) {
		var wrap = h( 'div', { className: 'rk-el-field' } );
		var label = h( 'label', { className: 'rk-el-label', for: opts.id }, [ h( 'span', { text: opts.label } ) ] );

		wrap.appendChild( label );

		var input;

		if ( opts.textarea ) {
			input = h( 'textarea', {
				className: 'rk-el-input',
				id: opts.id,
				rows: String( opts.rows || 3 ),
				placeholder: opts.placeholder || ''
			} );
			input.value = opts.value || '';
		} else if ( opts.select ) {
			input = h( 'select', { className: 'rk-el-input', id: opts.id } );

			( opts.options || [] ).forEach( function ( row ) {
				var option = h( 'option', { value: row.value, text: row.label } );

				if ( String( row.value ) === String( opts.value ) ) {
					option.selected = true;
				}

				input.appendChild( option );
			} );
		} else if ( opts.checkbox ) {
			input = h( 'input', { className: 'rk-el-check', id: opts.id, type: 'checkbox' } );
			input.checked = true === opts.value;

			var row = h( 'div', { className: 'rk-el-checkrow' } );

			row.appendChild( input );
			row.appendChild( h( 'label', { className: 'rk-el-checklabel', for: opts.id }, [ h( 'span', { text: opts.checkLabel || opts.label } ) ] ) );
			wrap.appendChild( row );

			if ( opts.help ) {
				wrap.appendChild( h( 'p', { className: 'rk-el-help', text: opts.help } ) );
			}

			input.addEventListener( 'change', function () {
				opts.onChange( input.checked );
			} );

			return { wrap: wrap, input: input };
		} else {
			input = h( 'input', {
				className: 'rk-el-input',
				id: opts.id,
				type: opts.inputType || 'text',
				placeholder: opts.placeholder || ''
			} );
			input.value = opts.value || '';
		}

		wrap.appendChild( input );

		if ( opts.tokenizable && opts.tokens && opts.onToken ) {
			wrap.appendChild( tokenPicker( opts ) );
		}

		if ( opts.help ) {
			wrap.appendChild( h( 'p', { className: 'rk-el-help', text: opts.help } ) );
		}

		/* Both input and change are observed: native selects and
		 * programmatic value sets do not reliably fire input, and
		 * drafting twice with the same path and value is idempotent.
		 * An explicit eventName override or checkbox keeps one listener. */
		var fieldEvents = opts.eventName ? [ opts.eventName ] : ( 'checkbox' === input.type ? [ 'change' ] : [ 'input', 'change' ] );

		fieldEvents.forEach( function ( eventName ) {
			input.addEventListener( eventName, function () {
				opts.onChange( 'checkbox' === input.type ? input.checked : input.value );
			} );
		} );

		return { wrap: wrap, input: input };
	}

	function tokenPicker( opts ) {
		var tokens = Object.keys( opts.tokens || {} );
		var box = h( 'div', { className: 'rk-el-tokens' } );

		if ( ! tokens.length ) {
			return box;
		}

		var toggle = h( 'button', {
			type: 'button',
			className: 'rk-el-token-toggle',
			'aria-expanded': 'false',
			text: '+ ' + translate( 'Token' )
		} );
		var list = h( 'div', { className: 'rk-el-token-list', hidden: true } );

		tokens.forEach( function ( token ) {
			var label = opts.tokens[ token ] || token;
			var item = h( 'button', {
				type: 'button',
				className: 'rk-el-token',
				title: token + ' ' + label,
				'aria-label': translate( 'Insert token' ) + ' ' + token
			}, [ h( 'span', { className: 'rk-el-token-name', text: token } ) ] );

			item.addEventListener( 'click', function () {
				opts.onToken( token );
				list.hidden = true;
				toggle.setAttribute( 'aria-expanded', 'false' );
			} );

			list.appendChild( item );
		} );

		toggle.addEventListener( 'click', function () {
			list.hidden = ! list.hidden;
			toggle.setAttribute( 'aria-expanded', list.hidden ? 'false' : 'true' );
		} );

		box.appendChild( toggle );
		box.appendChild( list );

		return box;
	}

	function keywordsEditor( keywords, onChange ) {
		var list = Array.isArray( keywords ) ? keywords.slice() : [];
		var wrap = h( 'div', { className: 'rk-el-field' } );

		wrap.appendChild( h( 'span', { className: 'rk-el-label', id: 'rk-el-kw-label', text: translate( 'Focus keywords' ) } ) );

		var chips = h( 'div', { className: 'rk-el-chips', role: 'list', 'aria-labelledby': 'rk-el-kw-label' } );
		var input = h( 'input', {
			className: 'rk-el-input rk-el-kw-input',
			type: 'text',
			placeholder: list.length ? '' : 'e.g. SEO plugin, WordPress',
			'aria-label': translate( 'Add a focus keyword' )
		} );

		function render() {
			while ( chips.firstChild ) {
				chips.removeChild( chips.firstChild );
			}

			list.forEach( function ( kw, index ) {
				var primary = 0 === index;
				var chip = h( 'span', {
					className: 'rk-el-chip' + ( primary ? ' rk-el-chip-primary' : '' ),
					role: 'listitem'
				} );

				if ( primary ) {
					chip.appendChild( h( 'span', { className: 'rk-el-chip-star', 'aria-hidden': 'true', text: '★' } ) );
					chip.appendChild( h( 'span', { className: 'rk-el-sr', text: translate( 'Primary keyword: ' ) } ) );
				} else {
					chip.appendChild( h( 'span', { className: 'rk-el-sr', text: translate( 'Secondary keyword: ' ) } ) );
				}

				chip.appendChild( h( 'span', { text: kw } ) );

				var remove = h( 'button', {
					type: 'button',
					className: 'rk-el-chip-remove',
					'aria-label': translate( 'Remove keyword' ) + ': ' + kw,
					text: '×'
				} );

				remove.addEventListener( 'click', function () {
					/* Removing index 0 promotes the first secondary: a post
					 * never keeps secondary keywords without a primary. */
					list.splice( index, 1 );
					onChange( list.slice() );
					render();
				} );

				chip.appendChild( remove );
				chips.appendChild( chip );
			} );
		}

		function commit( raw ) {
			var clean = String( raw || '' ).trim().replace( /,$/, '' ).trim();

			if ( '' === clean || list.indexOf( clean ) >= 0 ) {
				input.value = '';
				return;
			}

			list.push( clean );
			onChange( list.slice() );
			input.value = '';
			render();
		}

		input.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key || ',' === event.key ) {
				event.preventDefault();
				commit( input.value );
			} else if ( 'Backspace' === event.key && ! input.value && list.length ) {
				list.pop();
				onChange( list.slice() );
				render();
			}
		} );

		input.addEventListener( 'blur', function () {
			if ( input.value ) {
				commit( input.value );
			}
		} );

		render();
		wrap.appendChild( chips );
		wrap.appendChild( input );
		wrap.appendChild( h( 'p', { className: 'rk-el-help', text: translate( 'The first keyword is the primary one. Every later keyword is a secondary keyword.' ) } ) );

		return {
			wrap: wrap,
			sync: function ( next ) {
				list = Array.isArray( next ) ? next.slice() : [];
				render();
			}
		};
	}

	function pickImage( onPick, onFail ) {
		try {
			if ( window.wp && window.wp.media ) {
				var frame = window.wp.media( { title: translate( 'Select image' ), multiple: false } );

				frame.on( 'select', function () {
					try {
						var attachment = frame.state().get( 'selection' ).first().toJSON();

						onPick( attachment.url || '', attachment.id || 0 );
					} catch ( e ) {
						onFail();
					}
				} );

				frame.open();

				return true;
			}
		} catch ( e ) {
			onFail();

			return false;
		}

		onFail();

		return false;
	}

	function imageField( opts ) {
		var wrap = h( 'div', { className: 'rk-el-field' } );

		wrap.appendChild( h( 'span', { className: 'rk-el-label', id: opts.id + '-label', text: opts.label } ) );

		var thumb = h( 'div', { className: 'rk-el-thumb' } );
		var current = { image: opts.value || '', image_id: opts.imageId || 0 };

		function renderThumb() {
			while ( thumb.firstChild ) {
				thumb.removeChild( thumb.firstChild );
			}

			if ( isEmpty( current.image ) ) {
				thumb.appendChild( h( 'span', { className: 'rk-el-thumb-empty', text: translate( 'No image' ) } ) );
				return;
			}

			var img = h( 'img', { className: 'rk-el-thumb-img', src: current.image, alt: '' } );

			thumb.appendChild( img );
		}

		var urlInput = h( 'input', { className: 'rk-el-input', type: 'url', placeholder: 'https://', 'aria-label': opts.label } );

		urlInput.value = current.image;
		renderThumb();
		wrap.appendChild( thumb );
		wrap.appendChild( urlInput );

		var actions = h( 'div', { className: 'rk-el-row' } );
		var mediaAvailable = Boolean( window.wp && window.wp.media );
		var selectButton = h( 'button', {
			type: 'button',
			className: 'rk-el-button',
			disabled: mediaAvailable ? null : true,
			text: current.image ? translate( 'Replace image' ) : translate( 'Select image' )
		} );
		var removeButton = h( 'button', { type: 'button', className: 'rk-el-button', text: translate( 'Remove' ) } );

		selectButton.addEventListener( 'click', function () {
			pickImage( function ( url, id ) {
				current = { image: url, image_id: id };
				urlInput.value = url;
				renderThumb();
				opts.onPick( url, id );
			}, function () {
				opts.onError( translate( 'Could not open the media library. Paste an image URL instead.' ) );
			} );
		} );

		removeButton.addEventListener( 'click', function () {
			current = { image: '', image_id: 0 };
			urlInput.value = '';
			renderThumb();
			opts.onPick( '', 0 );
		} );

		actions.appendChild( selectButton );
		actions.appendChild( removeButton );
		wrap.appendChild( actions );

		if ( ! mediaAvailable ) {
			wrap.appendChild( h( 'p', { className: 'rk-el-help', text: translate( 'The media library is unavailable here, paste an image URL instead.' ) } ) );
		}

		urlInput.addEventListener( 'change', function () {
			opts.onPick( urlInput.value, current.image_id );
		} );

		return {
			wrap: wrap,
			sync: function ( image, imageId ) {
				current = { image: image || '', image_id: imageId || 0 };

				if ( document.activeElement !== urlInput ) {
					urlInput.value = current.image;
				}

				renderThumb();
			}
		};
	}

	/* ------------------------------------------------------------------ */
	/* Boot and mount.                                                     */
	/* ------------------------------------------------------------------ */

	function editorApiPresent() {
		try {
			if ( typeof window === 'undefined' ) {
				return false;
			}

			if ( window.$e && window.$e.hooks ) {
				return true;
			}

			if ( window.elementor ) {
				return true;
			}
		} catch ( e ) {
			return false;
		}

		return false;
	}

	function bindElementorSave( store ) {
		var bound = false;

		try {
			if ( window.$e && window.$e.hooks && 'function' === typeof window.$e.hooks.registerUIBefore ) {
				window.$e.hooks.registerUIBefore( {
					getCommand: function () {
						return 'document/save/save';
					},
					getId: function () {
						return 'rankkernel-seo-flush';
					},
					apply: function () {
						store.flush();
					}
				} );
				bound = true;
			}
		} catch ( e ) {
			bound = false;
		}

		if ( ! bound ) {
			try {
				if ( window.elementor && window.elementor.channels && window.elementor.channels.editor &&
					'function' === typeof window.elementor.channels.editor.on ) {
					window.elementor.channels.editor.on( 'saved', function () {
						store.flush();
					} );
					bound = true;
				}
			} catch ( e ) {
				bound = false;
			}
		}

		return bound;
	}

	function tokenLabelsFrom( cfg ) {
		if ( cfg.tokenLabels && 'object' === typeof cfg.tokenLabels ) {
			return cfg.tokenLabels;
		}

		/* The PHP lane localizes tokens as a flat supported-token list, so
		 * fall back to identity labels instead of an empty picker. */
		var labels = {};
		var tokens = cfg.tokens;

		if ( Array.isArray( tokens ) ) {
			tokens.forEach( function ( token ) {
				labels[ String( token ) ] = String( token );
			} );
		} else if ( tokens && 'object' === typeof tokens ) {
			Object.keys( tokens ).forEach( function ( token ) {
				labels[ token ] = String( tokens[ token ] || token );
			} );
		}

		return labels;
	}

	function mountPanel( cfg, store ) {
		if ( typeof document === 'undefined' || ! document.createElement ) {
			return null;
		}

		if ( document.getElementById && document.getElementById( 'rk-el-panel' ) ) {
			return { root: document.getElementById( 'rk-el-panel' ), refresh: function () {} };
		}

		var tokenLabels = tokenLabelsFrom( cfg );
		var tokenValues = cfg.tokens && ! Array.isArray( cfg.tokens ) ? cfg.tokens : null;
		var templates = cfg.templates || {};
		var defaults = cfg.defaults || {};
		var permalink = cfg.permalink || '';
		var taxonomies = cfg.taxonomies || ( ( cfg.primaryTerms && cfg.primaryTerms.taxonomies ) || [] );

		var root = h( 'section', {
			className: 'rk-elementor',
			id: 'rk-el-panel',
			'aria-label': translate( 'RankKernel SEO' )
		} );

		var head = h( 'div', { className: 'rk-el-head' } );

		head.appendChild( h( 'h2', { className: 'rk-el-title', text: translate( 'RankKernel SEO' ) } ) );

		var score = h( 'p', { className: 'rk-el-score', role: 'status' } );

		head.appendChild( score );

		var statusLine = h( 'p', { className: 'rk-el-status', role: 'status', 'data-rk-status': 'saved' } );

		head.appendChild( statusLine );

		var saveNow = h( 'button', {
			type: 'button',
			className: 'rk-el-button rk-el-save-now',
			text: translate( 'Save SEO now' )
		} );

		saveNow.addEventListener( 'click', function () {
			store.flush();
		} );

		head.appendChild( saveNow );
		root.appendChild( head );

		var tabs = h( 'div', { className: 'rk-el-tabs', role: 'tablist', 'aria-label': translate( 'SEO sections' ) } );
		var sections = {};
		var names = [ 'General', 'Social', 'Schema', 'Advanced' ];

		names.forEach( function ( name, index ) {
			var body = h( 'div', {
				className: 'rk-el-section',
				role: 'tabpanel',
				id: 'rk-el-section-' + name.toLowerCase(),
				hidden: 0 !== index ? true : null
			} );
			var tab = h( 'button', {
				type: 'button',
				className: 'rk-el-tab' + ( 0 === index ? ' rk-el-tab-active' : '' ),
				role: 'tab',
				'aria-selected': 0 === index ? 'true' : 'false',
				'aria-controls': 'rk-el-section-' + name.toLowerCase(),
				text: translate( name )
			} );

			tab.addEventListener( 'click', function () {
				var buttons = tabs.querySelectorAll ? tabs.querySelectorAll( '.rk-el-tab' ) : [];

				for ( var i = 0; i < buttons.length; i++ ) {
					buttons[ i ].classList.remove( 'rk-el-tab-active' );
					buttons[ i ].setAttribute( 'aria-selected', 'false' );
				}

				tab.classList.add( 'rk-el-tab-active' );
				tab.setAttribute( 'aria-selected', 'true' );

				Object.keys( sections ).forEach( function ( key ) {
					sections[ key ].hidden = key !== name;
				} );
			} );

			tabs.appendChild( tab );
			sections[ name ] = body;
			root.appendChild( body );
		} );

		root.insertBefore( tabs, sections[ names[ 0 ] ] );

		function refreshStatus() {
			var status = store.getStatus();
			var labels = {
				unsaved: translate( 'Unsaved changes' ),
				saving: translate( 'Saving…' ),
				saved: translate( 'Saved' ),
				failed: translate( 'Save failed' )
			};

			statusLine.setAttribute( 'data-rk-status', status );
			statusLine.textContent = labels[ status ] || status;

			if ( 'failed' === status && store.getState().lastError ) {
				statusLine.textContent += ' ' + store.getState().lastError;
			}

			var retry = root.querySelector ? root.querySelector( '.rk-el-retry' ) : null;

			if ( 'failed' === status && ! retry ) {
				var button = h( 'button', { type: 'button', className: 'rk-el-button rk-el-retry', text: translate( 'Retry' ) } );

				button.addEventListener( 'click', function () {
					store.retry();
				} );

				head.appendChild( button );
			} else if ( 'failed' !== status && retry && retry.parentNode ) {
				retry.parentNode.removeChild( retry );
			}
		}

		var initial = store.getState();
		var meta = initial.meta;

		function draft( path, value ) {
			var ok = store.setDraft( path, value );

			if ( ok ) {
				refreshStatus();
			}

			return ok;
		}

		function insertToken( input, token ) {
			try {
				var start = null !== input.selectionStart ? input.selectionStart : input.value.length;
				var end = null !== input.selectionEnd ? input.selectionEnd : start;
				var next = input.value.slice( 0, start ) + token + input.value.slice( end );

				input.value = next;
				input.focus();

				if ( input.setSelectionRange ) {
					var caret = start + String( token ).length;

					input.setSelectionRange( caret, caret );
				}

				return next;
			} catch ( e ) {
				input.value = ( input.value || '' ) + token;

				return input.value;
			}
		}

		/* ---- General ---- */
		var keywords = keywordsEditor( meta.focus_keywords, function ( next ) {
			draft( 'focus_keywords', next );
			scheduleAnalysis();
		} );

		sections.General.appendChild( keywords.wrap );

		var titleField = textField( {
			id: 'rk-el-title',
			label: translate( 'SEO title' ),
			value: meta.title,
			tokenizable: true,
			tokens: tokenLabels,
			onToken: function ( token ) {
				titleField.input.value = insertToken( titleField.input, token );
				draft( 'title', titleField.input.value );
				scheduleAnalysis();
			},
			onChange: function ( value ) {
				draft( 'title', value );
				scheduleAnalysis();
			}
		} );

		sections.General.appendChild( titleField.wrap );

		var descField = textField( {
			id: 'rk-el-description',
			label: translate( 'Meta description' ),
			textarea: true,
			value: meta.description,
			tokenizable: true,
			tokens: tokenLabels,
			onToken: function ( token ) {
				descField.input.value = insertToken( descField.input, token );
				draft( 'description', descField.input.value );
				scheduleAnalysis();
			},
			onChange: function ( value ) {
				draft( 'description', value );
				scheduleAnalysis();
			}
		} );

		sections.General.appendChild( descField.wrap );

		var slugField = textField( {
			id: 'rk-el-slug',
			label: translate( 'Slug' ),
			value: initial.slug,
			help: translate( 'Saved through the REST API. The shown value is the last server readback.' ),
			onChange: function ( value ) {
				draft( 'slug', value );
				scheduleAnalysis();
			}
		} );

		sections.General.appendChild( slugField.wrap );

		var serp = h( 'div', { className: 'rk-el-serp', 'aria-live': 'polite' } );

		sections.General.appendChild( serp );

		function renderSerp() {
			var current = store.getMeta();
			var pending = store.getPending();
			var title = pending.hasOwnProperty( 'title' ) ? pending.title : current.title;
			var description = pending.hasOwnProperty( 'description' ) ? pending.description : current.description;
			var titleEff = effectiveValue( title, 'title', templates, tokenValues );
			var descEff = effectiveValue( description, 'description', templates, tokenValues );

			while ( serp.firstChild ) {
				serp.removeChild( serp.firstChild );
			}

			serp.appendChild( h( 'p', { className: 'rk-el-serp-site', text: cfg.siteName || cfg.siteUrl || '' } ) );
			serp.appendChild( h( 'p', { className: 'rk-el-serp-url', text: shortUrl( permalink ) } ) );
			serp.appendChild( h( 'p', { className: 'rk-el-serp-title', text: titleEff.text || translate( 'Untitled' ) } ) );
			serp.appendChild( h( 'p', { className: 'rk-el-serp-desc', text: descEff.text } ) );

			if ( false === current.robots.index ) {
				serp.appendChild( h( 'p', { className: 'rk-el-serp-noindex', text: translate( 'Noindex is on: this post is hidden from search results.' ) } ) );
			}
		}

		var canonicalField = textField( {
			id: 'rk-el-canonical',
			label: translate( 'Canonical URL' ),
			inputType: 'url',
			value: meta.canonical,
			onChange: function ( value ) {
				draft( 'canonical', value );
			}
		} );

		sections.General.appendChild( canonicalField.wrap );

		/* ---- Social ---- */
		var ogTitle = textField( {
			id: 'rk-el-og-title',
			label: translate( 'Open Graph title' ),
			value: meta.og.title,
			onChange: function ( value ) { draft( 'og.title', value ); }
		} );

		sections.Social.appendChild( ogTitle.wrap );

		var ogDesc = textField( {
			id: 'rk-el-og-description',
			label: translate( 'Open Graph description' ),
			textarea: true,
			value: meta.og.description,
			onChange: function ( value ) { draft( 'og.description', value ); }
		} );

		sections.Social.appendChild( ogDesc.wrap );

		var ogImage = imageField( {
			id: 'rk-el-og-image',
			label: translate( 'Open Graph image' ),
			value: meta.og.image,
			imageId: meta.og.image_id,
			onPick: function ( url, id ) {
				draft( 'og.image', url );
				store.setDraft( 'og.image_id', id );
			},
			onError: function ( message ) {
				statusLine.textContent = message;
			}
		} );

		sections.Social.appendChild( ogImage.wrap );

		var twCard = textField( {
			id: 'rk-el-twitter-card',
			label: translate( 'Twitter card' ),
			select: true,
			value: meta.twitter.card,
			options: [
				{ value: 'summary_large_image', label: translate( 'Large image card' ) },
				{ value: 'summary', label: translate( 'Small image card' ) }
			],
			onChange: function ( value ) { draft( 'twitter.card', value ); }
		} );

		sections.Social.appendChild( twCard.wrap );

		var twTitle = textField( {
			id: 'rk-el-twitter-title',
			label: translate( 'Twitter title' ),
			value: meta.twitter.title,
			onChange: function ( value ) { draft( 'twitter.title', value ); }
		} );

		sections.Social.appendChild( twTitle.wrap );

		var twDesc = textField( {
			id: 'rk-el-twitter-description',
			label: translate( 'Twitter description' ),
			textarea: true,
			value: meta.twitter.description,
			onChange: function ( value ) { draft( 'twitter.description', value ); }
		} );

		sections.Social.appendChild( twDesc.wrap );

		var twImage = imageField( {
			id: 'rk-el-twitter-image',
			label: translate( 'Twitter image' ),
			value: meta.twitter.image,
			imageId: meta.twitter.image_id,
			onPick: function ( url, id ) {
				draft( 'twitter.image', url );
				store.setDraft( 'twitter.image_id', id );
			},
			onError: function ( message ) {
				statusLine.textContent = message;
			}
		} );

		sections.Social.appendChild( twImage.wrap );

		/* ---- Schema ---- */
		var schemaType = textField( {
			id: 'rk-el-schema-type',
			label: translate( 'Schema type' ),
			select: true,
			value: schemaTypeOf( meta.schema ),
			options: [ { value: '', label: translate( 'Automatic' ) } ].concat( SCHEMA_TYPES.map( function ( type ) {
				return { value: type, label: type };
			} ) ),
			onChange: function ( value ) { draft( 'schema.type', value ); renderSchemaFields(); }
		} );

		sections.Schema.appendChild( schemaType.wrap );

		var schemaDisabled = textField( {
			id: 'rk-el-schema-disabled',
			label: translate( 'Schema output' ),
			checkbox: true,
			checkLabel: translate( 'Disable schema output for this post' ),
			value: Boolean( schemaObject( meta.schema ).disabled ),
			onChange: function ( value ) { draft( 'schema.disabled', value ); }
		} );

		sections.Schema.appendChild( schemaDisabled.wrap );

		var schemaFieldsBox = h( 'div', { className: 'rk-el-schema-fields' } );

		sections.Schema.appendChild( schemaFieldsBox );

		function renderSchemaFields() {
			while ( schemaFieldsBox.firstChild ) {
				schemaFieldsBox.removeChild( schemaFieldsBox.firstChild );
			}

			var current = store.getMeta();
			var selected = schemaTypeOf( current.schema );
			var disabled = Boolean( schemaObject( current.schema ).disabled );
			var fields = schemaFieldsOf( current.schema );

			Object.keys( SCHEMA_FIELD_TYPES ).forEach( function ( key ) {
				if ( ! schemaFieldVisible( key, selected ) ) {
					return;
				}

				var field = textField( {
					id: 'rk-el-schema-' + key,
					label: key,
					value: fields[ key ] || '',
					onChange: function ( value ) { draft( 'schema.fields.' + key, value ); }
				} );

				if ( disabled ) {
					field.input.disabled = true;
				}

				schemaFieldsBox.appendChild( field.wrap );
			} );
		}

		renderSchemaFields();

		var customField = textField( {
			id: 'rk-el-schema-custom',
			label: translate( 'Custom JSON-LD' ),
			textarea: true,
			rows: 5,
			value: JSON.stringify( schemaCustomOf( meta.schema ), null, 2 ),
			help: translate( 'Must be a valid JSON object.' ),
			onChange: function ( value ) {
				var trimmed = String( value || '' ).trim();

				if ( '' === trimmed ) {
					draft( 'schema.custom', {} );
					return;
				}

				try {
					var parsed = JSON.parse( trimmed );

					if ( ! parsed || 'object' !== typeof parsed || Array.isArray( parsed ) ) {
						throw new Error( 'not-an-object' );
					}

					draft( 'schema.custom', parsed );
				} catch ( e ) {
					return;
				}
			}
		} );

		sections.Schema.appendChild( customField.wrap );

		/* ---- Advanced ---- */
		var indexField = textField( {
			id: 'rk-el-robots-index',
			label: translate( 'Indexing' ),
			checkbox: true,
			checkLabel: translate( 'Allow search engines to index this post' ),
			value: false !== meta.robots.index,
			onChange: function ( value ) { draft( 'robots.index', true === value ); renderSerp(); }
		} );

		sections.Advanced.appendChild( indexField.wrap );

		var followField = textField( {
			id: 'rk-el-robots-follow',
			label: translate( 'Links' ),
			checkbox: true,
			checkLabel: translate( 'Allow search engines to follow links' ),
			value: false !== meta.robots.follow,
			onChange: function ( value ) { draft( 'robots.follow', true === value ); }
		} );

		sections.Advanced.appendChild( followField.wrap );

		[ [ 'noarchive', 'Do not cache a copy of this page' ],
			[ 'nosnippet', 'Do not show a text snippet' ],
			[ 'noimageindex', 'Do not index images on this page' ] ].forEach( function ( row ) {
			var field = textField( {
				id: 'rk-el-robots-' + row[ 0 ],
				label: translate( 'Advanced robots' ),
				checkbox: true,
				checkLabel: translate( row[ 1 ] ),
				value: true === meta.robots[ row[ 0 ] ],
				onChange: function ( value ) { draft( 'robots.' + row[ 0 ], true === value ); }
			} );

			sections.Advanced.appendChild( field.wrap );
		} );

		var maxSnippet = textField( {
			id: 'rk-el-max-snippet',
			label: translate( 'Max snippet length' ),
			inputType: 'number',
			value: meta.robots.max_snippet,
			onChange: function ( value ) { draft( 'robots.max_snippet', value ); }
		} );

		sections.Advanced.appendChild( maxSnippet.wrap );

		var maxImagePreview = textField( {
			id: 'rk-el-max-image-preview',
			label: translate( 'Max image preview' ),
			select: true,
			value: meta.robots.max_image_preview || '',
			options: [
				{ value: '', label: translate( 'Default' ) },
				{ value: 'none', label: 'none' },
				{ value: 'standard', label: 'standard' },
				{ value: 'large', label: 'large' }
			],
			onChange: function ( value ) { draft( 'robots.max_image_preview', value ); }
		} );

		sections.Advanced.appendChild( maxImagePreview.wrap );

		var maxVideoPreview = textField( {
			id: 'rk-el-max-video-preview',
			label: translate( 'Max video preview (seconds)' ),
			inputType: 'number',
			value: meta.robots.max_video_preview,
			onChange: function ( value ) { draft( 'robots.max_video_preview', value ); }
		} );

		sections.Advanced.appendChild( maxVideoPreview.wrap );

		var breadcrumbField = textField( {
			id: 'rk-el-breadcrumb-title',
			label: translate( 'Breadcrumb title' ),
			value: meta.flags.breadcrumb_title,
			onChange: function ( value ) { draft( 'flags.breadcrumb_title', value ); }
		} );

		sections.Advanced.appendChild( breadcrumbField.wrap );

		( Array.isArray( taxonomies ) ? taxonomies : [] ).forEach( function ( taxonomy ) {
			if ( ! taxonomy || ! taxonomy.slug ) {
				return;
			}

			var selected = initial.primaryTerms[ taxonomy.slug ] || 0;
			var field = textField( {
				id: 'rk-el-primary-' + taxonomy.slug,
				label: translate( 'Primary' ) + ' ' + ( taxonomy.label || taxonomy.slug ),
				select: true,
				value: String( selected ),
				options: [ { value: '0', label: translate( 'Automatic' ) } ].concat(
					( taxonomy.terms || [] ).map( function ( term ) {
						return { value: String( term.id ), label: term.name || String( term.id ) };
					} )
				),
				onChange: function ( value ) { draft( 'primaryTerms.' + taxonomy.slug, value ); }
			} );

			sections.Advanced.appendChild( field.wrap );
		} );

		var pillarField = textField( {
			id: 'rk-el-pillar',
			label: translate( 'Cornerstone content' ),
			checkbox: true,
			checkLabel: translate( 'Mark as pillar content' ),
			value: true === meta.flags.pillar,
			onChange: function ( value ) { draft( 'flags.pillar', true === value ); }
		} );

		sections.Advanced.appendChild( pillarField.wrap );

		/* ---- Live analysis ---- */
		var analysisTimer = null;
		var lastSignature = '';

		function renderScore( result, partial ) {
			while ( score.firstChild ) {
				score.removeChild( score.firstChild );
			}

			if ( ! result || ! result.keywords || ! result.keywords.length ) {
				score.appendChild( document.createTextNode( translate( 'Add a focus keyword to run the content analysis.' ) ) );
				score.setAttribute( 'data-rk-band', 'none' );
				return;
			}

			score.setAttribute( 'data-rk-band', result.band || 'none' );
			score.appendChild( document.createTextNode( String( result.score ) + ' / 100' ) );

			if ( partial ) {
				var note = document.createElement( 'p' );
				note.className = 'rk-el-partial';
				note.appendChild( document.createTextNode( translate( 'Analysis is based on partial content: the page exceeds the collectible size.' ) ) );
				score.appendChild( note );
			}
		}

		function scheduleAnalysis() {
			if ( analysisTimer ) {
				try {
					clearTimeout( analysisTimer );
				} catch ( e ) {
					analysisTimer = null;
				}
			}

			analysisTimer = setTimeout( runAnalysis, ANALYSIS_DEBOUNCE_MS );
		}

		function runAnalysis() {
			analysisTimer = null;

			/* Stale-document guard: a scheduled run never scores a document
			 * the panel no longer shows. */
			var scheduledId = store.getState().documentId;

			var engine = window.RankKernelAnalysis || {};
			var analyzer = engine.Analyzer || null;
			var bridge = engine.EditorBridge || null;

			if ( ! analyzer || ! bridge ) {
				return;
			}

			var current = store.getMeta();
			var pending = store.getPending();
			var merged = withMeta( clonePlain( current ) );

			Object.keys( pending ).forEach( function ( path ) {
				if ( 'slug' === path ) {
					return;
				}

				applyPath( merged, {}, path, pending[ path ] );
			} );

			var collected = collectEditorText( previewRoot() );
			var content = collected.text;
			var slug = pending.hasOwnProperty( 'slug' ) ? String( pending.slug ) : store.getSlug();

			var input = bridge.buildInput( {
				title: merged.title,
				description: merged.description,
				slug: slug,
				content: content,
				keywords: merged.focus_keywords
			}, cfg );

			var signature = bridge.signature( input );

			if ( signature === lastSignature ) {
				return;
			}

			lastSignature = signature;

			var result;

			try {
				result = analyzer.analyze( input, {} );
			} catch ( e ) {
				return;
			}

			if ( scheduledId !== store.getState().documentId ) {
				return;
			}

			renderScore( result, collected.truncated );
		}

		renderSerp();
		renderScore( null, false );
		refreshStatus();
		scheduleAnalysis();

		try {
			var frame = document.getElementById ? document.getElementById( 'elementor-preview-iframe' ) : null;

			if ( frame && frame.addEventListener ) {
				frame.addEventListener( 'load', function () {
					/* Rebind after the iframe reloads so analysis follows
					 * the fresh preview document. */
					scheduleAnalysis();
				} );
			}
		} catch ( e ) {
			return { root: root, refresh: function () {} };
		}

		return { root: root, refresh: refreshStatus };
	}

	function boot() {
		var cfg = null;

		try {
			cfg = window.rankkernelElementor || null;
		} catch ( e ) {
			cfg = null;
		}

		if ( ! cfg || ( ! cfg.postId && ! cfg.documentId ) ) {
			return;
		}

		if ( ! editorApiPresent() ) {
			warnOnce( 'RankKernel SEO: Elementor editor API not found, the SEO panel was not mounted.' );

			return;
		}

		var panelRefresh = null;

		var store = createStore( {
			onStatus: function () {
				if ( 'function' === typeof panelRefresh ) {
					panelRefresh();
				}
			},
			documentId: cfg.documentId || cfg.postId || 0,
			postTypeRestBase: cfg.postTypeRestBase || cfg.wpRestBase || cfg.restBase || 'posts',
			restRoot: cfg.restRoot || cfg.wpRestRoot || '/wp-json/',
			saveUrl: cfg.saveUrl || cfg.restPath || '',
			nonce: cfg.nonce || '',
			initialMeta: cfg.meta || cfg.initialMeta || cfg.values || {},
			initialPrimaryTerms: cfg.primaryTerms
				? ( cfg.primaryTerms.selected || cfg.primaryTerms )
				: ( cfg.primary_terms || {} ),
			initialSlug: cfg.slug || ''
		} );

		var host = null;

		try {
			if ( typeof document !== 'undefined' && document.getElementById ) {
				host = document.getElementById( 'elementor-panel-content-wrapper' ) || document.body;
			}
		} catch ( e ) {
			host = null;
		}

		if ( ! host ) {
			warnOnce( 'RankKernel SEO: no Elementor panel host found, the SEO panel was not mounted.' );

			return;
		}

		var mounted = null;

		try {
			mounted = mountPanel( cfg, store );
		} catch ( e ) {
			warnOnce( 'RankKernel SEO: the SEO panel could not be mounted.' );

			return;
		}

		if ( ! mounted || ! mounted.root ) {
			return;
		}

		panelRefresh = mounted.refresh;

		host.appendChild( mounted.root );
		bindElementorSave( store );

		try {
			window.rankkernelElementorPanel = {
				config: cfg,
				store: store,
				isReady: function () {
					return true;
				}
			};
		} catch ( e ) {
			return;
		}
	}

	var api = {
		withMeta: withMeta,
		toRestMeta: toRestMeta,
		sanitizePrimaryTerms: sanitizePrimaryTerms,
		schemaFieldVisible: schemaFieldVisible,
		schemaTypeOf: schemaTypeOf,
		resolveSocialPreview: resolveSocialPreview,
		collectEditorText: collectEditorText,
		applyPath: applyPath,
		createStore: createStore,
		SCHEMA_TYPES: SCHEMA_TYPES,
		DEBOUNCE_MS: DEBOUNCE_MS,
		ANALYSIS_DEBOUNCE_MS: ANALYSIS_DEBOUNCE_MS,
		MAX_TEXT_NODES: MAX_TEXT_NODES
	};

	try {
		window.RankKernelElementor = api;
	} catch ( e ) {
		return;
	}

	try {
		if ( typeof document !== 'undefined' && document.addEventListener ) {
			if ( 'loading' === document.readyState ) {
				document.addEventListener( 'DOMContentLoaded', boot, { once: true } );
			} else {
				boot();
			}
		} else {
			boot();
		}
	} catch ( e ) {
		warnOnce( 'RankKernel SEO: the SEO panel could not start.' );
	}
})();
