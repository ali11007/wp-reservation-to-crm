<?php
/**
 * Transactional service-doctor assignment management and public eligibility service (IMP-013).
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use InvalidArgumentException;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Uuid;

/**
 * Manages M:N service-doctor assignments, active public eligibility queries, and assignment-removal invalidation hooks.
 */
final class ServiceDoctorAssignmentService {

	/**
	 * Assignment repository.
	 *
	 * @var ServiceDoctorAssignmentRepository
	 */
	private ServiceDoctorAssignmentRepository $assignments;

	/**
	 * Service repository.
	 *
	 * @var ServiceRepository
	 */
	private ServiceRepository $services;

	/**
	 * Doctor repository.
	 *
	 * @var DoctorRepository
	 */
	private DoctorRepository $doctors;

	/**
	 * Explicit UTC transaction runner.
	 *
	 * @var TransactionRunner
	 */
	private TransactionRunner $transactions;

	/**
	 * Capability guard enforcing manage_options on admin mutations and reads.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Assignment-removal invalidation hook (hold invalidation deferred to Phase 5).
	 *
	 * @var AssignmentInvalidationHookInterface
	 */
	private AssignmentInvalidationHookInterface $invalidation_hook;

	/**
	 * Optional acting WordPress admin user ID provider.
	 *
	 * @var callable|null
	 */
	private $current_user_id_provider;

	/**
	 * Constructor.
	 *
	 * @param ServiceDoctorAssignmentRepository        $assignments              Assignment repository.
	 * @param ServiceRepository                        $services                 Service repository.
	 * @param DoctorRepository                         $doctors                  Doctor repository.
	 * @param TransactionRunner                        $transactions             Transaction runner.
	 * @param CapabilityGuard                          $capability_guard         Capability guard.
	 * @param AssignmentInvalidationHookInterface|null $invalidation_hook        Optional assignment-removal hook.
	 * @param callable|null                            $current_user_id_provider Optional current admin user ID resolver.
	 */
	public function __construct(
		ServiceDoctorAssignmentRepository $assignments,
		ServiceRepository $services,
		DoctorRepository $doctors,
		TransactionRunner $transactions,
		CapabilityGuard $capability_guard,
		?AssignmentInvalidationHookInterface $invalidation_hook = null,
		?callable $current_user_id_provider = null
	) {
		$this->assignments              = $assignments;
		$this->services                 = $services;
		$this->doctors                  = $doctors;
		$this->transactions             = $transactions;
		$this->capability_guard         = $capability_guard;
		$this->invalidation_hook        = $invalidation_hook ?? new NullAssignmentInvalidationHook();
		$this->current_user_id_provider = $current_user_id_provider;
	}

	/**
	 * Assigns one doctor to one service inside a parent-validated transaction, rejecting duplicates.
	 *
	 * @param string $service_uuid Canonical service UUID string.
	 * @param string $doctor_uuid  Canonical doctor UUID string.
	 * @return void
	 * @throws CatalogValidationException When unauthorized, UUID invalid, parent missing, or duplicate assignment.
	 */
	public function assign( string $service_uuid, string $doctor_uuid ): void {
		$this->assert_admin_authorized();

		$service_binary = $this->parse_uuid( $service_uuid, 'service' );
		$doctor_binary  = $this->parse_uuid( $doctor_uuid, 'doctor' );
		$actor_id       = $this->resolve_current_user_id();

		$this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $service_binary, $doctor_binary, $actor_id ): void {
				unset( $conn );

				$service = $this->services->lock_by_id( $service_binary );
				if ( null === $service ) {
					throw new CatalogValidationException( 'Service record not found.' );
				}

				$doctor = $this->doctors->lock_by_id( $doctor_binary );
				if ( null === $doctor ) {
					throw new CatalogValidationException( 'Doctor record not found.' );
				}

				$this->doctors->lock_calendar_revision( $doctor_binary );
				$this->assignments->insert_assignment( $service_binary, $doctor_binary );
				$this->doctors->increment_calendar_revision( $doctor_binary, $actor_id );
			}
		);
	}

	/**
	 * Removes a service-doctor assignment, increments doctor revision, and invokes the domain invalidation hook.
	 *
	 * @param string $service_uuid Canonical service UUID string.
	 * @param string $doctor_uuid  Canonical doctor UUID string.
	 * @return bool True when an existing assignment was removed; false when no assignment existed.
	 * @throws CatalogValidationException When unauthorized, UUID invalid, or parent missing.
	 */
	public function unassign( string $service_uuid, string $doctor_uuid ): bool {
		$this->assert_admin_authorized();

		$service_binary = $this->parse_uuid( $service_uuid, 'service' );
		$doctor_binary  = $this->parse_uuid( $doctor_uuid, 'doctor' );
		$actor_id       = $this->resolve_current_user_id();

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $service_binary, $doctor_binary, $actor_id ): bool {
				unset( $conn );

				$service = $this->services->lock_by_id( $service_binary );
				if ( null === $service ) {
					throw new CatalogValidationException( 'Service record not found.' );
				}

				$doctor = $this->doctors->lock_by_id( $doctor_binary );
				if ( null === $doctor ) {
					throw new CatalogValidationException( 'Doctor record not found.' );
				}

				return $this->remove_assignment_locked( $service, $doctor, $actor_id );
			}
		);
	}

	/**
	 * Synchronizes the complete set of assigned doctors for a service inside one transaction.
	 *
	 * Rejects duplicate doctor UUIDs in the input list, leaves unchanged pairs untouched, and fires
	 * invalidation/revision events for every removed assignment in deterministic ascending binary doctor_id order.
	 *
	 * @param string   $service_uuid Canonical service UUID string.
	 * @param string[] $doctor_uuids Desired assigned doctor UUID strings.
	 * @return array{added:string[],removed:string[]} Canonical UUID lists of added and removed doctors.
	 * @throws CatalogValidationException When unauthorized, UUID invalid/duplicated, or parent missing.
	 */
	public function sync_service_doctors( string $service_uuid, array $doctor_uuids ): array {
		$this->assert_admin_authorized();

		$service_binary = $this->parse_uuid( $service_uuid, 'service' );
		$desired_map    = [];

		foreach ( $doctor_uuids as $raw_doctor_uuid ) {
			if ( ! is_string( $raw_doctor_uuid ) ) {
				throw new CatalogValidationException( 'Every assigned doctor ID must be a canonical UUID string.' );
			}

			$doctor_binary = $this->parse_uuid( $raw_doctor_uuid, 'doctor' );
			if ( isset( $desired_map[ $doctor_binary ] ) ) {
				throw new CatalogValidationException( 'Duplicate doctor UUID supplied in service assignment list.' );
			}

			$desired_map[ $doctor_binary ] = Uuid::from_binary( $doctor_binary );
		}

		$actor_id = $this->resolve_current_user_id();

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $service_binary, $desired_map, $actor_id ): array {
				unset( $conn );

				$service = $this->services->lock_by_id( $service_binary );
				if ( null === $service ) {
					throw new CatalogValidationException( 'Service record not found.' );
				}

				$current_ids  = $this->assignments->list_assigned_doctor_ids( $service_binary, true );
				$current_map  = array_fill_keys( $current_ids, true );
				$all_binaries = Uuid::sort_binary( array_merge( $current_ids, array_keys( $desired_map ) ) );

				$locked_doctors = [];
				foreach ( $all_binaries as $doctor_binary ) {
					$doctor = $this->doctors->lock_by_id( $doctor_binary );
					if ( null === $doctor && isset( $desired_map[ $doctor_binary ] ) ) {
						throw new CatalogValidationException( 'Assigned doctor record not found.' );
					}
					if ( null !== $doctor ) {
						$locked_doctors[ $doctor_binary ] = $doctor;
					}
				}

				// Lock all affected calendar revisions in ascending doctor_id order before any slot/hold locks.
				$locked_revisions = [];
				foreach ( $all_binaries as $doctor_binary ) {
					if ( isset( $locked_doctors[ $doctor_binary ] ) ) {
						$locked_revisions[ $doctor_binary ] = $this->doctors->lock_calendar_revision( $doctor_binary );
					}
				}

				$added           = [];
				$removed         = [];
				$removed_impacts = [];

				foreach ( $all_binaries as $doctor_binary ) {
					$was_assigned = isset( $current_map[ $doctor_binary ] );
					$now_assigned = isset( $desired_map[ $doctor_binary ] );

					if ( $was_assigned && ! $now_assigned && isset( $locked_doctors[ $doctor_binary ] ) ) {
						$impact = $this->remove_assignment_only_locked(
							$service,
							$locked_doctors[ $doctor_binary ],
							$actor_id,
							$locked_revisions[ $doctor_binary ] ?? null
						);
						if ( null !== $impact ) {
							$removed[]         = $locked_doctors[ $doctor_binary ]->doctor_id();
							$removed_impacts[] = [
								'doctor' => $locked_doctors[ $doctor_binary ],
								'impact' => $impact,
							];
						}
					} elseif ( ! $was_assigned && $now_assigned ) {
						$this->assignments->insert_assignment( $service_binary, $doctor_binary );
						$this->doctors->increment_calendar_revision( $doctor_binary, $actor_id );
						$added[] = $locked_doctors[ $doctor_binary ]->doctor_id();
					}
				}

				// Invoke slot/hold invalidation hooks only after all mc_calendar_revisions locks and updates complete.
				foreach ( $removed_impacts as $item ) {
					$this->invalidation_hook->on_assignment_removed( $service, $item['doctor'], $item['impact'] );
				}

				return [
					'added'   => $added,
					'removed' => $removed,
				];
			}
		);
	}

	/**
	 * Lists all doctors (active and inactive) assigned to a service for authorized administrators.
	 *
	 * @param string $service_uuid Canonical service UUID string.
	 * @return DoctorRecord[]
	 */
	public function list_assigned_doctors_for_admin( string $service_uuid ): array {
		$this->assert_admin_authorized();

		return $this->assignments->list_doctors_for_service_admin(
			$this->parse_uuid( $service_uuid, 'service' )
		);
	}

	/**
	 * Lists all services (active and inactive) assigned to a doctor for authorized administrators.
	 *
	 * @param string $doctor_uuid Canonical doctor UUID string.
	 * @return ServiceRecord[]
	 */
	public function list_assigned_services_for_admin( string $doctor_uuid ): array {
		$this->assert_admin_authorized();

		return $this->assignments->list_services_for_doctor_admin(
			$this->parse_uuid( $doctor_uuid, 'doctor' )
		);
	}

	/**
	 * Public eligibility query returning only active services (FR-002).
	 *
	 * @return ServiceRecord[]
	 */
	public function list_active_services_for_public(): array {
		return $this->services->list_active();
	}

	/**
	 * Public eligibility query returning only active doctors assigned to the selected active service (FR-003).
	 *
	 * @param string $service_uuid Canonical service UUID string.
	 * @return DoctorRecord[]
	 */
	public function list_eligible_doctors_for_service_public( string $service_uuid ): array {
		try {
			$service_binary = $this->parse_uuid( $service_uuid, 'service' );
		} catch ( CatalogValidationException $exception ) {
			unset( $exception );

			return [];
		}

		return $this->assignments->list_active_doctors_for_active_service( $service_binary );
	}

	/**
	 * Public eligibility predicate checking active service + active doctor + existing assignment.
	 *
	 * @param string $service_uuid Canonical service UUID string.
	 * @param string $doctor_uuid  Canonical doctor UUID string.
	 * @return bool
	 */
	public function is_pair_eligible_for_public_booking( string $service_uuid, string $doctor_uuid ): bool {
		try {
			$service_binary = $this->parse_uuid( $service_uuid, 'service' );
			$doctor_binary  = $this->parse_uuid( $doctor_uuid, 'doctor' );
		} catch ( CatalogValidationException $exception ) {
			unset( $exception );

			return false;
		}

		return $this->assignments->is_pair_eligible_for_public_booking( $service_binary, $doctor_binary );
	}

	/**
	 * Performs locked assignment deletion, revision increment, and domain invalidation callback inside an active transaction.
	 *
	 * @param ServiceRecord $service  Locked service record.
	 * @param DoctorRecord  $doctor   Locked doctor record.
	 * @param int|null      $actor_id Acting admin user ID.
	 * @return bool True if an assignment existed and was removed.
	 */
	private function remove_assignment_locked( ServiceRecord $service, DoctorRecord $doctor, ?int $actor_id ): bool {
		$rev_before = $this->doctors->lock_calendar_revision( $doctor->doctor_id_binary() );
		$impact     = $this->remove_assignment_only_locked( $service, $doctor, $actor_id, $rev_before );
		if ( null === $impact ) {
			return false;
		}

		$this->invalidation_hook->on_assignment_removed( $service, $doctor, $impact );

		return true;
	}

	/**
	 * Deletes an already-revision-locked assignment and increments doctor calendar revision without yet locking slots.
	 *
	 * @param ServiceRecord             $service    Locked service record.
	 * @param DoctorRecord              $doctor     Locked doctor record.
	 * @param int|null                  $actor_id   Acting admin user ID.
	 * @param array<string, mixed>|null $rev_before Locked calendar revision row.
	 * @return AssignmentRevisionImpactRequest|null Null when no assignment existed.
	 */
	private function remove_assignment_only_locked(
		ServiceRecord $service,
		DoctorRecord $doctor,
		?int $actor_id,
		?array $rev_before
	): ?AssignmentRevisionImpactRequest {
		$doctor_binary  = $doctor->doctor_id_binary();
		$service_binary = $service->service_id_binary();

		if ( ! $this->assignments->is_assigned( $service_binary, $doctor_binary, true ) ) {
			return null;
		}

		$deleted = $this->assignments->delete_assignment( $service_binary, $doctor_binary );
		if ( ! $deleted ) {
			return null;
		}

		$this->doctors->increment_calendar_revision( $doctor_binary, $actor_id );

		$prev_rev  = is_array( $rev_before ) ? $rev_before['revision'] : 1;
		$sched_rev = is_array( $rev_before ) ? $rev_before['scheduling_revision'] : 1;

		return new AssignmentRevisionImpactRequest(
			$service_binary,
			$doctor_binary,
			AssignmentRevisionImpactRequest::REASON_ASSIGNMENT_REMOVED,
			$prev_rev,
			$prev_rev + 1,
			$sched_rev
		);
	}

	/**
	 * Enforces manage_options capability.
	 *
	 * @return void
	 * @throws CatalogValidationException When unauthorized.
	 */
	private function assert_admin_authorized(): void {
		if ( ! $this->capability_guard->can_manage() ) {
			throw new CatalogValidationException( 'Administrator capability manage_options is required.', 403 );
		}
	}

	/**
	 * Validates and converts a canonical UUID string to 16-byte binary.
	 *
	 * @param string $uuid  Canonical UUID string.
	 * @param string $label Entity label for error clarity.
	 * @return string 16-byte binary UUID.
	 * @throws CatalogValidationException When UUID format is invalid.
	 */
	private function parse_uuid( string $uuid, string $label ): string {
		try {
			return Uuid::to_binary( trim( $uuid ) );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed entity label and internal exception chaining.
			throw new CatalogValidationException( sprintf( 'Invalid %s UUID.', $label ), 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Resolves acting WordPress admin user ID if available.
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
