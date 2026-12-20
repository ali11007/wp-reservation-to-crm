/**
 * Active 10-minute server-hold banner with live countdown and explicit cancel action (FR-005 / UX / IMP-037).
 */

import { createElement } from '@wordpress/element';
import { formatCalendarDate, formatTime24h } from '../admin/calendar-locale';
import { formatCountdownMmSs, formatTimezoneLabel } from './translations';

export const HoldCountdownBanner = ( {
	hold,
	remainingMs,
	locale,
	copy,
	timezoneLabel = '',
	busy = false,
	onCancel,
} ) => {
	if ( ! hold ) {
		return null;
	}

	const formattedDate = formatCalendarDate( hold.localDate, locale );
	const formattedTime = formatTime24h( hold.localStartTime, locale );
	const countdownText = formatCountdownMmSs( remainingMs, locale );

	return createElement(
		'aside',
		{
			className: 'mc-public-hold-banner',
			role: 'region',
			'aria-label': copy.holdBannerTitle,
		},
		createElement(
			'div',
			{ className: 'mc-public-hold-info' },
			createElement( 'strong', {}, copy.holdBannerTitle ),
			createElement(
				'div',
				{ className: 'mc-public-hold-meta' },
				`${ formattedDate } · ${ formattedTime } (${
					timezoneLabel || formatTimezoneLabel( hold.siteTimezone )
				})`
			),
			createElement(
				'div',
				{ className: 'mc-public-hold-timer' },
				`${ copy.holdBannerRemaining }: `,
				createElement(
					'time',
					{
						dir: 'ltr',
						role: 'timer',
						'aria-label': copy.holdBannerRemaining,
						'data-testid': 'mc-hold-countdown',
					},
					countdownText
				)
			),
			createElement(
				'p',
				{ className: 'mc-public-hold-warning' },
				copy.holdExpiryWarning
			)
		),
		onCancel
			? createElement(
					'button',
					{
						type: 'button',
						className: 'mc-public-btn mc-public-btn-secondary',
						disabled: busy,
						onClick: onCancel,
					},
					copy.cancelBooking
			  )
			: null
	);
};
