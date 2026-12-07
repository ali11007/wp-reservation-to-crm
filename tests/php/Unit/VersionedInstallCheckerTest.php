<?php
/**
 * Unit tests for VersionedInstallChecker.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Support\Lifecycle\DatabaseCompatibilityProbeInterface;
use MahanClinic\Booking\Support\Lifecycle\InstallCheckInterface;
use MahanClinic\Booking\Support\Lifecycle\InstallationException;
use MahanClinic\Booking\Support\Lifecycle\VersionedInstallChecker;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies versioned activation compatibility checks and delegation rules.
 */
final class VersionedInstallCheckerTest extends TestCase {

	/**
	 * Verifies supported MySQL 5.7+ / MariaDB 10.3+ and InnoDB pass install checks.
	 */
	public function test_passes_on_supported_mysql_and_mariadb_with_innodb(): void {
		foreach ( [ '5.7.44-log', '8.0.36', '10.3.39-MariaDB', '10.6.18-MariaDB' ] as $server_version ) {
			$probe   = $this->make_probe( $server_version, true );
			$checker = new VersionedInstallChecker(
				$probe,
				[],
				'7.4.33',
				static function () {
					return false;
				}
			);

			$checker->check();
			$this->assertSame( 'versioned_install_checker', $checker->name() );
		}
	}

	/**
	 * Verifies unsupported PHP versions are rejected.
	 */
	public function test_rejects_unsupported_php_version(): void {
		$probe   = $this->make_probe( '8.0.36', true );
		$checker = new VersionedInstallChecker( $probe, [], '7.3.33' );

		$this->expectException( InstallationException::class );
		$this->expectExceptionMessage( 'PHP 7.4.0' );

		$checker->check();
	}

	/**
	 * Verifies unsupported database server versions are rejected.
	 */
	public function test_rejects_unsupported_database_versions(): void {
		foreach ( [ '5.6.51', '10.2.44-MariaDB', 'invalid-version' ] as $bad_version ) {
			$probe   = $this->make_probe( $bad_version, true );
			$checker = new VersionedInstallChecker( $probe, [], '8.2.0' );

			try {
				$checker->check();
				$this->fail( sprintf( 'Expected InstallationException for DB version "%s".', $bad_version ) );
			} catch ( InstallationException $exception ) {
				$this->assertStringContainsString( 'MySQL 5.7.0+', $exception->getMessage() );
			}
		}
	}

	/**
	 * Verifies disabled InnoDB engine is rejected.
	 */
	public function test_rejects_when_innodb_is_not_supported(): void {
		$probe   = $this->make_probe( '5.7.44', false );
		$checker = new VersionedInstallChecker( $probe, [], '8.2.0' );

		$this->expectException( InstallationException::class );
		$this->expectExceptionMessage( 'InnoDB' );

		$checker->check();
	}

	/**
	 * Verifies malformed or future stored schema versions are refused without modifying options.
	 */
	public function test_rejects_invalid_or_downgrade_schema_version(): void {
		$probe = $this->make_probe( '8.0.36', true );

		$malformed_checker = new VersionedInstallChecker(
			$probe,
			[],
			'8.2.0',
			static function () {
				return 'not-an-integer';
			}
		);

		try {
			$malformed_checker->check();
			$this->fail( 'Expected InstallationException for malformed mc_schema_version.' );
		} catch ( InstallationException $exception ) {
			$this->assertStringContainsString( 'mc_schema_version', $exception->getMessage() );
		}

		$downgrade_checker = new VersionedInstallChecker(
			$probe,
			[],
			'8.2.0',
			static function () {
				return '5';
			},
			2
		);

		$this->expectException( InstallationException::class );
		$this->expectExceptionMessage( 'newer than supported' );
		$downgrade_checker->check();
	}

	/**
	 * Verifies delegated versioned install checks execute in order.
	 */
	public function test_delegates_to_registered_versioned_checks(): void {
		$probe = $this->make_probe( '10.3.39-MariaDB', true );
		$calls = [];

		$first = new class( $calls ) implements InstallCheckInterface {
			/**
			 * Recorded call log.
			 *
			 * @var string[]
			 */
			private array $calls;

			/**
			 * Constructor.
			 *
			 * @param string[] $calls Shared call log reference.
			 */
			public function __construct( array &$calls ) {
				$this->calls = &$calls;
			}

			/**
			 * Check name.
			 *
			 * @return string
			 */
			public function name(): string {
				return 'first';
			}

			/**
			 * Runs check.
			 *
			 * @return void
			 */
			public function check(): void {
				$this->calls[] = 'first';
			}
		};

		$second = new class( $calls ) implements InstallCheckInterface {
			/**
			 * Recorded call log.
			 *
			 * @var string[]
			 */
			private array $calls;

			/**
			 * Constructor.
			 *
			 * @param string[] $calls Shared call log reference.
			 */
			public function __construct( array &$calls ) {
				$this->calls = &$calls;
			}

			/**
			 * Check name.
			 *
			 * @return string
			 */
			public function name(): string {
				return 'second';
			}

			/**
			 * Runs check.
			 *
			 * @return void
			 */
			public function check(): void {
				$this->calls[] = 'second';
			}
		};

		$checker = new VersionedInstallChecker(
			$probe,
			[ $first, $second ],
			'8.2.0',
			static function () {
				return 1;
			},
			1
		);

		$checker->check();

		$this->assertSame( [ 'first', 'second' ], $calls );
	}

	/**
	 * Creates an in-memory database probe stub.
	 *
	 * @param string $version Server version string.
	 * @param bool   $innodb  Whether InnoDB is supported.
	 * @return DatabaseCompatibilityProbeInterface
	 */
	private function make_probe( string $version, bool $innodb ): DatabaseCompatibilityProbeInterface {
		return new class( $version, $innodb ) implements DatabaseCompatibilityProbeInterface {
			/**
			 * Server version.
			 *
			 * @var string
			 */
			private string $version;

			/**
			 * InnoDB flag.
			 *
			 * @var bool
			 */
			private bool $innodb;

			/**
			 * Constructor.
			 *
			 * @param string $version Server version.
			 * @param bool   $innodb  InnoDB flag.
			 */
			public function __construct( string $version, bool $innodb ) {
				$this->version = $version;
				$this->innodb  = $innodb;
			}

			/**
			 * Returns server version.
			 *
			 * @return string
			 */
			public function server_version(): string {
				return $this->version;
			}

			/**
			 * Returns InnoDB support flag.
			 *
			 * @return bool
			 */
			public function is_innodb_supported(): bool {
				return $this->innodb;
			}
		};
	}
}
