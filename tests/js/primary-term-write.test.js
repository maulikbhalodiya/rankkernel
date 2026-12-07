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

function outerFunction( code, name ) {
	const start = code.indexOf( '\n\tfunction ' + name + '(' );
	assert.notEqual( start, -1, name + ' must exist at file scope' );
	const end = code.indexOf( '\n\tfunction ', start + 10 );
	assert.notEqual( end, -1, name + ' must end before the next file-scope function' );
	return code.slice( start, end );
}

function nestedFunction( code, name, after ) {
	const start = code.indexOf( 'function ' + name + '(', after );
	assert.notEqual( start, -1, name + ' must exist' );
	const end = code.indexOf( 'function PrimaryTermSelect(', start );
	assert.notEqual( end, -1, name + ' must end before the select component' );
	return code.slice( start, end );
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
	const code = source();
	const sandbox = {};
	vm.runInNewContext(
		'var MAX_PRIMARY_TERMS = 20;\n' + outerFunction( code, 'sanitizePrimaryTerms' ) + '\nresult = sanitizePrimaryTerms;',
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

test( 'the primary term section is a real component with unconditional hooks', () => {
	const code = source();
	assert.ok(
		code.includes( 'el( PrimaryTermSection, null )' ),
		'the section must mount as a component so hooks stay ordered across tab switches'
	);
	const start = code.indexOf( 'function PrimaryTermSection(' );
	assert.notEqual( start, -1, 'PrimaryTermSection must exist' );
	const end = code.indexOf( 'function PrimaryTermSelect(', start );
	const body = code.slice( start, end );
	const hookAt = body.indexOf( 'useSelect(' );
	assert.notEqual( hookAt, -1, 'the section must subscribe to the editor store' );
	const earlyReturn = body.indexOf( 'return null' );
	assert.ok(
		-1 === earlyReturn || hookAt < earlyReturn,
		'no early return may precede the store subscription'
	);
} );

test( 'a primary term write preserves pending metadata edits', () => {
	const code = source();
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
	const prelude = 'var PRIMARY_TERMS_KEY = \'_rankkernel_primary_terms\';\nvar MAX_PRIMARY_TERMS = 20;\n' +
		outerFunction( code, 'sanitizePrimaryTerms' ) + '\n';
	vm.runInNewContext(
		prelude + nestedFunction( code, 'writePrimaryTerms', 0 ) + '\nresult = writePrimaryTerms;',
		sandbox
	);
	sandbox.result( { category: 7 } );
	assert.equal( store.meta._rankkernel_meta_data.title, 'Pending title', 'the pending title edit must survive' );
	assert.equal( JSON.stringify( store.meta._rankkernel_primary_terms ), JSON.stringify( { category: 7 } ) );
} );

test( 'reading stored preferences prefers the live editor store', () => {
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
	const readStart = code.indexOf( 'function readPrimaryTerms(' );
	assert.notEqual( readStart, -1, 'readPrimaryTerms must exist' );
	const prelude = 'var PRIMARY_TERMS_KEY = \'_rankkernel_primary_terms\';\nvar MAX_PRIMARY_TERMS = 20;\n' +
		outerFunction( code, 'sanitizePrimaryTerms' ) + '\n';
	vm.runInNewContext(
		prelude + code.slice( readStart, code.indexOf( 'function writePrimaryTerms(', readStart ) ) +
		'\nresult = { read: readPrimaryTerms };',
		sandbox
	);
	assert.equal( JSON.stringify( sandbox.result.read() ), JSON.stringify( { category: 7, genre: 3 } ) );
} );
