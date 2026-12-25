<?php
/**
 * WordPress media attachment validation and URL resolution helpers for catalog thumbnails.
 *
 * @package MahanClinic\Booking\Booking\Catalog
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Catalog;

/**
 * Decouples catalog domain and serializers from direct WordPress media library globals.
 */
final class CatalogThumbnailSupport {

	/**
	 * Default WordPress image size used for catalog thumbnails.
	 *
	 * @var string
	 */
	public const DEFAULT_IMAGE_SIZE = 'thumbnail';

	/**
	 * Validates that a positive attachment ID refers to an existing WordPress image attachment.
	 *
	 * @param int $attachment_id WordPress attachment post ID.
	 * @return bool
	 */
	public static function is_valid_image_attachment( int $attachment_id ): bool {
		if ( $attachment_id < 1 ) {
			return false;
		}

		if ( function_exists( 'wp_attachment_is_image' ) ) {
			return (bool) wp_attachment_is_image( $attachment_id );
		}

		return false;
	}

	/**
	 * Resolves a safe HTTP(S) thumbnail URL for an attachment ID, or null when unset/missing.
	 *
	 * @param int|null $attachment_id Optional WordPress attachment post ID.
	 * @param string   $size          WordPress registered image size (default 'thumbnail').
	 * @return string|null
	 */
	public static function resolve_url( ?int $attachment_id, string $size = self::DEFAULT_IMAGE_SIZE ): ?string {
		if ( null === $attachment_id || $attachment_id < 1 ) {
			return null;
		}

		if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
			return null;
		}

		$url = wp_get_attachment_image_url( $attachment_id, $size );
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return null;
		}

		$sanitized = function_exists( 'esc_url_raw' )
			? esc_url_raw( trim( $url ), [ 'http', 'https' ] )
			: trim( $url );

		if ( ! is_string( $sanitized ) || '' === $sanitized ) {
			return null;
		}

		$scheme = strtolower( (string) self::parse_url_component( $sanitized, PHP_URL_SCHEME ) );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return null;
		}

		return $sanitized;
	}

	/**
	 * Validates a raw nullable thumbnail attachment ID, throwing CatalogValidationException on invalid values.
	 *
	 * @param int|null      $thumbnail_id        Nullable attachment ID.
	 * @param callable|null $attachment_verifier Optional callable(int): bool verifying attachment existence/type.
	 * @return void
	 * @throws CatalogValidationException When ID is non-positive or fails attachment verification.
	 */
	public static function assert_valid_thumbnail_id( ?int $thumbnail_id, ?callable $attachment_verifier = null ): void {
		if ( null === $thumbnail_id ) {
			return;
		}

		if ( $thumbnail_id < 1 ) {
			throw new CatalogValidationException( 'Thumbnail attachment ID must be a positive integer.' );
		}

		$verifier = $attachment_verifier ?? [ self::class, 'is_valid_image_attachment' ];
		if ( ! (bool) $verifier( $thumbnail_id ) ) {
			throw new CatalogValidationException( 'Selected thumbnail must be an existing WordPress image attachment.' );
		}
	}

	/**
	 * Parses a URL component using wp_parse_url() when WordPress is loaded.
	 *
	 * @param string $url       URL string.
	 * @param int    $component PHP_URL_* component constant.
	 * @return mixed
	 */
	private static function parse_url_component( string $url, int $component = -1 ) {
		if ( function_exists( 'wp_parse_url' ) ) {
			return wp_parse_url( $url, $component );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Fallback only when WordPress is unavailable.
		return parse_url( $url, $component );
	}
}
