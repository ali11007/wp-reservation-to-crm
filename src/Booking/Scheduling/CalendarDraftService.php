<?php
/**
 * Private owner+tab-nonce calendar draft lifecycle service (CAL / BR-029 / FR-023 / IMP-017).
 *
 * @package MahanClinic\Booking\Booking\Scheduling
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Scheduling;

use DateTimeImmutable;
use InvalidArgumentException;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Support\Crypto;
use MahanClinic\Booking\Support\Database\DatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;
use MahanClinic\Booking\Support\Uuid;

/**
 * Manages private per-administrator, per-tab calendar drafts, If-Match draft CAS, save/discard integration, and 7-day expiry.
 */
final class CalendarDraftService {

	/**
	 * Queryable database connection for DB UTC clock verification.
	 *
	 * @var QueryableDatabaseConnectionInterface
	 */
	private QueryableDatabaseConnectionInterface $connection;

	/**
	 * Calendar draft repository.
	 *
	 * @var CalendarDraftRepository
	 */
	private CalendarDraftRepository $drafts;

	/**
	 * Doctor calendar service for saved grid loading and atomic save/delete integration.
	 *
	 * @var DoctorCalendarService
	 */
	private DoctorCalendarService $calendar_service;

	/**
	 * Global scheduling settings repository.
	 *
	 * @var SchedulingSettingsRepository
	 */
	private SchedulingSettingsRepository $settings;

	/**
	 * Explicit UTC transaction runner.
	 *
	 * @var TransactionRunner
	 */
	private TransactionRunner $transactions;

	/**
	 * Capability guard enforcing manage_options on every draft access.
	 *
	 * @var CapabilityGuard
	 */
	private CapabilityGuard $capability_guard;

	/**
	 * WordPress IANA timezone mirror authority.
	 *
	 * @var TimezoneAuthority
	 */
	private TimezoneAuthority $timezone_authority;

	/**
	 * Optional acting WordPress admin user ID provider.
	 *
	 * @var callable|null
	 */
	private $current_user_id_provider;

	/**
	 * Optional authoritative UTC now provider for deterministic unit/TZ testing.
	 *
	 * @var callable|null
	 */
	private $utc_now_provider;

	/**
	 * Constructor.
	 *
	 * @param QueryableDatabaseConnectionInterface $connection               Active connection.
	 * @param CalendarDraftRepository              $drafts                   Draft repository.
	 * @param DoctorCalendarService                $calendar_service         Saved calendar service.
	 * @param SchedulingSettingsRepository         $settings                 Scheduling settings repository.
	 * @param TransactionRunner                    $transactions             Transaction runner.
	 * @param CapabilityGuard                      $capability_guard         Capability guard.
	 * @param TimezoneAuthority                    $timezone_authority       WordPress timezone guard.
	 * @param callable|null                        $current_user_id_provider Optional current WP user ID provider.
	 * @param callable|null                        $utc_now_provider         Optional UTC now DateTimeImmutable provider.
	 */
	public function __construct(
		QueryableDatabaseConnectionInterface $connection,
		CalendarDraftRepository $drafts,
		DoctorCalendarService $calendar_service,
		SchedulingSettingsRepository $settings,
		TransactionRunner $transactions,
		CapabilityGuard $capability_guard,
		TimezoneAuthority $timezone_authority,
		?callable $current_user_id_provider = null,
		?callable $utc_now_provider = null
	) {
		$this->connection               = $connection;
		$this->drafts                   = $drafts;
		$this->calendar_service         = $calendar_service;
		$this->settings                 = $settings;
		$this->transactions             = $transactions;
		$this->capability_guard         = $capability_guard;
		$this->timezone_authority       = $timezone_authority;
		$this->current_user_id_provider = $current_user_id_provider;
		$this->utc_now_provider         = $utc_now_provider;
	}

	/**
	 * Loads the doctor's saved calendar and either resumes the matching unexpired owner+tab draft or creates a fresh draft.
	 *
	 * @param string      $doctor_uuid   Canonical doctor UUID string.
	 * @param string|null $raw_tab_nonce Optional raw per-tab secret; when null, a fresh 256-bit secret is minted once.
	 * @return CalendarDraftStartResult
	 * @throws CalendarDraftException  When unauthorized, doctor/UUID invalid, or settings uninitialized.
	 * @throws DoctorCalendarException When doctor calendar cannot be loaded.
	 */
	public function start_or_resume_draft( string $doctor_uuid, ?string $raw_tab_nonce = null ): CalendarDraftStartResult {
		$actor_id = $this->require_authorized_admin_id();
		$this->assert_not_in_maintenance_mode();
		$doctor_binary = $this->parse_uuid( $doctor_uuid, 'Invalid doctor UUID.' );

		$minted_tab_nonce = null;
		if ( null === $raw_tab_nonce ) {
			$raw_tab_nonce    = Crypto::generate_token( Crypto::DEFAULT_TOKEN_BYTES );
			$minted_tab_nonce = $raw_tab_nonce;
		}

		$tab_nonce_hash = CalendarDraftRepository::hash_valid_tab_nonce( $raw_tab_nonce );

		return $this->transactions->run(
			function ( DatabaseConnectionInterface $conn ) use (
				$doctor_uuid,
				$doctor_binary,
				$actor_id,
				$tab_nonce_hash,
				$minted_tab_nonce
			): CalendarDraftStartResult {
				$snapshot  = $this->calendar_service->load_calendar_snapshot( $doctor_uuid, true );
				$grid_view = $snapshot['grid'];
				$utc_now   = $this->capture_utc_now( $conn );

				$existing = $this->drafts->lock_by_owner_doctor_tab( $actor_id, $doctor_binary, $tab_nonce_hash );
				if ( null !== $existing && $existing->expires_at() > $utc_now ) {
					return new CalendarDraftStartResult(
						$grid_view,
						$existing,
						true,
						$existing->is_stale_against( $grid_view->revision(), $grid_view->scheduling_revision() ),
						$minted_tab_nonce
					);
				}

				if ( null !== $existing ) {
					$this->drafts->delete_expired_by_owner_doctor_tab( $actor_id, $doctor_binary, $tab_nonce_hash );
				}

				$encoded = CalendarDraftSelection::normalize_and_encode( $snapshot['initial_selection'] );
				$created = $this->drafts->create_draft(
					Uuid::generate_v4_binary(),
					$doctor_binary,
					$actor_id,
					$tab_nonce_hash,
					$grid_view->revision(),
					$grid_view->scheduling_revision(),
					$encoded['json']
				);

				return new CalendarDraftStartResult(
					$grid_view,
					$created,
					false,
					false,
					$minted_tab_nonce
				);
			}
		);
	}

	/**
	 * Loads a single unexpired draft strictly matching draft_id, authenticated manage_options owner, and tab secret.
	 *
	 * Returns 404 for missing, expired, wrong-owner, or wrong-tab requests without leaking other-admin draft existence.
	 *
	 * @param string $draft_uuid    Canonical draft UUID string.
	 * @param string $raw_tab_nonce Raw per-tab secret.
	 * @return CalendarDraftRecord
	 * @throws CalendarDraftException When unauthorized, invalid, missing, or expired.
	 */
	public function load_draft( string $draft_uuid, string $raw_tab_nonce ): CalendarDraftRecord {
		$actor_id       = $this->require_authorized_admin_id();
		$draft_binary   = $this->parse_uuid( $draft_uuid, 'Invalid draft UUID.' );
		$tab_nonce_hash = CalendarDraftRepository::hash_valid_tab_nonce( $raw_tab_nonce );

		$this->assert_not_in_maintenance_mode();
		$this->require_matching_timezone_mirror();

		$draft = $this->drafts->find_unexpired_by_id_for_owner_tab( $draft_binary, $actor_id, $tab_nonce_hash );
		if ( null === $draft ) {
			throw CalendarDraftException::not_found();
		}

		return $draft;
	}

	/**
	 * Updates a private owner+tab draft selection using If-Match draft_revision CAS and refreshes its 7-day UTC expiry.
	 *
	 * @param string                           $draft_uuid               Canonical draft UUID string.
	 * @param string                           $raw_tab_nonce            Raw per-tab secret.
	 * @param array<int, array<string, mixed>> $selection                Canonical selection entries.
	 * @param int|string                       $if_match                 Required If-Match draft_revision (e.g. 1, "1", "\"1\"").
	 * @param int|null                         $base_revision            Optional rebased doctor calendar revision.
	 * @param int|null                         $base_scheduling_revision Optional rebased global scheduling revision.
	 * @return CalendarDraftRecord
	 * @throws CalendarDraftException When unauthorized, invalid, missing/expired, or 409 draft_conflict occurs.
	 */
	public function update_draft(
		string $draft_uuid,
		string $raw_tab_nonce,
		array $selection,
		$if_match,
		?int $base_revision = null,
		?int $base_scheduling_revision = null
	): CalendarDraftRecord {
		$actor_id                = $this->require_authorized_admin_id();
		$draft_binary            = $this->parse_uuid( $draft_uuid, 'Invalid draft UUID.' );
		$tab_nonce_hash          = CalendarDraftRepository::hash_valid_tab_nonce( $raw_tab_nonce );
		$expected_draft_revision = self::parse_if_match_revision( $if_match );
		$encoded                 = CalendarDraftSelection::normalize_and_encode( $selection );

		if ( null !== $base_revision && $base_revision < 1 ) {
			throw CalendarDraftException::invalid_input( 'Base calendar revision must be at least 1.' );
		}

		if ( null !== $base_scheduling_revision && $base_scheduling_revision < 1 ) {
			throw CalendarDraftException::invalid_input( 'Base scheduling revision must be at least 1.' );
		}

		$this->assert_not_in_maintenance_mode();
		$this->require_matching_timezone_mirror();

		return $this->transactions->run(
			function () use (
				$draft_binary,
				$actor_id,
				$tab_nonce_hash,
				$expected_draft_revision,
				$encoded,
				$base_revision,
				$base_scheduling_revision
			): CalendarDraftRecord {
				$locked = $this->drafts->lock_unexpired_by_id_for_owner_tab( $draft_binary, $actor_id, $tab_nonce_hash );
				if ( null === $locked ) {
					throw CalendarDraftException::not_found();
				}

				if ( $locked->draft_revision() !== $expected_draft_revision ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Integer conflict revision only.
					throw CalendarDraftException::draft_conflict( $locked->draft_revision() );
				}

				$next_base_rev   = $base_revision ?? $locked->base_revision();
				$next_base_sched = $base_scheduling_revision ?? $locked->base_scheduling_revision();

				$updated = $this->drafts->update_with_cas(
					$draft_binary,
					$actor_id,
					$tab_nonce_hash,
					$expected_draft_revision,
					$encoded['json'],
					$next_base_rev,
					$next_base_sched
				);

				if ( ! $updated ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Integer conflict revision only.
					throw CalendarDraftException::draft_conflict( $locked->draft_revision() );
				}

				$reloaded = $this->drafts->find_unexpired_by_id_for_owner_tab( $draft_binary, $actor_id, $tab_nonce_hash );
				if ( null === $reloaded ) {
					throw CalendarDraftException::not_found();
				}

				return $reloaded;
			}
		);
	}

	/**
	 * Rebases a stale private draft onto new calendar/global base revisions with reapplied selections using If-Match CAS.
	 *
	 * @param string                           $draft_uuid               Canonical draft UUID string.
	 * @param string                           $raw_tab_nonce            Raw per-tab secret.
	 * @param array<int, array<string, mixed>> $selection                Reapplied selection entries.
	 * @param int|string                       $if_match                 Required If-Match draft_revision.
	 * @param int                              $new_base_revision        Reloaded doctor calendar revision (>= 1).
	 * @param int                              $new_base_scheduling_rev  Reloaded global scheduling revision (>= 1).
	 * @return CalendarDraftRecord
	 * @throws CalendarDraftException When unauthorized, invalid, missing/expired, or 409 draft_conflict occurs.
	 */
	public function rebase_draft(
		string $draft_uuid,
		string $raw_tab_nonce,
		array $selection,
		$if_match,
		int $new_base_revision,
		int $new_base_scheduling_rev
	): CalendarDraftRecord {
		return $this->update_draft(
			$draft_uuid,
			$raw_tab_nonce,
			$selection,
			$if_match,
			$new_base_revision,
			$new_base_scheduling_rev
		);
	}

	/**
	 * Discards only the caller's matching owner+tab draft without mutating any saved slots or revisions (TEST D2).
	 *
	 * @param string $draft_uuid    Canonical draft UUID string.
	 * @param string $raw_tab_nonce Raw per-tab secret.
	 * @return void
	 * @throws CalendarDraftException When unauthorized, invalid, or no matching draft exists.
	 */
	public function discard_draft( string $draft_uuid, string $raw_tab_nonce ): void {
		$actor_id       = $this->require_authorized_admin_id();
		$draft_binary   = $this->parse_uuid( $draft_uuid, 'Invalid draft UUID.' );
		$tab_nonce_hash = CalendarDraftRepository::hash_valid_tab_nonce( $raw_tab_nonce );

		$deleted = $this->drafts->delete_for_owner_tab( $draft_binary, $actor_id, $tab_nonce_hash );
		if ( ! $deleted ) {
			throw CalendarDraftException::not_found();
		}
	}

	/**
	 * Saves the draft's selection to the doctor's saved calendar atomically, deleting only this draft on success and preserving it on 409 conflict.
	 *
	 * @param string $draft_uuid    Canonical draft UUID string.
	 * @param string $raw_tab_nonce Raw per-tab secret.
	 * @return DoctorCalendarSaveResult
	 * @throws CalendarDraftException  When draft is missing, expired, or unauthorized.
	 * @throws DoctorCalendarException When saved calendar CAS fails (409) or validation fails.
	 */
	public function save_draft( string $draft_uuid, string $raw_tab_nonce ): DoctorCalendarSaveResult {
		return $this->calendar_service->save_calendar_from_draft( $draft_uuid, $raw_tab_nonce );
	}

	/**
	 * Runs bounded idempotent cleanup for expired drafts (expires_at <= UTC_TIMESTAMP(6)) without touching slots (TEST D5).
	 *
	 * @param int $batch_limit Bounded batch size (>= 1).
	 * @return int Number of deleted expired drafts.
	 * @throws CalendarDraftException When batch_limit < 1.
	 */
	public function cleanup_expired_drafts( int $batch_limit = 100 ): int {
		return $this->drafts->delete_expired_batch( $batch_limit );
	}

	/**
	 * Parses an If-Match header or integer draft revision into a positive integer.
	 *
	 * Accepts positive ints, digit strings ("1"), strong ETags ("\"1\""), and weak ETags ("W/\"1\"").
	 *
	 * @param mixed $if_match Raw If-Match value.
	 * @return int Positive draft_revision.
	 * @throws CalendarDraftException When missing or malformed.
	 */
	public static function parse_if_match_revision( $if_match ): int {
		if ( is_int( $if_match ) ) {
			if ( $if_match < 1 ) {
				throw CalendarDraftException::invalid_if_match();
			}

			return $if_match;
		}

		if ( ! is_string( $if_match ) ) {
			throw CalendarDraftException::invalid_if_match();
		}

		$trimmed = trim( $if_match );
		if ( 1 !== preg_match( '/\A(?:(?:[Ww]\/)?"([1-9][0-9]*)"|([1-9][0-9]*))\z/', $trimmed, $matches ) ) {
			throw CalendarDraftException::invalid_if_match();
		}

		$digits   = '' !== ( $matches[1] ?? '' ) ? $matches[1] : $matches[2];
		$revision = (int) $digits;
		if ( $revision < 1 ) {
			throw CalendarDraftException::invalid_if_match();
		}

		return $revision;
	}

	/**
	 * Enforces manage_options capability and resolves a positive acting WordPress user ID.
	 *
	 * @return int
	 * @throws CalendarDraftException When unauthenticated or lacking manage_options.
	 */
	private function require_authorized_admin_id(): int {
		if ( ! $this->capability_guard->can_manage() ) {
			throw CalendarDraftException::forbidden();
		}

		$user_id = $this->resolve_actor_user_id();
		if ( null === $user_id || $user_id < 1 || ! $this->capability_guard->can_manage( $user_id ) ) {
			throw CalendarDraftException::forbidden();
		}

		return $user_id;
	}

	/**
	 * Ensures scheduling maintenance mode is not active before mutating drafts.
	 *
	 * @return void
	 * @throws CalendarDraftException When maintenance mode is active.
	 */
	private function assert_not_in_maintenance_mode(): void {
		if ( $this->timezone_authority->is_maintenance_mode() ) {
			throw CalendarDraftException::maintenance_mode();
		}
	}

	/**
	 * Ensures global scheduling settings are initialized and WordPress timezone matches mirror.
	 *
	 * @return void
	 * @throws CalendarDraftException When global scheduling is uninitialized.
	 */
	private function require_matching_timezone_mirror(): void {
		$settings = $this->settings->get();
		if ( null === $settings ) {
			throw CalendarDraftException::scheduling_uninitialized();
		}

		$this->timezone_authority->require_matching_mirror( $settings->site_timezone() );
	}

	/**
	 * Resolves acting WordPress user ID.
	 *
	 * @return int|null
	 */
	private function resolve_actor_user_id(): ?int {
		if ( is_callable( $this->current_user_id_provider ) ) {
			$user_id = (int) call_user_func( $this->current_user_id_provider );

			return $user_id > 0 ? $user_id : null;
		}

		if ( function_exists( 'get_current_user_id' ) ) {
			$user_id = (int) get_current_user_id();

			return $user_id > 0 ? $user_id : null;
		}

		return null;
	}

	/**
	 * Parses a canonical UUID string into 16-byte binary.
	 *
	 * @param string $uuid    Canonical UUID string.
	 * @param string $message Error message on failure.
	 * @return string 16-byte binary UUID.
	 * @throws CalendarDraftException When UUID is malformed.
	 */
	private function parse_uuid( string $uuid, string $message ): string {
		try {
			return Uuid::to_binary( trim( $uuid ) );
		} catch ( InvalidArgumentException $exception ) {
			unset( $exception );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed caller error literal.
			throw CalendarDraftException::invalid_input( $message );
		}
	}

	/**
	 * Captures authoritative UTC instant once per operation from provider or database clock.
	 *
	 * @param DatabaseConnectionInterface $connection Active connection.
	 * @return DateTimeImmutable
	 * @throws CalendarDraftException When database UTC clock cannot be read.
	 */
	private function capture_utc_now( DatabaseConnectionInterface $connection ): DateTimeImmutable {
		if ( is_callable( $this->utc_now_provider ) ) {
			$provided = call_user_func( $this->utc_now_provider );
			if ( ! $provided instanceof DateTimeImmutable ) {
				throw CalendarDraftException::invalid_input( 'Custom UTC clock provider must return a DateTimeImmutable.' );
			}

			return $provided;
		}

		$raw = $connection->get_var( 'SELECT UTC_TIMESTAMP(6)' );
		if ( null === $raw || '' === trim( $raw ) ) {
			throw CalendarDraftException::invalid_input( 'Unable to read authoritative database UTC_TIMESTAMP(6).' );
		}

		return InstantCodec::parse_db_utc( trim( $raw ) );
	}
}
