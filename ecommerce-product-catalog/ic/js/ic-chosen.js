/**
 * Chosen field integration.
 *
 * @package impleCode\IC
 *
 * (c) 2021 Norbert Dreszer - https://implecode.com
 */

(function (namesOnly) {
	jQuery( document ).ready(
		function ($) {
			function nameChosenSearch(select) {
				const chosen = select.nextElementSibling;
				if (!chosen || !chosen.classList.contains( 'chosen-container' )) {
					return;
				}
				const label = Array.from( select.labels || [] ).find( label => label.textContent.trim() );
				const group = select.closest( '[aria-labelledby]' );
				const heading = group ? group.getAttribute( 'aria-labelledby' ).trim().split( /\s+/ ).map(
					id => document.getElementById( id )?.textContent.trim() || ''
				).join( ' ' ).trim() : '';
				const name = (label?.textContent.trim() || heading || select.getAttribute( 'aria-label' ) || '').trim();
				if (name) {
					chosen.querySelectorAll( 'input[type=text], input[type=search]' ).forEach(
						search => search.setAttribute( 'aria-label', name )
					);
				}
			}

			$( document ).off( '.icChosenNames' ).on(
				'chosen:ready.icChosenNames chosen:updated.icChosenNames change.icChosenNames',
				'select',
				function () {
					nameChosenSearch( this );
				}
			);
			$( 'select + .chosen-container' ).each( function () {
				nameChosenSearch( this.previousElementSibling );
			} );

			if (namesOnly) {
				return;
			}

			/* globals implecode */
			implecode.ic.addAction(
				'settings_row_screen_updated',
				function (container) {
					container.find( '.ic-chosen' ).each(
						function () {
							ic_apply_chosen( $( this ) );
						}
					);
				}
			);
			implecode.ic.addAction(
				'ic_screen_updated',
				function (container) {
					container.find( '.ic-chosen' ).each(
						function () {
							ic_apply_chosen( $( this ) );
						}
					);
				}
			);
			$( '.ic-chosen' ).each(
				function () {
					ic_apply_chosen( $( this ) );
				}
			);

			function ic_apply_chosen(select) {
				let chosen_width = '224px';
				const row        = select.closest( '.row' );
				if (row.length) {
					if (row.hasClass( 'address' )) {
						chosen_width = '100%';
					} else if (row.hasClass( 'size-medium' )) {
						chosen_width = '400px';
					}
				}
				select.chosen( {width: chosen_width} );
				nameChosenSearch( select[0] );
				select.removeClass( '.ic-chosen' );
			}
		}
	);
}(window.icChosenNamesOnly));
