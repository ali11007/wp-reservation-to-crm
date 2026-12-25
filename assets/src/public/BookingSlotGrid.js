/**
 * Clinic-local 30-day calendar and slot-picker (FR-004 / UX / TZ §6 / IMP-037).
 * Only dates in the server horizon are navigable, and only server-confirmed slots can be held.
 */

import {
	createElement,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import {
	buildCalendarMonths,
	formatCalendarDate,
	formatCalendarDateWithWeekday,
	formatTime24h,
	getWeekdayHeaders,
} from '../admin/calendar-locale';
import { formatTimezoneLabel } from './translations';

const formatDayChipNumber = ( localDate, locale ) => {
	const formatted = formatCalendarDate( localDate, locale );
	const parts = formatted.split( /[-/]/ );
	return parts[ parts.length - 1 ] || formatted;
};

export const BookingSlotGrid = ( {
	grid,
	selectedDate,
	locale,
	copy,
	doctorName = '',
	timezoneLabel = '',
	busy = false,
	onSelectDate,
	onSelectSlot,
} ) => {
	const horizonDates = useMemo(
		() => ( Array.isArray( grid?.horizonDates ) ? grid.horizonDates : [] ),
		[ grid ]
	);
	const horizonDateSet = useMemo(
		() => new Set( horizonDates ),
		[ horizonDates ]
	);
	const slotsByDate = useMemo( () => {
		const grouped = {};
		const list = Array.isArray( grid?.slots ) ? grid.slots : [];
		for ( const item of list ) {
			if ( ! item || typeof item.localDate !== 'string' ) {
				continue;
			}
			if ( ! grouped[ item.localDate ] ) {
				grouped[ item.localDate ] = [];
			}
			grouped[ item.localDate ].push( item );
		}
		return grouped;
	}, [ grid ] );
	const months = useMemo(
		() => buildCalendarMonths( horizonDates, locale ),
		[ horizonDates, locale ]
	);
	const headers = useMemo( () => getWeekdayHeaders( locale ), [ locale ] );
	const activeDate =
		selectedDate && horizonDateSet.has( selectedDate )
			? selectedDate
			: horizonDates[ 0 ] || '';
	const activeMonthKey = months.find( ( month ) =>
		month.weeks.some( ( week ) => week.includes( activeDate ) )
	)?.key;
	const [ visibleMonthKey, setVisibleMonthKey ] = useState(
		activeMonthKey || months[ 0 ]?.key || ''
	);

	useEffect( () => {
		if ( activeMonthKey ) {
			setVisibleMonthKey( activeMonthKey );
		}
	}, [ activeMonthKey ] );

	const visibleMonthIndex = months.findIndex(
		( month ) => month.key === visibleMonthKey
	);
	const safeMonthIndex = visibleMonthIndex >= 0 ? visibleMonthIndex : 0;
	const visibleMonth = months[ safeMonthIndex ];
	const daySlots = activeDate ? slotsByDate[ activeDate ] || [] : [];

	let slotsContent;
	if ( ! activeDate ) {
		slotsContent = createElement( 'p', {}, copy.selectDatePrompt );
	} else if ( daySlots.length === 0 ) {
		slotsContent = createElement(
			'p',
			{ role: 'status' },
			copy.noSlotsForDate
		);
	} else {
		slotsContent = createElement(
			'div',
			{
				className: 'mc-public-slots-list',
				role: 'group',
				'aria-label': `${
					copy.slotsForDate
				} ${ formatCalendarDateWithWeekday( activeDate, locale ) }`,
				'aria-live': 'polite',
				'aria-busy': busy,
			},
			daySlots.map( ( slot, index ) => {
				const isSelectable =
					slot.selectable === true && typeof slot.slotId === 'string';
				const label = formatTime24h( slot.localStartTime, locale );

				return createElement(
					'button',
					{
						key:
							slot.slotId ||
							`slot-${ slot.localDate }-${ slot.localStartTime }-${ index }`,
						type: 'button',
						className: isSelectable
							? 'mc-public-slot mc-public-slot-selectable'
							: 'mc-public-slot mc-public-slot-disabled',
						disabled: ! isSelectable || busy,
						'aria-disabled': ! isSelectable || busy,
						'aria-label': label,
						onClick: isSelectable
							? () => onSelectSlot( slot )
							: undefined,
					},
					label
				);
			} )
		);
	}

	return createElement(
		'div',
		{ className: 'mc-public-slot-grid-wrapper' },
		grid?.siteTimezone
			? createElement(
					'p',
					{ className: 'mc-public-timezone-note' },
					`${ copy.siteTimezonePrefix }: ${
						timezoneLabel ||
						formatTimezoneLabel( grid.siteTimezone )
					}`
			  )
			: null,
		createElement(
			'div',
			{ className: 'mc-public-availability-layout' },
			createElement(
				'section',
				{
					className: 'mc-public-calendar-panel',
					'aria-label': copy.chooseSlotTitle,
				},
				createElement(
					'h3',
					{ className: 'mc-public-availability-heading' },
					`${ copy.availabilityForDoctor } ${ doctorName }`
				),
				visibleMonth
					? createElement(
							'div',
							{ className: 'mc-public-month-navigation' },
							createElement(
								'button',
								{
									type: 'button',
									className: 'mc-public-month-nav-btn',
									'aria-label': copy.monthPrevious,
									disabled: busy || safeMonthIndex === 0,
									onClick: () =>
										setVisibleMonthKey(
											months[ safeMonthIndex - 1 ].key
										),
								},
								createElement(
									'span',
									{ 'aria-hidden': 'true' },
									'‹'
								)
							),
							createElement(
								'strong',
								{
									className: 'mc-public-month-title',
									'aria-live': 'polite',
								},
								visibleMonth.label
							),
							createElement(
								'button',
								{
									type: 'button',
									className: 'mc-public-month-nav-btn',
									'aria-label': copy.monthNext,
									disabled:
										busy ||
										safeMonthIndex >= months.length - 1,
									onClick: () =>
										setVisibleMonthKey(
											months[ safeMonthIndex + 1 ].key
										),
								},
								createElement(
									'span',
									{ 'aria-hidden': 'true' },
									'›'
								)
							)
					  )
					: null,
				visibleMonth
					? createElement(
							'div',
							{ className: 'mc-public-calendar-scroll' },
							createElement(
								'table',
								{
									className: 'mc-public-calendar-table',
									'aria-label': visibleMonth.label,
								},
								createElement(
									'thead',
									{},
									createElement(
										'tr',
										{},
										headers.map( ( header ) =>
											createElement(
												'th',
												{
													key: header.dayIndex,
													scope: 'col',
												},
												header.label
											)
										)
									)
								),
								createElement(
									'tbody',
									{},
									visibleMonth.weeks.map(
										( week, weekIndex ) =>
											createElement(
												'tr',
												{ key: `week-${ weekIndex }` },
												week.map(
													( date, dayIndex ) => {
														if ( ! date ) {
															return createElement(
																'td',
																{
																	key: `empty-${ weekIndex }-${ dayIndex }`,
																	className:
																		'mc-public-day-empty',
																}
															);
														}

														const inHorizon =
															horizonDateSet.has(
																date
															);
														const isSelected =
															date === activeDate;
														const hasAvailability =
															(
																slotsByDate[
																	date
																] || []
															).some(
																( slot ) =>
																	slot.selectable ===
																	true
															);

														return createElement(
															'td',
															{ key: date },
															createElement(
																'button',
																{
																	type: 'button',
																	className: [
																		'mc-public-day-btn',
																		isSelected
																			? 'is-selected'
																			: '',
																		! inHorizon ||
																		! hasAvailability
																			? 'no-open'
																			: 'has-open',
																	]
																		.filter(
																			Boolean
																		)
																		.join(
																			' '
																		),
																	'aria-pressed':
																		isSelected,
																	'aria-label':
																		formatCalendarDateWithWeekday(
																			date,
																			locale
																		),
																	disabled:
																		busy ||
																		! inHorizon,
																	onClick:
																		() => {
																			setVisibleMonthKey(
																				visibleMonth.key
																			);
																			onSelectDate(
																				date
																			);
																		},
																},
																formatDayChipNumber(
																	date,
																	locale
																)
															)
														);
													}
												)
											)
									)
								)
							)
					  )
					: createElement( 'p', {}, copy.selectDatePrompt ),
				createElement(
					'ul',
					{
						className: 'mc-public-calendar-legend',
						'aria-label': copy.chooseSlotTitle,
					},
					createElement(
						'li',
						{},
						createElement( 'span', {
							className: 'is-available',
							'aria-hidden': 'true',
						} ),
						copy.calendarAvailable
					),
					createElement(
						'li',
						{},
						createElement( 'span', {
							className: 'is-unavailable',
							'aria-hidden': 'true',
						} ),
						copy.calendarUnavailable
					)
				)
			),
			createElement(
				'section',
				{
					className: 'mc-public-times-panel',
					'aria-label': copy.availableTimesHeading,
				},
				createElement(
					'h3',
					{ className: 'mc-public-day-slots-heading' },
					activeDate
						? `${
								copy.slotsForDate
						  } ${ formatCalendarDateWithWeekday(
								activeDate,
								locale
						  ) }`
						: copy.availableTimesHeading
				),
				slotsContent
			)
		)
	);
};
