<?php
/**
 * Exception raised on Didar settings authorization, validation, encryption, or completeness failures.
 *
 * @package MahanClinic\Booking\Didar\Settings
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Settings;

use RuntimeException;

/**
 * Safe exception for Didar integration configuration errors (never echoes API keys).
 */
final class DidarSettingsException extends RuntimeException {
}
