/**
 * Shared restricted REST client for administrator endpoints (IMP-032 / IMP-033 / IMP-034 / IMP-047 / IMP-048).
 */

import { __ } from '@wordpress/i18n';

export const getAdminConfig = () => window.MahanClinicBookingAdmin || {};

export const getResponseHeader = ( headers, name ) => {
	if ( ! headers || ! name ) {
		return null;
	}
	if ( typeof headers.get === 'function' ) {
		return headers.get( name );
	}
	const target = name.toLowerCase();
	for ( const key of Object.keys( headers ) ) {
		if ( key.toLowerCase() === target ) {
			return headers[ key ];
		}
	}
	return null;
};

export const adminRequestWithMeta = async (
	path,
	{ method = 'GET', body, headers = {} } = {}
) => {
	const config = getAdminConfig();
	const response = await window.fetch(
		`${ config.restRoot || '' }${ path }`,
		{
			method,
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce || '',
				...headers,
			},
			body: body !== undefined ? JSON.stringify( body ) : undefined,
		}
	);

	const data = await response.json().catch( () => ( {} ) );
	if ( ! response.ok ) {
		const error = new Error(
			data.message ||
				__(
					'The requested change could not be saved.',
					'mahan-clinic-booking'
				)
		);
		error.code = data.code || '';
		error.status = response.status;
		error.data = data.data || {};
		throw error;
	}

	return {
		data,
		status: response.status,
		headers: response.headers,
	};
};

export const adminRequest = async ( path, method = 'GET', body ) => {
	const result = await adminRequestWithMeta( path, { method, body } );
	return result.data;
};
