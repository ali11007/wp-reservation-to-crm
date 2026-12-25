<?php
/**
 * Services and field-schema domain service enforcing age/gender eligibility, canonical text extras, and mapping gates (IMP-011).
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
 * Manages service CRUD, canonical extra definitions, mapping-publication gating, and public eligibility queries.
 */
final class ServiceDomainService {

	/**
	 * Service repository.
	 *
	 * @var ServiceRepository
	 */
	private ServiceRepository $services;

	/**
	 * Explicit UTC transaction runner.
	 *
	 * @var TransactionRunner
	 */
	private TransactionRunner $transactions;

	/**
	 * Capability guard enforcing manage_options.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Mapping-publication gate checking whether extra keys have compatible Deal mappings.
	 *
	 * @var ExtraFieldMappingCheckerInterface
	 */
	private ExtraFieldMappingCheckerInterface $mapping_checker;

	/**
	 * Optional deactivation/deletion impact hook.
	 *
	 * @var ServiceImpactHookInterface
	 */
	private ServiceImpactHookInterface $impact_hook;

	/**
	 * Optional thumbnail attachment validator callable(int): bool.
	 *
	 * @var callable|null
	 */
	private $thumbnail_validator;

	/**
	 * Constructor.
	 *
	 * @param ServiceRepository                      $services            Service repository.
	 * @param TransactionRunner                      $transactions        Transaction runner.
	 * @param CapabilityGuard                        $capability_guard    Capability guard.
	 * @param ExtraFieldMappingCheckerInterface|null $mapping_checker     Optional mapping gate (defaults to NullExtraFieldMappingChecker).
	 * @param ServiceImpactHookInterface|null        $impact_hook         Optional deactivation/deletion impact hook.
	 * @param callable|null                          $thumbnail_validator Optional image attachment validator callable(int): bool.
	 */
	public function __construct(
		ServiceRepository $services,
		TransactionRunner $transactions,
		CapabilityGuard $capability_guard,
		?ExtraFieldMappingCheckerInterface $mapping_checker = null,
		?ServiceImpactHookInterface $impact_hook = null,
		?callable $thumbnail_validator = null
	) {
		$this->services            = $services;
		$this->transactions        = $transactions;
		$this->capability_guard    = $capability_guard;
		$this->mapping_checker     = $mapping_checker ?? new NullExtraFieldMappingChecker();
		$this->impact_hook         = $impact_hook ?? new NullServiceImpactHook();
		$this->thumbnail_validator = $thumbnail_validator;
	}

	/**
	 * Creates a validated service configuration inside a transaction.
	 *
	 * @param array<string, mixed>             $localized_names Explicit 'fa', 'ar', 'en' names.
	 * @param bool                             $is_active       Active status.
	 * @param string                           $gender_rule     One of 'any', 'male', 'female'.
	 * @param int|null                         $min_age         Inclusive min age or null.
	 * @param int|null                         $max_age         Inclusive max age or null.
	 * @param array<int, array<string, mixed>> $raw_extras      Canonical extra field definition arrays.
	 * @param int|null                         $thumbnail_id    Optional WordPress image attachment ID.
	 * @return ServiceRecord
	 * @throws CatalogValidationException When unauthorized, invalid schema/age/gender/thumbnail, or unmapped extra is marked public.
	 */
	public function create(
		array $localized_names,
		bool $is_active = true,
		string $gender_rule = ServiceRecord::GENDER_ANY,
		?int $min_age = null,
		?int $max_age = null,
		array $raw_extras = [],
		?int $thumbnail_id = null
	): ServiceRecord {
		$this->assert_admin_authorized();

		$names  = LocalizedNameSet::from_array( $localized_names );
		$extras = $this->validate_extras_and_mapping_gate( $raw_extras );
		ServiceRecord::validate_age_bounds( $min_age, $max_age );
		CatalogThumbnailSupport::assert_valid_thumbnail_id( $thumbnail_id, $this->thumbnail_validator );

		$service_id = Uuid::generate_v4_binary();

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $service_id, $names, $is_active, $gender_rule, $min_age, $max_age, $extras, $thumbnail_id ): ServiceRecord {
				unset( $conn );

				return $this->services->insert(
					$service_id,
					$names,
					$is_active,
					$gender_rule,
					$min_age,
					$max_age,
					$extras,
					$thumbnail_id
				);
			}
		);
	}

	/**
	 * Updates an existing service configuration inside a transaction.
	 *
	 * @param string                           $service_uuid     Canonical service UUID string.
	 * @param array<string, mixed>             $localized_names  Explicit 'fa', 'ar', 'en' names.
	 * @param bool                             $is_active        Active status.
	 * @param string                           $gender_rule      One of 'any', 'male', 'female'.
	 * @param int|null                         $min_age          Inclusive min age or null.
	 * @param int|null                         $max_age          Inclusive max age or null.
	 * @param array<int, array<string, mixed>> $raw_extras       Canonical extra field definition arrays.
	 * @param int|null                         $thumbnail_id     Optional WordPress image attachment ID (null clears when $update_thumbnail is true).
	 * @param bool                             $update_thumbnail When false, preserves existing thumbnail_id.
	 * @return ServiceRecord
	 * @throws CatalogValidationException When unauthorized, missing, invalid schema/thumbnail, or unmapped extra is marked public.
	 */
	public function update(
		string $service_uuid,
		array $localized_names,
		bool $is_active,
		string $gender_rule,
		?int $min_age,
		?int $max_age,
		array $raw_extras = [],
		?int $thumbnail_id = null,
		bool $update_thumbnail = false
	): ServiceRecord {
		$this->assert_admin_authorized();

		$service_binary = $this->parse_service_uuid( $service_uuid );
		$names          = LocalizedNameSet::from_array( $localized_names );
		$extras         = $this->validate_extras_and_mapping_gate( $raw_extras );
		ServiceRecord::validate_age_bounds( $min_age, $max_age );
		if ( $update_thumbnail ) {
			CatalogThumbnailSupport::assert_valid_thumbnail_id( $thumbnail_id, $this->thumbnail_validator );
		}

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $service_binary, $names, $is_active, $gender_rule, $min_age, $max_age, $extras, $thumbnail_id, $update_thumbnail ): ServiceRecord {
				unset( $conn );

				$existing = $this->services->lock_by_id( $service_binary );
				if ( null === $existing ) {
					throw new CatalogValidationException( 'Service record not found.' );
				}

				if ( $existing->is_active() && ! $is_active ) {
					$this->impact_hook->on_service_deactivating( $existing );
				}

				$resolved_thumbnail = $update_thumbnail ? $thumbnail_id : $existing->thumbnail_id();

				return $this->services->update(
					$service_binary,
					$names,
					$is_active,
					$gender_rule,
					$min_age,
					$max_age,
					$extras,
					$resolved_thumbnail
				);
			}
		);
	}

	/**
	 * Deactivates a service while retaining configuration and assigned doctors' slots, removing eligibility and holds.
	 *
	 * @param string $service_uuid Canonical service UUID string.
	 * @return ServiceRecord
	 * @throws CatalogValidationException When unauthorized, UUID is invalid, or service is missing.
	 */
	public function deactivate( string $service_uuid ): ServiceRecord {
		$this->assert_admin_authorized();

		$service_binary = $this->parse_service_uuid( $service_uuid );

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $service_binary ): ServiceRecord {
				unset( $conn );

				$existing = $this->services->lock_by_id( $service_binary );
				if ( null === $existing ) {
					throw new CatalogValidationException( 'Service record not found.' );
				}

				if ( $existing->is_active() ) {
					$this->impact_hook->on_service_deactivating( $existing );
				}

				return $this->services->update(
					$service_binary,
					$existing->names(),
					false,
					$existing->gender_rule(),
					$existing->min_age(),
					$existing->max_age(),
					$existing->extras(),
					$existing->thumbnail_id()
				);
			}
		);
	}

	/**
	 * Deletes a service configuration and its assignment links after invalidating affected holds.
	 *
	 * @param string $service_uuid Canonical service UUID string.
	 * @return bool
	 * @throws CatalogValidationException When unauthorized or service is missing.
	 */
	public function delete( string $service_uuid ): bool {
		$this->assert_admin_authorized();

		$service_binary = $this->parse_service_uuid( $service_uuid );

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $service_binary ): bool {
				unset( $conn );

				$existing = $this->services->lock_by_id( $service_binary );
				if ( null === $existing ) {
					throw new CatalogValidationException( 'Service record not found.' );
				}

				$this->impact_hook->on_service_deleting( $existing );

				return $this->services->delete_with_assignments( $service_binary );
			}
		);
	}

	/**
	 * Lists all services (active and inactive) for administrators.
	 *
	 * @return ServiceRecord[]
	 */
	public function list_for_admin(): array {
		$this->assert_admin_authorized();

		return $this->services->list_all();
	}

	/**
	 * Fetches a single service for administrators.
	 *
	 * @param string $service_uuid Canonical service UUID string.
	 * @return ServiceRecord|null
	 */
	public function get_for_admin( string $service_uuid ): ?ServiceRecord {
		$this->assert_admin_authorized();

		return $this->services->find_by_id( $this->parse_service_uuid( $service_uuid ) );
	}

	/**
	 * Lists only active services eligible for public selection.
	 *
	 * @return ServiceRecord[]
	 */
	public function list_active_for_public(): array {
		return $this->services->list_active();
	}

	/**
	 * Fetches an active service for public booking, returning null when inactive or missing.
	 *
	 * @param string $service_uuid Canonical service UUID string.
	 * @return ServiceRecord|null
	 */
	public function find_active_for_public( string $service_uuid ): ?ServiceRecord {
		try {
			$binary = $this->parse_service_uuid( $service_uuid );
		} catch ( CatalogValidationException $exception ) {
			unset( $exception );

			return null;
		}

		$service = $this->services->find_by_id( $binary );
		if ( null === $service || ! $service->is_active() ) {
			return null;
		}

		return $service;
	}

	/**
	 * Returns only mapped public extras for a service (BR-023 / FR-018).
	 *
	 * @param ServiceRecord $service Service record.
	 * @return ServiceExtraField[]
	 */
	public function published_extras_for_service( ServiceRecord $service ): array {
		return $service->published_extras( $this->mapping_checker );
	}

	/**
	 * Validates all extra definitions, unique keys, and rejects any unmapped extra marked public.
	 *
	 * @param array<int, array<string, mixed>> $raw_extras Raw extra definitions.
	 * @return ServiceExtraField[]
	 * @throws CatalogValidationException When schema is malformed, keys duplicate, or unmapped extra is public.
	 */
	private function validate_extras_and_mapping_gate( array $raw_extras ): array {
		$extras = [];
		$seen   = [];

		foreach ( $raw_extras as $raw_extra ) {
			if ( ! is_array( $raw_extra ) ) {
				throw new CatalogValidationException( 'Each service extra field definition must be an associative array.' );
			}

			$field = ServiceExtraField::from_array( $raw_extra );
			$key   = $field->key();

			if ( isset( $seen[ $key ] ) ) {
				throw new CatalogValidationException( 'Service extra field keys must be unique within a service.' );
			}

			if ( $field->is_public() && ! $this->mapping_checker->is_extra_key_mapped_and_compatible( $key ) ) {
				throw new CatalogValidationException( 'Unmapped service extra fields cannot be marked public.' );
			}

			$seen[ $key ] = true;
			$extras[]     = $field;
		}

		return $extras;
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
	 * @param string $service_uuid Canonical UUID string.
	 * @return string 16-byte binary UUID.
	 * @throws CatalogValidationException When UUID format is invalid.
	 */
	private function parse_service_uuid( string $service_uuid ): string {
		try {
			return Uuid::to_binary( trim( $service_uuid ) );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new CatalogValidationException( 'Invalid service UUID.', 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}
}
