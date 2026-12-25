/**
 * Step-matched skeleton loading placeholders for real async transitions in [mahan_clinic_booking].
 */

import { createElement } from '@wordpress/element';

const renderCardSkeletons = ( { count, compact } ) =>
	createElement(
		'div',
		{ className: 'mc-public-loading-skeleton', 'aria-hidden': 'true' },
		Array.from( { length: count }, ( _, idx ) =>
			createElement(
				'div',
				{
					key: idx,
					className: compact
						? 'mc-public-skeleton-card is-compact'
						: 'mc-public-skeleton-card',
				},
				createElement( 'span', {
					className: 'mc-public-skeleton-indicator',
				} ),
				createElement( 'span', {
					className: 'mc-public-skeleton-thumb',
				} ),
				createElement(
					'div',
					{ className: 'mc-public-skeleton-card-lines' },
					createElement( 'span', {
						className: 'mc-public-skeleton-title',
					} ),
					compact
						? null
						: createElement( 'span', {
								className: 'mc-public-skeleton-detail',
						  } )
				)
			)
		)
	);

const renderSlotSkeleton = () =>
	createElement(
		'div',
		{
			className: 'mc-public-skeleton-slots-wrapper',
			'aria-hidden': 'true',
		},
		createElement( 'span', {
			className: 'mc-public-skeleton-bar mc-public-skeleton-timezone',
		} ),
		createElement(
			'div',
			{ className: 'mc-public-availability-layout' },
			createElement(
				'div',
				{ className: 'mc-public-calendar-panel' },
				createElement( 'span', {
					className:
						'mc-public-skeleton-bar mc-public-skeleton-heading',
				} ),
				createElement(
					'div',
					{ className: 'mc-public-month-navigation' },
					createElement( 'span', {
						className:
							'mc-public-skeleton-bar mc-public-skeleton-nav-btn',
					} ),
					createElement( 'span', {
						className:
							'mc-public-skeleton-bar mc-public-skeleton-month',
					} ),
					createElement( 'span', {
						className:
							'mc-public-skeleton-bar mc-public-skeleton-nav-btn',
					} )
				),
				createElement(
					'div',
					{ className: 'mc-public-skeleton-calendar-grid' },
					Array.from( { length: 35 }, ( _, idx ) =>
						createElement( 'span', {
							key: idx,
							className:
								'mc-public-skeleton-bar mc-public-skeleton-day',
						} )
					)
				)
			),
			createElement(
				'div',
				{ className: 'mc-public-times-panel' },
				createElement( 'span', {
					className:
						'mc-public-skeleton-bar mc-public-skeleton-heading',
				} ),
				createElement(
					'div',
					{ className: 'mc-public-skeleton-slots-grid' },
					Array.from( { length: 6 }, ( _, idx ) =>
						createElement( 'span', {
							key: idx,
							className:
								'mc-public-skeleton-bar mc-public-skeleton-slot-pill',
						} )
					)
				)
			)
		)
	);

const renderDetailsSkeleton = ( { showHoldPlaceholder } ) =>
	createElement(
		'div',
		{
			className: 'mc-public-skeleton-details-wrapper',
			'aria-hidden': 'true',
		},
		showHoldPlaceholder
			? createElement(
					'div',
					{ className: 'mc-public-skeleton-hold-banner' },
					createElement(
						'div',
						{ className: 'mc-public-skeleton-hold-lines' },
						createElement( 'span', {
							className:
								'mc-public-skeleton-bar mc-public-skeleton-line-lg',
						} ),
						createElement( 'span', {
							className:
								'mc-public-skeleton-bar mc-public-skeleton-line-md',
						} )
					),
					createElement( 'span', {
						className:
							'mc-public-skeleton-bar mc-public-skeleton-timer-pill',
					} )
			  )
			: null,
		createElement(
			'div',
			{ className: 'mc-public-details-grid' },
			Array.from( { length: 4 }, ( _, idx ) =>
				createElement(
					'div',
					{
						key: idx,
						className:
							'mc-public-form-row mc-public-skeleton-form-field',
					},
					createElement( 'span', {
						className:
							'mc-public-skeleton-bar mc-public-skeleton-label',
					} ),
					createElement( 'span', {
						className:
							'mc-public-skeleton-bar mc-public-skeleton-input',
					} )
				)
			),
			createElement(
				'div',
				{
					className:
						'mc-public-form-row mc-public-field-gender mc-public-skeleton-form-field',
				},
				createElement( 'span', {
					className:
						'mc-public-skeleton-bar mc-public-skeleton-label',
				} ),
				createElement( 'span', {
					className:
						'mc-public-skeleton-bar mc-public-skeleton-input',
				} )
			)
		)
	);

const renderTermsCaptchaSkeleton = () =>
	createElement(
		'div',
		{ className: 'mc-public-verification-form', 'aria-hidden': 'true' },
		createElement(
			'div',
			{ className: 'mc-public-terms-panel' },
			createElement( 'span', {
				className: 'mc-public-skeleton-bar mc-public-skeleton-heading',
			} ),
			createElement(
				'div',
				{ className: 'mc-public-skeleton-terms-lines' },
				createElement( 'span', {
					className:
						'mc-public-skeleton-bar mc-public-skeleton-line-full',
				} ),
				createElement( 'span', {
					className:
						'mc-public-skeleton-bar mc-public-skeleton-line-full',
				} ),
				createElement( 'span', {
					className:
						'mc-public-skeleton-bar mc-public-skeleton-line-lg',
				} ),
				createElement( 'span', {
					className:
						'mc-public-skeleton-bar mc-public-skeleton-line-md',
				} )
			)
		),
		createElement(
			'div',
			{ className: 'mc-public-terms-acceptance' },
			createElement( 'span', {
				className: 'mc-public-skeleton-bar mc-public-skeleton-checkbox',
			} ),
			createElement( 'span', {
				className: 'mc-public-skeleton-bar mc-public-skeleton-line-lg',
			} )
		),
		createElement(
			'div',
			{ className: 'mc-public-captcha-panel' },
			createElement( 'span', {
				className: 'mc-public-skeleton-bar mc-public-skeleton-label',
			} ),
			createElement( 'span', {
				className:
					'mc-public-skeleton-bar mc-public-skeleton-captcha-box',
			} ),
			createElement( 'span', {
				className: 'mc-public-skeleton-bar mc-public-skeleton-btn',
			} ),
			createElement( 'span', {
				className: 'mc-public-skeleton-bar mc-public-skeleton-input',
			} )
		)
	);

export const CaptchaPromptSkeleton = ( { label } ) =>
	createElement(
		'div',
		{
			className:
				'mc-public-captcha-prompt mc-public-skeleton-captcha-prompt',
			role: 'status',
			'aria-busy': 'true',
		},
		createElement( 'span', { className: 'mc-public-sr-only' }, label ),
		createElement( 'span', {
			className: 'mc-public-skeleton-bar mc-public-skeleton-prompt-bar',
			'aria-hidden': 'true',
		} )
	);

export const StepSkeleton = ( {
	variant,
	message,
	showHoldPlaceholder = false,
	isInitial = false,
} ) => {
	let body = null;
	if ( variant === 'doctor_selection' ) {
		body = renderCardSkeletons( { count: 3, compact: true } );
	} else if ( variant === 'slot_selection' ) {
		body = renderSlotSkeleton();
	} else if ( variant === 'details' ) {
		body = renderDetailsSkeleton( { showHoldPlaceholder } );
	} else if ( variant === 'terms_captcha' ) {
		body = renderTermsCaptchaSkeleton();
	} else {
		body = renderCardSkeletons( { count: 4, compact: false } );
	}

	const className = isInitial
		? 'mc-booking-loading'
		: 'mc-booking-loading mc-public-step-skeleton';

	return createElement(
		'div',
		{
			className,
			role: 'status',
			'aria-busy': 'true',
			'data-skeleton-variant': variant,
		},
		createElement(
			'p',
			{ className: 'mc-public-loading-message' },
			message
		),
		body
	);
};
