<?php
/**
 * Shared request extractor resolving owner+tab calendar draft UUID and raw per-tab secret (IMP-048).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Admin\Http\AdminInputValidationException;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;

/**
 * Extracts per-tab secret strictly from request headers, per-draft HttpOnly cookie, or explicit parameter.
 */
final class DraftTabSecretRequest {

	/**
	 * Standard HTTP request/response header carrying the per-tab draft secret.
	 *
	 * @var string
	 */
	public const HEADER_TAB_SECRET = 'X-MC-Draft-Tab-Secret';

	/**
	 * Per-draft HttpOnly/SameSite cookie prefix for browser-tab secret binding.
	 *
	 * @var string
	 */
	public const COOKIE_PREFIX = 'mc_draft_tab_';

	/**
	 * Canonical draft UUID string.
	 *
	 * @var string
	 */
	private string $draft_id;

	/**
	 * Raw per-tab secret supplied by caller.
	 *
	 * @var string
	 */
	private string $raw_tab_nonce;

	/**
	 * Constructor.
	 *
	 * @param string $draft_id      Canonical draft UUID.
	 * @param string $raw_tab_nonce Raw per-tab secret.
	 */
	public function __construct( string $draft_id, string $raw_tab_nonce ) {
		$this->draft_id      = $draft_id;
		$this->raw_tab_nonce = $raw_tab_nonce;
	}

	/**
	 * Parses required draft_id and mandatory tab secret strictly without exposing secrets in errors.
	 *
	 * @param AdminRequestInput $input             Request input reader.
	 * @param string[]          $allowed_body_keys Allowed top-level body keys for this endpoint.
	 * @return self
	 * @throws AdminInputValidationException When draft_id or tab secret is missing or malformed.
	 */
	public static function from_input( AdminRequestInput $input, array $allowed_body_keys = [] ): self {
		$input->assert_allowed_body_keys( array_merge( $allowed_body_keys, [ 'tab_nonce' ] ) );

		$draft_id      = $input->require_uuid( 'draft_id' );
		$raw_tab_nonce = self::extract_optional_secret( $input, $draft_id );

		if ( null === $raw_tab_nonce || '' === $raw_tab_nonce ) {
			throw new AdminInputValidationException(
				'A valid per-tab secret header or cookie is required to access a private calendar draft.',
				'mc_invalid_draft_request',
				400,
				'tab_nonce'
			);
		}

		return new self( $draft_id, $raw_tab_nonce );
	}

	/**
	 * Attempts to extract an optional raw tab secret from header, per-draft cookie, or body parameter.
	 *
	 * @param AdminRequestInput $input    Request input reader.
	 * @param string|null       $draft_id Optional draft UUID used to look up per-draft cookie.
	 * @return string|null
	 * @throws AdminInputValidationException When supplied parameter is non-string or blank.
	 */
	public static function extract_optional_secret( AdminRequestInput $input, ?string $draft_id = null ): ?string {
		$header = $input->header( self::HEADER_TAB_SECRET );
		if ( null !== $header ) {
			$trimmed = trim( $header );
			return '' !== $trimmed ? $trimmed : null;
		}

		if ( null !== $draft_id ) {
			$cookie_name = self::cookie_name( $draft_id );
			$cookie      = $input->cookie( $cookie_name );
			if ( null !== $cookie ) {
				$trimmed = trim( $cookie );
				return '' !== $trimmed ? $trimmed : null;
			}
		}

		$param = $input->optional_string( 'tab_nonce' );
		if ( null !== $param ) {
			$trimmed = trim( $param );
			if ( '' === $trimmed ) {
				throw new AdminInputValidationException( 'Parameter "tab_nonce" cannot be empty.', 'mc_invalid_draft_request', 400, 'tab_nonce' );
			}

			return $trimmed;
		}

		return null;
	}

	/**
	 * Builds canonical HttpOnly/SameSite cookie name bound to one draft UUID.
	 *
	 * @param string $draft_id Canonical lowercase draft UUID.
	 * @return string
	 */
	public static function cookie_name( string $draft_id ): string {
		return self::COOKIE_PREFIX . str_replace( '-', '', $draft_id );
	}

	/**
	 * Returns canonical draft UUID string.
	 *
	 * @return string
	 */
	public function draft_id(): string {
		return $this->draft_id;
	}

	/**
	 * Returns raw per-tab secret string.
	 *
	 * @return string
	 */
	public function raw_tab_nonce(): string {
		return $this->raw_tab_nonce;
	}
}
