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
import { __, sprintf } from '@wordpress/i18n';
import { adminRequest } from './admin/api';
import { CalendarEditor } from './admin/CalendarEditor';
import { DoctorsManager } from './admin/DoctorsManager';
import { Notice } from './admin/Notice';
import { ServicesManager } from './admin/ServicesManager';

const Field = ( { label, children } ) =>
	createElement( 'p', {}, createElement( 'label', {}, label, children ) );

const getTabs = () => [
	{
		id: 'settings',
		label: __( 'Settings & Integration', 'mahan-clinic-booking' ),
	},
	{ id: 'doctors', label: __( 'Doctors', 'mahan-clinic-booking' ) },
	{ id: 'services', label: __( 'Services', 'mahan-clinic-booking' ) },
	{ id: 'calendar', label: __( 'Calendar', 'mahan-clinic-booking' ) },
];

const getDidarFieldLabels = () => ( {
	owner_id: __( 'owner id', 'mahan-clinic-booking' ),
	pipeline_id: __( 'pipeline id', 'mahan-clinic-booking' ),
	stage_id: __( 'stage id', 'mahan-clinic-booking' ),
} );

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
			setNotice( __( 'Booking terms saved.', 'mahan-clinic-booking' ) );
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
			setNotice(
				__( 'Global scheduling saved.', 'mahan-clinic-booking' )
			);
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
			setNotice( __( 'Didar settings saved.', 'mahan-clinic-booking' ) );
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
				__(
					'Timezone migration completed while preserving UTC instants.',
					'mahan-clinic-booking'
				)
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

	const tabs = getTabs();
	const didarFieldLabels = getDidarFieldLabels();

	return createElement(
		'div',
		{},
		createElement(
			'nav',
			{
				className: 'nav-tab-wrapper',
				role: 'tablist',
				'aria-label': __(
					'Booking administration sections',
					'mahan-clinic-booking'
				),
			},
			tabs.map( ( tab ) =>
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
				{
					role: 'tabpanel',
					'aria-label': __( 'Doctors', 'mahan-clinic-booking' ),
				},
				createElement( DoctorsManager, {
					onCatalogChanged: () =>
						setCatalogVersion( ( value ) => value + 1 ),
				} )
			),
		activeTab === 'services' &&
			createElement(
				'div',
				{
					role: 'tabpanel',
					'aria-label': __( 'Services', 'mahan-clinic-booking' ),
				},
				createElement( ServicesManager, {
					refreshToken: catalogVersion,
				} )
			),
		activeTab === 'calendar' &&
			createElement(
				'div',
				{
					role: 'tabpanel',
					'aria-label': __( 'Calendar', 'mahan-clinic-booking' ),
				},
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
				{
					role: 'tabpanel',
					'aria-label': __(
						'Settings & Integration',
						'mahan-clinic-booking'
					),
				},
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
								? __(
										'Booking integration is ready.',
										'mahan-clinic-booking'
								  )
								: __(
										'Booking remains unavailable until all Didar settings and required mappings are complete.',
										'mahan-clinic-booking'
								  )
						)
					),
				createElement(
					'h2',
					{},
					__( 'Booking terms', 'mahan-clinic-booking' )
				),
				createElement(
					'form',
					{ onSubmit: saveTerms },
					[ 'fa', 'ar', 'en' ].map( ( locale ) =>
						createElement(
							Field,
							{
								key: locale,
								label: `${ sprintf(
									/* translators: %s: Uppercase locale code (FA, AR, or EN). */
									__(
										'%s plain-text terms',
										'mahan-clinic-booking'
									),
									locale.toUpperCase()
								) } `,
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
							__( 'Save terms', 'mahan-clinic-booking' )
						)
					)
				),
				createElement( 'hr' ),
				createElement(
					'h2',
					{},
					__( 'Global scheduling', 'mahan-clinic-booking' )
				),
				createElement(
					'form',
					{ onSubmit: previewGrid },
					createElement(
						Field,
						{
							label: `${ __(
								'Slot duration (minutes)',
								'mahan-clinic-booking'
							) } `,
						},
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
						{
							label: `${ __(
								'Day start',
								'mahan-clinic-booking'
							) } `,
						},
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
						{
							label: `${ __(
								'Day end',
								'mahan-clinic-booking'
							) } `,
						},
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
						__( 'Preview impact', 'mahan-clinic-booking' )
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
							__(
								'I understand the listed availability and hold impact.',
								'mahan-clinic-booking'
							)
						),
						createElement(
							'button',
							{
								className: 'button button-primary',
								disabled: ! gridConfirmed,
								type: 'button',
								onClick: saveGrid,
							},
							__(
								'Confirm and save scheduling',
								'mahan-clinic-booking'
							)
						)
					),
				createElement( 'hr' ),
				createElement(
					'h2',
					{},
					__( 'Didar integration', 'mahan-clinic-booking' )
				),
				createElement(
					'form',
					{ onSubmit: saveDidar },
					createElement(
						Field,
						{
							label: `${ __(
								'Enable booking integration',
								'mahan-clinic-booking'
							) } `,
						},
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
						{
							label: `${ __(
								'HTTPS base URL',
								'mahan-clinic-booking'
							) } `,
						},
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
							label: `${ __(
								'API key',
								'mahan-clinic-booking'
							) } ${
								didar.has_api_key
									? __(
											'(stored; leave blank to keep it)',
											'mahan-clinic-booking'
									  )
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
							{ key, label: `${ didarFieldLabels[ key ] } ` },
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
							__(
								'Save integration settings',
								'mahan-clinic-booking'
							)
						)
					)
				),
				createElement( 'hr' ),
				createElement(
					'h2',
					{},
					__( 'Timezone configuration', 'mahan-clinic-booking' )
				),
				createElement(
					'p',
					{},
					__(
						'If the WordPress site timezone changed, preview the controlled migration before confirming it. UTC appointment instants are preserved; active holds and drafts may be invalidated.',
						'mahan-clinic-booking'
					)
				),
				createElement(
					'button',
					{
						className: 'button',
						type: 'button',
						onClick: previewTimezone,
					},
					__( 'Preview timezone remediation', 'mahan-clinic-booking' )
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
							sprintf(
								/* translators: %s: Target IANA timezone name. */
								__(
									'Target timezone: %s.',
									'mahan-clinic-booking'
								),
								timezonePreview.target_wp_timezone
							)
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
							__(
								'I reviewed the preview and confirm this UTC-preserving migration.',
								'mahan-clinic-booking'
							)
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
							__(
								'Confirm UTC-preserving migration',
								'mahan-clinic-booking'
							)
						)
					)
			)
	);
};

const mount = document.getElementById( 'mc-booking-settings-admin' );
if ( mount ) {
	render( createElement( App ), mount );
}
