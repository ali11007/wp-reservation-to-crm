/**
 * Shared inline WordPress admin notice component (IMP-032 / IMP-033).
 */
import { createElement } from '@wordpress/element';

export const Notice = ( { message, type = 'error' } ) =>
	message
		? createElement(
				'div',
				{ className: `notice notice-${ type } inline` },
				createElement( 'p', {}, message )
		  )
		: null;
