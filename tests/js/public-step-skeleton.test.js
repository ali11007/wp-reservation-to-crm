// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createElement, createRoot } from '@wordpress/element';

jest.mock( '../../assets/src/public/plus.svg', () => 'plus.svg' );
jest.mock( '../../assets/src/public/continue.svg', () => 'continue.svg' );
jest.mock( '../../assets/src/public/back.svg', () => 'back.svg' );
jest.mock(
	'../../assets/src/public/privacy-lock.svg',
	() => 'privacy-lock.svg'
);
jest.mock( '../../assets/src/public/check.svg', () => 'check.svg' );

import { BookingApp, STEP_STATES } from '../../assets/src/public';

global.IS_REACT_ACT_ENVIRONMENT = true;

const SVC_1 = '11111111-1111-4111-8111-111111111111';
const DOC_1 = '22222222-2222-4222-8222-111111111111';
const SLOT_1 = '33333333-3333-4333-8333-111111111111';

const createDeferred = () => {
	let resolve;
	let reject;
	const promise = new Promise( ( res, rej ) => {
		resolve = res;
		reject = rej;
	} );
	return { promise, resolve, reject };
};

const jsonResponse = ( body, status = 200 ) => ( {
	ok: status >= 200 && status < 300,
	status,
	json: async () => body,
} );

const flushPromises = async () => {
	await act( async () => {
		await Promise.resolve();
		await Promise.resolve();
		await Promise.resolve();
		await Promise.resolve();
	} );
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

const createServerFixtures = ( {
	holdTtlMs = 10 * 60 * 1000,
	servicesHandler,
	doctorsHandler,
	slotsHandler,
	holdHandler,
	captchaHandler,
} = {} ) => {
	const horizonDates = Array.from( { length: 30 }, ( _, idx ) => {
		const day = String( idx + 1 ).padStart( 2, '0' );
		return `2030-05-${ day }`;
	} );

	const defaultServices = () =>
		Promise.resolve(
			jsonResponse( {
				formToken: 'tok-skel-1',
				siteTimezone: 'Asia/Tehran',
				terms: {
					fa: 'قوانین رزرو',
					ar: 'شروط الحجز',
					en: 'Booking terms.',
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
						maxAge: 80,
						extras: [],
					},
				],
			} )
		);

	const defaultDoctors = () =>
		Promise.resolve(
			jsonResponse( {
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
			} )
		);

	const defaultSlots = () =>
		Promise.resolve(
			jsonResponse( {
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
				],
			} )
		);

	const defaultHold = ( body ) =>
		Promise.resolve(
			jsonResponse(
				{
					slotId: body.slotId,
					holdId: 'hold-skel-1',
					issuedAt: new Date( Date.now() ).toISOString(),
					expiresAt: new Date( Date.now() + holdTtlMs ).toISOString(),
					displayExpiresAtLocal: '10:10',
					siteTimezone: 'Asia/Tehran',
					outcome: 'acquired',
					reused: false,
					replaced: false,
				},
				201
			)
		);

	const defaultCaptcha = ( body ) =>
		Promise.resolve(
			jsonResponse(
				{
					challengeId: 'cap-skel-1',
					locale: body.locale,
					direction: body.locale === 'en' ? 'ltr' : 'rtl',
					prompt: '۱۲ + ۵ = ؟',
					expiresAt: new Date( Date.now() + 300000 ).toISOString(),
				},
				201
			)
		);

	return jest.fn( ( url, options = {} ) => {
		const method = options.method || 'GET';
		const body = options.body ? JSON.parse( options.body ) : null;

		if ( url.endsWith( '/services' ) ) {
			return ( servicesHandler || defaultServices )();
		}
		if ( url.endsWith( `/services/${ SVC_1 }/doctors` ) ) {
			return ( doctorsHandler || defaultDoctors )();
		}
		if ( url.includes( `/doctors/${ DOC_1 }/slots` ) ) {
			return ( slotsHandler || defaultSlots )();
		}
		if ( url.endsWith( '/holds' ) && method === 'POST' ) {
			return ( holdHandler || defaultHold )( body );
		}
		if ( url.endsWith( '/holds' ) && method === 'DELETE' ) {
			return Promise.resolve(
				jsonResponse( {
					released: true,
					slotId: body.slotId,
					reason: body.reason,
				} )
			);
		}
		if ( url.endsWith( '/captcha' ) && method === 'POST' ) {
			return ( captchaHandler || defaultCaptcha )( body );
		}

		return Promise.resolve( jsonResponse( { code: 'not_found' }, 404 ) );
	} );
};

describe( 'Public booking step-matched skeleton loading', () => {
	let container;
	let root;

	beforeEach( () => {
		jest.useFakeTimers();
		window.sessionStorage.clear();
		container = document.createElement( 'div' );
		document.body.appendChild( container );
		root = createRoot( container );
	} );

	afterEach( async () => {
		await act( async () => {
			root.unmount();
		} );
		container.remove();
		delete window.fetch;
		jest.useRealTimers();
	} );

	const mountApp = async ( props = {} ) => {
		await act( async () => {
			root.render(
				createElement( BookingApp, {
					initialLocale: 'en',
					storageKey: 'skel_test_key',
					...props,
				} )
			);
		} );
		await flushPromises();
	};

	const getRootEl = () =>
		container.querySelector( '.mc-public-booking-root' );
	const getSkeleton = () =>
		container.querySelector( '.mc-public-step-skeleton' );

	test( 'initial load shows service skeleton immediately without delay', async () => {
		const deferred = createDeferred();
		window.fetch = createServerFixtures( {
			servicesHandler: () => deferred.promise,
		} );

		await mountApp();

		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.LOADING
		);
		const initial = container.querySelector(
			'[data-skeleton-variant="service_selection"]'
		);
		expect( initial ).toBeTruthy();
		expect( initial.getAttribute( 'role' ) ).toBe( 'status' );
		expect( initial.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( initial.textContent ).toContain(
			'Loading appointment booking...'
		);

		await act( async () => {
			deferred.resolve(
				jsonResponse( {
					formToken: 'tok',
					siteTimezone: 'Asia/Tehran',
					terms: { fa: '', ar: '', en: '' },
					services: [],
				} )
			);
		} );
		await flushPromises();

		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.SERVICE_SELECTION
		);
		expect( container.querySelector( '.mc-booking-loading' ) ).toBeNull();
	} );

	test( 'fast transition (<150ms) disables buttons immediately without flashing skeleton', async () => {
		const deferredDoctors = createDeferred();
		window.fetch = createServerFixtures( {
			doctorsHandler: () => deferredDoctors.promise,
		} );

		await mountApp();

		const serviceBtn = container.querySelector( '.mc-public-card-btn' );
		await act( async () => {
			serviceBtn.click();
		} );

		expect( serviceBtn.disabled ).toBe( true );
		expect( getSkeleton() ).toBeNull();

		await act( async () => {
			jest.advanceTimersByTime( 100 );
		} );
		expect( getSkeleton() ).toBeNull();

		await act( async () => {
			deferredDoctors.resolve(
				jsonResponse( {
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
				} )
			);
		} );
		await flushPromises();

		expect( getSkeleton() ).toBeNull();
		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.DOCTOR_SELECTION
		);
		// Pre-existing React warning from footerActions() missing key prop (intentionally left untouched).
		expect( console ).toHaveErrored();
		// eslint-disable-next-line no-console
		expect( console.error.mock.calls[ 0 ][ 0 ] ).toContain(
			'unique "key" prop'
		);
	} );

	test( 'slow transitions (>=150ms) show step-matched skeletons while preserving data-step-state', async () => {
		const deferredDoctors = createDeferred();
		const deferredSlots = createDeferred();
		const deferredHold = createDeferred();
		const deferredCaptcha = createDeferred();
		const deferredRefreshCaptcha = createDeferred();
		let captchaCall = 0;

		window.fetch = createServerFixtures( {
			doctorsHandler: () => deferredDoctors.promise,
			slotsHandler: () => deferredSlots.promise,
			holdHandler: () => deferredHold.promise,
			captchaHandler: () => {
				captchaCall += 1;
				return captchaCall === 1
					? deferredCaptcha.promise
					: deferredRefreshCaptcha.promise;
			},
		} );

		await mountApp();

		// 1. Service -> Doctor skeleton
		await act( async () => {
			container.querySelector( '.mc-public-card-btn' ).click();
		} );
		await act( async () => {
			jest.advanceTimersByTime( 150 );
		} );

		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.SERVICE_SELECTION
		);
		expect( getSkeleton().getAttribute( 'data-skeleton-variant' ) ).toBe(
			STEP_STATES.DOCTOR_SELECTION
		);
		expect( getSkeleton().textContent ).toContain(
			'Loading available doctors...'
		);
		expect(
			getSkeleton().querySelectorAll(
				'.mc-public-skeleton-card.is-compact'
			)
		).toHaveLength( 3 );

		await act( async () => {
			deferredDoctors.resolve(
				jsonResponse( {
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
				} )
			);
		} );
		await flushPromises();

		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.DOCTOR_SELECTION
		);
		expect( getSkeleton() ).toBeNull();

		// 2. Doctor -> Slots skeleton
		await act( async () => {
			container.querySelector( '.mc-public-card-btn' ).click();
		} );
		await act( async () => {
			jest.advanceTimersByTime( 150 );
		} );

		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.DOCTOR_SELECTION
		);
		expect( getSkeleton().getAttribute( 'data-skeleton-variant' ) ).toBe(
			STEP_STATES.SLOT_SELECTION
		);
		expect( getSkeleton().textContent ).toContain(
			'Loading available times...'
		);
		expect(
			getSkeleton().querySelectorAll( '.mc-public-skeleton-day' )
		).toHaveLength( 35 );

		await act( async () => {
			deferredSlots.resolve(
				jsonResponse( {
					doctorId: DOC_1,
					revision: 1,
					schedulingRevision: 1,
					siteTimezone: 'Asia/Tehran',
					durationMinutes: 30,
					horizonDates: [ '2030-05-01' ],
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
					],
				} )
			);
		} );
		await flushPromises();

		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.SLOT_SELECTION
		);

		// 3. Slot -> Details skeleton (with hold banner placeholder)
		await act( async () => {
			container.querySelector( '.mc-public-slot-selectable' ).click();
		} );
		await act( async () => {
			jest.advanceTimersByTime( 150 );
		} );

		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.SLOT_SELECTION
		);
		expect( getSkeleton().getAttribute( 'data-skeleton-variant' ) ).toBe(
			STEP_STATES.DETAILS
		);
		expect( getSkeleton().textContent ).toContain(
			'Reserving selected slot...'
		);
		expect(
			getSkeleton().querySelector( '.mc-public-skeleton-hold-banner' )
		).toBeTruthy();

		await act( async () => {
			deferredHold.resolve(
				jsonResponse(
					{
						slotId: SLOT_1,
						holdId: 'hold-1',
						issuedAt: new Date( Date.now() ).toISOString(),
						expiresAt: new Date(
							Date.now() + 10 * 60 * 1000
						).toISOString(),
						displayExpiresAtLocal: '10:10',
						siteTimezone: 'Asia/Tehran',
						outcome: 'acquired',
						reused: false,
						replaced: false,
					},
					201
				)
			);
		} );
		await flushPromises();

		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.DETAILS
		);

		// 4. Details -> Terms & CAPTCHA skeleton (real hold banner stays visible)
		await changeInputValue(
			container.querySelector( 'input[autocomplete="given-name"]' ),
			'Sara'
		);
		await changeInputValue(
			container.querySelector( 'input[autocomplete="family-name"]' ),
			'Ahmadi'
		);
		await changeInputValue(
			container.querySelector( 'input[autocomplete="tel"]' ),
			'+989121234567'
		);
		await changeInputValue(
			container.querySelector( 'input[inputmode="numeric"]' ),
			'30'
		);
		await changeInputValue( container.querySelector( 'select' ), 'female' );

		await act( async () => {
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				);
		} );
		await act( async () => {
			jest.advanceTimersByTime( 150 );
		} );

		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.DETAILS
		);
		expect( getSkeleton().getAttribute( 'data-skeleton-variant' ) ).toBe(
			STEP_STATES.TERMS_CAPTCHA
		);
		expect( getSkeleton().textContent ).toContain(
			'Preparing verification step...'
		);
		expect(
			container.querySelector( '[data-testid="mc-hold-countdown"]' )
		).toBeTruthy();

		await act( async () => {
			deferredCaptcha.resolve(
				jsonResponse(
					{
						challengeId: 'cap-1',
						locale: 'en',
						direction: 'ltr',
						prompt: '3 + 4 = ?',
						expiresAt: new Date(
							Date.now() + 300000
						).toISOString(),
					},
					201
				)
			);
		} );
		await flushPromises();

		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.TERMS_CAPTCHA
		);

		// 5. Manual CAPTCHA refresh skeletonizes prompt inline without hiding checkbox
		await act( async () => {
			container.querySelector( '.mc-public-captcha-refresh' ).click();
		} );
		await act( async () => {
			jest.advanceTimersByTime( 150 );
		} );

		expect(
			container.querySelector( '.mc-public-skeleton-captcha-prompt' )
		).toBeTruthy();
		expect(
			container.querySelector( 'input[type="checkbox"]' )
		).toBeTruthy();
		expect( getSkeleton() ).toBeNull();

		await act( async () => {
			deferredRefreshCaptcha.resolve(
				jsonResponse(
					{
						challengeId: 'cap-2',
						locale: 'en',
						direction: 'ltr',
						prompt: '6 + 2 = ?',
						expiresAt: new Date(
							Date.now() + 300000
						).toISOString(),
					},
					201
				)
			);
		} );
		await flushPromises();

		expect(
			container.querySelector( '.mc-public-skeleton-captcha-prompt' )
		).toBeNull();
		expect( container.textContent ).toContain( '6 + 2 = ?' );

		// 6. Sync client validation & transition terms_captcha -> summary never show a skeleton
		await act( async () => {
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				);
		} );
		await act( async () => {
			jest.advanceTimersByTime( 300 );
		} );
		expect( getSkeleton() ).toBeNull();
		expect(
			container.querySelector( '.mc-public-error-summary' )
		).toBeTruthy();

		const checkbox = container.querySelector( 'input[type="checkbox"]' );
		await act( async () => {
			const desc = Object.getOwnPropertyDescriptor(
				window.HTMLInputElement.prototype,
				'checked'
			);
			desc.set.call( checkbox, true );
			checkbox.dispatchEvent( new Event( 'click', { bubbles: true } ) );
			checkbox.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );
		const captchaInput = container.querySelector(
			'input[inputmode="numeric"]'
		);
		await changeInputValue( captchaInput, 'abc' );
		await act( async () => {
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				);
		} );
		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.TERMS_CAPTCHA
		);
		expect(
			container.querySelector( '.mc-public-error-summary' ).textContent
		).toContain( 'CAPTCHA answer must be a whole number.' );

		await changeInputValue( captchaInput, '۸' );
		expect( captchaInput.value ).toBe( '۸' );
		await act( async () => {
			container
				.querySelector( 'form' )
				.dispatchEvent(
					new Event( 'submit', { bubbles: true, cancelable: true } )
				);
		} );
		await act( async () => {
			jest.advanceTimersByTime( 300 );
		} );
		expect( getSkeleton() ).toBeNull();
		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.SUMMARY
		);
	} );

	test( '409 hold conflict clears details skeleton and restores slot grid with alert', async () => {
		const deferredHold = createDeferred();
		window.fetch = createServerFixtures( {
			holdHandler: () => deferredHold.promise,
		} );

		await mountApp();

		await act( async () => {
			container.querySelector( '.mc-public-card-btn' ).click();
		} );
		await flushPromises();

		await act( async () => {
			container.querySelector( '.mc-public-card-btn' ).click();
		} );
		await flushPromises();

		await act( async () => {
			container.querySelector( '.mc-public-slot-selectable' ).click();
		} );
		await act( async () => {
			jest.advanceTimersByTime( 150 );
		} );
		expect( getSkeleton().getAttribute( 'data-skeleton-variant' ) ).toBe(
			STEP_STATES.DETAILS
		);

		await act( async () => {
			deferredHold.resolve(
				jsonResponse(
					{
						code: 'slot_unavailable',
						message: 'That slot was just taken.',
					},
					409
				)
			);
		} );
		await flushPromises();

		expect( getSkeleton() ).toBeNull();
		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.SLOT_SELECTION
		);
		expect(
			container.querySelector( '.mc-public-error-summary' ).textContent
		).toContain( 'That slot was just taken.' );
		expect(
			container.querySelector( '.mc-public-slot-selectable' )
		).toBeTruthy();
	} );

	test( 'hold expiry shows slot skeleton immediately (0ms) while preserving expiry banner', async () => {
		jest.setSystemTime( new Date( '2030-05-01T06:00:00Z' ) );
		let slotCall = 0;
		const deferredRefetch = createDeferred();

		window.fetch = createServerFixtures( {
			slotsHandler: () => {
				slotCall += 1;
				if ( slotCall === 1 ) {
					return Promise.resolve(
						jsonResponse( {
							doctorId: DOC_1,
							revision: 1,
							schedulingRevision: 1,
							siteTimezone: 'Asia/Tehran',
							durationMinutes: 30,
							horizonDates: [ '2030-05-01' ],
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
							],
						} )
					);
				}
				return deferredRefetch.promise;
			},
		} );

		await mountApp();
		await act( async () => {
			container.querySelector( '.mc-public-card-btn' ).click();
		} );
		await flushPromises();
		await act( async () => {
			container.querySelector( '.mc-public-card-btn' ).click();
		} );
		await flushPromises();
		await act( async () => {
			container.querySelector( '.mc-public-slot-selectable' ).click();
		} );
		await flushPromises();

		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.DETAILS
		);

		// Expire the 10-minute hold.
		await act( async () => {
			jest.advanceTimersByTime( 10 * 60 * 1000 + 1000 );
		} );

		// Immediate (no extra 150ms wait) slot skeleton + preserved expiry alert.
		expect( getRootEl().getAttribute( 'data-step-state' ) ).toBe(
			STEP_STATES.SLOT_SELECTION
		);
		expect( getSkeleton() ).toBeTruthy();
		expect( getSkeleton().getAttribute( 'data-skeleton-variant' ) ).toBe(
			STEP_STATES.SLOT_SELECTION
		);
		expect(
			container.querySelector( '.mc-public-error-summary' ).textContent
		).toContain( 'Your 10-minute hold expired.' );

		await act( async () => {
			deferredRefetch.resolve(
				jsonResponse( {
					doctorId: DOC_1,
					revision: 2,
					schedulingRevision: 1,
					siteTimezone: 'Asia/Tehran',
					durationMinutes: 30,
					horizonDates: [ '2030-05-01' ],
					slots: [],
				} )
			);
		} );
		await flushPromises();

		expect( getSkeleton() ).toBeNull();
	} );

	test( 'renders localized Persian RTL skeleton status text', async () => {
		const deferredDoctors = createDeferred();
		window.fetch = createServerFixtures( {
			doctorsHandler: () => deferredDoctors.promise,
		} );

		await mountApp( { initialLocale: 'fa', storageKey: 'skel_fa_key' } );
		expect( getRootEl().getAttribute( 'dir' ) ).toBe( 'rtl' );

		await act( async () => {
			container.querySelector( '.mc-public-card-btn' ).click();
		} );
		await act( async () => {
			jest.advanceTimersByTime( 150 );
		} );

		expect( getSkeleton().textContent ).toContain(
			'در حال بارگذاری لیست پزشکان...'
		);

		await act( async () => {
			deferredDoctors.resolve(
				jsonResponse( { serviceId: SVC_1, doctors: [] } )
			);
		} );
		await flushPromises();
	} );
} );
