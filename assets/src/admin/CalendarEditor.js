/**
 * Revisioned 30-day doctor calendar editor, private tab draft lifecycle, conflict rebase, and needs-review finalization UI (IMP-034).
 */
import {
	createElement,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { adminRequest, adminRequestWithMeta, getResponseHeader } from './api';
import {
	CALENDAR_LOCALES,
	buildCalendarWeeks,
	formatCalendarDate,
	formatCalendarDateWithWeekday,
	formatTime24h,
	getSlotStateLabel,
	getWeekdayHeaders,
	isRtlLocale,
} from './calendar-locale';
import { Notice } from './Notice';
import './calendar.css';

const TAB_STORAGE_PREFIX = 'mc_calendar_tab_draft:';

const slotCoord = ( localDate, localTime ) => `${ localDate }|${ localTime }`;

const readTabDraftStorage = ( doctorId ) => {
	try {
		const raw = window.sessionStorage?.getItem(
			`${ TAB_STORAGE_PREFIX }${ doctorId }`
		);
		return raw ? JSON.parse( raw ) : null;
	} catch ( storageError ) {
		return null;
	}
};

const writeTabDraftStorage = ( doctorId, payload ) => {
	try {
		window.sessionStorage?.setItem(
			`${ TAB_STORAGE_PREFIX }${ doctorId }`,
			JSON.stringify( payload )
		);
	} catch ( storageError ) {
		// Ignore storage quota/availability errors; HttpOnly cookie still binds same-session requests.
	}
};

const clearTabDraftStorage = ( doctorId ) => {
	try {
		window.sessionStorage?.removeItem(
			`${ TAB_STORAGE_PREFIX }${ doctorId }`
		);
	} catch ( storageError ) {
		// Ignore storage unavailability.
	}
};

const buildSelectionMapFromGrid = ( grid ) => {
	const map = {};
	for ( const slot of grid?.slots || [] ) {
		if ( slot.is_terminal_or_locked ) {
			continue;
		}
		map[ slotCoord( slot.local_date, slot.local_time ) ] = Boolean(
			slot.enabled
		);
	}
	return map;
};

const buildSelectionMapFromDraft = ( grid, draft ) => {
	const map = buildSelectionMapFromGrid( grid );
	for ( const entry of draft?.selection || [] ) {
		const key = slotCoord( entry.local_date, entry.local_time );
		if ( Object.prototype.hasOwnProperty.call( map, key ) ) {
			map[ key ] = Boolean( entry.enabled );
		}
	}
	return map;
};

const buildConfigurableSelectionsArray = ( grid, selectionMap ) => {
	const entries = [];
	const seen = new Set();
	for ( const slot of grid?.slots || [] ) {
		if ( slot.is_terminal_or_locked ) {
			continue;
		}
		const key = slotCoord( slot.local_date, slot.local_time );
		if ( seen.has( key ) ) {
			continue;
		}
		seen.add( key );
		entries.push( {
			local_date: slot.local_date,
			local_time: slot.local_time,
			enabled: Boolean( selectionMap[ key ] ),
		} );
	}
	entries.sort( ( a, b ) =>
		slotCoord( a.local_date, a.local_time ).localeCompare(
			slotCoord( b.local_date, b.local_time )
		)
	);
	return entries;
};

const computeIsDirty = ( grid, selectionMap ) => {
	for ( const slot of grid?.slots || [] ) {
		if ( slot.is_terminal_or_locked ) {
			continue;
		}
		const key = slotCoord( slot.local_date, slot.local_time );
		if ( Boolean( selectionMap[ key ] ) !== Boolean( slot.enabled ) ) {
			return true;
		}
	}
	return false;
};

export const CalendarEditor = ( {
	refreshToken = 0,
	initialLocale = 'fa',
	requestedTabNavigation = null,
	onConfirmTabNavigation,
	onCancelTabNavigation,
	onDirtyChange,
} ) => {
	const [ doctors, setDoctors ] = useState( [] );
	const [ selectedDoctorId, setSelectedDoctorId ] = useState( '' );
	const [ locale, setLocale ] = useState( initialLocale );
	const [ savedGrid, setSavedGrid ] = useState( null );
	const [ draft, setDraft ] = useState( null );
	const [ selectionMap, setSelectionMap ] = useState( {} );
	const [ staleDraft, setStaleDraft ] = useState( false );
	const [ conflictState, setConflictState ] = useState( null );
	const [ needsReviewSlots, setNeedsReviewSlots ] = useState( [] );
	const [ needsReviewDiagnostics, setNeedsReviewDiagnostics ] =
		useState( null );
	const [ pendingDoctorSwitch, setPendingDoctorSwitch ] = useState( null );
	const [ loading, setLoading ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );

	const savedGridRef = useRef( null );
	const draftRef = useRef( null );
	const tabSecretRef = useRef( null );
	const selectionMapRef = useRef( {} );
	const autosaveChainRef = useRef( Promise.resolve() );

	savedGridRef.current = savedGrid;
	selectionMapRef.current = selectionMap;

	const isDirty = useMemo(
		() => computeIsDirty( savedGrid, selectionMap ),
		[ savedGrid, selectionMap ]
	);

	useEffect( () => {
		onDirtyChange?.( isDirty );
	}, [ isDirty, onDirtyChange ] );

	useEffect( () => {
		if ( ! isDirty ) {
			return undefined;
		}
		const handleBeforeUnload = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', handleBeforeUnload );
		return () =>
			window.removeEventListener( 'beforeunload', handleBeforeUnload );
	}, [ isDirty ] );

	const buildDraftHeaders = ( extra = {} ) => {
		const headers = { ...extra };
		if ( tabSecretRef.current ) {
			headers[ 'X-MC-Draft-Tab-Secret' ] = tabSecretRef.current;
		}
		return headers;
	};

	const loadNeedsReview = useCallback( async ( doctorId ) => {
		if ( ! doctorId ) {
			setNeedsReviewSlots( [] );
			setNeedsReviewDiagnostics( null );
			return;
		}
		const [ listResult, diagResult ] = await Promise.all( [
			adminRequest( `/incidents/needs-review?doctor_id=${ doctorId }` ),
			adminRequest(
				`/incidents/needs-review/diagnostics?doctor_id=${ doctorId }`
			),
		] );
		setNeedsReviewSlots( listResult.slots || [] );
		setNeedsReviewDiagnostics( diagResult.diagnostics || null );
	}, [] );

	const loadDoctorWorkspace = useCallback(
		async ( doctorId ) => {
			if ( ! doctorId ) {
				setSavedGrid( null );
				setDraft( null );
				draftRef.current = null;
				tabSecretRef.current = null;
				setSelectionMap( {} );
				setStaleDraft( false );
				setConflictState( null );
				setNeedsReviewSlots( [] );
				setNeedsReviewDiagnostics( null );
				return;
			}

			setLoading( true );
			setError( '' );
			setConflictState( null );
			setStaleDraft( false );
			try {
				const stored = readTabDraftStorage( doctorId );
				const startHeaders = stored?.tabSecret
					? { 'X-MC-Draft-Tab-Secret': stored.tabSecret }
					: {};

				const [ startMeta ] = await Promise.all( [
					adminRequestWithMeta(
						`/doctors/${ doctorId }/drafts/start`,
						{
							method: 'POST',
							body: {},
							headers: startHeaders,
						}
					),
					loadNeedsReview( doctorId ),
				] );

				const payload = startMeta.data;
				const mintedSecret = getResponseHeader(
					startMeta.headers,
					'X-MC-Draft-Tab-Secret'
				);
				const effectiveSecret =
					mintedSecret || stored?.tabSecret || null;

				if ( effectiveSecret ) {
					writeTabDraftStorage( doctorId, {
						draftId: payload.draft.draft_id,
						tabSecret: effectiveSecret,
					} );
				}

				tabSecretRef.current = effectiveSecret;
				draftRef.current = payload.draft;
				savedGridRef.current = payload.calendar;
				setDraft( payload.draft );
				setSavedGrid( payload.calendar );

				const initialMap = payload.resumed
					? buildSelectionMapFromDraft(
							payload.calendar,
							payload.draft
					  )
					: buildSelectionMapFromGrid( payload.calendar );

				selectionMapRef.current = initialMap;
				setSelectionMap( initialMap );
				setStaleDraft( Boolean( payload.resumed && payload.is_stale ) );

				if ( payload.resumed && payload.is_stale ) {
					setConflictState( {
						message:
							'Resumed private draft is based on an older revision. Reloaded saved calendar is displayed; rebase or discard your draft before saving.',
						current_revision: payload.calendar.revision,
						current_scheduling_revision:
							payload.calendar.scheduling_revision,
						base_revision: payload.draft.base_revision,
						base_scheduling_revision:
							payload.draft.base_scheduling_revision,
					} );
				} else if (
					payload.resumed &&
					computeIsDirty( payload.calendar, initialMap )
				) {
					setNotice(
						'Resumed your private unsaved draft for this browser tab. Public availability remains on the last saved state until you save.'
					);
				}
			} catch ( loadError ) {
				setSavedGrid( null );
				setDraft( null );
				draftRef.current = null;
				setError( loadError.message );
			} finally {
				setLoading( false );
			}
		},
		[ loadNeedsReview ]
	);

	const loadDoctors = useCallback( async () => {
		try {
			const result = await adminRequest( '/doctors' );
			const list = result.doctors || [];
			setDoctors( list );
			setSelectedDoctorId( ( prev ) => {
				if ( prev && list.some( ( doc ) => doc.doctor_id === prev ) ) {
					return prev;
				}
				return list[ 0 ]?.doctor_id || '';
			} );
		} catch ( loadError ) {
			setError( loadError.message );
		}
	}, [] );

	useEffect( () => {
		loadDoctors();
	}, [ loadDoctors, refreshToken ] );

	useEffect( () => {
		loadDoctorWorkspace( selectedDoctorId );
	}, [ selectedDoctorId, refreshToken, loadDoctorWorkspace ] );

	const persistDraftSnapshot = ( doctorId, nextSelectionMap ) => {
		autosaveChainRef.current = autosaveChainRef.current
			.then( async () => {
				const currentGrid = savedGridRef.current;
				if ( ! currentGrid || ! doctorId ) {
					return;
				}

				if ( ! draftRef.current ) {
					const stored = readTabDraftStorage( doctorId );
					const startMeta = await adminRequestWithMeta(
						`/doctors/${ doctorId }/drafts/start`,
						{
							method: 'POST',
							body: {},
							headers: stored?.tabSecret
								? { 'X-MC-Draft-Tab-Secret': stored.tabSecret }
								: {},
						}
					);
					const mintedSecret = getResponseHeader(
						startMeta.headers,
						'X-MC-Draft-Tab-Secret'
					);
					const secret = mintedSecret || stored?.tabSecret || null;
					tabSecretRef.current = secret;
					draftRef.current = startMeta.data.draft;
					setDraft( startMeta.data.draft );
					if ( secret ) {
						writeTabDraftStorage( doctorId, {
							draftId: startMeta.data.draft.draft_id,
							tabSecret: secret,
						} );
					}
				}

				const activeDraft = draftRef.current;
				const selection = buildConfigurableSelectionsArray(
					currentGrid,
					nextSelectionMap
				);
				const { data } = await adminRequestWithMeta(
					`/drafts/${ activeDraft.draft_id }`,
					{
						method: 'PUT',
						body: { selection },
						headers: buildDraftHeaders( {
							'If-Match': `"${ activeDraft.draft_revision }"`,
						} ),
					}
				);

				draftRef.current = data.draft;
				setDraft( data.draft );
			} )
			.catch( ( autosaveError ) => {
				setError( autosaveError.message );
			} );
	};

	const toggleSlot = ( slot ) => {
		if (
			slot.is_terminal_or_locked ||
			conflictState ||
			staleDraft ||
			busy ||
			loading
		) {
			return;
		}
		setError( '' );
		setNotice( '' );
		const key = slotCoord( slot.local_date, slot.local_time );
		const nextMap = {
			...selectionMapRef.current,
			[ key ]: ! selectionMapRef.current[ key ],
		};
		selectionMapRef.current = nextMap;
		setSelectionMap( nextMap );
		persistDraftSnapshot( selectedDoctorId, nextMap );
	};

	const saveCalendar = async () => {
		if ( ! savedGrid || ! selectedDoctorId || busy ) {
			return;
		}
		setError( '' );
		setNotice( '' );
		setBusy( true );
		try {
			await autosaveChainRef.current;

			const activeDraft = draftRef.current;
			const baseRevision = activeDraft
				? activeDraft.base_revision
				: savedGrid.revision;
			const baseSchedulingRevision = activeDraft
				? activeDraft.base_scheduling_revision
				: savedGrid.scheduling_revision;

			const payload = {
				selections: buildConfigurableSelectionsArray(
					savedGrid,
					selectionMapRef.current
				),
				base_revision: baseRevision,
				base_scheduling_revision: baseSchedulingRevision,
			};

			if ( activeDraft && tabSecretRef.current ) {
				payload.draft_id = activeDraft.draft_id;
				payload.tab_nonce = tabSecretRef.current;
			}

			const result = await adminRequest(
				`/doctors/${ selectedDoctorId }/calendar`,
				'PUT',
				payload
			);

			clearTabDraftStorage( selectedDoctorId );
			draftRef.current = null;
			tabSecretRef.current = null;
			setDraft( null );
			setConflictState( null );
			setStaleDraft( false );
			savedGridRef.current = result.calendar;
			setSavedGrid( result.calendar );

			const cleanMap = buildSelectionMapFromGrid( result.calendar );
			selectionMapRef.current = cleanMap;
			setSelectionMap( cleanMap );

			if ( result.changed ) {
				const holdsInvalidated =
					result.invalidation?.holds_deleted_count ?? 0;
				setNotice(
					`Calendar saved (revision ${ result.current_revision }). ${ holdsInvalidated } active hold(s) invalidated.`
				);
			} else {
				setNotice(
					`No availability changes to save (revision ${ result.current_revision }).`
				);
			}
		} catch ( saveError ) {
			if (
				saveError.status === 409 &&
				saveError.code === 'mc_calendar_conflict'
			) {
				const activeDraft = draftRef.current;
				setConflictState( {
					message: saveError.message,
					current_revision: saveError.data?.current_revision,
					current_scheduling_revision:
						saveError.data?.current_scheduling_revision,
					reload_path: saveError.data?.reload_path,
					base_revision: activeDraft
						? activeDraft.base_revision
						: savedGrid.revision,
					base_scheduling_revision: activeDraft
						? activeDraft.base_scheduling_revision
						: savedGrid.scheduling_revision,
				} );
				return;
			}
			setError( saveError.message );
		} finally {
			setBusy( false );
		}
	};

	const discardCurrentDraft = async () => {
		if ( ! selectedDoctorId ) {
			return;
		}
		await autosaveChainRef.current;
		const activeDraft = draftRef.current;
		if ( activeDraft && tabSecretRef.current ) {
			try {
				await adminRequestWithMeta(
					`/drafts/${ activeDraft.draft_id }`,
					{
						method: 'DELETE',
						headers: buildDraftHeaders(),
					}
				);
			} catch ( discardError ) {
				if ( discardError.status !== 404 ) {
					throw discardError;
				}
			}
		}
		clearTabDraftStorage( selectedDoctorId );
		draftRef.current = null;
		tabSecretRef.current = null;
		setDraft( null );
		setConflictState( null );
		setStaleDraft( false );
	};

	const handleReloadAndRebase = async () => {
		if ( ! selectedDoctorId ) {
			return;
		}
		setError( '' );
		setNotice( '' );
		setBusy( true );
		try {
			await autosaveChainRef.current;
			const latestResult = await adminRequest(
				`/doctors/${ selectedDoctorId }/calendar`
			);
			const latestGrid = latestResult.calendar;
			const rebasedMap = buildSelectionMapFromGrid( latestGrid );

			for ( const [ key, value ] of Object.entries(
				selectionMapRef.current
			) ) {
				if ( Object.prototype.hasOwnProperty.call( rebasedMap, key ) ) {
					rebasedMap[ key ] = Boolean( value );
				}
			}

			const rebasedSelection = buildConfigurableSelectionsArray(
				latestGrid,
				rebasedMap
			);

			if ( draftRef.current && tabSecretRef.current ) {
				const { data } = await adminRequestWithMeta(
					`/drafts/${ draftRef.current.draft_id }/rebase`,
					{
						method: 'POST',
						body: {
							selection: rebasedSelection,
							base_revision: latestGrid.revision,
							base_scheduling_revision:
								latestGrid.scheduling_revision,
						},
						headers: buildDraftHeaders( {
							'If-Match': `"${ draftRef.current.draft_revision }"`,
						} ),
					}
				);
				draftRef.current = data.draft;
				setDraft( data.draft );
			}

			savedGridRef.current = latestGrid;
			selectionMapRef.current = rebasedMap;
			setSavedGrid( latestGrid );
			setSelectionMap( rebasedMap );
			setConflictState( null );
			setStaleDraft( false );
			setNotice(
				`Reloaded latest saved calendar (revision ${ latestGrid.revision }) and rebased your draft.`
			);
		} catch ( rebaseError ) {
			setError( rebaseError.message );
		} finally {
			setBusy( false );
		}
	};

	const handleReloadAndDiscard = async () => {
		if ( ! selectedDoctorId ) {
			return;
		}
		setError( '' );
		setNotice( '' );
		setBusy( true );
		try {
			await discardCurrentDraft();
			await loadDoctorWorkspace( selectedDoctorId );
			setNotice(
				'Discarded stale draft and reloaded latest saved calendar.'
			);
		} catch ( discardError ) {
			setError( discardError.message );
		} finally {
			setBusy( false );
		}
	};

	const handleDoctorSelectChange = ( nextDoctorId ) => {
		if ( nextDoctorId === selectedDoctorId ) {
			return;
		}
		if ( isDirty ) {
			setPendingDoctorSwitch( nextDoctorId );
			return;
		}
		setNotice( '' );
		setSelectedDoctorId( nextDoctorId );
	};

	const resolveUnsavedPrompt = async ( action ) => {
		setError( '' );
		if ( action === 'stay' ) {
			setPendingDoctorSwitch( null );
			onCancelTabNavigation?.();
			return;
		}

		setBusy( true );
		try {
			if ( action === 'discard' ) {
				await discardCurrentDraft();
			}
			const nextDoctor = pendingDoctorSwitch;
			const nextTab = requestedTabNavigation;
			setPendingDoctorSwitch( null );

			if ( nextTab ) {
				onConfirmTabNavigation?.( nextTab );
			} else if ( nextDoctor !== null ) {
				setSelectedDoctorId( nextDoctor );
			}
		} catch ( navError ) {
			setError( navError.message );
		} finally {
			setBusy( false );
		}
	};

	const finalizeNeedsReviewSlot = async ( slot, targetState ) => {
		setError( '' );
		setNotice( '' );
		setBusy( true );
		try {
			await adminRequest(
				`/incidents/needs-review/${ slot.slot_id }/finalize`,
				'POST',
				{
					target_state: targetState,
					doctor_id: slot.doctor_id,
				}
			);
			await loadNeedsReview( selectedDoctorId );

			const latestResult = await adminRequest(
				`/doctors/${ selectedDoctorId }/calendar`
			);
			savedGridRef.current = latestResult.calendar;
			setSavedGrid( latestResult.calendar );

			if ( ! isDirty ) {
				const refreshedMap = buildSelectionMapFromGrid(
					latestResult.calendar
				);
				selectionMapRef.current = refreshedMap;
				setSelectionMap( refreshedMap );
				if ( draftRef.current && tabSecretRef.current ) {
					const { data } = await adminRequestWithMeta(
						`/drafts/${ draftRef.current.draft_id }/rebase`,
						{
							method: 'POST',
							body: {
								selection: buildConfigurableSelectionsArray(
									latestResult.calendar,
									refreshedMap
								),
								base_revision: latestResult.calendar.revision,
								base_scheduling_revision:
									latestResult.calendar.scheduling_revision,
							},
							headers: buildDraftHeaders( {
								'If-Match': `"${ draftRef.current.draft_revision }"`,
							} ),
						}
					);
					draftRef.current = data.draft;
					setDraft( data.draft );
				}
			} else if ( draftRef.current ) {
				setStaleDraft( true );
				setConflictState( {
					message:
						'A needs-review slot was finalized, incrementing the saved calendar revision. Rebase or discard your draft before saving.',
					current_revision: latestResult.calendar.revision,
					current_scheduling_revision:
						latestResult.calendar.scheduling_revision,
					base_revision: draftRef.current.base_revision,
					base_scheduling_revision:
						draftRef.current.base_scheduling_revision,
				} );
			}

			setNotice( `Needs-review slot finalized as ${ targetState }.` );
		} catch ( finalizeError ) {
			setError( finalizeError.message );
		} finally {
			setBusy( false );
		}
	};

	const slotsByDate = useMemo( () => {
		const grouped = {};
		for ( const slot of savedGrid?.slots || [] ) {
			if ( ! grouped[ slot.local_date ] ) {
				grouped[ slot.local_date ] = [];
			}
			grouped[ slot.local_date ].push( slot );
		}
		return grouped;
	}, [ savedGrid ] );

	const calendarWeeks = useMemo(
		() => buildCalendarWeeks( savedGrid?.horizon_dates || [], locale ),
		[ savedGrid, locale ]
	);

	const weekdayHeaders = useMemo(
		() => getWeekdayHeaders( locale ),
		[ locale ]
	);

	const showUnsavedDialog =
		Boolean( requestedTabNavigation ) || pendingDoctorSwitch !== null;

	return createElement(
		'div',
		{ className: 'mc-calendar-editor' },
		createElement( 'h2', {}, 'Doctor availability calendar' ),
		createElement( Notice, { message: error } ),
		createElement( Notice, { message: notice, type: 'success' } ),
		showUnsavedDialog &&
			createElement(
				'div',
				{
					className: 'notice notice-warning inline mc-unsaved-prompt',
					role: 'alertdialog',
					'aria-label': 'Unsaved calendar edits',
				},
				createElement( 'h4', {}, 'Unsaved calendar edits' ),
				createElement(
					'p',
					{},
					'You have unsaved draft changes. Public booking continues to show the last saved availability until you save.'
				),
				createElement(
					'p',
					{},
					createElement(
						'button',
						{
							type: 'button',
							className: 'button button-primary',
							disabled: busy,
							onClick: () => resolveUnsavedPrompt( 'keep' ),
						},
						'Keep draft & leave'
					),
					' ',
					createElement(
						'button',
						{
							type: 'button',
							className: 'button',
							disabled: busy,
							onClick: () => resolveUnsavedPrompt( 'discard' ),
						},
						'Discard draft & leave'
					),
					' ',
					createElement(
						'button',
						{
							type: 'button',
							className: 'button',
							disabled: busy,
							onClick: () => resolveUnsavedPrompt( 'stay' ),
						},
						'Stay on calendar'
					)
				)
			),
		conflictState &&
			createElement(
				'div',
				{
					className:
						'notice notice-error inline mc-calendar-conflict',
					role: 'alertdialog',
					'aria-label': 'Calendar conflict — reload required',
				},
				createElement(
					'h4',
					{},
					'Calendar conflict — reload required'
				),
				createElement( 'p', {}, conflictState.message ),
				createElement(
					'p',
					{},
					`Saved revisions: calendar ${ conflictState.current_revision }, scheduling ${ conflictState.current_scheduling_revision }. Your draft base: calendar ${ conflictState.base_revision }, scheduling ${ conflictState.base_scheduling_revision }.`
				),
				createElement(
					'p',
					{},
					createElement(
						'button',
						{
							type: 'button',
							className: 'button button-primary',
							disabled: busy,
							onClick: handleReloadAndRebase,
						},
						'Reload latest & rebase my draft'
					),
					' ',
					createElement(
						'button',
						{
							type: 'button',
							className: 'button',
							disabled: busy,
							onClick: handleReloadAndDiscard,
						},
						'Reload latest & discard my draft'
					)
				)
			),
		createElement(
			'div',
			{ className: 'mc-calendar-toolbar' },
			createElement(
				'p',
				{},
				createElement(
					'label',
					{},
					'Doctor ',
					createElement(
						'select',
						{
							value: selectedDoctorId,
							disabled: busy || doctors.length === 0,
							onChange: ( event ) =>
								handleDoctorSelectChange( event.target.value ),
						},
						doctors.length === 0
							? createElement(
									'option',
									{ value: '' },
									'No doctors configured'
							  )
							: doctors.map( ( doc ) =>
									createElement(
										'option',
										{
											key: doc.doctor_id,
											value: doc.doctor_id,
										},
										`${ doc.names?.en || '' } / ${
											doc.names?.fa || ''
										}${
											doc.is_active ? '' : ' (Inactive)'
										}`
									)
							  )
					)
				),
				' ',
				createElement(
					'label',
					{},
					'Calendar presentation ',
					createElement(
						'select',
						{
							value: locale,
							onChange: ( event ) =>
								setLocale( event.target.value ),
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
			)
		),
		loading && createElement( 'p', {}, 'Loading calendar grid…' ),
		savedGrid &&
			createElement(
				'div',
				{
					className: 'mc-calendar-workspace',
					dir: isRtlLocale( locale ) ? 'rtl' : 'ltr',
					lang: locale,
				},
				createElement(
					'div',
					{ className: 'mc-calendar-status' },
					createElement(
						'p',
						{},
						`Timezone: ${ savedGrid.site_timezone } · Slot duration: ${ savedGrid.duration_minutes }m · Saved revision: ${ savedGrid.revision } · Scheduling revision: ${ savedGrid.scheduling_revision }`,
						draft
							? ` · Private tab draft revision: ${ draft.draft_revision }`
							: ''
					),
					isDirty &&
						createElement(
							'p',
							{ className: 'mc-draft-dirty-note' },
							'Unsaved draft changes (private to this browser tab; public booking still reflects the last saved calendar).'
						),
					savedGrid.omitted_dst_candidates?.length > 0 &&
						createElement(
							'div',
							{ className: 'notice notice-info inline' },
							createElement(
								'p',
								{},
								`DST transition notice: ${ savedGrid.omitted_dst_candidates.length } local slot candidate(s) omitted due to timezone gap/fold.`
							)
						)
				),
				createElement(
					'p',
					{ className: 'mc-calendar-actions' },
					createElement(
						'button',
						{
							type: 'button',
							className: 'button button-primary',
							disabled:
								busy ||
								loading ||
								Boolean( conflictState ) ||
								staleDraft,
							onClick: saveCalendar,
						},
						'Save calendar'
					),
					' ',
					createElement(
						'button',
						{
							type: 'button',
							className: 'button',
							disabled: busy || loading || ! isDirty,
							onClick: handleReloadAndDiscard,
						},
						'Discard draft'
					),
					' ',
					createElement(
						'button',
						{
							type: 'button',
							className: 'button',
							disabled: busy || loading,
							onClick: () =>
								loadDoctorWorkspace( selectedDoctorId ),
						},
						'Reload calendar'
					)
				),
				createElement(
					'div',
					{ className: 'mc-calendar-legend' },
					createElement(
						'span',
						{ className: 'mc-legend-item mc-slot-available' },
						getSlotStateLabel( 'available', locale )
					),
					' · ',
					createElement(
						'span',
						{ className: 'mc-legend-item mc-slot-held' },
						getSlotStateLabel( 'held', locale )
					),
					' · ',
					createElement(
						'span',
						{ className: 'mc-legend-item mc-slot-disabled' },
						getSlotStateLabel( 'unavailable', locale )
					),
					' · ',
					createElement(
						'span',
						{ className: 'mc-legend-item mc-slot-unconfigured' },
						getSlotStateLabel( 'unconfigured', locale )
					),
					' · ',
					createElement(
						'span',
						{ className: 'mc-legend-item mc-slot-booked' },
						getSlotStateLabel( 'booked', locale )
					),
					' · ',
					createElement(
						'span',
						{ className: 'mc-legend-item mc-slot-needs-review' },
						getSlotStateLabel( 'needs_review_locked', locale )
					)
				),
				createElement(
					'table',
					{
						className: 'widefat fixed mc-calendar-grid',
						'aria-label': '30-day availability calendar grid',
					},
					createElement(
						'thead',
						{},
						createElement(
							'tr',
							{},
							weekdayHeaders.map( ( header ) =>
								createElement(
									'th',
									{ key: header.dayIndex },
									header.label
								)
							)
						)
					),
					createElement(
						'tbody',
						{},
						calendarWeeks.map( ( week, weekIndex ) =>
							createElement(
								'tr',
								{ key: weekIndex },
								week.map( ( localDate, dayIndex ) => {
									if ( ! localDate ) {
										return createElement( 'td', {
											key: `empty-${ weekIndex }-${ dayIndex }`,
											className: 'mc-calendar-empty-cell',
										} );
									}
									const daySlots =
										slotsByDate[ localDate ] || [];
									return createElement(
										'td',
										{
											key: localDate,
											className: 'mc-calendar-day-cell',
											'data-local-date': localDate,
										},
										createElement(
											'div',
											{
												className:
													'mc-calendar-day-header',
											},
											formatCalendarDate(
												localDate,
												locale
											)
										),
										daySlots.map( ( slot ) => {
											const key = slotCoord(
												slot.local_date,
												slot.local_time
											);
											const isProtected = Boolean(
												slot.is_terminal_or_locked
											);
											const draftEnabled = isProtected
												? slot.enabled
												: Boolean(
														selectionMap[ key ]
												  );
											const isCellDirty =
												! isProtected &&
												draftEnabled !==
													Boolean( slot.enabled );
											const stateClass = `mc-slot-${ slot.effective_state.replace(
												/_/g,
												'-'
											) }`;
											const stateLabel =
												getSlotStateLabel(
													slot.effective_state,
													locale
												);

											return createElement(
												'div',
												{
													key,
													className: `mc-slot-cell ${ stateClass }${
														isCellDirty
															? ' mc-slot-dirty'
															: ''
													}`,
													'data-slot-state':
														slot.effective_state,
												},
												createElement(
													'button',
													{
														type: 'button',
														className:
															'button mc-slot-toggle',
														disabled:
															isProtected ||
															busy ||
															loading ||
															Boolean(
																conflictState
															) ||
															staleDraft,
														'aria-pressed':
															! isProtected
																? draftEnabled
																: undefined,
														onClick: () =>
															toggleSlot( slot ),
													},
													`${ formatTime24h(
														slot.local_time,
														locale
													) } · ${ stateLabel }${
														isCellDirty
															? ` → ${
																	draftEnabled
																		? 'Enable'
																		: 'Disable'
															  }`
															: ''
													}`
												)
											);
										} )
									);
								} )
							)
						)
					)
				)
			),
		selectedDoctorId &&
			createElement(
				'div',
				{
					className: 'mc-needs-review-section',
					dir: isRtlLocale( locale ) ? 'rtl' : 'ltr',
					lang: locale,
				},
				createElement( 'h3', {}, 'Needs-review locked incidents' ),
				needsReviewDiagnostics &&
					createElement(
						'p',
						{},
						`Locked total: ${ needsReviewDiagnostics.total_locked_count } · Future: ${ needsReviewDiagnostics.future_locked_count } · Past pending cleanup: ${ needsReviewDiagnostics.past_pending_cleanup_count }`
					),
				needsReviewSlots.length === 0
					? createElement(
							'p',
							{},
							'No unresolved needs_review_locked slots for this doctor.'
					  )
					: createElement(
							'table',
							{ className: 'widefat striped' },
							createElement(
								'thead',
								{},
								createElement(
									'tr',
									{},
									createElement( 'th', {}, 'Local date' ),
									createElement( 'th', {}, 'Local time' ),
									createElement( 'th', {}, 'UTC start' ),
									createElement( 'th', {}, 'Timing' ),
									createElement(
										'th',
										{},
										'Finalization actions (one-way only)'
									)
								)
							),
							createElement(
								'tbody',
								{},
								needsReviewSlots.map( ( slot ) =>
									createElement(
										'tr',
										{ key: slot.slot_id },
										createElement(
											'td',
											{},
											formatCalendarDateWithWeekday(
												slot.local_date,
												locale
											)
										),
										createElement(
											'td',
											{},
											formatTime24h(
												slot.local_start_time,
												locale
											)
										),
										createElement(
											'td',
											{},
											slot.starts_at_utc
										),
										createElement(
											'td',
											{},
											slot.is_past
												? 'Past (pending cleanup)'
												: 'Future'
										),
										createElement(
											'td',
											{},
											createElement(
												'button',
												{
													type: 'button',
													className:
														'button button-primary',
													disabled: busy,
													onClick: () =>
														finalizeNeedsReviewSlot(
															slot,
															'booked'
														),
												},
												'Finalize as Booked'
											),
											' ',
											createElement(
												'button',
												{
													type: 'button',
													className: 'button',
													disabled: busy,
													onClick: () =>
														finalizeNeedsReviewSlot(
															slot,
															'unavailable'
														),
												},
												'Finalize as Unavailable'
											)
										)
									)
								)
							)
					  )
			)
	);
};
