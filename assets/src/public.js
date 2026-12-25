/**
 * Guided React public booking UI for [mahan_clinic_booking] (IMP-037).
 *
 * Implements the documented state model strictly against IMP-035 and IMP-049 public REST contracts:
 * service -> doctor -> 30-day clinic-local slot -> 10m hold -> patient details -> terms & CAPTCHA -> summary -> safe outcome.
 */

import './public/booking.css';
import clinicMark from './public/plus.svg';
import continueArrow from './public/continue.svg';
import backArrow from './public/back.svg';
import privacyLock from './public/privacy-lock.svg';
import stepCheck from './public/check.svg';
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
import { CaptchaPromptSkeleton, StepSkeleton } from './public/StepSkeleton';
import {
	formatNumericDisplay,
	formatTimezoneLabel,
	getTranslations,
} from './public/translations';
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

let publicFormInstanceSequence = 0;

const SKELETON_SHOW_DELAY_MS = 150;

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
	return '';
};

export const BookingApp = ( {
	restRoot = '/wp-json/mahan-clinic/v1',
	initialLocale = 'fa',
	siteTimezoneLabel = '',
	storageKey,
} ) => {
	const api = useMemo( () => createPublicApi( { restRoot } ), [ restRoot ] );
	const formInstanceId = useRef( null );
	if ( ! formInstanceId.current ) {
		publicFormInstanceSequence += 1;
		formInstanceId.current = `mc-public-booking-${ publicFormInstanceSequence }`;
	}
	const detailsFormId = `${ formInstanceId.current }-details`;
	const termsFormId = `${ formInstanceId.current }-terms`;
	const detailsFieldIds = {
		firstName: `${ formInstanceId.current }-field-first-name`,
		lastName: `${ formInstanceId.current }-field-last-name`,
		age: `${ formInstanceId.current }-field-age`,
		mobile: `${ formInstanceId.current }-field-mobile`,
		gender: `${ formInstanceId.current }-field-gender`,
	};
	const detailsErrorIds = {
		firstName: `${ formInstanceId.current }-error-first-name`,
		lastName: `${ formInstanceId.current }-error-last-name`,
		age: `${ formInstanceId.current }-error-age`,
		mobile: `${ formInstanceId.current }-error-mobile`,
		gender: `${ formInstanceId.current }-error-gender`,
	};
	const termsCheckboxId = `${ formInstanceId.current }-terms-accepted`;
	const termsErrorId = `${ formInstanceId.current }-error-terms`;
	const captchaAnswerId = `${ formInstanceId.current }-captcha-answer`;
	const captchaPromptId = `${ formInstanceId.current }-captcha-prompt`;
	const captchaErrorId = `${ formInstanceId.current }-error-captcha`;
	const locale = [ 'fa', 'ar', 'en' ].includes( initialLocale )
		? initialLocale
		: 'fa';
	const [ stepState, setStepState ] = useState( STEP_STATES.LOADING );
	const [ busy, setBusy ] = useState( false );
	const [ pendingStep, setPendingStep ] = useState( null );
	const [ refreshingCaptcha, setRefreshingCaptcha ] = useState( false );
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
	const [ failedThumbnailUrls, setFailedThumbnailUrls ] = useState( {} );

	const errorSummaryRef = useRef( null );
	const submittingRef = useRef( false );
	const mountedRef = useRef( true );
	const transitionSeqRef = useRef( 0 );
	const skeletonTimerRef = useRef( null );
	const captchaTimerRef = useRef( null );
	const copy = useMemo( () => getTranslations( locale ), [ locale ] );
	const copyRef = useRef( copy );
	copyRef.current = copy;
	const dir = isRtlLocale( locale ) ? 'rtl' : 'ltr';

	const clearSkeletonTimer = useCallback( () => {
		if ( skeletonTimerRef.current !== null ) {
			window.clearTimeout( skeletonTimerRef.current );
			skeletonTimerRef.current = null;
		}
	}, [] );

	const clearCaptchaTimer = useCallback( () => {
		if ( captchaTimerRef.current !== null ) {
			window.clearTimeout( captchaTimerRef.current );
			captchaTimerRef.current = null;
		}
	}, [] );

	useEffect( () => {
		return () => {
			mountedRef.current = false;
			clearSkeletonTimer();
			clearCaptchaTimer();
		};
	}, [ clearCaptchaTimer, clearSkeletonTimer ] );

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

	const beginTransition = useCallback(
		( targetStep, { immediate = false, clearErr = true } = {} ) => {
			transitionSeqRef.current += 1;
			const seq = transitionSeqRef.current;
			clearSkeletonTimer();
			if ( clearErr ) {
				clearErrors();
			}
			setBusy( true );
			if ( immediate ) {
				setPendingStep( targetStep );
			} else {
				setPendingStep( null );
				skeletonTimerRef.current = window.setTimeout( () => {
					skeletonTimerRef.current = null;
					if (
						mountedRef.current &&
						transitionSeqRef.current === seq
					) {
						setPendingStep( targetStep );
					}
				}, SKELETON_SHOW_DELAY_MS );
			}
			return seq;
		},
		[ clearErrors, clearSkeletonTimer ]
	);

	const endTransition = useCallback(
		( seq ) => {
			if ( ! mountedRef.current || transitionSeqRef.current !== seq ) {
				return;
			}
			clearSkeletonTimer();
			setPendingStep( null );
			setBusy( false );
		},
		[ clearSkeletonTimer ]
	);

	const handleExpiredHold = useCallback( async () => {
		clearPersistedHold( storageKey );
		setActiveHold( null );
		setRemainingMs( 0 );
		setErrorBanner( copyRef.current.holdExpiredAlert );
		setFieldErrors( {} );
		setStepState( STEP_STATES.SLOT_SELECTION );

		if ( selectedDoctor && selectedService ) {
			const seq = beginTransition( STEP_STATES.SLOT_SELECTION, {
				immediate: true,
				clearErr: false,
			} );
			try {
				const grid = await api.fetchSlots(
					selectedDoctor.doctorId,
					selectedService.serviceId
				);
				if (
					! mountedRef.current ||
					transitionSeqRef.current !== seq
				) {
					return;
				}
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
				if (
					! mountedRef.current ||
					transitionSeqRef.current !== seq
				) {
					return;
				}
				if ( UNAVAILABLE_CODES.includes( err.code ) ) {
					setUnavailableNotice(
						err.message || copyRef.current.unavailableDefault
					);
					setStepState( STEP_STATES.UNAVAILABLE );
				}
			} finally {
				endTransition( seq );
			}
		}
	}, [
		api,
		beginTransition,
		endTransition,
		selectedDoctor,
		selectedService,
		storageKey,
	] );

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

	const handleSelectService = async ( service ) => {
		const preserveExistingSelection =
			selectedService?.serviceId === service.serviceId;
		if ( preserveExistingSelection && ! activeHold ) {
			clearErrors();
			setSelectedService( service );
			setStepState( STEP_STATES.DOCTOR_SELECTION );
			return;
		}
		const seq = beginTransition( STEP_STATES.DOCTOR_SELECTION );
		try {
			await releaseCurrentHoldSafely( 'change_service' );
			if ( ! mountedRef.current || transitionSeqRef.current !== seq ) {
				return;
			}
			setSelectedService( service );
			if ( preserveExistingSelection ) {
				setStepState( STEP_STATES.DOCTOR_SELECTION );
				return;
			}
			setSelectedDoctor( null );
			setSlotGrid( null );
			setSelectedDate( '' );
			setDetails( EMPTY_DETAILS );
			setTermsAccepted( false );

			const result = await api.fetchDoctors( service.serviceId );
			if ( ! mountedRef.current || transitionSeqRef.current !== seq ) {
				return;
			}
			setDoctors( Array.isArray( result.doctors ) ? result.doctors : [] );
			setStepState( STEP_STATES.DOCTOR_SELECTION );
		} catch ( err ) {
			if ( ! mountedRef.current || transitionSeqRef.current !== seq ) {
				return;
			}
			if ( UNAVAILABLE_CODES.includes( err.code ) ) {
				setUnavailableNotice( err.message || copy.unavailableDefault );
				setStepState( STEP_STATES.UNAVAILABLE );
			} else {
				setErrorBanner( err.message || '' );
				focusErrorSummary();
			}
		} finally {
			endTransition( seq );
		}
	};

	const handleSelectDoctor = async ( doctor ) => {
		if ( ! selectedService ) {
			return;
		}
		const seq = beginTransition( STEP_STATES.SLOT_SELECTION );
		try {
			await releaseCurrentHoldSafely( 'change_doctor' );
			if ( ! mountedRef.current || transitionSeqRef.current !== seq ) {
				return;
			}
			setSelectedDoctor( doctor );
			const grid = await api.fetchSlots(
				doctor.doctorId,
				selectedService.serviceId
			);
			if ( ! mountedRef.current || transitionSeqRef.current !== seq ) {
				return;
			}
			setSlotGrid( grid );
			const firstDate =
				Array.isArray( grid.horizonDates ) &&
				grid.horizonDates.length > 0
					? grid.horizonDates[ 0 ]
					: '';
			setSelectedDate( firstDate );
			setStepState( STEP_STATES.SLOT_SELECTION );
		} catch ( err ) {
			if ( ! mountedRef.current || transitionSeqRef.current !== seq ) {
				return;
			}
			if ( UNAVAILABLE_CODES.includes( err.code ) ) {
				setUnavailableNotice( err.message || copy.unavailableDefault );
				setStepState( STEP_STATES.UNAVAILABLE );
			} else {
				setErrorBanner( err.message || '' );
				focusErrorSummary();
			}
		} finally {
			endTransition( seq );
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
		const seq = beginTransition( STEP_STATES.DETAILS );
		try {
			const res = await api.acquireOrReuseHold( {
				slotId: slot.slotId,
				doctorId: selectedDoctor.doctorId,
				serviceId: selectedService.serviceId,
				holdId: activeHold ? activeHold.holdId : undefined,
			} );
			if ( ! mountedRef.current || transitionSeqRef.current !== seq ) {
				return;
			}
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
			if ( ! mountedRef.current || transitionSeqRef.current !== seq ) {
				return;
			}
			clearSkeletonTimer();
			setPendingStep( null );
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
				if ( mountedRef.current && transitionSeqRef.current === seq ) {
					setSlotGrid( refreshed );
				}
			} catch ( refreshErr ) {
				// Keep original hold error banner cleanly.
			}
		} finally {
			endTransition( seq );
		}
	};

	const handleChangeSlot = async () => {
		const seq = beginTransition( STEP_STATES.SLOT_SELECTION );
		try {
			await releaseCurrentHoldSafely( 'change_selection' );
			if ( selectedDoctor && selectedService ) {
				const grid = await api.fetchSlots(
					selectedDoctor.doctorId,
					selectedService.serviceId
				);
				if (
					! mountedRef.current ||
					transitionSeqRef.current !== seq
				) {
					return;
				}
				setSlotGrid( grid );
			}
			setStepState( STEP_STATES.SLOT_SELECTION );
		} finally {
			endTransition( seq );
		}
	};

	const handleEditService = async () => {
		if ( ! activeHold ) {
			clearErrors();
			setStepState( STEP_STATES.SERVICE_SELECTION );
			return;
		}
		const seq = beginTransition( STEP_STATES.SERVICE_SELECTION );
		try {
			await releaseCurrentHoldSafely( 'change_service' );
			if ( mountedRef.current && transitionSeqRef.current === seq ) {
				setStepState( STEP_STATES.SERVICE_SELECTION );
			}
		} finally {
			endTransition( seq );
		}
	};

	const handleEditDoctor = async () => {
		if ( ! activeHold ) {
			clearErrors();
			setStepState( STEP_STATES.DOCTOR_SELECTION );
			return;
		}
		const seq = beginTransition( STEP_STATES.DOCTOR_SELECTION );
		try {
			await releaseCurrentHoldSafely( 'change_doctor' );
			if ( mountedRef.current && transitionSeqRef.current === seq ) {
				setStepState( STEP_STATES.DOCTOR_SELECTION );
			}
		} finally {
			endTransition( seq );
		}
	};

	const handleEditPatient = () => {
		clearErrors();
		setStepState( STEP_STATES.DETAILS );
	};

	const handleCancelBooking = async () => {
		if ( ! activeHold ) {
			clearErrors();
			setSelectedDoctor( null );
			setSelectedService( null );
			setSlotGrid( null );
			setSelectedDate( '' );
			setDetails( EMPTY_DETAILS );
			setTermsAccepted( false );
			setStepState( STEP_STATES.SERVICE_SELECTION );
			return;
		}
		const seq = beginTransition( STEP_STATES.SERVICE_SELECTION );
		try {
			await releaseCurrentHoldSafely( 'cancel' );
			if ( ! mountedRef.current || transitionSeqRef.current !== seq ) {
				return;
			}
			setSelectedDoctor( null );
			setSelectedService( null );
			setSlotGrid( null );
			setSelectedDate( '' );
			setDetails( EMPTY_DETAILS );
			setTermsAccepted( false );
			setStepState( STEP_STATES.SERVICE_SELECTION );
		} finally {
			endTransition( seq );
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

		if ( captcha ) {
			setStepState( STEP_STATES.TERMS_CAPTCHA );
			return;
		}

		const seq = beginTransition( STEP_STATES.TERMS_CAPTCHA );
		try {
			await loadCaptchaChallenge( locale );
			if ( mountedRef.current && transitionSeqRef.current === seq ) {
				setStepState( STEP_STATES.TERMS_CAPTCHA );
			}
		} catch ( err ) {
			if ( ! mountedRef.current || transitionSeqRef.current !== seq ) {
				return;
			}
			if ( UNAVAILABLE_CODES.includes( err.code ) ) {
				setUnavailableNotice( err.message || copy.unavailableDefault );
				setStepState( STEP_STATES.UNAVAILABLE );
			} else {
				setErrorBanner( err.message || '' );
				focusErrorSummary();
			}
		} finally {
			endTransition( seq );
		}
	};

	const handleTermsCaptchaSubmit = ( event ) => {
		event.preventDefault();
		clearErrors();

		const errs = {};
		if ( ! termsAccepted ) {
			errs.terms_accepted = copy.errTermsRequired;
		}
		const normalizedCaptcha =
			normalizeDigitsToAscii( captchaAnswer ).trim();
		if ( normalizedCaptcha === '' ) {
			errs.captcha = copy.errCaptchaRequired;
		} else if ( ! /^\d+$/.test( normalizedCaptcha ) ) {
			errs.captcha = copy.errCaptchaInvalidFormat;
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
		const seq = beginTransition( STEP_STATES.SLOT_SELECTION );
		try {
			if ( selectedDoctor && selectedService ) {
				const grid = await api.fetchSlots(
					selectedDoctor.doctorId,
					selectedService.serviceId
				);
				if (
					! mountedRef.current ||
					transitionSeqRef.current !== seq
				) {
					return;
				}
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
			if ( ! mountedRef.current || transitionSeqRef.current !== seq ) {
				return;
			}
			if ( UNAVAILABLE_CODES.includes( err.code ) ) {
				setUnavailableNotice( err.message || copy.unavailableDefault );
				setStepState( STEP_STATES.UNAVAILABLE );
			} else {
				setErrorBanner( err.message || '' );
				setStepState( STEP_STATES.SERVICE_SELECTION );
			}
		} finally {
			endTransition( seq );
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

	const renderSummaryCard = ( title, items, editLabel, onEdit ) =>
		createElement(
			'article',
			{ className: 'mc-public-summary-card' },
			createElement(
				'div',
				{ className: 'mc-public-summary-card-header' },
				createElement( 'h3', {}, title ),
				createElement(
					'button',
					{
						type: 'button',
						className: 'mc-public-summary-edit',
						onClick: onEdit,
						disabled: busy,
					},
					editLabel
				)
			),
			items.length === 1
				? createElement(
						'p',
						{ className: 'mc-public-summary-value' },
						items[ 0 ].value || '—'
				  )
				: createElement(
						'dl',
						{},
						...items.flatMap( ( item ) => [
							createElement(
								'dt',
								{ key: `${ item.key }-label` },
								item.label
							),
							createElement(
								'dd',
								{ key: `${ item.key }-value` },
								item.value || '—'
							),
						] )
				  )
		);

	let genderSummaryLabel = '';
	if ( details.gender === 'female' ) {
		genderSummaryLabel = copy.genderFemale;
	} else if ( details.gender === 'male' ) {
		genderSummaryLabel = copy.genderMale;
	}

	const patientSummaryItems = [
		{
			key: 'first-name',
			label: copy.summaryFirstName,
			value: details.firstName,
		},
		{
			key: 'last-name',
			label: copy.summaryLastName,
			value: details.lastName,
		},
		{
			key: 'mobile',
			label: copy.summaryMobile,
			value: details.mobile
				? createElement( 'bdi', { dir: 'ltr' }, details.mobile )
				: '',
		},
		{ key: 'age', label: copy.summaryAge, value: details.age },
		{
			key: 'gender',
			label: copy.summaryGender,
			value: genderSummaryLabel,
		},
		...( Array.isArray( selectedService?.extras )
			? selectedService.extras
					.filter( ( extra ) => details.extras?.[ extra.key ] )
					.map( ( extra ) => ( {
						key: `extra-${ extra.key }`,
						label: getLocalizedName( extra.labels, locale ),
						value: details.extras[ extra.key ],
					} ) )
			: [] ),
	];

	const stepOrder = [
		{ id: STEP_STATES.SERVICE_SELECTION, label: copy.progressService },
		{ id: STEP_STATES.DOCTOR_SELECTION, label: copy.progressDoctor },
		{ id: STEP_STATES.SLOT_SELECTION, label: copy.progressTime },
		{ id: STEP_STATES.DETAILS, label: copy.progressPatient },
		{ id: STEP_STATES.TERMS_CAPTCHA, label: copy.progressVerify },
		{ id: STEP_STATES.SUMMARY, label: copy.progressSummary },
	];

	const isCompleteState =
		stepState === STEP_STATES.BOOKED ||
		stepState === STEP_STATES.BOOKED_NEEDS_REVIEW;
	const progressState =
		stepState === STEP_STATES.SUBMITTING ? STEP_STATES.SUMMARY : stepState;
	const activeIdx = isCompleteState
		? stepOrder.length
		: stepOrder.findIndex( ( item ) => item.id === progressState );
	const showProgress =
		activeIdx >= 0 &&
		stepState !== STEP_STATES.LOADING &&
		stepState !== STEP_STATES.UNAVAILABLE &&
		stepState !== STEP_STATES.SLOT_LOST &&
		stepState !== STEP_STATES.RETRY;
	const allFieldErrorMessages = Object.values( fieldErrors );
	const getSkeletonMessage = ( variant ) => {
		if ( variant === STEP_STATES.DOCTOR_SELECTION ) {
			return copy.loadingDoctors;
		}
		if ( variant === STEP_STATES.SLOT_SELECTION ) {
			return copy.loadingSlots;
		}
		if ( variant === STEP_STATES.DETAILS ) {
			return copy.holdingSlot;
		}
		if ( variant === STEP_STATES.TERMS_CAPTCHA ) {
			return copy.loadingVerification;
		}
		return copy.loading;
	};
	const resolveTimezoneDisplay = useCallback(
		( tz ) => formatTimezoneLabel( tz, siteTimezone, siteTimezoneLabel ),
		[ siteTimezone, siteTimezoneLabel ]
	);

	const showHoldBanner =
		activeHold &&
		pendingStep !== STEP_STATES.SERVICE_SELECTION &&
		pendingStep !== STEP_STATES.DOCTOR_SELECTION &&
		pendingStep !== STEP_STATES.SLOT_SELECTION &&
		[
			STEP_STATES.DETAILS,
			STEP_STATES.TERMS_CAPTCHA,
			STEP_STATES.SUMMARY,
			STEP_STATES.SUBMITTING,
		].includes( stepState );
	const showPendingSkeleton =
		stepState !== STEP_STATES.LOADING && pendingStep !== null;
	const busyState = busy || stepState === STEP_STATES.SUBMITTING;

	const renderHeader = () =>
		createElement(
			'header',
			{ className: 'mc-public-clinic-header' },
			createElement(
				'span',
				{ className: 'mc-public-online-badge' },
				createElement( 'span', {
					className: 'mc-public-online-dot',
					'aria-hidden': 'true',
				} ),
				copy.onlineBookingLabel
			),
			createElement(
				'div',
				{ className: 'mc-public-clinic-identity' },
				createElement( 'strong', {}, copy.clinicName ),
				createElement( 'span', {}, copy.clinicSubtitle )
			),
			createElement(
				'span',
				{ className: 'mc-public-clinic-mark', 'aria-hidden': 'true' },
				createElement( 'img', { src: clinicMark, alt: '' } )
			)
		);

	const renderProgress = () =>
		showProgress
			? createElement(
					'ol',
					{
						className: 'mc-public-steps',
						'aria-label': copy.stepsTitle,
					},
					stepOrder.map( ( item, index ) => {
						const complete = index < activeIdx;
						const current = index === activeIdx;
						return createElement(
							'li',
							{
								key: item.id,
								className: [
									'mc-public-step-item',
									current ? 'is-active' : '',
									complete ? 'is-done' : '',
								]
									.filter( Boolean )
									.join( ' ' ),
								'aria-current': current ? 'step' : undefined,
								'aria-label': complete
									? `${ item.label }: ${ copy.stepComplete }`
									: undefined,
							},
							createElement(
								'span',
								{
									className: 'mc-public-step-number',
									'aria-hidden': 'true',
								},
								complete
									? createElement( 'img', {
											src: stepCheck,
											alt: '',
									  } )
									: formatNumericDisplay( index + 1, locale )
							),
							createElement(
								'span',
								{ className: 'mc-public-step-label' },
								item.label
							),
							createElement( 'span', {
								className: 'mc-public-step-segment',
								'aria-hidden': 'true',
							} )
						);
					} )
			  )
			: null;

	const footerActions = () => {
		const makeButton = ( {
			label,
			primary = false,
			onClick,
			form,
			type = 'button',
			disabled = busyState,
			icon,
		} ) => {
			const iconElement = icon
				? createElement( 'img', {
						src: icon,
						alt: '',
						'aria-hidden': 'true',
						className: primary
							? 'mc-public-action-arrow is-forward'
							: 'mc-public-action-arrow is-back',
				  } )
				: null;
			return createElement(
				'button',
				{
					key: `${ primary ? 'primary' : 'secondary' }-${ label }`,
					type,
					className: `mc-public-btn mc-public-footer-btn ${
						primary
							? 'mc-public-btn-primary'
							: 'mc-public-btn-secondary'
					}`,
					disabled,
					onClick,
					form,
				},
				...( dir === 'rtl'
					? [ iconElement, label ]
					: [ label, iconElement ] )
			);
		};

		const actions = [];
		const makeBackButton = ( label, onClick ) =>
			makeButton( { label, onClick, icon: backArrow } );
		const makePrimaryButton = ( label, options = {} ) =>
			makeButton( {
				label,
				primary: true,
				icon: continueArrow,
				...options,
			} );

		if ( stepState === STEP_STATES.DOCTOR_SELECTION ) {
			actions.push(
				makeBackButton( copy.changeService, () => {
					clearErrors();
					setStepState( STEP_STATES.SERVICE_SELECTION );
				} )
			);
		} else if ( stepState === STEP_STATES.SLOT_SELECTION ) {
			actions.push(
				makeBackButton( copy.changeDoctor, () => {
					clearErrors();
					setStepState( STEP_STATES.DOCTOR_SELECTION );
				} )
			);
		} else if ( stepState === STEP_STATES.DETAILS ) {
			actions.push( makeBackButton( copy.changeSlot, handleChangeSlot ) );
			actions.push(
				makePrimaryButton( copy.continueBtn, {
					type: 'submit',
					form: detailsFormId,
				} )
			);
		} else if ( stepState === STEP_STATES.TERMS_CAPTCHA ) {
			actions.push(
				makeBackButton( copy.backBtn, () => {
					clearErrors();
					setStepState( STEP_STATES.DETAILS );
				} )
			);
			actions.push(
				makePrimaryButton( copy.continueBtn, {
					type: 'submit',
					form: termsFormId,
				} )
			);
		} else if (
			stepState === STEP_STATES.SUMMARY ||
			stepState === STEP_STATES.SUBMITTING
		) {
			actions.push(
				makeBackButton( copy.backBtn, () => {
					clearErrors();
					setStepState( STEP_STATES.TERMS_CAPTCHA );
				} )
			);
			actions.push(
				makePrimaryButton(
					stepState === STEP_STATES.SUBMITTING
						? copy.submittingBooking
						: copy.submitBooking,
					{
						primary: true,
						disabled: busyState,
						onClick: handleFinalBookingSubmit,
					}
				)
			);
		} else if ( isCompleteState ) {
			actions.push(
				makePrimaryButton( copy.startNewBooking, {
					onClick: resetCompleteFlow,
				} )
			);
		} else if ( stepState === STEP_STATES.SLOT_LOST ) {
			actions.push(
				makePrimaryButton( copy.returnToSlots, {
					disabled: busy,
					onClick: returnToSlotSelection,
				} )
			);
		} else if ( stepState === STEP_STATES.RETRY ) {
			actions.push(
				makePrimaryButton( copy.recheckSlots, {
					disabled: busy,
					onClick: returnToSlotSelection,
				} )
			);
		} else if ( stepState === STEP_STATES.UNAVAILABLE ) {
			actions.push(
				makePrimaryButton( copy.tryAgain, {
					disabled: busy,
					onClick: initializeFlow,
				} )
			);
		}

		return actions;
	};

	const renderFooter = () =>
		stepState === STEP_STATES.LOADING
			? null
			: createElement(
					'footer',
					{ className: 'mc-public-footer' },
					createElement(
						'div',
						{ className: 'mc-public-footer-actions' },
						footerActions()
					),
					createElement(
						'p',
						{ className: 'mc-public-privacy-note' },
						createElement( 'span', {}, copy.privacyNote ),
						createElement( 'img', {
							src: privacyLock,
							alt: '',
							'aria-hidden': 'true',
						} )
					)
			  );

	const renderCardThumbnail = ( thumbnailUrl ) => {
		const validUrl =
			typeof thumbnailUrl === 'string' &&
			thumbnailUrl.trim() !== '' &&
			! failedThumbnailUrls[ thumbnailUrl ];

		if ( validUrl ) {
			return createElement( 'img', {
				className: 'mc-public-card-thumb',
				src: thumbnailUrl,
				alt: '',
				loading: 'lazy',
				decoding: 'async',
				onError: () =>
					setFailedThumbnailUrls( ( prev ) =>
						prev[ thumbnailUrl ]
							? prev
							: { ...prev, [ thumbnailUrl ]: true }
					),
			} );
		}

		return createElement( 'span', {
			className: 'mc-public-card-thumb mc-public-card-thumb-placeholder',
			'aria-hidden': 'true',
		} );
	};

	const serviceCards = services.map( ( svc ) => {
		const eligibility = [
			formatGenderRuleText( svc.genderRule, copy ),
			formatAgeRangeText( svc, locale, copy ),
		]
			.filter( Boolean )
			.join( ' · ' );

		return createElement(
			'button',
			{
				key: svc.serviceId,
				type: 'button',
				className: [
					'mc-public-card-btn',
					selectedService?.serviceId === svc.serviceId
						? 'is-selected'
						: '',
					eligibility ? 'has-meta' : '',
				]
					.filter( Boolean )
					.join( ' ' ),
				disabled: busy,
				'aria-pressed': selectedService?.serviceId === svc.serviceId,
				onClick: () => handleSelectService( svc ),
			},
			createElement(
				'span',
				{
					className: 'mc-public-card-indicator',
					'aria-hidden': 'true',
				},
				createElement( 'span', {} )
			),
			renderCardThumbnail( svc.thumbnailUrl ),
			createElement(
				'strong',
				{ className: 'mc-public-card-title' },
				getLocalizedName( svc.names, locale )
			),
			eligibility
				? createElement(
						'span',
						{ className: 'mc-public-card-meta' },
						eligibility
				  )
				: null
		);
	} );

	const doctorCards = doctors.map( ( doc ) =>
		createElement(
			'button',
			{
				key: doc.doctorId,
				type: 'button',
				className: `mc-public-card-btn${
					selectedDoctor?.doctorId === doc.doctorId
						? ' is-selected'
						: ''
				}`,
				disabled: busy,
				'aria-pressed': selectedDoctor?.doctorId === doc.doctorId,
				onClick: () => handleSelectDoctor( doc ),
			},
			createElement(
				'span',
				{
					className: 'mc-public-card-indicator',
					'aria-hidden': 'true',
				},
				createElement( 'span', {} )
			),
			renderCardThumbnail( doc.thumbnailUrl ),
			createElement(
				'strong',
				{ className: 'mc-public-card-title' },
				getLocalizedName( doc.names, locale )
			)
		)
	);

	let captchaPromptElement = null;
	if ( refreshingCaptcha ) {
		captchaPromptElement = createElement( CaptchaPromptSkeleton, {
			label: copy.loadingVerification,
		} );
	} else if ( captcha ) {
		captchaPromptElement = createElement(
			'div',
			{
				className: 'mc-public-captcha-prompt',
				id: captchaPromptId,
				dir: 'ltr',
				role: 'status',
				'aria-live': 'polite',
			},
			captcha.prompt
		);
	}

	return createElement(
		'div',
		{
			className: 'mc-public-booking-root',
			lang: locale,
			dir,
			'data-step-state': stepState,
		},
		renderHeader(),
		renderProgress(),
		createElement(
			'main',
			{ className: 'mc-public-body' },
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
						errorBanner
							? createElement( 'p', {}, errorBanner )
							: null,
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
						timezoneLabel: resolveTimezoneDisplay(
							activeHold.siteTimezone
						),
						busy: busy || stepState === STEP_STATES.SUBMITTING,
						onCancel: handleCancelBooking,
				  } )
				: null,
			stepState === STEP_STATES.LOADING
				? createElement( StepSkeleton, {
						variant: STEP_STATES.SERVICE_SELECTION,
						message: copy.loading,
						isInitial: true,
				  } )
				: null,
			showPendingSkeleton
				? createElement( StepSkeleton, {
						variant: pendingStep,
						message: getSkeletonMessage( pendingStep ),
						showHoldPlaceholder:
							pendingStep === STEP_STATES.DETAILS && ! activeHold,
				  } )
				: null,
			! showPendingSkeleton && stepState === STEP_STATES.UNAVAILABLE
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
			! showPendingSkeleton && stepState === STEP_STATES.SERVICE_SELECTION
				? createElement(
						'section',
						{},
						createElement(
							'h2',
							{
								id: `${ formInstanceId.current }-service-heading`,
							},
							copy.chooseServiceTitle
						),
						services.length === 0
							? createElement( 'p', {}, copy.noServices )
							: createElement(
									'div',
									{
										className: 'mc-public-cards',
										role: 'group',
										'aria-labelledby': `${ formInstanceId.current }-service-heading`,
										'aria-busy': busy,
									},
									serviceCards
							  )
				  )
				: null,
			! showPendingSkeleton && stepState === STEP_STATES.DOCTOR_SELECTION
				? createElement(
						'section',
						{},
						createElement(
							'h2',
							{
								id: `${ formInstanceId.current }-doctor-heading`,
							},
							copy.chooseDoctorTitle
						),
						doctors.length === 0
							? createElement( 'p', {}, copy.noDoctors )
							: createElement(
									'div',
									{
										className: 'mc-public-cards',
										role: 'group',
										'aria-labelledby': `${ formInstanceId.current }-doctor-heading`,
										'aria-busy': busy,
									},
									doctorCards
							  )
				  )
				: null,
			! showPendingSkeleton && stepState === STEP_STATES.SLOT_SELECTION
				? createElement(
						'section',
						{},
						createElement( 'h2', {}, copy.chooseSlotTitle ),
						slotGrid
							? createElement( BookingSlotGrid, {
									grid: slotGrid,
									selectedDate,
									locale,
									copy,
									doctorName: getLocalizedName(
										selectedDoctor?.names,
										locale
									),
									timezoneLabel: resolveTimezoneDisplay(
										slotGrid.siteTimezone
									),
									busy,
									onSelectDate: handleSelectDate,
									onSelectSlot: handleSelectSlot,
							  } )
							: null
				  )
				: null,
			! showPendingSkeleton && stepState === STEP_STATES.DETAILS
				? createElement(
						'section',
						{},
						createElement( 'h2', {}, copy.detailsTitle ),
						createElement(
							'form',
							{
								id: detailsFormId,
								className: 'mc-public-details-grid',
								onSubmit: handleDetailsSubmit,
								noValidate: true,
							},
							createElement(
								'div',
								{
									className:
										'mc-public-form-row mc-public-field-first-name',
								},
								createElement(
									'label',
									{ htmlFor: detailsFieldIds.firstName },
									`${ copy.firstName } (${ copy.requiredBadge })`
								),
								createElement( 'input', {
									id: detailsFieldIds.firstName,
									type: 'text',
									autoComplete: 'given-name',
									required: true,
									className: 'mc-public-input',
									value: details.firstName,
									'aria-invalid': fieldErrors.first_name
										? 'true'
										: 'false',
									'aria-describedby': fieldErrors.first_name
										? detailsErrorIds.firstName
										: undefined,
									onChange: ( e ) =>
										setDetails( {
											...details,
											firstName: e.target.value,
										} ),
								} ),
								fieldErrors.first_name
									? createElement(
											'div',
											{
												id: detailsErrorIds.firstName,
												className:
													'mc-public-field-error',
											},
											fieldErrors.first_name
									  )
									: null
							),
							createElement(
								'div',
								{
									className:
										'mc-public-form-row mc-public-field-last-name',
								},
								createElement(
									'label',
									{ htmlFor: detailsFieldIds.lastName },
									`${ copy.lastName } (${ copy.requiredBadge })`
								),
								createElement( 'input', {
									id: detailsFieldIds.lastName,
									type: 'text',
									autoComplete: 'family-name',
									required: true,
									className: 'mc-public-input',
									value: details.lastName,
									'aria-invalid': fieldErrors.last_name
										? 'true'
										: 'false',
									'aria-describedby': fieldErrors.last_name
										? detailsErrorIds.lastName
										: undefined,
									onChange: ( e ) =>
										setDetails( {
											...details,
											lastName: e.target.value,
										} ),
								} ),
								fieldErrors.last_name
									? createElement(
											'div',
											{
												id: detailsErrorIds.lastName,
												className:
													'mc-public-field-error',
											},
											fieldErrors.last_name
									  )
									: null
							),
							createElement(
								'div',
								{
									className:
										'mc-public-form-row mc-public-field-age',
								},
								createElement(
									'label',
									{ htmlFor: detailsFieldIds.age },
									`${ copy.age } (${ copy.requiredBadge })`
								),
								createElement( 'input', {
									id: detailsFieldIds.age,
									type: 'text',
									inputMode: 'numeric',
									required: true,
									className: 'mc-public-input',
									value: details.age,
									'aria-invalid': fieldErrors.age
										? 'true'
										: 'false',
									'aria-describedby': fieldErrors.age
										? detailsErrorIds.age
										: undefined,
									onChange: ( e ) =>
										setDetails( {
											...details,
											age: e.target.value,
										} ),
								} ),
								fieldErrors.age
									? createElement(
											'div',
											{
												id: detailsErrorIds.age,
												className:
													'mc-public-field-error',
											},
											fieldErrors.age
									  )
									: null
							),
							createElement(
								'div',
								{
									className:
										'mc-public-form-row mc-public-field-mobile',
								},
								createElement(
									'label',
									{ htmlFor: detailsFieldIds.mobile },
									`${ copy.mobile } (${ copy.requiredBadge })`
								),
								createElement( 'input', {
									id: detailsFieldIds.mobile,
									type: 'tel',
									dir: 'ltr',
									autoComplete: 'tel',
									required: true,
									className: 'mc-public-input',
									value: details.mobile,
									'aria-invalid': fieldErrors.mobile
										? 'true'
										: 'false',
									'aria-describedby': [
										`${ formInstanceId.current }-hint-mobile`,
										fieldErrors.mobile
											? detailsErrorIds.mobile
											: '',
									]
										.filter( Boolean )
										.join( ' ' ),
									onChange: ( e ) =>
										setDetails( {
											...details,
											mobile: e.target.value,
										} ),
								} ),
								createElement(
									'span',
									{
										id: `${ formInstanceId.current }-hint-mobile`,
										className: 'mc-public-field-hint',
									},
									`${ copy.mobileHintPrefix } `,
									createElement(
										'bdi',
										{ dir: 'ltr' },
										'+989121234567'
									),
									` ${ copy.mobileHintOr } `,
									createElement(
										'bdi',
										{ dir: 'ltr' },
										'09121234567'
									)
								),
								fieldErrors.mobile
									? createElement(
											'div',
											{
												id: detailsErrorIds.mobile,
												className:
													'mc-public-field-error',
											},
											fieldErrors.mobile
									  )
									: null
							),
							createElement(
								'div',
								{
									className:
										'mc-public-form-row mc-public-field-gender',
								},
								createElement(
									'label',
									{ htmlFor: detailsFieldIds.gender },
									`${ copy.gender } (${ copy.requiredBadge })`
								),
								createElement(
									'select',
									{
										id: detailsFieldIds.gender,
										className: 'mc-public-input',
										required: true,
										value: details.gender,
										'aria-invalid': fieldErrors.gender
											? 'true'
											: 'false',
										'aria-describedby': fieldErrors.gender
											? detailsErrorIds.gender
											: undefined,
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
											{
												id: detailsErrorIds.gender,
												className:
													'mc-public-field-error',
											},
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
												className:
													'mc-public-form-row mc-public-field-extra',
											},
											createElement(
												'label',
												{
													htmlFor: `${ formInstanceId.current }-extra-${ extra.key }`,
												},
												getLocalizedName(
													extra.labels,
													locale
												),
												extra.required
													? ` (${ copy.requiredBadge })`
													: ` (${ copy.optionalBadge })`
											),
											createElement( 'input', {
												id: `${ formInstanceId.current }-extra-${ extra.key }`,
												type: 'text',
												required:
													extra.required === true,
												className: 'mc-public-input',
												'aria-invalid': fieldErrors[
													`extras.${ extra.key }`
												]
													? 'true'
													: 'false',
												'aria-describedby': fieldErrors[
													`extras.${ extra.key }`
												]
													? `${ formInstanceId.current }-error-extra-${ extra.key }`
													: undefined,
												value:
													details.extras[
														extra.key
													] || '',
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
											fieldErrors[
												`extras.${ extra.key }`
											]
												? createElement(
														'div',
														{
															className:
																'mc-public-field-error',
															id: `${ formInstanceId.current }-error-extra-${ extra.key }`,
														},
														fieldErrors[
															`extras.${ extra.key }`
														]
												  )
												: null
										)
								  )
								: null
						)
				  )
				: null,
			! showPendingSkeleton && stepState === STEP_STATES.TERMS_CAPTCHA
				? createElement(
						'section',
						{ className: 'mc-public-verification-section' },
						createElement(
							'h2',
							{
								id: `${ formInstanceId.current }-verification-heading`,
							},
							copy.termsCaptchaTitle
						),
						createElement(
							'form',
							{
								id: termsFormId,
								className: 'mc-public-verification-form',
								onSubmit: handleTermsCaptchaSubmit,
								noValidate: true,
								'aria-busy': busy,
							},
							createElement(
								'section',
								{
									className: 'mc-public-terms-panel',
									'aria-labelledby': `${ formInstanceId.current }-terms-heading`,
								},
								createElement(
									'h3',
									{
										id: `${ formInstanceId.current }-terms-heading`,
									},
									copy.termsHeading
								),
								createElement(
									'div',
									{
										className: 'mc-public-terms-box',
										tabIndex: 0,
									},
									termsMap[ locale ] || copy.noTermsConfigured
								)
							),
							createElement(
								'div',
								{ className: 'mc-public-terms-acceptance' },
								createElement( 'input', {
									id: termsCheckboxId,
									type: 'checkbox',
									checked: termsAccepted,
									required: true,
									'aria-invalid': fieldErrors.terms_accepted
										? 'true'
										: 'false',
									'aria-describedby':
										fieldErrors.terms_accepted
											? termsErrorId
											: undefined,
									onChange: ( e ) =>
										setTermsAccepted( e.target.checked ),
								} ),
								createElement(
									'label',
									{ htmlFor: termsCheckboxId },
									copy.acceptTerms
								),
								fieldErrors.terms_accepted
									? createElement(
											'div',
											{
												id: termsErrorId,
												className:
													'mc-public-field-error',
											},
											fieldErrors.terms_accepted
									  )
									: null
							),
							createElement(
								'section',
								{
									className: 'mc-public-captcha-panel',
									'aria-labelledby': `${ formInstanceId.current }-captcha-instructions`,
								},
								createElement(
									'p',
									{
										id: `${ formInstanceId.current }-captcha-instructions`,
										className:
											'mc-public-captcha-instructions',
									},
									copy.captchaPromptLabel
								),
								captchaPromptElement,
								createElement(
									'button',
									{
										type: 'button',
										className:
											'mc-public-btn mc-public-btn-secondary mc-public-captcha-refresh',
										disabled: busy,
										onClick: async () => {
											setBusy( true );
											clearCaptchaTimer();
											setRefreshingCaptcha( false );
											captchaTimerRef.current =
												window.setTimeout( () => {
													captchaTimerRef.current =
														null;
													if ( mountedRef.current ) {
														setRefreshingCaptcha(
															true
														);
													}
												}, SKELETON_SHOW_DELAY_MS );
											try {
												await loadCaptchaChallenge(
													locale
												);
												setFieldErrors(
													( previous ) => {
														const next = {
															...previous,
														};
														delete next.captcha;
														return next;
													}
												);
												setErrorBanner( '' );
											} catch ( err ) {
												setErrorBanner(
													err.message || ''
												);
												focusErrorSummary();
											} finally {
												clearCaptchaTimer();
												if ( mountedRef.current ) {
													setRefreshingCaptcha(
														false
													);
													setBusy( false );
												}
											}
										},
									},
									copy.refreshCaptcha
								),
								createElement(
									'div',
									{
										className:
											'mc-public-form-row mc-public-captcha-answer-row',
									},
									createElement(
										'label',
										{ htmlFor: captchaAnswerId },
										copy.captchaAnswerLabel
									),
									createElement( 'input', {
										id: captchaAnswerId,
										type: 'text',
										inputMode: 'numeric',
										dir: 'ltr',
										autoComplete: 'off',
										required: true,
										className: 'mc-public-input',
										value: captchaAnswer,
										'aria-invalid': fieldErrors.captcha
											? 'true'
											: 'false',
										'aria-describedby': [
											`${ formInstanceId.current }-captcha-instructions`,
											captcha ? captchaPromptId : '',
											fieldErrors.captcha
												? captchaErrorId
												: '',
										]
											.filter( Boolean )
											.join( ' ' ),
										onChange: ( e ) =>
											setCaptchaAnswer( e.target.value ),
									} ),
									fieldErrors.captcha
										? createElement(
												'div',
												{
													id: captchaErrorId,
													className:
														'mc-public-field-error',
												},
												fieldErrors.captcha
										  )
										: null
								)
							)
						)
				  )
				: null,
			! showPendingSkeleton &&
				( stepState === STEP_STATES.SUMMARY ||
					stepState === STEP_STATES.SUBMITTING )
				? createElement(
						'section',
						{ className: 'mc-public-summary-section' },
						createElement( 'h2', {}, copy.summaryTitle ),
						createElement( 'p', {}, copy.summaryHint ),
						createElement(
							'div',
							{ className: 'mc-public-summary-cards' },
							renderSummaryCard(
								copy.summaryService,
								[
									{
										key: 'service',
										label: copy.summaryService,
										value: getLocalizedName(
											selectedService?.names,
											locale
										),
									},
								],
								copy.editService,
								handleEditService
							),
							renderSummaryCard(
								copy.summaryDoctor,
								[
									{
										key: 'doctor',
										label: copy.summaryDoctor,
										value: getLocalizedName(
											selectedDoctor?.names,
											locale
										),
									},
								],
								copy.editDoctor,
								handleEditDoctor
							),
							renderSummaryCard(
								copy.summaryAppointment,
								[
									{
										key: 'date',
										label: copy.summaryDate,
										value: formatCalendarDateWithWeekday(
											activeHold?.localDate,
											locale
										),
									},
									{
										key: 'time',
										label: copy.summaryTime,
										value: formatTime24h(
											activeHold?.localStartTime,
											locale
										),
									},
									{
										key: 'timezone',
										label: copy.summaryTimezone,
										value: resolveTimezoneDisplay(
											activeHold?.siteTimezone ||
												siteTimezone
										),
									},
								],
								copy.editAppointment,
								handleChangeSlot
							),
							renderSummaryCard(
								copy.summaryPatient,
								patientSummaryItems,
								copy.editPatient,
								handleEditPatient
							)
						)
				  )
				: null,
			! showPendingSkeleton &&
				( stepState === STEP_STATES.BOOKED ||
					stepState === STEP_STATES.BOOKED_NEEDS_REVIEW )
				? createElement(
						'section',
						{
							className:
								'mc-public-outcome mc-public-outcome-booked',
							role: 'status',
						},
						createElement( 'h2', {}, copy.bookedTitle ),
						createElement( 'p', {}, copy.bookedMessage )
				  )
				: null,
			! showPendingSkeleton && stepState === STEP_STATES.SLOT_LOST
				? createElement(
						'section',
						{
							className:
								'mc-public-outcome mc-public-outcome-lost',
							role: 'alert',
						},
						createElement( 'h2', {}, copy.slotLostTitle ),
						createElement( 'p', {}, copy.slotLostMessage )
				  )
				: null,
			! showPendingSkeleton && stepState === STEP_STATES.RETRY
				? createElement(
						'section',
						{
							className:
								'mc-public-outcome mc-public-outcome-retry',
							role: 'alert',
						},
						createElement( 'h2', {}, copy.retryTitle ),
						createElement( 'p', {}, copy.retryMessage )
				  )
				: null
		),
		renderFooter()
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
					siteTimezoneLabel: config.siteTimezoneLabel,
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
