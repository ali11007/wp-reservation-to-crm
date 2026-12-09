<?php
/**
 * Unit tests for the restricted IMP-032 WordPress-admin screen shell.
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Admin\AdminSettingsPage;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\AssetRegistry;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies the restricted admin-page shell never bootstraps secrets and denies unauthorized access.
 */
final class AdminSettingsPageTest extends TestCase {

	/**
	 * Verifies the mount point exposes only a safe REST root/nonce bootstrap object.
	 *
	 * @return void
	 */
	public function test_rendered_shell_contains_only_rest_bootstrap_and_no_configuration_or_secret_fields(): void {
		$page = new AdminSettingsPage(
			new CapabilityGuard( static fn (): bool => true, static fn (): bool => true ),
			new AssetRegistry( dirname( __DIR__, 3 ), 'https://example.test/plugin', 'test', static fn (): bool => true )
		);

		ob_start();
		$page->render_page();
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'mc-booking-settings-admin', $output );
		$this->assertStringContainsString( '/mahan-clinic/v1/admin', $output );
		$this->assertStringNotContainsString( 'api_key', $output );
		$this->assertStringNotContainsString( 'ciphertext', $output );
		$this->assertStringNotContainsString( 'didar_key', $output );
	}

	/**
	 * Verifies an unauthorised request cannot render the screen.
	 *
	 * @return void
	 */
	public function test_unauthorized_screen_render_is_denied(): void {
		$page = new AdminSettingsPage(
			new CapabilityGuard( static fn (): bool => false, static fn (): bool => true ),
			new AssetRegistry( dirname( __DIR__, 3 ), 'https://example.test/plugin', 'test', static fn (): bool => true )
		);

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionCode( 403 );
		$page->render_page();
	}
}
