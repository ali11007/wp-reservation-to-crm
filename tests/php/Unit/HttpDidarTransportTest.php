<?php
/**
 * Controlled HTTP fake/mock unit tests for Didar HTTP transport, 15s timeout, redaction, and safe normalization (IMP-028).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use MahanClinic\Booking\Didar\Adapter\CreateDealRequest;
use MahanClinic\Booking\Didar\Adapter\CreateDealResult;
use MahanClinic\Booking\Didar\Adapter\CreatePersonRequest;
use MahanClinic\Booking\Didar\Adapter\CreatePersonResult;
use MahanClinic\Booking\Didar\Adapter\DidarOutcomeReason;
use MahanClinic\Booking\Didar\Adapter\FindPersonRequest;
use MahanClinic\Booking\Didar\Adapter\FindPersonResult;
use MahanClinic\Booking\Didar\Http\DidarHttpClientInterface;
use MahanClinic\Booking\Didar\Http\DidarHttpResponse;
use MahanClinic\Booking\Didar\Http\DidarResponseParser;
use MahanClinic\Booking\Didar\Http\DidarTransportException;
use MahanClinic\Booking\Didar\Http\HttpDidarAdapter;
use MahanClinic\Booking\Didar\Http\WpDidarHttpClient;
use MahanClinic\Booking\Didar\Settings\DidarSecretCipher;
use MahanClinic\Booking\Didar\Settings\DidarSettingsRepository;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Http\CapabilityGuard;
use MahanClinic\Booking\Logging\DataRetentionPolicy;
use MahanClinic\Booking\Logging\IncidentLogger;
use MahanClinic\Booking\Logging\InMemoryIncidentStore;
use MahanClinic\Booking\Support\Database\QueryableDatabaseConnectionInterface;
use MahanClinic\Booking\Support\Database\TransactionRunner;
use MahanClinic\Booking\Support\NonSecretConfig;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies IMP-028 without issuing real CRM requests: HTTPS contracts, 15s timeout, 401/malformed/timeout mapping, no replay, and redaction.
 */
final class HttpDidarTransportTest extends TestCase {

	/**
	 * Deterministic test master key for encrypted Didar settings.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-028-http-transport';

	/**
	 * Synthetic API key that must never appear in logs, exceptions, or adapter results.
	 *
	 * @var string
	 */
	private const SYNTHETIC_API_KEY = 'synthetic-didar-secret-key-987654321';

	/**
	 * Verifies documented HTTPS JSON requests, 15-second configurable timeout, and successful Person/Deal parsing.
	 */
	public function test_https_json_requests_configurable_timeout_and_happy_path_parsing(): void {
		$settings = $this->create_configured_settings_service( true );
		$store    = new InMemoryIncidentStore();
		$logger   = new IncidentLogger( $store, new DataRetentionPolicy( self::TEST_MASTER_KEY ) );

		$http_fake = new class() implements DidarHttpClientInterface {
			/**
			 * Queued responses.
			 *
			 * @var DidarHttpResponse[]
			 */
			public array $responses = [];

			/**
			 * Captured calls.
			 *
			 * @var array<int, array{url:string,body:string,timeout:int}>
			 */
			public array $calls = [];

			/**
			 * Records request and returns next queued response.
			 *
			 * @param string $url             Target HTTPS URL.
			 * @param string $json_body       JSON payload.
			 * @param int    $timeout_seconds Timeout seconds.
			 * @return DidarHttpResponse
			 */
			public function post_json( string $url, string $json_body, int $timeout_seconds ): DidarHttpResponse {
				$this->calls[] = [
					'url'     => $url,
					'body'    => $json_body,
					'timeout' => $timeout_seconds,
				];

				return array_shift( $this->responses );
			}
		};

		$http_fake->responses = [
			DidarHttpResponse::http( 200, '{"Response":[]}' ),
			DidarHttpResponse::http( 200, '{"Response":{"Id":"person-uuid-100","OwnerId":"owner-uuid-1"}}' ),
			DidarHttpResponse::http( 200, '{"Response":{"Id":"deal-uuid-200","PersonId":"person-uuid-100"}}' ),
		];

		// Default 15-second timeout.
		$default_config = new NonSecretConfig( static fn ( string $opt, $fallback ) => $fallback );
		$adapter        = new HttpDidarAdapter( $settings, $http_fake, $default_config, $logger );

		$find_res = $adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120001234' ) );
		$this->assertTrue( $find_res->is_none() );

		$person_res = $adapter->create_person( new CreatePersonRequest( 'سارا', 'محمدی', '+989120001234' ) );
		$this->assertTrue( $person_res->is_created() );
		$this->assertSame( 'person-uuid-100', $person_res->person_id() );

		// Custom configured timeout (e.g. 25 seconds) with empty Fields verifying JSON object {} encoding.
		$custom_config  = new NonSecretConfig(
			static fn ( string $opt, $fallback ) => NonSecretConfig::OPTION_DIDAR_TIMEOUT_SECONDS === $opt ? 25 : $fallback
		);
		$custom_adapter = new HttpDidarAdapter( $settings, $http_fake, $custom_config, $logger );
		$deal_res       = $custom_adapter->create_deal(
			new CreateDealRequest(
				'رزرو نوبت — سارا محمدی — ویزیت — ۱۴۰۵/۰۹/۱۲ ۱۴:۳۰',
				'person-uuid-100',
				[]
			)
		);
		$this->assertTrue( $deal_res->is_created() );
		$this->assertSame( 'deal-uuid-200', $deal_res->deal_id() );

		$this->assertCount( 3, $http_fake->calls );
		$this->assertSame( 15, $http_fake->calls[0]['timeout'] );
		$this->assertSame( 15, $http_fake->calls[1]['timeout'] );
		$this->assertSame( 25, $http_fake->calls[2]['timeout'] );

		$this->assertSame( 'https://app.didar.me/api/contact/getbyphonenumber?apikey=' . self::SYNTHETIC_API_KEY, $http_fake->calls[0]['url'] );
		$this->assertSame( 'https://app.didar.me/api/contact/save?apikey=' . self::SYNTHETIC_API_KEY, $http_fake->calls[1]['url'] );
		$this->assertSame( 'https://app.didar.me/api/deal/save_v2?apikey=' . self::SYNTHETIC_API_KEY, $http_fake->calls[2]['url'] );

		$this->assertSame( '{"MobilePhone":"+989120001234"}', $http_fake->calls[0]['body'] );
		$this->assertStringContainsString( '"Type":"Person"', $http_fake->calls[1]['body'] );
		$this->assertStringContainsString( '"OwnerId":"owner-uuid-1"', $http_fake->calls[1]['body'] );
		$this->assertStringContainsString( '"Fields":{}', $http_fake->calls[2]['body'] );
		$this->assertStringNotContainsString( 'SourceId', $http_fake->calls[2]['body'] );
		$this->assertStringNotContainsString( 'Description', $http_fake->calls[2]['body'] );
		$this->assertStringNotContainsString( 'DealItems', $http_fake->calls[2]['body'] );

		// No incident logs written on clean success.
		$this->assertSame( 0, $logger->count_active_incidents() );
	}

	/**
	 * Verifies timeout, 401, malformed JSON, missing Response/Id, and non-2xx normalize safely with zero replay and redacted logs.
	 */
	public function test_timeout_401_malformed_json_and_missing_id_map_safely_without_replay_or_secret_leaks(): void {
		$settings = $this->create_configured_settings_service( true );
		$config   = new NonSecretConfig( static fn ( string $opt, $fallback ) => $fallback );

		$scenarios = [
			'timeout_transport'   => [
				'response'        => DidarHttpResponse::timeout(),
				'expected_find'   => FindPersonResult::STATUS_UNKNOWN,
				'expected_person' => CreatePersonResult::STATUS_UNKNOWN,
				'expected_deal'   => CreateDealResult::STATUS_UNKNOWN,
				'expected_reason' => DidarOutcomeReason::TIMEOUT,
			],
			'http_401'            => [
				'response'        => DidarHttpResponse::http( 401, '{"Error":"Invalid apikey ' . self::SYNTHETIC_API_KEY . '"}' ),
				'expected_find'   => FindPersonResult::STATUS_FAILURE,
				'expected_person' => CreatePersonResult::STATUS_FAILURE,
				'expected_deal'   => CreateDealResult::STATUS_FAILURE,
				'expected_reason' => DidarOutcomeReason::AUTH_FAILED,
			],
			'malformed_json'      => [
				'response'        => DidarHttpResponse::http( 200, '{"Response": [broken json' ),
				'expected_find'   => FindPersonResult::STATUS_FAILURE,
				'expected_person' => CreatePersonResult::STATUS_FAILURE,
				'expected_deal'   => CreateDealResult::STATUS_FAILURE,
				'expected_reason' => DidarOutcomeReason::MALFORMED_RESPONSE,
			],
			'missing_response'    => [
				'response'        => DidarHttpResponse::http( 200, '{"Message":"unexpected body"}' ),
				'expected_find'   => FindPersonResult::STATUS_FAILURE,
				'expected_person' => CreatePersonResult::STATUS_FAILURE,
				'expected_deal'   => CreateDealResult::STATUS_FAILURE,
				'expected_reason' => DidarOutcomeReason::MALFORMED_RESPONSE,
			],
			'missing_id'          => [
				'response'        => DidarHttpResponse::http( 200, '{"Response":{"Id":"   "}}' ),
				'expected_find'   => FindPersonResult::STATUS_FAILURE, // List expected on find, so malformed.
				'expected_person' => CreatePersonResult::STATUS_FAILURE,
				'expected_deal'   => CreateDealResult::STATUS_FAILURE,
				'expected_reason' => DidarOutcomeReason::MISSING_ID,
			],
			'http_502'            => [
				'response'        => DidarHttpResponse::http( 502, 'Bad Gateway' ),
				'expected_find'   => FindPersonResult::STATUS_FAILURE,
				'expected_person' => CreatePersonResult::STATUS_FAILURE,
				'expected_deal'   => CreateDealResult::STATUS_FAILURE,
				'expected_reason' => DidarOutcomeReason::HTTP_ERROR,
			],
			'http_504_timeout'    => [
				'response'        => DidarHttpResponse::http( 504, 'Gateway Timeout' ),
				'expected_find'   => FindPersonResult::STATUS_UNKNOWN,
				'expected_person' => CreatePersonResult::STATUS_UNKNOWN,
				'expected_deal'   => CreateDealResult::STATUS_UNKNOWN,
				'expected_reason' => DidarOutcomeReason::TIMEOUT,
			],
			'transport_ambiguous' => [
				'response'        => DidarHttpResponse::transport_error(),
				'expected_find'   => FindPersonResult::STATUS_UNKNOWN,
				'expected_person' => CreatePersonResult::STATUS_UNKNOWN,
				'expected_deal'   => CreateDealResult::STATUS_UNKNOWN,
				'expected_reason' => DidarOutcomeReason::TRANSPORT_AMBIGUOUS,
			],
		];

		foreach ( $scenarios as $name => $case ) {
			$store     = new InMemoryIncidentStore();
			$logger    = new IncidentLogger( $store, new DataRetentionPolicy( self::TEST_MASTER_KEY ) );
			$http_fake = $this->create_single_response_http_fake( $case['response'] );
			$adapter   = new HttpDidarAdapter( $settings, $http_fake, $config, $logger );

			$find_res = $adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120001234' ) );
			$this->assertSame( $case['expected_find'], $find_res->status(), $name );
			$this->assertTrue( $find_res->should_stop_and_release(), $name );
			$this->assertSame( 1, $http_fake->call_count, 'No automatic replay permitted for findPerson: ' . $name );

			$person_res = $adapter->create_person( new CreatePersonRequest( 'Ali', 'Rezaei', '+989120001234' ) );
			$this->assertSame( $case['expected_person'], $person_res->status(), $name );
			$this->assertTrue( $person_res->should_stop_and_release(), $name );
			$this->assertSame( 2, $http_fake->call_count, 'No automatic replay permitted for createPerson: ' . $name );

			$deal_res = $adapter->create_deal( new CreateDealRequest( 'Title', 'person-1', [] ) );
			$this->assertSame( $case['expected_deal'], $deal_res->status(), $name );
			$this->assertTrue( $deal_res->should_release_commit_lease(), $name );
			$this->assertSame( 3, $http_fake->call_count, 'No automatic replay permitted for createDeal: ' . $name );

			if ( 'missing_id' !== $name ) {
				$this->assertSame( $case['expected_reason'], $find_res->reason(), $name );
			}
			$this->assertSame( $case['expected_reason'], $person_res->reason(), $name );
			$this->assertSame( $case['expected_reason'], $deal_res->reason(), $name );

			// Verify every incident log entry scrubbed API key, query string, and raw response bodies.
			$entries = $logger->recent_incidents( 10 );
			$this->assertCount( 3, $entries, $name );
			foreach ( $entries as $entry ) {
				$json = $entry->to_json();
				$this->assertStringNotContainsString( self::SYNTHETIC_API_KEY, $json, $name );
				$this->assertStringNotContainsString( 'apikey=', $json, $name );
				$this->assertStringNotContainsString( 'Invalid apikey', $json, $name );
				$this->assertStringNotContainsString( '[broken json', $json, $name );
				$this->assertStringNotContainsString( 'unexpected body', $json, $name );
				$this->assertStringContainsString( '[REDACTED_QUERY]', $json, $name );
			}
		}

		// Verify FindPerson parser handles single empty-Id item and multiple-item arrays properly.
		$find_empty_id = DidarResponseParser::parse_find_person(
			DidarHttpResponse::http( 200, '{"Response":[{"Id":""}]}' )
		);
		$this->assertTrue( $find_empty_id->is_failure() );
		$this->assertSame( DidarOutcomeReason::MISSING_ID, $find_empty_id->reason() );

		$find_multiple = DidarResponseParser::parse_find_person(
			DidarHttpResponse::http( 200, '{"Response":[{"Id":"p1"},{"Id":"p2"}]}' )
		);
		$this->assertTrue( $find_multiple->is_multiple() );

		// Verify Deal 400/422 maps to rejected and releases commit lease.
		$deal_rejected = DidarResponseParser::parse_create_deal(
			DidarHttpResponse::http( 422, '{"Error":"Validation failed"}' )
		);
		$this->assertTrue( $deal_rejected->is_rejected() );
		$this->assertTrue( $deal_rejected->should_release_commit_lease() );
	}

	/**
	 * Verifies thrown transport exceptions are caught, mapped safely without replay, and scrubbed of query secrets and PII.
	 */
	public function test_thrown_transport_exceptions_are_redacted_and_never_leak_secrets(): void {
		$settings = $this->create_configured_settings_service( true );
		$config   = new NonSecretConfig( static fn ( string $opt, $fallback ) => $fallback );
		$store    = new InMemoryIncidentStore();
		$logger   = new IncidentLogger( $store, new DataRetentionPolicy( self::TEST_MASTER_KEY ) );

		$throwing_client = new class( self::SYNTHETIC_API_KEY ) implements DidarHttpClientInterface {
			/**
			 * Secret API key embedded in thrown exception message.
			 *
			 * @var string
			 */
			private string $secret;

			/**
			 * Count of attempts.
			 *
			 * @var int
			 */
			public int $calls = 0;

			/**
			 * Constructor.
			 *
			 * @param string $secret Secret API key.
			 */
			public function __construct( string $secret ) {
				$this->secret = $secret;
			}

			/**
			 * Always throws an exception leaking URL, apikey, mobile, and Bearer token.
			 *
			 * @param string $url             Target URL.
			 * @param string $json_body       Body.
			 * @param int    $timeout_seconds Timeout.
			 * @return DidarHttpResponse
			 * @throws RuntimeException Always in this test fake.
			 */
			public function post_json( string $url, string $json_body, int $timeout_seconds ): DidarHttpResponse {
				unset( $url, $json_body, $timeout_seconds );
				++$this->calls;

				if ( $this->calls > 0 ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Intentional raw exception fixture to verify downstream redaction.
					throw new RuntimeException( 'Socket failure calling https://app.didar.me/api/deal/save_v2?apikey=' . $this->secret . ' for +989121234567 with Bearer raw_tok_999', 503 );
				}

				return DidarHttpResponse::transport_error();
			}
		};

		$adapter  = new HttpDidarAdapter( $settings, $throwing_client, $config, $logger );
		$deal_res = $adapter->create_deal( new CreateDealRequest( 'Title', 'person-1', [] ) );

		$this->assertTrue( $deal_res->is_unknown() );
		$this->assertSame( DidarOutcomeReason::TRANSPORT_AMBIGUOUS, $deal_res->reason() );
		$this->assertTrue( $deal_res->should_release_commit_lease() );
		$this->assertSame( 1, $throwing_client->calls );

		$entries = $logger->recent_incidents( 10 );
		$this->assertCount( 1, $entries );
		$entry_json = $entries[0]->to_json();
		$this->assertStringNotContainsString( self::SYNTHETIC_API_KEY, $entry_json );
		$this->assertStringNotContainsString( '+989121234567', $entry_json );
		$this->assertStringNotContainsString( 'raw_tok_999', $entry_json );
		$this->assertStringNotContainsString( 'Socket failure calling', $entry_json );
		$this->assertStringContainsString( '[REDACTED_QUERY]', $entry_json );
		$this->assertSame( RuntimeException::class, $entries[0]->context()['exception_class'] );

		// Also verify DidarTransportException::from_throwable scrubs message, URL, and stringification directly.
		$raw_url = 'https://app.didar.me/api/contact/save?apikey=' . self::SYNTHETIC_API_KEY;
		$raw_ex  = new RuntimeException( 'cURL error 28: Operation timed out after 15000 ms for ' . $raw_url . ' mobile +989129998877' );
		$safe_ex = DidarTransportException::from_throwable( $raw_ex, $raw_url );

		$this->assertTrue( $safe_ex->is_timeout() );
		$this->assertSame( DidarTransportException::CODE_TIMEOUT, $safe_ex->error_code() );
		$this->assertNull( $safe_ex->getPrevious() );
		$this->assertSame( 'https://app.didar.me/api/contact/save?[REDACTED_QUERY]', $safe_ex->redacted_url() );
		$this->assertStringNotContainsString( self::SYNTHETIC_API_KEY, $safe_ex->getMessage() );
		$this->assertStringNotContainsString( '+989129998877', $safe_ex->getMessage() );
		$this->assertStringNotContainsString( self::SYNTHETIC_API_KEY, (string) $safe_ex );
	}

	/**
	 * Verifies WpDidarHttpClient security flags, non-HTTPS refusal, and WP_Error timeout/transport classification.
	 */
	public function test_wp_didar_http_client_enforces_https_no_redirects_and_wp_error_classification(): void {
		$captured_args = null;
		$client_ok     = new WpDidarHttpClient(
			static function ( string $url, array $args ) use ( &$captured_args ): array {
				unset( $url );
				$captured_args = $args;

				return [
					'response' => [ 'code' => 200 ],
					'body'     => '{"Response":[]}',
				];
			}
		);

		$ok_response = $client_ok->post_json(
			'https://app.didar.me/api/contact/getbyphonenumber?apikey=' . self::SYNTHETIC_API_KEY,
			'{"MobilePhone":"+989120001234"}',
			15
		);
		$this->assertTrue( $ok_response->is_2xx() );
		$this->assertSame( 15, $captured_args['timeout'] );
		$this->assertSame( 0, $captured_args['redirection'] );
		$this->assertTrue( $captured_args['sslverify'] );
		$this->assertSame( 'application/json', $captured_args['headers']['Content-Type'] );

		// WP_Error-like timeout object maps to timeout() while discarding raw message.
		$wp_timeout_client = new WpDidarHttpClient(
			static function (): object {
				$secret_key = self::SYNTHETIC_API_KEY;

				return new class( $secret_key ) {
					/**
					 * Secret API key embedded in mock WP_Error message.
					 *
					 * @var string
					 */
					private string $secret_key;

					/**
					 * Constructor.
					 *
					 * @param string $secret_key Secret key.
					 */
					public function __construct( string $secret_key ) {
						$this->secret_key = $secret_key;
					}

					/**
					 * Returns WP error code.
					 *
					 * @return string
					 */
					public function get_error_code(): string {
						return 'http_request_failed';
					}

					/**
					 * Returns WP timeout message containing raw secret URL.
					 *
					 * @return string
					 */
					public function get_error_message(): string {
						return 'cURL error 28: Operation timed out for https://app.didar.me/api/deal/save_v2?apikey=' . $this->secret_key;
					}
				};
			}
		);
		$wp_timeout_res    = $wp_timeout_client->post_json( 'https://app.didar.me/api/deal/save_v2?apikey=' . self::SYNTHETIC_API_KEY, '{}', 15 );
		$this->assertTrue( $wp_timeout_res->is_timeout() );
		$this->assertSame( '', $wp_timeout_res->body() );

		// Non-HTTPS URL throws redacted DidarTransportException without calling invoker.
		$invoked          = false;
		$non_https_client = new WpDidarHttpClient(
			static function () use ( &$invoked ): array {
				$invoked = true;

				return [];
			}
		);

		try {
			$non_https_client->post_json( 'http://app.didar.me/api/contact/save?apikey=' . self::SYNTHETIC_API_KEY, '{}', 15 );
			$this->fail( 'Expected DidarTransportException for non-HTTPS URL.' );
		} catch ( DidarTransportException $exception ) {
			$this->assertFalse( $invoked );
			$this->assertSame( DidarTransportException::CODE_NON_HTTPS_URL, $exception->error_code() );
			$this->assertSame( 'http://app.didar.me/api/contact/save?[REDACTED_QUERY]', $exception->redacted_url() );
			$this->assertStringNotContainsString( self::SYNTHETIC_API_KEY, (string) $exception );
		}
	}

	/**
	 * Verifies disabled Didar settings issue zero HTTP calls and fail safely without leaking secrets.
	 */
	public function test_disabled_settings_issue_zero_http_calls(): void {
		$settings = $this->create_configured_settings_service( false );
		$store    = new InMemoryIncidentStore();
		$logger   = new IncidentLogger( $store, new DataRetentionPolicy( self::TEST_MASTER_KEY ) );

		$http_fake = new class() implements DidarHttpClientInterface {
			/**
			 * Number of calls.
			 *
			 * @var int
			 */
			public int $calls = 0;

			/**
			 * Records unexpected HTTP call.
			 *
			 * @param string $url             Target URL.
			 * @param string $json_body       Body.
			 * @param int    $timeout_seconds Timeout.
			 * @return DidarHttpResponse
			 */
			public function post_json( string $url, string $json_body, int $timeout_seconds ): DidarHttpResponse {
				unset( $url, $json_body, $timeout_seconds );
				++$this->calls;

				return DidarHttpResponse::http( 200, '{}' );
			}
		};

		$adapter = new HttpDidarAdapter( $settings, $http_fake, new NonSecretConfig(), $logger );
		$res     = $adapter->find_person_by_mobile( FindPersonRequest::from_mobile( '+989120001234' ) );

		$this->assertTrue( $res->is_failure() );
		$this->assertSame( DidarOutcomeReason::REQUEST_FAILED, $res->reason() );
		$this->assertSame( 0, $http_fake->calls );
		$this->assertSame( 1, $logger->count_active_incidents() );
	}

	/**
	 * Creates a controlled HTTP fake returning the given response on every call and counting invocations.
	 *
	 * @param DidarHttpResponse $response Fixed response to return.
	 * @return DidarHttpClientInterface
	 */
	private function create_single_response_http_fake( DidarHttpResponse $response ): DidarHttpClientInterface {
		return new class( $response ) implements DidarHttpClientInterface {
			/**
			 * Invocation counter.
			 *
			 * @var int
			 */
			public int $call_count = 0;

			/**
			 * Fixed response.
			 *
			 * @var DidarHttpResponse
			 */
			private DidarHttpResponse $response;

			/**
			 * Constructor.
			 *
			 * @param DidarHttpResponse $response Fixed response.
			 */
			public function __construct( DidarHttpResponse $response ) {
				$this->response = $response;
			}

			/**
			 * Returns fixed response and increments call counter.
			 *
			 * @param string $url             URL.
			 * @param string $json_body       Body.
			 * @param int    $timeout_seconds Timeout.
			 * @return DidarHttpResponse
			 */
			public function post_json( string $url, string $json_body, int $timeout_seconds ): DidarHttpResponse {
				unset( $url, $json_body, $timeout_seconds );
				++$this->call_count;

				return $this->response;
			}
		};
	}

	/**
	 * Builds a DidarSettingsService backed by an in-memory DB fake.
	 *
	 * @param bool $enabled Whether settings are enabled and populated.
	 * @return DidarSettingsService
	 */
	private function create_configured_settings_service( bool $enabled ): DidarSettingsService {
		$conn = new class() implements QueryableDatabaseConnectionInterface {
			/**
			 * Stored singleton settings row.
			 *
			 * @var array<string, mixed>|null
			 */
			public ?array $row = null;

			/**
			 * Executes raw SQL control queries.
			 *
			 * @param string $sql SQL statement.
			 * @return bool
			 */
			public function query( string $sql ): bool {
				unset( $sql );

				return true;
			}

			/**
			 * Returns UTC session timezone scalar.
			 *
			 * @param string $sql SQL statement.
			 * @return string|null
			 */
			public function get_var( string $sql ): ?string {
				if ( false !== stripos( $sql, '@@session.time_zone' ) ) {
					return '+00:00';
				}

				return null;
			}

			/**
			 * Toggles error suppression.
			 *
			 * @param bool $suppress Flag.
			 * @return bool
			 */
			public function suppress_errors( bool $suppress ): bool {
				return $suppress;
			}

			/**
			 * Persists mc_didar_settings row in memory.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return int
			 */
			public function execute( string $sql, array $params = [] ): int {
				if ( false !== strpos( $sql, 'INSERT INTO `wp_mc_didar_settings`' ) ) {
					$this->row = [
						'settings_id'        => (int) $params[0],
						'is_enabled'         => (int) $params[1],
						'base_url'           => (string) $params[2],
						'api_key_ciphertext' => (string) $params[3],
						'key_version'        => (int) $params[4],
						'owner_id'           => (string) $params[5],
						'pipeline_id'        => (string) $params[6],
						'stage_id'           => (string) $params[7],
						'created_at'         => '2026-12-09 05:00:00.000000',
						'updated_at'         => '2026-12-09 05:00:00.000000',
					];

					return 1;
				}

				return 0;
			}

			/**
			 * Queries mc_didar_settings row from memory.
			 *
			 * @param string            $sql    SQL query.
			 * @param array<int, mixed> $params Positional parameters.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_rows( string $sql, array $params = [] ): array {
				unset( $params );
				if ( false !== strpos( $sql, 'FROM `wp_mc_didar_settings`' ) ) {
					return null === $this->row ? [] : [ $this->row ];
				}

				return [];
			}
		};

		$config = new NonSecretConfig( null, null, 'wp_' );
		$repo   = new DidarSettingsRepository( $conn, $config );
		$cipher = new DidarSecretCipher( self::TEST_MASTER_KEY );
		$tx     = new TransactionRunner( $conn );
		$guard  = new CapabilityGuard(
			static fn ( string $cap ): bool => 'manage_options' === $cap,
			static fn (): bool => true
		);

		$service = new DidarSettingsService( $repo, $cipher, $tx, $guard );
		if ( $enabled ) {
			$service->save_settings(
				[
					'is_enabled'  => true,
					'base_url'    => 'https://app.didar.me',
					'api_key'     => self::SYNTHETIC_API_KEY,
					'owner_id'    => 'owner-uuid-1',
					'pipeline_id' => 'pipeline-uuid-1',
					'stage_id'    => 'stage-uuid-1',
				]
			);
		}

		return $service;
	}
}
