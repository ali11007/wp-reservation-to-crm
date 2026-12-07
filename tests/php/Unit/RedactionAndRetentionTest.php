<?php
/**
 * Unit tests for RedactionPolicy, DataRetentionPolicy, and secret-free error paths (IMP-004).
 *
 * @package MahanClinic\Booking\Tests\Unit
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use MahanClinic\Booking\Logging\DataRetentionPolicy;
use MahanClinic\Booking\Logging\RedactionPolicy;
use MahanClinic\Booking\Support\SafeErrorEnvelope;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Verifies log redaction rules, URL query scrubbing, encrypted incident-mobile retention, and 30-day expiry.
 */
final class RedactionAndRetentionTest extends TestCase {

	/**
	 * Deterministic test master key.
	 *
	 * @var string
	 */
	private const TEST_MASTER_KEY = 'test-master-secret-for-imp-004-retention-only';

	/**
	 * Verifies RedactionPolicy strips secrets, URL queries, tokens, Didar IDs, raw errors, and customer PII.
	 */
	public function test_redaction_policy_strips_secrets_queries_raw_responses_and_customer_fields(): void {
		$raw_log = [
			'event'        => 'didar_deal_failure',
			'slot_id'      => '550e8400-e29b-41d4-a716-446655440000',
			'url'          => 'https://user:pass@app.didar.me/api/deal/save_v2?apikey=secret_api_key_123&extra=1#frag',
			'apiKey'       => 'secret_api_key_123',
			'holdToken'    => 'raw-hold-token-value',
			'form_token'   => 'raw-form-token-value',
			'commit_token' => 'raw-commit-token-value',
			'context_hash' => 'abcdef0123456789abcdef0123456789',
			'cookie'       => 'mc_booking_ctx=rawcookie',
			'rawResponse'  => '{"Response":{"Id":"deal-99"}}',
			'raw_error'    => 'HTTP 401 unauthorized',
			'dealId'       => 'deal-99',
			'person_id'    => 'person-42',
			'ownerId'      => 'owner-1',
			'pipeline_id'  => 'pipe-1',
			'stage_id'     => 'stage-1',
			'mapping_id'   => 'Field_8783_0_25',
			'firstName'    => 'Sara',
			'last_name'    => 'Mohammadi',
			'mobile'       => '+989121234567',
			'age'          => 32,
			'gender'       => 'female',
			'extras'       => [ 'notes' => 'private' ],
			'payload'      => [ 'Title' => 'secret' ],
			'captcha'      => '15',
			'summary'      => 'Call to https://app.didar.me/api/contact/getbyphonenumber?apikey=abc123 failed for +989121234567 and 09129876543 with Bearer tok_xyz123',
		];

		$redacted = RedactionPolicy::redact_array( $raw_log );

		$this->assertSame( 'didar_deal_failure', $redacted['event'] );
		$this->assertSame( '550e8400-e29b-41d4-a716-446655440000', $redacted['slot_id'] );
		$this->assertSame( 'https://app.didar.me/api/deal/save_v2?[REDACTED_QUERY]', $redacted['url'] );

		$forbidden_keys = [
			'apiKey',
			'holdToken',
			'form_token',
			'commit_token',
			'context_hash',
			'cookie',
			'rawResponse',
			'raw_error',
			'dealId',
			'person_id',
			'ownerId',
			'pipeline_id',
			'stage_id',
			'mapping_id',
			'firstName',
			'last_name',
			'mobile',
			'age',
			'gender',
			'extras',
			'payload',
			'captcha',
		];

		foreach ( $forbidden_keys as $key ) {
			$this->assertArrayNotHasKey( $key, $redacted, "Forbidden key '{$key}' should be removed." );
		}

		$this->assertStringNotContainsString( 'apikey=abc123', $redacted['summary'] );
		$this->assertStringNotContainsString( '+989121234567', $redacted['summary'] );
		$this->assertStringNotContainsString( '09129876543', $redacted['summary'] );
		$this->assertStringNotContainsString( 'tok_xyz123', $redacted['summary'] );
		$this->assertStringContainsString( RedactionPolicy::REDACTED_QUERY, $redacted['summary'] );
		$this->assertStringContainsString( RedactionPolicy::REDACTED_MOBILE, $redacted['summary'] );
		$this->assertStringContainsString( 'Bearer ' . RedactionPolicy::REDACTED_VALUE, $redacted['summary'] );

		// Throwable log summary discards raw exception messages and stack traces.
		$throwable_summary = RedactionPolicy::redact_throwable_for_log(
			new RuntimeException( 'SELECT * FROM wp_mc_didar_settings WHERE apikey=secret', 502 )
		);
		$this->assertSame(
			[
				'exception_class' => RuntimeException::class,
				'code'            => 502,
			],
			$throwable_summary
		);
	}

	/**
	 * Verifies DataRetentionPolicy permits only encrypted normalized mobile on Person/Deal failures with 30-day expiry.
	 */
	public function test_data_retention_policy_encrypts_only_normalized_mobile_for_person_and_deal_failures(): void {
		$policy   = new DataRetentionPolicy( self::TEST_MASTER_KEY );
		$occurred = new DateTimeImmutable( '2026-12-07T06:00:00.000000Z', new DateTimeZone( 'UTC' ) );

		$record = $policy->prepare_incident_record(
			DataRetentionPolicy::INCIDENT_DEAL_FAILURE,
			'didar_unavailable',
			$occurred,
			'+989121234567',
			[
				'slot_id'    => '550e8400-e29b-41d4-a716-446655440000',
				'first_name' => 'Ali',
				'api_key'    => 'should-never-survive',
				'deal_id'    => 'should-never-survive',
			]
		);

		$this->assertSame( DataRetentionPolicy::INCIDENT_DEAL_FAILURE, $record['incident_type'] );
		$this->assertSame( 'didar_unavailable', $record['error_code'] );
		$this->assertSame( '2026-12-07T06:00:00.000000Z', $record['occurred_at_utc'] );
		$this->assertSame( '2027-01-06T06:00:00.000000Z', $record['expires_at_utc'] );
		$this->assertIsString( $record['encrypted_mobile'] );
		$this->assertStringNotContainsString( '+989121234567', $record['encrypted_mobile'] );
		$this->assertStringNotContainsString( '9121234567', $record['encrypted_mobile'] );

		$this->assertSame(
			[ 'slot_id' => '550e8400-e29b-41d4-a716-446655440000' ],
			$record['context']
		);

		// Encrypted mobile round-trips only for the matching incident type.
		$decrypted = $policy->decrypt_incident_mobile(
			$record['encrypted_mobile'],
			DataRetentionPolicy::INCIDENT_DEAL_FAILURE
		);
		$this->assertSame( '+989121234567', $decrypted );

		// Fresh random IV ensures distinct ciphertexts for identical input.
		$second_cipher = $policy->encrypt_incident_mobile( '+989121234567', DataRetentionPolicy::INCIDENT_DEAL_FAILURE );
		$this->assertNotSame( $record['encrypted_mobile'], $second_cipher );

		// Expiry boundary evaluation.
		$expires_at = DataRetentionPolicy::compute_incident_expiry_utc( $occurred );
		$this->assertFalse(
			DataRetentionPolicy::is_incident_expired(
				$expires_at,
				new DateTimeImmutable( '2027-01-06T05:59:59.999999Z', new DateTimeZone( 'UTC' ) )
			)
		);
		$this->assertTrue(
			DataRetentionPolicy::is_incident_expired(
				$expires_at,
				new DateTimeImmutable( '2027-01-06T06:00:00.000000Z', new DateTimeZone( 'UTC' ) )
			)
		);
	}

	/**
	 * Verifies DataRetentionPolicy rejects mobile retention on non-Person/Deal events, unnormalized numbers, and AAD mismatch.
	 */
	public function test_data_retention_policy_rejects_disallowed_incident_types_and_tampering(): void {
		$policy   = new DataRetentionPolicy( self::TEST_MASTER_KEY );
		$occurred = new DateTimeImmutable( '2026-12-07T06:00:00Z', new DateTimeZone( 'UTC' ) );

		// Non-Person/Deal failure cannot retain mobile.
		try {
			$policy->prepare_incident_record(
				'validation_error',
				'validation_error',
				$occurred,
				'+989121234567'
			);
			$this->fail( 'Expected InvalidArgumentException when retaining mobile for non-Person/Deal failure.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		// Non-E.164 local mobile is rejected.
		try {
			$policy->encrypt_incident_mobile( '09121234567', DataRetentionPolicy::INCIDENT_PERSON_FAILURE );
			$this->fail( 'Expected InvalidArgumentException for unnormalized mobile.' );
		} catch ( InvalidArgumentException $exception ) {
			$this->assertNotEmpty( $exception->getMessage() );
		}

		// Decryption under mismatched incident category fails GCM AAD verification.
		$ciphertext = $policy->encrypt_incident_mobile( '+989121234567', DataRetentionPolicy::INCIDENT_PERSON_FAILURE );
		$this->expectException( InvalidArgumentException::class );
		$policy->decrypt_incident_mobile( $ciphertext, DataRetentionPolicy::INCIDENT_DEAL_FAILURE );
	}

	/**
	 * Verifies SafeErrorEnvelope also strips customer request fields and Bearer tokens from public error paths.
	 */
	public function test_safe_error_envelope_excludes_request_secrets_and_customer_fields(): void {
		$envelope = SafeErrorEnvelope::make(
			'validation_error',
			'Invalid request with Bearer tok_secret123 and ?form_token=ft_abc999',
			400,
			[
				'firstName'        => 'Sara',
				'last_name'        => 'Ahmadi',
				'customer'         => [ 'mobile' => '+989121234567' ],
				'captcha_answer'   => '14',
				'challenge_id'     => 'ch_123',
				'encrypted_mobile' => 'v1:deadbeef',
				'field'            => 'age',
			]
		);

		$this->assertStringNotContainsString( 'tok_secret123', $envelope->message() );
		$this->assertStringNotContainsString( 'ft_abc999', $envelope->message() );
		$this->assertSame( [ 'field' => 'age' ], $envelope->data() );
	}
}
