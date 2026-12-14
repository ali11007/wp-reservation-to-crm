// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createElement, createRoot } from '@wordpress/element';
import { App } from '../../assets/src/admin';

global.IS_REACT_ACT_ENVIRONMENT = true;

const DOC_1 = '11111111-1111-4111-8111-111111111111';
const DOC_2 = '22222222-2222-4222-8222-222222222222';
const SLOT_NEEDS_REVIEW = '77777777-7777-4777-8777-777777777777';

const flushPromises = async () => {
	await act( async () => {
		await Promise.resolve();
		await Promise.resolve();
		await Promise.resolve();
	} );
};

const clickElement = async ( element ) => {
	await act( async () => {
		element.click();
	} );
};

const changeSelectValue = async ( select, value ) => {
	await act( async () => {
		const descriptor = Object.getOwnPropertyDescriptor(
			window.HTMLSelectElement.prototype,
			'value'
		);
		descriptor.set.call( select, value );
		select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
};

const findByText = ( container, selector, text ) =>
	Array.from( container.querySelectorAll( selector ) ).find( ( node ) =>
		node.textContent.includes( text )
	);

const findSelectByLabel = ( container, labelText ) => {
	const label = Array.from( container.querySelectorAll( 'label' ) ).find(
		( node ) => node.textContent.includes( labelText )
	);
	return label ? label.querySelector( 'select' ) : null;
};

const createMockCalendarServer = () => {
	const baseSlots = [
		{
			slot_id: 'aaaa1111-1111-4111-8111-111111111111',
			local_date: '2030-06-02',
			local_time: '09:00',
			starts_at_utc: '2030-06-02T05:30:00Z',
			ends_at_utc: '2030-06-02T06:00:00Z',
			effective_state: 'available',
			persisted_state: 'available',
			enabled: true,
			is_held: false,
			is_terminal_or_locked: false,
		},
		{
			slot_id: 'aaaa2222-2222-4222-8222-222222222222',
			local_date: '2030-06-02',
			local_time: '09:30',
			starts_at_utc: '2030-06-02T06:00:00Z',
			ends_at_utc: '2030-06-02T06:30:00Z',
			effective_state: 'held',
			persisted_state: 'available',
			enabled: true,
			is_held: true,
			is_terminal_or_locked: false,
		},
		{
			slot_id: null,
			local_date: '2030-06-02',
			local_time: '10:00',
			starts_at_utc: '2030-06-02T06:30:00Z',
			ends_at_utc: '2030-06-02T07:00:00Z',
			effective_state: 'unconfigured',
			persisted_state: 'unconfigured',
			enabled: false,
			is_held: false,
			is_terminal_or_locked: false,
		},
		{
			slot_id: 'aaaa3333-3333-4333-8333-333333333333',
			local_date: '2030-06-02',
			local_time: '10:30',
			starts_at_utc: '2030-06-02T07:00:00Z',
			ends_at_utc: '2030-06-02T07:30:00Z',
			effective_state: 'unavailable',
			persisted_state: 'unavailable',
			enabled: false,
			is_held: false,
			is_terminal_or_locked: false,
		},
		{
			slot_id: 'aaaa4444-4444-4444-8444-444444444444',
			local_date: '2030-06-03',
			local_time: '09:00',
			starts_at_utc: '2030-06-03T05:30:00Z',
			ends_at_utc: '2030-06-03T06:00:00Z',
			effective_state: 'booked',
			persisted_state: 'booked',
			enabled: true,
			is_held: false,
			is_terminal_or_locked: true,
		},
		{
			slot_id: 'aaaa5555-5555-4555-8555-555555555555',
			local_date: '2030-06-03',
			local_time: '09:30',
			starts_at_utc: '2030-06-03T06:00:00Z',
			ends_at_utc: '2030-06-03T06:30:00Z',
			effective_state: 'booking_in_progress',
			persisted_state: 'booking_in_progress',
			enabled: true,
			is_held: false,
			is_terminal_or_locked: true,
		},
		{
			slot_id: SLOT_NEEDS_REVIEW,
			local_date: '2030-06-03',
			local_time: '10:00',
			starts_at_utc: '2030-06-03T06:30:00Z',
			ends_at_utc: '2030-06-03T07:00:00Z',
			effective_state: 'needs_review_locked',
			persisted_state: 'needs_review_locked',
			enabled: true,
			is_held: false,
			is_terminal_or_locked: true,
		},
	];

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
		revisions: {
			[ DOC_1 ]: 7,
			[ DOC_2 ]: 1,
		},
		schedulingRevision: 3,
		slotsByDoctor: {
			[ DOC_1 ]: baseSlots.map( ( s ) => ( { ...s } ) ),
			[ DOC_2 ]: [
				{
					slot_id: null,
					local_date: '2030-06-02',
					local_time: '09:00',
					starts_at_utc: '2030-06-02T05:30:00Z',
					ends_at_utc: '2030-06-02T06:00:00Z',
					effective_state: 'unconfigured',
					persisted_state: 'unconfigured',
					enabled: false,
					is_held: false,
					is_terminal_or_locked: false,
				},
			],
		},
		drafts: {},
		draftCounter: 0,
		requests: [],
	};

	const buildGrid = ( doctorId ) => ( {
		doctor_id: doctorId,
		revision: state.revisions[ doctorId ],
		scheduling_revision: state.schedulingRevision,
		site_timezone: 'Asia/Tehran',
		duration_minutes: 30,
		horizon_dates: [ '2030-06-02', '2030-06-03' ],
		omitted_dst_candidates: [],
		slots: state.slotsByDoctor[ doctorId ].map( ( s ) => ( { ...s } ) ),
	} );

	const buildInitialSelection = ( doctorId ) =>
		state.slotsByDoctor[ doctorId ]
			.filter( ( s ) => ! s.is_terminal_or_locked )
			.map( ( s ) => ( {
				local_date: s.local_date,
				local_time: s.local_time,
				enabled: s.enabled,
			} ) );

	const jsonResponse = ( body, status = 200, extraHeaders = {} ) => {
		const normalizedHeaders = {};
		for ( const [ k, v ] of Object.entries( extraHeaders ) ) {
			normalizedHeaders[ k.toLowerCase() ] = v;
		}
		return Promise.resolve( {
			ok: status >= 200 && status < 300,
			status,
			headers: {
				get: ( name ) =>
					normalizedHeaders[ name.toLowerCase() ] || null,
			},
			json: () => Promise.resolve( body ),
		} );
	};

	const getHeader = ( headers, name ) => {
		const target = name.toLowerCase();
		for ( const [ k, v ] of Object.entries( headers || {} ) ) {
			if ( k.toLowerCase() === target ) {
				return v;
			}
		}
		return null;
	};

	const fetchMock = jest.fn( ( url, options = {} ) => {
		const cleanUrl = url.replace(
			'https://clinic.test/wp-json/mahan-clinic/v1/admin',
			''
		);
		const [ path, query ] = cleanUrl.split( '?' );
		const method = ( options.method || 'GET' ).toUpperCase();
		const body = options.body ? JSON.parse( options.body ) : {};
		const reqHeaders = options.headers || {};
		state.requests.push( {
			method,
			path,
			query,
			body,
			headers: reqHeaders,
		} );

		if ( method === 'GET' && path === '/doctors' ) {
			return jsonResponse( { doctors: state.doctors } );
		}
		if ( method === 'GET' && path === '/tombstones' ) {
			return jsonResponse( { tombstones: [] } );
		}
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

		const calMatch = path.match( /^\/doctors\/([^/]+)\/calendar$/ );
		if ( method === 'GET' && calMatch ) {
			return jsonResponse( { calendar: buildGrid( calMatch[ 1 ] ) } );
		}

		if ( method === 'PUT' && calMatch ) {
			const doctorId = calMatch[ 1 ];
			const currentRev = state.revisions[ doctorId ];
			if (
				body.base_revision !== currentRev ||
				body.base_scheduling_revision !== state.schedulingRevision
			) {
				return jsonResponse(
					{
						code: 'mc_calendar_conflict',
						message:
							'Doctor calendar or global scheduling settings changed since load. Reload before saving.',
						data: {
							current_revision: currentRev,
							current_scheduling_revision:
								state.schedulingRevision,
							reload_path: `/mahan-clinic/v1/admin/doctors/${ doctorId }/calendar`,
						},
					},
					409
				);
			}

			let changed = false;
			let holdsDeleted = 0;
			const desiredMap = new Map(
				body.selections.map( ( entry ) => [
					`${ entry.local_date }|${ entry.local_time }`,
					Boolean( entry.enabled ),
				] )
			);

			for ( const slot of state.slotsByDoctor[ doctorId ] ) {
				if ( slot.is_terminal_or_locked ) {
					continue;
				}
				const key = `${ slot.local_date }|${ slot.local_time }`;
				if ( ! desiredMap.has( key ) ) {
					continue;
				}
				const nextEnabled = desiredMap.get( key );
				if ( Boolean( slot.enabled ) !== nextEnabled ) {
					changed = true;
					if ( slot.is_held && ! nextEnabled ) {
						holdsDeleted += 1;
						slot.is_held = false;
					}
					slot.enabled = nextEnabled;
					slot.effective_state = nextEnabled
						? 'available'
						: 'unavailable';
					slot.persisted_state = slot.effective_state;
				}
			}

			if ( changed ) {
				state.revisions[ doctorId ] = currentRev + 1;
			}

			let draftDeleted = false;
			if ( body.draft_id && state.drafts[ body.draft_id ] ) {
				delete state.drafts[ body.draft_id ];
				draftDeleted = true;
			}

			return jsonResponse( {
				changed,
				previous_revision: currentRev,
				current_revision: state.revisions[ doctorId ],
				scheduling_revision: state.schedulingRevision,
				draft_deleted: draftDeleted,
				invalidation: changed
					? { holds_deleted_count: holdsDeleted }
					: null,
				calendar: buildGrid( doctorId ),
			} );
		}

		const startDraftMatch = path.match(
			/^\/doctors\/([^/]+)\/drafts\/start$/
		);
		if ( method === 'POST' && startDraftMatch ) {
			const doctorId = startDraftMatch[ 1 ];
			const incomingSecret = getHeader(
				reqHeaders,
				'X-MC-Draft-Tab-Secret'
			);
			const existing = Object.values( state.drafts ).find(
				( item ) =>
					item.doctor_id === doctorId &&
					incomingSecret &&
					item.tabSecret === incomingSecret
			);

			const grid = buildGrid( doctorId );
			if ( existing ) {
				return jsonResponse( {
					calendar: grid,
					draft: existing.record,
					resumed: true,
					is_stale:
						existing.record.base_revision !== grid.revision ||
						existing.record.base_scheduling_revision !==
							grid.scheduling_revision,
				} );
			}

			state.draftCounter += 1;
			const draftId = `dddddddd-dddd-4ddd-8ddd-${ String(
				state.draftCounter
			).padStart( 12, '0' ) }`;
			const secret = `tab-secret-${ state.draftCounter }`;
			const record = {
				draft_id: draftId,
				doctor_id: doctorId,
				owner_user_id: 42,
				base_revision: grid.revision,
				base_scheduling_revision: grid.scheduling_revision,
				draft_revision: 1,
				etag: '"1"',
				selection: buildInitialSelection( doctorId ),
			};
			state.drafts[ draftId ] = {
				doctor_id: doctorId,
				tabSecret: secret,
				record,
			};

			return jsonResponse(
				{
					calendar: grid,
					draft: record,
					resumed: false,
					is_stale: false,
				},
				201,
				{
					'X-MC-Draft-Tab-Secret': secret,
				}
			);
		}

		const draftMatch = path.match( /^\/drafts\/([^/]+)$/ );
		if ( method === 'PUT' && draftMatch ) {
			const stored = state.drafts[ draftMatch[ 1 ] ];
			const secret = getHeader( reqHeaders, 'X-MC-Draft-Tab-Secret' );
			const ifMatch = getHeader( reqHeaders, 'If-Match' );
			if ( ! stored || stored.tabSecret !== secret ) {
				return jsonResponse(
					{ code: 'mc_draft_not_found', message: 'Draft not found.' },
					404
				);
			}
			const expectedRev = Number.parseInt(
				String( ifMatch || '' ).replace( /"/g, '' ),
				10
			);
			if ( stored.record.draft_revision !== expectedRev ) {
				return jsonResponse(
					{
						code: 'mc_draft_conflict',
						message: 'Stale draft revision.',
						data: {
							current_draft_revision:
								stored.record.draft_revision,
						},
					},
					409
				);
			}
			stored.record.selection = body.selection;
			stored.record.draft_revision += 1;
			stored.record.etag = `"${ stored.record.draft_revision }"`;
			return jsonResponse( { draft: stored.record } );
		}

		if ( method === 'DELETE' && draftMatch ) {
			const stored = state.drafts[ draftMatch[ 1 ] ];
			const secret = getHeader( reqHeaders, 'X-MC-Draft-Tab-Secret' );
			if ( ! stored || stored.tabSecret !== secret ) {
				return jsonResponse(
					{ code: 'mc_draft_not_found', message: 'Draft not found.' },
					404
				);
			}
			delete state.drafts[ draftMatch[ 1 ] ];
			return jsonResponse( {
				discarded: true,
				draft_id: draftMatch[ 1 ],
			} );
		}

		const rebaseMatch = path.match( /^\/drafts\/([^/]+)\/rebase$/ );
		if ( method === 'POST' && rebaseMatch ) {
			const stored = state.drafts[ rebaseMatch[ 1 ] ];
			const secret = getHeader( reqHeaders, 'X-MC-Draft-Tab-Secret' );
			const ifMatch = getHeader( reqHeaders, 'If-Match' );
			const expectedRev = Number.parseInt(
				String( ifMatch || '' ).replace( /"/g, '' ),
				10
			);
			if (
				! stored ||
				stored.tabSecret !== secret ||
				stored.record.draft_revision !== expectedRev
			) {
				return jsonResponse(
					{ code: 'mc_draft_conflict', message: 'Draft conflict.' },
					409
				);
			}
			stored.record.selection = body.selection;
			stored.record.base_revision = body.base_revision;
			stored.record.base_scheduling_revision =
				body.base_scheduling_revision;
			stored.record.draft_revision += 1;
			return jsonResponse( { draft: stored.record } );
		}

		if ( method === 'GET' && path === '/incidents/needs-review' ) {
			const doctorId = new URLSearchParams( query || '' ).get(
				'doctor_id'
			);
			const items = ( state.slotsByDoctor[ doctorId ] || [] )
				.filter( ( s ) => s.effective_state === 'needs_review_locked' )
				.map( ( s ) => ( {
					slot_id: s.slot_id,
					doctor_id: doctorId,
					local_date: s.local_date,
					local_start_time: s.local_time,
					starts_at_utc: s.starts_at_utc,
					ends_at_utc: s.ends_at_utc,
					state: 'needs_review_locked',
					enabled: true,
					is_past: false,
					allowed_final_states: [ 'booked', 'unavailable' ],
				} ) );
			return jsonResponse( {
				total_count: items.length,
				slots: items,
			} );
		}

		if (
			method === 'GET' &&
			path === '/incidents/needs-review/diagnostics'
		) {
			const doctorId = new URLSearchParams( query || '' ).get(
				'doctor_id'
			);
			const count = ( state.slotsByDoctor[ doctorId ] || [] ).filter(
				( s ) => s.effective_state === 'needs_review_locked'
			).length;
			return jsonResponse( {
				diagnostics: {
					total_locked_count: count,
					future_locked_count: count,
					past_pending_cleanup_count: 0,
					timezone_gate_code: 'healthy',
				},
			} );
		}

		const finalizeMatch = path.match(
			/^\/incidents\/needs-review\/([^/]+)\/finalize$/
		);
		if ( method === 'POST' && finalizeMatch ) {
			const slotId = finalizeMatch[ 1 ];
			const doctorId = body.doctor_id;
			const targetState = body.target_state;
			if ( targetState !== 'booked' && targetState !== 'unavailable' ) {
				return jsonResponse(
					{
						code: 'mc_invalid_target_state',
						message: 'Invalid target state.',
					},
					400
				);
			}
			const slot = state.slotsByDoctor[ doctorId ].find(
				( s ) => s.slot_id === slotId
			);
			slot.effective_state = targetState;
			slot.persisted_state = targetState;
			slot.enabled = targetState === 'booked';
			state.revisions[ doctorId ] += 1;
			return jsonResponse( {
				result: {
					slot_id: slotId,
					final_state: targetState,
					doctor_revision: state.revisions[ doctorId ],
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

describe( 'IMP-034 calendar editor UI, C1-D5 lifecycle, localization/RTL, and needs-review finalization', () => {
	let container;
	let root;
	let originalFetch;

	beforeEach( () => {
		originalFetch = window.fetch;
		window.sessionStorage.clear();
		window.MahanClinicBookingAdmin = {
			restRoot: 'https://clinic.test/wp-json/mahan-clinic/v1/admin',
			nonce: 'wp-rest-nonce-cal',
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
		window.sessionStorage.clear();
		delete window.MahanClinicBookingAdmin;
	} );

	test( 'renders Jalali/RTL/LTR presentations, distinct hold/booked/locked visual states, and needs-review finalization only', async () => {
		const { state, fetchMock } = createMockCalendarServer();
		window.fetch = fetchMock;

		await act( async () => {
			root.render( createElement( App, { initialTab: 'calendar' } ) );
		} );
		await flushPromises();

		// Default Persian Jalali RTL presentation.
		const workspace = container.querySelector( '.mc-calendar-workspace' );
		expect( workspace.getAttribute( 'dir' ) ).toBe( 'rtl' );
		expect( workspace.getAttribute( 'lang' ) ).toBe( 'fa' );
		expect( container.textContent ).toContain( 'شنبه' );
		expect( container.textContent ).toContain( '۱۴۰۹/۰۳/۱۲' );
		expect( container.textContent ).toContain( '۰۹:۳۰ · رزرو موقت فعال' );

		// Switch presentation to Arabic (RTL Gregorian Monday-first) then English (LTR Gregorian Monday-first).
		const localeSelect = findSelectByLabel(
			container,
			'Calendar presentation'
		);
		await changeSelectValue( localeSelect, 'ar' );
		expect( workspace.getAttribute( 'dir' ) ).toBe( 'rtl' );
		expect( workspace.getAttribute( 'lang' ) ).toBe( 'ar' );
		expect( container.textContent ).toContain( 'الاثنين' );
		expect( container.textContent ).toContain( '2030-06-02' );

		await changeSelectValue( localeSelect, 'en' );
		expect( workspace.getAttribute( 'dir' ) ).toBe( 'ltr' );
		expect( workspace.getAttribute( 'lang' ) ).toBe( 'en' );
		expect( container.textContent ).toContain( 'Mon' );
		expect( container.textContent ).toContain( '2030-06-02' );
		expect( container.textContent ).toContain( '09:30 · Active hold' );

		// Distinct visual state classes & protected terminal/locked controls.
		expect(
			container.querySelector( '[data-slot-state="available"]' )
		).not.toBeNull();
		expect(
			container.querySelector( '[data-slot-state="held"]' )
		).not.toBeNull();
		expect(
			container.querySelector( '[data-slot-state="unconfigured"]' )
		).not.toBeNull();
		expect(
			container.querySelector( '[data-slot-state="unavailable"]' )
		).not.toBeNull();
		expect(
			container.querySelector( '[data-slot-state="booked"] button' )
				.disabled
		).toBe( true );
		expect(
			container.querySelector(
				'[data-slot-state="booking_in_progress"] button'
			).disabled
		).toBe( true );
		expect(
			container.querySelector(
				'[data-slot-state="needs_review_locked"] button'
			).disabled
		).toBe( true );

		// Needs-review section offers ONLY booked/unavailable finalization (never enable/reopen/delete).
		const nrSection = container.querySelector( '.mc-needs-review-section' );
		const nrButtons = Array.from(
			nrSection.querySelectorAll( 'button' )
		).map( ( btn ) => btn.textContent );
		expect( nrButtons ).toEqual( [
			'Finalize as Booked',
			'Finalize as Unavailable',
		] );

		await clickElement(
			findByText( nrSection, 'button', 'Finalize as Booked' )
		);
		await flushPromises();

		expect(
			state.slotsByDoctor[ DOC_1 ].find(
				( s ) => s.slot_id === SLOT_NEEDS_REVIEW
			).effective_state
		).toBe( 'booked' );
		expect( state.revisions[ DOC_1 ] ).toBe( 8 );
		expect( container.textContent ).toContain(
			'No unresolved needs_review_locked slots for this doctor.'
		);
	} );

	test( 'supports D1/D2/D3 private draft refresh recovery, unsaved navigation keep/discard choices, and complete save', async () => {
		const { state, fetchMock } = createMockCalendarServer();
		window.fetch = fetchMock;

		await act( async () => {
			root.render(
				createElement( App, {
					initialTab: 'calendar',
					initialCalendarLocale: 'en',
				} )
			);
		} );
		await flushPromises();

		// Toggle unconfigured slot 10:00 -> autosaves private draft, saved slots stay untouched!
		const slot1000Btn = container.querySelector(
			'[data-slot-state="unconfigured"] button'
		);
		await clickElement( slot1000Btn );
		await flushPromises();

		expect(
			state.slotsByDoctor[ DOC_1 ].find(
				( s ) =>
					s.local_date === '2030-06-02' && s.local_time === '10:00'
			).enabled
		).toBe( false );
		expect( Object.keys( state.drafts ) ).toHaveLength( 1 );
		const firstDraftId = Object.keys( state.drafts )[ 0 ];
		expect( state.drafts[ firstDraftId ].record.draft_revision ).toBe( 2 );

		// D2 Keep draft & leave on tab navigation.
		await clickElement(
			findByText( container, '[role="tab"]', 'Doctors' )
		);
		const unsavedDialog = container.querySelector( '[role="alertdialog"]' );
		expect( unsavedDialog.textContent ).toContain(
			'Unsaved calendar edits'
		);

		await clickElement(
			findByText( unsavedDialog, 'button', 'Keep draft & leave' )
		);
		await flushPromises();
		expect( container.textContent ).toContain( 'Existing doctors' );
		expect( state.drafts[ firstDraftId ] ).toBeDefined();

		// Simulate page refresh / re-opening Calendar in same browser tab -> resumes private draft (D1).
		await act( async () => {
			root.unmount();
		} );
		root = createRoot( container );
		await act( async () => {
			root.render(
				createElement( App, {
					initialTab: 'calendar',
					initialCalendarLocale: 'en',
				} )
			);
		} );
		await flushPromises();

		expect( container.textContent ).toContain(
			'Resumed your private unsaved draft'
		);
		const resumedSlotCell = container.querySelector(
			'[data-local-date="2030-06-02"] [data-slot-state="unconfigured"]'
		);
		expect( resumedSlotCell.className ).toContain( 'mc-slot-dirty' );

		// D2 Discard draft & leave deletes only this draft without mutating saved slots.
		await clickElement(
			findByText( container, '[role="tab"]', 'Services' )
		);
		const discardDialog = container.querySelector( '[role="alertdialog"]' );
		await clickElement(
			findByText( discardDialog, 'button', 'Discard draft & leave' )
		);
		await flushPromises();

		expect( state.drafts[ firstDraftId ] ).toBeUndefined();
		expect( state.revisions[ DOC_1 ] ).toBe( 7 );

		// Switch back to Calendar, edit 10:00, and Save calendar -> commits revision 8 and deletes draft.
		await clickElement(
			findByText( container, '[role="tab"]', 'Calendar' )
		);
		await flushPromises();
		await clickElement(
			container.querySelector( '[data-slot-state="unconfigured"] button' )
		);
		await flushPromises();
		await clickElement(
			findByText( container, 'button', 'Save calendar' )
		);
		await flushPromises();

		expect( state.revisions[ DOC_1 ] ).toBe( 8 );
		expect( Object.keys( state.drafts ) ).toHaveLength( 0 );
		expect(
			state.slotsByDoctor[ DOC_1 ].find(
				( s ) =>
					s.local_date === '2030-06-02' && s.local_time === '10:00'
			).enabled
		).toBe( true );

		// C7 No-op save keeps revision at 8.
		await clickElement(
			findByText( container, 'button', 'Save calendar' )
		);
		await flushPromises();
		expect( state.revisions[ DOC_1 ] ).toBe( 8 );
		expect( container.textContent ).toContain(
			'No availability changes to save (revision 8).'
		);
	} );

	test( 'prevents window unload while dirty and isolates separate browser tabs (D3)', async () => {
		const { state, fetchMock } = createMockCalendarServer();
		window.fetch = fetchMock;

		await act( async () => {
			root.render(
				createElement( App, {
					initialTab: 'calendar',
					initialCalendarLocale: 'en',
				} )
			);
		} );
		await flushPromises();

		// Clean state does not prevent unload.
		const cleanUnload = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( cleanUnload );
		expect( cleanUnload.defaultPrevented ).toBe( false );

		// Toggle slot -> dirty state prevents unload.
		await clickElement(
			container.querySelector( '[data-slot-state="unconfigured"] button' )
		);
		await flushPromises();

		const dirtyUnload = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( dirtyUnload );
		expect( dirtyUnload.defaultPrevented ).toBe( true );

		const tab1DraftId = Object.keys( state.drafts )[ 0 ];

		// Simulate opening a second browser tab (isolated sessionStorage).
		await act( async () => {
			root.unmount();
		} );
		window.sessionStorage.clear();
		root = createRoot( container );
		await act( async () => {
			root.render(
				createElement( App, {
					initialTab: 'calendar',
					initialCalendarLocale: 'en',
				} )
			);
		} );
		await flushPromises();

		expect( Object.keys( state.drafts ) ).toHaveLength( 2 );
		const tab2DraftId = Object.keys( state.drafts ).find(
			( id ) => id !== tab1DraftId
		);
		expect( tab2DraftId ).toBeDefined();
		expect( state.drafts[ tab1DraftId ].record.draft_revision ).toBe( 2 );
		expect( state.drafts[ tab2DraftId ].record.draft_revision ).toBe( 1 );
	} );

	test( 'handles C1/C4/C6 stale save 409 conflict with reload-required and rebase flow without partial writes', async () => {
		const { state, fetchMock } = createMockCalendarServer();
		window.fetch = fetchMock;

		await act( async () => {
			root.render(
				createElement( App, {
					initialTab: 'calendar',
					initialCalendarLocale: 'en',
				} )
			);
		} );
		await flushPromises();

		// Admin edits 10:00 in draft (base revision 7, scheduling 3).
		await clickElement(
			container.querySelector( '[data-slot-state="unconfigured"] button' )
		);
		await flushPromises();

		// Meanwhile another admin commits revision 8 (disabling 09:00) and global scheduling bumps to 4.
		state.revisions[ DOC_1 ] = 8;
		state.schedulingRevision = 4;
		const slot0900 = state.slotsByDoctor[ DOC_1 ].find(
			( s ) => s.local_date === '2030-06-02' && s.local_time === '09:00'
		);
		slot0900.enabled = false;
		slot0900.effective_state = 'unavailable';

		// Stale save fails 409 and shows reload-required dialog without overwriting revision 8.
		await clickElement(
			findByText( container, 'button', 'Save calendar' )
		);
		await flushPromises();

		const conflictDialog = container.querySelector(
			'.mc-calendar-conflict'
		);
		expect( conflictDialog ).not.toBeNull();
		expect( conflictDialog.textContent ).toContain(
			'Calendar conflict — reload required'
		);
		expect( conflictDialog.textContent ).toContain(
			'Saved revisions: calendar 8, scheduling 4'
		);
		expect( state.revisions[ DOC_1 ] ).toBe( 8 );

		// Reload latest & rebase draft, then save succeeds at revision 9.
		await clickElement(
			findByText(
				conflictDialog,
				'button',
				'Reload latest & rebase my draft'
			)
		);
		await flushPromises();
		expect( container.querySelector( '.mc-calendar-conflict' ) ).toBeNull();

		await clickElement(
			findByText( container, 'button', 'Save calendar' )
		);
		await flushPromises();
		expect( state.revisions[ DOC_1 ] ).toBe( 9 );
		expect(
			state.slotsByDoctor[ DOC_1 ].find(
				( s ) =>
					s.local_date === '2030-06-02' && s.local_time === '10:00'
			).enabled
		).toBe( true );
	} );
} );
