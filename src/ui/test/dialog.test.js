/**
 * The shared Dialog keeps keyboard focus inside while it is open: Tab from the last
 * control goes to the first, Shift+Tab from the first goes to the last.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import { Dialog } from '@submex/ui';

let container;
let root;

beforeEach( () => {
	container = document.createElement( 'div' );
	document.body.appendChild( container );
	root = createRoot( container );
} );

afterEach( () => {
	act( () => root.unmount() );
	container.remove();
} );

const tab = ( shiftKey = false ) => {
	const event = new window.KeyboardEvent( 'keydown', {
		key: 'Tab',
		shiftKey,
		bubbles: true,
		cancelable: true,
	} );
	act( () => {
		document.activeElement.dispatchEvent( event );
	} );
	return event;
};

function open( body, footer ) {
	act( () => {
		root.render(
			<>
				<button type="button">Behind the dialog</button>
				<Dialog
					open
					onClose={ () => {} }
					title="Undo?"
					footer={ footer }
				>
					{ body }
				</Dialog>
			</>
		);
	} );
}

describe( 'Dialog', () => {
	it( 'wraps Tab and Shift+Tab inside the dialog', () => {
		open(
			<>
				<input aria-label="Type UNDO" />
				<div hidden>
					<button type="button">Hidden detail</button>
				</div>
				<button type="button" disabled>
					Disabled
				</button>
			</>,
			<>
				<button type="button">Cancel</button>
				<button type="button">Undo</button>
			</>
		);

		const input = container.querySelector( 'input' );
		const [ cancel, undo ] = [
			...container.querySelectorAll( '[role="dialog"] button' ),
		].filter( ( b ) => [ 'Cancel', 'Undo' ].includes( b.textContent ) );

		expect( document.activeElement ).toBe( input );

		// Shift+Tab on the first control goes to the last, not behind the dialog.
		let event = tab( true );
		expect( event.defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( undo );

		// Tab on the last goes back to the first.
		event = tab();
		expect( event.defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( input );

		// In between, the browser moves focus itself.
		cancel.focus();
		event = tab();
		expect( event.defaultPrevented ).toBe( false );
	} );

	it( 'brings focus back from outside, and holds it when nothing inside can take it', () => {
		open( <p>Nothing to press.</p> );

		const panel = container.querySelector( '[role="dialog"]' );
		expect( document.activeElement ).toBe( panel );

		const event = tab();
		expect( event.defaultPrevented ).toBe( true );
		expect( document.activeElement ).toBe( panel );

		// Focus that ended up behind the dialog comes back in on Tab.
		open( null, <button type="button">OK</button> );
		container.querySelector( 'button' ).focus();
		expect( document.activeElement.textContent ).toBe(
			'Behind the dialog'
		);
		tab();
		expect( document.activeElement.textContent ).toBe( 'OK' );
	} );
} );
