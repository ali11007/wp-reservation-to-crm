// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createElement, createRoot } from '@wordpress/element';
import { App } from '../../assets/src/admin';

global.IS_REACT_ACT_ENVIRONMENT = true;

const flushPromises = async () => {
	await act( async () => {
		await Promise.resolve();
		await Promise.resolve();
	} );
};

const changeInputValue = async ( input, value ) => {
	await act( async () => {
		const descriptor = Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'value'
		);
		descriptor.set.call( input, value );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
};

const findInputByLabel = ( container, labelText ) => {
	const label = Array.from( container.querySelectorAll( 'label' ) ).find(
		( node ) => node.textContent.includes( labelText )
	);
	return label ? label.querySelector( 'input, select, textarea' ) : null;
};

const createDidarMockApi = () => {
	const state = {
		settings: {
			is_enabled: false,
			base_url: 'https://app.didar.me',
			has_api_key: false,
			key_version: 1,
			owner_id: '',
			pipeline_id: '',
			stage_id: '',
			is_complete: false,
			updated_at_utc: null,
		},
		requests: [],
	};

	const jsonResponse = ( body, status = 200 ) =>
		Promise.resolve( {
			ok: status >= 200 && status < 300,
			status,
			json: () => Promise.resolve( body ),
		} );

	const fetchMock = jest.fn( ( url, options = {} ) => {
		const path = url.replace(
			'https://clinic.test/wp-json/mahan-clinic/v1/admin',
			''
		);
		const method = ( options.method || 'GET' ).toUpperCase();
		const body = options.body ? JSON.parse( options.body ) : {};
		state.requests.push( { method, path, body } );

		if ( method === 'GET' && path === '/terms' ) {
			return jsonResponse( { configured: false, terms: null } );
		}
		if ( method === 'GET' && path === '/scheduling' ) {
			return jsonResponse( { settings: null } );
		}
		if ( method === 'GET' && path === '/didar/settings' ) {
			return jsonResponse( { settings: { ...state.settings } } );
		}
		if ( method === 'GET' && path === '/didar/readiness' ) {
			return jsonResponse( {
				readiness: {
					is_booking_enabled: state.settings.is_complete,
				},
			} );
		}
		if ( method === 'PUT' && path === '/didar/settings' ) {
			const hasApiKey =
				Boolean( body.api_key ) || state.settings.has_api_key;
			const isComplete =
				Boolean( body.is_enabled ) &&
				Boolean( body.base_url ) &&
				hasApiKey &&
				Boolean( body.owner_id ) &&
				Boolean( body.pipeline_id ) &&
				Boolean( body.stage_id );

			state.settings = {
				is_enabled: Boolean( body.is_enabled ),
				base_url: body.base_url || '',
				has_api_key: hasApiKey,
				key_version: 1,
				owner_id: body.owner_id || '',
				pipeline_id: body.pipeline_id || '',
				stage_id: body.stage_id || '',
				is_complete: isComplete,
				updated_at_utc: '2026-12-17T15:00:00Z',
			};

			return jsonResponse( { settings: { ...state.settings } } );
		}

		throw new Error( `Unexpected request: ${ method } ${ path }` );
	} );

	return { state, fetchMock };
};

describe( 'Admin Didar settings form', () => {
	let container;
	let root;
	let originalFetch;

	beforeEach( () => {
		originalFetch = window.fetch;
		window.MahanClinicBookingAdmin = {
			restRoot: 'https://clinic.test/wp-json/mahan-clinic/v1/admin',
			nonce: 'wp-rest-nonce-123',
		};
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( async () => {
		await act( async () => {
			root.unmount();
		} );
		container.remove();
		window.fetch = originalFetch;
		delete window.MahanClinicBookingAdmin;
	} );

	test( 'saves Didar settings with password API key input without throwing null currentTarget error', async () => {
		const { state, fetchMock } = createDidarMockApi();
		window.fetch = fetchMock;

		await act( async () => {
			root.render( createElement( App ) );
		} );
		await flushPromises();

		const enableCheckbox = findInputByLabel(
			container,
			'Enable booking integration'
		);
		const baseUrlInput = findInputByLabel( container, 'HTTPS base URL' );
		const apiKeyInput = container.querySelector( 'input[name="api_key"]' );
		const ownerInput = findInputByLabel( container, 'owner id' );
		const pipelineInput = findInputByLabel( container, 'pipeline id' );
		const stageInput = findInputByLabel( container, 'stage id' );

		expect( apiKeyInput ).not.toBeNull();
		expect( apiKeyInput.type ).toBe( 'password' );

		await act( async () => {
			enableCheckbox.click();
		} );
		await changeInputValue( baseUrlInput, 'https://app.didar.me' );
		await changeInputValue( apiKeyInput, 'secret-didar-key-123' );
		await changeInputValue( ownerInput, 'owner-1' );
		await changeInputValue( pipelineInput, 'pipeline-1' );
		await changeInputValue( stageInput, 'stage-1' );

		const didarForm = apiKeyInput.closest( 'form' );
		await act( async () => {
			didarForm.dispatchEvent(
				new Event( 'submit', { bubbles: true, cancelable: true } )
			);
		} );
		await flushPromises();

		const errorNotice = container.querySelector( '.notice-error' );
		expect( errorNotice ).toBeNull();

		const successNotice = container.querySelector( '.notice-success' );
		expect( successNotice ).not.toBeNull();
		expect( container.textContent ).toContain( 'Didar settings saved.' );
		expect( container.textContent ).toContain(
			'(stored; leave blank to keep it)'
		);
		expect( apiKeyInput.type ).toBe( 'password' );
		expect( apiKeyInput.value ).toBe( '' );

		const putRequests = state.requests.filter(
			( req ) => req.method === 'PUT' && req.path === '/didar/settings'
		);
		expect( putRequests ).toHaveLength( 1 );
		expect( putRequests[ 0 ].body ).toEqual( {
			is_enabled: true,
			base_url: 'https://app.didar.me',
			owner_id: 'owner-1',
			pipeline_id: 'pipeline-1',
			stage_id: 'stage-1',
			api_key: 'secret-didar-key-123',
		} );

		// Saving again with blank API key retains stored key and omits api_key from payload.
		await changeInputValue( ownerInput, 'owner-2' );
		const submitButton = Array.from(
			didarForm.querySelectorAll( 'button' )
		).find( ( btn ) =>
			btn.textContent.includes( 'Save integration settings' )
		);
		expect( submitButton ).not.toBeNull();
		await act( async () => {
			submitButton.click();
		} );
		await flushPromises();

		expect( container.querySelector( '.notice-error' ) ).toBeNull();
		const allPutRequests = state.requests.filter(
			( req ) => req.method === 'PUT' && req.path === '/didar/settings'
		);
		expect( allPutRequests ).toHaveLength( 2 );
		expect( allPutRequests[ 1 ].body ).toEqual( {
			is_enabled: true,
			base_url: 'https://app.didar.me',
			owner_id: 'owner-2',
			pipeline_id: 'pipeline-1',
			stage_id: 'stage-1',
		} );
	} );
} );
