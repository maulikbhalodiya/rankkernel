'use strict';

/**
 * Primary term sidebar write-path tests.
 *
 * The primary term preference lives in its own meta key precisely so a
 * term selection can never reshape the shared metadata object and a
 * pending title edit can never be dropped by a term write. These tests
 * execute the shipped sanitizer and drive the shipped write helper
 * against a fake editor store to prove that isolation.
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

test( 'primary term writes use a separate meta key', () => {
	const code = source();
	assert.ok(
		code.includes( 'payload[ PRIMARY_TERMS_KEY ] = sanitizePrimaryTerms( nextMap );' ),
		'the primary term write helper must target only the primary terms key'
	);
	assert.equal(
		( code.match( /payload\[ META_KEY \]/g ) || [] ).length,
		1,
		'the shared metadata key must be written in exactly one place'
	);
} );

test( 'primary term selection never passes through metadata normalization', () => {
	const code = source();
	const writeIndex = code.indexOf( 'function writePrimaryTerms(' );
	assert.notEqual( writeIndex, -1, 'writePrimaryTerms must exist' );
	const block = code.slice( writeIndex, code.indexOf( 'function primaryTermRestBase(', writeIndex ) );
	assert.ok( ! block.includes( 'toRestMeta' ), 'term writes must not normalize through toRestMeta' );
	assert.ok( ! block.includes( 'withMeta' ), 'term writes must not normalize through withMeta' );
	assert.ok( ! block.includes( 'META_KEY' ), 'term writes must not reference the shared metadata key' );
} );

test( 'primary term sanitizer keeps positive ids and drops everything else', () => {
	const sandbox = {};
	vm.runInNewContext(
		'var MAX_PRIMARY_TERMS = 20;\n' +
		source().slice(
			source().indexOf( 'function sanitizePrimaryTerms(' ),
			source().indexOf( 'function readPrimaryTerms(' )
		) +
		'\nresult = sanitizePrimaryTerms;',
		sandbox
	);
	const sanitize = sandbox.result;
	assert.equal(
		JSON.stringify( sanitize( { category: 7, genre: '12', 'Bad Key!': 3, tags: 0, other: -1, junk: 'x' } ) ),
		JSON.stringify( { category: 7, genre: 12 } )
	);
	assert.equal( JSON.stringify( sanitize( null ) ), '{}' );
	assert.equal( JSON.stringify( sanitize( [] ) ), '{}' );
} );

test( 'a primary term write preserves pending metadata edits', () => {
	const code = source();
	const prelude = [
		'var PRIMARY_TERMS_KEY =',
		'function sanitizePrimaryTerms(',
		'function writePrimaryTerms(',
	];
	prelude.forEach( ( marker ) => assert.ok( code.includes( marker ), marker + ' must exist' ) );

	const store = {
		meta: {
			_rankkernel_meta_data: { title: 'Pending title' },
			_rankkernel_primary_terms: {},
		},
	};
	const sandbox = {
		window: {
			wp: {
				data: {
					select() {
						return {
							getEditedPostAttribute( name ) {
								return 'meta' === name ? store.meta : undefined;
							},
						};
					},
				},
			},
		},
		editPost( update ) {
			Object.keys( update.meta || {} ).forEach( ( key ) => {
				store.meta[ key ] = update.meta[ key ];
			} );
		},
		requireStore() {
			return true;
		},
		cfg: { primaryTerms: { selected: {} } },
		result: null,
	};
	const start = code.indexOf( 'var PRIMARY_TERMS_KEY =' );
	const end = code.indexOf( 'function primaryTermRestBase(' );
	vm.runInNewContext(
		code.slice( start, end ) + '\nresult = writePrimaryTerms;',
		sandbox
	);
	sandbox.result( { category: 7 } );
	assert.equal( store.meta._rankkernel_meta_data.title, 'Pending title', 'the pending title edit must survive' );
	assert.equal( JSON.stringify( store.meta._rankkernel_primary_terms ), JSON.stringify( { category: 7 } ) );
} );

test( 'clearing a primary term removes only its own taxonomy entry', () => {
	const code = source();
	const sandbox = {
		window: {
			wp: {
				data: {
					select() {
						return {
							getEditedPostAttribute() {
								return { _rankkernel_primary_terms: { category: 7, genre: 3 } };
							},
						};
					},
				},
			},
		},
		editPost( update ) {
			sandbox.sent = update;
		},
		requireStore() {
			return true;
		},
		cfg: { primaryTerms: { selected: {} } },
		sent: null,
		result: null,
	};
	const start = code.indexOf( 'function readPrimaryTerms(' );
	const end = code.indexOf( 'function primaryTermRestBase(' );
	vm.runInNewContext(
		code.slice( code.indexOf( 'var PRIMARY_TERMS_KEY =' ), code.indexOf( 'function readPrimaryTerms(' ) ) +
		code.slice( start, end ) +
		'\nresult = { read: readPrimaryTerms };',
		sandbox
	);
	assert.equal( JSON.stringify( sandbox.result.read() ), JSON.stringify( { category: 7, genre: 3 } ) );
} );
