/**
 * Image SEO admin screen behaviour.
 *
 * Progressive enhancement only. The library selection, the preview review
 * and the settings form all submit as plain full page posts, so every
 * control below rechecks its target before acting and never blocks the
 * no-JavaScript path when a target is absent.
 *
 * @package RankKernel
 */

(function () {
	'use strict';

	function onReady( callback ) {
		if ( 'loading' !== document.readyState ) {
			callback();
			return;
		}

		document.addEventListener( 'DOMContentLoaded', callback, { once: true } );
	}

	onReady( function () {
		var selectAll = document.getElementById( 'rk-image-select-all' );

		if ( selectAll ) {
			selectAll.addEventListener( 'change', function () {
				var boxes = document.querySelectorAll( '.rk-image-row-check' );

				for ( var i = 0; i < boxes.length; i++ ) {
					boxes[ i ].checked = selectAll.checked;
				}
			} );
		}

		var templateInputs = document.querySelectorAll( '.rk-image-template-input' );

		for ( var t = 0; t < templateInputs.length; t++ ) {
			templateInputs[ t ].addEventListener( 'focus', function ( event ) {
				event.target.select();
			} );
		}
	} );
})();
