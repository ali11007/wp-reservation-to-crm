import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

describe( 'JS test harness baseline', () => {
	test( 'WordPress React element and i18n packages resolve under Jest', () => {
		const element = createElement(
			'div',
			{ dir: 'rtl' },
			__( 'Booking', 'mahan-clinic-booking' )
		);

		expect( element.type ).toBe( 'div' );
		expect( element.props.dir ).toBe( 'rtl' );
		expect( element.props.children ).toBe( 'Booking' );
	} );
} );
