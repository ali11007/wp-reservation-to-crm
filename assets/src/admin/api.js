/**
 * Shared restricted REST client for administrator endpoints (IMP-032 / IMP-033 / IMP-047).
 */

export const getAdminConfig = () => window.MahanClinicBookingAdmin || {};

export const adminRequest = async ( path, method = 'GET', body ) => {
	const config = getAdminConfig();
	const response = await window.fetch(
		`${ config.restRoot || '' }${ path }`,
		{
			method,
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce || '',
			},
			body: body !== undefined ? JSON.stringify( body ) : undefined,
		}
	);

	const data = await response.json().catch( () => ( {} ) );
	if ( ! response.ok ) {
		const error = new Error(
			data.message || 'The requested change could not be saved.'
		);
		error.code = data.code || '';
		error.status = response.status;
		error.data = data.data || {};
		throw error;
	}

	return data;
};
