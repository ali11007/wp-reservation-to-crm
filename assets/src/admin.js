/**
 * Restricted IMP-032 + IMP-033 administrator interface.
 *
 * It consumes only the secret-free IMP-047 administrator endpoints. API keys are write-only and
 * field-map endpoints exposing mapping identifiers are intentionally never requested or rendered.
 */
import {
	createElement,
	render,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { adminRequest } from './admin/api';
import { CalendarEditor } from './admin/CalendarEditor';
import { DoctorsManager } from './admin/DoctorsManager';
import { Notice } from './admin/Notice';
import { ServicesManager } from './admin/ServicesManager';

const Field = ( { label, children } ) =>
	createElement( 'p', {}, createElement( 'label', {}, label, children ) );

const TABS = [
	{ id: 'settings', label: 'Settings & Integration' },
	{ id: 'doctors', label: 'Doctors' },
	{ id: 'services', label: 'Services' },
	{ id: 'calendar', label: 'Calendar' },
];

export const App = ( {
	initialTab = 'settings',
	initialCalendarLocale = 'fa',
} ) => {
	const [ activeTab, setActiveTab ] = useState( initialTab );
	const [ catalogVersion, setCatalogVersion ] = useState( 0 );
	const [ calendarDirty, setCalendarDirty ] = useState( false );
	const [ requestedTabNavigation, setRequestedTabNavigation ] =
		useState( null );
	const [ terms, setTerms ] = useState( { fa: '', ar: '', en: '' } );
	const [ schedule, setSchedule ] = useState( {
		slot_duration_minutes: 30,
		day_start_hm: '09:00',
		day_end_hm: '17:00',
		revision: null,
	} );
	const [ didar, setDidar ] = useState( {
		is_enabled: false,
		base_url: '',
		owner_id: '',
		pipeline_id: '',
		stage_id: '',
		has_api_key: false,
	} );
	const [ readiness, setReadiness ] = useState( null );
	const [ gridWarning, setGridWarning ] = useState( null );
	const [ timezonePreview, setTimezonePreview ] = useState( null );
	const [ gridConfirmed, setGridConfirmed ] = useState( false );
	const [ timezoneConfirmed, setTimezoneConfirmed ] = useState( false );
	const [ notice, setNotice ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const apiKeyInputRef = useRef( null );

	const load = useCallback( async () => {
		try {
			const [
				termsResult,
				scheduleResult,
				settingsResult,
				readinessResult,
			] = await Promise.all( [
				adminRequest( '/terms' ),
				adminRequest( '/scheduling' ),
				adminRequest( '/didar/settings' ),
				adminRequest( '/didar/readiness' ),
			] );
			setTerms( termsResult.terms || { fa: '', ar: '', en: '' } );
			if ( scheduleResult.settings ) {
				setSchedule( {
					...scheduleResult.settings,
					revision: scheduleResult.settings.revision,
				} );
			}
			setDidar( settingsResult.settings || {} );
			setReadiness( readinessResult.readiness || null );
		} catch ( loadError ) {
			setError( loadError.message );
		}
	}, [] );

	useEffect( () => {
		if ( activeTab === 'settings' ) {
			load();
		}
	}, [ activeTab, load ] );

	const saveTerms = async ( event ) => {
		event.preventDefault();
		setError( '' );
		try {
			await adminRequest( '/terms', 'PUT', { terms } );
			setNotice( 'Booking terms saved.' );
		} catch ( saveError ) {
			setError( saveError.message );
		}
	};

	const previewGrid = async ( event ) => {
		event.preventDefault();
		setError( '' );
		try {
			const result = await adminRequest(
				'/scheduling/grid/preview',
				'POST',
				{
					slot_duration_minutes: Number(
						schedule.slot_duration_minutes
					),
					day_start_hm: schedule.day_start_hm,
					day_end_hm: schedule.day_end_hm,
				}
			);
			setGridWarning( result.warning );
			setGridConfirmed( false );
		} catch ( previewError ) {
			setError( previewError.message );
		}
	};

	const saveGrid = async () => {
		if ( ! gridWarning || ! gridConfirmed ) {
			return;
		}
		try {
			await adminRequest( '/scheduling/grid', 'PUT', {
				slot_duration_minutes: Number( schedule.slot_duration_minutes ),
				day_start_hm: schedule.day_start_hm,
				day_end_hm: schedule.day_end_hm,
				expected_revision: gridWarning.current_revision,
				confirm_impact: true,
			} );
			setGridWarning( null );
			setGridConfirmed( false );
			setNotice( 'Global scheduling saved.' );
			setCatalogVersion( ( value ) => value + 1 );
			await load();
		} catch ( saveError ) {
			setError( saveError.message );
		}
	};

	const saveDidar = async ( event ) => {
		event.preventDefault();
		setError( '' );
		setNotice( '' );
		const apiKey = apiKeyInputRef.current
			? apiKeyInputRef.current.value
			: '';
		try {
			const payload = {
				is_enabled: Boolean( didar.is_enabled ),
				base_url: didar.base_url || '',
				owner_id: didar.owner_id || '',
				pipeline_id: didar.pipeline_id || '',
				stage_id: didar.stage_id || '',
			};
			if ( apiKey ) {
				payload.api_key = apiKey;
			}
			const result = await adminRequest(
				'/didar/settings',
				'PUT',
				payload
			);
			if ( apiKeyInputRef.current ) {
				apiKeyInputRef.current.value = '';
			}
			setDidar( result.settings || {} );
			setNotice( 'Didar settings saved.' );
			await load();
		} catch ( saveError ) {
			setError( saveError.message );
		}
	};

	const previewTimezone = async () => {
		try {
			const result = await adminRequest(
				'/scheduling/timezone/preview',
				'POST',
				{}
			);
			setTimezonePreview( result.preview );
			setTimezoneConfirmed( false );
		} catch ( previewError ) {
			setError( previewError.message );
		}
	};

	const migrateTimezone = async () => {
		if (
			! timezonePreview ||
			! timezonePreview.can_migrate ||
			! timezoneConfirmed
		) {
			return;
		}
		try {
			await adminRequest( '/scheduling/timezone/migrate', 'POST', {
				confirm_migration: true,
				expected_scheduling_revision:
					timezonePreview.scheduling_revision,
				target_wp_timezone: timezonePreview.target_wp_timezone,
			} );
			setTimezonePreview( null );
			setTimezoneConfirmed( false );
			setNotice(
				'Timezone migration completed while preserving UTC instants.'
			);
			setCatalogVersion( ( value ) => value + 1 );
			await load();
		} catch ( migrationError ) {
			setError( migrationError.message );
		}
	};

	const handleTabClick = ( tabId ) => {
		if ( tabId === activeTab ) {
			return;
		}
		if ( activeTab === 'calendar' && calendarDirty ) {
			setRequestedTabNavigation( tabId );
			return;
		}
		setRequestedTabNavigation( null );
		setActiveTab( tabId );
	};

	return createElement(
		'div',
		{},
		createElement(
			'nav',
			{
				className: 'nav-tab-wrapper',
				role: 'tablist',
				'aria-label': 'Booking administration sections',
			},
			TABS.map( ( tab ) =>
				createElement(
					'button',
					{
						key: tab.id,
						type: 'button',
						role: 'tab',
						'aria-selected': activeTab === tab.id,
						className: `nav-tab ${
							activeTab === tab.id ? 'nav-tab-active' : ''
						}`,
						onClick: () => handleTabClick( tab.id ),
					},
					tab.label
				)
			)
		),
		activeTab === 'doctors' &&
			createElement(
				'div',
				{ role: 'tabpanel', 'aria-label': 'Doctors' },
				createElement( DoctorsManager, {
					onCatalogChanged: () =>
						setCatalogVersion( ( value ) => value + 1 ),
				} )
			),
		activeTab === 'services' &&
			createElement(
				'div',
				{ role: 'tabpanel', 'aria-label': 'Services' },
				createElement( ServicesManager, {
					refreshToken: catalogVersion,
				} )
			),
		activeTab === 'calendar' &&
			createElement(
				'div',
				{ role: 'tabpanel', 'aria-label': 'Calendar' },
				createElement( CalendarEditor, {
					refreshToken: catalogVersion,
					initialLocale: initialCalendarLocale,
					requestedTabNavigation,
					onConfirmTabNavigation: ( targetTab ) => {
						setRequestedTabNavigation( null );
						setCalendarDirty( false );
						setActiveTab( targetTab );
					},
					onCancelTabNavigation: () =>
						setRequestedTabNavigation( null ),
					onDirtyChange: setCalendarDirty,
				} )
			),
		activeTab === 'settings' &&
			createElement(
				'div',
				{ role: 'tabpanel', 'aria-label': 'Settings & Integration' },
				createElement( Notice, { message: error } ),
				createElement( Notice, { message: notice, type: 'success' } ),
				readiness &&
					createElement(
						'div',
						{
							className: `notice inline ${
								readiness.is_booking_enabled
									? 'notice-success'
									: 'notice-warning'
							}`,
						},
						createElement(
							'p',
							{},
							readiness.is_booking_enabled
								? 'Booking integration is ready.'
								: 'Booking remains unavailable until all Didar settings and required mappings are complete.'
						)
					),
				createElement( 'h2', {}, 'Booking terms' ),
				createElement(
					'form',
					{ onSubmit: saveTerms },
					[ 'fa', 'ar', 'en' ].map( ( locale ) =>
						createElement(
							Field,
							{
								key: locale,
								label: `${ locale.toUpperCase() } plain-text terms `,
							},
							createElement( 'textarea', {
								required: true,
								rows: 4,
								value: terms[ locale ] || '',
								onChange: ( event ) =>
									setTerms( {
										...terms,
										[ locale ]: event.target.value,
									} ),
							} )
						)
					),
					createElement(
						'p',
						{},
						createElement(
							'button',
							{
								className: 'button button-primary',
								type: 'submit',
							},
							'Save terms'
						)
					)
				),
				createElement( 'hr' ),
				createElement( 'h2', {}, 'Global scheduling' ),
				createElement(
					'form',
					{ onSubmit: previewGrid },
					createElement(
						Field,
						{ label: 'Slot duration (minutes) ' },
						createElement( 'input', {
							required: true,
							min: 30,
							max: 90,
							step: 15,
							type: 'number',
							value: schedule.slot_duration_minutes,
							onChange: ( event ) =>
								setSchedule( {
									...schedule,
									slot_duration_minutes: event.target.value,
								} ),
						} )
					),
					createElement(
						Field,
						{ label: 'Day start ' },
						createElement( 'input', {
							required: true,
							type: 'time',
							value: schedule.day_start_hm,
							onChange: ( event ) =>
								setSchedule( {
									...schedule,
									day_start_hm: event.target.value,
								} ),
						} )
					),
					createElement(
						Field,
						{ label: 'Day end ' },
						createElement( 'input', {
							required: true,
							type: 'time',
							value: schedule.day_end_hm,
							onChange: ( event ) =>
								setSchedule( {
									...schedule,
									day_end_hm: event.target.value,
								} ),
						} )
					),
					createElement(
						'button',
						{ className: 'button', type: 'submit' },
						'Preview impact'
					)
				),
				gridWarning &&
					createElement(
						'div',
						{ className: 'notice notice-warning inline' },
						createElement( 'p', {}, gridWarning.warning_message ),
						createElement(
							'label',
							{},
							createElement( 'input', {
								type: 'checkbox',
								checked: gridConfirmed,
								onChange: ( event ) =>
									setGridConfirmed( event.target.checked ),
							} ),
							'I understand the listed availability and hold impact.'
						),
						createElement(
							'button',
							{
								className: 'button button-primary',
								disabled: ! gridConfirmed,
								type: 'button',
								onClick: saveGrid,
							},
							'Confirm and save scheduling'
						)
					),
				createElement( 'hr' ),
				createElement( 'h2', {}, 'Didar integration' ),
				createElement(
					'form',
					{ onSubmit: saveDidar },
					createElement(
						Field,
						{ label: 'Enable booking integration ' },
						createElement( 'input', {
							type: 'checkbox',
							checked: Boolean( didar.is_enabled ),
							onChange: ( event ) =>
								setDidar( {
									...didar,
									is_enabled: event.target.checked,
								} ),
						} )
					),
					createElement(
						Field,
						{ label: 'HTTPS base URL ' },
						createElement( 'input', {
							required: Boolean( didar.is_enabled ),
							type: 'url',
							value: didar.base_url || '',
							onChange: ( event ) =>
								setDidar( {
									...didar,
									base_url: event.target.value,
								} ),
						} )
					),
					createElement(
						Field,
						{
							label: `API key ${
								didar.has_api_key
									? '(stored; leave blank to keep it)'
									: ''
							} `,
						},
						createElement( 'input', {
							ref: apiKeyInputRef,
							name: 'api_key',
							type: 'password',
							autoComplete: 'new-password',
						} )
					),
					[ 'owner_id', 'pipeline_id', 'stage_id' ].map( ( key ) =>
						createElement(
							Field,
							{ key, label: `${ key.replace( '_', ' ' ) } ` },
							createElement( 'input', {
								required: Boolean( didar.is_enabled ),
								type: 'text',
								value: didar[ key ] || '',
								onChange: ( event ) =>
									setDidar( {
										...didar,
										[ key ]: event.target.value,
									} ),
							} )
						)
					),
					createElement(
						'p',
						{},
						createElement(
							'button',
							{
								className: 'button button-primary',
								type: 'submit',
							},
							'Save integration settings'
						)
					)
				),
				createElement( 'hr' ),
				createElement( 'h2', {}, 'Timezone configuration' ),
				createElement(
					'p',
					{},
					'If the WordPress site timezone changed, preview the controlled migration before confirming it. UTC appointment instants are preserved; active holds and drafts may be invalidated.'
				),
				createElement(
					'button',
					{
						className: 'button',
						type: 'button',
						onClick: previewTimezone,
					},
					'Preview timezone remediation'
				),
				timezonePreview &&
					createElement(
						'div',
						{ className: 'notice notice-warning inline' },
						createElement(
							'p',
							{},
							timezonePreview.warning_summary
						),
						createElement(
							'p',
							{},
							`Target timezone: ${ timezonePreview.target_wp_timezone }.`
						),
						createElement(
							'label',
							{},
							createElement( 'input', {
								type: 'checkbox',
								checked: timezoneConfirmed,
								onChange: ( event ) =>
									setTimezoneConfirmed(
										event.target.checked
									),
							} ),
							'I reviewed the preview and confirm this UTC-preserving migration.'
						),
						createElement(
							'button',
							{
								className: 'button button-primary',
								disabled:
									! timezonePreview.can_migrate ||
									! timezoneConfirmed,
								type: 'button',
								onClick: migrateTimezone,
							},
							'Confirm UTC-preserving migration'
						)
					)
			)
	);
};

const mount = document.getElementById( 'mc-booking-settings-admin' );
if ( mount ) {
	render( createElement( App ), mount );
}
