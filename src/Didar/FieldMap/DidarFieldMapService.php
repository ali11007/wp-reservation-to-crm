<?php
/**
 * Developer-only fixed field-map seeding and manage_options review service (IMP-014).
 *
 * @package MahanClinic\Booking\Didar\FieldMap
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\FieldMap;

use DateTimeImmutable;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Time\InstantCodec;

/**
 * Seeds and reviews only approved developer field mappings in mc_didar_field_map without Didar network queries.
 */
final class DidarFieldMapService {

	/**
	 * Field-map repository.
	 *
	 * @var DidarFieldMapRepository
	 */
	private DidarFieldMapRepository $repository;

	/**
	 * Authoritative developer-approved field-map registry.
	 *
	 * @var ApprovedFixedFieldRegistry
	 */
	private ApprovedFixedFieldRegistry $registry;

	/**
	 * Explicit UTC transaction runner.
	 *
	 * @var TransactionRunner
	 */
	private TransactionRunner $transactions;

	/**
	 * Capability guard enforcing manage_options on admin review/seed triggers.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * Constructor.
	 *
	 * @param DidarFieldMapRepository         $repository       Field-map repository.
	 * @param TransactionRunner               $transactions     Transaction runner.
	 * @param CapabilityGuard                 $capability_guard Capability guard.
	 * @param ApprovedFixedFieldRegistry|null $registry         Optional approved registry override.
	 */
	public function __construct(
		DidarFieldMapRepository $repository,
		TransactionRunner $transactions,
		CapabilityGuard $capability_guard,
		?ApprovedFixedFieldRegistry $registry = null
	) {
		$this->repository       = $repository;
		$this->transactions     = $transactions;
		$this->capability_guard = $capability_guard;
		$this->registry         = $registry ?? new ApprovedFixedFieldRegistry();
	}

	/**
	 * Idempotently seeds only approved fixed Release 1 field mappings inside a UTC transaction.
	 *
	 * @param DateTimeImmutable|null $verified_at             Optional UTC verification instant override.
	 * @param bool                   $include_approved_extras Whether to also seed registered post-Release-1 approved extras.
	 * @return array<string, DidarFieldMapRecord>
	 */
	public function seed_approved_mappings(
		?DateTimeImmutable $verified_at = null,
		bool $include_approved_extras = false
	): array {
		$verified = $verified_at ?? InstantCodec::parse_db_utc( ApprovedFixedFieldRegistry::DEFAULT_VERIFIED_AT_UTC );

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $verified, $include_approved_extras ): array {
				unset( $conn );

				$definitions = $include_approved_extras
					? $this->registry->all_definitions()
					: $this->registry->fixed_definitions();

				$seeded = [];
				foreach ( $definitions as $definition ) {
					$seeded[ $definition->local_key() ] = $this->repository->upsert_map(
						$definition->local_key(),
						$definition->didar_key(),
						$definition->expected_type(),
						$definition->is_required(),
						$verified
					);
				}

				return $seeded;
			}
		);
	}

	/**
	 * Administrator-triggered wrapper requiring manage_options to seed approved mappings.
	 *
	 * @param DateTimeImmutable|null $verified_at             Optional UTC verification instant override.
	 * @param bool                   $include_approved_extras Whether to also seed registered post-Release-1 approved extras.
	 * @return AdminFieldMapReviewItem[]
	 * @throws DidarFieldMapException When caller lacks manage_options.
	 */
	public function admin_seed_and_review(
		?DateTimeImmutable $verified_at = null,
		bool $include_approved_extras = false
	): array {
		$this->assert_admin_authorized();
		$this->seed_approved_mappings( $verified_at, $include_approved_extras );

		return $this->review_for_admin();
	}

	/**
	 * Returns compatibility review items for all approved definitions for authorized administrators.
	 *
	 * @return AdminFieldMapReviewItem[]
	 * @throws DidarFieldMapException When caller lacks manage_options.
	 */
	public function review_for_admin(): array {
		$this->assert_admin_authorized();

		$rows   = $this->repository->list_all();
		$counts = self::count_didar_keys( $rows );
		$items  = [];

		foreach ( $this->registry->all_definitions() as $definition ) {
			$record  = $rows[ $definition->local_key() ] ?? null;
			$items[] = self::build_review_item( $definition, $record, $counts );
		}

		return $items;
	}

	/**
	 * Builds one safe administrator field-map review item from a definition and persisted row.
	 *
	 * @param ApprovedFieldDefinition  $definition       Authoritative definition.
	 * @param DidarFieldMapRecord|null $record           Persisted row or null.
	 * @param array<string, int>       $didar_key_counts Case-insensitive didar_key occurrence counts.
	 * @return AdminFieldMapReviewItem
	 */
	public static function build_review_item(
		ApprovedFieldDefinition $definition,
		?DidarFieldMapRecord $record,
		array $didar_key_counts
	): AdminFieldMapReviewItem {
		$status = self::classify_compatibility( $definition, $record, $didar_key_counts );

		return new AdminFieldMapReviewItem(
			$definition->local_key(),
			$definition->didar_title(),
			$definition->expected_type(),
			null === $record ? null : $record->expected_type(),
			$definition->is_required(),
			$definition->is_fixed(),
			$status,
			null === $record ? null : InstantCodec::format_api_utc( $record->verified_at() )
		);
	}

	/**
	 * Counts case-insensitive didar_key occurrences across stored map rows to detect duplicates.
	 *
	 * @param array<string, DidarFieldMapRecord> $records Persisted field-map records.
	 * @return array<string, int>
	 */
	public static function count_didar_keys( array $records ): array {
		$counts = [];
		foreach ( $records as $record ) {
			$key            = strtolower( trim( $record->didar_key() ) );
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
		}

		return $counts;
	}

	/**
	 * Classifies compatibility between an approved definition and a persisted database row.
	 *
	 * @param ApprovedFieldDefinition  $definition       Authoritative approved definition.
	 * @param DidarFieldMapRecord|null $record          Persisted row or null.
	 * @param array<string, int>       $didar_key_counts Case-insensitive didar_key counts across all rows.
	 * @return string One of AdminFieldMapReviewItem::STATUS_*.
	 */
	public static function classify_compatibility(
		ApprovedFieldDefinition $definition,
		?DidarFieldMapRecord $record,
		array $didar_key_counts
	): string {
		if ( null === $record ) {
			return AdminFieldMapReviewItem::STATUS_MISSING;
		}

		$trimmed_didar = trim( $record->didar_key() );
		$lower_didar   = strtolower( $trimmed_didar );

		if ( '' !== $lower_didar && ( $didar_key_counts[ $lower_didar ] ?? 0 ) > 1 ) {
			return AdminFieldMapReviewItem::STATUS_DUPLICATE_DIDAR_KEY;
		}

		if ( $trimmed_didar !== $definition->didar_key() ) {
			return AdminFieldMapReviewItem::STATUS_UNAPPROVED_DIDAR_KEY;
		}

		if ( trim( $record->expected_type() ) !== $definition->expected_type() ) {
			return AdminFieldMapReviewItem::STATUS_INCOMPATIBLE_TYPE;
		}

		if ( $record->is_required() !== $definition->is_required() ) {
			return AdminFieldMapReviewItem::STATUS_INCOMPATIBLE_REQUIRED_FLAG;
		}

		return AdminFieldMapReviewItem::STATUS_COMPATIBLE;
	}

	/**
	 * Enforces manage_options capability.
	 *
	 * @return void
	 * @throws DidarFieldMapException When caller lacks manage_options.
	 */
	private function assert_admin_authorized(): void {
		if ( ! $this->capability_guard->can_manage() ) {
			throw new DidarFieldMapException( 'Administrator capability manage_options is required.', 403 );
		}
	}
}
