/**
 * Client-side catalog, eligibility, extra-field, and assignment validation matching IMP-010/011/013/047.
 */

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

export const validateLocalizedMap = ( names, labelPrefix = 'Name' ) => {
	const errors = {};
	const normalized = {};
	const source = names && typeof names === 'object' ? names : {};

	for ( const locale of LOCALES ) {
		const raw = source[ locale ];
		if ( typeof raw !== 'string' ) {
			errors[
				locale
			] = `${ labelPrefix } (${ locale.toUpperCase() }) is required.`;
			continue;
		}
		if ( CONTROL_CHAR_PATTERN.test( raw ) ) {
			errors[
				locale
			] = `${ labelPrefix } (${ locale.toUpperCase() }) cannot contain control characters.`;
			continue;
		}
		const trimmed = raw.trim();
		if ( trimmed.length === 0 ) {
			errors[
				locale
			] = `${ labelPrefix } (${ locale.toUpperCase() }) cannot be empty.`;
			continue;
		}
		if ( trimmed.length > MAX_TEXT_LENGTH ) {
			errors[
				locale
			] = `${ labelPrefix } (${ locale.toUpperCase() }) cannot exceed ${ MAX_TEXT_LENGTH } characters.`;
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

export const validateDoctorForm = ( form ) => {
	const errors = [];
	const localized = validateLocalizedMap( form?.names, 'Doctor name' );

	for ( const locale of LOCALES ) {
		if ( localized.errors[ locale ] ) {
			errors.push( localized.errors[ locale ] );
		}
	}

	if ( typeof form?.is_active !== 'boolean' ) {
		errors.push( 'Doctor active status must be a boolean.' );
	}

	return {
		valid: errors.length === 0,
		errors,
		payload: {
			names: localized.normalized,
			is_active: Boolean( form?.is_active ),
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
				error: `${ fieldLabel } must be a whole number between ${ MIN_ALLOWED_AGE } and ${ MAX_ALLOWED_AGE }.`,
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
				error: `${ fieldLabel } must be a whole number between ${ MIN_ALLOWED_AGE } and ${ MAX_ALLOWED_AGE }.`,
			};
		}
		const parsed = Number.parseInt( trimmed, 10 );
		if ( parsed < MIN_ALLOWED_AGE || parsed > MAX_ALLOWED_AGE ) {
			return {
				valid: false,
				error: `${ fieldLabel } must be between ${ MIN_ALLOWED_AGE } and ${ MAX_ALLOWED_AGE }.`,
			};
		}
		return { valid: true, value: parsed };
	}

	return {
		valid: false,
		error: `${ fieldLabel } must be a whole number between ${ MIN_ALLOWED_AGE } and ${ MAX_ALLOWED_AGE }.`,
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
	const localized = validateLocalizedMap( form?.names, 'Service name' );

	for ( const locale of LOCALES ) {
		if ( localized.errors[ locale ] ) {
			errors.push( localized.errors[ locale ] );
		}
	}

	if ( typeof form?.is_active !== 'boolean' ) {
		errors.push( 'Service active status must be a boolean.' );
	}

	const genderRule =
		typeof form?.gender_rule === 'string'
			? form.gender_rule.trim().toLowerCase()
			: '';
	if ( ! ALLOWED_GENDER_RULES.includes( genderRule ) ) {
		errors.push( 'Gender rule must be one of: any, male, female.' );
	}

	const minAgeResult = parseOptionalWholeAge( form?.min_age, 'Minimum age' );
	if ( ! minAgeResult.valid ) {
		errors.push( minAgeResult.error );
	}

	const maxAgeResult = parseOptionalWholeAge( form?.max_age, 'Maximum age' );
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
		errors.push( 'Minimum age cannot exceed maximum age.' );
	}

	const rawExtras = Array.isArray( form?.extras ) ? form.extras : [];
	const seenKeys = new Set();
	const normalizedExtras = [];

	rawExtras.forEach( ( extra, index ) => {
		const rowLabel = `Extra field #${ index + 1 }`;
		if ( ! extra || typeof extra !== 'object' ) {
			errors.push( `${ rowLabel } definition is invalid.` );
			return;
		}

		const type = extra.type ?? 'text';
		if ( type !== 'text' ) {
			errors.push( `${ rowLabel } must be text-only (type "text").` );
		}

		const key = typeof extra.key === 'string' ? extra.key.trim() : '';
		if ( ! EXTRA_KEY_PATTERN.test( key ) ) {
			errors.push(
				`${ rowLabel } key must start with a lowercase letter and use 2-64 lowercase letters, digits, or underscores.`
			);
		} else if ( RESERVED_FIELD_KEYS.includes( key ) ) {
			errors.push(
				`${ rowLabel } key "${ key }" collides with a reserved booking field.`
			);
		} else if ( seenKeys.has( key ) ) {
			errors.push( `${ rowLabel } duplicates key "${ key }".` );
		} else {
			seenKeys.add( key );
		}

		const labelValidation = validateLocalizedMap(
			extra.labels,
			`${ rowLabel } label`
		);
		for ( const locale of LOCALES ) {
			if ( labelValidation.errors[ locale ] ) {
				errors.push( labelValidation.errors[ locale ] );
			}
		}

		if ( typeof extra.required !== 'boolean' ) {
			errors.push( `${ rowLabel } "required" flag must be a boolean.` );
		}

		if ( typeof extra.is_public !== 'boolean' ) {
			errors.push( `${ rowLabel } "is_public" flag must be a boolean.` );
		} else if (
			extra.is_public &&
			! isExtraKeyMappedCompatible( key, mappedExtras )
		) {
			errors.push(
				`${ rowLabel } ("${
					key || 'unnamed'
				}") cannot be marked public until a developer maps it to a compatible Didar Deal field.`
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
		errors.push( 'Assigned doctors must be a list of doctor IDs.' );
	} else {
		for ( const rawId of rawDoctorIds ) {
			if (
				typeof rawId !== 'string' ||
				! UUID_PATTERN.test( rawId.trim() )
			) {
				errors.push( 'Each assigned doctor must have a valid UUID.' );
				continue;
			}
			const canonical = rawId.trim().toLowerCase();
			if ( seenDoctors.has( canonical ) ) {
				errors.push( 'Duplicate doctor assignment is not allowed.' );
				continue;
			}
			if ( ! knownDoctorIds.has( canonical ) ) {
				errors.push(
					'Assigned doctor does not exist in clinic catalog.'
				);
				continue;
			}
			seenDoctors.add( canonical );
			normalizedDoctorIds.push( canonical );
		}

		if ( normalizedDoctorIds.length === 0 ) {
			errors.push(
				'Each service requires at least one assigned doctor.'
			);
		}
	}

	return {
		valid: errors.length === 0,
		errors,
		servicePayload: {
			names: localized.normalized,
			is_active: Boolean( form?.is_active ),
			gender_rule: genderRule,
			min_age: minAgeResult.valid ? minAgeResult.value : null,
			max_age: maxAgeResult.valid ? maxAgeResult.value : null,
			extras: normalizedExtras,
		},
		assignedDoctorIds: normalizedDoctorIds,
	};
};
