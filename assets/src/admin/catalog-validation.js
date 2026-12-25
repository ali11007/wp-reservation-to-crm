/**
 * Client-side catalog, eligibility, extra-field, and assignment validation matching IMP-010/011/013/047.
 */

import { __, sprintf } from '@wordpress/i18n';

export const LOCALES = [ 'fa', 'ar', 'en' ];
export const MAX_TEXT_LENGTH = 191;
export const ALLOWED_GENDER_RULES = [ 'any', 'male', 'female' ];
export const MIN_ALLOWED_AGE = 0;
export const MAX_ALLOWED_AGE = 150;
export const EXTRA_KEY_PATTERN = /^[a-z][a-z0-9_]{1,63}$/;
export const UUID_PATTERN =
	/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export const RESERVED_FIELD_KEYS = [
	'first_name',
	'last_name',
	'mobile',
	'phone',
	'age',
	'gender',
	'service_id',
	'doctor_id',
	'slot_id',
	'hold_id',
	'terms',
	'terms_accepted',
	'captcha',
	'captcha_challenge_id',
	'captcha_answer',
	'form_token',
];

const CONTROL_CHAR_PATTERN = /[\u0000-\u001F\u007F]/;

export const validateLocalizedMap = (
	names,
	labelPrefix = __( 'Name', 'mahan-clinic-booking' )
) => {
	const errors = {};
	const normalized = {};
	const source = names && typeof names === 'object' ? names : {};

	for ( const locale of LOCALES ) {
		const raw = source[ locale ];
		const upperLocale = locale.toUpperCase();
		if ( typeof raw !== 'string' ) {
			errors[ locale ] = sprintf(
				/* translators: 1: Field label prefix, 2: Uppercase locale code. */
				__( '%1$s (%2$s) is required.', 'mahan-clinic-booking' ),
				labelPrefix,
				upperLocale
			);
			continue;
		}
		if ( CONTROL_CHAR_PATTERN.test( raw ) ) {
			errors[ locale ] = sprintf(
				/* translators: 1: Field label prefix, 2: Uppercase locale code. */
				__(
					'%1$s (%2$s) cannot contain control characters.',
					'mahan-clinic-booking'
				),
				labelPrefix,
				upperLocale
			);
			continue;
		}
		const trimmed = raw.trim();
		if ( trimmed.length === 0 ) {
			errors[ locale ] = sprintf(
				/* translators: 1: Field label prefix, 2: Uppercase locale code. */
				__( '%1$s (%2$s) cannot be empty.', 'mahan-clinic-booking' ),
				labelPrefix,
				upperLocale
			);
			continue;
		}
		if ( trimmed.length > MAX_TEXT_LENGTH ) {
			errors[ locale ] = sprintf(
				/* translators: 1: Field label prefix, 2: Uppercase locale code, 3: Maximum character count. */
				__(
					'%1$s (%2$s) cannot exceed %3$d characters.',
					'mahan-clinic-booking'
				),
				labelPrefix,
				upperLocale,
				MAX_TEXT_LENGTH
			);
			continue;
		}
		normalized[ locale ] = trimmed;
	}

	return {
		valid: Object.keys( errors ).length === 0,
		errors,
		normalized,
	};
};

export const parseOptionalThumbnailId = ( rawValue ) => {
	if ( rawValue === null || rawValue === undefined || rawValue === '' ) {
		return { valid: true, value: null };
	}

	if ( typeof rawValue === 'number' ) {
		if ( Number.isInteger( rawValue ) && rawValue >= 1 ) {
			return { valid: true, value: rawValue };
		}
		return {
			valid: false,
			error: __(
				'Thumbnail attachment ID must be a positive whole number.',
				'mahan-clinic-booking'
			),
		};
	}

	if ( typeof rawValue === 'string' && /^\d+$/.test( rawValue.trim() ) ) {
		const parsed = Number.parseInt( rawValue.trim(), 10 );
		if ( parsed >= 1 ) {
			return { valid: true, value: parsed };
		}
	}

	return {
		valid: false,
		error: __(
			'Thumbnail attachment ID must be a positive whole number.',
			'mahan-clinic-booking'
		),
	};
};

export const validateDoctorForm = ( form ) => {
	const errors = [];
	const localized = validateLocalizedMap(
		form?.names,
		__( 'Doctor name', 'mahan-clinic-booking' )
	);

	for ( const locale of LOCALES ) {
		if ( localized.errors[ locale ] ) {
			errors.push( localized.errors[ locale ] );
		}
	}

	if ( typeof form?.is_active !== 'boolean' ) {
		errors.push(
			__(
				'Doctor active status must be a boolean.',
				'mahan-clinic-booking'
			)
		);
	}

	const thumbnailResult = parseOptionalThumbnailId( form?.thumbnail_id );
	if ( ! thumbnailResult.valid ) {
		errors.push( thumbnailResult.error );
	}

	return {
		valid: errors.length === 0,
		errors,
		payload: {
			names: localized.normalized,
			is_active: Boolean( form?.is_active ),
			thumbnail_id: thumbnailResult.valid ? thumbnailResult.value : null,
		},
	};
};

export const parseOptionalWholeAge = ( rawValue, fieldLabel ) => {
	if ( rawValue === null || rawValue === undefined ) {
		return { valid: true, value: null };
	}

	if ( typeof rawValue === 'number' ) {
		if (
			! Number.isInteger( rawValue ) ||
			rawValue < MIN_ALLOWED_AGE ||
			rawValue > MAX_ALLOWED_AGE
		) {
			return {
				valid: false,
				error: sprintf(
					/* translators: 1: Age field label, 2: Minimum age, 3: Maximum age. */
					__(
						'%1$s must be a whole number between %2$d and %3$d.',
						'mahan-clinic-booking'
					),
					fieldLabel,
					MIN_ALLOWED_AGE,
					MAX_ALLOWED_AGE
				),
			};
		}
		return { valid: true, value: rawValue };
	}

	if ( typeof rawValue === 'string' ) {
		const trimmed = rawValue.trim();
		if ( trimmed === '' ) {
			return { valid: true, value: null };
		}
		if ( ! /^\d+$/.test( trimmed ) ) {
			return {
				valid: false,
				error: sprintf(
					/* translators: 1: Age field label, 2: Minimum age, 3: Maximum age. */
					__(
						'%1$s must be a whole number between %2$d and %3$d.',
						'mahan-clinic-booking'
					),
					fieldLabel,
					MIN_ALLOWED_AGE,
					MAX_ALLOWED_AGE
				),
			};
		}
		const parsed = Number.parseInt( trimmed, 10 );
		if ( parsed < MIN_ALLOWED_AGE || parsed > MAX_ALLOWED_AGE ) {
			return {
				valid: false,
				error: sprintf(
					/* translators: 1: Age field label, 2: Minimum age, 3: Maximum age. */
					__(
						'%1$s must be between %2$d and %3$d.',
						'mahan-clinic-booking'
					),
					fieldLabel,
					MIN_ALLOWED_AGE,
					MAX_ALLOWED_AGE
				),
			};
		}
		return { valid: true, value: parsed };
	}

	return {
		valid: false,
		error: sprintf(
			/* translators: 1: Age field label, 2: Minimum age, 3: Maximum age. */
			__(
				'%1$s must be a whole number between %2$d and %3$d.',
				'mahan-clinic-booking'
			),
			fieldLabel,
			MIN_ALLOWED_AGE,
			MAX_ALLOWED_AGE
		),
	};
};

export const isExtraKeyMappedCompatible = ( key, mappedExtras = [] ) => {
	const normalizedKey = typeof key === 'string' ? key.trim() : '';
	if ( ! normalizedKey ) {
		return false;
	}
	return mappedExtras.some(
		( item ) =>
			item &&
			item.local_key === normalizedKey &&
			item.is_compatible === true
	);
};

export const validateServiceForm = (
	form,
	availableDoctors = [],
	mappedExtras = []
) => {
	const errors = [];
	const localized = validateLocalizedMap(
		form?.names,
		__( 'Service name', 'mahan-clinic-booking' )
	);

	for ( const locale of LOCALES ) {
		if ( localized.errors[ locale ] ) {
			errors.push( localized.errors[ locale ] );
		}
	}

	if ( typeof form?.is_active !== 'boolean' ) {
		errors.push(
			__(
				'Service active status must be a boolean.',
				'mahan-clinic-booking'
			)
		);
	}

	const thumbnailResult = parseOptionalThumbnailId( form?.thumbnail_id );
	if ( ! thumbnailResult.valid ) {
		errors.push( thumbnailResult.error );
	}

	const genderRule =
		typeof form?.gender_rule === 'string'
			? form.gender_rule.trim().toLowerCase()
			: '';
	if ( ! ALLOWED_GENDER_RULES.includes( genderRule ) ) {
		errors.push(
			__(
				'Gender rule must be one of: any, male, female.',
				'mahan-clinic-booking'
			)
		);
	}

	const minAgeResult = parseOptionalWholeAge(
		form?.min_age,
		__( 'Minimum age', 'mahan-clinic-booking' )
	);
	if ( ! minAgeResult.valid ) {
		errors.push( minAgeResult.error );
	}

	const maxAgeResult = parseOptionalWholeAge(
		form?.max_age,
		__( 'Maximum age', 'mahan-clinic-booking' )
	);
	if ( ! maxAgeResult.valid ) {
		errors.push( maxAgeResult.error );
	}

	if (
		minAgeResult.valid &&
		maxAgeResult.valid &&
		minAgeResult.value !== null &&
		maxAgeResult.value !== null &&
		minAgeResult.value > maxAgeResult.value
	) {
		errors.push(
			__(
				'Minimum age cannot exceed maximum age.',
				'mahan-clinic-booking'
			)
		);
	}

	const rawExtras = Array.isArray( form?.extras ) ? form.extras : [];
	const seenKeys = new Set();
	const normalizedExtras = [];

	rawExtras.forEach( ( extra, index ) => {
		const rowLabel = sprintf(
			/* translators: %d: 1-based extra field row number. */
			__( 'Extra field #%d', 'mahan-clinic-booking' ),
			index + 1
		);
		if ( ! extra || typeof extra !== 'object' ) {
			errors.push(
				sprintf(
					/* translators: %s: Extra field row label. */
					__( '%s definition is invalid.', 'mahan-clinic-booking' ),
					rowLabel
				)
			);
			return;
		}

		const type = extra.type ?? 'text';
		if ( type !== 'text' ) {
			errors.push(
				sprintf(
					/* translators: %s: Extra field row label. */
					__(
						'%s must be text-only (type "text").',
						'mahan-clinic-booking'
					),
					rowLabel
				)
			);
		}

		const key = typeof extra.key === 'string' ? extra.key.trim() : '';
		if ( ! EXTRA_KEY_PATTERN.test( key ) ) {
			errors.push(
				sprintf(
					/* translators: %s: Extra field row label. */
					__(
						'%s key must start with a lowercase letter and use 2–64 lowercase letters, digits, or underscores.',
						'mahan-clinic-booking'
					),
					rowLabel
				)
			);
		} else if ( RESERVED_FIELD_KEYS.includes( key ) ) {
			errors.push(
				sprintf(
					/* translators: 1: Extra field row label, 2: Field key name. */
					__(
						'%1$s key "%2$s" collides with a reserved booking field.',
						'mahan-clinic-booking'
					),
					rowLabel,
					key
				)
			);
		} else if ( seenKeys.has( key ) ) {
			errors.push(
				sprintf(
					/* translators: 1: Extra field row label, 2: Field key name. */
					__( '%1$s duplicates key "%2$s".', 'mahan-clinic-booking' ),
					rowLabel,
					key
				)
			);
		} else {
			seenKeys.add( key );
		}

		const labelValidation = validateLocalizedMap(
			extra.labels,
			sprintf(
				/* translators: %s: Extra field row label. */
				__( '%s label', 'mahan-clinic-booking' ),
				rowLabel
			)
		);
		for ( const locale of LOCALES ) {
			if ( labelValidation.errors[ locale ] ) {
				errors.push( labelValidation.errors[ locale ] );
			}
		}

		if ( typeof extra.required !== 'boolean' ) {
			errors.push(
				sprintf(
					/* translators: %s: Extra field row label. */
					__(
						'%s "required" flag must be a boolean.',
						'mahan-clinic-booking'
					),
					rowLabel
				)
			);
		}

		if ( typeof extra.is_public !== 'boolean' ) {
			errors.push(
				sprintf(
					/* translators: %s: Extra field row label. */
					__(
						'%s "is_public" flag must be a boolean.',
						'mahan-clinic-booking'
					),
					rowLabel
				)
			);
		} else if (
			extra.is_public &&
			! isExtraKeyMappedCompatible( key, mappedExtras )
		) {
			errors.push(
				sprintf(
					/* translators: 1: Extra field row label, 2: Field key name. */
					__(
						'%1$s ("%2$s") cannot be marked public until a developer maps it to a compatible Didar Deal field.',
						'mahan-clinic-booking'
					),
					rowLabel,
					key || __( 'unnamed', 'mahan-clinic-booking' )
				)
			);
		}

		normalizedExtras.push( {
			key,
			type: 'text',
			labels: labelValidation.normalized,
			required: Boolean( extra.required ),
			is_public: Boolean( extra.is_public ),
		} );
	} );

	const knownDoctorIds = new Set(
		( Array.isArray( availableDoctors ) ? availableDoctors : [] )
			.map( ( doctor ) => doctor?.doctor_id )
			.filter(
				( id ) => typeof id === 'string' && UUID_PATTERN.test( id )
			)
			.map( ( id ) => id.trim().toLowerCase() )
	);

	const rawDoctorIds = Array.isArray( form?.assigned_doctor_ids )
		? form.assigned_doctor_ids
		: null;
	const seenDoctors = new Set();
	const normalizedDoctorIds = [];

	if ( ! rawDoctorIds ) {
		errors.push(
			__(
				'Assigned doctors must be a list of doctor IDs.',
				'mahan-clinic-booking'
			)
		);
	} else {
		for ( const rawId of rawDoctorIds ) {
			if (
				typeof rawId !== 'string' ||
				! UUID_PATTERN.test( rawId.trim() )
			) {
				errors.push(
					__(
						'Each assigned doctor must have a valid UUID.',
						'mahan-clinic-booking'
					)
				);
				continue;
			}
			const canonical = rawId.trim().toLowerCase();
			if ( seenDoctors.has( canonical ) ) {
				errors.push(
					__(
						'Duplicate doctor assignment is not allowed.',
						'mahan-clinic-booking'
					)
				);
				continue;
			}
			if ( ! knownDoctorIds.has( canonical ) ) {
				errors.push(
					__(
						'Assigned doctor does not exist in clinic catalog.',
						'mahan-clinic-booking'
					)
				);
				continue;
			}
			seenDoctors.add( canonical );
			normalizedDoctorIds.push( canonical );
		}

		if ( normalizedDoctorIds.length === 0 ) {
			errors.push(
				__(
					'Each service requires at least one assigned doctor.',
					'mahan-clinic-booking'
				)
			);
		}
	}

	return {
		valid: errors.length === 0,
		errors,
		servicePayload: {
			names: localized.normalized,
			is_active: Boolean( form?.is_active ),
			thumbnail_id: thumbnailResult.valid ? thumbnailResult.value : null,
			gender_rule: genderRule,
			min_age: minAgeResult.valid ? minAgeResult.value : null,
			max_age: maxAgeResult.valid ? maxAgeResult.value : null,
			extras: normalizedExtras,
		},
		assignedDoctorIds: normalizedDoctorIds,
	};
};
