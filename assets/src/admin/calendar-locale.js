/**
 * Presentation-only Jalali/Gregorian calendar layout, RTL/LTR, and numeral shaping (TZ §6 / BR-017 / FR-024 / IMP-034).
 *
 * All date/time inputs are already clinic-local Gregorian YYYY-MM-DD and 24-hour HH:mm values
 * projected by the server from UTC instants. Never consult browser/OS local timezone here.
 */

export const CALENDAR_LOCALES = [
	{ id: 'fa', label: 'فارسی (Jalali · RTL)' },
	{ id: 'ar', label: 'العربية (Gregorian · RTL)' },
	{ id: 'en', label: 'English (Gregorian · LTR)' },
];

const PERSIAN_DIGITS = [ '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' ];

const WEEKDAY_NAMES = {
	// Indexed by JS getUTCDay() (0 = Sunday .. 6 = Saturday).
	fa: [
		'یکشنبه',
		'دوشنبه',
		'سه‌شنبه',
		'چهارشنبه',
		'پنج‌شنبه',
		'جمعه',
		'شنبه',
	],
	ar: [
		'الأحد',
		'الاثنين',
		'الثلاثاء',
		'الأربعاء',
		'الخميس',
		'الجمعة',
		'السبت',
	],
	en: [ 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ],
};

const PERSIAN_DATE_FORMATTER = new Intl.DateTimeFormat( 'en-US-u-ca-persian', {
	timeZone: 'UTC',
	year: 'numeric',
	month: '2-digit',
	day: '2-digit',
} );

export const isRtlLocale = ( locale ) => locale === 'fa' || locale === 'ar';

export const toPersianDigits = ( value ) =>
	String( value ).replace(
		/\d/g,
		( digit ) => PERSIAN_DIGITS[ Number( digit ) ]
	);

export const getGregorianDayOfWeek = ( localDate ) => {
	const parsed = new Date( `${ localDate }T12:00:00Z` );
	return parsed.getUTCDay();
};

export const gregorianToJalaliAscii = ( localDate ) => {
	const parts = PERSIAN_DATE_FORMATTER.formatToParts(
		new Date( `${ localDate }T12:00:00Z` )
	);
	const map = {};
	for ( const part of parts ) {
		map[ part.type ] = part.value;
	}
	return `${ map.year }/${ map.month }/${ map.day }`;
};

export const getWeekdayOrder = ( locale ) =>
	locale === 'fa' ? [ 6, 0, 1, 2, 3, 4, 5 ] : [ 1, 2, 3, 4, 5, 6, 0 ];

export const getWeekdayHeaders = ( locale ) => {
	const names = WEEKDAY_NAMES[ locale ] || WEEKDAY_NAMES.en;
	return getWeekdayOrder( locale ).map( ( dayIndex ) => ( {
		dayIndex,
		label: names[ dayIndex ],
	} ) );
};

export const buildCalendarWeeks = ( horizonDates, locale ) => {
	if ( ! Array.isArray( horizonDates ) || horizonDates.length === 0 ) {
		return [];
	}

	const order = getWeekdayOrder( locale );
	const firstDayIndex = getGregorianDayOfWeek( horizonDates[ 0 ] );
	const leadingEmptyCount = Math.max( 0, order.indexOf( firstDayIndex ) );
	const cells = [];

	for ( let i = 0; i < leadingEmptyCount; i++ ) {
		cells.push( null );
	}
	for ( const localDate of horizonDates ) {
		cells.push( localDate );
	}
	while ( cells.length % 7 !== 0 ) {
		cells.push( null );
	}

	const weeks = [];
	for ( let offset = 0; offset < cells.length; offset += 7 ) {
		weeks.push( cells.slice( offset, offset + 7 ) );
	}
	return weeks;
};

const getCalendarMonthKey = ( localDate, locale ) => {
	if ( locale === 'fa' ) {
		const parts = PERSIAN_DATE_FORMATTER.formatToParts(
			new Date( `${ localDate }T12:00:00Z` )
		);
		const year = parts.find( ( part ) => part.type === 'year' )?.value;
		const month = parts.find( ( part ) => part.type === 'month' )?.value;
		return `${ year }-${ month }`;
	}
	return localDate.slice( 0, 7 );
};

const shiftIsoDate = ( localDate, offset ) => {
	const date = new Date( `${ localDate }T12:00:00Z` );
	date.setUTCDate( date.getUTCDate() + offset );
	return date.toISOString().slice( 0, 10 );
};

export const buildCalendarMonths = ( horizonDates, locale ) => {
	if ( ! Array.isArray( horizonDates ) || horizonDates.length === 0 ) {
		return [];
	}

	const monthKeys = [
		...new Set(
			horizonDates.map( ( localDate ) =>
				getCalendarMonthKey( localDate, locale )
			)
		),
	];
	const weekdayOrder = getWeekdayOrder( locale );
	const monthFormatter = new Intl.DateTimeFormat(
		locale === 'fa' ? 'fa-IR-u-ca-persian' : locale,
		{ timeZone: 'UTC', month: 'long', year: 'numeric' }
	);

	return monthKeys.map( ( key ) => {
		const seedDate = horizonDates.find(
			( localDate ) => getCalendarMonthKey( localDate, locale ) === key
		);
		let firstDate = seedDate;
		let lastDate = seedDate;
		while (
			getCalendarMonthKey( shiftIsoDate( firstDate, -1 ), locale ) === key
		) {
			firstDate = shiftIsoDate( firstDate, -1 );
		}
		while (
			getCalendarMonthKey( shiftIsoDate( lastDate, 1 ), locale ) === key
		) {
			lastDate = shiftIsoDate( lastDate, 1 );
		}

		const cells = Array.from(
			{
				length: Math.max(
					0,
					weekdayOrder.indexOf( getGregorianDayOfWeek( firstDate ) )
				),
			},
			() => null
		);
		for (
			let date = firstDate;
			date <= lastDate;
			date = shiftIsoDate( date, 1 )
		) {
			cells.push( date );
		}
		while ( cells.length % 7 !== 0 ) {
			cells.push( null );
		}

		const weeks = [];
		for ( let offset = 0; offset < cells.length; offset += 7 ) {
			weeks.push( cells.slice( offset, offset + 7 ) );
		}

		return {
			key,
			label: monthFormatter.format(
				new Date( `${ seedDate }T12:00:00Z` )
			),
			weeks,
		};
	} );
};

export const formatCalendarDate = ( localDate, locale ) => {
	if ( ! localDate ) {
		return '';
	}
	if ( locale === 'fa' ) {
		return toPersianDigits( gregorianToJalaliAscii( localDate ) );
	}
	return localDate;
};

export const formatCalendarDateWithWeekday = ( localDate, locale ) => {
	if ( ! localDate ) {
		return '';
	}
	const names = WEEKDAY_NAMES[ locale ] || WEEKDAY_NAMES.en;
	const weekday = names[ getGregorianDayOfWeek( localDate ) ];
	return `${ weekday } ${ formatCalendarDate( localDate, locale ) }`;
};

export const formatTime24h = ( localTimeHm, locale ) => {
	if ( ! localTimeHm ) {
		return '';
	}
	if ( locale === 'fa' ) {
		return toPersianDigits( localTimeHm );
	}
	return localTimeHm;
};

export const SLOT_STATE_LABELS = {
	fa: {
		available: 'باز',
		held: 'رزرو موقت فعال',
		unavailable: 'غیرفعال',
		unconfigured: 'تنظیم‌نشده',
		booked: 'رزروشده (قفل)',
		booking_in_progress: 'در حال ثبت نهایی (قفل)',
		needs_review_locked: 'نیازمند بررسی (قفل)',
	},
	ar: {
		available: 'متاح',
		held: 'محجوز مؤقتًا',
		unavailable: 'معطل',
		unconfigured: 'غير مهيأ',
		booked: 'محجوز (مقفل)',
		booking_in_progress: 'قيد التأكيد (مقفل)',
		needs_review_locked: 'يتطلب مراجعة (مقفل)',
	},
	en: {
		available: 'Available',
		held: 'Active hold',
		unavailable: 'Disabled',
		unconfigured: 'Unconfigured',
		booked: 'Booked (locked)',
		booking_in_progress: 'Booking in progress (locked)',
		needs_review_locked: 'Needs review (locked)',
	},
};

export const getSlotStateLabel = ( effectiveState, locale ) => {
	const table = SLOT_STATE_LABELS[ locale ] || SLOT_STATE_LABELS.en;
	return table[ effectiveState ] || effectiveState;
};
