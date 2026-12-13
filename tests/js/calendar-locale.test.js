import {
	buildCalendarWeeks,
	formatCalendarDate,
	formatCalendarDateWithWeekday,
	formatTime24h,
	getSlotStateLabel,
	getWeekdayHeaders,
	gregorianToJalaliAscii,
	isRtlLocale,
	toPersianDigits,
} from '../../assets/src/admin/calendar-locale';

describe( 'IMP-034 Jalali, Gregorian, RTL/LTR, and 24h calendar formatting', () => {
	test( 'converts Gregorian local dates to Jalali including leap-year Esfand 30 and shapes Persian digits separately', () => {
		expect( gregorianToJalaliAscii( '2025-03-20' ) ).toBe( '1403/12/30' );
		expect( gregorianToJalaliAscii( '2025-03-21' ) ).toBe( '1404/01/01' );
		expect( gregorianToJalaliAscii( '2026-03-20' ) ).toBe( '1404/12/29' );
		expect( toPersianDigits( '1403/12/30 09:45' ) ).toBe(
			'۱۴۰۳/۱۲/۳۰ ۰۹:۴۵'
		);

		expect( formatCalendarDate( '2025-03-20', 'fa' ) ).toBe( '۱۴۰۳/۱۲/۳۰' );
		expect( formatCalendarDate( '2025-03-20', 'ar' ) ).toBe( '2025-03-20' );
		expect( formatCalendarDate( '2025-03-20', 'en' ) ).toBe( '2025-03-20' );

		expect( formatTime24h( '14:30', 'fa' ) ).toBe( '۱۴:۳۰' );
		expect( formatTime24h( '14:30', 'ar' ) ).toBe( '14:30' );
		expect( formatTime24h( '14:30', 'en' ) ).toBe( '14:30' );
	} );

	test( 'enforces Saturday-first for Persian, Monday-first for Arabic/English, and exact RTL/LTR directions', () => {
		expect( isRtlLocale( 'fa' ) ).toBe( true );
		expect( isRtlLocale( 'ar' ) ).toBe( true );
		expect( isRtlLocale( 'en' ) ).toBe( false );

		const faHeaders = getWeekdayHeaders( 'fa' );
		expect( faHeaders[ 0 ].dayIndex ).toBe( 6 );
		expect( faHeaders[ 0 ].label ).toBe( 'شنبه' );
		expect( faHeaders[ 6 ].dayIndex ).toBe( 5 );

		const arHeaders = getWeekdayHeaders( 'ar' );
		expect( arHeaders[ 0 ].dayIndex ).toBe( 1 );
		expect( arHeaders[ 6 ].dayIndex ).toBe( 0 );

		const enHeaders = getWeekdayHeaders( 'en' );
		expect( enHeaders.map( ( h ) => h.label ) ).toEqual( [
			'Mon',
			'Tue',
			'Wed',
			'Thu',
			'Fri',
			'Sat',
			'Sun',
		] );

		// 2030-06-02 is Sunday (dayIndex 0): in fa (Sat-first) it sits in column 1; in en (Mon-first) in column 6.
		const dates = [ '2030-06-02', '2030-06-03', '2030-06-04' ];
		const faWeeks = buildCalendarWeeks( dates, 'fa' );
		expect( faWeeks[ 0 ][ 0 ] ).toBeNull();
		expect( faWeeks[ 0 ][ 1 ] ).toBe( '2030-06-02' );

		const enWeeks = buildCalendarWeeks( dates, 'en' );
		expect( enWeeks[ 0 ][ 6 ] ).toBe( '2030-06-02' );
		expect( enWeeks[ 1 ][ 0 ] ).toBe( '2030-06-03' );

		expect( formatCalendarDateWithWeekday( '2030-06-02', 'en' ) ).toBe(
			'Sun 2030-06-02'
		);
		expect( getSlotStateLabel( 'held', 'en' ) ).toBe( 'Active hold' );
		expect( getSlotStateLabel( 'held', 'fa' ) ).toBe( 'رزرو موقت فعال' );
	} );
} );
