// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createElement, createRoot } from '@wordpress/element';
import { App } from '../../assets/src/admin';

global.IS_REACT_ACT_ENVIRONMENT = true;

const DOC_1 = '11111111-1111-4111-8111-111111111111';
const DOC_2 = '22222222-2222-4222-8222-222222222222';
const DOC_3 = '33333333-3333-4333-8333-333333333333';
const SVC_1 = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
const SVC_2 = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

const flushPromises = async () => {
	await act( async () => {
		await Promise.resolve();
		await Promise.resolve();
	} );
};

const changeInputValue = async ( input, value ) => {
	await act( async () => {
		const descriptor = Object.getOwnPropertyDescriptor(
			input.tagName === 'SELECT'
				? window.HTMLSelectElement.prototype
				: window.HTMLInputElement.prototype,
			'value'
		);
		descriptor.set.call( input, value );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
};

const clickElement = async ( element ) => {
	await act( async () => {
		element.click();
	} );
};

const toggleCheckbox = async ( checkbox, checked ) => {
	await act( async () => {
		if ( checkbox.checked !== checked ) {
			checkbox.click();
		}
	} );
};

const findByText = ( container, selector, text ) =>
	Array.from( container.querySelectorAll( selector ) ).find( ( node ) =>
		node.textContent.includes( text )
	);

const findInputByLabel = ( container, labelText ) => {
	const label = Array.from( container.querySelectorAll( 'label' ) ).find(
		( node ) => node.textContent.includes( labelText )
	);
	return label ? label.querySelector( 'input, select, textarea' ) : null;
};

const createMockApiServer = () => {
	const state = {
		doctors: [
			{
				doctor_id: DOC_1,
				names: { fa: 'دکتر یک', ar: 'د. واحد', en: 'Dr. One' },
				is_active: true,
			},
			{
				doctor_id: DOC_2,
				names: { fa: 'دکتر دو', ar: 'د. اثنان', en: 'Dr. Two' },
				is_active: true,
			},
		],
		services: [
			{
				service_id: SVC_1,
				names: { fa: 'قلب', ar: 'قلب', en: 'Cardiology' },
				is_active: true,
				gender_rule: 'any',
				min_age: 18,
				max_age: 70,
				extras: [],
				published_extra_keys: [],
			},
		],
		assignments: {
			[ SVC_1 ]: [ DOC_1, DOC_2 ],
		},
		tombstones: [],
		mappedExtras: [
			{
				local_key: 'company_name',
				didar_title: 'Company Name',
				is_compatible: true,
				status: 'ready',
			},
		],
		blockedDeleteDoctorIds: new Set(),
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
		state.requests.push( { method, path, body, headers: options.headers } );

		if ( method === 'GET' && path === '/terms' ) {
			return jsonResponse( { configured: false, terms: null } );
		}
		if ( method === 'GET' && path === '/scheduling' ) {
			return jsonResponse( { settings: null } );
		}
		if ( method === 'GET' && path === '/didar/settings' ) {
			return jsonResponse( {
				settings: { is_enabled: false, has_api_key: false },
			} );
		}
		if ( method === 'GET' && path === '/didar/readiness' ) {
			return jsonResponse( { readiness: { is_booking_enabled: false } } );
		}

		// Doctors endpoints.
		if ( method === 'GET' && path === '/doctors' ) {
			return jsonResponse( { doctors: state.doctors } );
		}
		if ( method === 'GET' && path === '/tombstones' ) {
			return jsonResponse( { tombstones: state.tombstones } );
		}
		if ( method === 'POST' && path === '/doctors' ) {
			const created = {
				doctor_id: DOC_3,
				names: body.names,
				is_active: Boolean( body.is_active ),
			};
			state.doctors.push( created );
			return jsonResponse( { doctor: created }, 201 );
		}

		const docDeactPrev = path.match(
			/^\/doctors\/([^/]+)\/deactivate\/preview$/
		);
		if ( method === 'POST' && docDeactPrev ) {
			return jsonResponse( {
				warning: {
					operation: 'doctor_deactivate',
					requires_confirmation: true,
					can_proceed: true,
					blocking_reason: null,
					target_id: docDeactPrev[ 1 ],
					active_holds_to_invalidate_count: 2,
					future_booked_slots_count: 1,
					future_needs_review_slots_count: 0,
					future_in_progress_slots_count: 0,
					future_unbooked_slots_count: 4,
					tombstones_to_create_count: 0,
					assigned_related_count: 1,
					admin_notification_responsibility: true,
					warning_message:
						'Deactivating this doctor will remove public booking visibility, invalidate 2 active hold(s), and preserve 5 future slot(s) (1 booked, 0 needs-review). Administrators are responsible for notifying affected customers.',
				},
			} );
		}

		const docDeact = path.match( /^\/doctors\/([^/]+)\/deactivate$/ );
		if ( method === 'POST' && docDeact ) {
			if ( body.confirm_impact !== true ) {
				return jsonResponse(
					{
						code: 'mc_catalog_impact_confirmation_required',
						message: 'Confirmation required',
					},
					409
				);
			}
			const doc = state.doctors.find(
				( item ) => item.doctor_id === docDeact[ 1 ]
			);
			if ( doc ) {
				doc.is_active = false;
			}
			return jsonResponse( {
				result: {
					operation: 'doctor_deactivate',
					mutated: true,
					holds_invalidated_count: 2,
				},
			} );
		}

		const docDelPrev = path.match(
			/^\/doctors\/([^/]+)\/delete\/preview$/
		);
		if ( method === 'POST' && docDelPrev ) {
			const blocked = state.blockedDeleteDoctorIds.has( docDelPrev[ 1 ] );
			return jsonResponse( {
				warning: {
					operation: 'doctor_delete',
					requires_confirmation: true,
					can_proceed: ! blocked,
					blocking_reason: blocked
						? 'booking_in_progress_active'
						: null,
					target_id: docDelPrev[ 1 ],
					active_holds_to_invalidate_count: 1,
					future_booked_slots_count: 1,
					future_needs_review_slots_count: 0,
					future_in_progress_slots_count: blocked ? 1 : 0,
					future_unbooked_slots_count: 3,
					tombstones_to_create_count: 1,
					assigned_related_count: 1,
					admin_notification_responsibility: true,
					warning_message: blocked
						? 'Cannot delete doctor while 1 booking commit lease(s) are in progress.'
						: 'Deleting this doctor will invalidate 1 active hold(s), remove 3 unbooked future slot(s), and retain 1 immutable terminal tombstone(s) (1 booked, 0 needs-review) until slot end time. Administrators are responsible for notifying affected customers.',
				},
			} );
		}

		const docDel = path.match( /^\/doctors\/([^/]+)$/ );
		if ( method === 'DELETE' && docDel ) {
			const deleted = state.doctors.find(
				( item ) => item.doctor_id === docDel[ 1 ]
			);
			state.doctors = state.doctors.filter(
				( item ) => item.doctor_id !== docDel[ 1 ]
			);
			if ( deleted ) {
				state.tombstones.push( {
					tombstone_id: '99999999-9999-4999-8999-999999999999',
					slot_id: '88888888-8888-4888-8888-888888888888',
					doctor_id: deleted.doctor_id,
					doctor_names: deleted.names,
					terminal_state: 'booked',
					starts_at_utc: '2030-07-02T10:00:00Z',
					ends_at_utc: '2030-07-02T10:30:00Z',
				} );
			}
			return jsonResponse( {
				result: {
					operation: 'doctor_delete',
					mutated: true,
					tombstones_created_count: 1,
				},
			} );
		}

		// Services & assignments endpoints.
		if ( method === 'GET' && path === '/services' ) {
			return jsonResponse( { services: state.services } );
		}
		if ( method === 'GET' && path === '/services/mapped-extras' ) {
			return jsonResponse( { mapped_extras: state.mappedExtras } );
		}
		if ( method === 'POST' && path === '/services' ) {
			const created = {
				service_id: SVC_2,
				names: body.names,
				is_active: Boolean( body.is_active ),
				gender_rule: body.gender_rule,
				min_age: body.min_age,
				max_age: body.max_age,
				extras: body.extras || [],
				published_extra_keys: ( body.extras || [] )
					.filter( ( item ) => item.is_public )
					.map( ( item ) => item.key ),
			};
			state.services.push( created );
			state.assignments[ SVC_2 ] = [];
			return jsonResponse( { service: created }, 201 );
		}

		const svcUpdate = path.match( /^\/services\/([^/]+)$/ );
		if ( method === 'PUT' && svcUpdate ) {
			const svc = state.services.find(
				( item ) => item.service_id === svcUpdate[ 1 ]
			);
			if ( svc ) {
				svc.names = body.names;
				svc.is_active = Boolean( body.is_active );
				svc.gender_rule = body.gender_rule;
				svc.min_age = body.min_age;
				svc.max_age = body.max_age;
				svc.extras = body.extras || [];
			}
			return jsonResponse( { service: svc } );
		}

		const svcDoctorsGet = path.match( /^\/services\/([^/]+)\/doctors$/ );
		if ( method === 'GET' && svcDoctorsGet ) {
			const ids = state.assignments[ svcDoctorsGet[ 1 ] ] || [];
			return jsonResponse( {
				service_id: svcDoctorsGet[ 1 ],
				doctors: state.doctors.filter( ( doc ) =>
					ids.includes( doc.doctor_id )
				),
			} );
		}

		const svcSyncPreview = path.match(
			/^\/services\/([^/]+)\/doctors\/sync\/preview$/
		);
		if ( method === 'POST' && svcSyncPreview ) {
			const current = state.assignments[ svcSyncPreview[ 1 ] ] || [];
			const removed = current.filter(
				( id ) => ! body.doctor_ids.includes( id )
			);
			return jsonResponse( {
				warning: {
					operation: 'service_assignments_sync',
					requires_confirmation: removed.length > 0,
					can_proceed: true,
					blocking_reason: null,
					target_id: svcSyncPreview[ 1 ],
					active_holds_to_invalidate_count: 1,
					future_booked_slots_count: 1,
					future_needs_review_slots_count: 0,
					future_in_progress_slots_count: 0,
					future_unbooked_slots_count: 0,
					tombstones_to_create_count: 0,
					assigned_related_count: removed.length,
					admin_notification_responsibility: true,
					warning_message: `Removing ${ removed.length } service-doctor assignment(s) will remove pair eligibility and invalidate 1 active hold(s).`,
				},
			} );
		}

		const svcSyncPut = path.match( /^\/services\/([^/]+)\/doctors$/ );
		if ( method === 'PUT' && svcSyncPut ) {
			const prev = state.assignments[ svcSyncPut[ 1 ] ] || [];
			const next = body.doctor_ids || [];
			const removed = prev.filter( ( id ) => ! next.includes( id ) );
			if ( removed.length > 0 && body.confirm_impact !== true ) {
				return jsonResponse(
					{
						code: 'mc_catalog_impact_confirmation_required',
						message: 'Confirmation required',
					},
					409
				);
			}
			state.assignments[ svcSyncPut[ 1 ] ] = [ ...next ];
			return jsonResponse( {
				result: {
					operation: 'service_assignments_sync',
					mutated: true,
					removed_doctor_ids: removed,
				},
			} );
		}

		const svcDeactPrev = path.match(
			/^\/services\/([^/]+)\/deactivate\/preview$/
		);
		if ( method === 'POST' && svcDeactPrev ) {
			return jsonResponse( {
				warning: {
					operation: 'service_deactivate',
					requires_confirmation: true,
					can_proceed: true,
					blocking_reason: null,
					target_id: svcDeactPrev[ 1 ],
					active_holds_to_invalidate_count: 1,
					future_booked_slots_count: 2,
					future_needs_review_slots_count: 0,
					future_in_progress_slots_count: 0,
					future_unbooked_slots_count: 0,
					tombstones_to_create_count: 0,
					assigned_related_count: 2,
					admin_notification_responsibility: true,
					warning_message:
						'Deactivating this service will remove public visibility across 2 assigned doctor(s), invalidate 1 active hold(s), and preserve 2 future terminal slot(s). Administrators are responsible for notifying affected customers.',
				},
			} );
		}

		const svcDeact = path.match( /^\/services\/([^/]+)\/deactivate$/ );
		if ( method === 'POST' && svcDeact ) {
			const svc = state.services.find(
				( item ) => item.service_id === svcDeact[ 1 ]
			);
			if ( svc ) {
				svc.is_active = false;
			}
			return jsonResponse( {
				result: {
					operation: 'service_deactivate',
					mutated: true,
					holds_invalidated_count: 1,
				},
			} );
		}

		const svcDelPrev = path.match(
			/^\/services\/([^/]+)\/delete\/preview$/
		);
		if ( method === 'POST' && svcDelPrev ) {
			return jsonResponse( {
				warning: {
					operation: 'service_delete',
					requires_confirmation: true,
					can_proceed: true,
					blocking_reason: null,
					target_id: svcDelPrev[ 1 ],
					active_holds_to_invalidate_count: 0,
					future_booked_slots_count: 1,
					future_needs_review_slots_count: 0,
					future_in_progress_slots_count: 0,
					future_unbooked_slots_count: 0,
					tombstones_to_create_count: 0,
					assigned_related_count: 1,
					admin_notification_responsibility: true,
					warning_message:
						'Deleting this service will remove 1 doctor assignment(s), invalidate 0 active hold(s), and leave assigned doctors future terminal slot(s) intact. Administrators are responsible for notifying affected customers.',
				},
			} );
		}

		const svcDel = path.match( /^\/services\/([^/]+)$/ );
		if ( method === 'DELETE' && svcDel ) {
			state.services = state.services.filter(
				( item ) => item.service_id !== svcDel[ 1 ]
			);
			delete state.assignments[ svcDel[ 1 ] ];
			return jsonResponse( {
				result: {
					operation: 'service_delete',
					mutated: true,
				},
			} );
		}

		return jsonResponse(
			{ message: `Unhandled ${ method } ${ path }` },
			404
		);
	} );

	return { state, fetchMock };
};

describe( 'IMP-033 admin catalog UI interactions and AC-007', () => {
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

	test( 'prevents invalid localized doctor creation and handles AC-007 deactivate, blocked delete, and tombstone deletion warnings', async () => {
		const { state, fetchMock } = createMockApiServer();
		window.fetch = fetchMock;

		await act( async () => {
			root.render( createElement( App, { initialTab: 'doctors' } ) );
		} );
		await flushPromises();

		expect( container.textContent ).toContain( 'Dr. One' );
		expect(
			state.requests.some( ( req ) =>
				req.path.includes( '/didar/field-maps' )
			)
		).toBe( false );

		// Attempt to submit empty localized doctor names -> blocked without POST /doctors.
		const createButton = findByText( container, 'button', 'Create doctor' );
		await clickElement( createButton );
		await flushPromises();

		expect(
			container.querySelector( '[role="alert"]' ).textContent
		).toContain( 'Doctor name (FA) cannot be empty.' );
		expect(
			state.requests.some(
				( req ) => req.method === 'POST' && req.path === '/doctors'
			)
		).toBe( false );

		// Fill valid localized names and create doctor.
		await changeInputValue(
			findInputByLabel( container, 'Doctor name (FA)' ),
			'دکتر سه'
		);
		await changeInputValue(
			findInputByLabel( container, 'Doctor name (AR)' ),
			'د. ثلاثة'
		);
		await changeInputValue(
			findInputByLabel( container, 'Doctor name (EN)' ),
			'Dr. Three'
		);
		await clickElement( createButton );
		await flushPromises();

		expect( container.textContent ).toContain( 'Dr. Three' );

		// AC-007 Deactivate doctor shows warning with future booked slots and requires confirmation.
		const docOneRow = Array.from(
			container.querySelectorAll( 'tbody tr' )
		).find( ( row ) => row.textContent.includes( 'Dr. One' ) );
		await clickElement( findByText( docOneRow, 'button', 'Deactivate' ) );
		await flushPromises();

		const dialog = container.querySelector( '[role="alertdialog"]' );
		expect( dialog ).not.toBeNull();
		expect( dialog.textContent ).toContain( 'Future booked slots: 1' );
		expect( dialog.textContent ).toContain(
			'notifying affected customers'
		);

		const confirmDeactBtn = findByText(
			dialog,
			'button',
			'Confirm deactivation'
		);
		expect( confirmDeactBtn.disabled ).toBe( true );

		await toggleCheckbox(
			dialog.querySelector( 'input[type="checkbox"]' ),
			true
		);
		expect( confirmDeactBtn.disabled ).toBe( false );

		await clickElement( confirmDeactBtn );
		await flushPromises();

		expect(
			state.doctors.find( ( d ) => d.doctor_id === DOC_1 ).is_active
		).toBe( false );

		// Blocked deletion when booking_in_progress is active disables confirmation button.
		state.blockedDeleteDoctorIds.add( DOC_2 );
		const docTwoRow = Array.from(
			container.querySelectorAll( 'tbody tr' )
		).find( ( row ) => row.textContent.includes( 'Dr. Two' ) );
		await clickElement( findByText( docTwoRow, 'button', 'Delete' ) );
		await flushPromises();

		const blockedDialog = container.querySelector( '[role="alertdialog"]' );
		expect( blockedDialog.textContent ).toContain(
			'booking_in_progress_active'
		);
		expect(
			findByText( blockedDialog, 'button', 'Confirm deletion' ).disabled
		).toBe( true );
		await clickElement( findByText( blockedDialog, 'button', 'Cancel' ) );

		// Allowed deletion creates tombstone and shows it after confirmation (AC-007).
		state.blockedDeleteDoctorIds.delete( DOC_2 );
		await clickElement( findByText( docTwoRow, 'button', 'Delete' ) );
		await flushPromises();

		const deleteDialog = container.querySelector( '[role="alertdialog"]' );
		expect( deleteDialog.textContent ).toContain(
			'Immutable terminal tombstones to retain: 1'
		);
		await toggleCheckbox(
			deleteDialog.querySelector( 'input[type="checkbox"]' ),
			true
		);
		await clickElement(
			findByText( deleteDialog, 'button', 'Confirm deletion' )
		);
		await flushPromises();

		expect(
			state.doctors.find( ( d ) => d.doctor_id === DOC_2 )
		).toBeUndefined();
		expect( container.textContent ).toContain(
			'Active terminal tombstones (deleted doctors with future bookings)'
		);
	} );

	test( 'enforces service validation, extra mapping gate, assignment removal confirmation/reflection, and AC-007 warnings', async () => {
		const { state, fetchMock } = createMockApiServer();
		window.fetch = fetchMock;

		await act( async () => {
			root.render( createElement( App, { initialTab: 'services' } ) );
		} );
		await flushPromises();

		// Invalid service creation (empty names, inverted ages, 0 assigned doctors, unmapped extra cannot publish).
		await changeInputValue(
			findInputByLabel( container, 'Minimum age' ),
			'50'
		);
		await changeInputValue(
			findInputByLabel( container, 'Maximum age' ),
			'10'
		);
		await clickElement(
			findByText( container, 'button', 'Add text extra field' )
		);

		const keyInput = findInputByLabel( container, 'Stable key' );
		await changeInputValue( keyInput, 'unmapped_note' );
		const publishCheckbox = findInputByLabel(
			container,
			'Publish to public booking form'
		);
		expect( publishCheckbox.disabled ).toBe( true );

		await clickElement(
			findByText( container, 'button', 'Create service' )
		);
		await flushPromises();

		const alertText =
			container.querySelector( '[role="alert"]' ).textContent;
		expect( alertText ).toContain( 'Service name (FA) cannot be empty.' );
		expect( alertText ).toContain(
			'Minimum age cannot exceed maximum age.'
		);
		expect( alertText ).toContain(
			'Each service requires at least one assigned doctor.'
		);
		expect(
			state.requests.some(
				( req ) => req.method === 'POST' && req.path === '/services'
			)
		).toBe( false );

		// Fix service inputs, map extra to company_name so publish becomes enabled, and create with DOC_1.
		await changeInputValue(
			findInputByLabel( container, 'Service name (FA)' ),
			'جراحی'
		);
		await changeInputValue(
			findInputByLabel( container, 'Service name (AR)' ),
			'جراحة'
		);
		await changeInputValue(
			findInputByLabel( container, 'Service name (EN)' ),
			'Surgery'
		);
		await changeInputValue(
			findInputByLabel( container, 'Minimum age' ),
			'18'
		);
		await changeInputValue(
			findInputByLabel( container, 'Maximum age' ),
			'65'
		);
		await changeInputValue( keyInput, 'company_name' );
		expect( publishCheckbox.disabled ).toBe( false );
		await toggleCheckbox( publishCheckbox, true );
		await changeInputValue(
			findInputByLabel( container, 'Label (FA)' ),
			'شرکت'
		);
		await changeInputValue(
			findInputByLabel( container, 'Label (AR)' ),
			'الشركة'
		);
		await changeInputByLabel( container, 'Label (EN)', 'Company' );

		const docOneAssignCheckbox = findInputByLabel( container, 'Dr. One' );
		await toggleCheckbox( docOneAssignCheckbox, true );

		await clickElement(
			findByText( container, 'button', 'Create service' )
		);
		await flushPromises();

		expect( container.textContent ).toContain( 'Surgery' );
		expect( state.assignments[ SVC_2 ] ).toEqual( [ DOC_1 ] );
		expect( container.textContent ).not.toContain( 'Field_' );

		// Edit existing Cardiology service (assigned DOC_1 + DOC_2), remove DOC_2, confirm warning, verify reflected after save.
		const cardioRow = Array.from(
			container.querySelectorAll( 'tbody tr' )
		).find( ( row ) => row.textContent.includes( 'Cardiology' ) );
		await clickElement( findByText( cardioRow, 'button', 'Edit' ) );
		await flushPromises();

		const docOneBox = findInputByLabel( container, 'Dr. One' );
		const docTwoBox = findInputByLabel( container, 'Dr. Two' );
		expect( docOneBox.checked ).toBe( true );
		expect( docTwoBox.checked ).toBe( true );

		await toggleCheckbox( docTwoBox, false );
		await clickElement( findByText( container, 'button', 'Save service' ) );
		await flushPromises();

		const syncDialog = container.querySelector( '[role="alertdialog"]' );
		expect( syncDialog ).not.toBeNull();
		expect( syncDialog.textContent ).toContain(
			'Confirm assignment removal'
		);
		expect( syncDialog.textContent ).toContain(
			'Removing 1 service-doctor assignment(s)'
		);

		await toggleCheckbox(
			syncDialog.querySelector( 'input[type="checkbox"]' ),
			true
		);
		await clickElement(
			findByText( syncDialog, 'button', 'Confirm and save service' )
		);
		await flushPromises();

		expect( state.assignments[ SVC_1 ] ).toEqual( [ DOC_1 ] );
		expect( findInputByLabel( container, 'Dr. One' ).checked ).toBe( true );
		expect( findInputByLabel( container, 'Dr. Two' ).checked ).toBe(
			false
		);

		// AC-007 service deactivation and deletion warnings show and allow confirmed completion.
		const updatedCardioRow = Array.from(
			container.querySelectorAll( 'tbody tr' )
		).find( ( row ) => row.textContent.includes( 'Cardiology' ) );
		await clickElement(
			findByText( updatedCardioRow, 'button', 'Deactivate' )
		);
		await flushPromises();

		const svcDeactDialog = container.querySelector(
			'[role="alertdialog"]'
		);
		expect( svcDeactDialog.textContent ).toContain(
			'Future booked slots: 2'
		);
		await toggleCheckbox(
			svcDeactDialog.querySelector( 'input[type="checkbox"]' ),
			true
		);
		await clickElement(
			findByText( svcDeactDialog, 'button', 'Confirm deactivation' )
		);
		await flushPromises();
		expect(
			state.services.find( ( s ) => s.service_id === SVC_1 ).is_active
		).toBe( false );

		await clickElement(
			findByText( updatedCardioRow, 'button', 'Delete' )
		);
		await flushPromises();

		const svcDelDialog = container.querySelector( '[role="alertdialog"]' );
		expect( svcDelDialog.textContent ).toContain(
			'Future booked slots: 1'
		);
		await toggleCheckbox(
			svcDelDialog.querySelector( 'input[type="checkbox"]' ),
			true
		);
		await clickElement(
			findByText( svcDelDialog, 'button', 'Confirm deletion' )
		);
		await flushPromises();
		expect(
			state.services.find( ( s ) => s.service_id === SVC_1 )
		).toBeUndefined();
	} );

	test( 'navigates between Settings, Doctors, and Services tabs and gates form-based doctor deactivation behind preview confirmation', async () => {
		const { state, fetchMock } = createMockApiServer();
		window.fetch = fetchMock;

		await act( async () => {
			root.render( createElement( App ) );
		} );
		await flushPromises();

		// Switch from default Settings tab to Doctors tab via tab control.
		await clickElement(
			findByText( container, '[role="tab"]', 'Doctors' )
		);
		await flushPromises();
		expect( container.textContent ).toContain( 'Dr. One' );

		// Edit Dr. One and uncheck Active -> saving triggers deactivation preview instead of direct PUT.
		const docOneRow = Array.from(
			container.querySelectorAll( 'tbody tr' )
		).find( ( row ) => row.textContent.includes( 'Dr. One' ) );
		await clickElement( findByText( docOneRow, 'button', 'Edit' ) );

		const activeCheckbox = findInputByLabel(
			container,
			'Active (eligible for public booking)'
		);
		await toggleCheckbox( activeCheckbox, false );
		await clickElement( findByText( container, 'button', 'Save doctor' ) );
		await flushPromises();

		const dialog = container.querySelector( '[role="alertdialog"]' );
		expect( dialog ).not.toBeNull();
		expect( dialog.textContent ).toContain( 'Confirm doctor deactivation' );
		expect(
			state.doctors.find( ( d ) => d.doctor_id === DOC_1 ).is_active
		).toBe( true );

		await toggleCheckbox(
			dialog.querySelector( 'input[type="checkbox"]' ),
			true
		);
		await clickElement(
			findByText( dialog, 'button', 'Confirm deactivation' )
		);
		await flushPromises();
		expect(
			state.doctors.find( ( d ) => d.doctor_id === DOC_1 ).is_active
		).toBe( false );

		// Switch to Services tab.
		await clickElement(
			findByText( container, '[role="tab"]', 'Services' )
		);
		await flushPromises();
		expect( container.textContent ).toContain( 'Cardiology' );
	} );

	test( 'selects, previews, saves, and removes circular thumbnails for doctors and services via wp.media', async () => {
		const { state, fetchMock } = createMockApiServer();
		window.fetch = fetchMock;

		const listeners = {};
		let selectedAttachment = {
			id: 77,
			url: 'https://clinic.test/wp-content/uploads/doc-full.jpg',
			sizes: {
				thumbnail: {
					url: 'https://clinic.test/wp-content/uploads/doc-150x150.jpg',
				},
			},
		};
		const mockFrame = {
			on: jest.fn( ( eventName, callback ) => {
				listeners[ eventName ] = callback;
			} ),
			state: () => ( {
				get: () => ( {
					first: () => ( {
						toJSON: () => selectedAttachment,
					} ),
				} ),
			} ),
			open: jest.fn( () => {
				if ( listeners.select ) {
					listeners.select();
				}
			} ),
		};
		window.wp = {
			media: jest.fn( () => mockFrame ),
		};

		await act( async () => {
			root.render( createElement( App, { initialTab: 'doctors' } ) );
		} );
		await flushPromises();

		const docRow = Array.from(
			container.querySelectorAll( 'tbody tr' )
		).find( ( row ) => row.textContent.includes( 'Dr. One' ) );
		expect(
			docRow.querySelector( '.mc-catalog-table-thumb-placeholder' )
		).not.toBeNull();

		await clickElement( findByText( docRow, 'button', 'Edit' ) );
		await clickElement( findByText( container, 'button', 'Select image' ) );

		const previewImg = container.querySelector( '.mc-thumbnail-preview' );
		expect( previewImg ).not.toBeNull();
		expect( previewImg.getAttribute( 'src' ) ).toBe(
			'https://clinic.test/wp-content/uploads/doc-150x150.jpg'
		);

		await clickElement( findByText( container, 'button', 'Save doctor' ) );
		await flushPromises();

		const putDocRequest = state.requests.find(
			( req ) =>
				req.method === 'PUT' && req.path === `/doctors/${ DOC_1 }`
		);
		expect( putDocRequest.body.thumbnail_id ).toBe( 77 );

		await clickElement( findByText( container, 'button', 'Remove image' ) );
		expect(
			container.querySelector( '.mc-thumbnail-preview-placeholder' )
		).not.toBeNull();
		await clickElement( findByText( container, 'button', 'Save doctor' ) );
		await flushPromises();

		const clearDocRequest = state.requests
			.filter(
				( req ) =>
					req.method === 'PUT' && req.path === `/doctors/${ DOC_1 }`
			)
			.pop();
		expect( clearDocRequest.body.thumbnail_id ).toBeNull();

		// Switch to services and pick a thumbnail.
		selectedAttachment = {
			id: 88,
			url: 'https://clinic.test/wp-content/uploads/svc-full.jpg',
			sizes: {
				thumbnail: {
					url: 'https://clinic.test/wp-content/uploads/svc-150x150.jpg',
				},
			},
		};
		await clickElement(
			findByText( container, '[role="tab"]', 'Services' )
		);
		await flushPromises();
		const svcRow = Array.from(
			container.querySelectorAll( 'tbody tr' )
		).find( ( row ) => row.textContent.includes( 'Cardiology' ) );
		await clickElement( findByText( svcRow, 'button', 'Edit' ) );
		await flushPromises();
		await clickElement( findByText( container, 'button', 'Select image' ) );
		await clickElement( findByText( container, 'button', 'Save service' ) );
		await flushPromises();

		const putSvcRequest = state.requests.find(
			( req ) =>
				req.method === 'PUT' && req.path === `/services/${ SVC_1 }`
		);
		expect( putSvcRequest.body.thumbnail_id ).toBe( 88 );

		delete window.wp;
	} );
} );

async function changeInputByLabel( container, labelText, value ) {
	await changeInputValue( findInputByLabel( container, labelText ), value );
}
