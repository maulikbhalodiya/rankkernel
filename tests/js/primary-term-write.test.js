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
	const end = code.indexOf( '\n\t\tfunction ', start + 10 );
	assert.notEqual( end, -1, name + ' must end before the next nested function' );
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
	const block = code.slice( writeIndex, writeIndex + 600 );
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
		JSON.stringify( sanitize( { category: 7, genre: '12', nested: [7], flag: true, zero: 0 } ) ),
		JSON.stringify( { category: 7, genre: 12 } )
	);
	assert.equal( JSON.stringify( sanitize( null ) ), '{}' );
	assert.equal( JSON.stringify( sanitize( [] ) ), '{}' );
} );

test( 'the section is a hoisted component receiving live store props', () => {
	const code = source();
	assert.ok(
		code.includes( '\n\tfunction PrimaryTermSection( props )' ) && ! code.includes( '\n\t\tfunction PrimaryTermSection( props )' ),
		'PrimaryTermSection must be hoisted to module scope, not nested in a component'
	);
	const mountAt = code.indexOf( 'el( PrimaryTermSection, {' );
	assert.notEqual( mountAt, -1, 'the section must mount with props' );
	assert.ok(
		code.includes( 'stored: primaryTermsStored' ) && code.includes( 'onChange: handlePrimaryChange' ),
		'the parent must pass the live map and the change handler as props'
	);
} );

test( 'no early return precedes any store subscription', () => {
	const code = source();
	const start = code.indexOf( 'function PrimaryTermSelect(' );
	assert.notEqual( start, -1, 'PrimaryTermSelect must exist' );
	const end = code.indexOf( 'function PrimaryTermSection(', start );
	const block = code.slice( start, end );
	const lastHook = block.lastIndexOf( 'var selectedRecord = useSelect(' );
	assert.notEqual( lastHook, -1 );
	const guardReturn = block.indexOf( 'if ( taxFinished && ! taxRecord )' );
	assert.notEqual( guardReturn, -1, 'the unresolvable-taxonomy guard must exist' );
	assert.ok(
		lastHook < guardReturn,
		'all store subscriptions must run before the unresolvable-taxonomy early return'
	);
} );

test( 'the disabled and loading notes are exposed to assistive technology', () => {
	const code = source();
	assert.ok( code.includes( "'aria-describedby': describedBy" ), 'the select must reference its help text' );
	assert.ok( code.includes( "id: noteId" ), 'the note must carry an id for the reference' );
} );

test( 'the parent subscribes to live state through the shared reader', () => {
	const code = source();
	const start = code.indexOf( 'var primaryTermsStored = useSelect(' );
	assert.notEqual( start, -1, 'the parent must subscribe to the primary terms store' );
	const block = code.slice( start, start + 300 );
	assert.ok( block.includes( 'return readPrimaryTerms();' ), 'the subscription must use the shared reader instead of duplicating it' );
} );

test( 'the control labels use a translatable format string', () => {
	const code = source();
	assert.ok(
		code.includes( "sprintf( __( 'Primary %s', 'rankkernel' ), taxonomy.label )" ),
		'the control label must allow translator reordering'
	);
	assert.ok(
		! code.includes( "__( 'Primary', 'rankkernel' ) + ' ' " ),
		'no concatenated label fragments may remain'
	);
} );

test( 'the control stays disabled until term records resolve', () => {
	const code = source();
	assert.ok( code.includes( 'disabled: ! recordsReady' ), 'the select must stay disabled while records load' );
	assert.ok( code.includes( "'Loading terms" ), 'a loading note must explain the disabled state' );
	assert.ok( code.includes( "getEntityRecord( 'taxonomy', slug, selected )" ), 'a selected term outside the page must be fetched directly' );
	assert.ok( code.includes( "hasFinishedResolution( 'getTaxonomy'" ), 'unresolvable taxonomies must hide the control once known' );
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
