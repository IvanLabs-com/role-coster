/* global roleCosterGuide */
( function () {
	'use strict';

	var data = window.roleCosterGuide;
	var panel = document.getElementById( 'rolecoster-help' );
	var body = document.getElementById( 'rolecoster-help-body' );

	if ( ! data || ! panel || ! body ) {
		return;
	}

	var SVG_NS = 'http://www.w3.org/2000/svg';
	var RISK_ORDER = [ 'low', 'medium', 'high', 'critical' ];
	var current = null;

	/*
	 * Line icons, drawn on a 24x24 grid. Kept as path data so they can be built
	 * with DOM methods rather than injected as markup.
	 */
	var ICONS = {
		posts: [ 'M4 20l1-4.5L16.5 4a2.1 2.1 0 0 1 3 3L8 18.5z', 'M14.5 6l3.5 3.5' ],
		pages: [ 'M6 3.5h8l4.5 4.5v12.5H6z', 'M14 3.5V8h4.5', 'M9 12.5h6.5M9 16h4.5' ],
		content: [ 'M12 3.5l8.5 4.5-8.5 4.5L3.5 8z', 'M3.5 12l8.5 4.5 8.5-4.5', 'M3.5 16l8.5 4.5 8.5-4.5' ],
		media: [ 'M5 5h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z', 'M8.5 11.6a1.6 1.6 0 1 0 0-3.2 1.6 1.6 0 0 0 0 3.2z', 'M4 17l5-4.5 3.5 3 3-2.5 4.5 4' ],
		users: [ 'M9 11.7a3.2 3.2 0 1 0 0-6.4 3.2 3.2 0 0 0 0 6.4z', 'M3 19.5c.6-3.4 3-5 6-5s5.4 1.6 6 5', 'M15.5 5.6a3.2 3.2 0 0 1 0 5.8', 'M17.5 14.8c1.9.6 3.1 2.2 3.5 4.7' ],
		appearance: [ 'M12 3.5a8.5 8.5 0 1 0 0 17c1.4 0 2-1 1.5-2.2-.6-1.4.3-2.8 1.9-2.8H17a3.5 3.5 0 0 0 3.5-3.5c0-4.7-3.8-8.5-8.5-8.5z', 'M8 11a1 1 0 1 0 0-2 1 1 0 0 0 0 2z', 'M12 8.5a1 1 0 1 0 0-2 1 1 0 0 0 0 2z', 'M16 11a1 1 0 1 0 0-2 1 1 0 0 0 0 2z' ],
		plugins: [ 'M9 3v5M15 3v5', 'M6.5 8h11v3.5a5.5 5.5 0 0 1-11 0z', 'M12 17v4' ],
		site: [ 'M4 7h10M18 7h2M4 12h3M11 12h9M4 17h8M16 17h4', 'M16 9a2 2 0 1 0 0-4 2 2 0 0 0 0 4z', 'M9 14a2 2 0 1 0 0-4 2 2 0 0 0 0 4z', 'M14 19a2 2 0 1 0 0-4 2 2 0 0 0 0 4z' ],
		custom: [ 'M3.5 12.5v-8h8l9 9-8 8z', 'M8 10.4a1.4 1.4 0 1 0 0-2.8 1.4 1.4 0 0 0 0 2.8z' ],
		legacy: [ 'M7 3h10M7 21h10', 'M8 3c0 5 8 6 8 9s-8 4-8 9', 'M16 3c0 5-8 6-8 9s8 4 8 9' ],
		user: [ 'M12 11.5a3.6 3.6 0 1 0 0-7.2 3.6 3.6 0 0 0 0 7.2z', 'M5 20c.7-3.8 3.5-5.5 7-5.5s6.3 1.7 7 5.5' ],
		role: [ 'M12 3l7.5 2.8v5.4c0 4.5-3.1 8.2-7.5 9.8-4.4-1.6-7.5-5.3-7.5-9.8V5.8z', 'M8.8 12l2.3 2.3 4.3-4.6' ],
		keys: [ 'M8.5 15.5a4 4 0 1 1 3.7-5.5H21v3h-2.3v2.5h-3V13h-3.5a4 4 0 0 1-3.7 2.5z', 'M8 11.5v.01' ],
		check: [ 'M5 12.5l4.3 4.3L19 7' ],
		warning: [ 'M12 4l9 16H3z', 'M12 10v4.5', 'M12 17.3v.01' ],
		arrow: [ 'M4 12h15', 'M14 7l5 5-5 5' ]
	};

	function el( tag, className, text ) {
		var node = document.createElement( tag );

		if ( className ) {
			node.className = className;
		}

		if ( text !== undefined ) {
			node.textContent = text;
		}

		return node;
	}

	function svgEl( tag, attrs ) {
		var node = document.createElementNS( SVG_NS, tag );

		Object.keys( attrs || {} ).forEach( function ( key ) {
			node.setAttribute( key, attrs[ key ] );
		} );

		return node;
	}

	function icon( name, size ) {
		var svg = svgEl( 'svg', {
			viewBox: '0 0 24 24',
			width: size || 24,
			height: size || 24,
			fill: 'none',
			stroke: 'currentColor',
			'stroke-width': 1.6,
			'stroke-linecap': 'round',
			'stroke-linejoin': 'round',
			'aria-hidden': 'true',
			focusable: 'false'
		} );

		( ICONS[ name ] || ICONS.custom ).forEach( function ( d ) {
			svg.appendChild( svgEl( 'path', { d: d } ) );
		} );

		return svg;
	}

	function tile( name, modifier ) {
		var wrap = el( 'span', 'rolecoster-tile' + ( modifier ? ' rolecoster-tile--' + modifier : '' ) );
		wrap.appendChild( icon( name, 26 ) );
		return wrap;
	}

	/*
	 * A half-circle gauge with four segments and a needle. Built once and reused,
	 * so the needle can sweep from the previous value to the next.
	 */
	var gauge = ( function () {
		var cx = 100;
		var cy = 100;
		var radius = 76;
		var svg = svgEl( 'svg', { viewBox: '0 0 200 116', class: 'rolecoster-gauge', 'aria-hidden': 'true', focusable: 'false' } );
		var segments = [];

		function point( degrees, r ) {
			var radians = degrees * Math.PI / 180;
			return ( cx + r * Math.cos( radians ) ).toFixed( 2 ) + ' ' + ( cy - r * Math.sin( radians ) ).toFixed( 2 );
		}

		RISK_ORDER.forEach( function ( risk, index ) {
			var from = 180 - index * 45 - 2;
			var to = 180 - ( index + 1 ) * 45 + 2;
			var path = svgEl( 'path', {
				d: 'M' + point( from, radius ) + ' A' + radius + ' ' + radius + ' 0 0 1 ' + point( to, radius ),
				class: 'rolecoster-gauge__segment rolecoster-gauge__segment--' + risk
			} );

			segments.push( path );
			svg.appendChild( path );
		} );

		var needle = svgEl( 'g', { class: 'rolecoster-gauge__needle' } );
		needle.appendChild( svgEl( 'path', { d: 'M' + ( cx - 5 ) + ' ' + cy + ' L' + cx + ' ' + ( cy - 62 ) + ' L' + ( cx + 5 ) + ' ' + cy + ' Z' } ) );
		svg.appendChild( needle );
		svg.appendChild( svgEl( 'circle', { cx: cx, cy: cy, r: 9, class: 'rolecoster-gauge__hub' } ) );

		var unknown = svgEl( 'text', { x: cx, y: cy - 22, 'text-anchor': 'middle', class: 'rolecoster-gauge__unknown' } );
		unknown.textContent = '?';
		svg.appendChild( unknown );

		return {
			node: svg,
			set: function ( risk ) {
				var index = RISK_ORDER.indexOf( risk );

				svg.setAttribute( 'data-risk', index < 0 ? 'unknown' : risk );
				segments.forEach( function ( segment, i ) {
					segment.classList.toggle( 'is-on', i === index );
				} );

				if ( index >= 0 ) {
					// Up is 0deg; the four segments are centred at -67.5, -22.5, 22.5 and 67.5.
					needle.style.transform = 'rotate(' + ( -67.5 + index * 45 ) + 'deg)';
				}
			}
		};
	}() );

	function boxFor( cap ) {
		return document.querySelector( '.rolecoster-cap[data-cap="' + cap + '"] input[type="checkbox"]' );
	}

	function section( title ) {
		var wrap = el( 'section', 'rolecoster-help__section' );
		wrap.appendChild( el( 'h4', '', title ) );
		return wrap;
	}

	function statePill( cap ) {
		var box = boxFor( cap );
		var has = !! ( box && box.checked );
		var pill = el( 'p', 'rolecoster-state ' + ( has ? 'is-on' : 'is-off' ) );

		pill.appendChild( el( 'span', 'rolecoster-state__dot' ) );
		pill.appendChild( document.createTextNode( ( has ? data.text.has : data.text.hasNot ).replace( '%s', data.role ) ) );

		if ( box && box.checked !== box.defaultChecked ) {
			pill.appendChild( el( 'em', '', ' (' + data.text.unsaved + ')' ) );
		}

		return pill;
	}

	function renderIntro() {
		var text = data.text;
		var flow = el( 'div', 'rolecoster-flow' );
		var legend = el( 'ul', 'rolecoster-legend' );

		[ [ 'user', text.introUser ], [ 'role', text.introRole ], [ 'keys', text.introCaps ] ].forEach( function ( step, index ) {
			var item = el( 'div', 'rolecoster-flow__step' );

			if ( index > 0 ) {
				var arrow = el( 'span', 'rolecoster-flow__arrow' );
				arrow.appendChild( icon( 'arrow', 22 ) );
				flow.appendChild( arrow );
			}

			item.appendChild( tile( step[ 0 ] ) );
			item.appendChild( el( 'span', 'rolecoster-flow__label', step[ 1 ] ) );
			flow.appendChild( item );
		} );

		RISK_ORDER.forEach( function ( risk ) {
			var row = el( 'li', '' );
			var copy = el( 'span', '' );

			row.appendChild( el( 'span', 'rolecoster-dot rolecoster-dot--' + risk ) );
			copy.appendChild( el( 'strong', '', data.risks[ risk ].label ) );
			copy.appendChild( el( 'span', 'rolecoster-legend__text', data.risks[ risk ].text ) );
			row.appendChild( copy );
			legend.appendChild( row );
		} );

		body.textContent = '';
		body.appendChild( el( 'h3', 'rolecoster-help__title', text.introTitle ) );
		body.appendChild( flow );
		body.appendChild( el( 'p', '', text.intro1 ) );
		body.appendChild( el( 'p', '', text.intro2 ) );
		body.appendChild( el( 'p', '', text.intro3 ) );

		var legendSection = section( text.legend );
		legendSection.appendChild( legend );
		body.appendChild( legendSection );

		var hint = el( 'p', 'rolecoster-hint' );
		hint.appendChild( el( 'span', 'rolecoster-info rolecoster-info--static' ) );
		hint.appendChild( document.createTextNode( ' ' + text.hint ) );
		body.appendChild( hint );
	}

	function renderCap( cap ) {
		var entry = data.caps[ cap ];
		var text = data.text;
		var risk = data.risks[ entry.risk ] || data.risks.unknown;

		body.textContent = '';

		var back = el( 'button', 'button-link rolecoster-help__back', '← ' + text.back );
		back.type = 'button';
		back.addEventListener( 'click', function () {
			select( null );
		} );
		body.appendChild( back );

		var head = el( 'header', 'rolecoster-help__head' );
		var headText = el( 'div', '' );

		head.appendChild( tile( entry.group, entry.risk ) );
		headText.appendChild( el( 'span', 'rolecoster-help__group', data.groups[ entry.group ] || '' ) );
		headText.appendChild( el( 'h3', 'rolecoster-help__title', entry.title ) );
		headText.appendChild( el( 'code', 'rolecoster-help__code', cap ) );
		head.appendChild( headText );
		body.appendChild( head );

		if ( boxFor( cap ) ) {
			body.appendChild( statePill( cap ) );
		}

		var riskBox = el( 'div', 'rolecoster-risk rolecoster-risk--' + entry.risk );
		var riskText = el( 'div', '' );

		gauge.set( entry.risk );
		riskBox.appendChild( gauge.node );
		riskText.appendChild( el( 'strong', '', risk.label ) );
		riskText.appendChild( el( 'span', '', risk.text ) );
		riskBox.appendChild( riskText );
		body.appendChild( riskBox );

		var what = section( text.what );
		what.appendChild( el( 'p', '', entry.what ) );
		body.appendChild( what );

		if ( entry.can.length ) {
			var can = section( text.can );
			var list = el( 'ul', 'rolecoster-checks' );

			entry.can.forEach( function ( line ) {
				var item = el( 'li', '' );
				item.appendChild( icon( 'check', 18 ) );
				item.appendChild( el( 'span', '', line ) );
				list.appendChild( item );
			} );

			can.appendChild( list );
			body.appendChild( can );
		}

		var caution = el( 'div', 'rolecoster-caution' );
		var cautionText = el( 'div', '' );

		caution.appendChild( icon( 'warning', 22 ) );
		cautionText.appendChild( el( 'strong', '', text.caution ) );
		cautionText.appendChild( el( 'p', '', entry.caution ) );
		caution.appendChild( cautionText );
		body.appendChild( caution );

		var roles = section( text.roles );

		if ( entry.roles.length ) {
			var chips = el( 'div', 'rolecoster-chips' );

			entry.roles.forEach( function ( name ) {
				var url = data.roleUrls && data.roleUrls[ name ];
				var chip = el( url ? 'a' : 'span', 'rolecoster-chip-static', name );

				if ( url ) {
					chip.href = url;
				}

				chips.appendChild( chip );
			} );

			roles.appendChild( chips );
		} else {
			roles.appendChild( el( 'p', 'description', text.noRoles ) );
		}

		body.appendChild( roles );

		var known = entry.related.filter( function ( name ) {
			return !! data.caps[ name ];
		} );

		if ( known.length ) {
			var related = section( text.related );
			var links = el( 'div', 'rolecoster-chips' );

			known.forEach( function ( name ) {
				var link = el( 'button', 'rolecoster-related' );

				link.type = 'button';
				link.appendChild( el( 'code', '', name ) );
				link.appendChild( el( 'span', '', data.caps[ name ].title ) );
				link.addEventListener( 'click', function () {
					select( name, true );
				} );
				links.appendChild( link );
			} );

			related.appendChild( links );
			body.appendChild( related );
		}
	}

	function select( cap, reveal ) {
		current = cap && data.caps[ cap ] ? cap : null;

		document.querySelectorAll( '.rolecoster-cap' ).forEach( function ( row ) {
			var on = row.getAttribute( 'data-cap' ) === current;
			// On the Capabilities tab the whole row is the button.
			var button = row.matches( 'button' ) ? row : row.querySelector( '.rolecoster-info' );

			row.classList.toggle( 'is-active', on );

			if ( button ) {
				button.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
			}

			if ( on && reveal ) {
				// A related capability may be hidden by the current search; show it.
				if ( row.hidden ) {
					resetFilter();
				}

				row.scrollIntoView( { block: 'center', behavior: 'smooth' } );
			}
		} );

		if ( current ) {
			renderCap( current );
			panel.classList.add( 'is-open' );
		} else {
			renderIntro();
			panel.classList.remove( 'is-open' );
		}

		panel.scrollTop = 0;
	}

	// Give each group heading its icon.
	document.querySelectorAll( '.rolecoster-group legend[data-group], .rolecoster-group h2[data-group]' ).forEach( function ( legend ) {
		legend.insertBefore( icon( legend.getAttribute( 'data-group' ), 18 ), legend.firstChild );
	} );

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.rolecoster-info[data-cap], button.rolecoster-ref' );

		if ( button ) {
			var cap = button.getAttribute( 'data-cap' );
			select( cap === current ? null : cap );
		}
	} );

	// Keep the "has / does not have" line in step with the checkbox.
	document.addEventListener( 'change', function ( event ) {
		var row = event.target.closest( '.rolecoster-cap' );

		if ( row && row.getAttribute( 'data-cap' ) === current ) {
			renderCap( current );
		}
	} );

	panel.querySelector( '.rolecoster-help__close' ).addEventListener( 'click', function () {
		select( null );
	} );

	document.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Escape' && current ) {
			var button = document.querySelector( 'button.rolecoster-cap.is-active, .rolecoster-cap.is-active .rolecoster-info' );

			select( null );

			if ( button ) {
				button.focus();
			}
		}
	} );

	/*
	 * Search and risk filter. The search looks through everything written about
	 * a capability, so "password" finds edit_users and "offline" finds
	 * edit_published_posts.
	 */
	var search = document.getElementById( 'rolecoster-cap-search' );
	var count = document.getElementById( 'rolecoster-count' );
	var none = document.getElementById( 'rolecoster-none' );
	var rows = Array.prototype.slice.call( document.querySelectorAll( '.rolecoster-cap' ) );
	var risk = '';
	var haystack = {};

	Object.keys( data.caps ).forEach( function ( cap ) {
		var entry = data.caps[ cap ];

		haystack[ cap ] = [
			cap,
			cap.replace( /_/g, ' ' ),
			entry.title,
			entry.what,
			entry.can.join( ' ' ),
			entry.caution,
			data.groups[ entry.group ] || '',
			( data.risks[ entry.risk ] || {} ).label || '',
			entry.roles.join( ' ' )
		].join( ' ' ).toLowerCase();
	} );

	function applyFilter() {
		var terms = search ? search.value.toLowerCase().split( /\s+/ ).filter( Boolean ) : [];
		var shown = 0;

		rows.forEach( function ( row ) {
			var text = haystack[ row.getAttribute( 'data-cap' ) ] || '';
			var match = ( ! risk || row.getAttribute( 'data-risk' ) === risk ) && terms.every( function ( term ) {
				return text.indexOf( term ) !== -1;
			} );

			row.hidden = ! match;
			shown += match ? 1 : 0;
		} );

		document.querySelectorAll( '.rolecoster-group' ).forEach( function ( group ) {
			group.hidden = ! group.querySelector( '.rolecoster-cap:not([hidden])' );
		} );

		if ( count ) {
			count.textContent = data.text.count.replace( '%1$s', shown ).replace( '%2$s', rows.length );
		}

		if ( none ) {
			none.hidden = shown > 0;
		}
	}

	function resetFilter() {
		risk = '';

		if ( search ) {
			search.value = '';
		}

		document.querySelectorAll( '.rolecoster-filter' ).forEach( function ( button ) {
			var on = button.getAttribute( 'data-risk' ) === '';

			button.classList.toggle( 'is-on', on );
			button.setAttribute( 'aria-pressed', on ? 'true' : 'false' );
		} );

		applyFilter();
	}

	if ( search ) {
		search.addEventListener( 'input', applyFilter );

		// Enter must not submit the capability form the box sits above.
		search.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Enter' ) {
				event.preventDefault();
			}
		} );
	}

	document.querySelectorAll( '.rolecoster-filter' ).forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			risk = button.getAttribute( 'data-risk' );

			document.querySelectorAll( '.rolecoster-filter' ).forEach( function ( other ) {
				other.classList.toggle( 'is-on', other === button );
				other.setAttribute( 'aria-pressed', other === button ? 'true' : 'false' );
			} );

			applyFilter();
		} );
	} );

	applyFilter();
	renderIntro();
}() );
