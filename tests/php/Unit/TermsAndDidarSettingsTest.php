<?php
/**
 * Unit tests for BookingTermsService and DidarSettingsService (IMP-012).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Booking\Catalog\CatalogValidationException;
use MahanClinic\Booking\Booking\Terms\BookingTermsRepository;
use MahanClinic\Booking\Booking\Terms\BookingTermsService;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsException;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRecord;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies capability guards, plain-text terms per locale, encrypted non-autoloaded Didar storage, completeness gate, and SourceId omission.
 */
final class TermsAndDidarSettingsTest extends TestCase {

	/**
	 * Deterministic test master key.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-012-settings-only';

	/**
	 * Verifies plain-text booking terms CRUD, HTML stripping, capability enforcement, and exact locale reads.
	 */
	public function test_booking_terms_plain_text_crud_and_capability_guard(): void {
		$conn   = $this->create_settings_db_fake();
		$config = new NonSecretConfig( null, null, 'wp_' );
		$repo   = new BookingTermsRepository( $conn, $config );

		$unauth = new BookingTermsService( $repo, new TransactionRunner( $conn ), $this->create_admin_guard( false ) );
		try {
			$unauth->save_terms(
				[
					'fa' => 'شرایط',
					'ar' => 'الشروط',
					'en' => 'Terms',
				]
			);
			$this->fail( 'Expected CatalogValidationException for unauthorized terms save.' );
		} catch ( CatalogValidationException $exception ) {
			$this->assertSame( 403, $exception->getCode() );
		}

		$service = new BookingTermsService( $repo, new TransactionRunner( $conn ), $this->create_admin_guard( true ) );
		$saved   = $service->save_terms(
			[
				'fa' => '<p>قوانین <strong>کلینیک</strong></p>',
				'ar' => "شروط <em>العيادة</em>\r\nالبند ٢",
				'en' => '<script>bad()</script>Clinic <b>terms</b>',
			]
		);

		$this->assertSame( 'قوانین کلینیک', $saved->terms_fa() );
		$this->assertSame( "شروط العيادة\nالبند ٢", $saved->terms_ar() );
		$this->assertSame( 'bad()Clinic terms', $saved->terms_en() );
		$this->assertSame( 'قوانین کلینیک', $service->get_terms_for_locale( 'fa' ) );
		$this->assertSame( 'bad()Clinic terms', $service->get_terms_for_locale( 'en' ) );

		// Unsupported locale fails without fallback.
		$this->expectException( CatalogValidationException::class );
		$service->get_terms_for_locale( 'fr' );
	}

	/**
	 * Verifies Didar API key encryption, non-rendering in admin view, non-autoloaded custom-table storage, and capability guard.
	 */
	public function test_didar_settings_capability_encryption_non_rendering_and_no_autoload(): void {
		$conn   = $this->create_settings_db_fake();
		$config = new NonSecretConfig( null, null, 'wp_' );
		$repo   = new DidarSettingsRepository( $conn, $config );
		$cipher = new DidarSecretCipher( self::TEST_MASTER_KEY );

		$unauth = new DidarSettingsService( $repo, $cipher, new TransactionRunner( $conn ), $this->create_admin_guard( false ) );
		try {
			$unauth->get_settings_for_admin();
			$this->fail( 'Expected DidarSettingsException for unauthorized admin read.' );
		} catch ( DidarSettingsException $exception ) {
			$this->assertSame( 403, $exception->getCode() );
		}

		$service = new DidarSettingsService( $repo, $cipher, new TransactionRunner( $conn ), $this->create_admin_guard( true ) );

		// Save complete enabled configuration.
		$raw_key = 'didar-prod-api-key-never-rendered';
		$view    = $service->save_settings(
			[
				'is_enabled'  => true,
				'base_url'    => 'https://app.didar.me/',
				'api_key'     => $raw_key,
				'owner_id'    => 'owner-uuid-1',
				'pipeline_id' => 'pipeline-callcenter-2',
				'stage_id'    => 'stage-appointment-3',
			]
		);

		$this->assertTrue( $view->is_enabled() );
		$this->assertTrue( $view->is_complete() );
		$this->assertTrue( $view->has_api_key() );
		$this->assertSame( 'https://app.didar.me', $view->base_url() );

		// Admin view never renders raw key or ciphertext or SourceId.
		$view_array = $view->to_array();
		$this->assertArrayNotHasKey( 'api_key', $view_array );
		$this->assertArrayNotHasKey( 'api_key_ciphertext', $view_array );
		$this->assertArrayNotHasKey( 'source_id', $view_array );
		$this->assertArrayNotHasKey( 'SourceId', $view_array );

		// Stored custom-table ciphertext is encrypted (does not contain plaintext key) and decrypts only server-side.
		$stored_row = $conn->didar_settings;
		$this->assertNotNull( $stored_row );
		$this->assertStringNotContainsString( $raw_key, (string) $stored_row['api_key_ciphertext'] );
		$this->assertSame( DidarSecretCipher::CURRENT_KEY_VERSION, $stored_row['key_version'] );

		// Updating stage_id without re-supplying api_key preserves existing encrypted key.
		$updated = $service->save_settings(
			[
				'is_enabled'  => true,
				'base_url'    => 'https://app.didar.me',
				'owner_id'    => 'owner-uuid-1',
				'pipeline_id' => 'pipeline-callcenter-2',
				'stage_id'    => 'stage-appointment-99',
			]
		);
		$this->assertTrue( $updated->has_api_key() );
		$this->assertSame( 'stage-appointment-99', $updated->stage_id() );

		$creds = $service->get_runtime_credentials_for_server();
		$this->assertSame( $raw_key, $creds['api_key'] );
		$this->assertSame( 'stage-appointment-99', $creds['stage_id'] );
		$this->assertTrue( $service->is_enabled_and_complete() );
	}

	/**
	 * Verifies completeness gate, HTTPS-only base URL validation, and SourceId rejection.
	 */
	public function test_didar_completeness_gate_https_validation_and_source_id_rejection(): void {
		$conn    = $this->create_settings_db_fake();
		$config  = new NonSecretConfig( null, null, 'wp_' );
		$repo    = new DidarSettingsRepository( $conn, $config );
		$cipher  = new DidarSecretCipher( self::TEST_MASTER_KEY );
		$service = new DidarSettingsService( $repo, $cipher, new TransactionRunner( $conn ), $this->create_admin_guard( true ) );

		// 1. Enabling without all 5 required settings fails (no HTTP call).
		$missing_cases = [
			'missing_base_url' => [
				'is_enabled'  => true,
				'base_url'    => '',
				'api_key'     => 'k',
				'owner_id'    => 'o',
				'pipeline_id' => 'p',
				'stage_id'    => 's',
			],
			'missing_api_key'  => [
				'is_enabled'  => true,
				'base_url'    => 'https://app.didar.me',
				'api_key'     => '',
				'owner_id'    => 'o',
				'pipeline_id' => 'p',
				'stage_id'    => 's',
			],
			'missing_owner'    => [
				'is_enabled'  => true,
				'base_url'    => 'https://app.didar.me',
				'api_key'     => 'k',
				'owner_id'    => '',
				'pipeline_id' => 'p',
				'stage_id'    => 's',
			],
			'missing_pipeline' => [
				'is_enabled'  => true,
				'base_url'    => 'https://app.didar.me',
				'api_key'     => 'k',
				'owner_id'    => 'o',
				'pipeline_id' => '',
				'stage_id'    => 's',
			],
			'missing_stage'    => [
				'is_enabled'  => true,
				'base_url'    => 'https://app.didar.me',
				'api_key'     => 'k',
				'owner_id'    => 'o',
				'pipeline_id' => 'p',
				'stage_id'    => '',
			],
		];

		foreach ( $missing_cases as $label => $input ) {
			try {
				$service->save_settings( $input );
				$this->fail( "Expected DidarSettingsException for incomplete case: {$label}" );
			} catch ( DidarSettingsException $exception ) {
				$this->assertStringContainsString( 'requires HTTPS base URL', $exception->getMessage() );
			}
		}

		// 2. Non-HTTPS or query-bearing base URL is rejected even when disabled.
		foreach ( [ 'http://app.didar.me', 'https://app.didar.me?apikey=leak', 'https://user:pass@app.didar.me' ] as $bad_url ) {
			try {
				$service->save_settings(
					[
						'is_enabled' => false,
						'base_url'   => $bad_url,
					]
				);
				$this->fail( "Expected DidarSettingsException for bad base_url '{$bad_url}'." );
			} catch ( DidarSettingsException $exception ) {
				$this->assertNotEmpty( $exception->getMessage() );
			}
		}

		// 3. Partial disabled save succeeds, and reports not enabled/not complete.
		$partial = $service->save_settings(
			[
				'is_enabled' => false,
				'base_url'   => DidarSettingsRecord::DEFAULT_BASE_URL,
				'owner_id'   => 'owner-1',
			]
		);
		$this->assertFalse( $partial->is_enabled() );
		$this->assertFalse( $partial->is_complete() );
		$this->assertFalse( $service->is_enabled_and_complete() );

		// 4. Supplying SourceId is rejected.
		$this->expectException( DidarSettingsException::class );
		$service->save_settings(
			[
				'is_enabled' => false,
				'base_url'   => DidarSettingsRecord::DEFAULT_BASE_URL,
				'SourceId'   => 'forbidden-source-id',
			]
		);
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
	 * Creates a stateful in-memory DB fake for mc_booking_terms_settings and mc_didar_settings.
	 *
	 * @return object
	 */
	private function create_settings_db_fake(): object {
		return new class() implements QueryableDatabaseConnectionInterface {

			/**
			 * Singleton terms row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $terms = null;

			/**
			 * Singleton Didar settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $didar_settings = null;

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
			 * Returns matching singleton row.
			 *
			 * @param string            $sql    SQL.
			 * @param array<int, mixed> $params Params.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				unset( $params );

				if ( false !== strpos( $sql, 'mc_booking_terms_settings' ) ) {
					return null !== $this->terms ? [ $this->terms ] : [];
				}

				if ( false !== strpos( $sql, 'mc_didar_settings' ) ) {
					return null !== $this->didar_settings ? [ $this->didar_settings ] : [];
				}

				return [];
			}

			/**
			 * Executes upsert DML statements.
			 *
			 * @param string            $sql    SQL.
			 * @param array<int, mixed> $params Params.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				$now = '2026-12-07 06:00:00.000000';

				if ( false !== strpos( $sql, 'mc_booking_terms_settings' ) ) {
					$this->terms = [
						'settings_id' => (int) $params[0],
						'terms_fa'    => (string) $params[1],
						'terms_ar'    => (string) $params[2],
						'terms_en'    => (string) $params[3],
						'created_at'  => $this->terms['created_at'] ?? $now,
						'updated_at'  => $now,
					];

					return 1;
				}

				if ( false !== strpos( $sql, 'mc_didar_settings' ) ) {
					$this->didar_settings = [
						'settings_id'        => (int) $params[0],
						'is_enabled'         => (int) $params[1],
						'base_url'           => (string) $params[2],
						'api_key_ciphertext' => (string) $params[3],
						'key_version'        => (int) $params[4],
						'owner_id'           => (string) $params[5],
						'pipeline_id'        => (string) $params[6],
						'stage_id'           => (string) $params[7],
						'created_at'         => $this->didar_settings['created_at'] ?? $now,
						'updated_at'         => $now,
					];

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
