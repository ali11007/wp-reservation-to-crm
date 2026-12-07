<?php
/**
 * Capability-guarded plain-text booking terms domain service (IMP-012 / BR-016).
 *
 * @package MahanClinic\Booking\Booking\Terms
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Terms;

use InvalidArgumentException;
use MahanClinic\Booking\Booking\Catalog\CatalogValidationException;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Localization;

/**
 * Manages restricted manage_options booking-terms CRUD and exact-locale public plain-text reads.
 */
final class BookingTermsService {

	/**
	 * Terms repository.
	 *
	 * @var BookingTermsRepository
	 */
	private BookingTermsRepository $terms;

	/**
	 * Transaction runner.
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
	 * Constructor.
	 *
	 * @param BookingTermsRepository $terms            Terms repository.
	 * @param TransactionRunner      $transactions     Transaction runner.
	 * @param CapabilityGuard        $capability_guard Capability guard.
	 */
	public function __construct(
		BookingTermsRepository $terms,
		TransactionRunner $transactions,
		CapabilityGuard $capability_guard
	) {
		$this->terms            = $terms;
		$this->transactions     = $transactions;
		$this->capability_guard = $capability_guard;
	}

	/**
	 * Saves plain-text terms for all supported locales (manage_options required).
	 *
	 * @param array<string, mixed> $localized_terms Map keyed by 'fa', 'ar', and 'en'.
	 * @return BookingTermsRecord
	 * @throws CatalogValidationException When unauthorized or any locale text is missing/empty.
	 */
	public function save_terms( array $localized_terms ): BookingTermsRecord {
		$this->assert_admin_authorized();

		foreach ( Localization::SUPPORTED_LOCALES as $locale ) {
			if ( ! isset( $localized_terms[ $locale ] ) || ! is_string( $localized_terms[ $locale ] ) ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed locale identifier.
				throw new CatalogValidationException( sprintf( 'Missing plain-text booking terms for "%s".', $locale ) );
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		$terms_fa = BookingTermsRecord::sanitize_plain_text( $localized_terms[ Localization::LOCALE_FA ], Localization::LOCALE_FA );
		$terms_ar = BookingTermsRecord::sanitize_plain_text( $localized_terms[ Localization::LOCALE_AR ], Localization::LOCALE_AR );
		$terms_en = BookingTermsRecord::sanitize_plain_text( $localized_terms[ Localization::LOCALE_EN ], Localization::LOCALE_EN );

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use ( $terms_fa, $terms_ar, $terms_en ): BookingTermsRecord {
				unset( $conn );

				return $this->terms->save( $terms_fa, $terms_ar, $terms_en );
			}
		);
	}

	/**
	 * Reads current plain-text terms across all locales for authorized administrators.
	 *
	 * @return BookingTermsRecord|null
	 */
	public function get_terms_for_admin(): ?BookingTermsRecord {
		$this->assert_admin_authorized();

		return $this->terms->get();
	}

	/**
	 * Reads plain-text terms for one supported public locale without fallback or acceptance storage.
	 *
	 * @param string $locale Supported locale ('fa', 'ar', or 'en').
	 * @return string|null Plain-text terms or null if unconfigured.
	 * @throws CatalogValidationException When locale is unsupported.
	 */
	public function get_terms_for_locale( string $locale ): ?string {
		try {
			$validated = Localization::require_supported_locale( $locale );
		} catch ( InvalidArgumentException $exception ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception chaining.
			throw new CatalogValidationException( $exception->getMessage(), 0, $exception );
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$record = $this->terms->get();
		if ( null === $record ) {
			return null;
		}

		return $record->for_locale( $validated );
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
}
