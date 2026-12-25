<?php
/**
 * Unit tests for ServiceDomainService, ServiceRepository, ServiceRecord, and ServiceExtraField (IMP-011).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Booking\Catalog\CatalogValidationException;
use MahanClinic\Booking\Booking\Catalog\ExtraFieldMappingCheckerInterface;
use MahanClinic\Booking\Booking\Catalog\ServiceDomainService;
use MahanClinic\Booking\Booking\Catalog\ServiceRecord;
use MahanClinic\Booking\Booking\Catalog\ServiceRepository;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies service CRUD, age/gender eligibility boundaries, canonical extra schemas, and mapping-publication gate.
 */
final class ServiceDomainServiceTest extends TestCase {

	/**
	 * Verifies service creation, inclusive age/gender eligibility boundaries, and active-only public listing.
	 */
	public function test_service_crud_and_eligibility_boundaries(): void {
		$conn    = $this->create_service_db_fake();
		$repo    = new ServiceRepository( $conn, new NonSecretConfig( null, null, 'wp_' ) );
		$service = new ServiceDomainService( $repo, new TransactionRunner( $conn ), $this->create_admin_guard( true ) );

		$pediatrics = $service->create(
			[
				'fa' => 'ویزیت کودکان',
				'ar' => 'فحص الأطفال',
				'en' => 'Pediatric Visit',
			],
			true,
			ServiceRecord::GENDER_FEMALE,
			1,
			12,
			[
				[
					'key'       => 'guardian_note',
					'type'      => 'text',
					'labels'    => [
						'fa' => 'توضیح والدین',
						'ar' => 'ملاحظة ولي الأمر',
						'en' => 'Guardian note',
					],
					'required'  => false,
					'is_public' => false,
				],
			]
		);

		$this->assertTrue( $pediatrics->is_active() );
		$this->assertSame( 1, $pediatrics->min_age() );
		$this->assertSame( 12, $pediatrics->max_age() );
		$this->assertSame( ServiceRecord::GENDER_FEMALE, $pediatrics->gender_rule() );
		$this->assertCount( 1, $pediatrics->extras() );
		$this->assertSame( [], $service->published_extras_for_service( $pediatrics ) );

		// Inclusive age boundaries: 1 and 12 allowed; 0 and 13 denied.
		$this->assertTrue( $pediatrics->is_customer_eligible( 1, 'female' ) );
		$this->assertTrue( $pediatrics->is_customer_eligible( 12, 'female' ) );
		$this->assertFalse( $pediatrics->is_customer_eligible( 0, 'female' ) );
		$this->assertFalse( $pediatrics->is_customer_eligible( 13, 'female' ) );
		$this->assertFalse( $pediatrics->is_customer_eligible( 8, 'male' ) );

		// Deactivate service -> invisible to public eligibility queries, still visible to admin.
		$service->update(
			$pediatrics->service_id(),
			$pediatrics->names()->to_array(),
			false,
			ServiceRecord::GENDER_ANY,
			null,
			null,
			[]
		);

		$this->assertCount( 1, $service->list_for_admin() );
		$this->assertCount( 0, $service->list_active_for_public() );
		$this->assertNull( $service->find_active_for_public( $pediatrics->service_id() ) );
	}

	/**
	 * Verifies invalid age rules, non-text extras, disallowed properties (placeholder/help_text), duplicate/reserved keys reject.
	 */
	public function test_invalid_age_rules_and_field_schemas_are_rejected(): void {
		$conn    = $this->create_service_db_fake();
		$repo    = new ServiceRepository( $conn, new NonSecretConfig( null, null, 'wp_' ) );
		$service = new ServiceDomainService( $repo, new TransactionRunner( $conn ), $this->create_admin_guard( true ) );

		$valid_names = [
			'fa' => 'مشاوره',
			'ar' => 'استشارة',
			'en' => 'Consultation',
		];

		// 1. min_age > max_age rejected.
		try {
			$service->create( $valid_names, true, ServiceRecord::GENDER_ANY, 30, 20 );
			$this->fail( 'Expected CatalogValidationException when min_age > max_age.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertStringContainsString( 'minimum age', $exception->getMessage() );
		}

		// 2. Negative or >150 age rejected.
		try {
			$service->create( $valid_names, true, ServiceRecord::GENDER_ANY, -1, 20 );
			$this->fail( 'Expected CatalogValidationException for negative min_age.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		// 3. Non-text field type rejected.
		try {
			$service->create(
				$valid_names,
				true,
				ServiceRecord::GENDER_ANY,
				null,
				null,
				[
					[
						'key'    => 'insurance_num',
						'type'   => 'number',
						'labels' => $valid_names,
					],
				]
			);
			$this->fail( 'Expected CatalogValidationException for non-text extra type.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertStringContainsString( 'text-only', $exception->getMessage() );
		}

		// 4. Placeholder / help_text property rejected (service-catalog.md).
		try {
			$service->create(
				$valid_names,
				true,
				ServiceRecord::GENDER_ANY,
				null,
				null,
				[
					[
						'key'         => 'note_field',
						'type'        => 'text',
						'labels'      => $valid_names,
						'placeholder' => 'Not modeled',
					],
				]
			);
			$this->fail( 'Expected CatalogValidationException for placeholder property.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertStringContainsString( 'unsupported properties', $exception->getMessage() );
		}

		// 5. Duplicate extra keys rejected.
		try {
			$service->create(
				$valid_names,
				true,
				ServiceRecord::GENDER_ANY,
				null,
				null,
				[
					[
						'key'    => 'dup_key',
						'type'   => 'text',
						'labels' => $valid_names,
					],
					[
						'key'    => 'dup_key',
						'type'   => 'text',
						'labels' => $valid_names,
					],
				]
			);
			$this->fail( 'Expected CatalogValidationException for duplicate extra key.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertStringContainsString( 'unique', $exception->getMessage() );
		}

		// 6. Reserved core field key rejected.
		$this->expectException( CatalogValidationException::class );
		$service->create(
			$valid_names,
			true,
			ServiceRecord::GENDER_ANY,
			null,
			null,
			[
				[
					'key'    => 'mobile',
					'type'   => 'text',
					'labels' => $valid_names,
				],
			]
		);
	}

	/**
	 * Verifies unmapped extras cannot be marked public while approved mapped extras can.
	 */
	public function test_mapping_publication_gate_blocks_unmapped_and_allows_mapped_extras(): void {
		$conn  = $this->create_service_db_fake();
		$repo  = new ServiceRepository( $conn, new NonSecretConfig( null, null, 'wp_' ) );
		$names = [
			'fa' => 'دندانپزشکی',
			'ar' => 'طب الأسنان',
			'en' => 'Dental',
		];

		// Release 1 default NullExtraFieldMappingChecker rejects marking any extra public.
		$default_service = new ServiceDomainService( $repo, new TransactionRunner( $conn ), $this->create_admin_guard( true ) );

		try {
			$default_service->create(
				$names,
				true,
				ServiceRecord::GENDER_ANY,
				null,
				null,
				[
					[
						'key'       => 'referral_code',
						'type'      => 'text',
						'labels'    => $names,
						'required'  => false,
						'is_public' => true,
					],
				]
			);
			$this->fail( 'Expected CatalogValidationException marking unmapped extra public.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertStringContainsString( 'Unmapped', $exception->getMessage() );
		}

		// With an approved mapped key checker, mapped extras can be marked public while unmapped remain blocked.
		$mapper = new class() implements ExtraFieldMappingCheckerInterface {
			/**
			 * Permits only 'approved_extra'.
			 *
			 * @param string $local_key Field key.
			 * @return bool
			 */
			public function is_extra_key_mapped_and_compatible( string $local_key ): bool {
				return 'approved_extra' === $local_key;
			}
		};

		$mapped_service = new ServiceDomainService( $repo, new TransactionRunner( $conn ), $this->create_admin_guard( true ), $mapper );
		$created        = $mapped_service->create(
			$names,
			true,
			ServiceRecord::GENDER_ANY,
			null,
			null,
			[
				[
					'key'       => 'approved_extra',
					'type'      => 'text',
					'labels'    => $names,
					'required'  => true,
					'is_public' => true,
				],
				[
					'key'       => 'draft_unmapped',
					'type'      => 'text',
					'labels'    => $names,
					'required'  => false,
					'is_public' => false,
				],
			]
		);

		$published = $mapped_service->published_extras_for_service( $created );
		$this->assertCount( 1, $published );
		$this->assertSame( 'approved_extra', $published[0]->key() );
	}

	/**
	 * Creates a CapabilityGuard stub.
	 *
	 * @param bool $can_manage Admin capability state.
	 * @return CapabilityGuard
	 */
	private function create_admin_guard( bool $can_manage ): CapabilityGuard {
		return new CapabilityGuard(
			static function ( string $cap ) use ( $can_manage ): bool {
				return CapabilityGuard::ADMIN_CAPABILITY === $cap && $can_manage;
			},
			static function () use ( $can_manage ): bool {
				return $can_manage;
			}
		);
	}

	/**
	 * Creates a stateful in-memory DB fake for mc_services.
	 *
	 * @return object
	 */
	private function create_service_db_fake(): object {
		return new class() implements QueryableDatabaseConnectionInterface {

			/**
			 * Services keyed by 16-byte binary service_id.
			 *
			 * @var array<string, array<string, mixed>>
			 */
			public array $services = [];

			/**
			 * Executes SQL statement.
			 *
			 * @param string $sql SQL.
			 * @return bool
			 */
			public function query( string $sql ) {
				unset( $sql );

				return true;
			}

			/**
			 * Returns scalar query result.
			 *
			 * @param string $sql SQL.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( false !== strpos( $sql, '@@session.time_zone' ) ) {
					return '+00:00';
				}

				return null;
			}

			/**
			 * Returns rows matching mc_services queries.
			 *
			 * @param string            $sql    SQL.
			 * @param array<int, mixed> $params Params.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				if ( false !== strpos( $sql, 'WHERE `service_id` = ?' ) ) {
					$id = (string) ( $params[0] ?? '' );

					return isset( $this->services[ $id ] ) ? [ $this->services[ $id ] ] : [];
				}

				if ( false !== strpos( $sql, 'WHERE `is_active` = 1' ) ) {
					return array_values(
						array_filter(
							$this->services,
							static fn ( array $r ): bool => 1 === (int) $r['is_active']
						)
					);
				}

				return array_values( $this->services );
			}

			/**
			 * Executes DML statements against in-memory mc_services.
			 *
			 * @param string            $sql    SQL.
			 * @param array<int, mixed> $params Params.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				$now = '2026-12-07 06:00:00.000000';

				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_services`' ) ) {
					$id                    = (string) $params[0];
					$this->services[ $id ] = [
						'service_id'   => $id,
						'name_fa'      => (string) $params[1],
						'name_ar'      => (string) $params[2],
						'name_en'      => (string) $params[3],
						'is_active'    => (int) $params[4],
						'thumbnail_id' => $params[5],
						'gender_rule'  => (string) $params[6],
						'min_age'      => $params[7],
						'max_age'      => $params[8],
						'fields_json'  => (string) $params[9],
						'created_at'   => $now,
						'updated_at'   => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'UPDATE `wp_mc_services`' ) ) {
					$id = (string) $params[9];
					if ( ! isset( $this->services[ $id ] ) ) {
						return 0;
					}
					$this->services[ $id ]['name_fa']      = (string) $params[0];
					$this->services[ $id ]['name_ar']      = (string) $params[1];
					$this->services[ $id ]['name_en']      = (string) $params[2];
					$this->services[ $id ]['is_active']    = (int) $params[3];
					$this->services[ $id ]['thumbnail_id'] = $params[4];
					$this->services[ $id ]['gender_rule']  = (string) $params[5];
					$this->services[ $id ]['min_age']      = $params[6];
					$this->services[ $id ]['max_age']      = $params[7];
					$this->services[ $id ]['fields_json']  = (string) $params[8];

					return 1;
				}

				if ( false !== strpos( $sql, 'DELETE FROM `wp_mc_services`' ) ) {
					$id = (string) $params[0];
					if ( ! isset( $this->services[ $id ] ) ) {
						return 0;
					}
					unset( $this->services[ $id ] );

					return 1;
				}

				return 0;
			}

			/**
			 * Toggles suppression.
			 *
			 * @param bool $suppress Suppression state.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				unset( $suppress );

				return false;
			}
		};
	}
}
