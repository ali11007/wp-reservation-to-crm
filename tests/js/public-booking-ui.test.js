// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createElement, createRoot } from '@wordpress/element';
import { BookingApp, STEP_STATES } from '../../assets/src/public';

global.IS_REACT_ACT_ENVIRONMENT = true;

const SVC_1 = '11111111-1111-4111-8111-111111111111';
const DOC_1 = '22222222-2222-4222-8222-111111111111';
const SLOT_1 = '33333333-3333-4333-8333-111111111111';
const SLOT_2 = '33333333-3333-4333-8333-222222222222';

const flushPromises = async () => {
	await act( async () => {
		await Promise.resolve();
		await Promise.resolve();
		await Promise.resolve();
		await Promise.resolve();
	} );
};

const clickElement = async ( element ) => {
	await act( async () => {
		element.click();
	} );
	await flushPromises();
};

const changeInputValue = async ( input, value ) => {
	await act( async () => {
		const proto =
			input.tagName === 'SELECT'
				? window.HTMLSelectElement.prototype
				: window.HTMLInputElement.prototype;
		const descriptor = Object.getOwnPropertyDescriptor( proto, 'value' );
		descriptor.set.call( input, value );
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
};

const toggleCheckbox = async ( checkbox, checked ) => {
	await act( async () => {
		const descriptor = Object.getOwnPropertyDescriptor(
			window.HTMLInputElement.prototype,
			'checked'
		);
		descriptor.set.call( checkbox, checked );
		checkbox.dispatchEvent( new Event( 'click', { bubbles: true } ) );
		checkbox.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	} );
};

const submitForm = async ( container ) => {
	const form = container.querySelector( 'form' );
	await act( async () => {
		form.dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
	} );
	await flushPromises();
};

const jsonResponse = ( body, status = 200 ) =>
	Promise.resolve( {
		ok: status >= 200 && status < 300,
		status,
		json: async () => body,
	} );

const createMockServer = ( {
	unavailable = false,
	bookingOutcome = 'booked',
	bookingError = null,
} = {} ) => {
	const futureExpiry = new Date( Date.now() + 10 * 60 * 1000 ).toISOString();
	const horizonDates = Array.from( { length: 30 }, ( _, idx ) => {
		const day = String( idx + 1 ).padStart( 2, '0' );
		return `2030-05-${ day }`;
	} );

	const calls = [];
	const mockFetch = jest.fn( ( url, options = {} ) => {
		const method = options.method || 'GET';
		const body = options.body ? JSON.parse( options.body ) : null;
		calls.push( { url, method, headers: options.headers || {}, body } );

		if ( url.endsWith( '/services' ) ) {
			if ( unavailable ) {
				return jsonResponse(
					{
						code: 'booking_unavailable',
						message:
							'Online appointment booking is currently unavailable.',
					},
					503
				);
			}
			return jsonResponse( {
				formToken: 'tok-fresh-1',
				siteTimezone: 'Asia/Tehran',
				terms: {
					fa: 'قوانین رزرو نوبت',
					ar: 'شروط الحجز',
					en: 'Clinic plain-text booking terms.',
				},
				services: [
					{
						serviceId: SVC_1,
						names: {
							fa: 'ویزیت پوست',
							ar: 'استشارة الجلدية',
							en: 'Dermatology Visit',
						},
						genderRule: 'any',
						minAge: 18,
						maxAge: 70,
						extras: [
							{
								key: 'extra_notes',
								type: 'text',
								labels: {
									fa: 'توضیحات',
									ar: 'ملاحظات',
									en: 'Patient Notes',
								},
								required: false,
							},
						],
					},
				],
			} );
		}

		if ( url.endsWith( `/services/${ SVC_1 }/doctors` ) ) {
			return jsonResponse( {
				serviceId: SVC_1,
				doctors: [
					{
						doctorId: DOC_1,
						names: {
							fa: 'دکتر سارا',
							ar: 'د. سارة',
							en: 'Dr. Sara',
						},
					},
				],
			} );
		}

		if ( url.includes( `/doctors/${ DOC_1 }/slots` ) ) {
			return jsonResponse( {
				doctorId: DOC_1,
				revision: 1,
				schedulingRevision: 1,
				siteTimezone: 'Asia/Tehran',
				durationMinutes: 30,
				horizonDates,
				slots: [
					{
						slotId: SLOT_1,
						localDate: '2030-05-01',
						localStartTime: '10:00',
						siteTimezone: 'Asia/Tehran',
						startsAt: '2030-05-01T06:30:00Z',
						endsAt: '2030-05-01T07:00:00Z',
						status: 'selectable',
						selectable: true,
					},
					{
						slotId: null,
						localDate: '2030-05-01',
						localStartTime: '10:30',
						siteTimezone: 'Asia/Tehran',
						startsAt: '2030-05-01T07:00:00Z',
						endsAt: '2030-05-01T07:30:00Z',
						status: 'disabled',
						selectable: false,
					},
					{
						slotId: SLOT_2,
						localDate: '2030-05-02',
						localStartTime: '11:00',
						siteTimezone: 'Asia/Tehran',
						startsAt: '2030-05-02T07:30:00Z',
						endsAt: '2030-05-02T08:00:00Z',
						status: 'selectable',
						selectable: true,
					},
				],
			} );
		}

		if ( url.endsWith( '/holds' ) && method === 'POST' ) {
			const reused = body && Boolean( body.holdId );
			return jsonResponse(
				{
					slotId: body.slotId,
					holdId: body.holdId || 'hold-opaque-1',
					issuedAt: new Date( Date.now() - 1000 ).toISOString(),
					expiresAt: futureExpiry,
					displayExpiresAtLocal: '10:10',
					siteTimezone: 'Asia/Tehran',
					outcome: reused ? 'reused' : 'acquired',
					reused,
					replaced: false,
				},
				reused ? 200 : 201
			);
		}

		if ( url.endsWith( '/holds' ) && method === 'DELETE' ) {
			return jsonResponse( {
				released: true,
				slotId: body.slotId,
				reason: body.reason,
			} );
		}

		if ( url.endsWith( '/captcha' ) && method === 'POST' ) {
			return jsonResponse(
				{
					challengeId: 'cap-1',
					locale: body.locale,
					direction: body.locale === 'en' ? 'ltr' : 'rtl',
					prompt: '۱۲ + ۵ = ؟',
					expiresAt: futureExpiry,
				},
				201
			);
		}

		if ( url.endsWith( '/bookings' ) && method === 'POST' ) {
			if ( bookingError ) {
				return jsonResponse( bookingError.body, bookingError.status );
			}
			return jsonResponse( {
				submission: bookingOutcome,
				message: 'Appointment booked.',
			} );
		}

		return jsonResponse( { code: 'not_found' }, 404 );
	} );

	return { mockFetch, calls, futureExpiry };
};

describe( 'Public Guided Booking UI (IMP-037)', () => {
	let container;
	let root;

	beforeEach( () => {
		window.sessionStorage.clear();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( async () => {
		jest.useRealTimers();
		await act( async () => {
			root.unmount();
		} );
		container.remove();
		delete window.fetch;
	} );

	const mountApp = async ( props = {} ) => {
		await act( async () => {
			root.render( createElement( BookingApp, props ) );
		} );
		await flushPromises();
	};

	test( 'AC-012: disabled integration shows unavailable notice and creates no hold controls', async () => {
		const { mockFetch, calls } = createMockServer( { unavailable: true } );
		window.fetch = mockFetch;

		await mountApp( { initialLocale: 'en' } );

		const wrapper = container.querySelector( '.mc-public-booking-root' );
		expect( wrapper.getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.UNAVAILABLE
		);
		expect( container.textContent ).toContain(
			'Online appointment booking is currently unavailable.'
		);
		expect( container.querySelector( '.mc-public-cards' ) ).toBeNull();
		expect( calls.some( ( c ) => c.url.includes( '/holds' ) ) ).toBe(
			false
		);
	} );

	test( 'AC-002 / FR-004..013: guided flow enforces disabled slots without reasons, validates eligibility, and confirms booked', async () => {
		const { mockFetch, calls } = createMockServer();
		window.fetch = mockFetch;

		await mountApp( {
			initialLocale: 'en',
			storageKey: 'test_hold_key_flow',
		} );

		// Service selection -> pick service.
		const serviceBtn = container.querySelector( '.mc-public-card-btn' );
		expect( serviceBtn.textContent ).toContain( 'Dermatology Visit' );
		await clickElement( serviceBtn );

		// Doctor selection -> pick doctor.
		const doctorBtn = container.querySelector( '.mc-public-card-btn' );
		expect( doctorBtn.textContent ).toContain( 'Dr. Sara' );
		await clickElement( doctorBtn );

		// Slot grid -> selectable + disabled rendered cleanly without reason text or CRM claims.
		const slotButtons = Array.from(
			container.querySelectorAll( '.mc-public-slot' )
		);
		expect( slotButtons ).toHaveLength( 2 );
		expect( slotButtons[ 0 ].disabled ).toBe( false );
		expect( slotButtons[ 0 ].textContent ).toBe( '10:00' );
		expect( slotButtons[ 1 ].disabled ).toBe( true );
		expect( slotButtons[ 1 ].textContent ).toBe( '10:30' );
		expect( container.textContent.toLowerCase() ).not.toContain( 'held' );
		expect( container.textContent.toLowerCase() ).not.toContain( 'didar' );
		expect( container.textContent.toLowerCase() ).not.toContain( 'crm' );

		// Select slot -> server creates hold -> details step with live countdown.
		await clickElement( slotButtons[ 0 ] );
		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.DETAILS );
		expect(
			container.querySelector( '[data-testid="mc-hold-countdown"]' )
				.textContent
		).toMatch( /\d{2}:\d{2}/ );

		// Submit invalid age -> stays on details, shows accessible error summary.
		await changeInputValue(
			container.querySelector( '[id$="-field-first-name"]' ),
			'Sara'
		);
		await changeInputValue(
			container.querySelector( '[id$="-field-last-name"]' ),
			'Ahmadi'
		);
		await changeInputValue(
			container.querySelector( '[id$="-field-mobile"]' ),
			'+989121234567'
		);
		await changeInputValue(
			container.querySelector( '[id$="-field-age"]' ),
			'12'
		);
		await changeInputValue(
			container.querySelector( '[id$="-field-gender"]' ),
			'female'
		);
		await submitForm( container );
		expect(
			container.querySelector( '.mc-public-error-summary' ).textContent
		).toContain( 'Age does not meet service eligibility.' );

		// Fix age -> advance to terms & CAPTCHA.
		await changeInputValue(
			container.querySelector( '[id$="-field-age"]' ),
			'30'
		);
		await submitForm( container );
		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.TERMS_CAPTCHA );
		expect( container.textContent ).toContain(
			'Clinic plain-text booking terms.'
		);

		await toggleCheckbox(
			container.querySelector( 'input[type="checkbox"]' ),
			true
		);
		await changeInputValue(
			container.querySelector( '[id$="-captcha-answer"]' ),
			'17'
		);
		await submitForm( container );

		// Summary -> verify service, doctor, time, and submit booking.
		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.SUMMARY );
		expect( container.textContent ).toContain( 'Dermatology Visit' );
		expect( container.textContent ).toContain( 'Dr. Sara' );
		expect( container.textContent ).toContain( '10:00' );

		const confirmBtn = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( btn ) => btn.textContent === 'Confirm booking' );
		await clickElement( confirmBtn );

		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.BOOKED );
		expect( container.textContent ).toContain( 'Appointment booked' );

		// Verify X-MC-Form-Token attached to mutations.
		const holdCall = calls.find(
			( c ) => c.url.endsWith( '/holds' ) && c.method === 'POST'
		);
		expect( holdCall.headers[ 'X-MC-Form-Token' ] ).toBe( 'tok-fresh-1' );
	} );

	test( 'Page refresh restores active hold via reuse without extending expiry, and cancel releases hold', async () => {
		const { mockFetch, calls, futureExpiry } = createMockServer();
		window.fetch = mockFetch;

		const storageKey = 'test_refresh_key';
		window.sessionStorage.setItem(
			storageKey,
			JSON.stringify( {
				serviceId: SVC_1,
				doctorId: DOC_1,
				slotId: SLOT_1,
				holdId: 'hold-existing-refresh',
				issuedAt: new Date( Date.now() - 60000 ).toISOString(),
				expiresAt: futureExpiry,
				localDate: '2030-05-01',
				localStartTime: '10:00',
				siteTimezone: 'Asia/Tehran',
			} )
		);

		await mountApp( { initialLocale: 'en', storageKey } );

		// Resumed directly at details without overwriting expiresAt.
		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.DETAILS );

		const reuseCall = calls.find(
			( c ) => c.url.endsWith( '/holds' ) && c.method === 'POST'
		);
		expect( reuseCall.body.holdId ).toBe( 'hold-existing-refresh' );

		// Cancel booking releases hold cleanly on server and clears sessionStorage.
		const cancelBtn = Array.from(
			container.querySelectorAll( 'button' )
		).find( ( btn ) => btn.textContent === 'Cancel booking' );
		await clickElement( cancelBtn );

		const deleteCall = calls.find(
			( c ) => c.url.endsWith( '/holds' ) && c.method === 'DELETE'
		);
		expect( deleteCall.body ).toEqual( {
			slotId: SLOT_1,
			holdId: 'hold-existing-refresh',
			reason: 'cancel',
		} );
		expect( window.sessionStorage.getItem( storageKey ) ).toBeNull();
		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.SERVICE_SELECTION );
	} );

	test( 'Hold expiry invalidates held state and returns visitor cleanly to slot_selection', async () => {
		jest.useFakeTimers();
		jest.setSystemTime( new Date( '2030-05-01T06:00:00Z' ) );

		const { mockFetch } = createMockServer();
		window.fetch = mockFetch;

		await mountApp( {
			initialLocale: 'en',
			storageKey: 'test_expiry_key',
		} );

		await clickElement( container.querySelector( '.mc-public-card-btn' ) );
		await clickElement( container.querySelector( '.mc-public-card-btn' ) );
		await clickElement(
			container.querySelector( '.mc-public-slot-selectable' )
		);
		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.DETAILS );

		// Advance clock past the 10-minute server expiry.
		await act( async () => {
			jest.advanceTimersByTime( 10 * 60 * 1000 + 2000 );
		} );
		await flushPromises();

		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.SLOT_SELECTION );
		expect( container.textContent ).toContain(
			'Your 10-minute hold expired.'
		);
	} );

	test( 'AC-008 / FR-024: supports Persian RTL/Jalali/Saturday-first, Arabic RTL/Gregorian/Monday-first, and English LTR', async () => {
		const { mockFetch } = createMockServer();
		window.fetch = mockFetch;

		await mountApp( {
			initialLocale: 'fa',
			storageKey: 'test_locale_key',
		} );
		const wrapper = container.querySelector( '.mc-public-booking-root' );
		expect( wrapper.getAttribute( 'dir' ) ).toBe( 'rtl' );

		await clickElement( container.querySelector( '.mc-public-card-btn' ) );
		await clickElement( container.querySelector( '.mc-public-card-btn' ) );

		// Persian Saturday-first header and Persian 24-hour digits.
		const faHeaders = Array.from(
			container.querySelectorAll( '.mc-public-calendar-table th' )
		).map( ( th ) => th.textContent );
		expect( faHeaders[ 0 ] ).toBe( 'شنبه' );
		expect(
			container.querySelector( '.mc-public-slot-selectable' ).textContent
		).toBe( '۱۰:۰۰' );

		// Mount Arabic (RTL Gregorian Monday-first) — locale is authoritative from shortcode prop.
		await mountApp( {
			initialLocale: 'ar',
			storageKey: 'test_locale_key_ar',
		} );
		const arWrapper = container.querySelector( '.mc-public-booking-root' );
		expect( arWrapper.getAttribute( 'dir' ) ).toBe( 'rtl' );
		expect(
			container.querySelector( '#mc-public-locale-select' )
		).toBeNull();
		await clickElement( container.querySelector( '.mc-public-card-btn' ) );
		await clickElement( container.querySelector( '.mc-public-card-btn' ) );
		const arHeaders = Array.from(
			container.querySelectorAll( '.mc-public-calendar-table th' )
		).map( ( th ) => th.textContent );
		expect( arHeaders[ 0 ] ).toBe( 'الاثنين' );

		// Mount English (LTR Gregorian Monday-first and ASCII 24h times).
		await mountApp( {
			initialLocale: 'en',
			storageKey: 'test_locale_key_en',
		} );
		const enWrapper = container.querySelector( '.mc-public-booking-root' );
		expect( enWrapper.getAttribute( 'dir' ) ).toBe( 'ltr' );
		await clickElement( container.querySelector( '.mc-public-card-btn' ) );
		await clickElement( container.querySelector( '.mc-public-card-btn' ) );
		const enHeaders = Array.from(
			container.querySelectorAll( '.mc-public-calendar-table th' )
		).map( ( th ) => th.textContent );
		expect( enHeaders ).toEqual( [
			'Mon',
			'Tue',
			'Wed',
			'Thu',
			'Fri',
			'Sat',
			'Sun',
		] );
		expect(
			container.querySelector( '.mc-public-slot-selectable' ).textContent
		).toBe( '10:00' );
	} );

	test( 'booked_needs_review, slot_lost, and retry outcomes render safely', async () => {
		const runSubmitWithServer = async ( serverConfig, key ) => {
			const { mockFetch } = createMockServer( serverConfig );
			window.fetch = mockFetch;
			await mountApp( { initialLocale: 'en', storageKey: key } );
			await clickElement(
				container.querySelector( '.mc-public-card-btn' )
			);
			await clickElement(
				container.querySelector( '.mc-public-card-btn' )
			);
			await clickElement(
				container.querySelector( '.mc-public-slot-selectable' )
			);
			await changeInputValue(
				container.querySelector( '[id$="-field-first-name"]' ),
				'Sara'
			);
			await changeInputValue(
				container.querySelector( '[id$="-field-last-name"]' ),
				'Ahmadi'
			);
			await changeInputValue(
				container.querySelector( '[id$="-field-mobile"]' ),
				'+989121234567'
			);
			await changeInputValue(
				container.querySelector( '[id$="-field-age"]' ),
				'30'
			);
			await changeInputValue(
				container.querySelector( '[id$="-field-gender"]' ),
				'female'
			);
			await submitForm( container );
			await toggleCheckbox(
				container.querySelector( 'input[type="checkbox"]' ),
				true
			);
			await changeInputValue(
				container.querySelector( '[id$="-captcha-answer"]' ),
				'17'
			);
			await submitForm( container );

			const confirmBtn = Array.from(
				container.querySelectorAll( 'button' )
			).find( ( btn ) => btn.textContent === 'Confirm booking' );
			await clickElement( confirmBtn );

			return container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' );
		};

		expect(
			await runSubmitWithServer(
				{ bookingOutcome: 'booked_needs_review' },
				'k_review'
			)
		).toBe( STEP_STATES.BOOKED_NEEDS_REVIEW );
		expect( container.textContent ).toContain( 'Appointment booked' );

		expect(
			await runSubmitWithServer(
				{
					bookingError: {
						status: 409,
						body: {
							code: 'slot_unavailable',
							message: 'Slot no longer available.',
						},
					},
				},
				'k_lost'
			)
		).toBe( STEP_STATES.SLOT_LOST );

		expect(
			await runSubmitWithServer(
				{
					bookingError: {
						status: 503,
						body: {
							code: 'didar_unavailable',
							message: 'CRM temporarily unavailable.',
						},
					},
				},
				'k_retry'
			)
		).toBe( STEP_STATES.RETRY );
		expect( container.textContent ).toContain(
			'Booking was not confirmed'
		);
	} );

	test( 'renders circular thumbnail before service and doctor names with gray circle placeholder fallback', async () => {
		const SVC_2 = '11111111-1111-4111-8111-222222222222';
		const DOC_2 = '22222222-2222-4222-8222-222222222222';
		window.fetch = jest.fn( ( url ) => {
			if ( url.endsWith( '/services' ) ) {
				return jsonResponse( {
					formToken: 'tok-thumb',
					siteTimezone: 'Asia/Tehran',
					terms: { fa: 'قوانین', ar: 'شروط', en: 'Terms' },
					services: [
						{
							serviceId: SVC_1,
							names: {
								fa: 'پوست',
								ar: 'الجلدية',
								en: 'Dermatology',
							},
							thumbnailUrl:
								'https://clinic.test/wp-content/uploads/derm-150x150.jpg',
							genderRule: 'any',
							minAge: null,
							maxAge: null,
							extras: [],
						},
						{
							serviceId: SVC_2,
							names: {
								fa: 'قلب',
								ar: 'القلب',
								en: 'Cardiology',
							},
							thumbnailUrl: null,
							genderRule: 'any',
							minAge: null,
							maxAge: null,
							extras: [],
						},
					],
				} );
			}
			if ( url.includes( '/doctors' ) ) {
				return jsonResponse( {
					doctors: [
						{
							doctorId: DOC_1,
							names: {
								fa: 'دکتر الف',
								ar: 'د. أ',
								en: 'Dr. Alpha',
							},
							thumbnailUrl:
								'https://clinic.test/wp-content/uploads/doc-150x150.jpg',
						},
						{
							doctorId: DOC_2,
							names: {
								fa: 'دکتر ب',
								ar: 'د. ب',
								en: 'Dr. Beta',
							},
							thumbnailUrl: null,
						},
					],
				} );
			}
			return jsonResponse( {} );
		} );

		await act( async () => {
			root.render(
				createElement( BookingApp, {
					restRoot: 'https://clinic.test/wp-json/mahan-clinic/v1',
					initialLocale: 'en',
					storageKey: 'mc_thumb_test',
				} )
			);
		} );
		await flushPromises();

		const serviceButtons = container.querySelectorAll(
			'.mc-public-card-btn'
		);
		expect( serviceButtons ).toHaveLength( 2 );

		const dermThumb = serviceButtons[ 0 ].querySelector(
			'img.mc-public-card-thumb'
		);
		const dermTitle = serviceButtons[ 0 ].querySelector(
			'.mc-public-card-title'
		);
		expect( dermThumb ).not.toBeNull();
		expect( dermThumb.getAttribute( 'src' ) ).toBe(
			'https://clinic.test/wp-content/uploads/derm-150x150.jpg'
		);
		// Thumbnail precedes title in DOM/logical order.
		expect( dermThumb.nextElementSibling ).toBe( dermTitle );

		expect(
			serviceButtons[ 1 ].querySelector(
				'span.mc-public-card-thumb-placeholder'
			)
		).not.toBeNull();

		// Trigger image error fallback -> swaps to gray circle placeholder.
		await act( async () => {
			dermThumb.dispatchEvent( new Event( 'error' ) );
		} );
		expect(
			serviceButtons[ 0 ].querySelector(
				'span.mc-public-card-thumb-placeholder'
			)
		).not.toBeNull();

		// Navigate to doctors step and verify circular thumbnail vs placeholder.
		await clickElement( serviceButtons[ 1 ] );
		const doctorButtons = container.querySelectorAll(
			'.mc-public-card-btn'
		);
		expect(
			doctorButtons[ 0 ].querySelector( 'img.mc-public-card-thumb' )
		).not.toBeNull();
		expect(
			doctorButtons[ 1 ].querySelector(
				'span.mc-public-card-thumb-placeholder'
			)
		).not.toBeNull();
	} );
} );
