<?php
/**
 * Doctors domain service implementing authorized CRUD, calendar-revision initialization, deactivation, and deletion boundaries (IMP-010).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use MahanClinic\Booking\Booking\Slots\DoctorSlotRepository;
use MahanClinic\Booking\Booking\Slots\SlotState;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Uuid;

/**
 * Enforces manage_options authorization, explicit fa/ar/en names, active eligibility, and transactional deletion tombstones.
 */
final class DoctorService {

	/**
	 * Doctor repository.
	 *
	 * @var DoctorRepository
	 */
	private DoctorRepository $doctors;

	/**
	 * Slot repository used for future-slot locking and tombstone inspection on deactivation/deletion.
	 *
	 * @var DoctorSlotRepository
	 */
	private DoctorSlotRepository $slots;

	/**
	 * Explicit UTC transaction runner.
	 *
	 * @var TransactionRunner
	 */
	private TransactionRunner $transactions;

	/**
	 * Capability guard enforcing manage_options on administrative actions.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Optional impact hook for Phase 4/5 hold invalidation.
	 *
	 * @var DoctorImpactHookInterface|null
	 */
	private ?DoctorImpactHookInterface $impact_hook;

	/**
	 * Optional acting admin user ID provider returning ?int.
	 *
	 * @var callable|null
	 */
	private $current_user_id_provider;

	/**
	 * Optional thumbnail attachment validator callable(int): bool.
	 *
	 * @var callable|null
	 */
	private $thumbnail_validator;

	/**
	 * Constructor.
	 *
	 * @param DoctorRepository               $doctors                  Doctor repository.
	 * @param DoctorSlotRepository           $slots                    Slot repository.
	 * @param TransactionRunner              $transactions             Transaction runner.
	 * @param CapabilityGuard                $capability_guard         Capability guard.
	 * @param DoctorImpactHookInterface|null $impact_hook              Optional deactivation/deletion impact hook.
	 * @param callable|null                  $current_user_id_provider Optional current WordPress user ID resolver.
	 * @param callable|null                  $thumbnail_validator      Optional image attachment validator callable(int): bool.
	 */
	public function __construct(
		DoctorRepository $doctors,
		DoctorSlotRepository $slots,
		TransactionRunner $transactions,
		CapabilityGuard $capability_guard,
		?DoctorImpactHookInterface $impact_hook = null,
		?callable $current_user_id_provider = null,
		?callable $thumbnail_validator = null
	) {
		$this->doctors                  = $doctors;
		$this->slots                    = $slots;
		$this->transactions             = $transactions;
		$this->capability_guard         = $capability_guard;
		$this->impact_hook              = $impact_hook;
		$this->current_user_id_provider = $current_user_id_provider;
		$this->thumbnail_validator      = $thumbnail_validator;
	}

	/**
	 * Creates a doctor together with its mc_calendar_revisions row in one atomic transaction.
	 *
	 * @param array<string, mixed> $localized_names Explicit 'fa', 'ar', 'en' name map.
	 * @param bool                 $is_active       Initial active state (default true).
	 * @param int|null             $thumbnail_id    Optional WordPress image attachment ID.
	 * @return DoctorRecord
	 * @throws CatalogValidationException When unauthorized, localized names, or thumbnail ID are invalid.
	 */
	public function create( array $localized_names, bool $is_active = true, ?int $thumbnail_id = null ): DoctorRecord {
		$this->assert_admin_authorized();

		$names = LocalizedNameSet::from_array( $localized_names );
		CatalogThumbnailSupport::assert_valid_thumbnail_id( $thumbnail_id, $this->thumbnail_validator );
		$doctor_id = Uuid::generate_v4_binary();
		$actor_id  = $this->resolve_current_user_id();

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $doctor_id, $names, $is_active, $actor_id, $thumbnail_id ): DoctorRecord {
				unset( $conn );

				return $this->doctors->insert_with_calendar_revision( $doctor_id, $names, $is_active, $actor_id, $thumbnail_id );
			}
		);
	}

	/**
	 * Updates a doctor's localized names, active status, and optional thumbnail (retaining config and handling deactivation safely).
	 *
	 * @param string               $doctor_uuid      Canonical doctor UUID string.
	 * @param array<string, mixed> $localized_names  Explicit 'fa', 'ar', 'en' name map.
	 * @param bool                 $is_active        Desired active flag.
	 * @param int|null             $thumbnail_id     Optional WordPress image attachment ID (null clears when $update_thumbnail is true).
	 * @param bool                 $update_thumbnail When false, preserves existing thumbnail_id.
	 * @return DoctorRecord
	 * @throws CatalogValidationException When unauthorized, UUID/thumbnail is invalid, or doctor is missing.
	 */
	public function update(
		string $doctor_uuid,
		array $localized_names,
		bool $is_active,
		?int $thumbnail_id = null,
		bool $update_thumbnail = false
	): DoctorRecord {
		$this->assert_admin_authorized();

		$doctor_binary = $this->parse_doctor_uuid( $doctor_uuid );
		$names         = LocalizedNameSet::from_array( $localized_names );
		if ( $update_thumbnail ) {
			CatalogThumbnailSupport::assert_valid_thumbnail_id( $thumbnail_id, $this->thumbnail_validator );
		}
		$actor_id = $this->resolve_current_user_id();

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $doctor_binary, $names, $is_active, $actor_id, $thumbnail_id, $update_thumbnail ): DoctorRecord {
				unset( $conn );

				$existing = $this->doctors->lock_by_id( $doctor_binary );
				if ( null === $existing ) {
					throw new CatalogValidationException( 'Doctor record not found.' );
				}

				$this->doctors->lock_calendar_revision( $doctor_binary );
				$deactivating = $existing->is_active() && ! $is_active;

				if ( $deactivating ) {
					$future_slots = $this->slots->lock_future_doctor_slots( $doctor_binary );
					if ( null !== $this->impact_hook ) {
						$this->impact_hook->on_doctor_deactivating( $existing, $future_slots );
					}
					$this->doctors->increment_calendar_revision( $doctor_binary, $actor_id );
				}

				$resolved_thumbnail = $update_thumbnail ? $thumbnail_id : $existing->thumbnail_id();

				return $this->doctors->update_doctor( $doctor_binary, $names, $is_active, $resolved_thumbnail );
			}
		);
	}

	/**
	 * Deactivates a doctor while retaining configuration and slots, removing booking eligibility.
	 *
	 * @param string $doctor_uuid Canonical doctor UUID string.
	 * @return DoctorRecord
	 */
	public function deactivate( string $doctor_uuid ): DoctorRecord {
		$this->assert_admin_authorized();

		$doctor_binary = $this->parse_doctor_uuid( $doctor_uuid );
		$actor_id      = $this->resolve_current_user_id();

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $doctor_binary, $actor_id ): DoctorRecord {
				unset( $conn );

				$existing = $this->doctors->lock_by_id( $doctor_binary );
				if ( null === $existing ) {
					throw new CatalogValidationException( 'Doctor record not found.' );
				}

				$this->doctors->lock_calendar_revision( $doctor_binary );

				if ( $existing->is_active() ) {
					$future_slots = $this->slots->lock_future_doctor_slots( $doctor_binary );
					if ( null !== $this->impact_hook ) {
						$this->impact_hook->on_doctor_deactivating( $existing, $future_slots );
					}
					$this->doctors->increment_calendar_revision( $doctor_binary, $actor_id );
				}

				return $this->doctors->update_doctor( $doctor_binary, $existing->names(), false, $existing->thumbnail_id() );
			}
		);
	}

	/**
	 * Deletes a doctor in an atomic transaction, creating immutable tombstones for future terminal slots and removing unbooked config.
	 *
	 * Blocks deletion if a future slot currently holds an active booking_in_progress commit lease.
	 *
	 * @param string $doctor_uuid Canonical doctor UUID string.
	 * @return array{deleted:bool,tombstones_created:int}
	 * @throws CatalogValidationException When unauthorized, UUID is invalid, doctor is missing, or commit lease is in progress.
	 */
	public function delete( string $doctor_uuid ): array {
		$this->assert_admin_authorized();

		$doctor_binary = $this->parse_doctor_uuid( $doctor_uuid );
		$actor_id      = $this->resolve_current_user_id();

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $doctor_binary, $actor_id ): array {
				unset( $conn );

				$existing = $this->doctors->lock_by_id( $doctor_binary );
				if ( null === $existing ) {
					throw new CatalogValidationException( 'Doctor record not found.' );
				}

				$this->doctors->lock_calendar_revision( $doctor_binary );
				$future_slots = $this->slots->lock_future_doctor_slots( $doctor_binary );

				foreach ( $future_slots as $slot ) {
					if ( SlotState::BOOKING_IN_PROGRESS === $slot->state() ) {
						throw new CatalogValidationException( 'Cannot delete doctor while a booking commit lease is in progress.' );
					}
				}

				if ( null !== $this->impact_hook ) {
					$this->impact_hook->on_doctor_deleting( $existing, $future_slots );
				}

				$tombstones_created = 0;
				foreach ( $future_slots as $slot ) {
					if ( SlotState::is_terminal_tombstone_state( $slot->state() ) ) {
						$this->doctors->insert_doctor_deletion_tombstone( $existing, $slot );
						++$tombstones_created;
					}
				}

				$this->doctors->increment_calendar_revision( $doctor_binary, $actor_id );
				$deleted = $this->doctors->delete_doctor_and_configuration_rows( $doctor_binary );

				return [
					'deleted'            => $deleted,
					'tombstones_created' => $tombstones_created,
				];
			}
		);
	}

	/**
	 * Lists all doctors (active and inactive) for authorized administrators.
	 *
	 * @return DoctorRecord[]
	 */
	public function list_for_admin(): array {
		$this->assert_admin_authorized();

		return $this->doctors->list_all();
	}

	/**
	 * Fetches a single doctor (active or inactive) for authorized administrators.
	 *
	 * @param string $doctor_uuid Canonical doctor UUID string.
	 * @return DoctorRecord|null
	 */
	public function get_for_admin( string $doctor_uuid ): ?DoctorRecord {
		$this->assert_admin_authorized();

		return $this->doctors->find_by_id( $this->parse_doctor_uuid( $doctor_uuid ) );
	}

	/**
	 * Lists only active doctors eligible for public booking.
	 *
	 * @return DoctorRecord[]
	 */
	public function list_active_for_public(): array {
		return $this->doctors->list_active();
	}

	/**
	 * Returns an active doctor for public eligibility, or null if missing or inactive.
	 *
	 * @param string $doctor_uuid Canonical doctor UUID string.
	 * @return DoctorRecord|null
	 */
	public function find_active_for_public( string $doctor_uuid ): ?DoctorRecord {
		try {
			$binary = $this->parse_doctor_uuid( $doctor_uuid );
		} catch ( CatalogValidationException $exception ) {
			unset( $exception );

			return null;
		}

		$doctor = $this->doctors->find_by_id( $binary );
		if ( null === $doctor || ! $doctor->is_active() ) {
			return null;
		}

		return $doctor;
	}

	/**
	 * Determines whether a doctor exists and is active for new bookings.
	 *
	 * @param string $doctor_uuid Canonical doctor UUID string.
	 * @return bool
	 */
	public function is_eligible_for_booking( string $doctor_uuid ): bool {
		return null !== $this->find_active_for_public( $doctor_uuid );
	}

	/**
	 * Enforces manage_options capability.
	 *
	 * @return void
	 * @throws CatalogValidationException When caller lacks manage_options.
	 */
	private function assert_admin_authorized(): void {
		if ( ! $this->capability_guard->can_manage() ) {
			throw new CatalogValidationException( 'Administrator capability manage_options is required.', 403 );
		}
	}

	/**
	 * Validates and converts a canonical UUID string to 16-byte binary.
	 *
	 * @param string $doctor_uuid Canonical UUID string.
	 * @return string 16-byte binary UUID.
	 * @throws CatalogValidationException When UUID format is invalid.
	 */
	private function parse_doctor_uuid( string $doctor_uuid ): string {
		try {
			return Uuid::to_binary( trim( $doctor_uuid ) );
		} catch ( \InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new CatalogValidationException( 'Invalid doctor UUID.', 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Resolves the acting WordPress admin user ID if available.
	 *
	 * @return int|null
	 */
	private function resolve_current_user_id(): ?int {
		if ( null !== $this->current_user_id_provider ) {
			$id = ( $this->current_user_id_provider )();

			return is_int( $id ) && $id > 0 ? $id : null;
		}

		if ( function_exists( 'get_current_user_id' ) ) {
			$id = (int) get_current_user_id();

			return $id > 0 ? $id : null;
		}

		return null;
	}
}
