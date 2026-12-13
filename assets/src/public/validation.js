/**
 * Client-side public details, eligibility, and mapped extra field validators mirroring IMP-036 rules.
 * Keeps numeral normalization cleanly separate from age/eligibility validation.
 */

const DIGIT_MAP = {
	'۰': '0',
	'۱': '1',
	'۲': '2',
	'۳': '3',
	'۴': '4',
	'۵': '5',
	'۶': '6',
	'۷': '7',
	'۸': '8',
	'۹': '9',
	'٠': '0',
	'١': '1',
	'٢': '2',
	'٣': '3',
	'٤': '4',
	'٥': '5',
	'٦': '6',
	'٧': '7',
	'٨': '8',
	'٩': '9',
};

export const normalizeDigitsToAscii = ( value ) =>
	String( value ).replace( /[۰-۹٠-٩]/g, ( ch ) => DIGIT_MAP[ ch ] || ch );

const hasControlChars = ( value ) =>
	// eslint-disable-next-line no-control-regex
	/[\x00-\x1F\x7F]/.test( String( value ) );

export const isLikelyValidMobile = ( rawValue ) => {
	if ( typeof rawValue !== 'string' ) {
		return false;
	}
	const stripped = normalizeDigitsToAscii( rawValue )
		.trim()
		.replace( /[\s\-()]/g, '' );
	if ( /^\+[1-9]\d{6,14}$/.test( stripped ) ) {
		return true;
	}
	if ( /^00[1-9]\d{6,14}$/.test( stripped ) ) {
		return true;
	}
	return /^09\d{9}$/.test( stripped );
};

export const parseWholeAge = ( rawValue ) => {
	if ( typeof rawValue === 'number' ) {
		return Number.isInteger( rawValue ) ? rawValue : null;
	}
	if ( typeof rawValue !== 'string' || hasControlChars( rawValue ) ) {
		return null;
	}
	const normalized = normalizeDigitsToAscii( rawValue ).trim();
	if ( ! /^\d+$/.test( normalized ) ) {
		return null;
	}
	return Number.parseInt( normalized, 10 );
};

export const validateCustomerDetails = ( formValues, service, copy ) => {
	const errors = {};
	const firstName = String( formValues.firstName || '' ).trim();
	const lastName = String( formValues.lastName || '' ).trim();

	if ( firstName === '' || hasControlChars( firstName ) ) {
		errors.first_name = copy.errFirstNameRequired;
	} else if ( firstName.length > 191 ) {
		errors.first_name = copy.errNameTooLong;
	}

	if ( lastName === '' || hasControlChars( lastName ) ) {
		errors.last_name = copy.errLastNameRequired;
	} else if ( lastName.length > 191 ) {
		errors.last_name = copy.errNameTooLong;
	}

	if ( ! isLikelyValidMobile( formValues.mobile ) ) {
		errors.mobile = copy.errMobileRequired;
	}

	const ageNum = parseWholeAge( formValues.age );
	if ( ageNum === null || ageNum < 0 || ageNum > 150 ) {
		errors.age = copy.errAgeInvalid;
	} else if (
		service &&
		( ( typeof service.minAge === 'number' && ageNum < service.minAge ) ||
			( typeof service.maxAge === 'number' && ageNum > service.maxAge ) )
	) {
		errors.age = copy.errAgeOutOfRange;
	}

	const gender = String( formValues.gender || '' ).trim();
	if ( gender !== 'female' && gender !== 'male' ) {
		errors.gender = copy.errGenderRequired;
	} else if (
		service &&
		service.genderRule &&
		service.genderRule !== 'any' &&
		service.genderRule !== gender
	) {
		errors.gender = copy.errGenderIneligible;
	}

	const publishedExtras = Array.isArray( service?.extras )
		? service.extras
		: [];
	const extrasInput = formValues.extras || {};
	for ( const extra of publishedExtras ) {
		const val = String( extrasInput[ extra.key ] || '' ).trim();
		if ( extra.required && val === '' ) {
			errors[ `extras.${ extra.key }` ] = copy.errExtraRequired;
		} else if ( hasControlChars( val ) || val.length > 191 ) {
			errors[ `extras.${ extra.key }` ] = copy.errNameTooLong;
		}
	}

	return errors;
};
