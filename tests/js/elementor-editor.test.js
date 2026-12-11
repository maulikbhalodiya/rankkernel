'use strict';

/**
 * Elementor editor panel: debounced save store behaviour.
 *
 * The panel is a classic script, so each test runs it in a vm sandbox with
 * a minimal fake window and document, mirroring admin-announce.test.js. The
 * store under test is the file's own createStore() seam with injected
 * timers and fetch, so no network or Elementor chrome is needed.
 */

const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { readFileSync } = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

const root = path.resolve( __dirname, '..', '..' );

function source() {
	return readFileSync( path.join( root, 'assets', 'js', 'elementor-editor.js' ), 'utf8' );
}

function fakeDocument() {
	return {
		readyState: 'complete',
		listeners: {},
		addEventListener( type, handler ) {
			this.listeners[ type ] = handler;
		},
		getElementById() {
			return null;
		},
		querySelector() {
			return null;
		},
		querySelectorAll() {
			return [];
		},
		createElement() {
			throw new Error( 'mount must not run in store-only tests' );
		},
		body: null
	};
}

function run( extra ) {
	const warnings = [];
	const sandbox = Object.assign(
		{
			document: fakeDocument(),
			console: {
				warn( message ) {
					warnings.push( String( message ) );
				}
			},
			location: { href: 'https://example.test/wp-admin/' }
		},
		extra || {}
	);

	sandbox.window = sandbox;

	vm.runInNewContext( source(), sandbox );

	return { sandbox, warnings, api: sandbox.RankKernelElementor };
}

function makeTimers() {
	let nextId = 0;
	let queue = [];

	return {
		setTimeoutImpl( fn ) {
			nextId += 1;
			queue.push( { id: nextId, fn } );

			return nextId;
		},
		clearTimeoutImpl( handle ) {
			queue = queue.filter( ( entry ) => entry.id !== handle );
		},
		tick() {
			const run = queue.slice();

			queue = [];
			run.forEach( ( entry ) => entry.fn() );
		},
		pending() {
			return queue.length;
		}
	};
}

function makeFetch() {
	const calls = [];
	const responders = [];

	function impl( url, init ) {
		calls.push( { url, init } );

		return new Promise( ( resolve, reject ) => {
			responders.push( { resolve, reject } );
		} );
	}

	return { calls, responders, impl };
}

function okResponse( data ) {
	return {
		ok: true,
		json() {
			return data === undefined ? {} : data;
		}
	};
}

function flushMicrotasks() {
	return new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
}

/* Values built inside the vm sandbox carry that realm's prototypes, so
 * strict deep comparisons fail on identical structure. Round-tripping
 * through JSON normalizes them to this realm before comparing. */
function plain( value ) {
	return JSON.parse( JSON.stringify( value ) );
}

function storeForTest( overrides ) {
	const { api } = run();
	const timers = makeTimers();
	const fetch = makeFetch();

	const store = api.createStore(
		Object.assign(
			{
				documentId: 7,
				restBase: 'posts',
				nonce: 'test-nonce',
				initialMeta: {},
				initialPrimaryTerms: {},
				initialSlug: 'hello',
				fetchImpl: fetch.impl,
				setTimeoutImpl: timers.setTimeoutImpl,
				clearTimeoutImpl: timers.clearTimeoutImpl
			},
			overrides || {}
		)
	);

	return { store, timers, fetch, api };
}

function payloadOf( call ) {
	return JSON.parse( call.init.body );
}

test( 'empty config never throws and mounts nothing', () => {
	const document = fakeDocument();
	let appended = 0;

	document.body = { appendChild() { appended += 1; } };

	assert.doesNotThrow( () => run( { document } ) );
	assert.equal( appended, 0 );
} );

test( 'config without an editor API warns once and mounts nothing', () => {
	const document = fakeDocument();
	let appended = 0;

	document.body = { appendChild() { appended += 1; } };

	const { warnings } = run( {
		document,
		rankkernelElementor: { documentId: 7, restBase: 'posts' }
	} );

	assert.equal( warnings.length, 1 );
	assert.match( warnings[ 0 ], /Elementor editor API not found/ );
	assert.equal( appended, 0 );
} );

test( 'debounce coalesces rapid drafts into a single PUT', async () => {
	const { store, timers, fetch } = storeForTest();

	store.setDraft( 'title', 'First' );
	store.setDraft( 'description', 'Second' );

	assert.equal( fetch.calls.length, 0 );
	assert.equal( timers.pending(), 1 );

	timers.tick();
	await flushMicrotasks();

	assert.equal( fetch.calls.length, 1 );

	const body = payloadOf( fetch.calls[ 0 ] );

	assert.equal( fetch.calls[ 0 ].url, '/wp-json/wp/v2/posts/7' );
	assert.equal( fetch.calls[ 0 ].init.method, 'PUT' );
	assert.equal( fetch.calls[ 0 ].init.headers[ 'X-WP-Nonce' ], 'test-nonce' );
	assert.equal( body.meta._rankkernel_meta_data.title, 'First' );
	assert.equal( body.meta._rankkernel_meta_data.description, 'Second' );
	assert.ok( body.meta._rankkernel_primary_terms );
} );

test( 'generation guard drops stale responses', async () => {
	const { store, fetch } = storeForTest();

	store.setDraft( 'title', 'Older value' );

	const first = store.flush();

	assert.equal( fetch.calls.length, 1 );

	store.setDraft( 'title', 'Newer value' );

	const second = store.flush();

	assert.equal( fetch.calls.length, 2 );
	assert.equal( store.getGeneration(), 2 );

	fetch.responders[ 0 ].resolve( okResponse( { meta: { _rankkernel_meta_data: { title: 'Older value' } } } ) );
	await first;
	await flushMicrotasks();

	assert.equal( store.getStatus(), 'saving' );
	assert.equal( store.getMeta().title, '' );

	fetch.responders[ 1 ].resolve( okResponse( { meta: { _rankkernel_meta_data: { title: 'Newer value' } } } ) );
	const outcome = await second;
	await flushMicrotasks();

	assert.deepEqual( plain( outcome ), { saved: true } );
	assert.equal( store.getStatus(), 'saved' );
	assert.equal( store.getMeta().title, 'Newer value' );
} );

test( 'flush merges only changed fields over the base', async () => {
	const { store, timers, fetch } = storeForTest( {
		initialMeta: { title: 'Keep me', description: 'Replace me' }
	} );

	store.setDraft( 'description', 'Replaced' );
	timers.tick();
	await flushMicrotasks();

	assert.equal( fetch.calls.length, 1 );

	const meta = payloadOf( fetch.calls[ 0 ] ).meta._rankkernel_meta_data;

	assert.equal( meta.title, 'Keep me' );
	assert.equal( meta.description, 'Replaced' );
	assert.equal( meta.robots.index, true );
	assert.deepEqual( meta.focus_keywords, [] );
} );

test( 'failure sets the failed status and retry resends the draft', async () => {
	const { store, timers, fetch } = storeForTest();

	store.setDraft( 'title', 'Retry me' );
	timers.tick();

	const failed = fetch.calls.length;

	assert.equal( failed, 1 );

	fetch.responders[ 0 ].reject( new Error( 'network error' ) );
	await flushMicrotasks();

	assert.equal( store.getStatus(), 'failed' );
	assert.notEqual( store.getState().lastError, '' );
	assert.deepEqual( plain( store.getPending() ), { title: 'Retry me' } );

	const retried = store.retry();

	assert.equal( fetch.calls.length, 2 );

	fetch.responders[ 1 ].resolve( okResponse() );

	const outcome = await retried;
	await flushMicrotasks();

	assert.deepEqual( plain( outcome ), { saved: true } );
	assert.equal( store.getStatus(), 'saved' );
	assert.deepEqual( plain( store.getPending() ), {} );
} );

test( 'document switch clears drafts and invalidates in-flight saves', async () => {
	const { store, timers, fetch } = storeForTest();

	store.setDraft( 'title', 'Old document draft' );

	assert.equal( timers.pending(), 1 );

	store.setDocument( { documentId: 99, meta: { title: 'New document' }, primaryTerms: {}, slug: 'new-doc' } );

	assert.deepEqual( plain( store.getPending() ), {} );
	assert.equal( timers.pending(), 0 );

	const idle = await store.flush();

	assert.deepEqual( plain( idle ), { flushed: false } );
	assert.equal( fetch.calls.length, 0 );

	store.setDraft( 'title', 'In flight' );

	const pending = store.flush();

	assert.equal( fetch.calls.length, 1 );

	store.setDocument( { documentId: 100, meta: { title: 'Third document' }, primaryTerms: {}, slug: 'third' } );

	fetch.responders[ 0 ].resolve( okResponse( { meta: { _rankkernel_meta_data: { title: 'In flight' } } } ) );

	const outcome = await pending;

	assert.deepEqual( plain( outcome ), { ignored: true } );
	assert.equal( store.getMeta().title, 'Third document' );
	assert.equal( store.getStatus(), 'saved' );
} );

test( 'slug round-trips through the REST readback', async () => {
	const { store, timers, fetch } = storeForTest();

	store.setDraft( 'slug', 'edited-slug' );
	timers.tick();
	await flushMicrotasks();

	assert.equal( payloadOf( fetch.calls[ 0 ] ).slug, 'edited-slug' );

	fetch.responders[ 0 ].resolve( okResponse( { slug: 'server-slug' } ) );
	await flushMicrotasks();

	assert.equal( store.getSlug(), 'server-slug' );
} );

test( 'invalid canonical and image URLs never schedule a save', () => {
	const { store, timers, fetch } = storeForTest();

	assert.equal( store.setDraft( 'canonical', 'not a url' ), false );
	assert.equal( store.setDraft( 'og.image', 'not a url' ), false );
	assert.equal( store.setDraft( 'twitter.image', 'not a url' ), false );
	assert.equal( timers.pending(), 0 );
	assert.deepEqual( plain( store.getPending() ), {} );
	assert.equal( fetch.calls.length, 0 );
} );

test( 'schema visibility follows the minimal type map', () => {
	const { api } = run();

	assert.equal( api.schemaFieldVisible( 'headline', '' ), true );
	assert.equal( api.schemaFieldVisible( 'headline', 'Product' ), true );
	assert.equal( api.schemaFieldVisible( 'sku', 'Product' ), true );
	assert.equal( api.schemaFieldVisible( 'sku', 'Event' ), false );
	assert.equal( api.schemaFieldVisible( 'ingredients', 'Recipe' ), true );
	assert.equal( api.schemaFieldVisible( 'ingredients', '' ), false );
} );

test( 'primary-first keyword order survives a save round-trip', async () => {
	const { store, timers, fetch } = storeForTest();

	store.setDraft( 'focus_keywords', [ 'primary kw', 'secondary kw' ] );
	timers.tick();
	await flushMicrotasks();

	const sent = plain( payloadOf( fetch.calls[ 0 ] ).meta._rankkernel_meta_data.focus_keywords );

	assert.deepEqual( sent, [ 'primary kw', 'secondary kw' ] );

	fetch.responders[ 0 ].resolve(
		okResponse( { meta: { _rankkernel_meta_data: { focus_keywords: [ 'primary kw', 'secondary kw' ] } } } )
	);
	await flushMicrotasks();

	assert.deepEqual( plain( store.getMeta().focus_keywords ), [ 'primary kw', 'secondary kw' ] );
} );

test( 'status transitions reach the onStatus subscriber, including failure', async () => {
	const seen = [];
	const { store, timers, fetch } = storeForTest( {
		onStatus( status, error ) {
			seen.push( [ status, error || '' ] );
		}
	} );

	store.setDraft( 'title', 'Hello' );
	timers.tick();
	await flushMicrotasks();

	assert.ok( seen.some( ( entry ) => entry[ 0 ] === 'saving' ), 'expected a saving status' );

	fetch.responders[ 0 ].resolve( { ok: false, status: 403 } );
	await flushMicrotasks();

	assert.ok( seen.some( ( entry ) => entry[ 0 ] === 'failed' ), 'expected a failed status, got: ' + JSON.stringify( seen ) );
	assert.equal( store.getStatus(), 'failed' );

	/* Retry reuses the same notification path back to saved. */
	store.retry();
	timers.tick();
	await flushMicrotasks();

	fetch.responders[ 1 ].resolve( {
		ok: true,
		json() {
			return Promise.resolve( { meta: { _rankkernel_meta_data: { title: 'Hello' } }, slug: 'hello' } );
		}
	} );
	await flushMicrotasks();

	assert.equal( store.getStatus(), 'saved' );
	assert.ok( seen.some( ( entry ) => entry[ 0 ] === 'saved' ), 'expected a saved status' );
} );

test( 'slow first flush then newer edit converges on the newer write', async () => {
	const { store, fetch } = storeForTest();

	store.setDraft( 'title', 'Slow value' );

	const first = store.flush();

	assert.equal( fetch.calls.length, 1 );

	store.setDraft( 'title', 'Newer value' );

	const second = store.flush();

	assert.equal( fetch.calls.length, 2 );

	/* The server receives both writes in order. */
	assert.equal( payloadOf( fetch.calls[ 0 ] ).meta._rankkernel_meta_data.title, 'Slow value' );
	assert.equal( payloadOf( fetch.calls[ 1 ] ).meta._rankkernel_meta_data.title, 'Newer value' );

	/* The stale first response must not clobber the newer write. */
	fetch.responders[ 0 ].resolve( okResponse( { meta: { _rankkernel_meta_data: { title: 'Slow value' } } } ) );

	const firstOutcome = await first;

	await flushMicrotasks();
	assert.deepEqual( plain( firstOutcome ), { ignored: true } );

	fetch.responders[ 1 ].resolve( okResponse( { meta: { _rankkernel_meta_data: { title: 'Newer value' } } } ) );

	const secondOutcome = await second;

	await flushMicrotasks();
	assert.deepEqual( plain( secondOutcome ), { saved: true } );
	assert.equal( store.getMeta().title, 'Newer value' );
	assert.equal( store.getStatus(), 'saved' );
} );

function textNodeForCollector( value ) {
	return { nodeValue: value, parentNode: { tagName: 'P' } };
}

function collectorApi() {
	const doc = fakeDocument();

	doc.createTreeWalker = function ( root ) {
		let index = -1;
		const list = root.__nodes || [];

		return {
			nextNode() {
				index += 1;

				return index < list.length ? list[ index ] : null;
			}
		};
	};

	return run( { document: doc } ).api;
}

test( 'collectEditorText flags truncation only when the node cap is hit', () => {
	const api = collectorApi();
	const cap = api.MAX_TEXT_NODES;

	const small = api.collectEditorText( { __nodes: [ textNodeForCollector( 'one' ), textNodeForCollector( 'two' ) ] } );

	assert.equal( small.text, 'one\ntwo' );
	assert.equal( small.truncated, false );

	const big = [];

	for ( let i = 0; i < cap + 5; i++ ) {
		big.push( textNodeForCollector( 'w' + i ) );
	}

	const capped = api.collectEditorText( { __nodes: big } );

	assert.equal( capped.truncated, true );
	assert.equal( capped.text.split( '\n' ).length, cap );
} );
