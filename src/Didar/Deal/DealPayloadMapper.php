<?php
/**
 * Ephemeral Didar Deal payload mapper with fixed-map readiness validation and single-instant Jalali formatting (IMP-030).
 *
 * @package MahanClinic\Booking\Didar\Deal
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Didar\Deal;

use MahanClinic\Booking\Booking\Catalog\DoctorRecord;
use MahanClinic\Booking\Booking\Catalog\ServiceRecord;
use MahanClinic\Booking\Booking\Slots\BookingCommitLease;
use MahanClinic\Booking\Didar\Adapter\CreateDealRequest;
use MahanClinic\Booking\Didar\Adapter\DidarAdapterException;
use MahanClinic\Booking\Didar\FieldMap\AdminFieldMapReviewItem;
use MahanClinic\Booking\Didar\FieldMap\ApprovedFixedFieldRegistry;
use MahanClinic\Booking\Didar\FieldMap\DidarExtraFieldMappingChecker;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapException;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRecord;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapRepository;
use MahanClinic\Booking\Didar\FieldMap\DidarFieldMapService;
use MahanClinic\Booking\Didar\FieldMap\IntegrationReadinessEvaluator;
use MahanClinic\Booking\Didar\Settings\DidarSettingsService;
use MahanClinic\Booking\Support\Time\JalaliCalendar;
use MahanClinic\Booking\Support\Time\LocalDateTimeProjector;
use MahanClinic\Booking\Support\Time\TimezoneAuthority;

/**
 * Validates fixed-map readiness and maps ephemeral booking details + local commit slot into CreateDealRequest without persistence.
 */
final class DealPayloadMapper {

	/**
	 * Integration readiness evaluator gating missing/incompatible fixed maps.
	 *
	 * @var IntegrationReadinessEvaluator
	 */
	private IntegrationReadinessEvaluator $readiness;

	/**
	 * Restricted Didar settings domain service supplying owner/pipeline/stage IDs.
	 *
	 * @var DidarSettingsService
	 */
	private DidarSettingsService $settings;

	/**
	 * Authoritative WordPress IANA timezone guard.
	 *
	 * @var TimezoneAuthority
	 */
	private TimezoneAuthority $timezone_authority;

	/**
	 * Optional field-map repository for post-Release-1 approved extra resolution.
	 *
	 * @var DidarFieldMapRepository|null
	 */
	private ?DidarFieldMapRepository $field_maps;

	/**
	 * Authoritative developer-approved field-map registry.
	 *
	 * @var ApprovedFixedFieldRegistry
	 */
	private ApprovedFixedFieldRegistry $registry;

	/**
	 * Constructor.
	 *
	 * @param IntegrationReadinessEvaluator   $readiness          Local integration readiness evaluator.
	 * @param DidarSettingsService            $settings           Didar settings domain service.
	 * @param TimezoneAuthority               $timezone_authority WordPress site timezone authority.
	 * @param DidarFieldMapRepository|null    $field_maps         Optional field-map repository for extra field mapping.
	 * @param ApprovedFixedFieldRegistry|null $registry           Optional approved registry override.
	 */
	public function __construct(
		IntegrationReadinessEvaluator $readiness,
		DidarSettingsService $settings,
		TimezoneAuthority $timezone_authority,
		?DidarFieldMapRepository $field_maps = null,
		?ApprovedFixedFieldRegistry $registry = null
	) {
		$this->readiness          = $readiness;
		$this->settings           = $settings;
		$this->timezone_authority = $timezone_authority;
		$this->field_maps         = $field_maps;
		$this->registry           = $registry ?? new ApprovedFixedFieldRegistry();
	}

	/**
	 * Maps a resolved Person ID, active commit lease, catalog records, and ephemeral customer input to CreateDealRequest.
	 *
	 * Derives Jalali Persian-numeral date, time, and Deal title from the exact same slot starts_at_utc instant in site timezone.
	 * Omits terms, CAPTCHA, description, SourceId, and DealItems, and persists zero customer data.
	 *
	 * @param string             $person_id Non-empty resolved/created Didar Person ID.
	 * @param BookingCommitLease $lease     Committed local slot lease.
	 * @param ServiceRecord      $service   Selected service record matching lease.
	 * @param DoctorRecord       $doctor    Selected doctor record matching lease.
	 * @param DealBookingInput   $input     Ephemeral validated customer input.
	 * @return CreateDealRequest
	 * @throws DidarFieldMapException When readiness/mappings/eligibility/extras fail.
	 * @throws DidarAdapterException When Person ID or resulting Deal payload violates adapter invariants.
	 */
	public function map_to_create_deal_request(
		string $person_id,
		BookingCommitLease $lease,
		ServiceRecord $service,
		DoctorRecord $doctor,
		DealBookingInput $input
	): CreateDealRequest {
		$trimmed_person_id = trim( $person_id );
		if ( '' === $trimmed_person_id || 1 === preg_match( '/[\x00-\x1F\x7F]/', $trimmed_person_id ) ) {
			throw DidarAdapterException::invalid_id( 'person_id' );
		}

		// Gate 1: Verify settings completeness and all 11 fixed Release 1 Deal mappings before building payload.
		$fixed_records = $this->readiness->resolve_ready_fixed_maps_for_server();
		$credentials   = $this->settings->get_runtime_credentials_for_server();

		// Gate 2: Verify catalog identity and eligibility match the committed slot lease.
		if ( $lease->service_id() !== $service->service_id() ) {
			throw new DidarFieldMapException( 'Selected service does not match committed booking lease.' );
		}

		if ( $lease->doctor_id() !== $doctor->doctor_id() ) {
			throw new DidarFieldMapException( 'Selected doctor does not match committed booking lease.' );
		}

		if ( ! $doctor->is_active() || ! $service->is_active() ) {
			throw new DidarFieldMapException( 'Selected service or doctor is inactive.' );
		}

		if ( ! $service->is_customer_eligible( $input->age(), $input->gender() ) ) {
			throw new DidarFieldMapException( 'Customer age or gender does not meet service eligibility rules.' );
		}

		// Gate 3: Derive one local projection from slot starts_at_utc in validated WordPress IANA timezone (TZ §7).
		$wp_timezone      = $this->timezone_authority->require_matching_mirror( $lease->site_timezone() );
		$local_projection = LocalDateTimeProjector::assert_stored_projection_matches(
			$lease->starts_at_utc(),
			$lease->local_date(),
			$lease->local_start_time(),
			$wp_timezone
		);
		$persian_dt       = JalaliCalendar::format_persian_presentation( $local_projection );

		$jalali_date_persian = $persian_dt['jalali_date_persian'];
		$time_persian        = $persian_dt['time_persian'];
		$service_name_fa     = $service->names()->fa();
		$doctor_name_fa      = $doctor->names()->fa();

		$title = sprintf(
			'رزرو نوبت — %s %s — %s — %s %s',
			$input->first_name(),
			$input->last_name(),
			$service_name_fa,
			$jalali_date_persian,
			$time_persian
		);

		$gender_value = $input->persian_gender_label();
		$gender_def   = $this->registry->find( ApprovedFixedFieldRegistry::KEY_GENDER );
		if ( null === $gender_def || ! in_array( $gender_value, $gender_def->allowed_options(), true ) ) {
			throw new DidarFieldMapException( 'Mapped gender value is incompatible with Didar DropDown options.' );
		}

		$fields = [
			$fixed_records[ ApprovedFixedFieldRegistry::KEY_FIRST_NAME ]->didar_key()       => $input->first_name(),
			$fixed_records[ ApprovedFixedFieldRegistry::KEY_LAST_NAME ]->didar_key()        => $input->last_name(),
			$fixed_records[ ApprovedFixedFieldRegistry::KEY_MOBILE ]->didar_key()           => $input->normalized_mobile_e164(),
			$fixed_records[ ApprovedFixedFieldRegistry::KEY_AGE ]->didar_key()              => $input->latin_age_string(),
			$fixed_records[ ApprovedFixedFieldRegistry::KEY_GENDER ]->didar_key()           => $gender_value,
			$fixed_records[ ApprovedFixedFieldRegistry::KEY_SERVICE_NAME_FA ]->didar_key()  => $service_name_fa,
			$fixed_records[ ApprovedFixedFieldRegistry::KEY_SERVICE_ID ]->didar_key()       => $service->service_id(),
			$fixed_records[ ApprovedFixedFieldRegistry::KEY_DOCTOR_NAME_FA ]->didar_key()   => $doctor_name_fa,
			$fixed_records[ ApprovedFixedFieldRegistry::KEY_DOCTOR_ID ]->didar_key()        => $doctor->doctor_id(),
			$fixed_records[ ApprovedFixedFieldRegistry::KEY_APPOINTMENT_DATE ]->didar_key() => $jalali_date_persian,
			$fixed_records[ ApprovedFixedFieldRegistry::KEY_APPOINTMENT_TIME ]->didar_key() => $time_persian,
		];

		foreach ( $this->map_published_extras( $service, $input->extras() ) as $didar_key => $value ) {
			$fields[ $didar_key ] = $value;
		}

		return new CreateDealRequest(
			$title,
			$trimmed_person_id,
			$fields,
			$credentials['owner_id'],
			$credentials['pipeline_id'],
			$credentials['stage_id']
		);
	}

	/**
	 * Validates and maps published service-specific extras strictly against approved compatible optional TextBox maps.
	 *
	 * @param ServiceRecord         $service         Selected service.
	 * @param array<string, string> $supplied_extras Ephemeral extra inputs keyed by local extra key.
	 * @return array<string, string> Mapped values keyed by Didar field key.
	 * @throws DidarFieldMapException When an unmapped/unpublished extra is supplied or a required published extra is empty.
	 */
	private function map_published_extras( ServiceRecord $service, array $supplied_extras ): array {
		$checker          = null !== $this->field_maps
			? new DidarExtraFieldMappingChecker( $this->field_maps, $this->registry )
			: null;
		$published_extras = $service->published_extras( $checker );
		$published_by_key = [];
		foreach ( $published_extras as $extra ) {
			$published_by_key[ $extra->key() ] = $extra;
		}

		foreach ( array_keys( $supplied_extras ) as $supplied_key ) {
			if ( ! isset( $published_by_key[ $supplied_key ] ) ) {
				throw new DidarFieldMapException( 'Unmapped or unpublished service extra field cannot be sent to Didar.' );
			}
		}

		if ( [] === $published_by_key ) {
			return [];
		}

		if ( null === $this->field_maps ) {
			throw new DidarFieldMapException( 'Didar field-map repository is required to map published service extras.' );
		}

		$all_records = $this->field_maps->list_all();
		$key_counts  = DidarFieldMapService::count_didar_keys( $all_records );
		$mapped      = [];

		foreach ( $published_by_key as $extra_key => $extra_def ) {
			$definition = $this->registry->find( $extra_key );
			$record     = $all_records[ $extra_key ] ?? null;

			if (
				null === $definition
				|| $definition->is_fixed()
				|| ! $record instanceof DidarFieldMapRecord
				|| AdminFieldMapReviewItem::STATUS_COMPATIBLE !== DidarFieldMapService::classify_compatibility( $definition, $record, $key_counts )
			) {
				throw new DidarFieldMapException( 'Published service extra lacks an approved compatible Didar field mapping.' );
			}

			$value = $supplied_extras[ $extra_key ] ?? '';
			if ( $extra_def->is_required() && '' === $value ) {
				throw new DidarFieldMapException( 'Required published service extra value is missing.' );
			}

			if ( '' !== $value ) {
				$mapped[ $record->didar_key() ] = $value;
			}
		}

		return $mapped;
	}
}
