'use strict';

/**
 * Classic metadata editor localisation contract.
 *
 * metadata-editor.js is a classic DOM script, so it runs here in a vm
 * sandbox with a minimal fake document. The tests pin the guarded wp.i18n
 * shim (no ReferenceError when the handle is missing, translation when it
 * is present), the localised strings map taking precedence, the
 * tokenInsert key the server publishes, and the literal call sites the
 * WordPress string extractor depends on.
 */

const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { readFileSync } = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

const root = path.resolve( __dirname, '..', '..' );

function source() {
	return readFileSync( path.join( root, 'assets', 'js', 'metadata-editor.js' ), 'utf8' );
}

function fakeNode( props ) {
	const attrs = Object.assign( {}, ( props && props.attrs ) || {} );

	return Object.assign(
		{
			value: '',
			type: '',
			tagName: '',
			checked: false,
			disabled: false,
			className: '',
			textContent: '',
			innerHTML: '',
			children: [],
			listeners: {},
			style: {},
			parentNode: null,
			classList: {
				add() {},
				remove() {},
				toggle() {}
			},
			addEventListener( type, handler ) {
				this.listeners[ type ] = handler;
			},
			setAttribute( name, value ) {
				attrs[ name ] = String( value );
			},
			getAttribute( name ) {
				return Object.prototype.hasOwnProperty.call( attrs, name ) ? attrs[ name ] : null;
			},
			removeAttribute( name ) {
				delete attrs[ name ];
			},
			appendChild( child ) {
				this.children.push( child );
				child.parentNode = this;

				return child;
			},
			removeChild( child ) {
				this.children = this.children.filter( ( item ) => item !== child );
				child.parentNode = null;

				return child;
			},
			insertBefore( child, before ) {
				const index = this.children.indexOf( before );
				this.children.splice( index < 0 ? this.children.length : index, 0, child );
				child.parentNode = this;

				return child;
			},
			contains() {
				return true;
			},
			querySelector() {
				return null;
			},
			querySelectorAll() {
				return [];
			},
			closest() {
				return null;
			},
			focus() {},
			setSelectionRange() {}
		},
		props || {},
		{ __attrs: attrs }
	);
}

function fakeRoot( config ) {
	const settings = config || {};
	const queryMap = settings.query || {};
	const allMap = settings.queryAll || {};
	const node = fakeNode();

	node.querySelector = ( selector ) => queryMap[ selector ] || null;
	node.querySelectorAll = ( selector ) => allMap[ selector ] || [];

	return node;
}

function boot( options ) {
	const settings = options || {};
	const roots = settings.roots || [];
	const byId = settings.byId || {};
	const listeners = {};

	const sandbox = {
		URL,
		setTimeout,
		clearTimeout,
		document: {
			readyState: 'complete',
			getElementById( id ) {
				return byId[ id ] || null;
			},
			querySelector() {
				return null;
			},
			querySelectorAll( selector ) {
				return '[data-rankkernel-meta-editor]' === selector ? roots : [];
			},
			createElement( tag ) {
				return fakeNode( { tagName: tag } );
			},
			addEventListener( type, handler ) {
				listeners[ type ] = handler;
			}
		}
	};

	sandbox.window = sandbox;

	if ( Object.prototype.hasOwnProperty.call( settings, 'wp' ) ) {
		sandbox.wp = settings.wp;
	}

	sandbox.rankkernelMetaEditor = settings.cfg || {};

	if ( settings.preloadPreview ) {
		vm.runInNewContext(
			readFileSync( path.join( root, 'assets', 'js', 'metadata-preview.js' ), 'utf8' ),
			sandbox,
			{ filename: 'metadata-preview.js' }
		);
	}

	vm.runInNewContext( source(), sandbox );

	return {
		sandbox,
		listeners,
		init() {
			if ( listeners.DOMContentLoaded ) {
				listeners.DOMContentLoaded();
			}
		}
	};
}

function translatingWp( seen ) {
	return {
		i18n: {
			__( text, domain ) {
				if ( seen ) {
					seen.push( [ text, domain ] );
				}

				return 'rankkernel:' + text;
			}
		}
	};
}

function statusWord( fixture, status ) {
	return fixture.sandbox.rankkernelMetaEditorPreview.statusWord( status );
}

test( 'the classic metadata editor renders the raw English status words when wp.i18n is absent', () => {
	const noWp = boot( {} );
	assert.equal( statusWord( noWp, 'warn' ), 'Long' );
	assert.equal( statusWord( noWp, 'over' ), 'Too long' );
	assert.equal( statusWord( noWp, 'ok' ), 'OK' );

	const emptyWp = boot( { wp: {} } );
	assert.equal( statusWord( emptyWp, 'over' ), 'Too long' );

	const noI18n = boot( { wp: { i18n: {} } } );
	assert.equal( statusWord( noI18n, 'over' ), 'Too long' );
} );

test( 'the classic metadata editor uses wp.i18n when the handle is present', () => {
	const seen = [];
	const fixture = boot( { wp: translatingWp( seen ) } );

	assert.equal( statusWord( fixture, 'warn' ), 'rankkernel:Long' );
	assert.equal( statusWord( fixture, 'over' ), 'rankkernel:Too long' );
	assert.equal( statusWord( fixture, 'ok' ), 'rankkernel:OK' );
	assert.deepEqual( seen, [
		[ 'Long', 'rankkernel' ],
		[ 'Too long', 'rankkernel' ],
		[ 'OK', 'rankkernel' ]
	] );
} );

test( 'the classic metadata editor prefers the localised strings map over wp.i18n', () => {
	const fixture = boot( {
		wp: translatingWp(),
		cfg: { strings: { longLabel: 'LOCAL LONG', tooLongLabel: 'LOCAL TOO LONG' } }
	} );

	assert.equal( statusWord( fixture, 'warn' ), 'LOCAL LONG' );
	assert.equal( statusWord( fixture, 'over' ), 'LOCAL TOO LONG' );
	assert.equal( statusWord( fixture, 'ok' ), 'rankkernel:OK' );
} );

test( 'the classic metadata editor consumes the server tokenInsert string for the token picker', () => {
	const list = fakeNode();
	const editorRoot = fakeRoot( { queryAll: { '[data-rankkernel-tokens]': [ list ] } } );

	const fixture = boot( {
		cfg: {
			strings: { tokenInsert: 'LOCALIZED INSERT' },
			tokenLabels: { title: 'Title' }
		},
		roots: [ editorRoot ]
	} );
	fixture.init();

	assert.equal( list.children.length, 1 );
	assert.equal( list.children[ 0 ].getAttribute( 'aria-label' ), 'LOCALIZED INSERT title (Title)' );
} );

test( 'the classic metadata editor translates the token picker label when the map lacks the key', () => {
	const list = fakeNode();
	const editorRoot = fakeRoot( { queryAll: { '[data-rankkernel-tokens]': [ list ] } } );

	const fixture = boot( {
		wp: translatingWp(),
		cfg: { tokenLabels: { title: 'Title' } },
		roots: [ editorRoot ]
	} );
	fixture.init();

	assert.equal( list.children[ 0 ].getAttribute( 'aria-label' ), 'rankkernel:Insert token title (Title)' );
} );

test( 'the classic metadata editor renders the localised select and change image labels', () => {
	const ogSelect = fakeNode();
	const ogRow = fakeNode( { attrs: { 'data-rk-image-row': 'og' } } );
	ogRow.querySelector = ( selector ) => ( {
		'img': fakeNode(),
		'[data-rankkernel-remove-image]': fakeNode(),
		'[data-rankkernel-select-image]': ogSelect
	}[ selector ] || null );

	const twSelect = fakeNode();
	const twRow = fakeNode( { attrs: { 'data-rk-image-row': 'twitter' } } );
	twRow.querySelector = ( selector ) => ( {
		'img': fakeNode(),
		'[data-rankkernel-remove-image]': fakeNode(),
		'[data-rankkernel-select-image]': twSelect
	}[ selector ] || null );

	const editorRoot = fakeRoot( {
		query: { '[name="rankkernel_meta_og[image]"]': fakeNode( { value: 'https://example.com/og.jpg' } ) },
		queryAll: { '[data-rk-image-row]': [ ogRow, twRow ] }
	} );

	const fixture = boot( {
		cfg: { strings: { changeImage: 'LOCAL CHANGE', selectImage: 'LOCAL SELECT' } },
		roots: [ editorRoot ]
	} );
	fixture.init();

	assert.equal( ogSelect.textContent, 'LOCAL CHANGE' );
	assert.equal( twSelect.textContent, 'LOCAL SELECT' );
} );

test( 'every user visible classic metadata editor literal is a direct translation argument', () => {
	const code = source();
	const literals = [];
	const pattern = /__\(\s*'((?:[^'\\]|\\.)*)'\s*,\s*'rankkernel'\s*\)/g;
	let match;

	while ( ( match = pattern.exec( code ) ) !== null ) {
		literals.push( match[ 1 ] );
	}

	[
		'Long',
		'Too long',
		'OK',
		'No tokens available for this post type.',
		'Insert token',
		'chars only',
		'chars',
		'Inherited from the template',
		'Custom override active',
		'Untitled',
		'Small image card',
		'Large image card',
		'Change image',
		'Select image',
		'Custom',
		'Default',
		'Enter a full URL starting with http:// or https://. Invalid input is ignored on save.',
		'Disabled for this post. No structured data prints.',
		'Custom type: ',
		'Status: ',
		'Noindex is on: this post is hidden from search results.',
		'Select preview image',
		'Use this image'
	].forEach( ( literal ) => {
		assert.ok(
			literals.includes( literal ),
			JSON.stringify( literal ) + ' must be a literal translation argument'
		);
	} );

	assert.doesNotMatch( code, /str\(\s*'[a-zA-Z]+',\s*'/ );

	assert.match(
		code,
		/var __ = window\.wp && window\.wp\.i18n && window\.wp\.i18n\.__ \? window\.wp\.i18n\.__ : function \( text \) \{ return text; \};/
	);
} );

test( 'the media select chain is guarded and falls back to the URL field', () => {
	const code = source();

	assert.ok(
		code.includes( "attachment = frame.state().get( 'selection' ).first();" ),
		'the select handler must still read the first selection'
	);
	assert.ok(
		code.includes( '} catch ( error ) {\n\t\t\t\tattachment = null;\n\t\t\t}' ),
		'a failing media frame must not escape the select callback'
	);
	assert.ok(
		code.includes( "! /^https?:\\/\\//i.test( src ) && '/' !== String( src ).charAt( 0 )" ),
		'a scriptable media URL must fall back to the URL field instead of saving'
	);
	assert.ok( code.includes( "urlField.value = '';" ), 'removal must clear the image URL' );
	assert.ok( code.includes( "idField.value = '';" ), 'removal must clear the image attachment id' );
} );

test( 'the classic editor resolves the Twitter/X card through the shared resolver', () => {
	const code = source();

	assert.ok(
		code.includes( 'var previewApi = window.rankkernelMetaEditorPreview || {};' ),
		'the classic editor must consume the shared preview namespace'
	);
	assert.ok(
		code.includes( 'return previewApi.resolveSocialPreview( values, defaults );' ),
		'the classic editor must call the shared resolver instead of a local copy'
	);
	assert.ok(
		code.includes( 'var image = preview.twitterImage;' ),
		'the single preview must display the effective Twitter image'
	);
	assert.ok(
		code.includes( 'var card = preview.card;' ),
		'the single preview card must follow the effective Twitter card'
	);
	assert.ok(
		code.includes( 'previewApi.resolveSocialDescription( values.description, String( templates.description || \'\' ) )' ),
		'the general description fallback must keep a stored override literal'
	);
	assert.ok(
		code.includes( 'if ( ! preview ) {\n\t\t\treturn;\n\t\t}' ),
		'a missing shared asset must leave the server-rendered preview intact'
	);
} );

test( 'the classic editor merges into the shared preview namespace', () => {
	const code = source();

	assert.ok(
		code.includes( 'window.rankkernelMetaEditorPreview = window.rankkernelMetaEditorPreview || {};' ),
		'the shared namespace must be merged, not replaced'
	);
	assert.ok(
		code.includes( 'window.rankkernelMetaEditorPreview.resolveTokens = resolveTokens;' ),
		'each helper must be assigned on the shared namespace'
	);
	assert.ok(
		! code.includes( 'window.rankkernelMetaEditorPreview = {\n\t\tresolveTokens' ),
		'a fresh object literal would drop the shared resolver loaded as a dependency'
	);
} );

test( 'the classic editor preserves the shared resolver when both scripts run', () => {
	const fixture = boot( { preloadPreview: true, cfg: { defaults: {} } } );
	const api = fixture.sandbox.window.rankkernelMetaEditorPreview;

	assert.equal( typeof api.resolveSocialPreview, 'function', 'the shared resolver must survive the editor script' );
	assert.equal( typeof api.resolveTokens, 'function', 'the classic helpers must still be published' );
} );

test( 'the classic editor tracks attachment and featured image identity', () => {
	const code = source();

	assert.ok( code.includes( "ogImageId: parseInt( fieldValue( root, FIELD_NAMES.ogImageId" ) );
	assert.ok( code.includes( "twImageId: parseInt( fieldValue( root, FIELD_NAMES.twImageId" ) );
	assert.ok( code.includes( 'function currentFeaturedId()' ) );
	assert.ok( code.includes( 'function currentFeaturedImage( id )' ) );
	assert.ok(
		code.includes( 'parseInt( defaults.featuredImage.id, 10 ) === id' ),
		'a localized featured URL must be bound to its exact id'
	);
	assert.ok(
		code.includes( 'new window.MutationObserver' ),
		'featured image changes must use the existing metabox integration'
	);
} );

test( 'the classic editor introduces no programmatic network requests', () => {
	const code = source();

	[ 'fetch(', 'XMLHttpRequest', 'wp.ajax', 'apiFetch', 'sendBeacon' ].forEach( ( token ) => {
		assert.ok( ! code.includes( token ), 'the classic preview must not introduce ' + token );
	} );
} );

function classicConsumerFixture( options ) {
	const settings = options || {};
	const values = Object.assign(
		{
			title: '',
			description: '',
			ogTitle: '',
			ogDescription: '',
			ogImage: '',
			ogImageId: '0',
			twTitle: '',
			twDescription: '',
			twImage: '',
			twImageId: '0',
			twCard: 'summary_large_image',
			thumbId: '-1'
		},
		settings.values || {}
	);

	const nodes = {
		title: fakeNode(),
		desc: fakeNode(),
		site: fakeNode(),
		image: fakeNode(),
		card: fakeNode()
	};
	const socialBox = fakeNode( { attrs: { 'data-rk-card': 'summary_large_image' } } );
	socialBox.querySelector = ( selector ) => ( {
		'[data-rk-social-title]': nodes.title,
		'[data-rk-social-desc]': nodes.desc,
		'[data-rk-social-site]': nodes.site,
		'[data-rk-social-image]': nodes.image,
		'[data-rk-social-card]': nodes.card
	}[ selector ] || null );

	const fields = {
		title: fakeNode( { value: values.title, tagName: 'INPUT' } ),
		description: fakeNode( { value: values.description, tagName: 'TEXTAREA' } ),
		ogTitle: fakeNode( { value: values.ogTitle, tagName: 'INPUT' } ),
		ogDescription: fakeNode( { value: values.ogDescription, tagName: 'TEXTAREA' } ),
		ogImage: fakeNode( { value: values.ogImage, tagName: 'INPUT', type: 'hidden' } ),
		ogImageId: fakeNode( { value: values.ogImageId, tagName: 'INPUT', type: 'hidden' } ),
		twTitle: fakeNode( { value: values.twTitle, tagName: 'INPUT' } ),
		twDescription: fakeNode( { value: values.twDescription, tagName: 'TEXTAREA' } ),
		twImage: fakeNode( { value: values.twImage, tagName: 'INPUT', type: 'hidden' } ),
		twImageId: fakeNode( { value: values.twImageId, tagName: 'INPUT', type: 'hidden' } ),
		twCard: fakeNode( { value: values.twCard, tagName: 'SELECT' } ),
		thumbId: fakeNode( { value: values.thumbId, tagName: 'INPUT', type: 'hidden' } )
	};
	const root = fakeRoot( { query: { '[data-rk-social]': socialBox }, queryAll: {} } );
	const fixture = boot( {
		preloadPreview: true,
		roots: [ root ],
		byId: {
			'rankkernel-meta-title': fields.title,
			'rankkernel-meta-description': fields.description,
			'rankkernel-meta-og-title': fields.ogTitle,
			'rankkernel-meta-og-description': fields.ogDescription,
			'rankkernel-meta-og-image': fields.ogImage,
			'rankkernel-meta-og-image-id': fields.ogImageId,
			'rankkernel-meta-twitter-title': fields.twTitle,
			'rankkernel-meta-twitter-description': fields.twDescription,
			'rankkernel-meta-twitter-image': fields.twImage,
			'rankkernel-meta-twitter-image-id': fields.twImageId,
			'rankkernel-meta-twitter-card': fields.twCard,
			'_thumbnail_id': fields.thumbId
		},
		cfg: {
			tokens: { title: 'Saved title', sitename: 'Example Site' },
			templates: settings.templates || { title: 'Saved title - Example Site', description: 'Saved description' },
			defaults: settings.defaults || {},
			strings: {},
			siteName: 'Example Site',
			permalink: 'https://example.com/post/'
		}
	} );

	return { fixture, root, socialBox, nodes, fields };
}

test( 'the classic consumer follows the current featured state, card and description contract', async () => {
	const settle = () => new Promise( ( resolve ) => setTimeout( resolve, 200 ) );
	const trigger = ( root, field ) => root.listeners.input( { target: field } );

	const first = classicConsumerFixture( {
		defaults: {
			siteDefaultImage: 'https://example.com/site.jpg',
			featuredImage: { id: 9, url: 'https://example.com/featured.jpg' },
			ogAttachmentImage: { id: 100, url: 'https://example.com/og-att.jpg' },
			twitterAttachmentImage: { id: 200, url: 'https://example.com/tw-att.jpg' }
		},
		templates: { title: 'Saved title - Example Site', description: '%%title%%' },
		values: { description: '%%title%%', ogImageId: '100', thumbId: '9' }
	} );

	first.fixture.init();

	assert.equal( first.nodes.image.getAttribute( 'src' ), 'https://example.com/og-att.jpg' );
	assert.equal( first.socialBox.getAttribute( 'data-rk-card' ), 'summary_large_image' );
	assert.equal( first.nodes.desc.textContent, '%%title%%' );

	first.fields.ogImageId.value = '';
	trigger( first.root, first.fields.ogImageId );
	await settle();
	assert.equal( first.nodes.image.getAttribute( 'src' ), 'https://example.com/featured.jpg' );

	first.fields.thumbId.value = '10';
	trigger( first.root, first.fields.thumbId );
	await settle();
	assert.equal( first.nodes.image.getAttribute( 'src' ), 'https://example.com/site.jpg' );

	first.fields.thumbId.value = '9';
	trigger( first.root, first.fields.thumbId );
	await settle();
	assert.equal( first.nodes.image.getAttribute( 'src' ), 'https://example.com/featured.jpg' );

	first.fields.ogImageId.value = '';
	first.fields.ogImage.value = '';
	first.fields.thumbId.value = '-1';
	trigger( first.root, first.fields.thumbId );
	await settle();
	assert.equal( first.nodes.image.getAttribute( 'src' ), 'https://example.com/site.jpg' );

	first.fields.ogImage.value = 'https://example.com/new.jpg';
	trigger( first.root, first.fields.ogImage );
	await settle();
	assert.equal( first.nodes.image.getAttribute( 'src' ), 'https://example.com/new.jpg' );

	first.fields.description.value = '';
	trigger( first.root, first.fields.description );
	await settle();
	// Pre-existing localized snapshot: clearing the override does not fetch
	// the template until reload; the page-load effective description remains.
	assert.equal( first.nodes.desc.textContent, '%%title%%' );

	first.fields.description.value = '  Custom description  ';
	trigger( first.root, first.fields.description );
	await settle();
	assert.equal( first.nodes.desc.textContent, 'Custom description' );

	const noImage = classicConsumerFixture( {
		defaults: {
			siteDefaultImage: '',
			featuredImage: { id: 0, url: '' },
			ogAttachmentImage: { id: 0, url: '' },
			twitterAttachmentImage: { id: 0, url: '' }
		}
	} );

	noImage.fixture.init();

	assert.equal( noImage.nodes.image.getAttribute( 'src' ), '' );
	assert.equal( noImage.nodes.desc.textContent, 'Saved description' );
	assert.equal( noImage.socialBox.getAttribute( 'data-rk-card' ), 'summary' );
	assert.equal( noImage.nodes.card.textContent, 'Small image card' );
	assert.equal( noImage.fields.twCard.value, 'summary_large_image', 'the selected card preference must not change' );

	noImage.fields.ogImage.value = 'https://example.com/restored.jpg';
	trigger( noImage.root, noImage.fields.ogImage );
	await settle();
	assert.equal( noImage.nodes.image.getAttribute( 'src' ), 'https://example.com/restored.jpg' );
	assert.equal( noImage.socialBox.getAttribute( 'data-rk-card' ), 'summary_large_image' );
	assert.equal( noImage.nodes.card.textContent, 'Large image card' );
	assert.equal( noImage.fields.twCard.value, 'summary_large_image', 'the selected card preference must not change' );
} );
