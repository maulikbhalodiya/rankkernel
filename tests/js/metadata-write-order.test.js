'use strict';

/**
 * Behavioral regression tests for the debounced metadata write path.
 *
 * The sidebar keeps a local draft per field and flushes it through
 * pushValue() after a short delay. Each flush must merge into the latest
 * editor store state, not into the metadata snapshot captured by the render
 * that scheduled the timer. Otherwise two fields edited in quick succession
 * can overwrite each other with stale values.
 */

const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { readFileSync } = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

const root = path.resolve( __dirname, '..', '..' );

function source() {
	return readFileSync( path.join( root, 'assets', 'js', 'metadata-sidebar.js' ), 'utf8' );
}

function walk( code, from, onChar ) {
	const openers = '([{';
	const closers = ')]}';
	let depth = 0;
	let quote = null;
	let lineComment = false;
	let blockComment = false;

	for ( let i = from; i < code.length; i++ ) {
		const ch = code[ i ];
		const next = code[ i + 1 ];

		if ( lineComment ) {
			if ( '\n' === ch ) {
				lineComment = false;
			}
			continue;
		}
		if ( blockComment ) {
			if ( '*' === ch && '/' === next ) {
				blockComment = false;
				i++;
			}
			continue;
		}
		if ( quote ) {
			if ( '\\' === ch ) {
				i++;
				continue;
			}
			if ( ch === quote ) {
				quote = null;
			}
			continue;
		}
		if ( "'" === ch || '"' === ch || '`' === ch ) {
			quote = ch;
			continue;
		}
		if ( '/' === ch && '/' === next ) {
			lineComment = true;
			i++;
			continue;
		}
		if ( '/' === ch && '*' === next ) {
			blockComment = true;
			i++;
			continue;
		}
		if ( openers.includes( ch ) ) {
			depth++;
		} else if ( closers.includes( ch ) ) {
			depth--;
		}

		const stop = onChar( ch, depth, i );
		if ( undefined !== stop ) {
			return stop;
		}
	}

	throw new Error( 'unterminated source starting at ' + from );
}

function functionSource( code, name ) {
	const start = code.indexOf( 'function ' + name + '(' );
	assert.notEqual( start, -1, name + ' function must exist' );
	const brace = code.indexOf( '{', start );
	const end = walk( code, brace, ( ch, depth, i ) => ( '}' === ch && 0 === depth ? i : undefined ) );
	return code.slice( start, end + 1 );
}

function clone( value ) {
	return JSON.parse( JSON.stringify( value ) );
}

function initialMeta() {
	return {
		title: '',
		description: '',
		canonical: '',
		robots: {
			index: true,
			follow: true,
			noarchive: false,
			noimageindex: false,
			nosnippet: false,
			max_snippet: '',
			max_image_preview: '',
			max_video_preview: ''
		},
		og: { title: '', description: '', image: '', image_id: 0, type: '' },
		twitter: { card: 'summary_large_image', title: '', description: '', image: '', image_id: 0 },
		focus_keywords: [],
		schema: [],
		flags: { pillar: false, cornerstone: false, breadcrumb_title: '' }
	};
}

function sandboxFor( store ) {
	const sandbox = {
		META_KEY: '_rankkernel_meta_data',
		meta: clone( store ),
		window: {
			wp: {
				data: {
					select() {
						return {
							getEditedPostAttribute() {
								return { _rankkernel_meta_data: store };
							}
						};
					}
				}
			}
		},
		requireStore() {
			return true;
		},
		writeMeta( next ) {
			sandbox.writes.push( clone( next ) );
			Object.keys( next ).forEach( ( key ) => {
				store[ key ] = clone( next[ key ] );
			} );
		},
		isValidHttpUrl() {
			return true;
		},
		schemaObject( value ) {
			return value && 'object' === typeof value && ! Array.isArray( value ) ? value : {};
		},
		schemaFieldsOf( value ) {
			return value && value.fields && 'object' === typeof value.fields && ! Array.isArray( value.fields ) ? value.fields : {};
		},
		writes: []
	};

	return sandbox;
}

function pushValueForTest() {
	const code = source();
	const helpers = [ 'defaultMeta', 'strOrEmpty', 'withMeta' ];

	if ( code.includes( 'function currentMeta(' ) ) {
		helpers.push( 'currentMeta' );
	}

	const store = initialMeta();
	const sandbox = sandboxFor( store );
	const prelude = helpers.map( ( name ) => functionSource( code, name ) ).join( '\n\n' );

	vm.runInNewContext(
		prelude + '\n\n' + functionSource( code, 'pushValue' ) + '\nresult = pushValue;',
		sandbox
	);

	return { pushValue: sandbox.result, store, writes: sandbox.writes };
}

test( 'two rapidly edited fields preserve both latest values', () => {
	const { pushValue, store, writes } = pushValueForTest();

	pushValue( 'twitter.title', 'New Twitter title' );
	pushValue( 'twitter.description', 'New Twitter description' );

	assert.equal( writes.length, 2, 'each field write should reach the editor store once' );
	assert.equal( store.twitter.title, 'New Twitter title', 'the first field must survive the second flush' );
	assert.equal( store.twitter.description, 'New Twitter description', 'the second field must be written' );
	assert.equal( store.og.title, '', 'unrelated fields must remain unchanged' );
} );

test( 'rapid general title and description writes preserve both values', () => {
	const { pushValue, store } = pushValueForTest();

	pushValue( 'title', 'New general title' );
	pushValue( 'description', 'New general description' );

	assert.equal( store.title, 'New general title' );
	assert.equal( store.description, 'New general description' );
	assert.equal( store.twitter.title, '', 'social fields must remain unchanged' );
} );

test( 'repeated edits to the same field keep the latest value', () => {
	const { pushValue, store } = pushValueForTest();

	pushValue( 'twitter.title', 'First value' );
	pushValue( 'twitter.title', 'Second value' );

	assert.equal( store.twitter.title, 'Second value' );
} );

test( 'an explicit empty value is not replaced by a stale value', () => {
	const { pushValue, store } = pushValueForTest();

	store.twitter.title = 'Existing value';
	pushValue( 'twitter.title', '' );

	assert.equal( store.twitter.title, '' );
} );

test( 'currentMeta prefers the latest store metadata over the render snapshot', () => {
	const code = source();
	const prelude = [ 'defaultMeta', 'strOrEmpty', 'withMeta', 'currentMeta' ]
		.map( ( name ) => functionSource( code, name ) )
		.join( '\n\n' );
	const stale = initialMeta();
	stale.twitter.title = 'Stale render value';
	const latest = initialMeta();
	latest.twitter.title = 'Latest store value';
	const sandbox = {
		META_KEY: '_rankkernel_meta_data',
		meta: stale,
		window: {
			wp: {
				data: {
					select() {
						return {
							getEditedPostAttribute() {
								return { _rankkernel_meta_data: latest };
							}
						};
					}
				}
			}
		}
	};

	vm.runInNewContext( prelude + '\nresult = currentMeta;', sandbox );

	assert.equal( sandbox.result().twitter.title, 'Latest store value' );
} );

test( 'currentMeta falls back to the render snapshot when the store is unavailable', () => {
	const code = source();
	const prelude = [ 'defaultMeta', 'strOrEmpty', 'withMeta', 'currentMeta' ]
		.map( ( name ) => functionSource( code, name ) )
		.join( '\n\n' );
	const stale = initialMeta();
	stale.twitter.title = 'Render fallback';
	const sandbox = {
		META_KEY: '_rankkernel_meta_data',
		meta: stale,
		window: {}
	};

	vm.runInNewContext( prelude + '\nresult = currentMeta;', sandbox );

	assert.equal( sandbox.result().twitter.title, 'Render fallback' );
} );

test( 'schema writes merge over the latest store metadata', () => {
	const code = source();
	const prelude = [ 'defaultMeta', 'strOrEmpty', 'withMeta', 'currentMeta', 'saveSchema' ]
		.map( ( name ) => functionSource( code, name ) )
		.join( '\n\n' );
	const stale = initialMeta();
	stale.title = 'Stale title';
	const store = initialMeta();
	store.title = 'Latest title';
	const sandbox = {
		META_KEY: '_rankkernel_meta_data',
		meta: stale,
		window: {
			wp: {
				data: {
					select() {
						return {
							getEditedPostAttribute() {
								return { _rankkernel_meta_data: store };
							}
						};
					}
				}
			}
		},
		requireStore() {
			return true;
		},
		writeMeta( next ) {
			Object.keys( next ).forEach( ( key ) => {
				store[ key ] = clone( next[ key ] );
			} );
		}
	};

	vm.runInNewContext( prelude + '\nresult = saveSchema;', sandbox );
	sandbox.result( { type: 'Article' } );

	assert.equal( store.title, 'Latest title', 'the async schema write must preserve the latest title' );
	assert.deepEqual( store.schema, { type: 'Article' } );
} );

test( 'flushing pending drafts writes every path once and clears its timer', () => {
	const code = source();
	const prelude = functionSource( code, 'flushPending' );
	const pendingRef = {
		current: {
			'twitter.title': 'Pending Twitter title',
			'twitter.description': 'Pending Twitter description'
		}
	};
	const timers = {
		'twitter.title': 101,
		'twitter.description': 202
	};
	const cleared = [];
	const writes = [];
	const sandbox = {
		pendingRef,
		timers,
		clearTimeout( id ) {
			cleared.push( id );
		},
		pushValue( path, value ) {
			writes.push( [ path, value ] );
		}
	};

	vm.runInNewContext( prelude + '\nresult = flushPending;', sandbox );
	sandbox.result();

	assert.deepEqual( writes, [
		[ 'twitter.title', 'Pending Twitter title' ],
		[ 'twitter.description', 'Pending Twitter description' ]
	] );
	assert.deepEqual( cleared, [ 101, 202 ] );
	assert.deepEqual( pendingRef.current, {} );
	assert.deepEqual( timers, {} );
} );
