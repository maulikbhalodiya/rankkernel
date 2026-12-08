'use strict';

/**
 * Image SEO admin screen behaviour.
 *
 * The screen script is a classic DOM IIFE, so it runs here in a vm sandbox
 * with a minimal fake document. These tests pin the parts that carry real
 * consequences: the selection count, the indeterminate select-all state, the
 * submit guard that stops an empty preview round trip, and notice dismissal.
 */

const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { readFileSync } = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

const root = path.resolve( __dirname, '..', '..' );

function source( file ) {
	return readFileSync( path.join( root, 'assets', 'js', file ), 'utf8' );
}

function node( props ) {
	return Object.assign(
		{
			checked: false,
			textContent: '',
			listeners: {},
			addEventListener( type, handler ) {
				this.listeners[ type ] = handler;
			},
			fire( type, event ) {
				if ( this.listeners[ type ] ) {
					this.listeners[ type ]( event || { currentTarget: this } );
				}
			},
			querySelector() {
				return null;
			},
			querySelectorAll() {
				return [];
			},
			focus() {},
			select() {}
		},
		props
	);
}

function buildScreen() {
	const boxes = [ node(), node() ];
	const form = node();
	const counter = node();
	const selectAll = node();
	const previewButton = node( { form } );
	const notice = node();
	const dismiss = node();

	notice.parentNode = {
		removed: [],
		removeChild( child ) {
			this.removed.push( child );
		}
	};

	dismiss.closest = () => notice;
	notice.querySelector = ( selector ) =>
		'.rk-image-notice-dismiss' === selector ? dismiss : null;

	const screen = {
		querySelector( selector ) {
			if ( 'input[name="rankkernel_image_preview"]' === selector ) {
				return previewButton;
			}

			return null;
		},
		querySelectorAll( selector ) {
			if ( '.rk-image-row-check' === selector ) {
				return boxes;
			}

			if ( '.rk-image-notice' === selector ) {
				return [ notice ];
			}

			return [];
		}
	};

	const document = {
		readyState: 'complete',
		addEventListener() {},
		querySelector( selector ) {
			return '.rk-image-seo' === selector ? screen : null;
		},
		getElementById( id ) {
			if ( 'rk-image-select-all' === id ) {
				return selectAll;
			}

			if ( 'rk-image-selection-count' === id ) {
				return counter;
			}

			return null;
		}
	};

	const sandbox = { document, console };

	sandbox.window = sandbox;

	vm.runInNewContext( source( 'image-seo-admin.js' ), sandbox );

	return { boxes, counter, selectAll, previewButton, form, notice, dismiss };
}

test( 'selection count and indeterminate state track the checked rows', () => {
	const screen = buildScreen();

	assert.equal( screen.counter.textContent, 'No images selected.' );

	screen.boxes[ 0 ].checked = true;
	screen.boxes[ 0 ].fire( 'change' );

	assert.equal( screen.counter.textContent, '1 image selected.' );
	assert.equal( screen.selectAll.checked, false );
	assert.equal( screen.selectAll.indeterminate, true );

	screen.boxes[ 1 ].checked = true;
	screen.boxes[ 1 ].fire( 'change' );

	assert.equal( screen.counter.textContent, '2 images selected.' );
	assert.equal( screen.selectAll.checked, true );
	assert.equal( screen.selectAll.indeterminate, false );
} );

test( 'select all checks every row and unchecking clears them', () => {
	const screen = buildScreen();

	screen.selectAll.checked = true;
	screen.selectAll.fire( 'change' );

	assert.equal( screen.boxes[ 0 ].checked, true );
	assert.equal( screen.boxes[ 1 ].checked, true );
	assert.equal( screen.counter.textContent, '2 images selected.' );

	screen.selectAll.checked = false;
	screen.selectAll.fire( 'change' );

	assert.equal( screen.boxes[ 0 ].checked, false );
	assert.equal( screen.boxes[ 1 ].checked, false );
	assert.equal( screen.counter.textContent, 'No images selected.' );
} );

test( 'submitting with nothing selected is blocked and explained', () => {
	const screen = buildScreen();
	let prevented = false;

	screen.form.fire( 'submit', {
		currentTarget: screen.form,
		preventDefault() {
			prevented = true;
		}
	} );

	assert.equal( prevented, true );
	assert.equal( screen.counter.textContent, 'Choose at least one image to preview.' );
} );

test( 'submitting with a selection is allowed through', () => {
	const screen = buildScreen();
	let prevented = false;

	screen.boxes[ 0 ].checked = true;
	screen.boxes[ 0 ].fire( 'change' );

	screen.form.fire( 'submit', {
		currentTarget: screen.form,
		preventDefault() {
			prevented = true;
		}
	} );

	assert.equal( prevented, false );
} );

test( 'dismissing a notice removes it from the page', () => {
	const screen = buildScreen();

	screen.dismiss.fire( 'click', { currentTarget: screen.dismiss } );

	assert.deepEqual( screen.notice.parentNode.removed, [ screen.notice ] );
} );
