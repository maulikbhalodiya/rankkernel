/**
 * Image SEO admin screen behaviour.
 *
 * Progressive enhancement only. The library selection, the review list and
 * the automation form all submit as plain full page posts, so every control
 * below rechecks its target before acting and never blocks the no-JavaScript
 * path when a target is absent.
 *
 * @package RankKernel
 */

(function () {
	'use strict';

	function translate( text, fallback ) {
		if ( window.wp && window.wp.i18n && typeof window.wp.i18n.__ === 'function' ) {
			return window.wp.i18n.__( text, 'rankkernel' );
		}

		return fallback;
	}

	function countLabel( count ) {
		if ( window.wp && window.wp.i18n && typeof window.wp.i18n.sprintf === 'function' ) {
			return window.wp.i18n.sprintf(
				window.wp.i18n._n( '%d image selected.', '%d images selected.', count, 'rankkernel' ),
				count
			);
		}

		return 1 === count ? count + ' image selected.' : count + ' images selected.';
	}

	function onReady( callback ) {
		if ( 'loading' !== document.readyState ) {
			callback();
			return;
		}

		document.addEventListener( 'DOMContentLoaded', callback, { once: true } );
	}

	onReady( function () {
		var root = document.querySelector( '.rk-image-seo' );

		if ( ! root ) {
			return;
		}

		var notices = root.querySelectorAll( '.rk-image-notice' );

		for ( var n = 0; n < notices.length; n++ ) {
			var dismiss = notices[ n ].querySelector( '.rk-image-notice-dismiss' );

			if ( ! dismiss ) {
				continue;
			}

			dismiss.addEventListener( 'click', function ( event ) {
				var notice = event.currentTarget.closest( '.rk-image-notice' );

				if ( notice && notice.parentNode ) {
					notice.parentNode.removeChild( notice );
				}
			} );
		}

		var selectAll = document.getElementById( 'rk-image-select-all' );
		var boxes = root.querySelectorAll( '.rk-image-row-check' );
		var counter = document.getElementById( 'rk-image-selection-count' );
		var previewButton = root.querySelector( 'input[name="rankkernel_image_preview"]' );
		var noSelection = translate( 'No images selected.', 'No images selected.' );
		var chooseOne = translate( 'Choose at least one image to preview.', 'Choose at least one image to preview.' );

		function selectedCount() {
			var count = 0;

			for ( var i = 0; i < boxes.length; i++ ) {
				if ( boxes[ i ].checked ) {
					count++;
				}
			}

			return count;
		}

		function refresh() {
			var count = selectedCount();

			if ( counter ) {
				counter.textContent = 0 === count ? noSelection : countLabel( count );
			}

			if ( selectAll ) {
				selectAll.checked = count > 0 && count === boxes.length;
				selectAll.indeterminate = count > 0 && count < boxes.length;
			}
		}

		if ( selectAll ) {
			selectAll.addEventListener( 'change', function () {
				for ( var i = 0; i < boxes.length; i++ ) {
					boxes[ i ].checked = selectAll.checked;
				}

				refresh();
			} );
		}

		for ( var b = 0; b < boxes.length; b++ ) {
			boxes[ b ].addEventListener( 'change', refresh );
		}

		if ( previewButton && previewButton.form ) {
			previewButton.form.addEventListener( 'submit', function ( event ) {
				if ( 0 !== selectedCount() ) {
					return;
				}

				event.preventDefault();

				if ( counter ) {
					counter.textContent = chooseOne;
				}
			} );
		}

		refresh();

		var templateInputs = root.querySelectorAll( '.rk-image-template-input' );

		for ( var t = 0; t < templateInputs.length; t++ ) {
			templateInputs[ t ].addEventListener( 'focus', function ( event ) {
				event.target.select();
			} );
		}
	} );
})();
