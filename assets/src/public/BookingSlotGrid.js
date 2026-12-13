/**
 * Clinic-local 30-day calendar and slot-picker grid (FR-004 / UX / TZ §6 / IMP-037).
 *
 * All non-selectable states (unconfigured, unavailable, held, booked, past) render strictly as
 * uniform disabled controls without reasons or CRM indicators.
 */

import { createElement, useMemo } from '@wordpress/element';
import {
	buildCalendarWeeks,
	formatCalendarDate,
	formatCalendarDateWithWeekday,
	formatTime24h,
	getWeekdayHeaders,
	toPersianDigits,
} from '../admin/calendar-locale';

const formatDayChipNumber = ( localDate, locale ) => {
	const formatted = formatCalendarDate( localDate, locale );
	const parts = formatted.split( /[-/]/ );
	const day = parts[ parts.length - 1 ] || formatted;
	return locale === 'fa' ? toPersianDigits( day ) : day;
};

export const BookingSlotGrid = ( {
	grid,
	selectedDate,
	locale,
	copy,
	busy = false,
	onSelectDate,
	onSelectSlot,
} ) => {
	const horizonDates = useMemo(
		() => ( Array.isArray( grid?.horizonDates ) ? grid.horizonDates : [] ),
		[ grid ]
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

	const weeks = useMemo(
		() => buildCalendarWeeks( horizonDates, locale ),
		[ horizonDates, locale ]
	);
	const headers = useMemo( () => getWeekdayHeaders( locale ), [ locale ] );

	const activeDate =
		selectedDate && horizonDates.includes( selectedDate )
			? selectedDate
			: horizonDates[ 0 ] || '';
	const daySlots = activeDate ? slotsByDate[ activeDate ] || [] : [];

	return createElement(
		'div',
		{ className: 'mc-public-slot-grid-wrapper' },
		grid?.siteTimezone
			? createElement(
					'p',
					{ className: 'mc-public-timezone-note' },
					`${ copy.siteTimezonePrefix }: ${ grid.siteTimezone }`
			  )
			: null,
		createElement(
			'div',
			{ className: 'mc-public-calendar-scroll' },
			createElement(
				'table',
				{
					className: 'mc-public-calendar-table',
					role: 'grid',
					'aria-label': copy.chooseSlotTitle,
				},
				createElement(
					'thead',
					{},
					createElement(
						'tr',
						{},
						headers.map( ( h ) =>
							createElement(
								'th',
								{ key: h.dayIndex, scope: 'col' },
								h.label
							)
						)
					)
				),
				createElement(
					'tbody',
					{},
					weeks.map( ( week, weekIdx ) =>
						createElement(
							'tr',
							{ key: `w-${ weekIdx }` },
							week.map( ( dateStr, cellIdx ) => {
								if ( ! dateStr ) {
									return createElement( 'td', {
										key: `empty-${ weekIdx }-${ cellIdx }`,
										className: 'mc-public-day-empty',
									} );
								}

								const isSelected = dateStr === activeDate;
								const list = slotsByDate[ dateStr ] || [];
								const hasSelectable = list.some(
									( item ) => item.selectable === true
								);

								return createElement(
									'td',
									{
										key: dateStr,
										className: isSelected
											? 'mc-public-day-cell is-selected'
											: 'mc-public-day-cell',
									},
									createElement(
										'button',
										{
											type: 'button',
											className: [
												'mc-public-day-btn',
												isSelected ? 'is-selected' : '',
												hasSelectable
													? 'has-open'
													: 'no-open',
											]
												.filter( Boolean )
												.join( ' ' ),
											'aria-pressed': isSelected
												? 'true'
												: 'false',
											'data-local-date': dateStr,
											disabled: busy,
											onClick: () =>
												onSelectDate( dateStr ),
										},
										createElement(
											'span',
											{
												className:
													'mc-public-day-number',
											},
											formatDayChipNumber(
												dateStr,
												locale
											)
										)
									)
								);
							} )
						)
					)
				)
			)
		),
		activeDate
			? createElement(
					'div',
					{ className: 'mc-public-day-slots-section' },
					createElement(
						'h3',
						{ className: 'mc-public-day-slots-heading' },
						`${
							copy.slotsForDate
						} ${ formatCalendarDateWithWeekday(
							activeDate,
							locale
						) }`
					),
					daySlots.length === 0
						? createElement( 'p', {}, copy.noSlotsForDate )
						: createElement(
								'div',
								{ className: 'mc-public-slots-list' },
								daySlots.map( ( slot, idx ) => {
									const isSelectable =
										slot.selectable === true &&
										typeof slot.slotId === 'string';
									const label = formatTime24h(
										slot.localStartTime,
										locale
									);

									return createElement(
										'button',
										{
											key:
												slot.slotId ||
												`slot-${ slot.localDate }-${ slot.localStartTime }-${ idx }`,
											type: 'button',
											className: isSelectable
												? 'mc-public-slot mc-public-slot-selectable'
												: 'mc-public-slot mc-public-slot-disabled',
											disabled: ! isSelectable || busy,
											'data-slot-status': isSelectable
												? 'selectable'
												: 'disabled',
											onClick: isSelectable
												? () => onSelectSlot( slot )
												: undefined,
										},
										label
									);
								} )
						  )
			  )
			: createElement( 'p', {}, copy.selectDatePrompt )
	);
};
