/**
 * The profile editor (SPEC F2): keeps "Columns in your file" in step with the checkboxes, adds typed
 * keys, moves and removes rows, renumbers the hidden inputs, and asks before Delete. Vanilla JS with
 * wp.i18n; no build step (AGENTS.md). Without it the form still saves the list in its rendered order.
 */
( function () {
	'use strict';

	const { __, sprintf } = wp.i18n;
	const list = document.getElementById( 'perfexport-chosen' );
	const template = document.getElementById( 'perfexport-chosen-template' );
	if ( ! list || ! template ) {
		return;
	}

	function rows() {
		return Array.from( list.querySelectorAll( '.perfexport-chosen-row' ) );
	}

	function checkbox( key ) {
		return Array.from(
			document.querySelectorAll(
				'#perfexport-picker input[name="pick[]"]'
			)
		).find( ( input ) => input.value === key );
	}

	// Inputs are named by position, so the posted order is the list's order.
	function renumber() {
		rows().forEach( ( row, n ) => {
			row.querySelector( '.perfexport-key' ).name =
				`columns[${ n }][key]`;
			row.querySelector( '.perfexport-label' ).name =
				`columns[${ n }][label]`;
		} );
	}

	function add( key, label ) {
		if ( rows().some( ( row ) => row.dataset.key === key ) ) {
			return;
		}
		const row = template.content.firstElementChild.cloneNode( true );
		row.dataset.key = key;
		row.querySelector( '.perfexport-key' ).value = key;
		row.querySelector( '.perfexport-default' ).textContent = label;
		row.querySelector( '.perfexport-label' ).placeholder = label;
		list.appendChild( row );
		renumber();
	}

	function remove( key ) {
		rows()
			.filter( ( row ) => row.dataset.key === key )
			.forEach( ( row ) => row.remove() );
		renumber();
	}

	document
		.getElementById( 'perfexport-picker' )
		.addEventListener( 'change', ( event ) => {
			const input = event.target;
			if ( input.name !== 'pick[]' ) {
				return;
			}
			if ( input.checked ) {
				add( input.value, input.dataset.label );
			} else {
				remove( input.value );
			}
		} );

	function typedLabel( prefix, name ) {
		if ( prefix === 'attr:' ) {
			return sprintf(
				/* translators: %s: a product attribute name. */
				__(
					'Product attribute: %s',
					'performant-order-export-for-woocommerce'
				),
				name
			);
		}
		if ( prefix === 'pmeta:' ) {
			return sprintf(
				/* translators: %s: a product meta key. */
				__(
					'Product meta: %s',
					'performant-order-export-for-woocommerce'
				),
				name
			);
		}
		return sprintf(
			/* translators: %s: an order meta key. */
			__( 'Order meta: %s', 'performant-order-export-for-woocommerce' ),
			name
		);
	}

	document.querySelectorAll( '.perfexport-add' ).forEach( ( button ) => {
		button.addEventListener( 'click', () => {
			const input = document.getElementById( button.dataset.input );
			const error = button.parentNode.querySelector(
				'.perfexport-typed-error'
			);
			const name = input.value.trim();
			error.hidden = name !== '';
			if ( name === '' ) {
				input.focus();
				return;
			}
			const prefix = input.dataset.prefix;
			add( prefix + name, typedLabel( prefix, name ) );
			input.value = '';
		} );
	} );

	list.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( 'button' );
		const row = button && button.closest( '.perfexport-chosen-row' );
		if ( ! row ) {
			return;
		}
		if (
			button.classList.contains( 'perfexport-up' ) &&
			row.previousElementSibling
		) {
			list.insertBefore( row, row.previousElementSibling );
		} else if (
			button.classList.contains( 'perfexport-down' ) &&
			row.nextElementSibling
		) {
			list.insertBefore( row.nextElementSibling, row );
		} else if ( button.classList.contains( 'perfexport-remove' ) ) {
			const box = checkbox( row.dataset.key );
			if ( box ) {
				box.checked = false;
			}
			row.remove();
			renumber();
			return;
		}
		renumber();
		button.focus();
	} );

	const per = document.getElementById( 'perfexport-layout-per' );
	const orderColumns = document.getElementById(
		'perfexport-layout-order_columns_on'
	);
	function showOrderColumns() {
		const checked = per.querySelector( 'input:checked' );
		orderColumns.hidden = ! checked || checked.value !== 'item';
	}
	if ( per && orderColumns ) {
		per.addEventListener( 'change', showOrderColumns );
		showOrderColumns();
	}

	// Summary by product has fixed columns: hide the picker and the choices that don't apply to it.
	const columnsSection = document.getElementById(
		'perfexport-columns-section'
	);
	const summaryNote = document.getElementById( 'perfexport-summary-note' );
	const refunds = document.getElementById( 'perfexport-layout-refunds' );
	function showLayout() {
		const checked = per.querySelector( 'input:checked' );
		const summary = !! checked && checked.value === 'summary';
		columnsSection.hidden = summary;
		summaryNote.hidden = ! summary;
		refunds.hidden = summary;
		orderColumns.hidden = summary || ! checked || checked.value !== 'item';
	}
	if ( per && columnsSection && summaryNote && refunds ) {
		per.addEventListener( 'change', showLayout );
		showLayout();
	}

	// Excel has no delimiter, line endings, BOM, decimal separator or date format: hide them, keep their values.
	const format = document.getElementById( 'perfexport-file-format' );
	const excelNote = document.getElementById( 'perfexport-file-excel-note' );
	const csvOnly = [
		'perfexport-file-delimiter',
		'perfexport-file-eol',
		'perfexport-file-bom',
		'perfexport-layout-decimal',
		'perfexport-layout-date_format',
	]
		.map( ( id ) => document.getElementById( id ) )
		.filter( Boolean );
	function showFormat() {
		const checked = format.querySelector( 'input[type="radio"]:checked' );
		const excel = !! checked && checked.value === 'xlsx';
		csvOnly.forEach( ( row ) => {
			row.hidden = excel;
		} );
		if ( excelNote ) {
			excelNote.hidden = ! excel;
		}
	}
	if ( format && format.querySelector( 'input[type="radio"]' ) ) {
		format.addEventListener( 'change', showFormat );
		showFormat();
	}

	const del = document.getElementById( 'perfexport-delete' );
	if ( del ) {
		del.addEventListener( 'click', ( event ) => {
			// eslint-disable-next-line no-alert -- The issue asks for the browser's own confirm.
			if ( ! window.confirm( del.dataset.confirm ) ) {
				event.preventDefault();
			}
		} );
	}
} )();
