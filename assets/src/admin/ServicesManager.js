/**
 * Localized Service catalog, eligibility, text-extra, doctor-assignment, and impact confirmation UI (BR-004/005/020 / AC-007 / IMP-033).
 */
import {
	createElement,
	useCallback,
	useEffect,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { adminRequest } from './api';
import {
	ALLOWED_GENDER_RULES,
	LOCALES,
	isExtraKeyMappedCompatible,
	validateServiceForm,
} from './catalog-validation';
import { ImpactConfirmationPanel } from './ImpactConfirmationPanel';
import { Notice } from './Notice';
import { CatalogTableThumbnail, ThumbnailPicker } from './ThumbnailPicker';

const createEmptyServiceForm = () => ( {
	names: { fa: '', ar: '', en: '' },
	is_active: true,
	thumbnail_id: null,
	thumbnail_url: null,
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
			thumbnail_id: service.thumbnail_id ?? null,
			thumbnail_url: service.thumbnail_url ?? null,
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
				setNotice(
					__(
						'Service created and doctors assigned.',
						'mahan-clinic-booking'
					)
				);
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
			setNotice(
				__( 'Service and assignments saved.', 'mahan-clinic-booking' )
			);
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
					sprintf(
						/* translators: %d: Number of removed doctor assignments. */
						__(
							'Service saved (%d doctor assignment(s) removed).',
							'mahan-clinic-booking'
						),
						removedCount
					)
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
					sprintf(
						/* translators: %d: Number of invalidated active holds. */
						__(
							'Service deactivated (%d active hold(s) invalidated).',
							'mahan-clinic-booking'
						),
						holdsCount
					)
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
				setNotice(
					__(
						'Service deactivated and saved.',
						'mahan-clinic-booking'
					)
				);
			} else if ( type === 'delete' ) {
				await adminRequest( `/services/${ serviceId }`, 'DELETE', {
					confirm_impact: true,
				} );
				if ( editingServiceId === serviceId ) {
					resetEditor();
				}
				setPendingImpact( null );
				await load();
				setNotice( __( 'Service deleted.', 'mahan-clinic-booking' ) );
			}
		} catch ( confirmError ) {
			setError( confirmError.message );
		} finally {
			setBusy( false );
		}
	};

	const getGenderRuleLabel = ( rule ) => {
		if ( rule === 'male' ) {
			return __( 'male', 'mahan-clinic-booking' );
		}
		if ( rule === 'female' ) {
			return __( 'female', 'mahan-clinic-booking' );
		}
		return __( 'any', 'mahan-clinic-booking' );
	};

	const formatEligibility = ( service ) => {
		const genderText = sprintf(
			/* translators: %s: Gender eligibility rule (any, male, or female). */
			__( 'Gender: %s', 'mahan-clinic-booking' ),
			getGenderRuleLabel( service.gender_rule || 'any' )
		);
		const hasMin =
			service.min_age !== null && service.min_age !== undefined;
		const hasMax =
			service.max_age !== null && service.max_age !== undefined;
		if ( ! hasMin && ! hasMax ) {
			return sprintf(
				/* translators: %s: Gender eligibility text. */
				__( '%s, Age: any', 'mahan-clinic-booking' ),
				genderText
			);
		}
		return sprintf(
			/* translators: 1: Gender eligibility text, 2: Minimum age or 0, 3: Maximum age or infinity symbol. */
			__( '%1$s, Age: %2$s–%3$s', 'mahan-clinic-booking' ),
			genderText,
			hasMin ? service.min_age : '0',
			hasMax ? service.max_age : '∞'
		);
	};

	return createElement(
		'div',
		{ className: 'mc-services-manager' },
		createElement( 'h2', {}, __( 'Services', 'mahan-clinic-booking' ) ),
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
			editingServiceId
				? __( 'Edit service', 'mahan-clinic-booking' )
				: __( 'Add service', 'mahan-clinic-booking' )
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
						`${ sprintf(
							/* translators: %s: Uppercase locale code (FA, AR, or EN). */
							__( 'Service name (%s)', 'mahan-clinic-booking' ),
							locale.toUpperCase()
						) } `,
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
			createElement( ThumbnailPicker, {
				label: __( 'Service thumbnail image', 'mahan-clinic-booking' ),
				thumbnailId: form.thumbnail_id,
				thumbnailUrl: form.thumbnail_url,
				disabled: busy,
				onChange: ( next ) =>
					setForm( ( prev ) => ( {
						...prev,
						thumbnail_id: next.thumbnail_id,
						thumbnail_url: next.thumbnail_url,
					} ) ),
			} ),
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
					` ${ __(
						'Active (visible in public booking)',
						'mahan-clinic-booking'
					) }`
				)
			),
			createElement(
				'p',
				{},
				createElement(
					'label',
					{},
					`${ __( 'Allowed gender', 'mahan-clinic-booking' ) } `,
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
								getGenderRuleLabel( rule )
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
					`${ __(
						'Minimum age (optional)',
						'mahan-clinic-booking'
					) } `,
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
					`${ __(
						'Maximum age (optional)',
						'mahan-clinic-booking'
					) } `,
					createElement( 'input', {
						type: 'text',
						inputMode: 'numeric',
						value: form.max_age,
						onChange: ( event ) =>
							setForm( { ...form, max_age: event.target.value } ),
					} )
				)
			),
			createElement(
				'h4',
				{},
				__( 'Assigned doctors', 'mahan-clinic-booking' )
			),
			doctors.length === 0
				? createElement(
						'p',
						{ className: 'description' },
						__(
							'No doctors available. Create at least one doctor in the Doctors tab before saving a service.',
							'mahan-clinic-booking'
						)
				  )
				: createElement(
						'fieldset',
						{},
						createElement(
							'legend',
							{ className: 'screen-reader-text' },
							__( 'Assigned doctors', 'mahan-clinic-booking' )
						),
						loadingAssignments &&
							createElement(
								'p',
								{},
								__(
									'Loading assigned doctors…',
									'mahan-clinic-booking'
								)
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
									}${
										doctor.is_active
											? ''
											: ` ${ __(
													'(Inactive)',
													'mahan-clinic-booking'
											  ) }`
									}`
								)
							)
						)
				  ),
			createElement(
				'h4',
				{},
				__( 'Text-only extra fields', 'mahan-clinic-booking' )
			),
			createElement(
				'p',
				{ className: 'description' },
				__(
					'Extra fields remain unpublished until a developer maps their stable key to a compatible Didar Deal field.',
					'mahan-clinic-booking'
				)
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
						sprintf(
							/* translators: %d: 1-based extra field row number. */
							__( 'Extra field #%d', 'mahan-clinic-booking' ),
							index + 1
						)
					),
					createElement(
						'p',
						{},
						createElement(
							'label',
							{},
							`${ __( 'Stable key', 'mahan-clinic-booking' ) } `,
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
								`${ sprintf(
									/* translators: %s: Uppercase locale code (FA, AR, or EN). */
									__( 'Label (%s)', 'mahan-clinic-booking' ),
									locale.toUpperCase()
								) } `,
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
							` ${ __(
								'Required when published',
								'mahan-clinic-booking'
							) }`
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
							` ${ __(
								'Publish to public booking form',
								'mahan-clinic-booking'
							) }`
						),
						' ',
						createElement(
							'span',
							{ className: 'description' },
							isMappedCompatible
								? sprintf(
										/* translators: %s: Mapped Didar CRM field title. */
										__(
											'Mapped (%s)',
											'mahan-clinic-booking'
										),
										mappedMatch.didar_title
								  )
								: __(
										'Unmapped (cannot be published yet)',
										'mahan-clinic-booking'
								  )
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
							sprintf(
								/* translators: %d: 1-based extra field row number. */
								__(
									'Remove extra #%d',
									'mahan-clinic-booking'
								),
								index + 1
							)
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
					__( 'Add text extra field', 'mahan-clinic-booking' )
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
					editingServiceId
						? __( 'Save service', 'mahan-clinic-booking' )
						: __( 'Create service', 'mahan-clinic-booking' )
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
						__( 'Cancel edit', 'mahan-clinic-booking' )
					)
			)
		),
		createElement(
			'h3',
			{},
			__( 'Existing services', 'mahan-clinic-booking' )
		),
		services.length === 0
			? createElement(
					'p',
					{},
					__( 'No services configured yet.', 'mahan-clinic-booking' )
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
							createElement(
								'th',
								{ className: 'mc-catalog-image-col' },
								__( 'Image', 'mahan-clinic-booking' )
							),
							createElement(
								'th',
								{},
								__( 'English', 'mahan-clinic-booking' )
							),
							createElement(
								'th',
								{},
								__( 'Persian', 'mahan-clinic-booking' )
							),
							createElement(
								'th',
								{},
								__( 'Arabic', 'mahan-clinic-booking' )
							),
							createElement(
								'th',
								{},
								__( 'Status', 'mahan-clinic-booking' )
							),
							createElement(
								'th',
								{},
								__( 'Eligibility', 'mahan-clinic-booking' )
							),
							createElement(
								'th',
								{},
								__( 'Extras', 'mahan-clinic-booking' )
							),
							createElement(
								'th',
								{},
								__( 'Actions', 'mahan-clinic-booking' )
							)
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
									{ className: 'mc-catalog-image-col' },
									createElement( CatalogTableThumbnail, {
										thumbnailUrl:
											service.thumbnail_url || null,
									} )
								),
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
									service.is_active
										? __( 'Active', 'mahan-clinic-booking' )
										: __(
												'Inactive',
												'mahan-clinic-booking'
										  )
								),
								createElement(
									'td',
									{},
									formatEligibility( service )
								),
								createElement(
									'td',
									{},
									sprintf(
										/* translators: 1: Total configured extra fields, 2: Number of published extra fields. */
										__(
											'%1$d configured (%2$d published)',
											'mahan-clinic-booking'
										),
										( service.extras || [] ).length,
										( service.published_extra_keys || [] )
											.length
									)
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
										__( 'Edit', 'mahan-clinic-booking' )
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
											__(
												'Deactivate',
												'mahan-clinic-booking'
											)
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
										__( 'Delete', 'mahan-clinic-booking' )
									)
								)
							)
						)
					)
			  )
	);
};
