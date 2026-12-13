/**
 * Localized Service catalog, eligibility, text-extra, doctor-assignment, and impact confirmation UI (BR-004/005/020 / AC-007 / IMP-033).
 */
import {
	createElement,
	useCallback,
	useEffect,
	useState,
} from '@wordpress/element';
import { adminRequest } from './api';
import {
	ALLOWED_GENDER_RULES,
	LOCALES,
	isExtraKeyMappedCompatible,
	validateServiceForm,
} from './catalog-validation';
import { ImpactConfirmationPanel } from './ImpactConfirmationPanel';
import { Notice } from './Notice';

const createEmptyServiceForm = () => ( {
	names: { fa: '', ar: '', en: '' },
	is_active: true,
	gender_rule: 'any',
	min_age: '',
	max_age: '',
	extras: [],
	assigned_doctor_ids: [],
} );

const createEmptyExtra = () => ( {
	key: '',
	type: 'text',
	labels: { fa: '', ar: '', en: '' },
	required: false,
	is_public: false,
} );

const sameIdSet = ( a, b ) => {
	if ( a.length !== b.length ) {
		return false;
	}
	const sortedA = [ ...a ].sort();
	const sortedB = [ ...b ].sort();
	return sortedA.every( ( value, index ) => value === sortedB[ index ] );
};

export const ServicesManager = ( { refreshToken = 0 } ) => {
	const [ services, setServices ] = useState( [] );
	const [ doctors, setDoctors ] = useState( [] );
	const [ mappedExtras, setMappedExtras ] = useState( [] );
	const [ editingServiceId, setEditingServiceId ] = useState( null );
	const [ originalAssignedDoctorIds, setOriginalAssignedDoctorIds ] =
		useState( [] );
	const [ form, setForm ] = useState( createEmptyServiceForm );
	const [ validationErrors, setValidationErrors ] = useState( [] );
	const [ pendingImpact, setPendingImpact ] = useState( null );
	const [ loadingAssignments, setLoadingAssignments ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( '' );

	const load = useCallback( async () => {
		try {
			const [ servicesResult, doctorsResult, mappedResult ] =
				await Promise.all( [
					adminRequest( '/services' ),
					adminRequest( '/doctors' ),
					adminRequest( '/services/mapped-extras' ),
				] );
			setServices( servicesResult.services || [] );
			setDoctors( doctorsResult.doctors || [] );
			setMappedExtras( mappedResult.mapped_extras || [] );
		} catch ( loadError ) {
			setError( loadError.message );
		}
	}, [] );

	useEffect( () => {
		load();
	}, [ load, refreshToken ] );

	const resetEditor = () => {
		setEditingServiceId( null );
		setOriginalAssignedDoctorIds( [] );
		setForm( createEmptyServiceForm() );
		setValidationErrors( [] );
	};

	const loadServiceAssignments = async ( serviceId ) => {
		const assignmentResult = await adminRequest(
			`/services/${ serviceId }/doctors`
		);
		const ids = ( assignmentResult.doctors || [] ).map(
			( doc ) => doc.doctor_id
		);
		setOriginalAssignedDoctorIds( ids );
		setForm( ( prev ) => ( {
			...prev,
			assigned_doctor_ids: ids,
		} ) );
		return ids;
	};

	const startEdit = async ( service ) => {
		setError( '' );
		setNotice( '' );
		setPendingImpact( null );
		setValidationErrors( [] );
		setEditingServiceId( service.service_id );
		setForm( {
			names: {
				fa: service.names?.fa || '',
				ar: service.names?.ar || '',
				en: service.names?.en || '',
			},
			is_active: Boolean( service.is_active ),
			gender_rule: service.gender_rule || 'any',
			min_age:
				service.min_age === null || service.min_age === undefined
					? ''
					: String( service.min_age ),
			max_age:
				service.max_age === null || service.max_age === undefined
					? ''
					: String( service.max_age ),
			extras: ( service.extras || [] ).map( ( extra ) => ( {
				key: extra.key || '',
				type: 'text',
				labels: {
					fa: extra.labels?.fa || '',
					ar: extra.labels?.ar || '',
					en: extra.labels?.en || '',
				},
				required: Boolean( extra.required ),
				is_public: Boolean( extra.is_public ),
			} ) ),
			assigned_doctor_ids: [],
		} );

		setLoadingAssignments( true );
		try {
			await loadServiceAssignments( service.service_id );
		} catch ( assignError ) {
			setError( assignError.message );
		} finally {
			setLoadingAssignments( false );
		}
	};

	const toggleDoctorAssignment = ( doctorId, checked ) => {
		setForm( ( prev ) => {
			const current = new Set( prev.assigned_doctor_ids );
			if ( checked ) {
				current.add( doctorId );
			} else {
				current.delete( doctorId );
			}
			return {
				...prev,
				assigned_doctor_ids: Array.from( current ),
			};
		} );
	};

	const addExtraField = () => {
		setForm( ( prev ) => ( {
			...prev,
			extras: [ ...prev.extras, createEmptyExtra() ],
		} ) );
	};

	const updateExtraField = ( index, updater ) => {
		setForm( ( prev ) => {
			const nextExtras = prev.extras.map( ( item, itemIndex ) => {
				if ( itemIndex !== index ) {
					return item;
				}
				const updated = updater( item );
				if (
					! isExtraKeyMappedCompatible( updated.key, mappedExtras )
				) {
					return { ...updated, is_public: false };
				}
				return updated;
			} );
			return {
				...prev,
				extras: nextExtras,
			};
		} );
	};

	const removeExtraField = ( index ) => {
		setForm( ( prev ) => ( {
			...prev,
			extras: prev.extras.filter(
				( _, itemIndex ) => itemIndex !== index
			),
		} ) );
	};

	const saveService = async ( event ) => {
		event.preventDefault();
		setError( '' );
		setNotice( '' );

		const validation = validateServiceForm( form, doctors, mappedExtras );
		if ( ! validation.valid ) {
			setValidationErrors( validation.errors );
			return;
		}
		setValidationErrors( [] );

		setBusy( true );
		try {
			if ( ! editingServiceId ) {
				const created = await adminRequest(
					'/services',
					'POST',
					validation.servicePayload
				);
				const newServiceId = created.service.service_id;
				await adminRequest(
					`/services/${ newServiceId }/doctors`,
					'PUT',
					{
						doctor_ids: validation.assignedDoctorIds,
						confirm_impact: false,
					}
				);
				setNotice( 'Service created and doctors assigned.' );
				setEditingServiceId( newServiceId );
				await load();
				await loadServiceAssignments( newServiceId );
				return;
			}

			const existing = services.find(
				( item ) => item.service_id === editingServiceId
			);
			const isDeactivating = Boolean(
				existing &&
					existing.is_active &&
					! validation.servicePayload.is_active
			);
			const removedDoctorIds = originalAssignedDoctorIds.filter(
				( doctorId ) =>
					! validation.assignedDoctorIds.includes( doctorId )
			);

			if ( isDeactivating ) {
				const preview = await adminRequest(
					`/services/${ editingServiceId }/deactivate/preview`,
					'POST',
					{}
				);
				setPendingImpact( {
					type: 'deactivate_from_form',
					serviceId: editingServiceId,
					warning: preview.warning,
					servicePayload: validation.servicePayload,
					assignedDoctorIds: validation.assignedDoctorIds,
					hasRemovedDoctors: removedDoctorIds.length > 0,
				} );
				return;
			}

			if ( removedDoctorIds.length > 0 ) {
				const preview = await adminRequest(
					`/services/${ editingServiceId }/doctors/sync/preview`,
					'POST',
					{ doctor_ids: validation.assignedDoctorIds }
				);
				setPendingImpact( {
					type: 'sync_save',
					serviceId: editingServiceId,
					warning: preview.warning,
					servicePayload: validation.servicePayload,
					assignedDoctorIds: validation.assignedDoctorIds,
				} );
				return;
			}

			await adminRequest(
				`/services/${ editingServiceId }`,
				'PUT',
				validation.servicePayload
			);
			if (
				! sameIdSet(
					originalAssignedDoctorIds,
					validation.assignedDoctorIds
				)
			) {
				await adminRequest(
					`/services/${ editingServiceId }/doctors`,
					'PUT',
					{
						doctor_ids: validation.assignedDoctorIds,
						confirm_impact: false,
					}
				);
			}
			setNotice( 'Service and assignments saved.' );
			await load();
			await loadServiceAssignments( editingServiceId );
		} catch ( saveError ) {
			setError( saveError.message );
		} finally {
			setBusy( false );
		}
	};

	const requestDeactivate = async ( service ) => {
		setError( '' );
		setNotice( '' );
		setBusy( true );
		try {
			const preview = await adminRequest(
				`/services/${ service.service_id }/deactivate/preview`,
				'POST',
				{}
			);
			setPendingImpact( {
				type: 'deactivate',
				serviceId: service.service_id,
				warning: preview.warning,
			} );
		} catch ( previewError ) {
			setError( previewError.message );
		} finally {
			setBusy( false );
		}
	};

	const requestDelete = async ( service ) => {
		setError( '' );
		setNotice( '' );
		setBusy( true );
		try {
			const preview = await adminRequest(
				`/services/${ service.service_id }/delete/preview`,
				'POST',
				{}
			);
			setPendingImpact( {
				type: 'delete',
				serviceId: service.service_id,
				warning: preview.warning,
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
			const {
				type,
				serviceId,
				servicePayload,
				assignedDoctorIds,
				hasRemovedDoctors,
			} = pendingImpact;

			if ( type === 'sync_save' ) {
				await adminRequest(
					`/services/${ serviceId }`,
					'PUT',
					servicePayload
				);
				const syncOutcome = await adminRequest(
					`/services/${ serviceId }/doctors`,
					'PUT',
					{
						doctor_ids: assignedDoctorIds,
						confirm_impact: true,
					}
				);
				const removedCount =
					syncOutcome.result?.removed_doctor_ids?.length ?? 0;
				setPendingImpact( null );
				await load();
				await loadServiceAssignments( serviceId );
				setNotice(
					`Service saved (${ removedCount } doctor assignment(s) removed).`
				);
			} else if ( type === 'deactivate' ) {
				const outcome = await adminRequest(
					`/services/${ serviceId }/deactivate`,
					'POST',
					{ confirm_impact: true }
				);
				if ( editingServiceId === serviceId ) {
					setForm( ( prev ) => ( { ...prev, is_active: false } ) );
				}
				setPendingImpact( null );
				await load();
				const holdsCount = outcome.result?.holds_invalidated_count ?? 0;
				setNotice(
					`Service deactivated (${ holdsCount } active hold(s) invalidated).`
				);
			} else if ( type === 'deactivate_from_form' ) {
				await adminRequest(
					`/services/${ serviceId }/deactivate`,
					'POST',
					{ confirm_impact: true }
				);
				await adminRequest( `/services/${ serviceId }`, 'PUT', {
					...servicePayload,
					is_active: false,
				} );
				if ( hasRemovedDoctors ) {
					const syncPreview = await adminRequest(
						`/services/${ serviceId }/doctors/sync/preview`,
						'POST',
						{ doctor_ids: assignedDoctorIds }
					);
					setPendingImpact( {
						type: 'sync_save',
						serviceId,
						warning: syncPreview.warning,
						servicePayload: {
							...servicePayload,
							is_active: false,
						},
						assignedDoctorIds,
					} );
					await load();
					return;
				}
				if (
					! sameIdSet( originalAssignedDoctorIds, assignedDoctorIds )
				) {
					await adminRequest(
						`/services/${ serviceId }/doctors`,
						'PUT',
						{
							doctor_ids: assignedDoctorIds,
							confirm_impact: false,
						}
					);
				}
				setPendingImpact( null );
				await load();
				await loadServiceAssignments( serviceId );
				setNotice( 'Service deactivated and saved.' );
			} else if ( type === 'delete' ) {
				await adminRequest( `/services/${ serviceId }`, 'DELETE', {
					confirm_impact: true,
				} );
				if ( editingServiceId === serviceId ) {
					resetEditor();
				}
				setPendingImpact( null );
				await load();
				setNotice( 'Service deleted.' );
			}
		} catch ( confirmError ) {
			setError( confirmError.message );
		} finally {
			setBusy( false );
		}
	};

	const formatEligibility = ( service ) => {
		const genderText = `Gender: ${ service.gender_rule || 'any' }`;
		const hasMin =
			service.min_age !== null && service.min_age !== undefined;
		const hasMax =
			service.max_age !== null && service.max_age !== undefined;
		if ( ! hasMin && ! hasMax ) {
			return `${ genderText }, Age: any`;
		}
		return `${ genderText }, Age: ${ hasMin ? service.min_age : '0' }–${
			hasMax ? service.max_age : '∞'
		}`;
	};

	return createElement(
		'div',
		{ className: 'mc-services-manager' },
		createElement( 'h2', {}, 'Services' ),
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
			editingServiceId ? 'Edit service' : 'Add service'
		),
		createElement(
			'form',
			{ onSubmit: saveService, noValidate: true },
			LOCALES.map( ( locale ) =>
				createElement(
					'p',
					{ key: locale },
					createElement(
						'label',
						{},
						`Service name (${ locale.toUpperCase() }) `,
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
					' Active (visible in public booking)'
				)
			),
			createElement(
				'p',
				{},
				createElement(
					'label',
					{},
					'Allowed gender ',
					createElement(
						'select',
						{
							value: form.gender_rule,
							onChange: ( event ) =>
								setForm( {
									...form,
									gender_rule: event.target.value,
								} ),
						},
						ALLOWED_GENDER_RULES.map( ( rule ) =>
							createElement(
								'option',
								{ key: rule, value: rule },
								rule
							)
						)
					)
				)
			),
			createElement(
				'p',
				{},
				createElement(
					'label',
					{},
					'Minimum age (optional) ',
					createElement( 'input', {
						type: 'text',
						inputMode: 'numeric',
						value: form.min_age,
						onChange: ( event ) =>
							setForm( { ...form, min_age: event.target.value } ),
					} )
				)
			),
			createElement(
				'p',
				{},
				createElement(
					'label',
					{},
					'Maximum age (optional) ',
					createElement( 'input', {
						type: 'text',
						inputMode: 'numeric',
						value: form.max_age,
						onChange: ( event ) =>
							setForm( { ...form, max_age: event.target.value } ),
					} )
				)
			),
			createElement( 'h4', {}, 'Assigned doctors' ),
			doctors.length === 0
				? createElement(
						'p',
						{ className: 'description' },
						'No doctors available. Create at least one doctor in the Doctors tab before saving a service.'
				  )
				: createElement(
						'fieldset',
						{},
						createElement(
							'legend',
							{ className: 'screen-reader-text' },
							'Assigned doctors'
						),
						loadingAssignments &&
							createElement(
								'p',
								{},
								'Loading assigned doctors…'
							),
						doctors.map( ( doctor ) =>
							createElement(
								'p',
								{ key: doctor.doctor_id },
								createElement(
									'label',
									{},
									createElement( 'input', {
										type: 'checkbox',
										checked:
											form.assigned_doctor_ids.includes(
												doctor.doctor_id
											),
										disabled: loadingAssignments || busy,
										onChange: ( event ) =>
											toggleDoctorAssignment(
												doctor.doctor_id,
												event.target.checked
											),
									} ),
									` ${ doctor.names?.en || '' } / ${
										doctor.names?.fa || ''
									}${ doctor.is_active ? '' : ' (Inactive)' }`
								)
							)
						)
				  ),
			createElement( 'h4', {}, 'Text-only extra fields' ),
			createElement(
				'p',
				{ className: 'description' },
				'Extra fields remain unpublished until a developer maps their stable key to a compatible Didar Deal field.'
			),
			form.extras.map( ( extra, index ) => {
				const mappedMatch = mappedExtras.find(
					( candidate ) => candidate.local_key === extra.key.trim()
				);
				const isMappedCompatible = Boolean(
					mappedMatch && mappedMatch.is_compatible === true
				);

				return createElement(
					'fieldset',
					{
						key: index,
						className: 'mc-extra-field-row',
					},
					createElement(
						'legend',
						{},
						`Extra field #${ index + 1 }`
					),
					createElement(
						'p',
						{},
						createElement(
							'label',
							{},
							'Stable key ',
							createElement( 'input', {
								type: 'text',
								value: extra.key,
								onChange: ( event ) =>
									updateExtraField( index, ( item ) => ( {
										...item,
										key: event.target.value,
									} ) ),
							} )
						)
					),
					LOCALES.map( ( locale ) =>
						createElement(
							'p',
							{ key: locale },
							createElement(
								'label',
								{},
								`Label (${ locale.toUpperCase() }) `,
								createElement( 'input', {
									type: 'text',
									maxLength: 191,
									value: extra.labels?.[ locale ] || '',
									onChange: ( event ) =>
										updateExtraField( index, ( item ) => ( {
											...item,
											labels: {
												...item.labels,
												[ locale ]: event.target.value,
											},
										} ) ),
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
								checked: Boolean( extra.required ),
								onChange: ( event ) =>
									updateExtraField( index, ( item ) => ( {
										...item,
										required: event.target.checked,
									} ) ),
							} ),
							' Required when published'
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
								checked: Boolean( extra.is_public ),
								disabled: ! isMappedCompatible,
								onChange: ( event ) =>
									updateExtraField( index, ( item ) => ( {
										...item,
										is_public: event.target.checked,
									} ) ),
							} ),
							' Publish to public booking form'
						),
						' ',
						createElement(
							'span',
							{ className: 'description' },
							isMappedCompatible
								? `Mapped (${ mappedMatch.didar_title })`
								: 'Unmapped (cannot be published yet)'
						)
					),
					createElement(
						'p',
						{},
						createElement(
							'button',
							{
								type: 'button',
								className: 'button',
								onClick: () => removeExtraField( index ),
							},
							`Remove extra #${ index + 1 }`
						)
					)
				);
			} ),
			createElement(
				'p',
				{},
				createElement(
					'button',
					{
						type: 'button',
						className: 'button',
						disabled: busy,
						onClick: addExtraField,
					},
					'Add text extra field'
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
						disabled: busy || loadingAssignments,
					},
					editingServiceId ? 'Save service' : 'Create service'
				),
				editingServiceId && ' ',
				editingServiceId &&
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
		createElement( 'h3', {}, 'Existing services' ),
		services.length === 0
			? createElement( 'p', {}, 'No services configured yet.' )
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
							createElement( 'th', {}, 'Eligibility' ),
							createElement( 'th', {}, 'Extras' ),
							createElement( 'th', {}, 'Actions' )
						)
					),
					createElement(
						'tbody',
						{},
						services.map( ( service ) =>
							createElement(
								'tr',
								{ key: service.service_id },
								createElement(
									'td',
									{},
									service.names?.en || ''
								),
								createElement(
									'td',
									{ dir: 'rtl' },
									service.names?.fa || ''
								),
								createElement(
									'td',
									{ dir: 'rtl' },
									service.names?.ar || ''
								),
								createElement(
									'td',
									{},
									service.is_active ? 'Active' : 'Inactive'
								),
								createElement(
									'td',
									{},
									formatEligibility( service )
								),
								createElement(
									'td',
									{},
									`${
										( service.extras || [] ).length
									} configured (${
										( service.published_extra_keys || [] )
											.length
									} published)`
								),
								createElement(
									'td',
									{},
									createElement(
										'button',
										{
											type: 'button',
											className: 'button',
											disabled:
												busy || loadingAssignments,
											onClick: () => startEdit( service ),
										},
										'Edit'
									),
									' ',
									service.is_active &&
										createElement(
											'button',
											{
												type: 'button',
												className: 'button',
												disabled:
													busy || loadingAssignments,
												onClick: () =>
													requestDeactivate(
														service
													),
											},
											'Deactivate'
										),
									service.is_active && ' ',
									createElement(
										'button',
										{
											type: 'button',
											className: 'button',
											disabled:
												busy || loadingAssignments,
											onClick: () =>
												requestDelete( service ),
										},
										'Delete'
									)
								)
							)
						)
					)
			  )
	);
};
