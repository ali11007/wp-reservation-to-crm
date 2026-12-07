<?php
/**
 * Exception raised on Didar field-map validation, authorization, uniqueness, or readiness failures.
 *
 * @package MahanClinic\Booking\Didar\FieldMap
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\FieldMap;

use RuntimeException;

/**
 * Domain exception for Didar fixed field-map and readiness errors.
 */
final class DidarFieldMapException extends RuntimeException {
}
