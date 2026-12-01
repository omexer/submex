/**
 * The Submex panel on a WooCommerce gateway page must save without WooCommerce's
 * "changes may not be saved" prompt, unless WooCommerce's own form has unsaved changes.
 */
const path = require( 'path' );

const PAGE = `
	<form id="mainform"><input id="woo_field" name="woo_field" /><p class="submit"><button>Save changes</button></p></form>
	<div class="submex-gateway-panel">
		<form class="submex-gateway-panel__form" method="post" action="#">
			<input id="submex_stripe_secret" name="submex_stripe_secret" />
			<p class="submex-gateway-panel__save"><button type="submit">Save Submex settings</button></p>
		</form>
	</div>`;

// What woocommerce/assets/js/admin/settings.js does on any input or change on the page.
const armWooWarning = () => {
	window.onbeforeunload = () =>
		'The changes you made will be lost if you navigate away from this page.';
};

const type = ( el ) => {
	el.value = 'x';
	el.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	armWooWarning();
};

const submit = ( form ) => {
	const event = new Event( 'submit', { bubbles: true, cancelable: true } );
	form.dispatchEvent( event );
	return event;
};

const load = () => {
	document.body.innerHTML = PAGE;
	window.onbeforeunload = null;
	jest.isolateModules( () => {
		require( path.join( __dirname, '../../../assets/js/admin.js' ) );
	} );
};

describe( 'gateway panel save and WooCommerce unload warning', () => {
	beforeEach( load );

	it( 'clears the warning when only the panel was edited', () => {
		type( document.getElementById( 'submex_stripe_secret' ) );
		expect( window.onbeforeunload ).toEqual( expect.any( Function ) );

		submit( document.querySelector( '.submex-gateway-panel__form' ) );
		expect( window.onbeforeunload ).toBeNull();
	} );

	it( 'keeps the warning when a WooCommerce field has unsaved changes', () => {
		type( document.getElementById( 'woo_field' ) );
		type( document.getElementById( 'submex_stripe_secret' ) );

		submit( document.querySelector( '.submex-gateway-panel__form' ) );
		expect( window.onbeforeunload ).toEqual( expect.any( Function ) );
	} );

	it( 'leaves the warning alone when a panel submit is cancelled', () => {
		const form = document.querySelector( '.submex-gateway-panel__form' );
		type( document.getElementById( 'submex_stripe_secret' ) );
		form.addEventListener( 'submit', ( e ) => e.preventDefault() );

		submit( form );
		expect( window.onbeforeunload ).toEqual( expect.any( Function ) );
	} );

	it( "does not touch the warning for WooCommerce's own form", () => {
		type( document.getElementById( 'submex_stripe_secret' ) );

		submit( document.getElementById( 'mainform' ) );
		expect( window.onbeforeunload ).toEqual( expect.any( Function ) );
	} );
} );
