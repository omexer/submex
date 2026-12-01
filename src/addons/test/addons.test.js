/**
 * The Add-ons route: cards from the endpoint, toggles that save, a confirmation before
 * switching off, a locked card without Pro, and a typed phrase before a destructive action.
 */
import { act } from 'react';
import { createRoot } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Addons, GRID } from '../index';

jest.mock( '@wordpress/api-fetch' );

const addon = ( overrides = {} ) => ( {
	id: 'software-licensing',
	name: 'Software Licensing',
	description: 'Licence keys and updates.',
	icon: '',
	requires_pro: true,
	locked: false,
	enabled: false,
	status: '',
	settings_url: '',
	disable_warning: '',
	actions: [],
	...overrides,
} );

let container;

async function render( addons ) {
	apiFetch.mockResolvedValueOnce( { addons, pro_active: true } );
	container = document.createElement( 'div' );
	document.body.appendChild( container );

	await act( async () => {
		createRoot( container ).render( <Addons onFail={ () => {} } /> );
	} );
}

const button = ( text ) =>
	[ ...document.querySelectorAll( 'button' ) ].find(
		( node ) => node.textContent === text
	);

const toggle = () => container.querySelector( 'input[role="switch"]' );

async function click( node ) {
	await act( async () => {
		node.click();
	} );
}

describe( 'the add-ons screen', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		document.body.innerHTML = '';
	} );

	it( 'draws one card per add-on in a responsive three-column grid', async () => {
		await render( [
			addon(),
			addon( { id: 'other', name: 'Other', status: '3 things' } ),
		] );

		expect( container.querySelectorAll( '[data-addon]' ) ).toHaveLength(
			2
		);
		expect(
			container.querySelector( '[data-addon]' ).parentNode.className
		).toBe( GRID );
		expect( GRID ).toContain( 'sb-grid-cols-1' );
		expect( GRID ).toContain( 'sm:sb-grid-cols-2' );
		expect( GRID ).toContain( 'lg:sb-grid-cols-3' );
		expect( container.textContent ).toContain(
			'Licence keys and updates.'
		);
		expect( container.textContent ).toContain( '3 things' );
		expect( container.textContent ).toContain( 'Off' );
	} );

	it( 'switching on saves straight away', async () => {
		await render( [ addon() ] );
		apiFetch.mockResolvedValueOnce( {
			addon: addon( { enabled: true, status: '0 licences' } ),
		} );

		await click( toggle() );

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/submex/v1/addons/software-licensing',
			method: 'POST',
			data: { enabled: true },
		} );
		expect( toggle().checked ).toBe( true );
		expect( container.textContent ).toContain( '0 licences' );
		expect( container.textContent ).toContain( 'On' );
	} );

	it( 'switching off with a warning asks first, and Keep it on saves nothing', async () => {
		await render( [
			addon( { enabled: true, disable_warning: 'Sites will lock.' } ),
		] );

		await click( toggle() );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect(
			document.querySelector( '[role="dialog"]' ).textContent
		).toContain( 'Sites will lock.' );

		await click( button( 'Keep it on' ) );
		expect( document.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( toggle().checked ).toBe( true );

		apiFetch.mockResolvedValueOnce( {
			addon: addon( { enabled: false } ),
		} );
		await click( toggle() );
		await click( button( 'Turn off' ) );
		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/submex/v1/addons/software-licensing',
			method: 'POST',
			data: { enabled: false },
		} );
		expect( toggle().checked ).toBe( false );
	} );

	it( 'without Pro the card is locked with a badge', async () => {
		await render( [ addon( { locked: true } ) ] );

		expect( container.textContent ).toContain( 'Requires Submex Pro' );
		expect( toggle().disabled ).toBe( true );
	} );

	it( 'shows the server error when saving fails', async () => {
		await render( [ addon() ] );
		apiFetch.mockRejectedValueOnce( { message: 'Nope.' } );

		await click( toggle() );

		expect( container.querySelector( '[role="alert"]' ).textContent ).toBe(
			'Nope.'
		);
		expect( toggle().checked ).toBe( false );
	} );

	it( 'a destructive action needs the phrase typed', async () => {
		await render( [
			addon( {
				actions: [
					{
						id: 'delete-data',
						label: 'Delete all licensing data',
						description: 'Cannot be undone.',
						confirm: 'DELETE',
						available: true,
					},
					{
						id: 'hidden',
						label: 'Hidden',
						description: '',
						confirm: '',
						available: false,
					},
				],
			} ),
		] );

		expect( button( 'Hidden' ) ).toBeUndefined();
		await click( button( 'Delete all licensing data' ) );

		const dialog = document.querySelector( '[role="dialog"]' );
		const run = [ ...dialog.querySelectorAll( 'button' ) ].find(
			( node ) => node.textContent === 'Delete all licensing data'
		);
		expect( run.disabled ).toBe( true );

		const input = dialog.querySelector( 'input' );
		await act( async () => {
			const setter = Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'value'
			).set;
			setter.call( input, 'DELETE' );
			input.dispatchEvent(
				new window.Event( 'input', { bubbles: true } )
			);
		} );
		expect( run.disabled ).toBe( false );

		apiFetch.mockResolvedValueOnce( {
			message: 'Deleted.',
			addon: addon(),
		} );
		await click( run );

		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/submex/v1/addons/software-licensing/actions/delete-data',
			method: 'POST',
			data: { confirm: 'DELETE' },
		} );
		expect( document.querySelector( '[role="dialog"]' ) ).toBeNull();
		expect( container.textContent ).toContain( 'Deleted.' );
	} );

	it( 'Escape closes a dialog', async () => {
		await render( [
			addon( { enabled: true, disable_warning: 'Careful.' } ),
		] );
		await click( toggle() );

		await act( async () => {
			document.dispatchEvent(
				new window.KeyboardEvent( 'keydown', { key: 'Escape' } )
			);
		} );
		expect( document.querySelector( '[role="dialog"]' ) ).toBeNull();
	} );
} );
