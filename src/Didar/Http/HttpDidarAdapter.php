<?php
/**
 * Production server-only Didar HTTPS adapter with 15s configurable timeout, query-key redaction, and no automatic replay (IMP-028).
 *
 * @package MahanClinic\Booking\Didar\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Http;

use MahanClinic\Booking\Didar\Adapter\CreateDealRequest;
use MahanClinic\Booking\Didar\Adapter\CreateDealResult;
use MahanClinic\Booking\Didar\Adapter\CreatePersonRequest;
use MahanClinic\Booking\Didar\Adapter\CreatePersonResult;
use MahanClinic\Booking\Didar\Adapter\DidarAdapterException;
use MahanClinic\Booking\Didar\Adapter\DidarAdapterInterface;
use MahanClinic\Booking\Didar\Adapter\DidarOutcomeReason;
use MahanClinic\Booking\Didar\Adapter\FindPersonRequest;
use MahanClinic\Booking\Didar\Adapter\FindPersonResult;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRecord;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Logging\DataRetentionPolicy;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Logging\RedactionPolicy;
use MahanClinic\Booking\Support\NonSecretConfig;
use Throwable;

/**
 * Executes single non-replayed Didar HTTPS JSON calls and maps responses/errors safely without leaking secrets.
 */
final class HttpDidarAdapter implements DidarAdapterInterface {

	/**
	 * Documented Find Person by Mobile endpoint path.
	 *
	 * @var string
	 */
	public const ENDPOINT_FIND_PERSON = '/api/contact/getbyphonenumber';

	/**
	 * Documented Create Person endpoint path.
	 *
	 * @var string
	 */
	public const ENDPOINT_CREATE_PERSON = '/api/contact/save';

	/**
	 * Documented Create Deal endpoint path.
	 *
	 * @var string
	 */
	public const ENDPOINT_CREATE_DEAL = '/api/deal/save_v2';

	/**
	 * Restricted Didar settings domain service supplying decrypted server-only credentials.
	 *
	 * @var DidarSettingsService
	 */
	private DidarSettingsService $settings;

	/**
	 * Server-only HTTP transport client.
	 *
	 * @var DidarHttpClientInterface
	 */
	private DidarHttpClientInterface $http_client;

	/**
	 * Non-secret configuration supplying configurable 15-second timeout.
	 *
	 * @var NonSecretConfig
	 */
	private NonSecretConfig $config;

	/**
	 * Optional redacted operational incident logger.
	 *
	 * @var IncidentLogger|null
	 */
	private ?IncidentLogger $incident_logger;

	/**
	 * Constructor.
	 *
	 * @param DidarSettingsService     $settings        Didar settings service.
	 * @param DidarHttpClientInterface $http_client     Server-only HTTP client.
	 * @param NonSecretConfig|null     $config          Optional non-secret config override.
	 * @param IncidentLogger|null      $incident_logger Optional redacted incident logger.
	 */
	public function __construct(
		DidarSettingsService $settings,
		DidarHttpClientInterface $http_client,
		?NonSecretConfig $config = null,
		?IncidentLogger $incident_logger = null
	) {
		$this->settings        = $settings;
		$this->http_client     = $http_client;
		$this->config          = $config ?? new NonSecretConfig();
		$this->incident_logger = $incident_logger;
	}

	/**
	 * Looks up a Person by mobile phone via POST /api/contact/getbyphonenumber without automatic replay.
	 *
	 * @param FindPersonRequest $request Lookup mobile phone request.
	 * @return FindPersonResult
	 */
	public function find_person_by_mobile( FindPersonRequest $request ): FindPersonResult {
		$credentials = $this->resolve_credentials_safely(
			DataRetentionPolicy::INCIDENT_PERSON_FAILURE,
			'find_person_by_mobile'
		);
		if ( null === $credentials ) {
			return FindPersonResult::failure( DidarOutcomeReason::REQUEST_FAILED );
		}

		$url       = $this->build_endpoint_url( $credentials['base_url'], self::ENDPOINT_FIND_PERSON, $credentials['api_key'] );
		$json_body = $this->encode_json_safely( $request->to_didar_payload(), $url );
		if ( null === $json_body ) {
			$this->log_transport_incident(
				DataRetentionPolicy::INCIDENT_PERSON_FAILURE,
				'didar_request_encode_failed',
				'Didar request payload encoding failed.',
				'find_person_by_mobile',
				$url,
				DidarOutcomeReason::REQUEST_FAILED,
				null
			);

			return FindPersonResult::failure( DidarOutcomeReason::REQUEST_FAILED );
		}

		$dispatch = $this->dispatch_single_post(
			DataRetentionPolicy::INCIDENT_PERSON_FAILURE,
			'find_person_by_mobile',
			$url,
			$json_body
		);
		if ( null === $dispatch['response'] ) {
			return FindPersonResult::unknown( $dispatch['unknown_reason'] );
		}

		$result = DidarResponseParser::parse_find_person( $dispatch['response'] );
		if ( $result->is_failure() || $result->is_unknown() ) {
			$this->log_transport_incident(
				DataRetentionPolicy::INCIDENT_PERSON_FAILURE,
				'didar_' . $result->reason(),
				'Didar Find Person call did not succeed.',
				'find_person_by_mobile',
				$url,
				$result->reason(),
				$dispatch['response']->status_code()
			);
		}

		return $result;
	}

	/**
	 * Creates a Person via POST /api/contact/save without automatic replay.
	 *
	 * @param CreatePersonRequest $request Validated Person payload request.
	 * @return CreatePersonResult
	 */
	public function create_person( CreatePersonRequest $request ): CreatePersonResult {
		$credentials = $this->resolve_credentials_safely(
			DataRetentionPolicy::INCIDENT_PERSON_FAILURE,
			'create_person'
		);
		if ( null === $credentials ) {
			return CreatePersonResult::failure( DidarOutcomeReason::REQUEST_FAILED );
		}

		$url = $this->build_endpoint_url( $credentials['base_url'], self::ENDPOINT_CREATE_PERSON, $credentials['api_key'] );

		try {
			$payload = $request->to_didar_payload( $credentials['owner_id'] );
		} catch ( DidarAdapterException $exception ) {
			unset( $exception );
			$this->log_transport_incident(
				DataRetentionPolicy::INCIDENT_PERSON_FAILURE,
				'didar_invalid_request',
				'Didar Create Person payload validation failed.',
				'create_person',
				$url,
				DidarOutcomeReason::REQUEST_FAILED,
				null
			);

			return CreatePersonResult::failure( DidarOutcomeReason::REQUEST_FAILED );
		}

		$json_body = $this->encode_json_safely( $payload, $url );
		if ( null === $json_body ) {
			$this->log_transport_incident(
				DataRetentionPolicy::INCIDENT_PERSON_FAILURE,
				'didar_request_encode_failed',
				'Didar request payload encoding failed.',
				'create_person',
				$url,
				DidarOutcomeReason::REQUEST_FAILED,
				null
			);

			return CreatePersonResult::failure( DidarOutcomeReason::REQUEST_FAILED );
		}

		$dispatch = $this->dispatch_single_post(
			DataRetentionPolicy::INCIDENT_PERSON_FAILURE,
			'create_person',
			$url,
			$json_body
		);
		if ( null === $dispatch['response'] ) {
			return CreatePersonResult::unknown( $dispatch['unknown_reason'] );
		}

		$result = DidarResponseParser::parse_create_person( $dispatch['response'] );
		if ( $result->should_stop_and_release() ) {
			$this->log_transport_incident(
				DataRetentionPolicy::INCIDENT_PERSON_FAILURE,
				'didar_' . $result->reason(),
				'Didar Create Person call did not succeed.',
				'create_person',
				$url,
				$result->reason(),
				$dispatch['response']->status_code()
			);
		}

		return $result;
	}

	/**
	 * Creates a Deal via POST /api/deal/save_v2 without automatic replay.
	 *
	 * @param CreateDealRequest $request Validated Deal payload request.
	 * @return CreateDealResult
	 */
	public function create_deal( CreateDealRequest $request ): CreateDealResult {
		$credentials = $this->resolve_credentials_safely(
			DataRetentionPolicy::INCIDENT_DEAL_FAILURE,
			'create_deal'
		);
		if ( null === $credentials ) {
			return CreateDealResult::failure( DidarOutcomeReason::REQUEST_FAILED );
		}

		$url = $this->build_endpoint_url( $credentials['base_url'], self::ENDPOINT_CREATE_DEAL, $credentials['api_key'] );

		try {
			$payload = $request->to_didar_payload(
				$credentials['owner_id'],
				$credentials['pipeline_id'],
				$credentials['stage_id']
			);
		} catch ( DidarAdapterException $exception ) {
			unset( $exception );
			$this->log_transport_incident(
				DataRetentionPolicy::INCIDENT_DEAL_FAILURE,
				'didar_invalid_request',
				'Didar Create Deal payload validation failed.',
				'create_deal',
				$url,
				DidarOutcomeReason::REQUEST_FAILED,
				null
			);

			return CreateDealResult::failure( DidarOutcomeReason::REQUEST_FAILED );
		}

		// Ensure Deal.Fields encodes as a JSON object ({}) even when empty.
		$payload['Deal']['Fields'] = (object) $payload['Deal']['Fields'];

		$json_body = $this->encode_json_safely( $payload, $url );
		if ( null === $json_body ) {
			$this->log_transport_incident(
				DataRetentionPolicy::INCIDENT_DEAL_FAILURE,
				'didar_request_encode_failed',
				'Didar request payload encoding failed.',
				'create_deal',
				$url,
				DidarOutcomeReason::REQUEST_FAILED,
				null
			);

			return CreateDealResult::failure( DidarOutcomeReason::REQUEST_FAILED );
		}

		$dispatch = $this->dispatch_single_post(
			DataRetentionPolicy::INCIDENT_DEAL_FAILURE,
			'create_deal',
			$url,
			$json_body
		);
		if ( null === $dispatch['response'] ) {
			return CreateDealResult::unknown( $dispatch['unknown_reason'] );
		}

		$result = DidarResponseParser::parse_create_deal( $dispatch['response'] );
		if ( $result->should_release_commit_lease() ) {
			$this->log_transport_incident(
				DataRetentionPolicy::INCIDENT_DEAL_FAILURE,
				'didar_' . $result->reason(),
				'Didar Create Deal call did not confirm a Deal ID.',
				'create_deal',
				$url,
				$result->reason(),
				$dispatch['response']->status_code()
			);
		}

		return $result;
	}

	/**
	 * Resolves decrypted server-side credentials without issuing HTTP or exposing decryption errors.
	 *
	 * @param string $incident_type Permitted incident category.
	 * @param string $operation     Operation label.
	 * @return array{base_url:string,api_key:string,owner_id:string,pipeline_id:string,stage_id:string}|null
	 */
	private function resolve_credentials_safely( string $incident_type, string $operation ): ?array {
		try {
			$credentials = $this->settings->get_runtime_credentials_for_server();
			$base_url    = DidarSettingsRecord::normalize_and_validate_base_url( $credentials['base_url'] );
			$api_key     = trim( $credentials['api_key'] );

			if ( '' === $base_url || '' === $api_key || 1 === preg_match( '/[\x00-\x1F\x7F]/', $api_key ) ) {
				$this->log_transport_incident(
					$incident_type,
					'didar_settings_unavailable',
					'Didar runtime URL or API key is invalid.',
					$operation,
					'',
					DidarOutcomeReason::REQUEST_FAILED,
					null
				);

				return null;
			}

			$credentials['base_url'] = $base_url;
			$credentials['api_key']  = $api_key;

			return $credentials;
		} catch ( Throwable $exception ) {
			$this->log_exception_incident(
				$incident_type,
				'didar_settings_unavailable',
				$exception,
				[
					'operation' => $operation,
				]
			);

			return null;
		}
	}

	/**
	 * Dispatches a single non-replayed HTTP POST request and catches/redacts any transport Throwable.
	 *
	 * @param string $incident_type Permitted incident category.
	 * @param string $operation     Operation label.
	 * @param string $url           Full HTTPS URL including apikey query parameter.
	 * @param string $json_body     Encoded JSON request body.
	 * @return array{response:?DidarHttpResponse,unknown_reason:string}
	 */
	private function dispatch_single_post(
		string $incident_type,
		string $operation,
		string $url,
		string $json_body
	): array {
		$timeout_seconds = $this->config->didar_timeout_seconds();

		try {
			$response = $this->http_client->post_json( $url, $json_body, $timeout_seconds );

			return [
				'response'       => $response,
				'unknown_reason' => DidarOutcomeReason::TRANSPORT_AMBIGUOUS,
			];
		} catch ( DidarTransportException $exception ) {
			$unknown_reason = $exception->is_timeout()
				? DidarOutcomeReason::TIMEOUT
				: DidarOutcomeReason::TRANSPORT_AMBIGUOUS;

			$this->log_exception_incident(
				$incident_type,
				'didar_' . $unknown_reason,
				$exception,
				[
					'operation'       => $operation,
					'url'             => RedactionPolicy::redact_url( $url ),
					'timeout_seconds' => $timeout_seconds,
				]
			);

			return [
				'response'       => null,
				'unknown_reason' => $unknown_reason,
			];
		} catch ( Throwable $exception ) {
			$is_timeout     = DidarTransportException::looks_like_timeout( $exception->getMessage() );
			$unknown_reason = $is_timeout
				? DidarOutcomeReason::TIMEOUT
				: DidarOutcomeReason::TRANSPORT_AMBIGUOUS;

			$this->log_exception_incident(
				$incident_type,
				'didar_' . $unknown_reason,
				$exception,
				[
					'operation'       => $operation,
					'url'             => RedactionPolicy::redact_url( $url ),
					'timeout_seconds' => $timeout_seconds,
				]
			);

			return [
				'response'       => null,
				'unknown_reason' => $unknown_reason,
			];
		}
	}

	/**
	 * Builds documented Didar HTTPS endpoint URL with URL-encoded apikey query parameter.
	 *
	 * @param string $base_url Normalized HTTPS base URL.
	 * @param string $path     Documented endpoint path.
	 * @param string $api_key  Decrypted API key.
	 * @return string
	 */
	private function build_endpoint_url( string $base_url, string $path, string $api_key ): string {
		return rtrim( $base_url, '/' ) . $path . '?apikey=' . rawurlencode( $api_key );
	}

	/**
	 * Encodes payload to UTF-8 JSON without exposing payload details on failure.
	 *
	 * @param array<mixed> $payload Outbound request structure.
	 * @param string       $url     Endpoint URL (never persisted unredacted).
	 * @return string|null
	 */
	private function encode_json_safely( array $payload, string $url ): ?string {
		unset( $url );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-PHP fallback when WordPress wp_json_encode() is unavailable.
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $payload, JSON_UNESCAPED_UNICODE ) : json_encode( $payload, JSON_UNESCAPED_UNICODE );

		if ( ! is_string( $json ) || '' === $json ) {
			return null;
		}

		return $json;
	}

	/**
	 * Records a redacted operational incident without raw responses, query secrets, or customer PII.
	 *
	 * @param string   $incident_type Permitted incident category.
	 * @param string   $error_code    Safe machine error code.
	 * @param string   $summary       Static safe summary.
	 * @param string   $operation     Operation identifier.
	 * @param string   $endpoint_url  Endpoint URL (query stripped via RedactionPolicy).
	 * @param string   $reason        Allowlisted outcome reason.
	 * @param int|null $http_status   Optional HTTP status code.
	 * @return void
	 */
	private function log_transport_incident(
		string $incident_type,
		string $error_code,
		string $summary,
		string $operation,
		string $endpoint_url,
		string $reason,
		?int $http_status
	): void {
		if ( null === $this->incident_logger ) {
			return;
		}

		$context = [
			'operation' => $operation,
			'url'       => RedactionPolicy::redact_url( $endpoint_url ),
			'reason'    => $reason,
		];

		if ( null !== $http_status ) {
			$context['http_status'] = $http_status;
		}

		try {
			$this->incident_logger->log(
				$incident_type,
				$error_code,
				$summary . ' Endpoint: ' . RedactionPolicy::redact_url( $endpoint_url ),
				$context
			);
		} catch ( Throwable $ignored ) {
			unset( $ignored );
		}
	}

	/**
	 * Records a redacted exception incident discarding raw exception messages and stack traces.
	 *
	 * @param string               $incident_type Permitted incident category.
	 * @param string               $error_code    Safe machine error code.
	 * @param Throwable            $exception     Captured exception (message never logged).
	 * @param array<string, mixed> $context       Additional safe metadata.
	 * @return void
	 */
	private function log_exception_incident(
		string $incident_type,
		string $error_code,
		Throwable $exception,
		array $context
	): void {
		if ( null === $this->incident_logger ) {
			return;
		}

		try {
			$this->incident_logger->log_exception(
				$incident_type,
				$error_code,
				$exception,
				$context
			);
		} catch ( Throwable $ignored ) {
			unset( $ignored );
		}
	}
}
