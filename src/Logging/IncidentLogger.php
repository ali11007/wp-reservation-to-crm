<?php
/**
 * Structured, redacted operational incident logger (BR-031 / SEC-005 / SEC-008).
 *
 * @package MahanClinic\Booking\Logging
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Logging;

use DateTimeImmutable;
use DateTimeZone;
use MahanClinic\Booking\Support\Uuid;
use Throwable;

/**
 * Records structured, redacted operational diagnostics and 30-day expirable encrypted failure mobiles.
 */
final class IncidentLogger {

	/**
	 * Incident persistence store (independent of customer/booking tables).
	 *
	 * @var IncidentStoreInterface
	 */
	private IncidentStoreInterface $store;

	/**
	 * Retention & mobile encryption policy.
	 *
	 * @var DataRetentionPolicy
	 */
	private DataRetentionPolicy $retention_policy;

	/**
	 * Clock callable returning current UTC DateTimeImmutable.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * UUID generator callable returning canonical UUID string.
	 *
	 * @var callable
	 */
	private $id_generator;

	/**
	 * Constructor.
	 *
	 * @param IncidentStoreInterface   $store            Redacted incident store.
	 * @param DataRetentionPolicy|null $retention_policy Retention and mobile encryption policy.
	 * @param callable|null            $clock            Optional UTC DateTimeImmutable provider.
	 * @param callable|null            $id_generator     Optional canonical UUID v4 generator.
	 */
	public function __construct(
		IncidentStoreInterface $store,
		?DataRetentionPolicy $retention_policy = null,
		?callable $clock = null,
		?callable $id_generator = null
	) {
		$this->store            = $store;
		$this->retention_policy = $retention_policy ?? new DataRetentionPolicy();
		$this->clock            = $clock ?? static function (): DateTimeImmutable {
			return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		};
		$this->id_generator     = $id_generator ?? static function (): string {
			return Uuid::generate_v4();
		};
	}

	/**
	 * Logs a redacted structured diagnostic incident.
	 *
	 * @param string               $incident_type     Incident category.
	 * @param string               $error_code        Safe machine error code.
	 * @param string               $message           Diagnostic summary (automatically redacted).
	 * @param array<string, mixed> $context           Optional metadata (secrets, queries, PII stripped).
	 * @param string               $severity          One of IncidentEntry::ALLOWED_SEVERITIES.
	 * @param string|null          $normalized_mobile Optional E.164 mobile (only for Person/Deal failure categories).
	 * @param string|null          $site_timezone     Optional validated WordPress IANA timezone string.
	 * @return IncidentEntry Persisted redacted entry.
	 */
	public function log(
		string $incident_type,
		string $error_code,
		string $message,
		array $context = [],
		string $severity = IncidentEntry::SEVERITY_ERROR,
		?string $normalized_mobile = null,
		?string $site_timezone = null
	): IncidentEntry {
		$now_utc  = $this->now_utc();
		$prepared = $this->retention_policy->prepare_incident_record(
			$incident_type,
			$error_code,
			$now_utc,
			$normalized_mobile,
			$context
		);

		$entry = new IncidentEntry(
			(string) ( $this->id_generator )(),
			$prepared['incident_type'],
			$severity,
			$prepared['error_code'],
			$message,
			$now_utc,
			DataRetentionPolicy::compute_incident_expiry_utc( $now_utc ),
			$site_timezone,
			$prepared['encrypted_mobile'],
			$prepared['context']
		);

		$this->store->append( $entry );

		return $entry;
	}

	/**
	 * Logs a captured Throwable safely by discarding raw exception message/trace and storing only class and numeric code.
	 *
	 * @param string               $incident_type     Incident category.
	 * @param string               $error_code        Safe machine error code.
	 * @param Throwable            $exception         Captured exception (message/trace never logged).
	 * @param array<string, mixed> $context           Additional metadata (automatically redacted).
	 * @param string               $severity          One of IncidentEntry::ALLOWED_SEVERITIES.
	 * @param string|null          $normalized_mobile Optional E.164 mobile (only for Person/Deal failure categories).
	 * @param string|null          $site_timezone     Optional validated WordPress IANA timezone string.
	 * @return IncidentEntry Persisted redacted entry.
	 */
	public function log_exception(
		string $incident_type,
		string $error_code,
		Throwable $exception,
		array $context = [],
		string $severity = IncidentEntry::SEVERITY_ERROR,
		?string $normalized_mobile = null,
		?string $site_timezone = null
	): IncidentEntry {
		$safe_context = array_merge(
			$context,
			RedactionPolicy::redact_throwable_for_log( $exception )
		);

		return $this->log(
			$incident_type,
			$error_code,
			'Operation failed with internal exception.',
			$safe_context,
			$severity,
			$normalized_mobile,
			$site_timezone
		);
	}

	/**
	 * Records a Didar Person resolution/creation failure incident with encrypted normalized mobile for 30-day follow-up.
	 *
	 * @param string               $error_code        Safe machine error code.
	 * @param string               $message           Safe summary (redacted).
	 * @param string               $normalized_mobile Normalized E.164 mobile.
	 * @param array<string, mixed> $context           Additional metadata (redacted).
	 * @param string|null          $site_timezone     Optional site IANA timezone.
	 * @return IncidentEntry
	 */
	public function log_person_failure(
		string $error_code,
		string $message,
		string $normalized_mobile,
		array $context = [],
		?string $site_timezone = null
	): IncidentEntry {
		return $this->log(
			DataRetentionPolicy::INCIDENT_PERSON_FAILURE,
			$error_code,
			$message,
			$context,
			IncidentEntry::SEVERITY_ERROR,
			$normalized_mobile,
			$site_timezone
		);
	}

	/**
	 * Records a Didar Deal creation failure incident with encrypted normalized mobile for 30-day follow-up.
	 *
	 * @param string               $error_code        Safe machine error code.
	 * @param string               $message           Safe summary (redacted).
	 * @param string               $normalized_mobile Normalized E.164 mobile.
	 * @param array<string, mixed> $context           Additional metadata (redacted).
	 * @param string|null          $site_timezone     Optional site IANA timezone.
	 * @return IncidentEntry
	 */
	public function log_deal_failure(
		string $error_code,
		string $message,
		string $normalized_mobile,
		array $context = [],
		?string $site_timezone = null
	): IncidentEntry {
		return $this->log(
			DataRetentionPolicy::INCIDENT_DEAL_FAILURE,
			$error_code,
			$message,
			$context,
			IncidentEntry::SEVERITY_ERROR,
			$normalized_mobile,
			$site_timezone
		);
	}

	/**
	 * Returns non-expired incident entries ordered newest-first.
	 *
	 * @param int $limit Maximum entries to return.
	 * @return IncidentEntry[]
	 */
	public function recent_incidents( int $limit = 50 ): array {
		return $this->store->select_recent( $limit, $this->now_utc() );
	}

	/**
	 * Selects expired incident entries (past the 30-day retention boundary) in a bounded batch.
	 *
	 * @param int $batch_limit Maximum entries to select.
	 * @return IncidentEntry[]
	 */
	public function expired_incidents( int $batch_limit = 100 ): array {
		return $this->store->select_expired( $this->now_utc(), $batch_limit );
	}

	/**
	 * Purges up to batch_limit expired incident entries and returns the count removed.
	 *
	 * @param int $batch_limit Maximum entries to purge.
	 * @return int
	 */
	public function purge_expired_incidents( int $batch_limit = 100 ): int {
		return $this->store->purge_expired( $this->now_utc(), $batch_limit );
	}

	/**
	 * Counts non-expired incident entries.
	 *
	 * @return int
	 */
	public function count_active_incidents(): int {
		return $this->store->count_active( $this->now_utc() );
	}

	/**
	 * Resolves the current UTC DateTimeImmutable from the injected clock.
	 *
	 * @return DateTimeImmutable
	 */
	private function now_utc(): DateTimeImmutable {
		$instant = ( $this->clock )();

		if ( $instant instanceof DateTimeImmutable ) {
			return $instant->setTimezone( new DateTimeZone( 'UTC' ) );
		}

		return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}
}
