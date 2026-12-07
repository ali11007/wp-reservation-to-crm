<?php
/**
 * Restricted Didar settings domain service enforcing capability, encryption, completeness gate, and SourceId omission (IMP-012).
 *
 * @package MahanClinic\Booking\Didar\Settings
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Settings;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;

/**
 * Manages encrypted non-autoloaded Didar integration settings without leaking secrets or making connectivity calls.
 */
final class DidarSettingsService {

	/**
	 * Settings repository.
	 *
	 * @var DidarSettingsRepository
	 */
	private DidarSettingsRepository $repository;

	/**
	 * Authenticated API key cipher.
	 *
	 * @var DidarSecretCipher
	 */
	private DidarSecretCipher $cipher;

	/**
	 * Explicit UTC transaction runner.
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
	 * @param DidarSettingsRepository $repository       Settings repository.
	 * @param DidarSecretCipher       $cipher           Authenticated key cipher.
	 * @param TransactionRunner       $transactions     Transaction runner.
	 * @param CapabilityGuard         $capability_guard Capability guard.
	 */
	public function __construct(
		DidarSettingsRepository $repository,
		DidarSecretCipher $cipher,
		TransactionRunner $transactions,
		CapabilityGuard $capability_guard
	) {
		$this->repository       = $repository;
		$this->cipher           = $cipher;
		$this->transactions     = $transactions;
		$this->capability_guard = $capability_guard;
	}

	/**
	 * Returns secret-free Didar settings for authorized administrators (API key is never rendered).
	 *
	 * @return DidarSettingsView
	 */
	public function get_settings_for_admin(): DidarSettingsView {
		$this->assert_admin_authorized();

		$record = $this->repository->get();
		if ( null === $record ) {
			return new DidarSettingsView(
				false,
				DidarSettingsRecord::DEFAULT_BASE_URL,
				false,
				DidarSecretCipher::CURRENT_KEY_VERSION,
				'',
				'',
				'',
				false,
				null
			);
		}

		return $record->to_admin_view();
	}

	/**
	 * Validates, encrypts API key, and saves Didar settings (requiring completeness when enabled, without network calls).
	 *
	 * Rejects any SourceId setting key and never returns the API key or ciphertext.
	 *
	 * @param array<string, mixed> $input Settings input map (is_enabled, base_url, api_key, owner_id, pipeline_id, stage_id).
	 * @return DidarSettingsView
	 * @throws DidarSettingsException When unauthorized, SourceId is supplied, validation fails, or incomplete while enabled.
	 */
	public function save_settings( array $input ): DidarSettingsView {
		$this->assert_admin_authorized();
		$this->assert_no_source_id_key( $input );

		$is_enabled  = (bool) ( $input['is_enabled'] ?? false );
		$base_url    = isset( $input['base_url'] ) && is_string( $input['base_url'] ) ? $input['base_url'] : '';
		$owner_id    = isset( $input['owner_id'] ) && is_string( $input['owner_id'] ) ? $input['owner_id'] : '';
		$pipeline_id = isset( $input['pipeline_id'] ) && is_string( $input['pipeline_id'] ) ? $input['pipeline_id'] : '';
		$stage_id    = isset( $input['stage_id'] ) && is_string( $input['stage_id'] ) ? $input['stage_id'] : '';
		$raw_api_key = isset( $input['api_key'] ) && is_string( $input['api_key'] ) ? trim( $input['api_key'] ) : '';

		if ( '' !== $raw_api_key && 1 === preg_match( '/[\x00-\x1F\x7F]/', $raw_api_key ) ) {
			throw new DidarSettingsException( 'Didar API key contains invalid control characters.' );
		}

		$saved = $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use (
				$is_enabled,
				$base_url,
				$owner_id,
				$pipeline_id,
				$stage_id,
				$raw_api_key
			): DidarSettingsRecord {
				unset( $conn );

				$existing = $this->repository->lock_for_update();

				if ( '' !== $raw_api_key ) {
					$key_version = DidarSecretCipher::CURRENT_KEY_VERSION;
					$ciphertext  = $this->cipher->encrypt( $raw_api_key, $key_version );
				} elseif ( null !== $existing && $existing->has_api_key() ) {
					$key_version = $existing->key_version();
					$ciphertext  = $existing->api_key_ciphertext();
				} else {
					$key_version = DidarSecretCipher::CURRENT_KEY_VERSION;
					$ciphertext  = '';
				}

				if ( $is_enabled && '' !== $ciphertext ) {
					// Ensure stored ciphertext can be authenticated before enabling integration.
					$this->cipher->decrypt( $ciphertext, $key_version );
				}

				$now    = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
				$record = new DidarSettingsRecord(
					$is_enabled,
					$base_url,
					$ciphertext,
					$key_version,
					$owner_id,
					$pipeline_id,
					$stage_id,
					$now,
					$now
				);

				return $this->repository->save( $record );
			}
		);

		return $saved->to_admin_view();
	}

	/**
	 * Checks locally whether Didar integration is enabled and has complete valid settings (no HTTP call).
	 *
	 * @return bool
	 */
	public function is_enabled_and_complete(): bool {
		$record = $this->repository->get();
		if ( null === $record || ! $record->is_enabled() ) {
			return false;
		}

		if ( ! $record->is_complete() ) {
			return false;
		}

		try {
			$this->cipher->decrypt( $record->api_key_ciphertext(), $record->key_version() );

			return true;
		} catch ( DidarSettingsException $exception ) {
			unset( $exception );

			return false;
		}
	}

	/**
	 * Returns decrypted Didar credentials strictly for server-side CRM adapter use when enabled and complete.
	 *
	 * @return array{base_url:string,api_key:string,owner_id:string,pipeline_id:string,stage_id:string}
	 * @throws DidarSettingsException When integration is disabled, incomplete, or key decryption fails.
	 */
	public function get_runtime_credentials_for_server(): array {
		$record = $this->repository->get();
		if ( null === $record || ! $record->is_enabled() || ! $record->is_complete() ) {
			throw new DidarSettingsException( 'Didar integration is disabled or incomplete.' );
		}

		$api_key = $this->cipher->decrypt( $record->api_key_ciphertext(), $record->key_version() );

		return [
			'base_url'    => $record->base_url(),
			'api_key'     => $api_key,
			'owner_id'    => $record->owner_id(),
			'pipeline_id' => $record->pipeline_id(),
			'stage_id'    => $record->stage_id(),
		];
	}

	/**
	 * Rejects any attempt to pass deprecated/out-of-scope SourceId configuration.
	 *
	 * @param array<string, mixed> $input Settings input map.
	 * @return void
	 * @throws DidarSettingsException When SourceId or source_id is present.
	 */
	private function assert_no_source_id_key( array $input ): void {
		foreach ( array_keys( $input ) as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}

			$normalized = strtolower( str_replace( [ '-', '_' ], '', $key ) );
			if ( 'sourceid' === $normalized ) {
				throw new DidarSettingsException( 'SourceId is out of scope and cannot be configured.' );
			}
		}
	}

	/**
	 * Enforces manage_options capability.
	 *
	 * @return void
	 * @throws DidarSettingsException When unauthorized.
	 */
	private function assert_admin_authorized(): void {
		if ( ! $this->capability_guard->can_manage() ) {
			throw new DidarSettingsException( 'Administrator capability manage_options is required.', 403 );
		}
	}
}
