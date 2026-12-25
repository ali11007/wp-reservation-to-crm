// eslint-disable-next-line import/no-extraneous-dependencies
import { act } from 'react';
import { createElement, createRoot } from '@wordpress/element';
import { BookingApp, STEP_STATES } from '../../assets/src/public';

global.IS_REACT_ACT_ENVIRONMENT = true;

const SVC_1 = '11111111-1111-4111-8111-111111111111';
const DOC_1 = '22222222-2222-4222-8222-111111111111';
const SLOT_1 = '33333333-3333-4333-8333-111111111111';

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

const createControlledBookingServer = ( {
	holdTtlMs = 10 * 60 * 1000,
} = {} ) => {
	const calls = [];
	let bookingResponder = () =>
		jsonResponse( {
			submission: 'booked',
			message: 'Appointment booked.',
		} );
	let slotFetchCount = 0;

	const horizonDates = Array.from( { length: 30 }, ( _, idx ) => {
		const day = String( idx + 1 ).padStart( 2, '0' );
		return `2030-05-${ day }`;
	} );

	const mockFetch = jest.fn( ( url, options = {} ) => {
		const method = options.method || 'GET';
		const body = options.body ? JSON.parse( options.body ) : null;
		calls.push( { url, method, body } );

		if ( url.endsWith( '/services' ) ) {
			return jsonResponse( {
				formToken: 'tok-submit-test',
				siteTimezone: 'Asia/Tehran',
				terms: {
					fa: 'قوانین',
					ar: 'الشروط',
					en: 'Booking terms apply.',
				},
				services: [
					{
						serviceId: SVC_1,
						names: {
							fa: 'ویزیت',
							ar: 'استشارة',
							en: 'Clinic Visit',
						},
						genderRule: 'any',
						minAge: 18,
						maxAge: 80,
						extras: [],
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
			slotFetchCount += 1;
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
						selectable: slotFetchCount === 1,
					},
				],
			} );
		}

		if ( url.endsWith( '/holds' ) && method === 'POST' ) {
			return jsonResponse(
				{
					slotId: SLOT_1,
					holdId: 'hold-active-1',
					issuedAt: new Date( Date.now() ).toISOString(),
					expiresAt: new Date( Date.now() + holdTtlMs ).toISOString(),
					displayExpiresAtLocal: '10:10',
					siteTimezone: 'Asia/Tehran',
					outcome: 'acquired',
					reused: false,
					replaced: false,
				},
				201
			);
		}

		if ( url.endsWith( '/captcha' ) && method === 'POST' ) {
			return jsonResponse(
				{
					challengeId: 'cap-sub-1',
					locale: 'en',
					direction: 'ltr',
					prompt: '12 + 5 = ?',
					expiresAt: new Date( Date.now() + 300000 ).toISOString(),
				},
				201
			);
		}

		if ( url.endsWith( '/bookings' ) && method === 'POST' ) {
			return bookingResponder( body );
		}

		return jsonResponse( { code: 'not_found' }, 404 );
	} );

	return {
		mockFetch,
		calls,
		setBookingResponder: ( fn ) => {
			bookingResponder = fn;
		},
		getSlotFetchCount: () => slotFetchCount,
	};
};

describe( 'Public Submission & Recovery UX (IMP-038)', () => {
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

	const navigateToSummary = async ( storageKey ) => {
		await act( async () => {
			root.render(
				createElement( BookingApp, {
					initialLocale: 'en',
					storageKey,
				} )
			);
		} );
		await flushPromises();

		await clickElement( container.querySelector( '.mc-public-card-btn' ) );
		await clickElement( container.querySelector( '.mc-public-card-btn' ) );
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

		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.SUMMARY );
	};

	const findButton = ( label ) =>
		Array.from( container.querySelectorAll( 'button' ) ).find(
			( btn ) => btn.textContent === label
		);

	test( 'prevents duplicate in-flight POST /bookings submissions on synchronous rapid clicks', async () => {
		const server = createControlledBookingServer();
		window.fetch = server.mockFetch;

		let resolveBooking;
		server.setBookingResponder(
			() =>
				new Promise( ( resolve ) => {
					resolveBooking = resolve;
				} )
		);

		await navigateToSummary( 'key_dup_click' );

		const confirmBtn = findButton( 'Confirm booking' );

		// Trigger two synchronous clicks in the same tick before React renders SUBMITTING.
		await act( async () => {
			confirmBtn.click();
			confirmBtn.click();
		} );

		const submittingBtn = findButton( 'Submitting booking...' );
		expect( submittingBtn ).toBeTruthy();
		expect( submittingBtn.disabled ).toBe( true );

		// Attempt third click while disabled.
		await act( async () => {
			submittingBtn.click();
		} );

		const bookingCalls = server.calls.filter( ( c ) =>
			c.url.endsWith( '/bookings' )
		);
		expect( bookingCalls ).toHaveLength( 1 );

		// Resolve single in-flight booking cleanly.
		await act( async () => {
			resolveBooking( {
				ok: true,
				status: 200,
				json: async () => ( {
					submission: 'booked',
					message: 'Appointment booked.',
				} ),
			} );
		} );
		await flushPromises();

		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.BOOKED );
	} );

	test( 'expiry race during in-flight submit waits for authoritative server booked or hold_expired outcome', async () => {
		jest.useFakeTimers();
		jest.setSystemTime( new Date( '2030-05-01T06:00:00Z' ) );

		// Case A: Hold timer elapses while request is in-flight, server confirms Deal created (even after persistence fallback).
		const serverBooked = createControlledBookingServer( {
			holdTtlMs: 5000,
		} );
		window.fetch = serverBooked.mockFetch;

		let resolveInFlight;
		serverBooked.setBookingResponder(
			() =>
				new Promise( ( resolve ) => {
					resolveInFlight = resolve;
				} )
		);

		await navigateToSummary( 'key_race_booked' );

		await act( async () => {
			findButton( 'Confirm booking' ).click();
		} );
		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.SUBMITTING );

		// Advance clock past 5s hold expiry while still awaiting server reply.
		await act( async () => {
			jest.advanceTimersByTime( 6000 );
		} );

		// Must remain SUBMITTING waiting for server outcome rather than clobbering to slot_selection.
		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.SUBMITTING );

		await act( async () => {
			resolveInFlight( {
				ok: true,
				status: 200,
				json: async () => ( {
					submission: 'booked',
					message: 'Appointment booked.',
				} ),
			} );
		} );
		await flushPromises();

		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.BOOKED );
		expect( container.textContent ).toContain( 'Appointment booked' );

		// Case B: Hold expired on server during race -> transitions cleanly to slot_lost and rechecks slots.
		const serverLost = createControlledBookingServer( {
			holdTtlMs: 5000,
		} );
		window.fetch = serverLost.mockFetch;
		let resolveLost;
		serverLost.setBookingResponder(
			() =>
				new Promise( ( resolve ) => {
					resolveLost = resolve;
				} )
		);

		await act( async () => {
			root.unmount();
			root = createRoot( container );
		} );
		await navigateToSummary( 'key_race_lost' );
		await act( async () => {
			findButton( 'Confirm booking' ).click();
		} );
		await act( async () => {
			jest.advanceTimersByTime( 6000 );
		} );
		await act( async () => {
			resolveLost( {
				ok: false,
				status: 409,
				json: async () => ( {
					code: 'hold_expired',
					message: 'Hold expired.',
				} ),
			} );
		} );
		await flushPromises();

		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.SLOT_LOST );

		await clickElement( findButton( 'Choose another slot' ) );
		expect( serverLost.getSlotFetchCount() ).toBe( 2 );
		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.SLOT_SELECTION );
	} );

	test( 'handles network failure, unconfirmed 200 payload, rate_limited hold preservation, and didar_unavailable recovery cleanly', async () => {
		const submitAndInspect = async ( responder, storageKey ) => {
			const server = createControlledBookingServer();
			window.fetch = server.mockFetch;
			server.setBookingResponder( responder );

			await act( async () => {
				root.unmount();
				root = createRoot( container );
			} );
			await navigateToSummary( storageKey );
			await clickElement( findButton( 'Confirm booking' ) );

			return {
				state: container
					.querySelector( '.mc-public-booking-root' )
					.getAttribute( 'data-step-state' ),
				server,
			};
		};

		// Network/timeout rejection -> RETRY (never shows booked).
		const netRes = await submitAndInspect(
			() => Promise.reject( new TypeError( 'Failed to fetch' ) ),
			'k_net_err'
		);
		expect( netRes.state ).toBe( STEP_STATES.RETRY );
		expect( container.textContent ).not.toContain( 'Appointment booked' );

		// Malformed/unconfirmed HTTP 200 without submission:'booked' -> RETRY.
		const bogus200 = await submitAndInspect(
			() => jsonResponse( { ok: true }, 200 ),
			'k_bogus_200'
		);
		expect( bogus200.state ).toBe( STEP_STATES.RETRY );

		// didar_unavailable 503 -> RETRY -> Recheck availability fetches slots cleanly.
		const didarDown = await submitAndInspect(
			() =>
				jsonResponse(
					{
						code: 'didar_unavailable',
						message: 'Could not confirm appointment.',
					},
					503
				),
			'k_didar_down'
		);
		expect( didarDown.state ).toBe( STEP_STATES.RETRY );
		await clickElement( findButton( 'Recheck availability' ) );
		expect( didarDown.server.getSlotFetchCount() ).toBe( 2 );
		expect(
			container
				.querySelector( '.mc-public-booking-root' )
				.getAttribute( 'data-step-state' )
		).toBe( STEP_STATES.SLOT_SELECTION );

		// 429 rate_limited keeps unexpired hold on SUMMARY with alert so visitor can retry without losing hold.
		const rateLimited = await submitAndInspect(
			() =>
				jsonResponse(
					{
						code: 'rate_limited',
						message: 'Too many requests. Please wait a moment.',
					},
					429
				),
			'k_rate_limited'
		);
		expect( rateLimited.state ).toBe( STEP_STATES.SUMMARY );
		expect(
			container.querySelector( '[data-testid="mc-hold-countdown"]' )
		).toBeTruthy();
		expect(
			container.querySelector( '.mc-public-error-summary' ).textContent
		).toContain( 'Too many requests.' );
	} );
} );
