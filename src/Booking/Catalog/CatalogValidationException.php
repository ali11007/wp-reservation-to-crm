<?php
/**
 * Exception raised on catalog validation, eligibility, mapping-gate, or authorization errors.
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

use RuntimeException;

/**
 * Signals invalid doctor/service configuration, unauthorized catalog access, or blocked deletion.
 */
final class CatalogValidationException extends RuntimeException {
}
