<?php
/**
 * Authenticated AES-256-GCM cipher for Didar API key persistence in mc_didar_settings (SEC-005 / ADR-011).
 *
 * @package MahanClinic\Booking\Didar\Settings
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Settings;

use MahanClinic\Booking\Support\Crypto;

/**
 * Encrypts and decrypts Didar API keys using key-versioned domain separation and GCM AAD without storing keys in plaintext.
 */
final class DidarSecretCipher {

	/**
	 * Current encryption key version.
	 *
	 * @var int
	 */
	public const CURRENT_KEY_VERSION = 1;

	/**
	 * OpenSSL cipher method.
	 *
	 * @var string
	 */
	private const CIPHER_METHOD = 'aes-256-gcm';

	/**
	 * GCM IV byte length.
	 *
	 * @var int
	 */
	private const IV_BYTES = 12;

	/**
	 * GCM authentication tag byte length.
	 *
	 * @var int
	 */
	private const TAG_BYTES = 16;

	/**
	 * Binary format marker byte.
	 *
	 * @var string
	 */
	private const FORMAT_VERSION_BYTE = "\x01";

	/**
	 * Optional master secret override for unit tests.
	 *
	 * @var string|null
	 */
	private ?string $secret_override;

	/**
	 * Constructor.
	 *
	 * @param string|null $secret_override Optional master secret override.
	 */
	public function __construct( ?string $secret_override = null ) {
		$this->secret_override = $secret_override;
	}

	/**
	 * Encrypts a non-empty plaintext Didar API key into binary ciphertext for LONGBLOB persistence.
	 *
	 * @param string $plaintext_api_key Raw Didar API key.
	 * @param int    $key_version       Key version (>= 1).
	 * @return string Binary ciphertext envelope.
	 * @throws DidarSettingsException When key is empty, key_version invalid, or OpenSSL fails.
	 */
	public function encrypt( string $plaintext_api_key, int $key_version = self::CURRENT_KEY_VERSION ): string {
		$trimmed = trim( $plaintext_api_key );
		if ( '' === $trimmed ) {
			throw new DidarSettingsException( 'Didar API key cannot be empty when encrypting.' );
		}

		if ( $key_version < 1 ) {
			throw new DidarSettingsException( 'Didar encryption key version must be at least 1.' );
		}

		if ( ! function_exists( 'openssl_encrypt' ) ) {
			throw new DidarSettingsException( 'OpenSSL extension is required for Didar API key encryption.' );
		}

		$key = $this->derive_key( $key_version );
		$iv  = Crypto::random_bytes( self::IV_BYTES );
		$tag = '';
		$aad = 'mc_didar_settings_api_key|v' . $key_version;

		$ciphertext = openssl_encrypt(
			$trimmed,
			self::CIPHER_METHOD,
			$key,
			OPENSSL_RAW_DATA,
			$iv,
			$tag,
			$aad,
			self::TAG_BYTES
		);

		if ( ! is_string( $ciphertext ) || '' === $ciphertext || self::TAG_BYTES !== strlen( $tag ) ) {
			throw new DidarSettingsException( 'Failed to encrypt Didar API key.' );
		}

		return self::FORMAT_VERSION_BYTE . $iv . $tag . $ciphertext;
	}

	/**
	 * Decrypts stored LONGBLOB ciphertext into the plaintext Didar API key for server-side HTTP transport only.
	 *
	 * @param string $binary_ciphertext Stored binary ciphertext envelope.
	 * @param int    $key_version       Stored key_version.
	 * @return string Plaintext Didar API key.
	 * @throws DidarSettingsException When ciphertext is empty, malformed, tampered, or key_version mismatches.
	 */
	public function decrypt( string $binary_ciphertext, int $key_version ): string {
		if ( '' === $binary_ciphertext || $key_version < 1 ) {
			throw new DidarSettingsException( 'Encrypted Didar API key is missing or invalid.' );
		}

		$min_len = 1 + self::IV_BYTES + self::TAG_BYTES + 1;
		if ( strlen( $binary_ciphertext ) < $min_len || self::FORMAT_VERSION_BYTE !== $binary_ciphertext[0] ) {
			throw new DidarSettingsException( 'Malformed encrypted Didar API key payload.' );
		}

		if ( ! function_exists( 'openssl_decrypt' ) ) {
			throw new DidarSettingsException( 'OpenSSL extension is required for Didar API key decryption.' );
		}

		$iv         = substr( $binary_ciphertext, 1, self::IV_BYTES );
		$tag        = substr( $binary_ciphertext, 1 + self::IV_BYTES, self::TAG_BYTES );
		$ciphertext = substr( $binary_ciphertext, 1 + self::IV_BYTES + self::TAG_BYTES );
		$key        = $this->derive_key( $key_version );
		$aad        = 'mc_didar_settings_api_key|v' . $key_version;

		$plaintext = openssl_decrypt(
			$ciphertext,
			self::CIPHER_METHOD,
			$key,
			OPENSSL_RAW_DATA,
			$iv,
			$tag,
			$aad
		);

		if ( ! is_string( $plaintext ) || '' === trim( $plaintext ) ) {
			throw new DidarSettingsException( 'Failed to authenticate encrypted Didar API key.' );
		}

		return $plaintext;
	}

	/**
	 * Derives a versioned 256-bit AES key from the site secret.
	 *
	 * @param int $key_version Positive key version.
	 * @return string 32-byte binary key.
	 */
	private function derive_key( int $key_version ): string {
		$master = Crypto::resolve_site_hmac_secret( $this->secret_override );

		return hash_hmac( 'sha256', 'mc_didar_api_key_v' . $key_version, $master, true );
	}
}
