/**
 * Public REST client communicating strictly with guarded IMP-035 and IMP-049 endpoints
 * using credentials ('same-origin' for mc_booking_ctx HttpOnly cookie) and X-MC-Form-Token binding.
 *
 * Also manages ephemeral opaque-hold storage (no customer PII, no CAPTCHA, no CRM metadata)
 * so page refresh preserves active holds without extending server expiry.
 */

const DEFAULT_STORAGE_KEY = 'mc_public_booking_hold_v1';

export const createPublicApi = ( {
	restRoot = '/wp-json/mahan-clinic/v1',
} = {} ) => {
	const base = String( restRoot ).replace( /\/+$/, '' );
	let formToken = '';

	const request = async (
		path,
		{ method = 'GET', body, tokenOverride } = {}
	) => {
		const headers = {
			'Content-Type': 'application/json',
		};
		const activeToken =
			typeof tokenOverride === 'string' && tokenOverride !== ''
				? tokenOverride
				: formToken;
		if ( activeToken !== '' ) {
			headers[ 'X-MC-Form-Token' ] = activeToken;
		}

		const response = await window.fetch( `${ base }${ path }`, {
			method,
			credentials: 'same-origin',
			headers,
			body: body !== undefined ? JSON.stringify( body ) : undefined,
		} );

		const data = await response.json().catch( () => ( {} ) );
		if ( ! response.ok ) {
			const error = new Error( data.message || 'Request failed.' );
			error.code = data.code || 'internal_error';
			error.status = response.status;
			error.data = data.data || {};
			throw error;
		}

		if ( typeof data.formToken === 'string' && data.formToken !== '' ) {
			formToken = data.formToken;
		}

		return data;
	};

	return {
		getFormToken: () => formToken,
		fetchServices: ( locale ) => {
			const suffix = locale
				? `?locale=${ encodeURIComponent( locale ) }`
				: '';
			return request( `/services${ suffix }` );
		},
		fetchDoctors: ( serviceId ) =>
			request( `/services/${ encodeURIComponent( serviceId ) }/doctors` ),
		fetchSlots: ( doctorId, serviceId ) => {
			const query = serviceId
				? `?serviceId=${ encodeURIComponent( serviceId ) }`
				: '';
			return request(
				`/doctors/${ encodeURIComponent( doctorId ) }/slots${ query }`
			);
		},
		acquireOrReuseHold: ( payload ) =>
			request( '/holds', {
				method: 'POST',
				body: payload,
			} ),
		releaseHold: ( { slotId, holdId, reason = 'cancel' } ) =>
			request( '/holds', {
				method: 'DELETE',
				body: {
					slotId,
					holdId,
					reason,
				},
			} ),
		createCaptcha: ( locale ) =>
			request( '/captcha', {
				method: 'POST',
				body: { locale },
			} ),
		submitBooking: ( payload ) =>
			request( '/bookings', {
				method: 'POST',
				body: payload,
			} ),
	};
};

export const savePersistedHold = (
	holdState,
	storageKey = DEFAULT_STORAGE_KEY
) => {
	try {
		if ( ! window.sessionStorage || ! holdState ) {
			return;
		}
		const safePayload = {
			serviceId: holdState.serviceId,
			doctorId: holdState.doctorId,
			slotId: holdState.slotId,
			holdId: holdState.holdId,
			issuedAt: holdState.issuedAt,
			expiresAt: holdState.expiresAt,
			localDate: holdState.localDate,
			localStartTime: holdState.localStartTime,
			siteTimezone: holdState.siteTimezone,
		};
		window.sessionStorage.setItem(
			storageKey,
			JSON.stringify( safePayload )
		);
	} catch ( error ) {
		// Ignore storage quota or disabled storage errors silently.
	}
};

export const loadPersistedHold = ( storageKey = DEFAULT_STORAGE_KEY ) => {
	try {
		if ( ! window.sessionStorage ) {
			return null;
		}
		const raw = window.sessionStorage.getItem( storageKey );
		if ( ! raw ) {
			return null;
		}
		const parsed = JSON.parse( raw );
		if (
			! parsed ||
			typeof parsed.serviceId !== 'string' ||
			typeof parsed.doctorId !== 'string' ||
			typeof parsed.slotId !== 'string' ||
			typeof parsed.holdId !== 'string' ||
			typeof parsed.expiresAt !== 'string'
		) {
			return null;
		}
		return parsed;
	} catch ( error ) {
		return null;
	}
};

export const clearPersistedHold = ( storageKey = DEFAULT_STORAGE_KEY ) => {
	try {
		if ( window.sessionStorage ) {
			window.sessionStorage.removeItem( storageKey );
		}
	} catch ( error ) {
		// Ignore storage errors silently.
	}
};
