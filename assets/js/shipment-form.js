/* "Add another product": copies the empty row from the template and starts WooCommerce's product search on it. */
( () => {
	document.addEventListener( 'DOMContentLoaded', () => {
		const button = document.getElementById( 'perfinc-add-row' );
		const template = document.getElementById( 'perfinc-row-template' );
		const body = document.getElementById( 'perfinc-lines' );
		if ( ! button || ! template || ! body ) {
			return;
		}
		button.addEventListener( 'click', () => {
			body.appendChild( template.content.cloneNode( true ) );
			if ( window.jQuery ) {
				window
					.jQuery( document.body )
					.trigger( 'wc-enhanced-select-init' );
			}
		} );
	} );
} )();
