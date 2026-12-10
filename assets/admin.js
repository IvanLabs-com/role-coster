/* global wp, roleCoster */
( function () {
	'use strict';

	// Confirm destructive links and forms.
	document.querySelectorAll( '.rolecoster-confirm' ).forEach( function ( el ) {
		el.addEventListener( el.tagName === 'FORM' ? 'submit' : 'click', function ( event ) {
			if ( ! window.confirm( roleCoster.confirm ) ) {
				event.preventDefault();
			}
		} );
	} );

	// Capabilities an administrator must keep stay ticked.
	document.querySelectorAll( '.rolecoster-locked' ).forEach( function ( box ) {
		box.addEventListener( 'click', function ( event ) {
			event.preventDefault();
		} );
	} );

	var search = document.getElementById( 'rolecoster-search' );
	var results = document.getElementById( 'rolecoster-results' );
	var picked = document.getElementById( 'rolecoster-picked' );

	if ( ! search || ! results || ! picked ) {
		return;
	}

	var timer = null;
	var lastRequest = 0;

	function isPicked( id ) {
		return !! picked.querySelector( 'input[value="' + id + '"]' );
	}

	function addPicked( id, label ) {
		if ( isPicked( id ) ) {
			return;
		}

		var item = document.createElement( 'li' );
		var input = document.createElement( 'input' );
		var text = document.createElement( 'span' );
		var remove = document.createElement( 'button' );

		input.type = 'hidden';
		input.name = 'post_ids[]';
		input.value = id;
		text.textContent = label;
		remove.type = 'button';
		remove.className = 'button-link rolecoster-remove';
		remove.setAttribute( 'aria-label', roleCoster.remove );
		remove.textContent = '×';

		item.appendChild( input );
		item.appendChild( text );
		item.appendChild( document.createTextNode( ' ' ) );
		item.appendChild( remove );
		picked.appendChild( item );
	}

	function showResults( items ) {
		results.textContent = '';

		if ( ! items.length ) {
			var empty = document.createElement( 'li' );
			empty.className = 'rolecoster-empty';
			empty.textContent = roleCoster.noResults;
			results.appendChild( empty );
		}

		items.forEach( function ( item ) {
			var row = document.createElement( 'li' );
			var button = document.createElement( 'button' );
			var label = ( item.title || '(no title)' ) + ' #' + item.id;

			button.type = 'button';
			button.className = 'button-link';
			button.textContent = label + ' — ' + item.subtype + ( item.status ? ' (' + item.status + ')' : '' );
			button.disabled = isPicked( item.id );
			button.addEventListener( 'click', function () {
				addPicked( item.id, label );
				results.hidden = true;
				search.value = '';
				search.focus();
			} );

			row.appendChild( button );
			results.appendChild( row );
		} );

		results.hidden = false;
	}

	function runSearch() {
		var term = search.value.trim();
		var request = ++lastRequest;

		// Words need two letters; an ID such as 5 is fine on its own.
		if ( term.length < 2 && ! /^\d+$/.test( term ) ) {
			results.hidden = true;
			return;
		}

		wp.apiFetch( {
			path: '/rolecoster/v1/posts?search=' + encodeURIComponent( term ),
		} ).then( function ( items ) {
			// Ignore answers that arrive after a newer search was started.
			if ( request === lastRequest ) {
				showResults( items );
			}
		} ).catch( function () {
			results.hidden = true;
		} );
	}

	search.addEventListener( 'input', function () {
		window.clearTimeout( timer );
		timer = window.setTimeout( runSearch, 250 );
	} );

	// Enter in the search box must not submit the whole form.
	search.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Enter' ) {
			event.preventDefault();
			runSearch();
		}
	} );

	picked.addEventListener( 'click', function ( event ) {
		if ( event.target.classList.contains( 'rolecoster-remove' ) ) {
			event.target.closest( 'li' ).remove();
		}
	} );
}() );
