/**
 * Localized Doctor catalog editor and impact confirmation UI (BR-003/020 / AC-007 / IMP-033).
 */
import {
	createElement,
	useCallback,
	useEffect,
	useState,
} from '@wordpress/element';
import { adminRequest } from './api';
import { LOCALES, validateDoctorForm } from './catalog-validation';
import { ImpactConfirmationPanel } from './ImpactConfirmationPanel';
import { Notice } from './Notice';

const EMPTY_DOCTOR_FORM = {
	names: { fa: '', ar: '', en: '' },
	is_active: true,
};

export const DoctorsManager = ( { onCatalogChanged } ) => {
	const [ doctors, setDoctors ] = useState( [] );
	const [ tombstones, setTombstones ] = useState( [] );
	const [ editingDoctorId, setEditingDoctorId ] = useState( null );
	const [ form, setForm ] = useState( EMPTY_DOCTOR_FORM );
	const [ validationErrors, setValidationErrors ] = useState( [] );
	const [ pendingImpact, setPendingImpact ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );

	const load = useCallback( async () => {
		try {
			const [ doctorsResult, tombstonesResult ] = await Promise.all( [
				adminRequest( '/doctors' ),
				adminRequest( '/tombstones' ),
			] );
			setDoctors( doctorsResult.doctors || [] );
			setTombstones( tombstonesResult.tombstones || [] );
		} catch ( loadError ) {
			setError( loadError.message );
		}
	}, [] );

	useEffect( () => {
		load();
	}, [ load ] );

	const resetEditor = () => {
		setEditingDoctorId( null );
		setForm( {
			names: { fa: '', ar: '', en: '' },
			is_active: true,
		} );
		setValidationErrors( [] );
	};

	const startEdit = ( doctor ) => {
		setError( '' );
		setNotice( '' );
		setPendingImpact( null );
		setValidationErrors( [] );
		setEditingDoctorId( doctor.doctor_id );
		setForm( {
			names: {
				fa: doctor.names?.fa || '',
				ar: doctor.names?.ar || '',
				en: doctor.names?.en || '',
			},
			is_active: Boolean( doctor.is_active ),
		} );
	};

	const saveDoctor = async ( event ) => {
		event.preventDefault();
		setError( '' );
		setNotice( '' );

		const validation = validateDoctorForm( form );
		if ( ! validation.valid ) {
			setValidationErrors( validation.errors );
			return;
		}
		setValidationErrors( [] );

		setBusy( true );
		try {
			if ( ! editingDoctorId ) {
				await adminRequest( '/doctors', 'POST', validation.payload );
				setNotice( 'Doctor created.' );
				resetEditor();
				await load();
				onCatalogChanged?.();
				return;
			}

			const existing = doctors.find(
				( item ) => item.doctor_id === editingDoctorId
			);
			if (
				existing &&
				existing.is_active &&
				! validation.payload.is_active
			) {
				const preview = await adminRequest(
					`/doctors/${ editingDoctorId }/deactivate/preview`,
					'POST',
					{}
				);
				setPendingImpact( {
					type: 'deactivate_from_form',
					doctorId: editingDoctorId,
					warning: preview.warning,
					payload: validation.payload,
					existingNames: existing.names,
				} );
				return;
			}

			const result = await adminRequest(
				`/doctors/${ editingDoctorId }`,
				'PUT',
				validation.payload
			);
			setNotice( 'Doctor updated.' );
			if ( result.doctor ) {
				setForm( {
					names: { ...result.doctor.names },
					is_active: Boolean( result.doctor.is_active ),
				} );
			}
			await load();
			onCatalogChanged?.();
		} catch ( saveError ) {
			setError( saveError.message );
		} finally {
			setBusy( false );
		}
	};

	const requestDeactivate = async ( doctor ) => {
		setError( '' );
		setNotice( '' );
		setBusy( true );
		try {
			const result = await adminRequest(
				`/doctors/${ doctor.doctor_id }/deactivate/preview`,
				'POST',
				{}
			);
			setPendingImpact( {
				type: 'deactivate',
				doctorId: doctor.doctor_id,
				warning: result.warning,
			} );
		} catch ( previewError ) {
			setError( previewError.message );
		} finally {
			setBusy( false );
		}
	};

	const requestDelete = async ( doctor ) => {
		setError( '' );
		setNotice( '' );
		setBusy( true );
		try {
			const result = await adminRequest(
				`/doctors/${ doctor.doctor_id }/delete/preview`,
				'POST',
				{}
			);
			setPendingImpact( {
				type: 'delete',
				doctorId: doctor.doctor_id,
				warning: result.warning,
			} );
		} catch ( previewError ) {
			setError( previewError.message );
		} finally {
			setBusy( false );
		}
	};

	const confirmImpact = async () => {
		if ( ! pendingImpact || pendingImpact.warning?.can_proceed === false ) {
			return;
		}

		setError( '' );
		setNotice( '' );
		setBusy( true );
		try {
			const { type, doctorId, payload, existingNames } = pendingImpact;
			if ( type === 'deactivate' || type === 'deactivate_from_form' ) {
				const outcome = await adminRequest(
					`/doctors/${ doctorId }/deactivate`,
					'POST',
					{ confirm_impact: true }
				);
				if (
					type === 'deactivate_from_form' &&
					payload &&
					existingNames &&
					( payload.names.fa !== existingNames.fa ||
						payload.names.ar !== existingNames.ar ||
						payload.names.en !== existingNames.en )
				) {
					await adminRequest( `/doctors/${ doctorId }`, 'PUT', {
						names: payload.names,
						is_active: false,
					} );
				}
				if ( editingDoctorId === doctorId ) {
					setForm( ( prev ) => ( { ...prev, is_active: false } ) );
				}
				const holdsCount = outcome.result?.holds_invalidated_count ?? 0;
				setNotice(
					`Doctor deactivated (${ holdsCount } active hold(s) invalidated).`
				);
			} else if ( type === 'delete' ) {
				const outcome = await adminRequest(
					`/doctors/${ doctorId }`,
					'DELETE',
					{ confirm_impact: true }
				);
				if ( editingDoctorId === doctorId ) {
					resetEditor();
				}
				const tombstonesCount =
					outcome.result?.tombstones_created_count ?? 0;
				setNotice(
					`Doctor deleted (${ tombstonesCount } terminal tombstone(s) retained).`
				);
			}

			setPendingImpact( null );
			await load();
			onCatalogChanged?.();
		} catch ( confirmError ) {
			setError( confirmError.message );
		} finally {
			setBusy( false );
		}
	};

	return createElement(
		'div',
		{ className: 'mc-doctors-manager' },
		createElement( 'h2', {}, 'Doctors' ),
		createElement( Notice, { message: error } ),
		createElement( Notice, { message: notice, type: 'success' } ),
		validationErrors.length > 0 &&
			createElement(
				'div',
				{
					className: 'notice notice-error inline',
					role: 'alert',
				},
				createElement(
					'ul',
					{},
					validationErrors.map( ( item, index ) =>
						createElement( 'li', { key: index }, item )
					)
				)
			),
		pendingImpact &&
			createElement( ImpactConfirmationPanel, {
				warning: pendingImpact.warning,
				busy,
				onConfirm: confirmImpact,
				onCancel: () => setPendingImpact( null ),
			} ),
		createElement(
			'h3',
			{},
			editingDoctorId ? 'Edit doctor' : 'Add doctor'
		),
		createElement(
			'form',
			{ onSubmit: saveDoctor, noValidate: true },
			LOCALES.map( ( locale ) =>
				createElement(
					'p',
					{ key: locale },
					createElement(
						'label',
						{},
						`Doctor name (${ locale.toUpperCase() }) `,
						createElement( 'input', {
							type: 'text',
							maxLength: 191,
							required: true,
							value: form.names[ locale ] || '',
							onChange: ( event ) =>
								setForm( {
									...form,
									names: {
										...form.names,
										[ locale ]: event.target.value,
									},
								} ),
						} )
					)
				)
			),
			createElement(
				'p',
				{},
				createElement(
					'label',
					{},
					createElement( 'input', {
						type: 'checkbox',
						checked: Boolean( form.is_active ),
						onChange: ( event ) =>
							setForm( {
								...form,
								is_active: event.target.checked,
							} ),
					} ),
					' Active (eligible for public booking)'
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
						disabled: busy,
					},
					editingDoctorId ? 'Save doctor' : 'Create doctor'
				),
				editingDoctorId && ' ',
				editingDoctorId &&
					createElement(
						'button',
						{
							className: 'button',
							type: 'button',
							disabled: busy,
							onClick: resetEditor,
						},
						'Cancel edit'
					)
			)
		),
		createElement( 'h3', {}, 'Existing doctors' ),
		doctors.length === 0
			? createElement( 'p', {}, 'No doctors configured yet.' )
			: createElement(
					'table',
					{ className: 'widefat striped' },
					createElement(
						'thead',
						{},
						createElement(
							'tr',
							{},
							createElement( 'th', {}, 'English' ),
							createElement( 'th', {}, 'Persian' ),
							createElement( 'th', {}, 'Arabic' ),
							createElement( 'th', {}, 'Status' ),
							createElement( 'th', {}, 'Actions' )
						)
					),
					createElement(
						'tbody',
						{},
						doctors.map( ( doctor ) =>
							createElement(
								'tr',
								{ key: doctor.doctor_id },
								createElement(
									'td',
									{},
									doctor.names?.en || ''
								),
								createElement(
									'td',
									{ dir: 'rtl' },
									doctor.names?.fa || ''
								),
								createElement(
									'td',
									{ dir: 'rtl' },
									doctor.names?.ar || ''
								),
								createElement(
									'td',
									{},
									doctor.is_active ? 'Active' : 'Inactive'
								),
								createElement(
									'td',
									{},
									createElement(
										'button',
										{
											type: 'button',
											className: 'button',
											disabled: busy,
											onClick: () => startEdit( doctor ),
										},
										'Edit'
									),
									' ',
									doctor.is_active &&
										createElement(
											'button',
											{
												type: 'button',
												className: 'button',
												disabled: busy,
												onClick: () =>
													requestDeactivate( doctor ),
											},
											'Deactivate'
										),
									doctor.is_active && ' ',
									createElement(
										'button',
										{
											type: 'button',
											className: 'button',
											disabled: busy,
											onClick: () =>
												requestDelete( doctor ),
										},
										'Delete'
									)
								)
							)
						)
					)
			  ),
		tombstones.length > 0 &&
			createElement(
				'div',
				{ className: 'mc-tombstones-section' },
				createElement(
					'h3',
					{},
					'Active terminal tombstones (deleted doctors with future bookings)'
				),
				createElement(
					'table',
					{ className: 'widefat striped' },
					createElement(
						'thead',
						{},
						createElement(
							'tr',
							{},
							createElement( 'th', {}, 'Doctor' ),
							createElement( 'th', {}, 'State' ),
							createElement( 'th', {}, 'Starts (UTC)' ),
							createElement( 'th', {}, 'Ends (UTC)' )
						)
					),
					createElement(
						'tbody',
						{},
						tombstones.map( ( item ) =>
							createElement(
								'tr',
								{ key: item.tombstone_id },
								createElement(
									'td',
									{},
									`${ item.doctor_names?.en || '' } / ${
										item.doctor_names?.fa || ''
									}`
								),
								createElement( 'td', {}, item.terminal_state ),
								createElement( 'td', {}, item.starts_at_utc ),
								createElement( 'td', {}, item.ends_at_utc )
							)
						)
					)
				)
			)
	);
};
