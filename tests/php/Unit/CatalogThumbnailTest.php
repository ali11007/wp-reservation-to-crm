<?php
/**
 * Unit tests for catalog thumbnail validation, DTOs, serializers, and WordPress media decoupling.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Admin\Dto\AdminCatalogSerializer;
use MahanClinic\Booking\Admin\Dto\DoctorWriteRequest;
use MahanClinic\Booking\Admin\Dto\ServiceWriteRequest;
use MahanClinic\Booking\Admin\Http\AdminInputValidationException;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Booking\Catalog\CatalogThumbnailSupport;
use MahanClinic\Booking\Booking\Catalog\CatalogValidationException;
use MahanClinic\Booking\Booking\Catalog\DoctorRecord;
use MahanClinic\Booking\Booking\Catalog\LocalizedNameSet;
use MahanClinic\Booking\Booking\Catalog\ServiceRecord;
use MahanClinic\Booking\Http\SecurityRequest;
use MahanClinic\Booking\PublicApi\Http\PublicCatalogSerializer;
use MahanClinic\Booking\Support\Uuid;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Covers thumbnail validation, serializer shapes (admin vs public), and strict write DTO handling.
 */
final class CatalogThumbnailTest extends TestCase {

	/**
	 * Verifies CatalogThumbnailSupport rejects non-positive and unverified attachment IDs cleanly.
	 */
	public function test_thumbnail_validation_accepts_null_and_valid_ids_and_rejects_invalid_ids(): void {
		$validator = static fn ( int $id ): bool => 42 === $id;

		CatalogThumbnailSupport::assert_valid_thumbnail_id( null, $validator );
		CatalogThumbnailSupport::assert_valid_thumbnail_id( 42, $validator );

		try {
			CatalogThumbnailSupport::assert_valid_thumbnail_id( 0, $validator );
			$this->fail( 'Expected CatalogValidationException for thumbnail ID 0.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertStringContainsString( 'positive', $exception->getMessage() );
		}

		try {
			CatalogThumbnailSupport::assert_valid_thumbnail_id( 99, $validator );
			$this->fail( 'Expected CatalogValidationException for invalid attachment ID 99.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertStringContainsString( 'image attachment', $exception->getMessage() );
		}
	}

	/**
	 * Verifies DoctorWriteRequest and ServiceWriteRequest distinguish omitted vs explicit null vs invalid thumbnail_id.
	 */
	public function test_write_dtos_validate_thumbnail_id_strictly(): void {
		$names = [
			'fa' => 'دکتر تست',
			'ar' => 'د. اختبار',
			'en' => 'Dr. Test',
		];

		// Omitted thumbnail_id preserves existing value on update.
		$omitted_doc = DoctorWriteRequest::from_input(
			$this->make_input(
				[
					'names'     => $names,
					'is_active' => true,
				]
			),
			true
		);
		$this->assertFalse( $omitted_doc->has_thumbnail_id() );
		$this->assertNull( $omitted_doc->thumbnail_id() );

		// Explicit null clears existing value on update.
		$cleared_doc = DoctorWriteRequest::from_input(
			$this->make_input(
				[
					'names'        => $names,
					'is_active'    => true,
					'thumbnail_id' => null,
				]
			),
			true
		);
		$this->assertTrue( $cleared_doc->has_thumbnail_id() );
		$this->assertNull( $cleared_doc->thumbnail_id() );

		// Valid positive integer.
		$with_thumb_svc = ServiceWriteRequest::from_input(
			$this->make_input(
				[
					'names'        => $names,
					'is_active'    => true,
					'gender_rule'  => 'any',
					'thumbnail_id' => 77,
				]
			),
			true
		);
		$this->assertTrue( $with_thumb_svc->has_thumbnail_id() );
		$this->assertSame( 77, $with_thumb_svc->thumbnail_id() );

		// Reject zero or negative integer.
		try {
			DoctorWriteRequest::from_input(
				$this->make_input(
					[
						'names'        => $names,
						'is_active'    => true,
						'thumbnail_id' => 0,
					]
				),
				true
			);
			$this->fail( 'Expected AdminInputValidationException for thumbnail_id = 0.' );
		} catch ( AdminInputValidationException $exception ) {
			$this->assertSame( 400, $exception->status_code() );
			$this->assertSame( 'thumbnail_id', $exception->field() );
		}

		try {
			ServiceWriteRequest::from_input(
				$this->make_input(
					[
						'names'        => $names,
						'is_active'    => true,
						'gender_rule'  => 'any',
						'thumbnail_id' => -5,
					]
				),
				true
			);
			$this->fail( 'Expected AdminInputValidationException for negative thumbnail_id.' );
		} catch ( AdminInputValidationException $exception ) {
			$this->assertSame( 400, $exception->status_code() );
			$this->assertSame( 'thumbnail_id', $exception->field() );
		}
	}

	/**
	 * Verifies admin serializer emits thumbnail_id + thumbnail_url while public serializer emits only thumbnailUrl.
	 */
	public function test_admin_and_public_serializers_expose_expected_thumbnail_fields(): void {
		$now   = new DateTimeImmutable( '2026-12-25 06:00:00', new DateTimeZone( 'UTC' ) );
		$names = new LocalizedNameSet( 'دکتر تست', 'د. اختبار', 'Dr. Test' );

		$doctor = new DoctorRecord( Uuid::generate_v4_binary(), $names, true, $now, $now, 15 );
		$svc    = new ServiceRecord( Uuid::generate_v4_binary(), $names, true, 'any', null, null, [], $now, $now, 25 );

		$resolver = static function ( ?int $id ): ?string {
			if ( 15 === $id ) {
				return 'https://clinic.test/wp-content/uploads/doctor-150x150.jpg';
			}
			if ( 25 === $id ) {
				return 'https://clinic.test/wp-content/uploads/service-150x150.jpg';
			}
			return null;
		};

		$admin_doc = AdminCatalogSerializer::doctor( $doctor, $resolver );
		$this->assertSame( 15, $admin_doc['thumbnail_id'] );
		$this->assertSame( 'https://clinic.test/wp-content/uploads/doctor-150x150.jpg', $admin_doc['thumbnail_url'] );

		$admin_svc = AdminCatalogSerializer::service( $svc, null, $resolver );
		$this->assertSame( 25, $admin_svc['thumbnail_id'] );
		$this->assertSame( 'https://clinic.test/wp-content/uploads/service-150x150.jpg', $admin_svc['thumbnail_url'] );

		$public_serializer = new PublicCatalogSerializer( $resolver );
		$public_doc        = $public_serializer->serialize_doctor( $doctor );
		$this->assertSame( 'https://clinic.test/wp-content/uploads/doctor-150x150.jpg', $public_doc['thumbnailUrl'] );
		$this->assertArrayNotHasKey( 'thumbnailId', $public_doc );
		$this->assertArrayNotHasKey( 'thumbnail_id', $public_doc );

		$public_svc = $public_serializer->serialize_service( $svc, [] );
		$this->assertSame( 'https://clinic.test/wp-content/uploads/service-150x150.jpg', $public_svc['thumbnailUrl'] );
		$this->assertArrayNotHasKey( 'thumbnailId', $public_svc );
		$this->assertArrayNotHasKey( 'thumbnail_id', $public_svc );
	}

	/**
	 * Builds an AdminRequestInput wrapping an in-memory JSON payload.
	 *
	 * @param array<string, mixed> $json_body Request JSON body.
	 * @return AdminRequestInput
	 */
	private function make_input( array $json_body ): AdminRequestInput {
		$raw = new class( $json_body ) {
			/**
			 * JSON payload.
			 *
			 * @var array<string, mixed>
			 */
			private array $body;

			/**
			 * Constructor.
			 *
			 * @param array<string, mixed> $body Payload.
			 */
			public function __construct( array $body ) {
				$this->body = $body;
			}

			/**
			 * Returns JSON params.
			 *
			 * @return array<string, mixed>
			 */
			public function get_json_params(): array {
				return $this->body;
			}
		};

		return new AdminRequestInput( SecurityRequest::create( 'PUT', true, [], [], $json_body ), $raw );
	}
}
