/**
 * RankKernel SEO sidebar (Gutenberg).
 *
 * Plain script, no build step. Uses wp globals directly with
 * wp.element.createElement, no JSX. Reads and writes the post meta key
 * _rankkernel_meta_data through wp.data only. Adds no REST route and
 * queries no Classic metabox DOM: every value flows through the editor
 * data store, so the hook contract test stays empty for this file.
 *
 * Render contract: registerPlugin slug is rankkernel-seo and the
 * PluginSidebar name is rankkernel-seo, so the open identifier is
 * rankkernel-seo/rankkernel-seo. Those two strings must stay identical;
 * renaming either one blanks the sidebar while the store still reports
 * it as open.
 *
 * Tab order: General, Advanced, Schema, Social. Designed for narrow
 * sidebar width, not a mirror of the Classic metabox.
 */
( function () {
	'use strict';

	if ( ! window.wp || ! window.wp.plugins || ! window.wp.editPost || ! window.wp.element || ! window.wp.data ) {
		return;
	}

	var el = window.wp.element.createElement;
	var useState = window.wp.element.useState;
	var useEffect = window.wp.element.useEffect;
	var useRef = window.wp.element.useRef;
	var useSelect = window.wp.data.useSelect;
	var useDispatch = window.wp.data.useDispatch;
	var registerPlugin = window.wp.plugins.registerPlugin;
	var PluginSidebar = window.wp.editPost.PluginSidebar;

	if ( ! registerPlugin || ! PluginSidebar ) {
		return;
	}

	var components = window.wp.components || {};
	var __ = window.wp.i18n && window.wp.i18n.__ ? window.wp.i18n.__ : function ( text ) { return text; };
	var sprintf = ( window.wp.i18n && 'function' === typeof window.wp.i18n.sprintf ) ? window.wp.i18n.sprintf : function ( template ) {
		var args = arguments;
		return String( template ).replace( /%(\d+)\$[sd]/g, function ( match, position ) {
			return String( args[ Number( position ) ] );
		} );
	};

	function analyseText( text ) {
		return __( text, 'rankkernel' );
	}

	var SIDEBAR_NAME = 'rankkernel-seo';

	var cfg = window.rankkernelMetaEditor || {};
	var templates = cfg.templates || {};
	var tokenLabels = cfg.tokenLabels || {};
	var limits = cfg.limits || {};
	var defaults = cfg.defaults || {};
	var META_KEY = '_rankkernel_meta_data';
	var TITLE_LIMIT = parseInt( limits.title, 10 ) || 60;
	var DESC_LIMIT = parseInt( limits.description, 10 ) || 160;
	var TITLE_PX = 580;
	var DESC_PX = 920;
	var DEBOUNCE_MS = 150;
	var ANALYSIS_DEBOUNCE_MS = 200;
	var SOCIAL_MIN_W = 600;
	var SOCIAL_MIN_H = 315;
	// Schema JSON import cap, mirroring Redirects\CsvHandler::MAX_FILE_SIZE (2 MB).
	var MAX_IMPORT_BYTES = 2097152;

	var shared = window.rankkernelMetaEditorPreview || {};

	// Last tokenizable field that held focus, so a token insert can hand
	// focus back to the field the user was editing.
	var lastTokenInputId = null;

	function rememberTokenFocus( inputId ) {
		lastTokenInputId = inputId;
	}

	function refocusTokenField( inputId ) {
		var id = inputId || lastTokenInputId;
		if ( ! id || ! document || ! document.getElementById ) {
			return;
		}
		try {
			var node = document.getElementById( id );
			if ( node && node.focus ) {
				node.focus();
			}
		} catch ( e ) {
			// Deliberate silent fallback: focus restore is best effort.
			return;
		}
	}

	function debounce( fn, wait ) {
		if ( shared.debounce ) {
			return shared.debounce( fn, wait );
		}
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

	var tokenValues = cfg.tokens || null;

	// Single token resolver for the sidebar preview and the modal
	// preview. Both render through SerpPreview and effectiveValue below,
	// so no preview path can show a literal %%token%% string.
	function resolveTokens( text ) {
		if ( shared.resolveTokens ) {
			return shared.resolveTokens( text );
		}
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

	// Effective value: the stored override when set, otherwise the
	// resolved template. Every token resolves through the token map
	// before render; without a map an empty override renders empty,
	// never the raw template.
	function effectiveValue( raw, templateKey ) {
		if ( shared.effectiveValue ) {
			return shared.effectiveValue( raw, templateKey );
		}
		var value = String( raw == null ? '' : raw ).trim();
		if ( '' !== value ) {
			return { text: resolveTokens( String( raw ) ), inherited: false };
		}
		if ( ! tokenValues || 'object' !== typeof tokenValues ) {
			return { text: '', inherited: true };
		}
		return { text: resolveTokens( String( templates[ templateKey ] || '' ) ), inherited: true };
	}

	function counterStatus( length, limit ) {
		if ( shared.counterStatus ) {
			return shared.counterStatus( length, limit );
		}
		if ( length <= limit ) {
			return 'ok';
		}
		if ( length <= limit + 20 ) {
			return 'warn';
		}
		return 'over';
	}

	function statusWord( status ) {
		if ( shared.statusWord ) {
			return shared.statusWord( status );
		}
		if ( 'warn' === status ) {
			return __( 'Long', 'rankkernel' );
		}
		if ( 'over' === status ) {
			return __( 'Too long', 'rankkernel' );
		}
		return __( 'OK', 'rankkernel' );
	}

	function shortUrl( permalink ) {
		if ( shared.shortUrl ) {
			return shared.shortUrl( permalink );
		}
		return String( permalink || '' ).replace( /^https?:\/\//, '' ).replace( /\/$/, '' );
	}

	// Bare host for the social card footer, falling back to the short URL
	// when the value is not parseable.
	function hostOnly( permalink ) {
		var text = String( permalink || '' );
		if ( '' === text ) {
			return '';
		}
		try {
			return new URL( text, window.location.href ).host;
		} catch ( e ) {
			// Deliberate silent fallback: unparseable permalink, use the short form.
			return shortUrl( text ).replace( /\/.*$/, '' );
		}
	}

	// Approximate rendered pixel width for the length readout. Wide
	// glyphs cost more, narrow glyphs less, the rest a middle weight.
	// A heuristic only, announced next to the character count.
	function estimatePixels( text ) {
		var str = String( text || '' );
		var px = 0;
		var i = 0;
		var ch = '';
		for ( i = 0; i < str.length; i++ ) {
			ch = str.charAt( i );
			if ( 'mwMW@%'.indexOf( ch ) >= 0 ) {
				px += 11;
			} else if ( 'il1t.,:;!|\' '.indexOf( ch ) >= 0 ) {
				px += 4;
			} else {
				px += 8;
			}
		}
		return px;
	}

	function isEmpty( value ) {
		return '' === String( value == null ? '' : value ).trim();
	}

	/**
	 * Cycle keyboard focus inside a container on Tab.
	 *
	 * Pure over plain lists so the vm harness can prove the trap without
	 * rendering hooks: returns the element that must receive focus, or null
	 * when no cycle applies. The live trap calls focus() on the result.
	 */
	function cycleFocus( focusables, active, shiftKey ) {
		var list = [];

		for ( var i = 0; i < focusables.length; i++ ) {
			list.push( focusables[ i ] );
		}

		if ( ! list.length ) {
			return null;
		}

		var first = list[ 0 ];
		var last = list[ list.length - 1 ];

		if ( shiftKey && active === first ) {
			return last;
		}

		if ( ! shiftKey && active === last ) {
			return first;
		}

		return null;
	}

	// One badge vocabulary for the editor and the list table. The band is
	// always named in words next to the number, so state is never colour alone.
	function bandClass( band ) {
		if ( 'good' === band ) {
			return 'rk-badge-ok';
		}
		if ( 'improve' === band ) {
			return 'rk-badge-warn';
		}
		if ( 'problem' === band ) {
			return 'rk-badge-bad';
		}
		return 'rk-badge-none';
	}

	function bandLabel( band ) {
		if ( 'good' === band ) {
			return __( 'Good', 'rankkernel' );
		}
		if ( 'improve' === band ) {
			return __( 'Needs improvement', 'rankkernel' );
		}
		if ( 'problem' === band ) {
			return __( 'Poor', 'rankkernel' );
		}
		return __( 'Not analysed', 'rankkernel' );
	}

	var ANALYSIS_HONESTY = __( 'This score measures your content against a checklist. It does not predict rankings.', 'rankkernel' );

	// The toolbar element shows the live score in its band colour, RankMath
	// style, once analysis has produced one. With no score there is no number
	// to show, so only the mark renders and nothing is implied.
	function ToolbarScore( props ) {
		var hasScore = null !== props.score && undefined !== props.score;
		var children = [];

		if ( hasScore ) {
			children.push( el( 'span', { key: 'value', className: 'rk-toolbar-score-value ' + props.tone, 'aria-hidden': 'true' }, String( props.score ) ) );
			/* translators: 1: content analysis score from 0 to 100, 2: score band label. */
			children.push( el( 'span', { key: 'label', className: 'screen-reader-text' }, sprintf( __( 'Content analysis score: %1$d / 100, %2$s.', 'rankkernel' ), props.score, props.bandLabel ) ) );
		} else {
			children.push( el( 'span', { key: 'mark', className: 'dashicons dashicons-chart-bar', 'aria-hidden': 'true' } ) );
			children.push( el( 'span', { key: 'label', className: 'screen-reader-text' }, __( 'Content analysis: no score yet', 'rankkernel' ) ) );
		}

		return el( 'span', { className: 'rk-toolbar-score rk-meta' }, children );
	}

	// Supported schema types, mirroring SchemaTypes::SUPPORTED and
	// SchemaTypes::LABELS. The payload schema subtree is the only storage;
	// this list selects into it and is never written itself. Row[0] is the
	// value written to the option and validated against SchemaTypes::SUPPORTED,
	// so it must stay the raw type name; only row[1], the visible label,
	// is translated.
	var SCHEMA_TYPES = [
		[ 'Article', __( 'Article', 'rankkernel' ) ],
		[ 'BlogPosting', __( 'Blog Posting', 'rankkernel' ) ],
		[ 'NewsArticle', __( 'News Article', 'rankkernel' ) ],
		[ 'WebPage', __( 'Web Page', 'rankkernel' ) ],
		[ 'FAQPage', __( 'FAQ Page', 'rankkernel' ) ],
		[ 'HowTo', __( 'How To', 'rankkernel' ) ],
		[ 'Product', __( 'Product', 'rankkernel' ) ],
		[ 'Recipe', __( 'Recipe', 'rankkernel' ) ],
		[ 'Event', __( 'Event', 'rankkernel' ) ],
		[ 'Service', __( 'Service', 'rankkernel' ) ],
		[ 'VideoObject', __( 'Video', 'rankkernel' ) ],
		[ 'ImageObject', __( 'Image', 'rankkernel' ) ],
		[ 'Book', __( 'Book', 'rankkernel' ) ],
		[ 'Course', __( 'Course', 'rankkernel' ) ],
		[ 'JobPosting', __( 'Job Posting', 'rankkernel' ) ],
		[ 'SoftwareApplication', __( 'Software Application', 'rankkernel' ) ],
		[ 'MusicRecording', __( 'Music Recording', 'rankkernel' ) ],
		[ 'LocalBusiness', __( 'Local Business', 'rankkernel' ) ],
		[ 'Review', __( 'Review', 'rankkernel' ) ],
		[ 'Movie', __( 'Movie', 'rankkernel' ) ],
		[ 'ClaimReview', __( 'Fact Check', 'rankkernel' ) ],
		[ 'Dataset', __( 'Dataset', 'rankkernel' ) ],
		[ 'PodcastEpisode', __( 'Podcast Episode', 'rankkernel' ) ],
		[ 'Carousel', __( 'Carousel', 'rankkernel' ) ],
		[ 'QAPage', __( 'Question and Answer Page', 'rankkernel' ) ],
		[ 'ItemList', __( 'Item List', 'rankkernel' ) ]
	];

	// Manual field labels, mirroring the Classic schema builder labels.
	// Keys are schema path segments consumed by schemaFieldVisible() and
	// 'schema.fields.<key>'; only the display values are translated.
	var SCHEMA_FIELD_LABELS = {
		headline: __( 'Headline', 'rankkernel' ),
		description: __( 'Description', 'rankkernel' ),
		author: __( 'Author', 'rankkernel' ),
		price: __( 'Price', 'rankkernel' ),
		priceCurrency: __( 'Price currency', 'rankkernel' ),
		sku: __( 'SKU', 'rankkernel' ),
		availability: __( 'Availability', 'rankkernel' ),
		ratingValue: __( 'Rating value', 'rankkernel' ),
		reviewCount: __( 'Review count', 'rankkernel' ),
		bestRating: __( 'Best rating', 'rankkernel' ),
		worstRating: __( 'Worst rating', 'rankkernel' ),
		isbn: __( 'ISBN', 'rankkernel' ),
		startDate: __( 'Start date', 'rankkernel' ),
		endDate: __( 'End date', 'rankkernel' ),
		locationName: __( 'Location name', 'rankkernel' ),
		streetAddress: __( 'Street address', 'rankkernel' ),
		addressLocality: __( 'City', 'rankkernel' ),
		addressRegion: __( 'Region', 'rankkernel' ),
		postalCode: __( 'Postal code', 'rankkernel' ),
		addressCountry: __( 'Country', 'rankkernel' ),
		performer: __( 'Performer', 'rankkernel' ),
		eventStatus: __( 'Event status', 'rankkernel' ),
		ingredients: __( 'Ingredients', 'rankkernel' ),
		instructions: __( 'Instructions', 'rankkernel' ),
		prepTime: __( 'Prep time', 'rankkernel' ),
		cookTime: __( 'Cook time', 'rankkernel' ),
		totalTime: __( 'Total time', 'rankkernel' ),
		yield: __( 'Yield', 'rankkernel' ),
		areaServed: __( 'Area served', 'rankkernel' ),
		thumbnailUrl: __( 'Thumbnail URL', 'rankkernel' ),
		uploadDate: __( 'Upload date', 'rankkernel' ),
		duration: __( 'Duration', 'rankkernel' ),
		contentUrl: __( 'Content URL', 'rankkernel' ),
		appCategory: __( 'App category', 'rankkernel' ),
		operatingSystem: __( 'Operating system', 'rankkernel' ),
		artist: __( 'Artist', 'rankkernel' ),
		album: __( 'Album', 'rankkernel' ),
		dateCreated: __( 'Date created', 'rankkernel' ),
		director: __( 'Director', 'rankkernel' ),
		company: __( 'Company', 'rankkernel' ),
		jobLocation: __( 'Job location', 'rankkernel' ),
		salary: __( 'Salary', 'rankkernel' ),
		datePosted: __( 'Date posted', 'rankkernel' ),
		validThrough: __( 'Valid through', 'rankkernel' ),
		claimReviewed: __( 'Claim reviewed', 'rankkernel' ),
		datePublished: __( 'Date published', 'rankkernel' ),
		license: __( 'License URL', 'rankkernel' ),
		distributionUrl: __( 'File URL', 'rankkernel' ),
		distributionFormat: __( 'File format', 'rankkernel' ),
		seriesName: __( 'Series name', 'rankkernel' ),
		question: __( 'Question', 'rankkernel' ),
		answer: __( 'Answer', 'rankkernel' ),
		answerAuthor: __( 'Answer author', 'rankkernel' ),
		itemName: __( 'Reviewed item', 'rankkernel' ),
		reviewBody: __( 'Review text', 'rankkernel' ),
		telephone: __( 'Phone', 'rankkernel' ),
		priceRange: __( 'Price range', 'rankkernel' ),
		openingHours: __( 'Opening hours', 'rankkernel' ),
		caption: __( 'Caption', 'rankkernel' ),
		width: __( 'Width', 'rankkernel' ),
		height: __( 'Height', 'rankkernel' ),
		speakable: __( 'Speakable selectors', 'rankkernel' ),
		about: __( 'About', 'rankkernel' ),
		mentions: __( 'Mentions', 'rankkernel' )
	};

	// Manual field relevance per type, mirroring the Classic builder: '*'
	// always shows, other fields only for the listed types.
	var SCHEMA_FIELD_TYPES = {
		headline: [ '*' ],
		description: [ '*' ],
		author: [ '*' ],
		price: [ 'Product', 'Event', 'Service', 'SoftwareApplication' ],
		priceCurrency: [ 'Product', 'Event', 'Service', 'JobPosting', 'SoftwareApplication' ],
		sku: [ 'Product' ],
		availability: [ 'Product' ],
		ratingValue: [ 'Product', 'SoftwareApplication', 'Movie', 'ClaimReview', 'Review' ],
		reviewCount: [ 'Product', 'SoftwareApplication', 'Movie' ],
		bestRating: [ 'ClaimReview', 'Review' ],
		worstRating: [ 'ClaimReview', 'Review' ],
		isbn: [ 'Book' ],
		startDate: [ 'Event' ],
		endDate: [ 'Event' ],
		locationName: [ 'Event', 'JobPosting' ],
		streetAddress: [ 'Event', 'LocalBusiness', 'JobPosting' ],
		addressLocality: [ 'Event', 'LocalBusiness', 'JobPosting' ],
		addressRegion: [ 'Event', 'LocalBusiness', 'JobPosting' ],
		postalCode: [ 'Event', 'LocalBusiness', 'JobPosting' ],
		addressCountry: [ 'Event', 'LocalBusiness', 'JobPosting' ],
		performer: [ 'Event' ],
		eventStatus: [ 'Event' ],
		ingredients: [ 'Recipe' ],
		instructions: [ 'Recipe' ],
		prepTime: [ 'Recipe' ],
		cookTime: [ 'Recipe' ],
		totalTime: [ 'Recipe' ],
		yield: [ 'Recipe' ],
		areaServed: [ 'Service' ],
		thumbnailUrl: [ 'VideoObject' ],
		uploadDate: [ 'VideoObject' ],
		duration: [ 'VideoObject', 'PodcastEpisode' ],
		contentUrl: [ 'VideoObject', 'PodcastEpisode', 'ImageObject' ],
		appCategory: [ 'SoftwareApplication' ],
		operatingSystem: [ 'SoftwareApplication' ],
		artist: [ 'MusicRecording' ],
		album: [ 'MusicRecording' ],
		dateCreated: [ 'Movie' ],
		director: [ 'Movie' ],
		company: [ 'JobPosting' ],
		jobLocation: [ 'JobPosting' ],
		salary: [ 'JobPosting' ],
		datePosted: [ 'JobPosting' ],
		validThrough: [ 'JobPosting' ],
		claimReviewed: [ 'ClaimReview' ],
		datePublished: [ 'ClaimReview', 'PodcastEpisode', 'Review' ],
		license: [ 'Dataset' ],
		distributionUrl: [ 'Dataset' ],
		distributionFormat: [ 'Dataset' ],
		seriesName: [ 'PodcastEpisode' ],
		question: [ 'QAPage' ],
		answer: [ 'QAPage' ],
		answerAuthor: [ 'QAPage' ],
		itemName: [ 'Review' ],
		reviewBody: [ 'Review' ],
		telephone: [ 'LocalBusiness' ],
		priceRange: [ 'LocalBusiness' ],
		openingHours: [ 'LocalBusiness' ],
		caption: [ 'ImageObject' ],
		width: [ 'ImageObject' ],
		height: [ 'ImageObject' ],
		speakable: [ 'WebPage' ],
		about: [ 'WebPage' ],
		mentions: [ 'WebPage' ]
	};

	var SCHEMA_NO_FIELDS_REQUIRED = [ 'WebPage', 'FAQPage', 'HowTo', 'Carousel', 'QAPage', 'ItemList' ];

	// Visual grouping for the token picker. Tokens always come from
	// tokenLabels; this map only groups them, anything unlisted lands in
	// Other and nothing here is ever inserted on its own. Group names are
	// internal keys, never persisted or submitted; translating at the render
	// point keeps them collision free when two labels share a translation.
	var TOKEN_GROUPS = {
		'%%title%%': 'Post',
		'%%excerpt%%': 'Post',
		'%%category%%': 'Post',
		'%%author%%': 'Post',
		'%%date%%': 'Post',
		'%%page%%': 'Post',
		'%%sitename%%': 'Site',
		'%%sep%%': 'Site'
	};

	function tokenGroupName( token ) {
		return TOKEN_GROUPS[ token ] || 'Other';
	}

	function tokenGroupLabel( name ) {
		if ( 'Post' === name ) {
			return __( 'Post', 'rankkernel' );
		}
		if ( 'Site' === name ) {
			return __( 'Site', 'rankkernel' );
		}
		return __( 'Other', 'rankkernel' );
	}

	function schemaRequiredFields( type ) {
		if ( 'Event' === type ) {
			return [ 'headline', 'startDate', 'locationName' ];
		}
		if ( 'Product' === type ) {
			return [ 'headline' ];
		}
		if ( '' === type || SCHEMA_NO_FIELDS_REQUIRED.indexOf( type ) >= 0 ) {
			return [];
		}
		return [ 'headline' ];
	}

	function schemaRequiredMessage( type, fieldKey ) {
		if ( 'headline' === fieldKey && 'Product' === type ) {
			return __( 'Product name (headline) is required for Product.', 'rankkernel' );
		}
		if ( 'headline' === fieldKey && 'Event' === type ) {
			return __( 'Name (headline) is required for Event.', 'rankkernel' );
		}
		if ( 'headline' === fieldKey ) {
			/* translators: %1$s: schema type name. */
			return sprintf( __( 'Headline is required for %1$s.', 'rankkernel' ), type );
		}
		/* translators: 1: schema field label, 2: schema type name. */
		return sprintf( __( '%1$s is required for %2$s.', 'rankkernel' ), SCHEMA_FIELD_LABELS[ fieldKey ] || fieldKey, type );
	}

	function schemaFieldVisible( key, selected ) {
		var types = SCHEMA_FIELD_TYPES[ key ] || [];
		if ( types.indexOf( '*' ) >= 0 ) {
			return true;
		}
		return '' !== selected && types.indexOf( selected ) >= 0;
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
			schema: []
		};
	}

	function strOrEmpty( value ) {
		return 'string' === typeof value ? value : '';
	}

	// Primary term preferences live in their own meta key so sidebar
	// writes can never reshape the metadata object or be dropped by its
	// normalization, and vice versa. The editor merges meta keys, so a
	// pending title edit survives a primary term change untouched.
	var PRIMARY_TERMS_KEY = '_rankkernel_primary_terms';
	var MAX_PRIMARY_TERMS = 20;

	function sanitizePrimaryTerms( value ) {
		var out = {};
		if ( ! value || 'object' !== typeof value || Array.isArray( value ) ) {
			return out;
		}
		var count = 0;
		Object.keys( value ).forEach( function ( taxonomy ) {
			if ( count >= MAX_PRIMARY_TERMS ) {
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

	function withMeta( meta ) {
		var base = defaultMeta();
		var input = meta && 'object' === typeof meta ? meta : {};
		var robots = input.robots && 'object' === typeof input.robots ? input.robots : {};
		var og = input.og && 'object' === typeof input.og ? input.og : {};
		var twitter = input.twitter && 'object' === typeof input.twitter ? input.twitter : {};
		var focus_keywords = Array.isArray( input.focus_keywords ) ? input.focus_keywords : ( typeof input.focus_keywords === 'string' && input.focus_keywords ? input.focus_keywords.split( ',' ).map( function ( s ) { return s.trim(); } ).filter( Boolean ) : [] );
		// The schema subtree passes through untouched: fresh rows hold an
		// empty list, later saves normalize it to the object shape. Readers
		// stay defensive and never reshape it here.
		var schema = input.schema && 'object' === typeof input.schema ? input.schema : base.schema;
		// sanitize() reseeds omitted keys from defaults and runs on the
		// submitted value only, so flags must be sent or it resets them.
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
			focus_keywords: focus_keywords,
			schema: schema,
			flags: {
				pillar: true === flags.pillar,
				cornerstone: true === flags.cornerstone,
				breadcrumb_title: flags.breadcrumb_title == null ? '' : String( flags.breadcrumb_title )
			}
		};
	}

	// A robots budget of '' would be rejected by the REST schema before the
	// server sanitizer runs, so an empty or non numeric value must become
	// null at the point of assembly. Numbers stay numbers.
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

	// The empty option of the max-image-preview select maps to null, never
	// an empty string, and an unknown value falls back to null.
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

	// Convert the UI shaped meta object into the REST payload shape. The
	// three max_* robots budgets are normalized here so no editor write can
	// hard block a save with an empty or malformed string.
	function toRestMeta( meta ) {
		var next = withMeta( meta );
		next.robots.max_snippet = robotsIntOrNull( next.robots.max_snippet );
		next.robots.max_video_preview = robotsIntOrNull( next.robots.max_video_preview );
		next.robots.max_image_preview = robotsPreviewOrNull( next.robots.max_image_preview );
		next.schema = schemaObject( next.schema );
		return next;
	}

	function schemaObject( schema ) {
		if ( schema && 'object' === typeof schema && ! Array.isArray( schema ) ) {
			return schema;
		}
		return {};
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

	function countRows( list, needsQuestion ) {
		if ( ! Array.isArray( list ) ) {
			return 0;
		}
		var count = 0;
		list.forEach( function ( row ) {
			if ( ! row || 'object' !== typeof row ) {
				return;
			}
			if ( needsQuestion ) {
				if ( '' !== String( row.question == null ? '' : row.question ).trim() ) {
					count++;
				}
				return;
			}
			if ( '' !== String( row.title == null ? '' : row.title ).trim() || '' !== String( row.text == null ? '' : row.text ).trim() ) {
				count++;
			}
		} );
		return count;
	}

	function schemaValidation( schema ) {
		var type = schemaTypeOf( schema );
		var obj = schemaObject( schema );
		var messages = [];
		if ( '' === type ) {
			return messages;
		}
		if ( 'FAQPage' === type ) {
			var faq = obj.faq && 'object' === typeof obj.faq ? obj.faq : {};
			if ( 0 === countRows( faq.questions, true ) ) {
				messages.push( __( 'At least one question is required for FAQPage. Add questions with the FAQ block or the Classic editor.', 'rankkernel' ) );
			}
			return messages;
		}
		if ( 'HowTo' === type ) {
			var howto = obj.howto && 'object' === typeof obj.howto ? obj.howto : {};
			if ( 0 === countRows( howto.steps, false ) ) {
				messages.push( __( 'At least one step is required for HowTo. Add steps with the How-To block or the Classic editor.', 'rankkernel' ) );
			}
			return messages;
		}
		var fields = schemaFieldsOf( schema );
		schemaRequiredFields( type ).forEach( function ( key ) {
			if ( isEmpty( fields[ key ] ) ) {
				messages.push( schemaRequiredMessage( type, key ) );
			}
		} );
		return messages;
	}

	function isValidHttpUrl( value ) {
		if ( '' === String( value == null ? '' : value ).trim() ) {
			return true;
		}
		return /^https?:\/\/\S+\.\S+/.test( String( value ).trim() );
	}

	function logStoreFailure( what, error ) {
		if ( 'undefined' !== typeof window && window.console && 'function' === typeof window.console.warn ) {
			window.console.warn( 'RankKernel SEO: reading ' + what + ' failed.', error );
		}
	}

	// Latched when a store read fails with the editor present, meaning a
	// real failure rather than early initialization. Unlike the silent
	// defaults, the latch survives to render so the panel can say the
	// content could not be read instead of scoring empty fields. A reload
	// or a successful write clears it.
	var storeReadFailed = false;

	function markStoreUnreadable() {
		storeReadFailed = true;
	}

	// Guard the schema JSON import before FileReader pulls the whole file
	// into memory. A file without a numeric size is left to the read path.
	function schemaImportTooLarge( file ) {
		return Boolean( file ) && 'number' === typeof file.size && file.size > MAX_IMPORT_BYTES;
	}

	// Tab button: icon only while inactive, icon plus text label while
	// active. The accessible name never depends on the visible label.
	function TabButton( props ) {
		return el(
			'button',
			{
				type: 'button',
				role: 'tab',
				id: props.id,
				'aria-selected': props.selected ? 'true' : 'false',
				'aria-controls': props.panelId,
				'aria-label': props.label,
				title: props.selected ? undefined : props.label,
				tabIndex: props.selected ? 0 : -1,
				className: 'rk-meta-tab' + ( props.selected ? ' is-active' : '' ),
				onClick: props.onSelect
			},
			el( 'span', { className: 'rk-icon rk-meta-tab-icon', 'aria-hidden': 'true' }, props.icon ),
			props.selected ? el( 'span', { className: 'rk-meta-tab-label', 'aria-hidden': 'true' }, props.label ) : null
		);
	}

	// State badge: text plus a shape marker, never colour alone.
	function StateBadge( props ) {
		var state = props.invalid ? 'invalid' : ( props.inherited ? 'inherited' : 'custom' );
		var text = props.invalid ? __( 'Invalid', 'rankkernel' ) : ( props.inherited ? __( 'Inherited', 'rankkernel' ) : __( 'Custom', 'rankkernel' ) );
		return el(
			'span',
			{
				className: 'rk-meta-badge' + ( props.invalid ? ' rk-is-invalid' : ( props.inherited ? ' rk-is-inherited' : ' rk-is-custom' ) ),
				'data-rk-state': state
			},
			text,
			props.modified ? el( 'span', { className: 'screen-reader-text' }, __( 'Modified from template', 'rankkernel' ) ) : null
		);
	}

	// Thin progress meter under the control.
	function FieldMeter( props ) {
		var status = counterStatus( String( props.text || '' ).length, props.limit );
		var chars = String( props.text || '' ).length;
		var pct = props.limit > 0 ? Math.min( 100, Math.round( ( chars / props.limit ) * 100 ) ) : 0;
		var tone = 'ok' === status ? 'rk-is-ok' : ( 'warn' === status ? 'rk-is-warn' : 'rk-is-over' );
		return el(
			'div',
			{ className: 'rk-count-bar', role: 'presentation' },
			el( 'div', {
				className: 'rk-count-fill ' + tone,
				'data-rk-state': status,
				style: { width: pct + '%' }
			} )
		);
	}

	function FieldReset( props ) {
		var disabled = true === props.disabled;
		return el(
			'button',
			{
				type: 'button',
				className: 'button button-small rk-reset rk-field-reset' + ( disabled ? ' is-disabled' : '' ),
				disabled: disabled,
				'aria-disabled': disabled ? 'true' : 'false',
				'aria-label': ( disabled
					? __( 'Using template value', 'rankkernel' )
					: __( 'Remove post-level override', 'rankkernel' ) ) + ': ' + props.label,
				title: disabled ? __( 'Using template value', 'rankkernel' ) : __( 'Remove post-level override', 'rankkernel' ),
				onClick: props.onReset
			},
			__( 'Reset', 'rankkernel' )
		);
	}

	// Collapsible section, collapsed by default. `leadChevron` puts the
	// chevron before the title (content analysis); the default keeps it
	// trailing (schema-style sections).
	function Collapsible( props ) {
		var openState = useState( false );
		var open = openState[ 0 ];
		var setOpen = openState[ 1 ];
		var bodyId = props.bodyId || ( 'rk-collapsible-' + Math.random().toString( 36 ).slice( 2, 8 ) );
		return el(
			'div',
			{
				className: 'rk-collapsible' + ( open ? ' is-open' : '' ) + ( props.leadChevron ? ' rk-collapsible-lead' : '' )
			},
			el(
				'button',
				{
					type: 'button',
					className: 'rk-collapsible-summary',
					'aria-expanded': open ? 'true' : 'false',
					'aria-controls': bodyId,
					onClick: function () { setOpen( ! open ); }
				},
				el( 'span', { className: 'rk-collapsible-title' }, props.title ),
				el( 'span', { className: 'rk-icon rk-collapsible-chevron', 'aria-hidden': 'true' }, 'expand_more' )
			),
			open ? el( 'div', { className: 'rk-collapsible-body', id: bodyId }, props.children ) : null
		);
	}

	// Token picker: searchable, keyboard navigable, visually grouped, kept
	// inside the sidebar. Only lists tokens present in tokenLabels and
	// never invents a token value.
	function TokenPicker( props ) {
		var tokens = Object.keys( tokenLabels );
		var openState = useState( false );
		var open = openState[ 0 ];
		var setOpen = openState[ 1 ];
		var queryState = useState( '' );
		var query = queryState[ 0 ];
		var setQuery = queryState[ 1 ];
		var activeState = useState( 0 );
		var activeIndex = activeState[ 0 ];
		var setActiveIndex = activeState[ 1 ];
		var rootRef = useRef( null );

		var q = String( query || '' ).toLowerCase();
		var filtered = tokens.filter( function ( token ) {
			if ( '' === q ) {
				return true;
			}
			var label = String( tokenLabels[ token ] || '' ).toLowerCase();
			return token.toLowerCase().indexOf( q ) >= 0 || label.indexOf( q ) >= 0;
		} );

		var groups = {};
		var groupOrder = [];
		filtered.forEach( function ( token ) {
			var name = tokenGroupName( token );
			if ( ! groups[ name ] ) {
				groups[ name ] = [];
				groupOrder.push( name );
			}
			groups[ name ].push( token );
		} );

		function closeAndRefocus() {
			setOpen( false );
			setQuery( '' );
			setActiveIndex( 0 );
			refocusTokenField( props.inputId );
		}

		function insert( token ) {
			props.onInsert( token );
			closeAndRefocus();
		}

		useEffect( function () {
			if ( ! open ) {
				return undefined;
			}
			function onDown( event ) {
				if ( rootRef.current && rootRef.current.contains && rootRef.current.contains( event.target ) ) {
					return;
				}
				setOpen( false );
				setQuery( '' );
				setActiveIndex( 0 );
			}
			function onKey( event ) {
				if ( 'Escape' === event.key ) {
					setOpen( false );
					setQuery( '' );
					setActiveIndex( 0 );
				}
			}
			document.addEventListener( 'mousedown', onDown );
			document.addEventListener( 'keydown', onKey );
			return function () {
				document.removeEventListener( 'mousedown', onDown );
				document.removeEventListener( 'keydown', onKey );
			};
		}, [ open ] );

		if ( ! tokens.length ) {
			return el( 'p', { className: 'description' }, __( 'No tokens available for this post type.', 'rankkernel' ) );
		}

		function onListKey( event ) {
			if ( 'ArrowDown' === event.key ) {
				event.preventDefault();
				setActiveIndex( filtered.length ? ( activeIndex + 1 ) % filtered.length : 0 );
			} else if ( 'ArrowUp' === event.key ) {
				event.preventDefault();
				setActiveIndex( filtered.length ? ( activeIndex - 1 + filtered.length ) % filtered.length : 0 );
			} else if ( 'Enter' === event.key ) {
				event.preventDefault();
				if ( filtered[ activeIndex ] ) {
					insert( filtered[ activeIndex ] );
				}
			} else if ( 'Escape' === event.key ) {
				event.preventDefault();
				closeAndRefocus();
			}
		}

		var flatIndex = -1;

		return el(
			'div',
			{ className: 'rk-meta-tokens rk-field-tokens', ref: rootRef },
			el(
				'button',
				{
					type: 'button',
					className: 'button button-small rk-token-toggle',
					'aria-expanded': open ? 'true' : 'false',
					'aria-controls': props.listId,
					'aria-label': __( 'Insert token', 'rankkernel' ) + ': ' + props.fieldLabel,
					title: __( 'Insert token', 'rankkernel' ),
					onClick: function () {
						if ( open ) {
							closeAndRefocus();
							return;
						}
						setQuery( '' );
						setActiveIndex( 0 );
						setOpen( true );
					},
					onKeyDown: function ( event ) {
						if ( open && 'Escape' === event.key ) {
							event.preventDefault();
							event.stopPropagation();
							closeAndRefocus();
						}
					}
				},
				el( 'span', { className: 'dashicons dashicons-plus-alt', 'aria-hidden': 'true' } ),
				el( 'span', null, __( 'Token', 'rankkernel' ) )
			),
			open ? el(
				'div',
				{ className: 'rk-token-pop', role: 'group', id: props.listId, 'aria-label': __( 'Insert token', 'rankkernel' ) },
				el( 'input', {
					type: 'search',
					className: 'rk-token-search',
					placeholder: __( 'Search tokens…', 'rankkernel' ),
					'aria-label': __( 'Search tokens', 'rankkernel' ),
					value: query,
					onChange: function ( next ) {
						setQuery( next );
						setActiveIndex( 0 );
					},
					onKeyDown: onListKey
				} ),
				el( 'p', { className: 'description rk-token-help' }, __( 'Tokens insert at the cursor and update the preview.', 'rankkernel' ) ),
				filtered.length ? groupOrder.map( function ( name ) {
					return el(
						'div',
						{ className: 'rk-token-group', key: name },
						el( 'p', { className: 'rk-token-group-label', 'aria-hidden': 'true' }, tokenGroupLabel( name ) ),
						groups[ name ].map( function ( token ) {
							flatIndex++;
							var mine = flatIndex;
							var readable = tokenLabels[ token ] || token;
							return el(
								'button',
								{
									key: token,
									type: 'button',
									className: 'button button-small rk-token-row' + ( mine === activeIndex ? ' rk-token-active' : '' ),
									'aria-current': mine === activeIndex ? 'true' : 'false',
									title: token + ' ' + readable,
									'aria-label': __( 'Insert token', 'rankkernel' ) + ' ' + token + ', ' + readable,
									onMouseEnter: function () { setActiveIndex( mine ); },
									onFocus: function () { setActiveIndex( mine ); },
									onKeyDown: onListKey,
									onClick: function () {
										insert( token );
									}
								},
								el( 'span', { className: 'rk-token-name' }, token ),
								el( 'span', { className: 'rk-token-desc', 'aria-hidden': 'true' }, readable )
							);
						} )
					);
				} ) : el( 'p', { className: 'description' }, __( 'No tokens match your search.', 'rankkernel' ) ),
				el( 'button', {
					type: 'button',
					className: 'button button-small rk-token-close',
					'aria-label': __( 'Close token picker', 'rankkernel' ),
					onClick: closeAndRefocus
				}, __( 'Close', 'rankkernel' ) )
			) : null
		);
	}

	function siteMark() {
		var name = String( cfg.siteName || cfg.siteUrl || '' );
		if ( cfg.siteIconUrl ) {
			return el( 'img', { className: 'rk-serp-mark', src: cfg.siteIconUrl, alt: '' } );
		}
		return el( 'span', { className: 'rk-serp-mark rk-serp-letter', 'aria-hidden': 'true' }, name ? name.charAt( 0 ).toUpperCase() : 'R' );
	}

	function DeviceSwitch( props ) {
		var desktopRef = useRef( null );
		var mobileRef = useRef( null );
		function focusDevice( device ) {
			var node = 'mobile' === device ? mobileRef.current : desktopRef.current;
			if ( node && node.focus ) {
				node.focus();
			}
		}
		function onSwitchKey( event ) {
			if ( 'ArrowRight' === event.key || 'ArrowLeft' === event.key ) {
				event.preventDefault();
				var next = 'mobile' === props.device ? 'desktop' : 'mobile';
				props.onDevice( next );
				focusDevice( next );
			}
		}
		return el(
			'div',
			{ className: 'rk-meta-serp-tools', role: 'group', 'aria-label': props.label || __( 'Preview width', 'rankkernel' ) },
			el( 'button', {
				type: 'button',
				ref: desktopRef,
				className: 'button button-small' + ( 'desktop' === props.device ? ' is-active' : '' ),
				'aria-pressed': 'desktop' === props.device ? 'true' : 'false',
				tabIndex: 'desktop' === props.device ? 0 : -1,
				onClick: function () { props.onDevice( 'desktop' ); },
				onKeyDown: onSwitchKey
			}, __( 'Desktop', 'rankkernel' ) ),
			el( 'button', {
				type: 'button',
				ref: mobileRef,
				className: 'button button-small' + ( 'mobile' === props.device ? ' is-active' : '' ),
				'aria-pressed': 'mobile' === props.device ? 'true' : 'false',
				tabIndex: 'mobile' === props.device ? 0 : -1,
				onClick: function () { props.onDevice( 'mobile' ); },
				onKeyDown: onSwitchKey
			}, __( 'Mobile', 'rankkernel' ) )
		);
	}

	// One coherent search preview: header row with the title and the
	// device switch, the preview surface, then the note and the
	// Edit Snippet action. Compact for a roughly 280px sidebar.
	function SerpPreview( props ) {
		var titleEff = effectiveValue( props.title, 'title' );
		var descEff = effectiveValue( props.description, 'description' );
		var isMobile = 'mobile' === props.device;
		return el(
			'section',
			{ className: 'rk-serp-block', 'aria-labelledby': props.headingId },
			el(
				'div',
				{ className: 'rk-serp-head' },
				el( 'h3', { className: 'rk-serp-heading', id: props.headingId }, __( 'Search Preview', 'rankkernel' ) ),
				el( DeviceSwitch, { device: props.device, onDevice: props.onDevice } )
			),
			el(
				'div',
				{ className: 'rk-meta-serp rk-serp' + ( isMobile ? ' rk-is-mobile' : ' rk-is-desktop' ) },
				el(
					'div',
					{ className: 'rk-serp-row' },
					siteMark(),
					el(
						'div',
						{ className: 'rk-serp-id' },
						el( 'p', { className: 'rk-meta-serp-site' }, cfg.siteName || cfg.siteUrl || '' ),
						el( 'p', { className: 'rk-meta-serp-url' }, shortUrl( props.url || cfg.permalink || cfg.homeUrl || '' ) )
					)
				),
				el( 'p', { className: 'rk-meta-serp-title' }, titleEff.text || __( 'Untitled', 'rankkernel' ) ),
				el( 'p', { className: 'rk-meta-serp-desc' }, descEff.text || '' ),
				props.noindex ? el( 'p', { className: 'rk-serp-noindex', role: 'status' }, __( 'Noindex is on: this post is hidden from search results.', 'rankkernel' ) ) : null
			),
			el( 'p', { className: 'description rk-serp-note' }, __( 'Preview is approximate, not exact search rendering.', 'rankkernel' ) ),
			props.onEdit ? el(
				'div',
				{ className: 'rk-serp-foot' },
				el(
					'button',
					{
						type: 'button',
						className: 'button button-secondary rk-preview-open',
						'aria-label': __( 'Edit Snippet', 'rankkernel' ),
						onClick: props.onEdit
					},
					el( 'span', { className: 'rk-icon rk-icon-sm', 'aria-hidden': 'true' }, 'auto_fix_high' ),
					el( 'span', null, __( 'Edit Snippet', 'rankkernel' ) )
				)
			) : null
		);
	}

	/**
	 * Resolve one network preview through the shared resolver.
	 *
	 * The Open Graph view never falls back to a Twitter specific image; the
	 * Twitter view follows its own attachment and then the resolved OG image.
	 * The featured image is passed by id only, so a stale localized URL is
	 * never reused after the editor state changes.
	 */
	function resolveSocialPreviewFor( props ) {
		var og = props.meta.og || {};
		var tw = props.meta.twitter || {};

		if ( 'function' !== typeof shared.resolveSocialPreview ) {
			return { ogImage: '', twitterImage: '', card: 'summary' };
		}

		return shared.resolveSocialPreview(
			{
				ogImage: og.image || '',
				ogImageId: og.image_id || 0,
				twImage: tw.image || '',
				twImageId: tw.image_id || 0,
				twCard: tw.card || '',
				featuredId: props.featuredMediaId || 0,
				featuredImage: props.featuredImage || null
			},
			defaults
		);
	}

	// Social preview card, driven by the active network the caller picks.
	// Each platform keeps its own chrome: Facebook shows the page source
	// line above a wide image, title, description and bare host; Twitter
	// shows a profile row with a small thumbnail beside it, then title,
	// host and description.
	function SocialPreview( props ) {
		var titleEff = effectiveValue( props.title, 'title' );
		var generalDesc = 'function' === typeof shared.resolveSocialDescription
			? shared.resolveSocialDescription( props.description, String( templates.description || '' ) )
			: effectiveValue( props.description, 'description' ).text;
		var isTwitter = 'twitter' === props.network;
		var og = props.meta.og || {};
		var tw = props.meta.twitter || {};
		var title = isTwitter
			? ( ! isEmpty( tw.title ) ? tw.title : ( ! isEmpty( og.title ) ? og.title : titleEff.text ) )
			: ( ! isEmpty( og.title ) ? og.title : titleEff.text );
		var desc = isTwitter
			? ( ! isEmpty( tw.description ) ? tw.description : ( ! isEmpty( og.description ) ? og.description : generalDesc ) )
			: ( ! isEmpty( og.description ) ? og.description : generalDesc );
		var preview = resolveSocialPreviewFor( props );
		var image = isTwitter ? preview.twitterImage : preview.ogImage;
		var card = isTwitter ? preview.card : 'summary_large_image';
		var compact = isTwitter && 'summary' === card;
		var site = cfg.siteName || cfg.siteUrl || '';
		var host = hostOnly( props.url || cfg.permalink || cfg.homeUrl || '' );
		var noImage = el( 'p', { className: 'description rk-social-noimage' }, __( 'No image', 'rankkernel' ) );
		if ( isTwitter ) {
			return el(
				'div',
				{ className: 'rk-meta-social rk-social rk-social-twitter' + ( compact ? ' rk-is-compact' : '' ) },
				el(
					'div',
					{ className: 'rk-social-profile' },
					siteMark(),
					el(
						'div',
						{ className: 'rk-social-id' },
						el( 'p', { className: 'rk-social-name' }, site || __( 'Site', 'rankkernel' ) ),
						el( 'p', { className: 'description rk-social-card' }, 'summary' === card ? __( 'Small image card', 'rankkernel' ) : __( 'Large image card', 'rankkernel' ) )
					),
					image ? el( 'img', { className: 'rk-meta-social-image rk-social-thumb', src: image, alt: '' } ) : noImage
				),
				el(
					'div',
					{ className: 'rk-meta-social-body' },
					el( 'p', { className: 'rk-meta-social-title' }, title || __( 'Untitled', 'rankkernel' ) ),
					el( 'p', { className: 'rk-meta-social-site' }, host ),
					el( 'p', { className: 'rk-meta-social-desc' }, desc || '' )
				)
			);
		}
		return el(
			'div',
			{ className: 'rk-meta-social rk-social rk-social-facebook' },
			el( 'p', { className: 'rk-social-source' }, site || __( 'Site', 'rankkernel' ) ),
			image ? el( 'img', { className: 'rk-meta-social-image rk-social-image', src: image, alt: '' } ) : noImage,
			el(
				'div',
				{ className: 'rk-meta-social-body' },
				el( 'p', { className: 'rk-meta-social-title' }, title || __( 'Untitled', 'rankkernel' ) ),
				el( 'p', { className: 'rk-meta-social-desc' }, desc || '' ),
				el( 'p', { className: 'rk-meta-social-site' }, host )
			)
		);
	}

	// Social image control: thumbnail, select/replace/remove through
	// wp.media, checking state while dimensions resolve, a too-small
	// warning under the minimum, and an invalid warning when the file
	// cannot load. Guidance carries the recommended and minimum sizes.
	function SocialImageControl( props ) {
		var Spinner = components.Spinner;
		var Notice = components.Notice;
		var current = props.current || { image: '', image_id: 0 };
		var checkState = useState( { status: 'idle', width: 0, height: 0 } );
		var check = checkState[ 0 ];
		var setCheck = checkState[ 1 ];
		var failedState = useState( '' );
		var failed = failedState[ 0 ];
		var setFailed = failedState[ 1 ];

		useEffect( function () {
			if ( isEmpty( current.image ) ) {
				setCheck( { status: 'idle', width: 0, height: 0 } );
				return undefined;
			}
			var cancelled = false;
			setCheck( { status: 'checking', width: 0, height: 0 } );
			var probe = new Image();
			var probeTimer = window.setTimeout( function () {
				if ( cancelled ) {
					return;
				}
				cancelled = true;
				probe.src = '';
				setCheck( { status: 'error', width: 0, height: 0 } );
			}, 10000 );
			probe.onload = function () {
				if ( cancelled ) {
					return;
				}
				cancelled = true;
				window.clearTimeout( probeTimer );
				var w = probe.naturalWidth || 0;
				var h = probe.naturalHeight || 0;
				if ( w > 0 && ( w < SOCIAL_MIN_W || h < SOCIAL_MIN_H ) ) {
					setCheck( { status: 'small', width: w, height: h } );
					return;
				}
				setCheck( { status: 'ok', width: w, height: h } );
			};
			probe.onerror = function () {
				if ( cancelled ) {
					return;
				}
				cancelled = true;
				window.clearTimeout( probeTimer );
				setCheck( { status: 'error', width: 0, height: 0 } );
			};
			probe.src = current.image;
			return function () {
				cancelled = true;
				window.clearTimeout( probeTimer );
			};
		}, [ current.image ] );

		var labelId = props.idPrefix + '-label';
		var checking = 'checking' === check.status;
		var tooSmall = 'small' === check.status;
		var invalid = 'error' === check.status;
		var empty = isEmpty( current.image );
		/* translators: 1: minimum image width in pixels, 2: minimum image height in pixels, 3: actual image width in pixels, 4: actual image height in pixels. */
		var smallNotice = sprintf( __( 'This image is smaller than the minimum %1$dx%2$d (%3$dx%4$d).', 'rankkernel' ), SOCIAL_MIN_W, SOCIAL_MIN_H, check.width, check.height );

		return el(
			'div',
			{ className: 'rk-meta-field rk-field rk-image-field' + ( invalid ? ' is-invalid' : '' ) },
			el(
				'div',
				{ className: 'rk-meta-field-head rk-field-head' },
				el( 'span', { className: 'rk-meta-field-label rk-field-label', id: labelId }, props.label ),
				current.image && ! checking && ! invalid ? el( StateBadge, { inherited: false } ) : null
			),
			empty ? el(
				'div',
				{ className: 'rk-thumb-empty', role: 'presentation' },
				el( 'span', { className: 'dashicons dashicons-format-image', 'aria-hidden': 'true' } ),
				el( 'span', null, __( 'No image', 'rankkernel' ) )
			) : el(
				'div',
				{ className: 'rk-thumb-wrap' + ( checking ? ' rk-is-checking' : '' ) },
				el( 'img', { className: 'rk-meta-thumb rk-thumb', src: current.image, alt: '' } ),
				checking ? el(
					'p',
					{ className: 'description rk-thumb-loading', role: 'status' },
					Spinner ? el( Spinner, null ) : null,
					el( 'span', null, __( 'Checking image…', 'rankkernel' ) )
				) : null
			),
			invalid ? el( 'p', { className: 'rk-error', role: 'alert' }, __( 'This image cannot be loaded. Select a different file.', 'rankkernel' ) ) : null,
			tooSmall ? ( Notice ? el(
				Notice,
				{ status: 'warning', isDismissible: false, className: 'rk-image-notice' },
				smallNotice
			) : el(
				'p',
				{ className: 'rk-warn', role: 'status' },
				smallNotice
			) ) : null,
			failed ? el( 'p', { className: 'rk-error', role: 'alert' }, failed ) : null,
			el(
				'div',
				{ className: 'rk-meta-row-actions', role: 'group', 'aria-labelledby': labelId },
				el( 'button', {
					type: 'button',
					className: 'button button-small',
					disabled: ! props.mediaAvailable,
					'aria-label': ( current.image ? __( 'Replace image', 'rankkernel' ) : props.selectLabel ) + ': ' + props.label,
					onClick: function () {
						setFailed( '' );
						var opened = false;
						try {
							opened = pickImage( props.onPick, function () {
								setFailed( __( 'Could not load the selected image. Try a different file.', 'rankkernel' ) );
							} );
						} catch ( e ) {
							opened = false;
						}
						if ( ! opened ) {
							setFailed( __( 'Could not open the media library. Try again.', 'rankkernel' ) );
						}
					}
				}, current.image ? __( 'Replace image', 'rankkernel' ) : props.selectLabel ),
				current.image ? el( 'button', {
					type: 'button',
					className: 'button button-small',
					'aria-label': __( 'Remove image', 'rankkernel' ) + ': ' + props.label,
					onClick: props.onRemove
				}, __( 'Remove', 'rankkernel' ) ) : null
			),
			props.mediaAvailable ? null : el( 'p', { className: 'description' }, __( 'The media library is unavailable here, image selection is disabled.', 'rankkernel' ) ),
			el( 'p', { className: 'description' }, __( 'Recommended 1200x630, minimum 600x315.', 'rankkernel' ) )
		);
	}

	function RadioPair( props ) {
		return el(
			'fieldset',
			{ className: 'rk-meta-field rk-field rk-field-flat rk-radio-pair' },
			el( 'legend', null, props.legend ),
			el(
				'div',
				{ className: 'rk-radio-options' },
				props.options.map( function ( option ) {
					var id = props.name + '-' + option.value;
					var checked = props.value === option.value;
					return el(
						'label',
						{ key: option.value, className: 'rk-radio' + ( checked ? ' rk-is-checked' : '' ), htmlFor: id },
						el( 'input', {
							type: 'radio',
							id: id,
							name: props.name,
							value: option.value,
							checked: checked,
							onChange: function () { props.onChange( option.value ); }
						} ),
						option.label
					);
				} )
			),
			props.hint ? el( 'p', { className: 'description' }, props.hint ) : null
		);
	}

	// Checkbox row: native input styled as the design square, label text
	// beside it, state carried by the input itself for assistive tech.
	function CheckRow( props ) {
		return el(
			'div',
			{ className: 'rk-check-row' },
			el(
				'label',
				{ className: 'rk-check', htmlFor: props.id },
				el( 'input', {
					type: 'checkbox',
					id: props.id,
					className: 'rk-check-input',
					checked: props.checked,
					disabled: props.disabled,
					onChange: function ( event ) { props.onChange( event.target.checked ); }
				} ),
				el( 'span', { className: 'rk-check-box', 'aria-hidden': 'true' } ),
				el( 'span', { className: 'rk-check-label' }, props.label )
			)
		);
	}

	// Select field: native select with the design chevron, label above and
	// an optional help line below.
	function SelectRow( props ) {
		var id = props.id;
		var helpId = props.describedBy ? id + '-help' : null;
		var noteId = props.describedBy && props.note ? id + '-note' : null;
		var describedBy = [ helpId, noteId ].filter( Boolean ).join( ' ' ) || null;
		return el(
			'div',
			{ className: 'rk-select-field' },
			el( 'label', { className: 'rk-field-label rk-select-label', htmlFor: id }, props.label ),
			el(
				'div',
				{ className: 'rk-select-wrap' },
				el(
					'select',
					{
						id: id,
						className: 'rk-select',
						value: props.value,
						disabled: props.disabled,
						'aria-describedby': describedBy,
						onChange: function ( event ) { props.onChange( event.target.value ); }
					},
					props.options.map( function ( option ) {
						return el( 'option', { key: option.value, value: option.value }, option.label );
					} )
				),
				el( 'span', { className: 'rk-icon rk-select-chevron', 'aria-hidden': 'true' }, 'expand_more' )
			),
			props.help ? el( 'p', { className: 'description', id: helpId }, props.help ) : null,
			props.note ? el( 'p', { className: 'description rk-select-note', id: noteId }, props.note ) : null
		);
	}

	function pickImage( onPick, onFail ) {
		try {
			if ( ! window.wp || ! window.wp.media ) {
				return false;
			}
			var frame = window.wp.media( {
				title: __( 'Select preview image', 'rankkernel' ),
				button: { text: __( 'Use this image', 'rankkernel' ) },
				multiple: false
			} );
			frame.on( 'select', function () {
				try {
					var attachment = frame.state().get( 'selection' ).first();
					if ( ! attachment ) {
						return;
					}
				var json = attachment.toJSON();
				var src = ( json.sizes && json.sizes.full && json.sizes.full.url ) || json.url || '';
				if ( '' === String( src ).trim() || ( ! /^https?:\/\//i.test( src ) && '/' !== String( src ).charAt( 0 ) ) ) {
					if ( onFail ) {
						onFail();
					}
					return;
				}
				onPick( src, json.id || 0 );
				} catch ( e ) {
					if ( onFail ) {
						onFail();
					}
				}
			} );
			frame.open();
			return true;
		} catch ( e ) {
			if ( onFail ) {
				onFail();
			}
			return false;
		}
	}

	function downloadJson( filename, data ) {
		try {
			var blob = new Blob( [ JSON.stringify( data, null, 2 ) ], { type: 'application/json' } );
			var url = window.URL.createObjectURL( blob );
			var link = document.createElement( 'a' );
			link.href = url;
			link.download = filename;
			document.body.appendChild( link );
			link.click();
			document.body.removeChild( link );
			window.URL.revokeObjectURL( url );
		} catch ( e ) {
			return false;
		}

		return true;
	}

	// Preview snippet editor modal: an alternate editing surface over the
	// SAME metadata state the sidebar writes, never a second data model.
	// The title, description and reset controls below are the shared field
	// component bound to the same store paths, so every keystroke updates
	// the sidebar preview immediately.
	function PreviewModal( props ) {
		var Modal = components.Modal;
		var fallbackRef = useRef( null );
		var modalTabState = useState( props.initialTab || 'general' );
		var activeModalTab = modalTabState[ 0 ];
		var setActiveModalTab = modalTabState[ 1 ];
		var titleText = __( 'Edit Snippet', 'rankkernel' );
		var previewUrl = props.url || shortUrl( cfg.permalink || cfg.homeUrl || '' );

		var modalTabs = [
			{ id: 'general', label: __( 'General', 'rankkernel' ), icon: 'search' },
			{ id: 'social', label: __( 'Social', 'rankkernel' ), icon: 'send' }
		];

		function fallbackKey( event ) {
			if ( 'Escape' === event.key ) {
				event.stopPropagation();
				props.onClose();
				return;
			}

			if ( 'Tab' !== event.key ) {
				return;
			}

			var root = fallbackRef && fallbackRef.current ? fallbackRef.current : null;

			if ( ! root || ! root.querySelectorAll ) {
				return;
			}

			var focusables = root.querySelectorAll(
				'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
			);
			var active = root.ownerDocument ? root.ownerDocument.activeElement : null;
			var target = cycleFocus( focusables, active, !! event.shiftKey );

			if ( target && target.focus ) {
				event.preventDefault();
				target.focus();
			}
		}

		function focusModalTab( id ) {
			try {
				var node = document.getElementById( 'rk-modal-tab-' + id );
				if ( node && node.focus ) {
					node.focus();
				}
			} catch ( e ) {
				// Focus is best effort; the active tab state still updates.
			}
		}

		function selectModalTab( id ) {
			setActiveModalTab( id );
			focusModalTab( id );
		}

		function onModalTabKey( event, index ) {
			if ( 'ArrowRight' === event.key || 'ArrowDown' === event.key ) {
				event.preventDefault();
				selectModalTab( modalTabs[ ( index + 1 ) % modalTabs.length ].id );
			} else if ( 'ArrowLeft' === event.key || 'ArrowUp' === event.key ) {
				event.preventDefault();
				selectModalTab( modalTabs[ ( index - 1 + modalTabs.length ) % modalTabs.length ].id );
			} else if ( 'Home' === event.key ) {
				event.preventDefault();
				selectModalTab( modalTabs[ 0 ].id );
			} else if ( 'End' === event.key ) {
				event.preventDefault();
				selectModalTab( modalTabs[ modalTabs.length - 1 ].id );
			}
		}

		useEffect( function () {
			var opener = null;

			try {
				opener = document.activeElement;
			} catch ( error ) {
				opener = null;
			}

			var root = fallbackRef && fallbackRef.current ? fallbackRef.current : null;

			if ( root ) {
				var close = root.querySelector ? root.querySelector( '.rk-modal-close' ) : null;

				if ( close && close.focus ) {
					close.focus();
				} else if ( root.focus ) {
					if ( ! root.hasAttribute( 'tabindex' ) ) {
						root.setAttribute( 'tabindex', '-1' );
					}

					root.focus();
				}
			}

			return function () {
				if ( opener && opener.focus ) {
					opener.focus();
				}
			};
		}, [] );

		var modalTabNav = el(
			'div',
			{ className: 'rk-modal-tabs', role: 'tablist', 'aria-label': __( 'Snippet Editor Sections', 'rankkernel' ) },
			modalTabs.map( function ( tab, index ) {
				var selected = activeModalTab === tab.id;
				return el(
					'button',
					{
						key: tab.id,
						type: 'button',
						role: 'tab',
						id: 'rk-modal-tab-' + tab.id,
						'data-rk-tab': tab.id,
						'aria-selected': selected ? 'true' : 'false',
						'aria-controls': selected ? 'rk-modal-panel-' + tab.id : undefined,
						'aria-label': tab.label,
						title: selected ? undefined : tab.label,
						tabIndex: selected ? 0 : -1,
						className: 'rk-modal-tab' + ( selected ? ' is-active' : '' ),
						onClick: function () { setActiveModalTab( tab.id ); },
						onKeyDown: function ( event ) { onModalTabKey( event, index ); }
					},
					el( 'span', { className: 'rk-icon rk-modal-tab-icon', 'aria-hidden': 'true' }, tab.icon ),
					el( 'span', { className: 'rk-modal-tab-label', 'aria-hidden': 'true' }, tab.label )
				);
			} )
		);

		// Every panel ends with the same strip naming the write path and how
		// to leave. The strip is informational only and owns no state.
		function autosaveNote( message ) {
			return el(
				'div',
				{ className: 'rk-modal-autosave' },
				el(
					'span',
					{ className: 'rk-modal-autosave-state' },
					el( 'span', { className: 'rk-modal-autosave-dot', 'aria-hidden': 'true' } ),
					el( 'span', null, message )
				),
				el( 'span', { className: 'rk-modal-autosave-dismiss' }, __( 'Dismiss via Escape or [ × ]', 'rankkernel' ) )
			);
		}

		var modalContent = null;
		if ( 'general' === activeModalTab ) {
			modalContent = el(
				'div',
				{ className: 'rk-modal-tab-panel rk-modal-panel-general', role: 'tabpanel', id: 'rk-modal-panel-general', 'aria-labelledby': 'rk-modal-tab-general', tabIndex: 0 },
				el( SerpPreview, {
					headingId: 'rk-modal-serp-heading',
					title: props.titleValue,
					description: props.descValue,
					device: props.device,
					onDevice: props.onDevice,
					noindex: props.noindex,
					url: props.url
				} ),
				el(
					'div',
					{ className: 'rk-modal-permalink rk-field' },
					el( 'label', { className: 'rk-field-label', htmlFor: 'rk-modal-permalink' }, __( 'Permalink', 'rankkernel' ) ),
					el( 'input', {
						type: 'text',
						id: 'rk-modal-permalink',
						className: 'rk-modal-permalink-input',
						value: previewUrl,
						readOnly: true,
						'aria-readonly': 'true'
					} ),
					el( 'p', { className: 'description' }, __( 'The address shown in the preview. Editing is not supported here.', 'rankkernel' ) )
				),
				props.titleField,
				props.descField,
				autosaveNote( __( 'Changes are applied to the editor. Save or update your post to publish them.', 'rankkernel' ) )
			);
		} else {
			modalContent = el(
				'div',
				{ className: 'rk-modal-tab-panel rk-modal-panel-social', role: 'tabpanel', id: 'rk-modal-panel-social', 'aria-labelledby': 'rk-modal-tab-social', tabIndex: 0 },
				el( 'h3', { className: 'rk-modal-social-heading', id: 'rk-modal-social-heading' }, __( 'Social Preview', 'rankkernel' ) ),
				props.socialContent,
				autosaveNote( __( 'Changes are applied to the editor. Save or update your post to publish them.', 'rankkernel' ) )
			);
		}

		var body = el(
			'div',
			{ className: 'rk-modal-body rk-meta' },
			modalTabNav,
			modalContent
		);

		if ( Modal ) {
			return el(
				Modal,
				{ title: titleText, onRequestClose: props.onClose, className: 'rk-preview-modal rk-meta' },
				body
			);
		}
		return el(
			'div',
			{ className: 'rk-modal-fallback-veil rk-meta', role: 'presentation', onClick: props.onClose },
			el(
				'div',
				{
					className: 'rk-modal-fallback',
					role: 'dialog',
					'aria-modal': 'true',
					'aria-label': titleText,
					ref: fallbackRef,
					onClick: function ( event ) { event.stopPropagation(); },
					onKeyDown: fallbackKey
				},
				el(
					'div',
					{ className: 'rk-modal-fallback-head' },
					el( 'h2', null, titleText ),
					el(
						'button',
						{ type: 'button', className: 'rk-modal-close', 'aria-label': __( 'Close', 'rankkernel' ), onClick: props.onClose },
						el( 'span', { className: 'rk-icon', 'aria-hidden': 'true' }, 'close' )
					)
				),
				body
			)
		);
	}

	// Keyword chips. Defined at module scope so a SidebarBody re-render
	// cannot hand React a new component type and remount the subtree.
	function FocusKeywordsInput( props ) {
		var keywords = Array.isArray( props.keywords ) ? props.keywords : [];
		var inputState = useState( '' );
		var inputValue = inputState[ 0 ];
		var setInputValue = inputState[ 1 ];

		function addKeyword( kw ) {
			var clean = String( kw || '' ).trim();
			if ( ! clean ) {
				return;
			}
			if ( keywords.indexOf( clean ) >= 0 ) {
				setInputValue( '' );
				return;
			}
			var next = keywords.concat( [ clean ] );
			props.onChange( next );
			setInputValue( '' );
		}

		// Removing index 0 drops the primary, so the first secondary is
		// promoted by the list shifting down. A post never keeps secondary
		// keywords without a primary.
		function removeKeyword( index ) {
			var next = keywords.filter( function ( _, i ) { return i !== index; } );
			props.onChange( next );
		}

		function handleKeyDown( event ) {
			if ( 'Enter' === event.key || ',' === event.key ) {
				event.preventDefault();
				addKeyword( inputValue );
			} else if ( 'Backspace' === event.key && ! inputValue && keywords.length > 0 ) {
				removeKeyword( keywords.length - 1 );
			}
		}

		return el(
			'div',
			{ className: 'rk-meta-field rk-field rk-field-flat rk-focus-keywords-field' },
			el(
				'div',
				{ className: 'rk-meta-field-head rk-field-head' },
				el( 'label', { className: 'rk-meta-field-label rk-field-label', htmlFor: 'rk-focus-kw-input' }, __( 'Focus Keyword', 'rankkernel' ) ),
				el(
					'span',
					{
						className: 'rk-icon rk-icon-sm rk-help-icon',
						role: 'img',
						'aria-label': __( 'Insert keywords you want to rank for.', 'rankkernel' ),
						title: __( 'Insert keywords you want to rank for.', 'rankkernel' )
					},
					'help'
				)
			),
			el(
				'div',
				{ className: 'rk-keywords-tagify' },
				keywords.map( function ( kw, idx ) {
					var isPrimary = 0 === idx;
					return el(
						'span',
						{ key: idx, className: 'rk-keyword-tag ' + ( isPrimary ? 'rk-keyword-primary' : 'rk-keyword-secondary' ) },
						isPrimary ? el( 'span', { className: 'rk-keyword-star', 'aria-hidden': 'true' }, '★' ) : null,
						el( 'span', { className: 'screen-reader-text' }, isPrimary ? __( 'Primary keyword: ', 'rankkernel' ) : __( 'Secondary keyword: ', 'rankkernel' ) ),
						el( 'span', { className: 'rk-keyword-tag-text' }, kw ),
						el(
							'button',
							{
								type: 'button',
								className: 'rk-keyword-tag-remove',
								'aria-label': __( 'Remove keyword', 'rankkernel' ) + ': ' + kw,
								onClick: function () { removeKeyword( idx ); }
							},
							'×'
						)
					);
				} ),
				el( 'input', {
					id: 'rk-focus-kw-input',
					type: 'text',
					className: 'rk-keywords-input',
					placeholder: keywords.length === 0 ? __( 'e.g. SEO plugin, WordPress', 'rankkernel' ) : '',
					value: inputValue,
					onChange: function ( e ) { setInputValue( e.target.value ); },
					onKeyDown: handleKeyDown,
					onBlur: function () { addKeyword( inputValue ); }
				} )
			),
			el( 'p', { className: 'description' }, __( 'The first keyword is the primary one. Every later keyword is a secondary keyword.', 'rankkernel' ) )
		);
	}

	// Live draft checklist and score. This component owns the local scoring,
	// so it must keep one identity across parent renders. Defined inside
	// SidebarBody it would be a new function on every parent render, React
	// would remount it, the run would repeat, and the score it reports would
	// re-render the parent into the same loop.
	function ContentAnalysisChecklist( props ) {
		var path = cfg.analysis && cfg.analysis.path ? cfg.analysis.path : '';
		var engine = window.RankKernelAnalysis || {};
		var analyzer = engine.Analyzer || null;
		var bridge = engine.EditorBridge || null;
		var keywords = Array.isArray( props.keywords ) ? props.keywords : [];
		var keywordKey = keywords.join( '|' );

		// One primitive per subscription, so a change to an unrelated slice
		// returns the same string and React bails out of the re-render.
		var title = useSelect( function ( select ) {
			var editor = null;

			try {
				editor = select( 'core/editor' );
			} catch ( e ) {
				return '';
			}

			try {
				return editor && editor.getEditedPostAttribute ? ( editor.getEditedPostAttribute( 'title' ) || '' ) : '';
			} catch ( e ) {
				logStoreFailure( 'the post title', e );
				markStoreUnreadable();
				return '';
			}
		}, [] );
		var slug = useSelect( function ( select ) {
			var editor = null;

			try {
				editor = select( 'core/editor' );
			} catch ( e ) {
				return '';
			}

			try {
				return editor && editor.getEditedPostAttribute ? ( editor.getEditedPostAttribute( 'slug' ) || '' ) : '';
			} catch ( e ) {
				logStoreFailure( 'the post slug', e );
				markStoreUnreadable();
				return '';
			}
		}, [] );
		var content = useSelect( function ( select ) {
			var editor = null;

			try {
				editor = select( 'core/editor' );
			} catch ( e ) {
				return '';
			}

			try {
				return editor && editor.getEditedPostAttribute ? ( editor.getEditedPostAttribute( 'content' ) || '' ) : '';
			} catch ( e ) {
				logStoreFailure( 'the post content', e );
				markStoreUnreadable();
				return '';
			}
		}, [] );

		var description = 'string' === typeof props.description ? props.description : '';
		var signature = bridge ? bridge.signature( bridge.buildInput( { title: title, description: description, slug: slug, content: content, keywords: keywords }, cfg ) ) : '';

		var resultState = useState( null );
		var result = resultState[ 0 ];
		var setResult = resultState[ 1 ];
		var errorState = useState( '' );
		var error = errorState[ 0 ];
		var setError = errorState[ 1 ];
		var selectedState = useState( 0 );
		var selected = selectedState[ 0 ];
		var setSelected = selectedState[ 1 ];
		var lastSignature = useRef( null );

		var liveScore = result && 'number' === typeof result.score ? result.score : null;
		var liveBand = result ? result.band : null;

		// The upward report runs in an effect, never during render. A fresh
		// object each render would keep the parent update from bailing out,
		// so the child would report again on every parent render in a loop.
		useEffect( function () {
			if ( typeof props.onScore !== 'function' || null === liveScore ) {
				return undefined;
			}
			props.onScore( { score: liveScore, band: liveBand } );
			return undefined;
		}, [ liveScore, liveBand ] );

		useEffect( function () {
			if ( ! path || ! analyzer || ! bridge || '' === keywordKey ) {
				lastSignature.current = null;
				setResult( null );
				setError( '' );
				if ( typeof props.onScore === 'function' ) { props.onScore( null ); }
				return undefined;
			}

			// Identical inputs never re-score.
			if ( ! bridge.shouldRun( lastSignature.current, signature ) ) {
				return undefined;
			}

			// The run is debounced. The cleanup clears the pending timer and
			// flags the run cancelled, so a stale run never sets state. A
			// synchronous local run cannot be aborted halfway, so the timer
			// and the flag are the whole cancellation story.
			var cancelled = false;
			var timer = window.setTimeout( function () {
				if ( cancelled ) {
					return;
				}

				var input = bridge.buildInput( { title: title, description: description, slug: slug, content: content, keywords: keywords }, cfg );
				lastSignature.current = bridge.signature( input );

				try {
					setError( '' );
					setResult( analyzer.analyze( input, { translate: analyseText, stripAccents: true } ) );
				} catch ( e ) {
					setResult( null );
					setError( __( 'The analysis could not be run. Try again.', 'rankkernel' ) );
				}
			}, ANALYSIS_DEBOUNCE_MS );

			return function () {
				cancelled = true;
				window.clearTimeout( timer );
			};
		}, [ path, signature, keywordKey, title, content, slug, description ] );

		if ( ! path ) {
			return null;
		}

		// The enqueue puts the engine beside this panel, so an absent engine
		// means its script failed to load. Render nothing rather than a
		// permanent loading message with no recovery.
		if ( ! analyzer || ! bridge ) {
			return null;
		}

		if ( '' === keywordKey ) {
			return el( 'p', { className: 'description' }, __( 'Add a focus keyword to run the content analysis.', 'rankkernel' ) );
		}

		// A failed store read would score empty fields and report a wrong
		// band, so the panel says so instead of scoring.
		if ( storeReadFailed ) {
			return el( 'p', { className: 'description rk-analysis-error', role: 'status' }, __( 'The post content could not be read, so the analysis cannot run. Reload the editor and try again.', 'rankkernel' ) );
		}

		if ( '' !== error ) {
			return el( 'p', { className: 'description rk-analysis-error', role: 'status' }, error );
		}

		if ( ! result ) {
			return el( 'p', { className: 'description', role: 'status' }, __( 'Analysing the current draft…', 'rankkernel' ) );
		}

		var keywordList = Array.isArray( result.keywords ) ? result.keywords : [];

		if ( selected >= keywordList.length ) {
			selected = 0;
		}

		var activeChecks = result.checks || [];
		if ( selected > 0 && keywordList[ selected ] ) {
			activeChecks = keywordList[ selected ].checks || [];
		}

		var checks = [];
		activeChecks.forEach( function ( check ) {
			if ( 'na' === check.status ) {
				return;
			}
			checks.push( {
				id: check.id,
				ok: 'pass' === check.status,
				status: check.status,
				label: check.message
			} );
		} );

		var score = typeof result.score === 'number' ? result.score : 0;
		var tone = bandClass( result.band );

		var selector = keywordList.length > 1 ? el(
			'div',
			{ className: 'rk-checklist-filter', role: 'group', 'aria-label': __( 'Filter checks by keyword', 'rankkernel' ) },
			keywordList.map( function ( kw, index ) {
				var isSelected = index === selected;
				return el(
					'button',
					{
						key: kw.keyword,
						type: 'button',
						className: 'button button-small' + ( isSelected ? ' is-active' : '' ),
						'aria-pressed': isSelected ? 'true' : 'false',
						onClick: function () { setSelected( index ); }
					},
					( kw.primary ? '★ ' : '' ) + kw.keyword
				);
			} )
		) : null;

		return el(
			Collapsible,
			{
				title: el(
					'span',
					{ className: 'rk-checklist-head-inner' },
					__( 'Content analysis', 'rankkernel' ),
					el( 'span', { className: 'rk-checklist-badge ' + tone }, score + ' / 100' )
				),
				bodyId: 'rk-seo-checklist-body',
				leadChevron: true
			},
			selector,
			el(
				'ul',
				{ className: 'rk-checklist-items' },
				checks.map( function ( check ) {
					return el(
						'li',
						{ key: check.id, className: 'rk-checklist-item ' + ( check.ok ? 'is-ok' : 'is-fail' ) },
						el( 'span', { className: 'rk-icon rk-checklist-icon', 'aria-hidden': 'true' }, check.ok ? 'check_circle' : 'cancel' ),
						el( 'span', { className: 'screen-reader-text' }, 'pass' === check.status ? __( 'Pass:', 'rankkernel' ) : __( 'Needs work:', 'rankkernel' ) ),
						el( 'span', { className: 'rk-checklist-label' }, check.label )
					);
				} )
			),
			el( 'p', { className: 'description rk-analysis-note' }, ANALYSIS_HONESTY )
		);
	}

	function RankKernelSidebar( props ) {
		var postId = useSelect( function ( select ) {
			var editor = null;

			try {
				editor = select( 'core/editor' );
			} catch ( e ) {
				return 0;
			}

			try {
				if ( editor && editor.getCurrentPostId ) {
					return editor.getCurrentPostId();
				}
			} catch ( e ) {
				logStoreFailure( 'the post id', e );
				markStoreUnreadable();
				return 0;
			}
			return 0;
		}, [] ) || cfg.postId || 0;

		// Remount per post so local drafts never leak across posts.
		return el( SidebarBody, { key: String( postId ), onScore: props.onScore } );
	}

	// Holds the live score so the sidebar icon can render it beside the mark.
	function SidebarRoot() {
		var scoreState = useState( null );
		var result = scoreState[ 0 ];
		var setResult = scoreState[ 1 ];

		return el(
			PluginSidebar,
			{
				name: SIDEBAR_NAME,
				title: __( 'RankKernel SEO', 'rankkernel' ),
				icon: el( ToolbarScore, {
					score: result ? result.score : null,
					tone: result ? bandClass( result.band ) : '',
					bandLabel: result ? bandLabel( result.band ) : ''
				} )
			},
			el( RankKernelSidebar, { onScore: setResult } )
		);
	}

	function primaryTermRestBase( slug, taxonomy ) {
		if ( taxonomy && 'string' === typeof taxonomy.rest_base && '' !== taxonomy.rest_base ) {
			return taxonomy.rest_base;
		}
		if ( 'category' === slug ) {
			return 'categories';
		}
		if ( 'post_tag' === slug ) {
			return 'tags';
		}
		return slug;
	}

	function PrimaryTermSelect( props ) {
		var taxonomy = props.taxonomy;
		var selected = props.selected;
		var onChange = props.onChange;
		var slug = taxonomy.slug;
		var taxRecord = useSelect( function ( select ) {
			try {
				var core = select( 'core' );
				return core && core.getTaxonomy ? core.getTaxonomy( slug ) : null;
			} catch ( e ) {
				return null;
			}
		}, [ slug ] );
		var taxFinished = useSelect( function ( select ) {
			try {
				var core = select( 'core' );
				return ! ( core && core.hasFinishedResolution ) || core.hasFinishedResolution( 'getTaxonomy', [ slug ] );
			} catch ( e ) {
				return true;
			}
		}, [ slug ] );
		var restBase = primaryTermRestBase( slug, taxRecord );
		var assignedIds = useSelect( function ( select ) {
			try {
				var editor = select( 'core/editor' );
				var value = editor && editor.getEditedPostAttribute ? editor.getEditedPostAttribute( restBase ) : null;
				if ( Array.isArray( value ) ) {
					return value.filter( function ( id ) { return 'number' === typeof id && id > 0; } );
				}
			} catch ( e ) {
				// Fall through to no assignments.
			}
			return [];
		}, [ restBase ] );
		var assignedKey = assignedIds.join( ',' );
		var termRecords = useSelect( function ( select ) {
			if ( 0 === assignedIds.length ) {
				return [];
			}
			try {
				var core = select( 'core' );
				var records = core && core.getEntityRecords ? core.getEntityRecords( 'taxonomy', slug, { include: assignedIds, per_page: 100, _fields: [ 'id', 'name' ] } ) : null;
				if ( Array.isArray( records ) ) {
					return records.filter( function ( record ) {
						return record && 'number' === typeof record.id && assignedIds.indexOf( record.id ) >= 0 && 'string' === typeof record.name;
					} );
				}
			} catch ( e ) {
				// Fall through to no records.
			}
			return null;
		}, [ slug, assignedKey ] );
		var recordsReady = Array.isArray( termRecords );
		var listedIds = recordsReady ? termRecords.map( function ( record ) { return record.id; } ) : [];
		var selectedRecord = useSelect( function ( select ) {
			if ( ! recordsReady || selected <= 0 || assignedIds.indexOf( selected ) < 0 || listedIds.indexOf( selected ) >= 0 ) {
				return null;
			}
			try {
				var core = select( 'core' );
				var record = core && core.getEntityRecord ? core.getEntityRecord( 'taxonomy', slug, selected ) : null;
				if ( record && 'number' === typeof record.id && 'string' === typeof record.name ) {
					return record;
				}
			} catch ( e ) {
				// Fall through to no single record.
			}
			return null;
		}, [ slug, recordsReady, selected, assignedKey ] );
		var displayIds = recordsReady ? termRecords.slice() : [];
		if ( selectedRecord && listedIds.indexOf( selectedRecord.id ) < 0 && assignedIds.indexOf( selectedRecord.id ) >= 0 ) {
			displayIds.push( selectedRecord );
		}
		var displayValue = assignedIds.indexOf( selected ) >= 0 ? selected : 0;
		if ( taxFinished && ! taxRecord ) {
			return null;
		}
		var options = [ { label: __( 'Automatic', 'rankkernel' ), value: 0 } ].concat(
			displayIds.sort( function ( a, b ) {
				return String( a.name ).localeCompare( String( b.name ) );
			} ).map( function ( record ) {
				return { label: record.name, value: record.id };
			} )
		);
		var readyNote = recordsReady
			? ( 0 === assignedIds.length ? __( 'Assign a term to this post first.', 'rankkernel' ) : __( 'Automatic keeps the current default.', 'rankkernel' ) )
			: __( 'Loading terms…', 'rankkernel' );
		return el( SelectRow, {
			id: 'rk-primary-term-' + slug,
			/* translators: %s: taxonomy label, e.g. Category. */
			label: sprintf( __( 'Primary %s', 'rankkernel' ), taxonomy.label ),
			help: __( 'Pick the representative term for breadcrumbs and the category name. Only terms already assigned to this post can be selected.', 'rankkernel' ),
			note: readyNote,
			describedBy: true,
			disabled: ! recordsReady || 0 === assignedIds.length,
			value: displayValue,
			options: options,
			onChange: function ( next ) {
				onChange( slug, parseInt( next, 10 ) || 0 );
			}
		} );
	}

	function PrimaryTermSection( props ) {
		var taxonomies = Array.isArray( props.taxonomies ) ? props.taxonomies : [];
		var stored = props.stored && 'object' === typeof props.stored ? props.stored : {};
		var onChange = props.onChange;
		if ( 0 === taxonomies.length ) {
			return null;
		}
		return el(
			'div',
			{ className: 'rk-panel-block rk-primary-terms-block' },
			el( 'p', { className: 'description' }, __( 'Choose the term search engines see first when several apply. Selections only affect display, never the assigned terms, links or redirects.', 'rankkernel' ) ),
			taxonomies.map( function ( taxonomy ) {
				return el( PrimaryTermSelect, {
					key: taxonomy.slug,
					taxonomy: taxonomy,
					selected: stored[ taxonomy.slug ] || 0,
					onChange: onChange
				} );
			} )
		);
	}

	function SidebarBody( props ) {
		var tabState = useState( 'general' );
		var activeTab = tabState[ 0 ];
		var setActiveTab = tabState[ 1 ];
		var deviceState = useState( 'desktop' );
		var device = deviceState[ 0 ];
		var setDevice = deviceState[ 1 ];
		var modalTabState = useState( null );
		var modalTab = modalTabState[ 0 ];
		var setModalTab = modalTabState[ 1 ];
		var socialState = useState( 'facebook' );
		var socialNetwork = socialState[ 0 ];
		var setSocialNetwork = socialState[ 1 ];

		var stored = useSelect( function ( select ) {
			var editor = null;

			try {
				editor = select( 'core/editor' );
			} catch ( e ) {
				return null;
			}

			try {
				if ( ! editor || ! editor.getEditedPostAttribute ) {
					return null;
				}
				var edited = editor.getEditedPostAttribute( 'meta' );
				return edited && edited[ META_KEY ] ? edited[ META_KEY ] : null;
			} catch ( e ) {
				logStoreFailure( 'the stored meta', e );
				markStoreUnreadable();
				return null;
			}
		}, [] );
		var postType = useSelect( function ( select ) {
			var editor = null;

			try {
				editor = select( 'core/editor' );
			} catch ( e ) {
				return '';
			}

			try {
				if ( editor && editor.getEditedPostAttribute ) {
					return editor.getEditedPostAttribute( 'type' ) || '';
				}
			} catch ( e ) {
				logStoreFailure( 'the post type', e );
				markStoreUnreadable();
				return '';
			}
			return '';
		}, [] );
		var featuredMediaId = useSelect( function ( select ) {
			var editor = null;

			try {
				editor = select( 'core/editor' );
			} catch ( e ) {
				return 0;
			}

			try {
				if ( editor && editor.getEditedPostAttribute ) {
					return parseInt( editor.getEditedPostAttribute( 'featured_media' ), 10 ) || 0;
				}
			} catch ( e ) {
				logStoreFailure( 'the featured image', e );
				markStoreUnreadable();
				return 0;
			}
			return 0;
		}, [] );
		var featuredImageUrl = useSelect( function ( select ) {
			if ( ! featuredMediaId ) {
				return '';
			}

			var core = null;

			try {
				core = select( 'core' );
			} catch ( e ) {
				return '';
			}

			if ( ! core || ! core.hasStartedResolution || ! core.hasFinishedResolution || ! core.getEntityRecord ) {
				return '';
			}

			var args = [ 'postType', 'attachment', featuredMediaId, { context: 'view' } ];

			try {
				if ( ! core.hasStartedResolution( 'getEntityRecord', args ) || ! core.hasFinishedResolution( 'getEntityRecord', args ) ) {
					return '';
				}

				var record = core.getEntityRecord( 'postType', 'attachment', featuredMediaId, { context: 'view' } );

				if ( ! record || parseInt( record.id, 10 ) !== featuredMediaId ) {
					return '';
				}

				var sizes = record.media_details && record.media_details.sizes ? record.media_details.sizes : null;
				var url = ( sizes && sizes.large && sizes.large.source_url ) || record.source_url || '';

				return 'string' === typeof url ? url : '';
			} catch ( e ) {
				return '';
			}
		}, [ featuredMediaId ] );
		var dispatchers = useDispatch( 'core/editor' ) || {};
		var editPost = dispatchers.editPost || null;
		var meta = withMeta( stored );

		// Local drafts keep typing instant; the store write trails by ~150ms.
		var draftsState = useState( {} );
		var drafts = draftsState[ 0 ];
		var setDrafts = draftsState[ 1 ];
		var errorsState = useState( {} );
		var errors = errorsState[ 0 ];
		var setErrors = errorsState[ 1 ];
		var storeErrorState = useState( '' );
		var storeError = storeErrorState[ 0 ];
		var setStoreError = storeErrorState[ 1 ];
		var timersRef = useRef( {} );
		var timers = timersRef.current || {};
		var pendingRef = useRef( {} );

		// Save shortcuts must not race the 150ms draft flush. Flushing here is
		// version independent: WordPress 6.5 has no editor.preSavePost filter,
		// so the editor store is updated before the core save handler reads it.
		useEffect( function () {
			if ( ! document || 'function' !== typeof document.addEventListener ) {
				return;
			}

			function onSaveShortcut( event ) {
				if ( ( event.ctrlKey || event.metaKey ) && ! event.altKey && 's' === String( event.key ).toLowerCase() ) {
					flushPending();
				}
			}

			document.addEventListener( 'keydown', onSaveShortcut, true );

			return function () {
				document.removeEventListener( 'keydown', onSaveShortcut, true );
			};
		}, [] );

		// Every store write funnels through here so the REST payload shape is
		// normalized in exactly one place.
		function requireStore() {
			if ( editPost ) {
				storeReadFailed = false;
				return true;
			}

			setStoreError( __( 'Changes cannot be saved because the editor store is unavailable. Reload the editor and try again.', 'rankkernel' ) );
			return false;
		}

		var primaryTermsStored = useSelect( function () {
			return readPrimaryTerms();
		}, [] );

		function handlePrimaryChange( slug, id ) {
			if ( ! requireStore() ) {
				return;
			}
			var next = {};
			Object.keys( primaryTermsStored ).forEach( function ( key ) {
				next[ key ] = primaryTermsStored[ key ];
			} );
			if ( id > 0 ) {
				next[ slug ] = id;
			} else {
				delete next[ slug ];
			}
			writePrimaryTerms( next );
		}

		function writeMeta( next ) {
			if ( ! requireStore() ) {
				return;
			}
			var payload = {};
			payload[ META_KEY ] = toRestMeta( next );
			editPost( { meta: payload } );
		}

		// Primary term writes merge into the editor meta under their own
		// key. readPrimaryTerms prefers the live editor store and falls
		// back to the localized selection before the first edit lands.
		function readPrimaryTerms() {
			try {
				var editor = window.wp && window.wp.data && 'function' === typeof window.wp.data.select
					? window.wp.data.select( 'core/editor' )
					: null;
				var edited = editor && 'function' === typeof editor.getEditedPostAttribute
					? editor.getEditedPostAttribute( 'meta' )
					: null;
				if ( edited && edited[ PRIMARY_TERMS_KEY ] && 'object' === typeof edited[ PRIMARY_TERMS_KEY ] ) {
					return sanitizePrimaryTerms( edited[ PRIMARY_TERMS_KEY ] );
				}
			} catch ( e ) {
				// Fall through to the localized selection.
			}
			var localized = cfg.primaryTerms && cfg.primaryTerms.selected ? cfg.primaryTerms.selected : {};
			return sanitizePrimaryTerms( localized );
		}

		function writePrimaryTerms( nextMap ) {
			if ( ! requireStore() ) {
				return;
			}
			var payload = {};
			payload[ PRIMARY_TERMS_KEY ] = sanitizePrimaryTerms( nextMap );
			editPost( { meta: payload } );
		}


		/**
		 * Latest metadata from the editor store.
		 *
		 * A debounced write may run after another write has already changed
		 * the store. Reading at write time keeps those writes from replacing
		 * each other with the metadata snapshot captured by an older render.
		 * The render snapshot remains the fallback when the store is
		 * unavailable, preserving the existing failure behavior.
		 */
		function currentMeta() {
			try {
				var editor = window.wp && window.wp.data && 'function' === typeof window.wp.data.select
					? window.wp.data.select( 'core/editor' )
					: null;
				var edited = editor && 'function' === typeof editor.getEditedPostAttribute
					? editor.getEditedPostAttribute( 'meta' )
					: null;

				if ( edited && edited[ META_KEY ] ) {
					return withMeta( edited[ META_KEY ] );
				}
			} catch ( e ) {
				// Fall through to the render snapshot.
			}

			return withMeta( meta );
		}

		function pushValue( path, value ) {
			if ( ! requireStore() ) {
				return;
			}
			var next = currentMeta();
			if ( 'title' === path || 'description' === path ) {
				next[ path ] = value;
			} else if ( 'focus_keywords' === path ) {
				next.focus_keywords = Array.isArray( value ) ? value : ( typeof value === 'string' ? value.split( ',' ).map( function ( s ) { return s.trim(); } ).filter( Boolean ) : [] );
			} else if ( 'canonical' === path ) {
				// Invalid input is never written; the error notice stays
				// until the value validates or is cleared.
				if ( ! isValidHttpUrl( value ) ) {
					return;
				}
				next[ path ] = value;
			} else if ( 0 === path.indexOf( 'robots.' ) ) {
				next.robots[ path.slice( 7 ) ] = value;
		} else if ( 0 === path.indexOf( 'og.' ) ) {
			// Social images flow into img src assignments, so only http(s)
			// URLs or empty ever reach the store, mirroring canonical.
			if ( 'og.image' === path && ! isValidHttpUrl( value ) ) {
				return;
			}
			next.og[ path.slice( 3 ) ] = value;
		} else if ( 0 === path.indexOf( 'twitter.' ) ) {
			if ( 'twitter.image' === path && ! isValidHttpUrl( value ) ) {
				return;
			}
			next.twitter[ path.slice( 8 ) ] = value;
			} else if ( 0 === path.indexOf( 'schema.fields.' ) ) {
				var obj = schemaObject( next.schema );
				var fields = {};
				var current = schemaFieldsOf( next.schema );
				Object.keys( current ).forEach( function ( key ) {
					fields[ key ] = current[ key ];
				} );
				fields[ path.slice( 14 ) ] = value;
				next.schema = {};
				Object.keys( obj ).forEach( function ( key ) {
					next.schema[ key ] = obj[ key ];
				} );
				next.schema.fields = fields;
			} else if ( 'schema.customText' === path ) {
				// The raw JSON text is display state only. The parsed object
				// is written by the field handler, so the debounced write must
				// not push a stale snapshot back over it.
				return;
			}
			writeMeta( next );
		}

		function display( path, raw ) {
			return drafts[ path ] !== undefined ? drafts[ path ] : raw;
		}

		function setDraft( path, value ) {
			var next = {};
			Object.keys( drafts ).forEach( function ( key ) {
				next[ key ] = drafts[ key ];
			} );
			next[ path ] = value;
			pendingRef.current[ path ] = value;
			setDrafts( next );
			if ( timers[ path ] ) {
				clearTimeout( timers[ path ] );
			}
			timers[ path ] = setTimeout( function () {
				delete pendingRef.current[ path ];
				pushValue( path, value );
			}, DEBOUNCE_MS );
		}

		function flushPending() {
			Object.keys( pendingRef.current ).forEach( function ( path ) {
				if ( timers[ path ] ) {
					clearTimeout( timers[ path ] );
					delete timers[ path ];
				}
				var value = pendingRef.current[ path ];
				delete pendingRef.current[ path ];
				pushValue( path, value );
			} );
		}

		function clearDraft( path ) {
			if ( timers[ path ] ) {
				clearTimeout( timers[ path ] );
			}
			delete pendingRef.current[ path ];
			if ( drafts[ path ] !== undefined ) {
				var next = {};
				Object.keys( drafts ).forEach( function ( key ) {
					if ( key !== path ) {
						next[ key ] = drafts[ key ];
					}
				} );
				setDrafts( next );
			}
		}

		function setError( path, message ) {
			var next = {};
			Object.keys( errors ).forEach( function ( key ) {
				next[ key ] = errors[ key ];
			} );
			if ( message ) {
				next[ path ] = message;
			} else {
				delete next[ path ];
			}
			setErrors( next );
		}

		function resetField( path ) {
			clearDraft( path );
			setError( path, '' );
			pushValue( path, '' );
		}

	function appendToken( path, token, inputId ) {
		var raw = display( path, pathValue( path ) );
		var base = String( raw == null ? '' : raw );
		var node = null;
		try {
			node = inputId && document && document.getElementById ? document.getElementById( inputId ) : null;
		} catch ( e ) {
			node = null;
		}
		// Insert at the caret when the field is available so the token
		// lands where the user was typing; otherwise append. Either way
		// the write goes through the same draft/store path, so counters,
		// badges and both previews recompute from one state.
		if ( node && ( 'TEXTAREA' === node.tagName || 'INPUT' === node.tagName ) && null !== node.selectionStart ) {
			var start = node.selectionStart;
			var end = null !== node.selectionEnd ? node.selectionEnd : start;
			var next = base.slice( 0, start ) + token + base.slice( end );
			setDraft( path, next );
			var caret = start + String( token ).length;
			setTimeout( function () {
				try {
					var live = document.getElementById( inputId );
					if ( live && live.focus ) {
						live.focus();
						if ( null !== live.selectionStart && live.setSelectionRange ) {
							live.setSelectionRange( caret, caret );
						}
					}
				} catch ( e ) {
					return;
				}
			}, 0 );
			return;
		}
		setDraft( path, base + token );
	}

		function pathValue( path ) {
			if ( 'title' === path || 'description' === path || 'canonical' === path || 'focus_keywords' === path ) {
				return meta[ path ];
			}
			if ( 0 === path.indexOf( 'robots.' ) ) {
				return meta.robots[ path.slice( 7 ) ];
			}
			if ( 0 === path.indexOf( 'og.' ) ) {
				return meta.og[ path.slice( 3 ) ];
			}
			if ( 0 === path.indexOf( 'twitter.' ) ) {
				return meta.twitter[ path.slice( 8 ) ];
			}
			if ( 0 === path.indexOf( 'schema.fields.' ) ) {
				return schemaFieldsOf( meta.schema )[ path.slice( 14 ) ] || '';
			}
			return '';
		}

		function saveSchema( nextSchema ) {
			if ( ! requireStore() ) {
				return;
			}
			var next = currentMeta();
			next.schema = nextSchema;
			writeMeta( next );
		}

		function setSchemaKey( key, value ) {
			var obj = schemaObject( meta.schema );
			var next = {};
			Object.keys( obj ).forEach( function ( name ) {
				next[ name ] = obj[ name ];
			} );
			next[ key ] = value;
			saveSchema( next );
		}

		var TextControl = components.TextControl;
		var TextareaControl = components.TextareaControl;
		var SelectControl = components.SelectControl;

		function tokenGroup( path, listId, fieldLabel, inputId ) {
			return el( TokenPicker, {
				listId: listId,
				fieldLabel: fieldLabel,
				inputId: inputId,
				onInsert: function ( token ) { appendToken( path, token, inputId ); }
			} );
		}

		// The one shared field component. Header row carries the visible
		// label plus the state badge; the control follows; a thin meter
		// follows that; a single supporting row carries the counter, the
		// status word, and the token plus reset actions. State travels as
		// text and shape as well as colour: inherited versus custom badges,
		// an error or warning notice with role alert or status, a status
		// pill with its own glyph, and a reset that stays hidden until
		// there is an override to remove.
		function metaField( opts ) {
			var path = opts.path;
			var value = display( path, pathValue( path ) );
			var templateKey = opts.template || null;
			var eff = templateKey ? effectiveValue( value, templateKey ) : null;
			var inherited = isEmpty( value );
			var modified = ! inherited;
			var error = opts.error || errors[ path ] || '';
			var warning = opts.warning || '';
			var disabled = true === opts.disabled;
			var loading = true === opts.loading;
			var inputId = opts.id;
			var useTextarea = true === opts.textarea;
			var Control = useTextarea ? TextareaControl : TextControl;
			if ( ! Control ) {
				return null;
			}
			var limit = opts.limit || 0;
			var pixelLimit = opts.pixelLimit || 0;
			var counterText = eff ? eff.text : value;
			var chars = String( counterText || '' ).length;
			var px = estimatePixels( counterText );
			var status = limit > 0 ? counterStatus( chars, limit ) : 'ok';
			if ( pixelLimit > 0 && px > pixelLimit && 'over' !== status ) {
				status = 'over';
			}
			var invalid = '' !== error;
			var helpId = opts.help ? inputId + '-help' : '';
			var controlProps = {
				id: inputId,
				'aria-describedby': helpId || undefined,
				value: loading ? '' : value,
				disabled: disabled || loading,
				placeholder: eff && eff.inherited ? eff.text : ( opts.placeholder || '' ),
				help: '',
				onFocus: function () {
					if ( opts.tokenizable ) {
						rememberTokenFocus( inputId );
					}
				},
				onChange: function ( next ) {
					setError( path, '' );
					if ( opts.validate ) {
						opts.validate( next );
					}
					setDraft( path, next );
				}
			};
			if ( opts.rows ) {
				controlProps.rows = opts.rows;
			}
			var resettable = true === opts.resettable && ! disabled && ! loading;
			var showReset = resettable && ! inherited;
			return el(
				'div',
				{ className: 'rk-meta-field rk-field' + ( opts.flat ? ' rk-field-flat' : '' ) + ( invalid ? ' is-invalid' : '' ) + ( disabled ? ' is-disabled' : '' ) + ( loading ? ' is-loading' : '' ) },
				el(
					'div',
					{ className: 'rk-meta-field-head rk-field-head' },
					el( 'label', { className: 'rk-meta-field-label rk-field-label', htmlFor: inputId }, opts.label ),
					eff ? el( StateBadge, { inherited: inherited, modified: modified, invalid: invalid } ) : null
				),
				el( Control, controlProps ),
				invalid ? el( 'p', { className: 'rk-error', role: 'alert' }, error ) : null,
				( '' !== warning && ! invalid ) ? el( 'p', { className: 'rk-warn', role: 'status' }, warning ) : null,
				opts.help ? el( 'p', { className: 'description', id: helpId }, opts.help ) : null,
				loading ? el( 'p', { className: 'description', role: 'status' }, __( 'Loading…', 'rankkernel' ) ) : null,
				limit > 0 ? el( FieldMeter, { text: counterText, limit: limit } ) : null,
				el(
					'div',
					{ className: 'rk-field-foot rk-field-support' },
					el(
						'div',
						{ className: 'rk-field-count-group' },
						limit > 0 ? el(
							'p',
							{ className: 'rk-meta-count rk-count-text', role: 'status' },
							pixelLimit > 0
								? chars + ' / ' + limit + ' (' + px + 'px / ' + pixelLimit + 'px)'
								: chars + ' / ' + limit + ' ' + __( 'chars', 'rankkernel' )
						) : null,
						limit > 0 ? el(
							'span',
							{ className: 'rk-field-status', 'data-rk-state': status },
							el( 'span', { className: 'screen-reader-text' }, __( 'Length status', 'rankkernel' ) + ': ' ),
							statusWord( status )
						) : null
					),
					( opts.tokenizable || resettable ) ? el(
						'div',
						{ className: 'rk-field-actions' },
						opts.tokenizable ? tokenGroup( path, opts.id + '-tokens', opts.label, inputId ) : null,
						resettable && showReset ? el( FieldReset, {
							label: opts.label,
							disabled: false,
							onReset: function () { resetField( path ); }
						} ) : null
					) : null
				)
			);
		}

		// Canonical validation: invalid input shows an error and is never
		// written to the store.
		useEffect( function () {
			var pending = drafts.canonical;
			if ( pending === undefined ) {
				return undefined;
			}
			if ( '' === String( pending ).trim() ) {
				if ( errors.canonical ) {
					setError( 'canonical', '' );
				}
				return undefined;
			}
			if ( ! isValidHttpUrl( pending ) ) {
				if ( timers.canonical ) {
					clearTimeout( timers.canonical );
				}
				var invalidMsg = __( 'Enter a full URL starting with http:// or https://. Invalid input is not saved.', 'rankkernel' );
				if ( errors.canonical !== invalidMsg ) {
					setError( 'canonical', invalidMsg );
				}
				return undefined;
			}
			if ( errors.canonical ) {
				setError( 'canonical', '' );
			}
			return undefined;
		}, [ drafts.canonical ] );

		function canonicalRow() {
			var value = display( 'canonical', meta.canonical );
			var inherited = isEmpty( meta.canonical );
			var error = errors.canonical || '';
			var invalid = '' !== error;
			return el(
				'div',
				{ className: 'rk-canonical' + ( invalid ? ' is-invalid' : '' ) },
				el(
					'div',
					{ className: 'rk-canonical-box' },
					el( 'label', { className: 'rk-field-label', htmlFor: 'rk-canonical' }, __( 'Canonical URL', 'rankkernel' ) ),
					el( 'input', {
						id: 'rk-canonical',
						type: 'text',
						className: 'rk-canonical-input',
						value: value,
						placeholder: cfg.permalink || cfg.homeUrl || '',
						onChange: function ( event ) {
							setError( 'canonical', '' );
							setDraft( 'canonical', event.target.value );
						}
					} ),
					invalid
						? el(
							'p',
							{ className: 'rk-error rk-canonical-error', role: 'alert' },
							el( 'span', { className: 'rk-icon rk-icon-sm', 'aria-hidden': 'true' }, 'error' ),
							el( 'span', null, error )
						)
						: el( 'p', { className: 'description' }, __( 'Leave blank to use the generated canonical. A full URL is required when set.', 'rankkernel' ) )
				),
				el( 'p', { className: 'description rk-canonical-status' }, inherited ? __( 'Using the generated canonical.', 'rankkernel' ) : __( 'Custom canonical set.', 'rankkernel' ) )
			);
		}

		// Merge the local drafts into the social preview state so typing in
		// the title, description or card controls is reflected before the
		// debounced store write lands. Image fields are written directly by
		// the media picker, so display() returns their stored value.
		function socialPreviewMeta() {
			var next = withMeta( meta );

			next.og.title = display( 'og.title', meta.og.title );
			next.og.description = display( 'og.description', meta.og.description );
			next.og.image = display( 'og.image', meta.og.image );
			next.twitter.title = display( 'twitter.title', meta.twitter.title );
			next.twitter.description = display( 'twitter.description', meta.twitter.description );
			next.twitter.image = display( 'twitter.image', meta.twitter.image );
			next.twitter.card = display( 'twitter.card', meta.twitter.card );

			return next;
		}

		function socialImageRow( group, label ) {
			var current = meta[ group ] || { image: '', image_id: 0 };
			var mediaAvailable = Boolean( window.wp && window.wp.media );
			return el( SocialImageControl, {
				idPrefix: 'rk-' + group + '-image',
				label: label,
				selectLabel: __( 'Select image', 'rankkernel' ),
				current: current,
				mediaAvailable: mediaAvailable,
				onPick: function ( src, id ) {
					if ( ! editPost ) {
						return;
					}
					var next = currentMeta();
					next[ group ].image = src;
					next[ group ].image_id = id;
					writeMeta( next );
				},
				onRemove: function () {
					if ( ! editPost ) {
						return;
					}
					var next = currentMeta();
					next[ group ].image = '';
					next[ group ].image_id = 0;
					writeMeta( next );
				}
			} );
		}

		function renderSocialContent() {
			var titleValue = display( 'title', meta.title );
			var descValue = display( 'description', meta.description );
			var isTwitter = 'twitter' === socialNetwork;
			var group = isTwitter ? 'twitter' : 'og';
			var groupLabel = isTwitter ? __( 'Twitter', 'rankkernel' ) : __( 'Facebook', 'rankkernel' );
			return el(
				'div',
				{ className: 'rk-social-modal-inner' },
				el(
					'div',
					{ className: 'rk-social-switch', role: 'group', 'aria-label': __( 'Social network', 'rankkernel' ) },
					el( 'button', {
						type: 'button',
						className: 'button button-small' + ( ! isTwitter ? ' is-active' : '' ),
						'aria-pressed': ! isTwitter ? 'true' : 'false',
						onClick: function () { setSocialNetwork( 'facebook' ); }
					}, __( 'Facebook', 'rankkernel' ) ),
					el( 'button', {
						type: 'button',
						className: 'button button-small' + ( isTwitter ? ' is-active' : '' ),
						'aria-pressed': isTwitter ? 'true' : 'false',
						onClick: function () { setSocialNetwork( 'twitter' ); }
					}, __( 'Twitter', 'rankkernel' ) )
				),
				el( SocialPreview, { meta: socialPreviewMeta(), title: titleValue, description: descValue, network: socialNetwork, featuredMediaId: featuredMediaId, featuredImage: { id: featuredMediaId, url: featuredImageUrl } } ),
				el( 'p', { className: 'description rk-social-preview-note' }, __( 'This preview follows the frontend image fallback: network image, Open Graph image, featured image, then the sitewide default. Twitter card type follows image availability and does not change your saved preference.', 'rankkernel' ) ),
				socialImageRow( group, groupLabel + ' ' + __( 'image', 'rankkernel' ) ),
				metaField( {
					id: 'rk-social-title',
					path: group + '.title',
					label: groupLabel + ' ' + __( 'title', 'rankkernel' ),
					template: 'title',
					tokenizable: true,
					resettable: true
				} ),
				metaField( {
					id: 'rk-social-description',
					path: group + '.description',
					label: groupLabel + ' ' + __( 'description', 'rankkernel' ),
					template: 'description',
					tokenizable: true,
					resettable: true,
					textarea: true,
					rows: 2
				} ),
				el( Collapsible, { title: __( 'Network settings', 'rankkernel' ), bodyId: 'rk-social-settings' },
					el(
						'div',
						null,
						metaField( {
							id: 'rk-og-type',
							path: 'og.type',
							label: __( 'Open Graph type', 'rankkernel' ),
							help: __( 'Leave blank to inherit (article for posts, website for pages).', 'rankkernel' )
						} ),
						SelectControl ? el( SelectControl, {
							id: 'rk-twitter-card',
							label: __( 'Twitter card', 'rankkernel' ),
							value: meta.twitter.card,
							options: [
								{ label: __( 'Summary with large image', 'rankkernel' ), value: 'summary_large_image' },
								{ label: __( 'Summary', 'rankkernel' ), value: 'summary' }
							],
							onChange: function ( next ) {
								if ( ! editPost ) {
									return;
								}
								var updated = currentMeta();
								updated.twitter.card = next;
								writeMeta( updated );
							}
						} ) : null
					)
				)
			);
		}

		function generalPanel() {
			var titleValue = display( 'title', meta.title );
			var descValue = display( 'description', meta.description );
			var permalink = cfg.permalink || cfg.homeUrl || '';

			// A disabled analysis module registers no route, so the contract
			// carries no path and both controls stay out of the panel.
			var analysisReady = !!( cfg.analysis && cfg.analysis.path );

			return el(
				'div',
				{
					role: 'tabpanel',
					id: 'rk-panel-general',
					'aria-labelledby': 'rk-tab-general',
					tabIndex: 0,
					className: 'rk-side-panel rk-side-panel--general'
				},
				el(
					'div',
					{ className: 'rk-panel-block' },
					el( SerpPreview, {
						headingId: 'rk-serp-heading',
						title: titleValue,
						description: descValue,
						device: device,
						onDevice: setDevice,
						noindex: ! meta.robots.index,
						url: permalink,
						onEdit: function () { setModalTab( 'general' ); }
					} ),
					el( 'p', { className: 'description rk-serp-edit-note' }, __( 'Titles and descriptions are edited in the snippet editor. The preview reflects the current draft values.', 'rankkernel' ) )
				),
				analysisReady ? el(
					'div',
					{ className: 'rk-panel-block' },
					el( FocusKeywordsInput, {
						keywords: meta.focus_keywords,
						onChange: function ( next ) { pushValue( 'focus_keywords', next ); }
					} )
				) : null,
				analysisReady ? el(
					'div',
					{ className: 'rk-panel-block' },
					el( ContentAnalysisChecklist, {
						keywords: meta.focus_keywords,
						description: meta.description || '',
						onScore: props.onScore
					} )
				) : null
			);
		}

		// Rendered here, not inside generalPanel(), so the modal host stays
		// mounted while another tab panel is displayed.
		function previewModal() {
			if ( ! modalTab ) {
				return null;
			}

			return el( PreviewModal, {
				initialTab: modalTab,
				titleValue: display( 'title', meta.title ),
				descValue: display( 'description', meta.description ),
				device: device,
				onDevice: setDevice,
				noindex: ! meta.robots.index,
				url: cfg.permalink || cfg.homeUrl || '',
				onClose: function () { setModalTab( null ); },
				titleField: metaField( { id: 'rk-modal-title', path: 'title', label: __( 'SEO title', 'rankkernel' ), template: 'title', limit: TITLE_LIMIT, pixelLimit: TITLE_PX, tokenizable: true, resettable: true, help: __( 'Shown as the first line of the search result. Blank uses the template.', 'rankkernel' ) } ),
				descField: metaField( { id: 'rk-modal-description', path: 'description', label: __( 'Meta description', 'rankkernel' ), template: 'description', limit: DESC_LIMIT, pixelLimit: DESC_PX, tokenizable: true, resettable: true, textarea: true, rows: 4, help: __( 'Shown under the title in the search result. Blank uses the template.', 'rankkernel' ) } ),
				socialContent: renderSocialContent()
			} );
		}

		function advancedPanel() {
			return el(
				'div',
				{
					role: 'tabpanel',
					id: 'rk-panel-advanced',
					'aria-labelledby': 'rk-tab-advanced',
					tabIndex: 0,
					className: 'rk-side-panel rk-side-panel--advanced'
				},
				el(
					'div',
					{ className: 'rk-panel-block' },
					el( RadioPair, {
						legend: __( 'Search engine visibility', 'rankkernel' ),
						name: 'rk-index',
						value: meta.robots.index ? 'index' : 'noindex',
						hint: __( 'Noindex hides this post from search results.', 'rankkernel' ),
						options: [
							{ value: 'index', label: __( 'Index', 'rankkernel' ) },
							{ value: 'noindex', label: __( 'Noindex', 'rankkernel' ) }
						],
						onChange: function ( next ) {
							if ( ! editPost ) {
								return;
							}
							var updated = currentMeta();
							updated.robots.index = 'index' === next;
							writeMeta( updated );
						}
					} )
				),
				el(
					'div',
					{ className: 'rk-panel-block' },
					el( RadioPair, {
						legend: __( 'Link following', 'rankkernel' ),
						name: 'rk-follow',
						value: meta.robots.follow ? 'follow' : 'nofollow',
						hint: __( 'Nofollow tells crawlers not to follow links on this post.', 'rankkernel' ),
						options: [
							{ value: 'follow', label: __( 'Follow', 'rankkernel' ) },
							{ value: 'nofollow', label: __( 'Nofollow', 'rankkernel' ) }
						],
						onChange: function ( next ) {
							if ( ! editPost ) {
								return;
							}
							var updated = currentMeta();
							updated.robots.follow = 'follow' === next;
							writeMeta( updated );
						}
					} )
				),
				el(
					'div',
					{ className: 'rk-panel-block' },
					el(
						Collapsible,
						{ title: __( 'Additional robots settings', 'rankkernel' ), bodyId: 'rk-robots-extra' },
						el( CheckRow, {
							id: 'rk-robots-noarchive',
							label: __( 'No archive', 'rankkernel' ),
							checked: meta.robots.noarchive,
							onChange: function ( next ) {
								if ( ! editPost ) {
									return;
								}
								var updated = currentMeta();
								updated.robots.noarchive = true === next;
								writeMeta( updated );
							}
						} ),
						el( CheckRow, {
							id: 'rk-robots-nosnippet',
							label: __( 'No snippet', 'rankkernel' ),
							checked: meta.robots.nosnippet,
							onChange: function ( next ) {
								if ( ! editPost ) {
									return;
								}
								var updated = currentMeta();
								updated.robots.nosnippet = true === next;
								writeMeta( updated );
							}
						} ),
						el( CheckRow, {
							id: 'rk-robots-noimageindex',
							label: __( 'No image index', 'rankkernel' ),
							checked: meta.robots.noimageindex,
							onChange: function ( next ) {
								if ( ! editPost ) {
									return;
								}
								var updated = currentMeta();
								updated.robots.noimageindex = true === next;
								writeMeta( updated );
							}
						} )
					)
				),
				el(
					'div',
					{ className: 'rk-panel-block rk-robots-budgets' },
					metaField( { id: 'rk-max-snippet', path: 'robots.max_snippet', flat: true, label: __( 'Max snippet', 'rankkernel' ), help: __( 'Max characters for the snippet. Blank means unlimited.', 'rankkernel' ) } ),
					el( SelectRow, {
						id: 'rk-max-image-preview',
						label: __( 'Max image preview', 'rankkernel' ),
						value: meta.robots.max_image_preview,
						options: [
							{ label: __( 'Default', 'rankkernel' ), value: '' },
							{ label: __( 'None', 'rankkernel' ), value: 'none' },
							{ label: __( 'Standard', 'rankkernel' ), value: 'standard' },
							{ label: __( 'Large', 'rankkernel' ), value: 'large' }
						],
						onChange: function ( next ) {
							if ( ! editPost ) {
								return;
							}
							var updated = currentMeta();
							updated.robots.max_image_preview = next;
							writeMeta( updated );
						}
					} ),
					metaField( { id: 'rk-max-video-preview', path: 'robots.max_video_preview', flat: true, label: __( 'Max video preview', 'rankkernel' ), help: __( 'Max seconds for a video preview. Blank means unlimited.', 'rankkernel' ) } )
				),
				el(
					'div',
					{ className: 'rk-panel-block rk-canonical-block' },
					canonicalRow()
				),
				el( PrimaryTermSection, {
					taxonomies: ( cfg.primaryTerms && cfg.primaryTerms.taxonomies ) || [],
					stored: primaryTermsStored,
					onChange: handlePrimaryChange
				} )
			);
		}

		function schemaPanel() {
			var schema = meta.schema;
			var selected = schemaTypeOf( schema );
			var disabled = Boolean( schemaObject( schema ).disabled );
			var autoType = 'post' === String( postType ) ? 'BlogPosting' : 'Article';
			var custom = schemaCustomOf( schema );
			var customText = display( 'schema.customText', JSON.stringify( custom, null, 2 ) );
			var customError = errors[ 'schema.customText' ] || '';
			var messages = schemaValidation( schema );
			var visibleKeys = Object.keys( SCHEMA_FIELD_LABELS ).filter( function ( key ) {
				return schemaFieldVisible( key, selected );
			} );
			return el(
				'div',
				{
					role: 'tabpanel',
					id: 'rk-panel-schema',
					'aria-labelledby': 'rk-tab-schema',
					tabIndex: 0,
					className: 'rk-side-panel rk-side-panel--schema'
				},
				el(
					'div',
					{ className: 'rk-panel-block' },
					el(
						'p',
						{ className: 'rk-status rk-schema-accent', role: 'status' },
						disabled ? __( 'Schema output is disabled for this post.', 'rankkernel' ) : __( 'Schema output is enabled for this post.', 'rankkernel' )
					)
				),
				el(
					'div',
					{ className: 'rk-panel-block' },
					el( CheckRow, {
						id: 'rk-schema-disabled',
						label: __( 'Disable schema output for this post', 'rankkernel' ),
						checked: disabled,
						onChange: function ( next ) { setSchemaKey( 'disabled', true === next ); }
					} )
				),
				el(
					'div',
					{ className: 'rk-panel-block' },
					el( SelectRow, {
						id: 'rk-schema-type',
						label: __( 'Schema type', 'rankkernel' ),
						disabled: disabled,
						help: __( 'Automatic resolves to', 'rankkernel' ) + ' ' + autoType + '.',
						note: '' === selected ? '' : __( 'Manual type selected. Clear it to return to Automatic.', 'rankkernel' ),
						value: selected,
						options: [ { label: __( 'Automatic', 'rankkernel' ) + ' (' + autoType + ')', value: '' } ].concat( SCHEMA_TYPES.map( function ( row ) {
							return { label: row[ 1 ], value: row[ 0 ] };
						} ) ),
						onChange: function ( next ) { setSchemaKey( 'type', next ); }
					} )
				),
				el(
					'div',
					{ className: 'rk-panel-block' },
					el(
						Collapsible,
						{ title: __( 'Manual overrides', 'rankkernel' ), bodyId: 'rk-schema-manual' },
						el( 'p', { className: 'description' }, __( 'Only needed when a value must differ from the post itself. Only fields relevant to the chosen type are shown.', 'rankkernel' ) ),
						visibleKeys.map( function ( key ) {
							return metaField( { key: key, id: 'rk-schema-' + key, path: 'schema.fields.' + key, label: SCHEMA_FIELD_LABELS[ key ], disabled: disabled, flat: true } );
						} )
					)
				),
				el(
					'div',
					{ className: 'rk-panel-block' },
					el(
						Collapsible,
						{ title: __( 'Advanced', 'rankkernel' ), bodyId: 'rk-schema-advanced' },
						TextareaControl ? el(
							'div',
							{ className: 'rk-schema-json' },
							el( TextareaControl, {
								id: 'rk-schema-custom',
								label: __( 'Custom JSON', 'rankkernel' ),
								help: __( 'Optional, for advanced use. A valid JSON object typed here is added to the schema output as is.', 'rankkernel' ),
								rows: 6,
								disabled: disabled,
								value: customText,
								onChange: function ( next ) {
									setDraft( 'schema.customText', next );
									var parsed = null;
									try {
										parsed = JSON.parse( next );
									} catch ( e ) {
										parsed = null;
									}
								if ( parsed && 'object' === typeof parsed && ! Array.isArray( parsed ) ) {
									if ( /<\/script/i.test( next ) ) {
										setError( 'schema.customText', __( 'Custom JSON must not contain a script tag. Nothing was saved.', 'rankkernel' ) );
									} else {
										setError( 'schema.customText', '' );
										setSchemaKey( 'custom', parsed );
									}
								} else {
										setError( 'schema.customText', __( 'Custom JSON must be a valid JSON object. Nothing was saved.', 'rankkernel' ) );
									}
								}
							} )
						) : null,
						customError ? el(
							'p',
							{ className: 'rk-error rk-schema-json-error', role: 'alert' },
							el( 'span', { className: 'rk-icon rk-icon-sm', 'aria-hidden': 'true' }, 'error' ),
							el( 'span', null, customError )
						) : null,
						messages.length ? el(
							'div',
							{ className: 'rk-notice rk-is-warn', role: 'status' },
							el(
								'ul',
								null,
								messages.map( function ( message, index ) {
									return el( 'li', { key: String( index ) }, message );
								} )
							)
						) : el( 'p', { className: 'rk-notice rk-is-ok', role: 'status' }, '' === selected
							? __( 'Automatic type selected. Choose a type to validate its required fields.', 'rankkernel' )
							: __( 'All required fields are present.', 'rankkernel' ) ),
						el(
							'div',
							{ className: 'rk-meta-row-actions rk-schema-tools' },
							el( 'a', { className: 'rk-schema-link', href: 'https://search.google.com/test/rich-results?url=' + encodeURIComponent( cfg.permalink || cfg.homeUrl || '' ), target: '_blank', rel: 'noopener' }, __( 'Rich Results Test', 'rankkernel' ) ),
							el( 'span', { className: 'rk-schema-sep', 'aria-hidden': 'true' }, '|' ),
							el( 'a', { className: 'rk-schema-link', href: 'https://validator.schema.org/', target: '_blank', rel: 'noopener' }, __( 'Schema Validator', 'rankkernel' ) ),
							el( 'span', { className: 'rk-schema-sep', 'aria-hidden': 'true' }, '|' ),
							el( 'button', {
								type: 'button',
								className: 'button button-small rk-schema-export',
								disabled: disabled,
								onClick: function () {
									if ( ! downloadJson( 'schema.json', schemaObject( schema ) ) ) {
										setError( 'schema.customText', __( 'Export failed, nothing was downloaded.', 'rankkernel' ) );
									}
								}
							}, __( 'Export JSON', 'rankkernel' ) )
						),
						el(
							'div',
							{ className: 'rk-meta-row-actions rk-schema-import' },
							el( 'p', { className: 'description' }, __( 'Import replaces the schema settings with the uploaded file.', 'rankkernel' ) ),
							el(
								'label',
								{ className: 'rk-import-label', htmlFor: 'rk-schema-import' },
								__( 'Import JSON', 'rankkernel' )
							),
							el( 'input', {
								type: 'file',
								id: 'rk-schema-import',
								className: 'rk-import-input',
								accept: '.json,application/json',
								disabled: disabled,
								onChange: function ( event ) {
									var file = event.target && event.target.files ? event.target.files[ 0 ] : null;
									if ( ! file ) {
										return;
									}
								if ( schemaImportTooLarge( file ) ) {
									setError( 'schema.customText', __( 'Import file is larger than 2 MB, nothing was saved.', 'rankkernel' ) );
									return;
								}
								if ( 'function' !== typeof FileReader ) {
									setError( 'schema.customText', __( 'Import file could not be read, nothing was saved.', 'rankkernel' ) );
									return;
								}
								var reader = new FileReader();
									reader.onload = function () {
										var parsed = null;
										try {
											parsed = JSON.parse( String( reader.result || '' ) );
										} catch ( e ) {
											parsed = null;
										}
									if ( ! parsed || 'object' !== typeof parsed || Array.isArray( parsed ) ) {
										setError( 'schema.customText', __( 'Import file was invalid, nothing was saved.', 'rankkernel' ) );
										return;
									}
									if ( /<\/script/i.test( JSON.stringify( parsed ) ) ) {
										setError( 'schema.customText', __( 'Custom JSON must not contain a script tag. Nothing was saved.', 'rankkernel' ) );
										return;
									}
									setError( 'schema.customText', '' );
										clearDraft( 'schema.customText' );
										saveSchema( parsed );
									};
									reader.onerror = function () {
										setError( 'schema.customText', __( 'Import file could not be read, nothing was saved.', 'rankkernel' ) );
									};
									reader.onabort = function () {
										setError( 'schema.customText', __( 'Import file could not be read, nothing was saved.', 'rankkernel' ) );
									};
									reader.readAsText( file );
								}
							} )
						),
						( 'FAQPage' === selected || 'HowTo' === selected ) ? el(
							'p',
							{ className: 'description' },
							__( 'Questions and steps live in the FAQ and How-To blocks; this tab validates them but does not duplicate their editors.', 'rankkernel' )
						) : null
					)
				)
			);
		}

		function socialPanel() {
			var titleValue = display( 'title', meta.title );
			var descValue = display( 'description', meta.description );
			var isTwitter = 'twitter' === socialNetwork;
			return el(
				'div',
				{
					role: 'tabpanel',
					id: 'rk-panel-social',
					'aria-labelledby': 'rk-tab-social',
					tabIndex: 0,
					className: 'rk-side-panel rk-side-panel--social'
				},
				el(
					'div',
					{ className: 'rk-panel-block' },
					el(
						'div',
						{ className: 'rk-social-notice-card rk-field' },
						el( 'h4', { className: 'rk-social-notice-title' }, __( 'Social Media Preview', 'rankkernel' ) ),
						el( 'p', { className: 'description rk-social-notice-desc' }, __( 'Here you can view and edit the thumbnail, title and description that will be displayed when your site is shared on social media.', 'rankkernel' ) ),
						el( 'p', { className: 'description rk-social-notice-sub' }, __( 'Click on the button below to view and edit the preview.', 'rankkernel' ) ),
						el(
							'button',
							{
								type: 'button',
								className: 'button button-primary rk-edit-snippet-btn',
								onClick: function () { setModalTab( 'social' ); }
							},
							el( 'span', { className: 'rk-icon rk-icon-sm', 'aria-hidden': 'true' }, 'auto_fix_high' ),
							el( 'span', null, __( 'Edit Snippet', 'rankkernel' ) )
						)
					)
				),
				el(
					'div',
					{ className: 'rk-panel-block' },
					el(
						'div',
						{ className: 'rk-social-switch', role: 'group', 'aria-label': __( 'Social network', 'rankkernel' ) },
						el( 'button', {
							type: 'button',
							className: 'button button-small' + ( ! isTwitter ? ' is-active' : '' ),
							'aria-pressed': ! isTwitter ? 'true' : 'false',
							onClick: function () { setSocialNetwork( 'facebook' ); }
						}, __( 'Facebook', 'rankkernel' ) ),
						el( 'button', {
							type: 'button',
							className: 'button button-small' + ( isTwitter ? ' is-active' : '' ),
							'aria-pressed': isTwitter ? 'true' : 'false',
							onClick: function () { setSocialNetwork( 'twitter' ); }
						}, __( 'Twitter', 'rankkernel' ) )
					),
					el( SocialPreview, { meta: socialPreviewMeta(), title: titleValue, description: descValue, network: socialNetwork, featuredMediaId: featuredMediaId, featuredImage: { id: featuredMediaId, url: featuredImageUrl } } )
				),
				el(
					'div',
					{ className: 'rk-panel-block' },
					el( 'p', { className: 'description rk-social-fallback-note' }, __( 'Images fall back through the network value, the Open Graph image, the featured image and the sitewide default. Twitter card type follows image availability and does not change your saved preference.', 'rankkernel' ) )
				)
			);
		}

		var tabs = [
			{ id: 'general', label: __( 'General', 'rankkernel' ), icon: 'search' },
			{ id: 'advanced', label: __( 'Advanced', 'rankkernel' ), icon: 'tune' },
			{ id: 'schema', label: __( 'Schema', 'rankkernel' ), icon: 'code_blocks' },
			{ id: 'social', label: __( 'Social', 'rankkernel' ), icon: 'send' }
		];

		function onTabKey( event, index ) {
			if ( 'ArrowRight' === event.key || 'ArrowDown' === event.key ) {
				event.preventDefault();
				setActiveTab( tabs[ ( index + 1 ) % tabs.length ].id );
			} else if ( 'ArrowLeft' === event.key || 'ArrowUp' === event.key ) {
				event.preventDefault();
				setActiveTab( tabs[ ( index - 1 + tabs.length ) % tabs.length ].id );
			} else if ( 'Home' === event.key ) {
				event.preventDefault();
				setActiveTab( tabs[ 0 ].id );
			} else if ( 'End' === event.key ) {
				event.preventDefault();
				setActiveTab( tabs[ tabs.length - 1 ].id );
			}
		}

		var panel = null;
		if ( 'general' === activeTab ) {
			panel = generalPanel();
		} else if ( 'advanced' === activeTab ) {
			panel = advancedPanel();
		} else if ( 'schema' === activeTab ) {
			panel = schemaPanel();
		} else {
			panel = socialPanel();
		}

		return el(
			'div',
			{ className: 'rk-meta rk-side' },
			storeError || storeReadFailed ? el(
				'p',
				{ className: 'rk-error', role: 'alert' },
				storeError || __( 'The post content could not be read, so scores and previews may be wrong. Reload the editor and try again.', 'rankkernel' )
			) : null,
			el(
				'div',
				{ role: 'tablist', 'aria-label': __( 'SEO settings sections', 'rankkernel' ), className: 'rk-meta-tabs' },
				tabs.map( function ( tab, index ) {
					return el(
						'div',
						{ key: tab.id, className: 'rk-meta-tab-wrap', onKeyDown: function ( event ) { onTabKey( event, index ); } },
						el( TabButton, {
							id: 'rk-tab-' + tab.id,
							panelId: 'rk-panel-' + tab.id,
							label: tab.label,
							icon: tab.icon,
							selected: activeTab === tab.id,
							onSelect: function () { setActiveTab( tab.id ); }
						} )
					);
				} )
			),
			panel,
			previewModal()
		);
	}

	// Keep a reference for tests and for future reuse.
	window.rankkernelSeoSidebar = window.rankkernelSeoSidebar || {};
	window.rankkernelSeoSidebar.cycleFocus = cycleFocus;
	window.rankkernelSeoSidebar.withMeta = withMeta;
	window.rankkernelSeoSidebar.sanitizePrimaryTerms = sanitizePrimaryTerms;
	window.rankkernelSeoSidebar.primaryTermsKey = PRIMARY_TERMS_KEY;
	window.rankkernelSeoSidebar.sidebarName = SIDEBAR_NAME;
	window.rankkernelSeoSidebar.usesSharedPreview = function () {
		return Boolean( window.rankkernelMetaEditorPreview && window.rankkernelMetaEditorPreview.effectiveValue );
	};

	registerPlugin( 'rankkernel-seo', {
		render: function () {
			return el( SidebarRoot, null );
		}
	} );
} )();
