/* Toolszu Broken Link Checker: admin screens */
( function () {
	'use strict';
	const { __, sprintf, _n } = wp.i18n;
	const config = window.tzblAdmin || {};

	// Select all
	document.querySelectorAll( '.tzbl-check-all' ).forEach( ( box ) => {
		box.addEventListener( 'change', () => {
			box.closest( 'table' ).querySelectorAll( 'tbody input[type="checkbox"]' ).forEach( ( cb ) => {
				cb.checked = box.checked;
			} );
		} );
	} );

	// Show and hide the inline edit forms
	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '[data-edit]' );
		if ( ! button ) return;
		const panel = document.getElementById( 'tzbl-edit-' + button.dataset.edit );
		if ( ! panel ) return;
		panel.hidden = ! panel.hidden;
		document.querySelectorAll( '[data-edit="' + button.dataset.edit + '"]' ).forEach( ( b ) => b.setAttribute( 'aria-expanded', String( ! panel.hidden ) ) );
		if ( ! panel.hidden ) {
			const input = panel.querySelector( 'input[type="url"], input[type="text"], input[type="file"]' );
			if ( input ) {
				input.focus();
				if ( input.select ) input.select();
			}
		}
	} );

	// Confirm before changing posts or deleting
	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( 'button[data-confirm]' );
		if ( button && ! window.confirm( button.dataset.confirm ) ) event.preventDefault();
	} );
	document.querySelectorAll( 'select[name="bulk"]' ).forEach( ( select ) => {
		select.form.addEventListener( 'submit', ( event ) => {
			const option = select.options[ select.selectedIndex ];
			if ( option && option.dataset.confirm && ! window.confirm( option.dataset.confirm ) ) event.preventDefault();
		} );
	} );

	// A 410 redirect has no new address
	document.querySelectorAll( '.tzbl-code' ).forEach( ( select ) => {
		const update = () => {
			const scope = select.closest( '.tzbl-edit, form' );
			const target = scope && scope.querySelector( '#tzbl-target, input[name^="target"]' );
			if ( ! target ) return;
			const gone = '410' === select.value;
			target.disabled = gone;
			target.placeholder = gone ? __( 'No new address: the page is gone', 'toolszu-broken-link-checker' ) : '/new-page/ or https://…';
		};
		select.addEventListener( 'change', update );
		update();
	} );

	// Live progress while the scan or checks are running
	const progress = document.getElementById( 'tzbl-progress' );
	if ( ! progress || '1' !== progress.dataset.busy || ! config.ajax ) return;

	const title = document.getElementById( 'tzbl-progress-title' );
	const detail = document.getElementById( 'tzbl-progress-detail' );
	const bar = document.getElementById( 'tzbl-bar' );
	const format = ( n ) => Number( n ).toLocaleString();
	let changed = false;
	let running = false;
	let failures = 0;

	const tick = () => {
		if ( running || document.hidden ) return;
		running = true;
		const body = new URLSearchParams( { action: 'tzbl_tick', nonce: config.nonce } );
		fetch( config.ajax, { method: 'POST', body, credentials: 'same-origin' } )
			.then( ( r ) => r.json() )
			.then( ( res ) => {
				if ( ! res || ! res.success ) throw new Error( 'tick' );
				failures = 0;
				const d = res.data;
				bar.style.width = d.percent + '%';
				document.querySelectorAll( '[data-kpi]' ).forEach( ( el ) => {
					const value = d.counts[ el.dataset.kpi ];
					if ( undefined !== value && el.textContent !== format( value ) ) {
						el.textContent = format( value );
						changed = true;
					}
				} );
				if ( d.scanning ) {
					title.textContent = __( 'Scanning your content…', 'toolszu-broken-link-checker' );
					/* translators: 1: items read, 2: total items */
					detail.textContent = sprintf( __( '%1$s of %2$s posts and comments read.', 'toolszu-broken-link-checker' ), format( d.read ), format( d.total ) );
				} else if ( d.due ) {
					title.textContent = __( 'Checking links…', 'toolszu-broken-link-checker' );
					/* translators: %s: number of links */
					detail.textContent = sprintf( _n( '%s link waiting to be checked.', '%s links waiting to be checked.', d.due, 'toolszu-broken-link-checker' ), format( d.due ) );
				} else {
					title.textContent = __( 'All links are checked', 'toolszu-broken-link-checker' );
					detail.textContent = __( 'Updating the list…', 'toolszu-broken-link-checker' );
					progress.classList.add( 'is-idle' );
					clearInterval( timer );
					if ( changed ) window.setTimeout( () => window.location.reload(), 900 );
					else detail.textContent = __( 'Links are checked again automatically.', 'toolszu-broken-link-checker' );
				}
			} )
			.catch( () => {
				failures++;
				if ( failures > 3 ) clearInterval( timer );
			} )
			.finally( () => {
				running = false;
			} );
	};
	const timer = window.setInterval( tick, 4000 );
	tick();
} )();
