/**
 * The export screen (SPEC F1): preview, export, progress, cancel and download, through Admin\ExportRest.
 * Vanilla JS with wp.apiFetch, wp.a11y and wp.i18n; no build step (AGENTS.md).
 */
( function () {
	'use strict';

	const { __, sprintf } = wp.i18n;
	const POLL_MS = 2000;
	const $ = ( id ) => document.getElementById( id );

	const form = $( 'perfexport-form' );
	if ( ! form ) {
		return;
	}
	const message = $( 'perfexport-message' );
	const result = $( 'perfexport-result' );
	const progress = $( 'perfexport-progress' );
	const bar = $( 'perfexport-bar' );
	const count = $( 'perfexport-count' );
	const numbers = new Intl.NumberFormat(
		document.documentElement.lang || undefined
	);
	let jobId = '';
	let timer = 0;

	function filters() {
		const data = new FormData( form );
		const ticked = data
			.getAll( 'order_ids[]' )
			.map( ( id ) => parseInt( id, 10 ) );
		return {
			// The ticked orders (SPEC F1), with every status; the filters are not shown then.
			...( ticked.length ? { order_ids: ticked } : {} ),
			profile: data.get( 'profile' ) || '',
			date_type: data.get( 'date_type' ) || '',
			from: data.get( 'from' ) || '',
			to: data.get( 'to' ) || '',
			statuses: data.getAll( 'statuses[]' ),
			currency: data.get( 'currency' ) || '',
			payment_method: data.get( 'payment_method' ) || '',
			product_id: parseInt( data.get( 'product_id' ) || '0', 10 ) || 0,
			coupons: data.get( 'coupons' ) || '',
			shipping_methods: data.getAll( 'shipping_methods[]' ),
		};
	}

	function notice( type, text, announce = true ) {
		message.innerHTML = '';
		if ( ! text ) {
			return;
		}
		const box = document.createElement( 'div' );
		box.className = `notice notice-${ type } inline`;
		const p = document.createElement( 'p' );
		p.textContent = text;
		box.appendChild( p );
		message.appendChild( box );
		if ( announce ) {
			wp.a11y.speak( text, 'error' === type ? 'assertive' : 'polite' );
		}
	}

	function errorText( error ) {
		return (
			( error && error.message ) ||
			__(
				'Something went wrong. Please try again.',
				'performant-order-export-for-woocommerce'
			)
		);
	}

	function setBusy( busy ) {
		for ( const element of form.elements ) {
			element.disabled = busy;
		}
		progress.hidden = ! busy;
	}

	function table( columns, rows ) {
		const el = document.createElement( 'table' );
		el.className = 'widefat striped';
		const head = el.createTHead().insertRow();
		for ( const column of columns ) {
			const th = document.createElement( 'th' );
			th.scope = 'col';
			th.textContent = column;
			head.appendChild( th );
		}
		const body = el.createTBody();
		for ( const row of rows ) {
			const tr = body.insertRow();
			for ( const cell of row ) {
				tr.insertCell().textContent = cell;
			}
		}
		const wrap = document.createElement( 'div' );
		wrap.className = 'perfexport-scroll';
		wrap.appendChild( el );
		return wrap;
	}

	function preview() {
		$( 'perfexport-export' ).disabled = false;
		notice( '', '' );
		result.innerHTML = '';
		wp.apiFetch( {
			path: '/perfexport/v1/preview',
			method: 'POST',
			data: filters(),
		} )
			.then( ( response ) => {
				if ( ! response.rows.length ) {
					// Nothing to export until a filter changes (SPEC F9).
					$( 'perfexport-export' ).disabled = true;
					notice(
						'info',
						__(
							'No orders match these filters.',
							'performant-order-export-for-woocommerce'
						)
					);
					return;
				}
				result.appendChild( table( response.columns, response.rows ) );
				if ( response.summary ) {
					const note = document.createElement( 'p' );
					note.className = 'description';
					note.textContent = __(
						'Preview totals cover at most the first 50 matching orders.',
						'performant-order-export-for-woocommerce'
					);
					result.appendChild( note );
				}
				wp.a11y.speak(
					sprintf(
						/* translators: %d: rows shown. */ __(
							'Preview: %d rows.',
							'performant-order-export-for-woocommerce'
						),
						response.rows.length
					)
				);
			} )
			.catch( ( error ) => notice( 'error', errorText( error ) ) );
	}

	function start() {
		notice( '', '' );
		result.innerHTML = '';
		wp.apiFetch( {
			path: '/perfexport/v1/exports',
			method: 'POST',
			data: filters(),
		} )
			.then( show )
			.catch( ( error ) => {
				if ( error && 'perfexport_busy' === error.code ) {
					notice( 'warning', errorText( error ) );
					attach( false );
					return;
				}
				notice( 'error', errorText( error ) );
			} );
	}

	function poll() {
		wp.apiFetch( { path: `/perfexport/v1/exports/${ jobId }` } )
			.then( show )
			.catch( ( error ) => {
				setBusy( false );
				notice( 'error', errorText( error ) );
			} );
	}

	function show( job ) {
		jobId = job.id;
		window.clearTimeout( timer );
		if ( 'running' === job.status ) {
			setBusy( true );
			bar.value = job.percent;
			count.textContent = sprintf(
				/* translators: 1: orders written, 2: orders in total. */
				__(
					'%1$s of %2$s orders written',
					'performant-order-export-for-woocommerce'
				),
				numbers.format( job.written ),
				numbers.format( job.total )
			);
			timer = window.setTimeout( poll, POLL_MS );
			return;
		}
		setBusy( false );
		if ( 'done' === job.status ) {
			done( job );
		} else if ( 'cancelled' === job.status ) {
			notice(
				'info',
				__(
					'Export cancelled.',
					'performant-order-export-for-woocommerce'
				)
			);
		} else {
			notice(
				'error',
				job.error ||
					__(
						'The export failed.',
						'performant-order-export-for-woocommerce'
					)
			);
		}
	}

	// Fetch the screen again and swap in its "Past exports" section, so the new export is listed.
	function refreshHistory() {
		window
			.fetch( window.location.href, { credentials: 'same-origin' } )
			.then( ( response ) => response.text() )
			.then( ( html ) => {
				const fresh = new window.DOMParser()
					.parseFromString( html, 'text/html' )
					.getElementById( 'perfexport-history' );
				const current = $( 'perfexport-history' );
				if ( fresh && current ) {
					current.replaceWith( fresh );
				}
			} )
			.catch( () => {} );
	}

	function done( job ) {
		refreshHistory();
		if ( ! job.written ) {
			notice(
				'info',
				__(
					'No orders matched these filters.',
					'performant-order-export-for-woocommerce'
				)
			);
			return;
		}
		notice(
			'success',
			sprintf(
				/* translators: 1: orders written, 2: rows written. */
				__(
					'Done: %1$s orders, %2$s rows.',
					'performant-order-export-for-woocommerce'
				),
				numbers.format( job.written ),
				numbers.format( job.rows )
			)
		);
		// Two answers can arrive for one finished job (a poll in flight when Cancel was refused).
		const old = $( 'perfexport-download' );
		if ( old ) {
			old.parentNode.remove();
		}
		const link = document.createElement( 'a' );
		link.className = 'button button-primary';
		link.id = 'perfexport-download';
		link.href = job.download_url;
		link.textContent = __(
			'Download',
			'performant-order-export-for-woocommerce'
		);
		const p = document.createElement( 'p' );
		p.appendChild( link );
		result.appendChild( p );
	}

	function cancel() {
		window.clearTimeout( timer );
		wp.apiFetch( {
			path: `/perfexport/v1/exports/${ jobId }`,
			method: 'DELETE',
		} )
			.then( () => {
				setBusy( false );
				notice(
					'info',
					__(
						'Export cancelled.',
						'performant-order-export-for-woocommerce'
					)
				);
			} )
			.catch( ( error ) => {
				notice( 'error', errorText( error ) );
				poll();
			} );
	}

	/**
	 * Show the running job, if any (on load, and when the start route says one runs).
	 *
	 * @param {boolean} clear Whether to clear the message first.
	 */
	function attach( clear = true ) {
		wp.apiFetch( { path: '/perfexport/v1/exports/current', parse: false } )
			.then( ( response ) =>
				204 === response.status ? null : response.json()
			)
			.then( ( job ) => {
				if ( job ) {
					if ( clear ) {
						notice( '', '' );
					}
					show( job );
				}
			} )
			.catch( () => {} );
	}

	$( 'profile' ).addEventListener( 'change', ( event ) => {
		const url = new URL( window.location.href );
		url.searchParams.set( 'profile', event.target.value );
		url.searchParams.delete( 'perfexport_notice' );
		window.location.assign( url.toString() );
	} );
	form.addEventListener( 'change', () => {
		$( 'perfexport-export' ).disabled = false;
	} );
	form.addEventListener( 'input', () => {
		$( 'perfexport-export' ).disabled = false;
	} );
	$( 'perfexport-preview' ).addEventListener( 'click', preview );
	$( 'perfexport-export' ).addEventListener( 'click', start );
	$( 'perfexport-cancel' ).addEventListener( 'click', cancel );
	attach();
} )();
