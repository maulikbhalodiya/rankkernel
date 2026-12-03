'use strict';

/**
 * Shared social preview resolver contract.
 *
 * metadata-preview.js is a pure in-memory module: no DOM, no network, no
 * storage and no editor state mutation. It runs in a bare vm sandbox so any
 * accidental document, fetch or XMLHttpRequest access fails the test.
 *
 * The fixture matrix mirrors the PHP MetadataBox preview tests so the
 * initial server markup and the live editor resolution stay aligned.
 */

const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { readFileSync } = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

const root = path.resolve( __dirname, '..', '..' );

function source() {
	return readFileSync( path.join( root, 'assets', 'js', 'metadata-preview.js' ), 'utf8' );
}

function boot() {
	const window = {};
	const sandbox = { window };
	vm.createContext( sandbox );
	vm.runInContext( source(), sandbox, { filename: 'metadata-preview.js' } );

	assert.ok( window.rankkernelMetaEditorPreview, 'the shared preview namespace must be published' );
	assert.equal( typeof window.rankkernelMetaEditorPreview.resolveSocialPreview, 'function' );
	assert.equal( typeof window.rankkernelMetaEditorPreview.resolveSocialDescription, 'function' );

	return window.rankkernelMetaEditorPreview;
}

function defaults( overrides ) {
	return Object.assign(
		{
			siteDefaultImage: '',
			featuredImage: { id: 0, url: '' },
			ogAttachmentImage: { id: 0, url: '' },
			twitterAttachmentImage: { id: 0, url: '' }
		},
		overrides || {}
	);
}

function values( overrides ) {
	return Object.assign(
		{
			ogImage: '',
			ogImageId: 0,
			twImage: '',
			twImageId: 0,
			twCard: 'summary_large_image',
			featuredId: 0
		},
		overrides || {}
	);
}

test( 'no image resolves to text only with a summary card', () => {
	const preview = boot().resolveSocialPreview( values(), defaults() );

	assert.deepEqual( JSON.parse( JSON.stringify( preview ) ), { ogImage: '', twitterImage: '', card: 'summary' } );
} );

test( 'a featured image feeds both networks', () => {
	const preview = boot().resolveSocialPreview(
		values( { featuredId: 9 } ),
		defaults( { featuredImage: { id: 9, url: 'https://example.com/featured.jpg' } } )
	);

	assert.equal( preview.ogImage, 'https://example.com/featured.jpg' );
	assert.equal( preview.twitterImage, 'https://example.com/featured.jpg' );
	assert.equal( preview.card, 'summary_large_image' );
} );

test( 'a sitewide default feeds both networks when no featured image exists', () => {
	const preview = boot().resolveSocialPreview(
		values(),
		defaults( { siteDefaultImage: 'https://example.com/site-default.jpg' } )
	);

	assert.equal( preview.ogImage, 'https://example.com/site-default.jpg' );
	assert.equal( preview.twitterImage, 'https://example.com/site-default.jpg' );
	assert.equal( preview.card, 'summary_large_image' );
} );

test( 'a custom Open Graph URL feeds the Twitter fallback', () => {
	const preview = boot().resolveSocialPreview( values( { ogImage: 'https://example.com/og.jpg' } ), defaults() );

	assert.equal( preview.ogImage, 'https://example.com/og.jpg' );
	assert.equal( preview.twitterImage, 'https://example.com/og.jpg' );
} );

test( 'a Twitter specific URL never replaces the Open Graph image', () => {
	const preview = boot().resolveSocialPreview( values( { twImage: 'https://example.com/tw.jpg' } ), defaults() );

	assert.equal( preview.ogImage, '' );
	assert.equal( preview.twitterImage, 'https://example.com/tw.jpg' );
} );

test( 'both networks keep their own configured images', () => {
	const preview = boot().resolveSocialPreview(
		values( { ogImage: 'https://example.com/og.jpg', twImage: 'https://example.com/tw.jpg' } ),
		defaults()
	);

	assert.equal( preview.ogImage, 'https://example.com/og.jpg' );
	assert.equal( preview.twitterImage, 'https://example.com/tw.jpg' );
} );

test( 'a saved Open Graph attachment id uses the matching localized URL', () => {
	const preview = boot().resolveSocialPreview(
		values( { ogImageId: 100 } ),
		defaults( { ogAttachmentImage: { id: 100, url: 'https://example.com/og-attachment.jpg' } } )
	);

	assert.equal( preview.ogImage, 'https://example.com/og-attachment.jpg' );
	assert.equal( preview.twitterImage, 'https://example.com/og-attachment.jpg' );
} );

test( 'a saved Twitter attachment id uses the matching localized URL', () => {
	const preview = boot().resolveSocialPreview(
		values( { twImageId: 200 } ),
		defaults( { twitterAttachmentImage: { id: 200, url: 'https://example.com/tw-attachment.jpg' } } )
	);

	assert.equal( preview.ogImage, '' );
	assert.equal( preview.twitterImage, 'https://example.com/tw-attachment.jpg' );
	assert.equal( preview.card, 'summary_large_image' );
} );

test( 'a changed Open Graph attachment id never reuses the old localized URL', () => {
	const preview = boot().resolveSocialPreview(
		values( { ogImageId: 200, featuredId: 9 } ),
		defaults(
			{
				ogAttachmentImage: { id: 100, url: 'https://example.com/old-og.jpg' },
				featuredImage: { id: 9, url: 'https://example.com/featured.jpg' }
			}
		)
	);

	assert.equal( preview.ogImage, 'https://example.com/featured.jpg' );
	assert.equal( preview.twitterImage, 'https://example.com/featured.jpg' );
} );

test( 'a changed Twitter attachment id never reuses the old localized URL', () => {
	const preview = boot().resolveSocialPreview(
		values( { twImageId: 200, ogImage: 'https://example.com/og.jpg' } ),
		defaults( { twitterAttachmentImage: { id: 100, url: 'https://example.com/old-tw.jpg' } } )
	);

	assert.equal( preview.twitterImage, 'https://example.com/og.jpg' );
} );

test( 'Open Graph and Twitter attachment URLs never cross networks', () => {
	const preview = boot().resolveSocialPreview(
		values( { ogImageId: 100, twImageId: 200 } ),
		defaults(
			{
				ogAttachmentImage: { id: 100, url: 'https://example.com/og-attachment.jpg' },
				twitterAttachmentImage: { id: 200, url: 'https://example.com/tw-attachment.jpg' }
			}
		)
	);

	assert.equal( preview.ogImage, 'https://example.com/og-attachment.jpg' );
	assert.equal( preview.twitterImage, 'https://example.com/tw-attachment.jpg' );
} );

test( 'clearing an attachment id invalidates its localized URL', () => {
	const preview = boot().resolveSocialPreview(
		values( { ogImageId: 0, twImageId: 0 } ),
		defaults(
			{
				siteDefaultImage: 'https://example.com/site-default.jpg',
				ogAttachmentImage: { id: 100, url: 'https://example.com/og-attachment.jpg' },
				twitterAttachmentImage: { id: 200, url: 'https://example.com/tw-attachment.jpg' }
			}
		)
	);

	assert.equal( preview.ogImage, 'https://example.com/site-default.jpg' );
	assert.equal( preview.twitterImage, 'https://example.com/site-default.jpg' );
} );

test( 'a removed featured image does not resurface from localized defaults', () => {
	const preview = boot().resolveSocialPreview(
		values( { featuredId: 0 } ),
		defaults(
			{
				siteDefaultImage: 'https://example.com/site-default.jpg',
				featuredImage: { id: 9, url: 'https://example.com/old-featured.jpg' }
			}
		)
	);

	assert.equal( preview.ogImage, 'https://example.com/site-default.jpg' );
	assert.equal( preview.twitterImage, 'https://example.com/site-default.jpg' );
} );

test( 'a replaced featured image with a locally available URL is used', () => {
	const preview = boot().resolveSocialPreview(
		values( { featuredId: 10, featuredImage: { id: 10, url: 'https://example.com/new-featured.jpg' } } ),
		defaults( { featuredImage: { id: 9, url: 'https://example.com/old-featured.jpg' } } )
	);

	assert.equal( preview.ogImage, 'https://example.com/new-featured.jpg' );
	assert.equal( preview.twitterImage, 'https://example.com/new-featured.jpg' );
} );

test( 'a replaced featured image without a URL falls through, not back to the old image', () => {
	const preview = boot().resolveSocialPreview(
		values( { featuredId: 10, featuredImage: { id: 10, url: '' } } ),
		defaults(
			{
				siteDefaultImage: 'https://example.com/site-default.jpg',
				featuredImage: { id: 9, url: 'https://example.com/old-featured.jpg' }
			}
		)
	);

	assert.equal( preview.ogImage, 'https://example.com/site-default.jpg' );
	assert.equal( preview.twitterImage, 'https://example.com/site-default.jpg' );
} );

test( 'an explicit summary card stays summary even with an image', () => {
	const preview = boot().resolveSocialPreview(
		values( { twCard: 'summary', ogImage: 'https://example.com/og.jpg' } ),
		defaults()
	);

	assert.equal( preview.card, 'summary' );
	assert.equal( preview.twitterImage, 'https://example.com/og.jpg' );
} );

test( 'a large card degrades to summary without a usable image', () => {
	const preview = boot().resolveSocialPreview( values( { twCard: 'summary_large_image' } ), defaults() );

	assert.equal( preview.card, 'summary' );
} );

test( 'an explicit summary card without an image stays summary', () => {
	const preview = boot().resolveSocialPreview( values( { twCard: 'summary' } ), defaults() );

	assert.equal( preview.card, 'summary' );
	assert.equal( preview.ogImage, '' );
	assert.equal( preview.twitterImage, '' );
} );

test( 'an uninitialized featured id falls through to the sitewide default', () => {
	const preview = boot().resolveSocialPreview(
		values( { featuredId: undefined } ),
		defaults(
			{
				siteDefaultImage: 'https://example.com/site-default.jpg',
				featuredImage: { id: 9, url: 'https://example.com/featured.jpg' }
			}
		)
	);

	assert.equal( preview.ogImage, 'https://example.com/site-default.jpg' );
	assert.equal( preview.twitterImage, 'https://example.com/site-default.jpg' );
} );

test( 'clearing every image resolves no image when no sitewide default exists', () => {
	const preview = boot().resolveSocialPreview(
		values( { ogImage: '', ogImageId: 0, twImage: '', twImageId: 0, featuredId: 0 } ),
		defaults()
	);

	assert.equal( preview.ogImage, '' );
	assert.equal( preview.twitterImage, '' );
	assert.equal( preview.card, 'summary' );
} );

test( 'a large card is restored when an image becomes available', () => {
	const resolver = boot();
	const empty = resolver.resolveSocialPreview( values( { twCard: 'summary_large_image' } ), defaults() );
	const filled = resolver.resolveSocialPreview(
		values( { twCard: 'summary_large_image', ogImage: 'https://example.com/og.jpg' } ),
		defaults()
	);

	assert.equal( empty.card, 'summary' );
	assert.equal( filled.card, 'summary_large_image' );
} );

test( 'an unsupported card preference follows image availability', () => {
	const resolver = boot();

	assert.equal( resolver.resolveSocialPreview( values( { twCard: 'player' } ), defaults() ).card, 'summary' );
	assert.equal(
		resolver.resolveSocialPreview(
			values( { twCard: 'player', ogImage: 'https://example.com/og.jpg' } ),
			defaults()
		).card,
		'summary_large_image'
	);
} );

test( 'an unusable custom URL is skipped in favour of the next candidate', () => {
	const preview = boot().resolveSocialPreview(
		values( { ogImage: 'javascript:alert(1)', featuredId: 9 } ),
		defaults( { featuredImage: { id: 9, url: 'https://example.com/featured.jpg' } } )
	);

	assert.equal( preview.ogImage, 'https://example.com/featured.jpg' );
} );

test( 'protocol relative and root relative image URLs are accepted', () => {
	const resolver = boot();

	assert.equal(
		resolver.resolveSocialPreview( values( { ogImage: '//cdn.example.com/image.jpg' } ), defaults() ).ogImage,
		'//cdn.example.com/image.jpg'
	);
	assert.equal(
		resolver.resolveSocialPreview( values( { ogImage: '/wp-content/uploads/image.jpg' } ), defaults() ).ogImage,
		'/wp-content/uploads/image.jpg'
	);
} );

test( 'surrounding whitespace is trimmed and unsafe schemes are rejected', () => {
	const resolver = boot();

	assert.equal(
		resolver.resolveSocialPreview( values( { ogImage: '  https://example.com/image.jpg  ' } ), defaults() ).ogImage,
		'https://example.com/image.jpg'
	);
	assert.equal( resolver.resolveSocialPreview( values( { ogImage: 'data:image/png;base64,AAAA' } ), defaults() ).ogImage, '' );
	assert.equal( resolver.resolveSocialPreview( values( { ogImage: 'example.com/image.jpg' } ), defaults() ).ogImage, '' );
	assert.equal( resolver.resolveSocialPreview( values( { ogImage: '//' } ), defaults() ).ogImage, '' );
	assert.equal( resolver.resolveSocialPreview( values( { ogImage: '/' } ), defaults() ).ogImage, '' );
	assert.equal( resolver.resolveSocialPreview( values( { ogImage: 'https://' } ), defaults() ).ogImage, '' );
} );

test( 'resolution never mutates the editor values or localized defaults', () => {
	const resolver = boot();
	const input = values( { twCard: 'summary_large_image', ogImage: 'https://example.com/og.jpg', ogImageId: 100 } );
	const local = defaults( { ogAttachmentImage: { id: 100, url: 'https://example.com/og-attachment.jpg' } } );
	const inputBefore = JSON.parse( JSON.stringify( input ) );
	const defaultsBefore = JSON.parse( JSON.stringify( local ) );

	resolver.resolveSocialPreview( input, local );

	assert.deepEqual( input, inputBefore );
	assert.deepEqual( local, defaultsBefore );
} );

test( 'the resolver is safe with missing input shapes', () => {
	const resolver = boot();

	assert.deepEqual( JSON.parse( JSON.stringify( resolver.resolveSocialPreview( {}, {} ) ) ), { ogImage: '', twitterImage: '', card: 'summary' } );
	assert.deepEqual( JSON.parse( JSON.stringify( resolver.resolveSocialPreview( null, null ) ) ), { ogImage: '', twitterImage: '', card: 'summary' } );
} );

test( 'the general description override stays literal like the frontend', () => {
	const resolver = boot();

	assert.equal( resolver.resolveSocialDescription( '%%title%%', 'Fallback description' ), '%%title%%' );
	assert.equal( resolver.resolveSocialDescription( '  Custom description  ', 'Fallback description' ), 'Custom description' );
	assert.equal( resolver.resolveSocialDescription( '', 'Fallback description' ), 'Fallback description' );
	assert.equal( resolver.resolveSocialDescription( '   ', 'Fallback description' ), 'Fallback description' );
	assert.equal( resolver.resolveSocialDescription( null, 'Fallback description' ), 'Fallback description' );
	assert.equal( resolver.resolveSocialDescription( undefined, undefined ), '' );
} );

test( 'the shared resolver makes no network or DOM access', () => {
	// The sandbox intentionally omits document, fetch, XMLHttpRequest and
	// localStorage. A successful boot and resolution proves the module is
	// pure and cannot start a request or touch the editor DOM.
	const preview = boot().resolveSocialPreview(
		values( { ogImage: 'https://example.com/og.jpg' } ),
		defaults( { siteDefaultImage: 'https://example.com/site-default.jpg' } )
	);

	assert.equal( preview.ogImage, 'https://example.com/og.jpg' );
} );
