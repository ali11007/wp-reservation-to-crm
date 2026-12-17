/**
 * Non-sensitive impact confirmation panel for doctor/service deactivation, deletion, and assignment removal (BR-005/020 / AC-007 / IMP-033).
 */
import { createElement, useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const getOperationMeta = () => ( {
	doctor_deactivate: {
		title: __( 'Confirm doctor deactivation', 'mahan-clinic-booking' ),
		confirmLabel: __( 'Confirm deactivation', 'mahan-clinic-booking' ),
	},
	doctor_delete: {
		title: __( 'Confirm doctor deletion', 'mahan-clinic-booking' ),
		confirmLabel: __( 'Confirm deletion', 'mahan-clinic-booking' ),
	},
	service_deactivate: {
		title: __( 'Confirm service deactivation', 'mahan-clinic-booking' ),
		confirmLabel: __( 'Confirm deactivation', 'mahan-clinic-booking' ),
	},
	service_delete: {
		title: __( 'Confirm service deletion', 'mahan-clinic-booking' ),
		confirmLabel: __( 'Confirm deletion', 'mahan-clinic-booking' ),
	},
	assignment_remove: {
		title: __( 'Confirm assignment removal', 'mahan-clinic-booking' ),
		confirmLabel: __( 'Confirm removal', 'mahan-clinic-booking' ),
	},
	service_assignments_sync: {
		title: __( 'Confirm assignment removal', 'mahan-clinic-booking' ),
		confirmLabel: __( 'Confirm and save service', 'mahan-clinic-booking' ),
	},
} );

export const ImpactConfirmationPanel = ( {
	warning,
	busy = false,
	onConfirm,
	onCancel,
} ) => {
	const [ confirmed, setConfirmed ] = useState( false );

	useEffect( () => {
		setConfirmed( false );
	}, [ warning ] );

	if ( ! warning ) {
		return null;
	}

	const operationMeta = getOperationMeta();
	const meta = operationMeta[ warning.operation ] || {
		title: __( 'Confirm catalog impact', 'mahan-clinic-booking' ),
		confirmLabel: __( 'Confirm action', 'mahan-clinic-booking' ),
	};

	const canProceed = warning.can_proceed !== false;
	const showDoctorSlots =
		warning.operation === 'doctor_delete' ||
		warning.operation === 'doctor_deactivate';

	return createElement(
		'div',
		{
			className: 'notice notice-warning inline mc-impact-confirmation',
			role: 'alertdialog',
			'aria-label': meta.title,
		},
		createElement( 'h4', {}, meta.title ),
		createElement( 'p', {}, warning.warning_message ),
		createElement(
			'ul',
			{},
			createElement(
				'li',
				{},
				sprintf(
					/* translators: %d: Number of active holds that will be invalidated. */
					__(
						'Active holds to invalidate: %d',
						'mahan-clinic-booking'
					),
					warning.active_holds_to_invalidate_count ?? 0
				)
			),
			createElement(
				'li',
				{},
				sprintf(
					/* translators: %d: Number of future booked slots. */
					__( 'Future booked slots: %d', 'mahan-clinic-booking' ),
					warning.future_booked_slots_count ?? 0
				)
			),
			createElement(
				'li',
				{},
				sprintf(
					/* translators: %d: Number of future needs-review slots. */
					__(
						'Future needs-review slots: %d',
						'mahan-clinic-booking'
					),
					warning.future_needs_review_slots_count ?? 0
				)
			),
			( warning.future_in_progress_slots_count ?? 0 ) > 0 &&
				createElement(
					'li',
					{},
					sprintf(
						/* translators: %d: Number of active booking commits currently in progress. */
						__(
							'Active booking commits in progress: %d',
							'mahan-clinic-booking'
						),
						warning.future_in_progress_slots_count
					)
				),
			showDoctorSlots &&
				createElement(
					'li',
					{},
					sprintf(
						/* translators: %d: Number of future unbooked slots. */
						__(
							'Future unbooked slots: %d',
							'mahan-clinic-booking'
						),
						warning.future_unbooked_slots_count ?? 0
					)
				),
			warning.operation === 'doctor_delete' &&
				createElement(
					'li',
					{},
					sprintf(
						/* translators: %d: Number of immutable terminal tombstones retained. */
						__(
							'Immutable terminal tombstones to retain: %d',
							'mahan-clinic-booking'
						),
						warning.tombstones_to_create_count ?? 0
					)
				),
			( warning.assigned_related_count ?? 0 ) > 0 &&
				createElement(
					'li',
					{},
					sprintf(
						/* translators: %d: Number of related assignments or doctors. */
						__(
							'Related assignments / doctors: %d',
							'mahan-clinic-booking'
						),
						warning.assigned_related_count
					)
				)
		),
		warning.admin_notification_responsibility &&
			createElement(
				'p',
				{},
				createElement(
					'strong',
					{},
					`${ __( 'Notification notice:', 'mahan-clinic-booking' ) } `
				),
				__(
					'Administrators are responsible for notifying affected customers.',
					'mahan-clinic-booking'
				)
			),
		! canProceed
			? createElement(
					'p',
					{ className: 'mc-impact-blocked' },
					sprintf(
						/* translators: %s: Blocking reason code. */
						__(
							'Action blocked (%s). Wait for active booking commits to complete or recover before retrying.',
							'mahan-clinic-booking'
						),
						warning.blocking_reason || 'booking_in_progress_active'
					)
			  )
			: createElement(
					'p',
					{},
					createElement(
						'label',
						{},
						createElement( 'input', {
							type: 'checkbox',
							checked: confirmed,
							disabled: busy,
							onChange: ( event ) =>
								setConfirmed( event.target.checked ),
						} ),
						` ${ __(
							'I understand the catalog impact and administrator notification responsibilities.',
							'mahan-clinic-booking'
						) }`
					)
			  ),
		createElement(
			'p',
			{},
			createElement(
				'button',
				{
					type: 'button',
					className: 'button button-primary',
					disabled: ! canProceed || ! confirmed || busy,
					onClick: onConfirm,
				},
				meta.confirmLabel
			),
			' ',
			createElement(
				'button',
				{
					type: 'button',
					className: 'button',
					disabled: busy,
					onClick: onCancel,
				},
				__( 'Cancel', 'mahan-clinic-booking' )
			)
		)
	);
};
