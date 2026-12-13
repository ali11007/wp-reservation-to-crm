/**
 * Guided React public booking UI for [mahan_clinic_booking] (IMP-037).
 *
 * Implements the documented state model strictly against IMP-035 and IMP-049 public REST contracts:
 * service -> doctor -> 30-day clinic-local slot -> 10m hold -> patient details -> terms & CAPTCHA -> summary -> safe outcome.
 */

import './public/booking.css';
import {
	createElement,
	render,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import {
	CALENDAR_LOCALES,
	formatCalendarDateWithWeekday,
	formatTime24h,
	isRtlLocale,
} from './admin/calendar-locale';
import {
	clearPersistedHold,
	createPublicApi,
	loadPersistedHold,
	savePersistedHold,
} from './public/api';
import { BookingSlotGrid } from './public/BookingSlotGrid';
import { HoldCountdownBanner } from './public/HoldCountdownBanner';
import { formatNumericDisplay, getTranslations } from './public/translations';
import {
	normalizeDigitsToAscii,
	validateCustomerDetails,
} from './public/validation';

export const STEP_STATES = {
	LOADING: 'loading',
	UNAVAILABLE: 'unavailable',
	SERVICE_SELECTION: 'service_selection',
	DOCTOR_SELECTION: 'doctor_selection',
	SLOT_SELECTION: 'slot_selection',
	DETAILS: 'details',
	TERMS_CAPTCHA: 'terms_captcha',
	SUMMARY: 'summary',
	SUBMITTING: 'submitting',
	BOOKED: 'booked',
	BOOKED_NEEDS_REVIEW: 'booked_needs_review',
	SLOT_LOST: 'slot_lost',
	RETRY: 'retry',
};

const EMPTY_DETAILS = {
	firstName: '',
	lastName: '',
	mobile: '',
	age: '',
	gender: '',
	extras: {},
};

const UNAVAILABLE_CODES = [
	'booking_unavailable',
	'scheduling_maintenance_mode',
	'scheduling_uninitialized',
	'timezone_configuration_required',
	'mc_plugin_inactive',
];

const getLocalizedName = ( names, locale ) =>
	( names && ( names[ locale ] || names.en || names.fa ) ) || '';

const formatAgeRangeText = ( service, locale, copy ) => {
	const min = typeof service.minAge === 'number' ? service.minAge : null;
	const max = typeof service.maxAge === 'number' ? service.maxAge : null;
	if ( min === null && max === null ) {
		return '';
	}
	if ( min !== null && max !== null ) {
		return `${ copy.ageRangeLabel }: ${ formatNumericDisplay(
			min,
			locale
		) }–${ formatNumericDisplay( max, locale ) }`;
	}
	if ( min !== null ) {
		return `${ copy.ageRangeLabel }: ${ formatNumericDisplay(
			min,
			locale
		) }+`;
	}
	return `${ copy.ageRangeLabel }: ≤${ formatNumericDisplay( max, locale ) }`;
};

const formatGenderRuleText = ( genderRule, copy ) => {
	if ( genderRule === 'female' ) {
		return copy.genderRuleFemale;
	}
	if ( genderRule === 'male' ) {
		return copy.genderRuleMale;
	}
	return copy.genderRuleAny;
};

export const BookingApp = ( {
	restRoot = '/wp-json/mahan-clinic/v1',
	initialLocale = 'fa',
	storageKey,
} ) => {
	const api = useMemo( () => createPublicApi( { restRoot } ), [ restRoot ] );
	const [ locale, setLocale ] = useState(
		[ 'fa', 'ar', 'en' ].includes( initialLocale ) ? initialLocale : 'fa'
	);
	const [ stepState, setStepState ] = useState( STEP_STATES.LOADING );
	const [ busy, setBusy ] = useState( false );
	const [ services, setServices ] = useState( [] );
	const [ termsMap, setTermsMap ] = useState( { fa: '', ar: '', en: '' } );
	const [ siteTimezone, setSiteTimezone ] = useState( '' );
	const [ doctors, setDoctors ] = useState( [] );
	const [ slotGrid, setSlotGrid ] = useState( null );
	const [ selectedDate, setSelectedDate ] = useState( '' );

	const [ selectedService, setSelectedService ] = useState( null );
	const [ selectedDoctor, setSelectedDoctor ] = useState( null );
	const [ activeHold, setActiveHold ] = useState( null );
	const [ remainingMs, setRemainingMs ] = useState( 0 );

	const [ details, setDetails ] = useState( EMPTY_DETAILS );
	const [ termsAccepted, setTermsAccepted ] = useState( false );
	const [ captcha, setCaptcha ] = useState( null );
	const [ captchaAnswer, setCaptchaAnswer ] = useState( '' );

	const [ errorBanner, setErrorBanner ] = useState( '' );
	const [ fieldErrors, setFieldErrors ] = useState( {} );
	const [ unavailableNotice, setUnavailableNotice ] = useState( '' );

	const errorSummaryRef = useRef( null );
	const submittingRef = useRef( false );
	const mountedRef = useRef( true );
	const copy = useMemo( () => getTranslations( locale ), [ locale ] );
	const copyRef = useRef( copy );
	copyRef.current = copy;
	const dir = isRtlLocale( locale ) ? 'rtl' : 'ltr';

	useEffect( () => {
		return () => {
			mountedRef.current = false;
		};
	}, [] );

	const focusErrorSummary = useCallback( () => {
		window.setTimeout( () => {
			if ( errorSummaryRef.current ) {
				errorSummaryRef.current.focus();
			}
		}, 0 );
	}, [] );

	const clearErrors = useCallback( () => {
		setErrorBanner( '' );
		setFieldErrors( {} );
	}, [] );

	const handleExpiredHold = useCallback( async () => {
		clearPersistedHold( storageKey );
		setActiveHold( null );
		setRemainingMs( 0 );
		setErrorBanner( copyRef.current.holdExpiredAlert );
		setFieldErrors( {} );
		setStepState( STEP_STATES.SLOT_SELECTION );

		if ( selectedDoctor && selectedService ) {
			try {
				const grid = await api.fetchSlots(
					selectedDoctor.doctorId,
					selectedService.serviceId
				);
				setSlotGrid( grid );
				if (
					Array.isArray( grid.horizonDates ) &&
					grid.horizonDates.length > 0
				) {
					setSelectedDate( ( prev ) =>
						grid.horizonDates.includes( prev )
							? prev
							: grid.horizonDates[ 0 ]
					);
				}
			} catch ( err ) {
				if ( UNAVAILABLE_CODES.includes( err.code ) ) {
					setUnavailableNotice(
						err.message || copyRef.current.unavailableDefault
					);
					setStepState( STEP_STATES.UNAVAILABLE );
				}
			}
		}
	}, [ api, selectedDoctor, selectedService, storageKey ] );

	// Countdown ticker synced strictly to server-returned UTC expiresAt without extending it.
	useEffect( () => {
		if ( ! activeHold || ! activeHold.expiresAt ) {
			setRemainingMs( 0 );
			return undefined;
		}

		const expiresTs = Date.parse( activeHold.expiresAt );
		const tick = () => {
			const left = expiresTs - Date.now();
			if ( left <= 0 ) {
				setRemainingMs( 0 );
				// Wait for an in-flight POST /bookings commit instead of clobbering SUBMITTING prematurely.
				if ( ! submittingRef.current ) {
					handleExpiredHold();
				}
				return false;
			}
			setRemainingMs( left );
			return true;
		};

		if ( ! tick() ) {
			return undefined;
		}

		const timerId = window.setInterval( () => {
			tick();
		}, 1000 );

		return () => window.clearInterval( timerId );
	}, [ activeHold, handleExpiredHold ] );

	const initializeFlow = useCallback( async () => {
		setStepState( STEP_STATES.LOADING );
		clearErrors();
		setUnavailableNotice( '' );

		try {
			const bootstrap = await api.fetchServices();
			const activeServices = Array.isArray( bootstrap.services )
				? bootstrap.services
				: [];
			setServices( activeServices );
			setTermsMap( bootstrap.terms || { fa: '', ar: '', en: '' } );
			setSiteTimezone( bootstrap.siteTimezone || '' );

			const savedHold = loadPersistedHold( storageKey );
			if ( savedHold && Date.parse( savedHold.expiresAt ) > Date.now() ) {
				const matchingService = activeServices.find(
					( svc ) => svc.serviceId === savedHold.serviceId
				);
				if ( matchingService ) {
					try {
						const docPayload = await api.fetchDoctors(
							matchingService.serviceId
						);
						const activeDoctors = Array.isArray(
							docPayload.doctors
						)
							? docPayload.doctors
							: [];
						const matchingDoctor = activeDoctors.find(
							( doc ) => doc.doctorId === savedHold.doctorId
						);

						if ( matchingDoctor ) {
							const holdRes = await api.acquireOrReuseHold( {
								slotId: savedHold.slotId,
								doctorId: matchingDoctor.doctorId,
								serviceId: matchingService.serviceId,
								holdId: savedHold.holdId,
							} );
							const restored = {
								serviceId: matchingService.serviceId,
								doctorId: matchingDoctor.doctorId,
								slotId: holdRes.slotId,
								holdId: holdRes.holdId,
								issuedAt: holdRes.issuedAt,
								expiresAt: holdRes.expiresAt,
								localDate: savedHold.localDate,
								localStartTime: savedHold.localStartTime,
								siteTimezone:
									holdRes.siteTimezone ||
									savedHold.siteTimezone,
							};
							savePersistedHold( restored, storageKey );
							setSelectedService( matchingService );
							setDoctors( activeDoctors );
							setSelectedDoctor( matchingDoctor );
							setActiveHold( restored );
							setSelectedDate( savedHold.localDate || '' );
							setRemainingMs(
								Math.max(
									0,
									Date.parse( holdRes.expiresAt ) - Date.now()
								)
							);
							setStepState( STEP_STATES.DETAILS );
							return;
						}
					} catch ( resumeError ) {
						clearPersistedHold( storageKey );
					}
				} else {
					clearPersistedHold( storageKey );
				}
			} else if ( savedHold ) {
				clearPersistedHold( storageKey );
			}

			setStepState( STEP_STATES.SERVICE_SELECTION );
		} catch ( err ) {
			if ( UNAVAILABLE_CODES.includes( err.code ) ) {
				setUnavailableNotice(
					err.message || copyRef.current.unavailableDefault
				);
				setStepState( STEP_STATES.UNAVAILABLE );
				return;
			}
			setErrorBanner( err.message || copyRef.current.unavailableDefault );
			setStepState( STEP_STATES.SERVICE_SELECTION );
		}
	}, [ api, clearErrors, storageKey ] );

	useEffect( () => {
		initializeFlow();
	}, [ initializeFlow ] );

	const releaseCurrentHoldSafely = useCallback(
		async ( reason ) => {
			if ( ! activeHold ) {
				return;
			}
			const snapshot = activeHold;
			clearPersistedHold( storageKey );
			setActiveHold( null );
			setRemainingMs( 0 );
			setCaptcha( null );
			setCaptchaAnswer( '' );
			try {
				await api.releaseHold( {
					slotId: snapshot.slotId,
					holdId: snapshot.holdId,
					reason,
				} );
			} catch ( err ) {
				// Already expired/released holds still clear local state cleanly.
			}
		},
		[ activeHold, api, storageKey ]
	);

	const loadCaptchaChallenge = useCallback(
		async ( targetLocale ) => {
			const challenge = await api.createCaptcha( targetLocale );
			setCaptcha( challenge );
			setCaptchaAnswer( '' );
			return challenge;
		},
		[ api ]
	);

	const handleLocaleChange = async ( nextLocale ) => {
		setLocale( nextLocale );
		if ( stepState === STEP_STATES.TERMS_CAPTCHA ) {
			setBusy( true );
			try {
				await loadCaptchaChallenge( nextLocale );
			} catch ( err ) {
				setErrorBanner( err.message || '' );
				focusErrorSummary();
			} finally {
				setBusy( false );
			}
		}
	};

	const handleSelectService = async ( service ) => {
		clearErrors();
		setBusy( true );
		try {
			await releaseCurrentHoldSafely( 'change_service' );
			setSelectedService( service );
			setSelectedDoctor( null );
			setSlotGrid( null );
			setSelectedDate( '' );
			setDetails( EMPTY_DETAILS );
			setTermsAccepted( false );

			const result = await api.fetchDoctors( service.serviceId );
			setDoctors( Array.isArray( result.doctors ) ? result.doctors : [] );
			setStepState( STEP_STATES.DOCTOR_SELECTION );
		} catch ( err ) {
			if ( UNAVAILABLE_CODES.includes( err.code ) ) {
				setUnavailableNotice( err.message || copy.unavailableDefault );
				setStepState( STEP_STATES.UNAVAILABLE );
			} else {
				setErrorBanner( err.message || '' );
				focusErrorSummary();
			}
		} finally {
			setBusy( false );
		}
	};

	const handleSelectDoctor = async ( doctor ) => {
		if ( ! selectedService ) {
			return;
		}
		clearErrors();
		setBusy( true );
		try {
			await releaseCurrentHoldSafely( 'change_doctor' );
			setSelectedDoctor( doctor );
			const grid = await api.fetchSlots(
				doctor.doctorId,
				selectedService.serviceId
			);
			setSlotGrid( grid );
			const firstDate =
				Array.isArray( grid.horizonDates ) &&
				grid.horizonDates.length > 0
					? grid.horizonDates[ 0 ]
					: '';
			setSelectedDate( firstDate );
			setStepState( STEP_STATES.SLOT_SELECTION );
		} catch ( err ) {
			if ( UNAVAILABLE_CODES.includes( err.code ) ) {
				setUnavailableNotice( err.message || copy.unavailableDefault );
				setStepState( STEP_STATES.UNAVAILABLE );
			} else {
				setErrorBanner( err.message || '' );
				focusErrorSummary();
			}
		} finally {
			setBusy( false );
		}
	};

	const handleSelectDate = async ( nextDate ) => {
		clearErrors();
		if ( activeHold ) {
			setBusy( true );
			await releaseCurrentHoldSafely( 'change_date' );
			setBusy( false );
		}
		setSelectedDate( nextDate );
	};

	const handleSelectSlot = async ( slot ) => {
		if (
			! selectedService ||
			! selectedDoctor ||
			slot.selectable !== true
		) {
			return;
		}
		clearErrors();
		setBusy( true );
		try {
			const res = await api.acquireOrReuseHold( {
				slotId: slot.slotId,
				doctorId: selectedDoctor.doctorId,
				serviceId: selectedService.serviceId,
				holdId: activeHold ? activeHold.holdId : undefined,
			} );
			const nextHold = {
				serviceId: selectedService.serviceId,
				doctorId: selectedDoctor.doctorId,
				slotId: res.slotId,
				holdId: res.holdId,
				issuedAt: res.issuedAt,
				expiresAt: res.expiresAt,
				localDate: slot.localDate,
				localStartTime: slot.localStartTime,
				siteTimezone: res.siteTimezone || siteTimezone,
			};
			savePersistedHold( nextHold, storageKey );
			setActiveHold( nextHold );
			setRemainingMs(
				Math.max( 0, Date.parse( res.expiresAt ) - Date.now() )
			);
			setStepState( STEP_STATES.DETAILS );
		} catch ( err ) {
			if ( UNAVAILABLE_CODES.includes( err.code ) ) {
				setUnavailableNotice( err.message || copy.unavailableDefault );
				setStepState( STEP_STATES.UNAVAILABLE );
				return;
			}
			setErrorBanner( err.message || copy.slotLostMessage );
			focusErrorSummary();
			try {
				const refreshed = await api.fetchSlots(
					selectedDoctor.doctorId,
					selectedService.serviceId
				);
				setSlotGrid( refreshed );
			} catch ( refreshErr ) {
				// Keep original hold error banner cleanly.
			}
		} finally {
			setBusy( false );
		}
	};

	const handleChangeSlot = async () => {
		clearErrors();
		setBusy( true );
		try {
			await releaseCurrentHoldSafely( 'change_selection' );
			if ( selectedDoctor && selectedService ) {
				const grid = await api.fetchSlots(
					selectedDoctor.doctorId,
					selectedService.serviceId
				);
				setSlotGrid( grid );
			}
			setStepState( STEP_STATES.SLOT_SELECTION );
		} finally {
			setBusy( false );
		}
	};

	const handleCancelBooking = async () => {
		clearErrors();
		setBusy( true );
		try {
			await releaseCurrentHoldSafely( 'cancel' );
			setSelectedDoctor( null );
			setSelectedService( null );
			setSlotGrid( null );
			setSelectedDate( '' );
			setDetails( EMPTY_DETAILS );
			setTermsAccepted( false );
			setStepState( STEP_STATES.SERVICE_SELECTION );
		} finally {
			setBusy( false );
		}
	};

	const handleDetailsSubmit = async ( event ) => {
		event.preventDefault();
		clearErrors();

		const errs = validateCustomerDetails( details, selectedService, copy );
		if ( Object.keys( errs ).length > 0 ) {
			setFieldErrors( errs );
			focusErrorSummary();
			return;
		}

		setBusy( true );
		try {
			if ( ! captcha ) {
				await loadCaptchaChallenge( locale );
			}
			setStepState( STEP_STATES.TERMS_CAPTCHA );
		} catch ( err ) {
			if ( UNAVAILABLE_CODES.includes( err.code ) ) {
				setUnavailableNotice( err.message || copy.unavailableDefault );
				setStepState( STEP_STATES.UNAVAILABLE );
			} else {
				setErrorBanner( err.message || '' );
				focusErrorSummary();
			}
		} finally {
			setBusy( false );
		}
	};

	const handleTermsCaptchaSubmit = ( event ) => {
		event.preventDefault();
		clearErrors();

		const errs = {};
		if ( ! termsAccepted ) {
			errs.terms_accepted = copy.errTermsRequired;
		}
		if ( normalizeDigitsToAscii( captchaAnswer ).trim() === '' ) {
			errs.captcha = copy.errCaptchaRequired;
		}

		if ( Object.keys( errs ).length > 0 ) {
			setFieldErrors( errs );
			focusErrorSummary();
			return;
		}

		setStepState( STEP_STATES.SUMMARY );
	};

	const handleFinalBookingSubmit = async () => {
		if (
			submittingRef.current ||
			stepState === STEP_STATES.SUBMITTING ||
			! activeHold ||
			! selectedService ||
			! selectedDoctor ||
			! captcha
		) {
			return;
		}

		if ( Date.parse( activeHold.expiresAt ) <= Date.now() ) {
			handleExpiredHold();
			return;
		}

		submittingRef.current = true;
		const holdSnapshot = activeHold;
		clearErrors();
		setStepState( STEP_STATES.SUBMITTING );

		try {
			const res = await api.submitBooking( {
				serviceId: selectedService.serviceId,
				doctorId: selectedDoctor.doctorId,
				slotId: holdSnapshot.slotId,
				holdId: holdSnapshot.holdId,
				locale,
				customer: {
					firstName: details.firstName.trim(),
					lastName: details.lastName.trim(),
					mobile: normalizeDigitsToAscii( details.mobile ).trim(),
					age: Number.parseInt(
						normalizeDigitsToAscii( details.age ).trim(),
						10
					),
					gender: details.gender,
					extras: details.extras,
				},
				captcha: {
					challengeId: captcha.challengeId,
					answer: normalizeDigitsToAscii( captchaAnswer ).trim(),
				},
				termsAccepted,
			} );

			if ( ! mountedRef.current ) {
				return;
			}

			clearPersistedHold( storageKey );
			setActiveHold( null );
			setRemainingMs( 0 );

			if ( res?.submission === 'booked_needs_review' ) {
				setStepState( STEP_STATES.BOOKED_NEEDS_REVIEW );
				return;
			}

			if ( res?.submission === 'booked' ) {
				setStepState( STEP_STATES.BOOKED );
				return;
			}

			// Malformed or unconfirmed HTTP 200 payload must never claim booking success.
			setCaptcha( null );
			setCaptchaAnswer( '' );
			setStepState( STEP_STATES.RETRY );
		} catch ( err ) {
			if ( ! mountedRef.current ) {
				return;
			}

			if (
				err.code === 'slot_unavailable' ||
				err.code === 'hold_expired'
			) {
				clearPersistedHold( storageKey );
				setActiveHold( null );
				setRemainingMs( 0 );
				setStepState( STEP_STATES.SLOT_LOST );
				return;
			}

			if ( err.code === 'captcha_invalid' ) {
				setFieldErrors( { captcha: err.message } );
				setStepState( STEP_STATES.TERMS_CAPTCHA );
				focusErrorSummary();
				try {
					await loadCaptchaChallenge( locale );
				} catch ( capErr ) {
					// Preserve captcha error state.
				}
				return;
			}

			if ( err.code === 'validation_error' ) {
				const returnedFields = err.data?.fields || {};
				setFieldErrors( returnedFields );
				if ( returnedFields.terms_accepted ) {
					setStepState( STEP_STATES.TERMS_CAPTCHA );
				} else {
					setStepState( STEP_STATES.DETAILS );
				}
				setErrorBanner( err.message || '' );
				focusErrorSummary();
				return;
			}

			if ( err.code === 'rate_limited' ) {
				if ( Date.parse( holdSnapshot.expiresAt ) <= Date.now() ) {
					clearPersistedHold( storageKey );
					setActiveHold( null );
					setRemainingMs( 0 );
					setStepState( STEP_STATES.SLOT_LOST );
					return;
				}
				setErrorBanner( err.message || '' );
				setStepState( STEP_STATES.SUMMARY );
				focusErrorSummary();
				return;
			}

			if ( UNAVAILABLE_CODES.includes( err.code ) ) {
				clearPersistedHold( storageKey );
				setActiveHold( null );
				setRemainingMs( 0 );
				setUnavailableNotice(
					err.message || copyRef.current.unavailableDefault
				);
				setStepState( STEP_STATES.UNAVAILABLE );
				return;
			}

			clearPersistedHold( storageKey );
			setActiveHold( null );
			setRemainingMs( 0 );
			setCaptcha( null );
			setCaptchaAnswer( '' );
			setStepState( STEP_STATES.RETRY );
		} finally {
			if ( mountedRef.current ) {
				submittingRef.current = false;
			}
		}
	};

	const returnToSlotSelection = async () => {
		clearErrors();
		setBusy( true );
		try {
			if ( selectedDoctor && selectedService ) {
				const grid = await api.fetchSlots(
					selectedDoctor.doctorId,
					selectedService.serviceId
				);
				setSlotGrid( grid );
				if (
					Array.isArray( grid.horizonDates ) &&
					grid.horizonDates.length > 0 &&
					! grid.horizonDates.includes( selectedDate )
				) {
					setSelectedDate( grid.horizonDates[ 0 ] );
				}
				setStepState( STEP_STATES.SLOT_SELECTION );
				return;
			}
			await initializeFlow();
		} catch ( err ) {
			if ( UNAVAILABLE_CODES.includes( err.code ) ) {
				setUnavailableNotice( err.message || copy.unavailableDefault );
				setStepState( STEP_STATES.UNAVAILABLE );
			} else {
				setErrorBanner( err.message || '' );
				setStepState( STEP_STATES.SERVICE_SELECTION );
			}
		} finally {
			setBusy( false );
		}
	};

	const resetCompleteFlow = async () => {
		clearPersistedHold( storageKey );
		setActiveHold( null );
		setSelectedService( null );
		setSelectedDoctor( null );
		setSlotGrid( null );
		setSelectedDate( '' );
		setDetails( EMPTY_DETAILS );
		setTermsAccepted( false );
		setCaptcha( null );
		setCaptchaAnswer( '' );
		await initializeFlow();
	};

	const renderHeader = () =>
		createElement(
			'header',
			{ className: 'mc-public-header' },
			createElement(
				'div',
				{ className: 'mc-public-locale-switcher' },
				createElement(
					'label',
					{ htmlFor: 'mc-public-locale-select' },
					copy.languageLabel
				),
				createElement(
					'select',
					{
						id: 'mc-public-locale-select',
						className: 'mc-public-input',
						value: locale,
						disabled: busy || stepState === STEP_STATES.SUBMITTING,
						onChange: ( e ) => handleLocaleChange( e.target.value ),
					},
					CALENDAR_LOCALES.map( ( loc ) =>
						createElement(
							'option',
							{ key: loc.id, value: loc.id },
							loc.label
						)
					)
				)
			)
		);

	const stepOrder = [
		{ id: STEP_STATES.SERVICE_SELECTION, label: copy.stepService },
		{ id: STEP_STATES.DOCTOR_SELECTION, label: copy.stepDoctor },
		{ id: STEP_STATES.SLOT_SELECTION, label: copy.stepSlot },
		{ id: STEP_STATES.DETAILS, label: copy.stepDetails },
		{ id: STEP_STATES.TERMS_CAPTCHA, label: copy.stepTermsCaptcha },
		{ id: STEP_STATES.SUMMARY, label: copy.stepSummary },
	];

	const activeIdx = stepOrder.findIndex( ( item ) => item.id === stepState );
	const allFieldErrorMessages = Object.values( fieldErrors );
	const showHoldBanner =
		activeHold &&
		[
			STEP_STATES.DETAILS,
			STEP_STATES.TERMS_CAPTCHA,
			STEP_STATES.SUMMARY,
			STEP_STATES.SUBMITTING,
		].includes( stepState );

	return createElement(
		'div',
		{
			className: 'mc-public-booking-root',
			dir,
			'data-step-state': stepState,
		},
		renderHeader(),
		stepState !== STEP_STATES.UNAVAILABLE &&
			stepState !== STEP_STATES.LOADING &&
			activeIdx >= 0
			? createElement(
					'ol',
					{
						className: 'mc-public-steps',
						'aria-label': copy.stepsTitle,
					},
					stepOrder.map( ( item, index ) =>
						createElement(
							'li',
							{
								key: item.id,
								className: [
									'mc-public-step-item',
									index === activeIdx ? 'is-active' : '',
									index < activeIdx ? 'is-done' : '',
								]
									.filter( Boolean )
									.join( ' ' ),
								'aria-current':
									index === activeIdx ? 'step' : undefined,
							},
							item.label
						)
					)
			  )
			: null,
		errorBanner || allFieldErrorMessages.length > 0
			? createElement(
					'div',
					{
						ref: errorSummaryRef,
						tabIndex: -1,
						className: 'mc-public-error-summary',
						role: 'alert',
						'aria-live': 'assertive',
					},
					createElement( 'strong', {}, copy.errorSummaryTitle ),
					errorBanner ? createElement( 'p', {}, errorBanner ) : null,
					allFieldErrorMessages.length > 0
						? createElement(
								'ul',
								{},
								allFieldErrorMessages.map( ( msg, idx ) =>
									createElement( 'li', { key: idx }, msg )
								)
						  )
						: null
			  )
			: null,
		showHoldBanner
			? createElement( HoldCountdownBanner, {
					hold: activeHold,
					remainingMs,
					locale,
					copy,
					busy: busy || stepState === STEP_STATES.SUBMITTING,
					onCancel: handleCancelBooking,
			  } )
			: null,
		stepState === STEP_STATES.LOADING
			? createElement(
					'p',
					{ className: 'mc-booking-loading', role: 'status' },
					copy.loading
			  )
			: null,
		stepState === STEP_STATES.UNAVAILABLE
			? createElement(
					'section',
					{
						className: 'mc-public-booking-unavailable',
						role: 'status',
					},
					createElement( 'h2', {}, copy.unavailableTitle ),
					createElement(
						'p',
						{},
						unavailableNotice || copy.unavailableDefault
					)
			  )
			: null,
		stepState === STEP_STATES.SERVICE_SELECTION
			? createElement(
					'section',
					{},
					createElement( 'h2', {}, copy.chooseServiceTitle ),
					services.length === 0
						? createElement( 'p', {}, copy.noServices )
						: createElement(
								'div',
								{ className: 'mc-public-cards' },
								services.map( ( svc ) =>
									createElement(
										'button',
										{
											key: svc.serviceId,
											type: 'button',
											className: 'mc-public-card-btn',
											disabled: busy,
											onClick: () =>
												handleSelectService( svc ),
										},
										createElement(
											'strong',
											{},
											getLocalizedName(
												svc.names,
												locale
											)
										),
										createElement(
											'span',
											{
												className:
													'mc-public-card-meta',
											},
											[
												formatGenderRuleText(
													svc.genderRule,
													copy
												),
												formatAgeRangeText(
													svc,
													locale,
													copy
												),
											]
												.filter( Boolean )
												.join( ' · ' )
										)
									)
								)
						  )
			  )
			: null,
		stepState === STEP_STATES.DOCTOR_SELECTION
			? createElement(
					'section',
					{},
					createElement( 'h2', {}, copy.chooseDoctorTitle ),
					doctors.length === 0
						? createElement( 'p', {}, copy.noDoctors )
						: createElement(
								'div',
								{ className: 'mc-public-cards' },
								doctors.map( ( doc ) =>
									createElement(
										'button',
										{
											key: doc.doctorId,
											type: 'button',
											className: 'mc-public-card-btn',
											disabled: busy,
											onClick: () =>
												handleSelectDoctor( doc ),
										},
										createElement(
											'strong',
											{},
											getLocalizedName(
												doc.names,
												locale
											)
										)
									)
								)
						  ),
					createElement(
						'div',
						{ className: 'mc-public-actions' },
						createElement(
							'button',
							{
								type: 'button',
								className:
									'mc-public-btn mc-public-btn-secondary',
								disabled: busy,
								onClick: () => {
									clearErrors();
									setStepState(
										STEP_STATES.SERVICE_SELECTION
									);
								},
							},
							copy.changeService
						)
					)
			  )
			: null,
		stepState === STEP_STATES.SLOT_SELECTION
			? createElement(
					'section',
					{},
					createElement( 'h2', {}, copy.chooseSlotTitle ),
					busy
						? createElement(
								'p',
								{ role: 'status' },
								copy.holdingSlot
						  )
						: null,
					slotGrid
						? createElement( BookingSlotGrid, {
								grid: slotGrid,
								selectedDate,
								locale,
								copy,
								busy,
								onSelectDate: handleSelectDate,
								onSelectSlot: handleSelectSlot,
						  } )
						: null,
					createElement(
						'div',
						{ className: 'mc-public-actions' },
						createElement(
							'button',
							{
								type: 'button',
								className:
									'mc-public-btn mc-public-btn-secondary',
								disabled: busy,
								onClick: () => {
									clearErrors();
									setStepState(
										STEP_STATES.DOCTOR_SELECTION
									);
								},
							},
							copy.changeDoctor
						)
					)
			  )
			: null,
		stepState === STEP_STATES.DETAILS
			? createElement(
					'section',
					{},
					createElement( 'h2', {}, copy.detailsTitle ),
					createElement(
						'form',
						{ onSubmit: handleDetailsSubmit, noValidate: true },
						createElement(
							'div',
							{ className: 'mc-public-form-row' },
							createElement(
								'label',
								{ htmlFor: 'mc-field-first-name' },
								copy.firstName
							),
							createElement( 'input', {
								id: 'mc-field-first-name',
								type: 'text',
								className: 'mc-public-input',
								value: details.firstName,
								'aria-invalid': fieldErrors.first_name
									? 'true'
									: 'false',
								onChange: ( e ) =>
									setDetails( {
										...details,
										firstName: e.target.value,
									} ),
							} ),
							fieldErrors.first_name
								? createElement(
										'div',
										{ className: 'mc-public-field-error' },
										fieldErrors.first_name
								  )
								: null
						),
						createElement(
							'div',
							{ className: 'mc-public-form-row' },
							createElement(
								'label',
								{ htmlFor: 'mc-field-last-name' },
								copy.lastName
							),
							createElement( 'input', {
								id: 'mc-field-last-name',
								type: 'text',
								className: 'mc-public-input',
								value: details.lastName,
								'aria-invalid': fieldErrors.last_name
									? 'true'
									: 'false',
								onChange: ( e ) =>
									setDetails( {
										...details,
										lastName: e.target.value,
									} ),
							} ),
							fieldErrors.last_name
								? createElement(
										'div',
										{ className: 'mc-public-field-error' },
										fieldErrors.last_name
								  )
								: null
						),
						createElement(
							'div',
							{ className: 'mc-public-form-row' },
							createElement(
								'label',
								{ htmlFor: 'mc-field-mobile' },
								copy.mobile
							),
							createElement( 'input', {
								id: 'mc-field-mobile',
								type: 'tel',
								dir: 'ltr',
								className: 'mc-public-input',
								placeholder: copy.mobileHint,
								value: details.mobile,
								'aria-invalid': fieldErrors.mobile
									? 'true'
									: 'false',
								onChange: ( e ) =>
									setDetails( {
										...details,
										mobile: e.target.value,
									} ),
							} ),
							fieldErrors.mobile
								? createElement(
										'div',
										{ className: 'mc-public-field-error' },
										fieldErrors.mobile
								  )
								: null
						),
						createElement(
							'div',
							{ className: 'mc-public-form-row' },
							createElement(
								'label',
								{ htmlFor: 'mc-field-age' },
								copy.age
							),
							createElement( 'input', {
								id: 'mc-field-age',
								type: 'text',
								inputMode: 'numeric',
								className: 'mc-public-input',
								value: details.age,
								'aria-invalid': fieldErrors.age
									? 'true'
									: 'false',
								onChange: ( e ) =>
									setDetails( {
										...details,
										age: e.target.value,
									} ),
							} ),
							fieldErrors.age
								? createElement(
										'div',
										{ className: 'mc-public-field-error' },
										fieldErrors.age
								  )
								: null
						),
						createElement(
							'div',
							{ className: 'mc-public-form-row' },
							createElement(
								'label',
								{ htmlFor: 'mc-field-gender' },
								copy.gender
							),
							createElement(
								'select',
								{
									id: 'mc-field-gender',
									className: 'mc-public-input',
									value: details.gender,
									'aria-invalid': fieldErrors.gender
										? 'true'
										: 'false',
									onChange: ( e ) =>
										setDetails( {
											...details,
											gender: e.target.value,
										} ),
								},
								createElement(
									'option',
									{ value: '' },
									copy.genderSelect
								),
								createElement(
									'option',
									{ value: 'female' },
									copy.genderFemale
								),
								createElement(
									'option',
									{ value: 'male' },
									copy.genderMale
								)
							),
							fieldErrors.gender
								? createElement(
										'div',
										{ className: 'mc-public-field-error' },
										fieldErrors.gender
								  )
								: null
						),
						Array.isArray( selectedService?.extras )
							? selectedService.extras.map( ( extra ) =>
									createElement(
										'div',
										{
											key: extra.key,
											className: 'mc-public-form-row',
										},
										createElement(
											'label',
											{
												htmlFor: `mc-extra-${ extra.key }`,
											},
											getLocalizedName(
												extra.labels,
												locale
											),
											extra.required
												? ` (${ copy.requiredBadge })`
												: ''
										),
										createElement( 'input', {
											id: `mc-extra-${ extra.key }`,
											type: 'text',
											className: 'mc-public-input',
											value:
												details.extras[ extra.key ] ||
												'',
											onChange: ( e ) =>
												setDetails( {
													...details,
													extras: {
														...details.extras,
														[ extra.key ]:
															e.target.value,
													},
												} ),
										} ),
										fieldErrors[ `extras.${ extra.key }` ]
											? createElement(
													'div',
													{
														className:
															'mc-public-field-error',
													},
													fieldErrors[
														`extras.${ extra.key }`
													]
											  )
											: null
									)
							  )
							: null,
						createElement(
							'div',
							{ className: 'mc-public-actions' },
							createElement(
								'button',
								{
									type: 'button',
									className:
										'mc-public-btn mc-public-btn-secondary',
									disabled: busy,
									onClick: handleChangeSlot,
								},
								copy.changeSlot
							),
							createElement(
								'button',
								{
									type: 'submit',
									className:
										'mc-public-btn mc-public-btn-primary',
									disabled: busy,
								},
								copy.continueBtn
							)
						)
					)
			  )
			: null,
		stepState === STEP_STATES.TERMS_CAPTCHA
			? createElement(
					'section',
					{},
					createElement( 'h2', {}, copy.termsCaptchaTitle ),
					createElement(
						'form',
						{
							onSubmit: handleTermsCaptchaSubmit,
							noValidate: true,
						},
						createElement( 'h3', {}, copy.termsHeading ),
						createElement(
							'div',
							{ className: 'mc-public-terms-box' },
							termsMap[ locale ] || copy.noTermsConfigured
						),
						createElement(
							'div',
							{ className: 'mc-public-form-row' },
							createElement(
								'label',
								{},
								createElement( 'input', {
									type: 'checkbox',
									checked: termsAccepted,
									onChange: ( e ) =>
										setTermsAccepted( e.target.checked ),
								} ),
								` ${ copy.acceptTerms }`
							)
						),
						createElement(
							'div',
							{ className: 'mc-public-form-row' },
							createElement( 'p', {}, copy.captchaPromptLabel ),
							captcha
								? createElement(
										'div',
										{
											className:
												'mc-public-captcha-prompt',
											dir: captcha.direction || dir,
										},
										captcha.prompt
								  )
								: null,
							createElement(
								'div',
								{},
								createElement(
									'button',
									{
										type: 'button',
										className:
											'mc-public-btn mc-public-btn-secondary',
										disabled: busy,
										onClick: async () => {
											setBusy( true );
											try {
												await loadCaptchaChallenge(
													locale
												);
											} catch ( err ) {
												setErrorBanner(
													err.message || ''
												);
												focusErrorSummary();
											} finally {
												setBusy( false );
											}
										},
									},
									copy.refreshCaptcha
								)
							)
						),
						createElement(
							'div',
							{ className: 'mc-public-form-row' },
							createElement(
								'label',
								{ htmlFor: 'mc-field-captcha-answer' },
								copy.captchaAnswerLabel
							),
							createElement( 'input', {
								id: 'mc-field-captcha-answer',
								type: 'text',
								inputMode: 'numeric',
								className: 'mc-public-input',
								value: captchaAnswer,
								onChange: ( e ) =>
									setCaptchaAnswer( e.target.value ),
							} )
						),
						createElement(
							'div',
							{ className: 'mc-public-actions' },
							createElement(
								'button',
								{
									type: 'button',
									className:
										'mc-public-btn mc-public-btn-secondary',
									disabled: busy,
									onClick: () => {
										clearErrors();
										setStepState( STEP_STATES.DETAILS );
									},
								},
								copy.backBtn
							),
							createElement(
								'button',
								{
									type: 'submit',
									className:
										'mc-public-btn mc-public-btn-primary',
									disabled: busy,
								},
								copy.continueBtn
							)
						)
					)
			  )
			: null,
		stepState === STEP_STATES.SUMMARY ||
			stepState === STEP_STATES.SUBMITTING
			? createElement(
					'section',
					{},
					createElement( 'h2', {}, copy.summaryTitle ),
					createElement( 'p', {}, copy.summaryHint ),
					createElement(
						'dl',
						{ className: 'mc-public-summary-list' },
						createElement( 'dt', {}, copy.summaryService ),
						createElement(
							'dd',
							{},
							getLocalizedName( selectedService?.names, locale )
						),
						createElement( 'dt', {}, copy.summaryDoctor ),
						createElement(
							'dd',
							{},
							getLocalizedName( selectedDoctor?.names, locale )
						),
						createElement( 'dt', {}, copy.summaryDate ),
						createElement(
							'dd',
							{},
							formatCalendarDateWithWeekday(
								activeHold?.localDate,
								locale
							)
						),
						createElement( 'dt', {}, copy.summaryTime ),
						createElement(
							'dd',
							{},
							formatTime24h( activeHold?.localStartTime, locale )
						),
						createElement( 'dt', {}, copy.summaryTimezone ),
						createElement(
							'dd',
							{},
							activeHold?.siteTimezone || siteTimezone
						)
					),
					createElement(
						'div',
						{ className: 'mc-public-actions' },
						createElement(
							'button',
							{
								type: 'button',
								className:
									'mc-public-btn mc-public-btn-secondary',
								disabled:
									busy ||
									stepState === STEP_STATES.SUBMITTING,
								onClick: () => {
									clearErrors();
									setStepState( STEP_STATES.TERMS_CAPTCHA );
								},
							},
							copy.backBtn
						),
						createElement(
							'button',
							{
								type: 'button',
								className:
									'mc-public-btn mc-public-btn-primary',
								disabled:
									busy ||
									stepState === STEP_STATES.SUBMITTING,
								onClick: handleFinalBookingSubmit,
							},
							stepState === STEP_STATES.SUBMITTING
								? copy.submittingBooking
								: copy.submitBooking
						)
					)
			  )
			: null,
		stepState === STEP_STATES.BOOKED ||
			stepState === STEP_STATES.BOOKED_NEEDS_REVIEW
			? createElement(
					'section',
					{
						className: 'mc-public-outcome mc-public-outcome-booked',
						role: 'status',
					},
					createElement( 'h2', {}, copy.bookedTitle ),
					createElement( 'p', {}, copy.bookedMessage ),
					createElement(
						'button',
						{
							type: 'button',
							className: 'mc-public-btn mc-public-btn-primary',
							onClick: resetCompleteFlow,
						},
						copy.startNewBooking
					)
			  )
			: null,
		stepState === STEP_STATES.SLOT_LOST
			? createElement(
					'section',
					{
						className: 'mc-public-outcome mc-public-outcome-lost',
						role: 'alert',
					},
					createElement( 'h2', {}, copy.slotLostTitle ),
					createElement( 'p', {}, copy.slotLostMessage ),
					createElement(
						'button',
						{
							type: 'button',
							className: 'mc-public-btn mc-public-btn-primary',
							disabled: busy,
							onClick: returnToSlotSelection,
						},
						copy.returnToSlots
					)
			  )
			: null,
		stepState === STEP_STATES.RETRY
			? createElement(
					'section',
					{
						className: 'mc-public-outcome mc-public-outcome-retry',
						role: 'alert',
					},
					createElement( 'h2', {}, copy.retryTitle ),
					createElement( 'p', {}, copy.retryMessage ),
					createElement(
						'button',
						{
							type: 'button',
							className: 'mc-public-btn mc-public-btn-primary',
							disabled: busy,
							onClick: returnToSlotSelection,
						},
						copy.recheckSlots
					)
			  )
			: null
	);
};

if ( typeof document !== 'undefined' ) {
	const mountAllPublicRoots = () => {
		const nodes = document.querySelectorAll(
			'.mc-public-booking-root[data-mc-booking-config]'
		);
		nodes.forEach( ( node ) => {
			if ( node.getAttribute( 'data-mc-mounted' ) === '1' ) {
				return;
			}
			let config = {};
			try {
				config = JSON.parse(
					node.getAttribute( 'data-mc-booking-config' ) || '{}'
				);
			} catch ( err ) {
				config = {};
			}
			node.setAttribute( 'data-mc-mounted', '1' );
			render(
				createElement( BookingApp, {
					restRoot: config.restRoot,
					initialLocale: config.initialLocale,
				} ),
				node
			);
		} );
	};

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', mountAllPublicRoots );
	} else {
		mountAllPublicRoots();
	}
}
