/**
 * Non-sensitive impact confirmation panel for doctor/service deactivation, deletion, and assignment removal (BR-005/020 / AC-007 / IMP-033).
 */
import { createElement, useEffect, useState } from '@wordpress/element';

const OPERATION_META = {
	doctor_deactivate: {
		title: 'Confirm doctor deactivation',
		confirmLabel: 'Confirm deactivation',
	},
	doctor_delete: {
		title: 'Confirm doctor deletion',
		confirmLabel: 'Confirm deletion',
	},
	service_deactivate: {
		title: 'Confirm service deactivation',
		confirmLabel: 'Confirm deactivation',
	},
	service_delete: {
		title: 'Confirm service deletion',
		confirmLabel: 'Confirm deletion',
	},
	assignment_remove: {
		title: 'Confirm assignment removal',
		confirmLabel: 'Confirm removal',
	},
	service_assignments_sync: {
		title: 'Confirm assignment removal',
		confirmLabel: 'Confirm and save service',
	},
};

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

	const meta = OPERATION_META[ warning.operation ] || {
		title: 'Confirm catalog impact',
		confirmLabel: 'Confirm action',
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
				`Active holds to invalidate: ${
					warning.active_holds_to_invalidate_count ?? 0
				}`
			),
			createElement(
				'li',
				{},
				`Future booked slots: ${
					warning.future_booked_slots_count ?? 0
				}`
			),
			createElement(
				'li',
				{},
				`Future needs-review slots: ${
					warning.future_needs_review_slots_count ?? 0
				}`
			),
			( warning.future_in_progress_slots_count ?? 0 ) > 0 &&
				createElement(
					'li',
					{},
					`Active booking commits in progress: ${ warning.future_in_progress_slots_count }`
				),
			showDoctorSlots &&
				createElement(
					'li',
					{},
					`Future unbooked slots: ${
						warning.future_unbooked_slots_count ?? 0
					}`
				),
			warning.operation === 'doctor_delete' &&
				createElement(
					'li',
					{},
					`Immutable terminal tombstones to retain: ${
						warning.tombstones_to_create_count ?? 0
					}`
				),
			( warning.assigned_related_count ?? 0 ) > 0 &&
				createElement(
					'li',
					{},
					`Related assignments / doctors: ${ warning.assigned_related_count }`
				)
		),
		warning.admin_notification_responsibility &&
			createElement(
				'p',
				{},
				createElement( 'strong', {}, 'Notification notice: ' ),
				'Administrators are responsible for notifying affected customers.'
			),
		! canProceed
			? createElement(
					'p',
					{ className: 'mc-impact-blocked' },
					`Action blocked (${
						warning.blocking_reason || 'booking_in_progress_active'
					}). Wait for active booking commits to complete or recover before retrying.`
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
						' I understand the catalog impact and administrator notification responsibilities.'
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
				'Cancel'
			)
		)
	);
};
