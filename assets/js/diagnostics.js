/* "Copy diagnostics": copies the read-only box. Without JavaScript the box can still be selected by hand. */
( () => {
	document.addEventListener( 'DOMContentLoaded', () => {
		const button = document.getElementById( 'perfinc-copy' );
		const box = document.getElementById( 'perfinc-diagnostics' );
		if ( ! button || ! box ) {
			return;
		}
		button.addEventListener( 'click', () => {
			box.select();
			if ( navigator.clipboard ) {
				navigator.clipboard.writeText( box.value ).then( () => {
					button.textContent = button.dataset.done;
				} );
			}
		} );
	} );
} )();
