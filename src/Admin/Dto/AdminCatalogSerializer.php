<?php
/**
 * Secret-free REST JSON serializer for administrator catalog, terms, scheduling, and Didar domain records (IMP-047).
 *
 * @package MahanClinic\Booking\Admin\Dto
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Dto;

use MahanClinic\Booking\Booking\Catalog\BookedTombstoneRecord;
use MahanClinic\Booking\Booking\Catalog\CatalogThumbnailSupport;
use MahanClinic\Booking\Booking\Catalog\DoctorRecord;
use MahanClinic\Booking\Booking\Catalog\ExtraFieldMappingCheckerInterface;
use MahanClinic\Booking\Booking\Catalog\ServiceExtraField;
use MahanClinic\Booking\Booking\Catalog\ServiceRecord;
use MahanClinic\Booking\Booking\Scheduling\DoctorCalendarSaveResult;
use MahanClinic\Booking\Booking\Scheduling\GlobalSchedulingSaveResult;
use MahanClinic\Booking\Booking\Scheduling\SchedulingSettingsRecord;
use MahanClinic\Booking\Booking\Slots\InvalidationResult;
use MahanClinic\Booking\Booking\Terms\BookingTermsRecord;
use MahanClinic\Booking\Didar\FieldMap\AdminFieldMapReviewItem;
use MahanClinic\Booking\Support\Time\InstantCodec;
use MahanClinic\Booking\Support\Uuid;

/**
 * Serializes catalog, terms, scheduling, and Didar review models using explicit UTC instants and canonical UUIDs only.
 */
final class AdminCatalogSerializer {

	/**
	 * Serializes a single DoctorRecord for admin UI responses.
	 *
	 * @param DoctorRecord  $doctor                 Doctor record.
	 * @param callable|null $thumbnail_url_resolver Optional callable(?int): ?string overriding URL resolution.
	 * @return array{
	 *     doctor_id:string,
	 *     names:array{fa:string, ar:string, en:string},
	 *     is_active:bool,
	 *     thumbnail_id:int|null,
	 *     thumbnail_url:string|null,
	 *     created_at_utc:string,
	 *     updated_at_utc:string
	 * }
	 */
	public static function doctor( DoctorRecord $doctor, ?callable $thumbnail_url_resolver = null ): array {
		$thumbnail_id  = $doctor->thumbnail_id();
		$thumbnail_url = self::resolve_thumbnail_url( $thumbnail_id, $thumbnail_url_resolver );

		return [
			'doctor_id'      => $doctor->doctor_id(),
			'names'          => $doctor->names()->to_array(),
			'is_active'      => $doctor->is_active(),
			'thumbnail_id'   => $thumbnail_id,
			'thumbnail_url'  => $thumbnail_url,
			'created_at_utc' => InstantCodec::format_api_utc( $doctor->created_at() ),
			'updated_at_utc' => InstantCodec::format_api_utc( $doctor->updated_at() ),
		];
	}

	/**
	 * Serializes a list of DoctorRecord instances.
	 *
	 * @param DoctorRecord[] $doctors                Doctor list.
	 * @param callable|null  $thumbnail_url_resolver Optional callable(?int): ?string overriding URL resolution.
	 * @return array<int, array<string, mixed>>
	 */
	public static function doctors( array $doctors, ?callable $thumbnail_url_resolver = null ): array {
		$items = [];
		foreach ( $doctors as $doctor ) {
			$items[] = self::doctor( $doctor, $thumbnail_url_resolver );
		}

		return $items;
	}

	/**
	 * Serializes a ServiceRecord without any Didar mapping keys (`didar_key`).
	 *
	 * @param ServiceRecord                          $service                Service record.
	 * @param ExtraFieldMappingCheckerInterface|null $mapping_checker        Optional compatibility checker for published extras.
	 * @param callable|null                          $thumbnail_url_resolver Optional callable(?int): ?string overriding URL resolution.
	 * @return array<string, mixed>
	 */
	public static function service(
		ServiceRecord $service,
		?ExtraFieldMappingCheckerInterface $mapping_checker = null,
		?callable $thumbnail_url_resolver = null
	): array {
		$extras = [];
		foreach ( $service->extras() as $extra ) {
			$extras[] = $extra->to_array();
		}

		$published_keys = [];
		foreach ( $service->published_extras( $mapping_checker ) as $published ) {
			$published_keys[] = $published->key();
		}

		$thumbnail_id  = $service->thumbnail_id();
		$thumbnail_url = self::resolve_thumbnail_url( $thumbnail_id, $thumbnail_url_resolver );

		return [
			'service_id'           => $service->service_id(),
			'names'                => $service->names()->to_array(),
			'is_active'            => $service->is_active(),
			'thumbnail_id'         => $thumbnail_id,
			'thumbnail_url'        => $thumbnail_url,
			'gender_rule'          => $service->gender_rule(),
			'min_age'              => $service->min_age(),
			'max_age'              => $service->max_age(),
			'extras'               => $extras,
			'published_extra_keys' => $published_keys,
			'created_at_utc'       => InstantCodec::format_api_utc( $service->created_at() ),
			'updated_at_utc'       => InstantCodec::format_api_utc( $service->updated_at() ),
		];
	}

	/**
	 * Serializes a list of ServiceRecord instances.
	 *
	 * @param ServiceRecord[]                        $services               Service list.
	 * @param ExtraFieldMappingCheckerInterface|null $mapping_checker        Optional compatibility checker.
	 * @param callable|null                          $thumbnail_url_resolver Optional callable(?int): ?string overriding URL resolution.
	 * @return array<int, array<string, mixed>>
	 */
	public static function services(
		array $services,
		?ExtraFieldMappingCheckerInterface $mapping_checker = null,
		?callable $thumbnail_url_resolver = null
	): array {
		$items = [];
		foreach ( $services as $service ) {
			$items[] = self::service( $service, $mapping_checker, $thumbnail_url_resolver );
		}

		return $items;
	}

	/**
	 * Resolves a thumbnail URL via injected callback or default CatalogThumbnailSupport helper.
	 *
	 * @param int|null      $thumbnail_id Nullable attachment ID.
	 * @param callable|null $resolver     Optional resolver callback.
	 * @return string|null
	 */
	private static function resolve_thumbnail_url( ?int $thumbnail_id, ?callable $resolver ): ?string {
		if ( null === $thumbnail_id ) {
			return null;
		}

		if ( null !== $resolver ) {
			$url = $resolver( $thumbnail_id );

			return is_string( $url ) && '' !== $url ? $url : null;
		}

		return CatalogThumbnailSupport::resolve_url( $thumbnail_id );
	}

	/**
	 * Serializes active terminal tombstones for non-sensitive admin collision display.
	 *
	 * @param BookedTombstoneRecord[] $tombstones Tombstone list.
	 * @return array<int, array<string, mixed>>
	 */
	public static function tombstones( array $tombstones ): array {
		$items = [];
		foreach ( $tombstones as $tombstone ) {
			$items[] = $tombstone->to_array();
		}

		return $items;
	}

	/**
	 * Serializes localized plain-text booking terms or unconfigured envelope.
	 *
	 * @param BookingTermsRecord|null $terms Terms record or null when unconfigured.
	 * @return array<string, mixed>
	 */
	public static function booking_terms( ?BookingTermsRecord $terms ): array {
		if ( null === $terms ) {
			return [
				'configured'     => false,
				'terms'          => null,
				'created_at_utc' => null,
				'updated_at_utc' => null,
			];
		}

		return [
			'configured'     => true,
			'terms'          => $terms->to_locale_map(),
			'created_at_utc' => InstantCodec::format_api_utc( $terms->created_at() ),
			'updated_at_utc' => InstantCodec::format_api_utc( $terms->updated_at() ),
		];
	}

	/**
	 * Serializes AdminFieldMapReviewItem instances without exposing didar_key identifiers.
	 *
	 * @param AdminFieldMapReviewItem[] $items Review items.
	 * @return array<int, array<string, mixed>>
	 */
	public static function field_map_reviews( array $items ): array {
		$serialized = [];
		foreach ( $items as $item ) {
			$serialized[] = $item->to_array();
		}

		return $serialized;
	}

	/**
	 * Extracts safe approved extra keys eligible for public service extra publication (FR-018).
	 *
	 * @param AdminFieldMapReviewItem[] $items Review items.
	 * @return array<int, array<string, mixed>>
	 */
	public static function mapped_extra_candidates( array $items ): array {
		$candidates = [];
		foreach ( $items as $item ) {
			if ( $item->is_fixed() ) {
				continue;
			}

			$candidates[] = [
				'local_key'     => $item->local_key(),
				'didar_title'   => $item->didar_title(),
				'is_compatible' => $item->is_compatible(),
				'status'        => $item->status(),
			];
		}

		return $candidates;
	}

	/**
	 * Serializes global SchedulingSettingsRecord.
	 *
	 * @param SchedulingSettingsRecord|null $settings Settings record or null when uninitialized.
	 * @return array<string, mixed>|null
	 */
	public static function scheduling_settings( ?SchedulingSettingsRecord $settings ): ?array {
		if ( null === $settings ) {
			return null;
		}

		return [
			'slot_duration_minutes' => $settings->duration_minutes(),
			'day_start_hm'          => $settings->day_start_hm(),
			'day_end_hm'            => $settings->day_end_hm(),
			'site_timezone'         => $settings->site_timezone(),
			'revision'              => $settings->revision(),
			'created_at_utc'        => InstantCodec::format_api_utc( $settings->created_at() ),
			'updated_at_utc'        => InstantCodec::format_api_utc( $settings->updated_at() ),
		];
	}

	/**
	 * Serializes GlobalSchedulingSaveResult without emitting raw binary UUIDs.
	 *
	 * @param GlobalSchedulingSaveResult $result Save result DTO.
	 * @return array<string, mixed>
	 */
	public static function global_scheduling_save_result( GlobalSchedulingSaveResult $result ): array {
		return [
			'changed'      => $result->changed(),
			'settings'     => self::scheduling_settings( $result->settings() ),
			'warning'      => $result->warning()->to_array(),
			'invalidation' => self::invalidation_summary( $result->invalidation() ),
		];
	}

	/**
	 * Serializes InvalidationResult counts and canonical affected doctor UUID strings.
	 *
	 * @param InvalidationResult|null $invalidation Invalidation result or null.
	 * @return array<string, mixed>|null
	 */
	public static function invalidation_summary( ?InvalidationResult $invalidation ): ?array {
		if ( null === $invalidation ) {
			return null;
		}

		$affected_doctor_ids = [];
		foreach ( $invalidation->affected_doctor_ids() as $doctor_id ) {
			$affected_doctor_ids[] = 16 === strlen( $doctor_id ) ? Uuid::from_binary( $doctor_id ) : $doctor_id;
		}

		return [
			'holds_deleted_count'           => $invalidation->holds_deleted_count(),
			'disabled_slots_count'          => count( $invalidation->disabled_slot_ids() ),
			'unconfigured_slots_count'      => count( $invalidation->unconfigured_slot_ids() ),
			'preserved_terminal_slot_count' => count( $invalidation->preserved_terminal_slot_ids() ),
			'affected_doctor_ids'           => $affected_doctor_ids,
			'has_mutations'                 => $invalidation->has_mutations(),
		];
	}

	/**
	 * Serializes DoctorCalendarSaveResult safely without drafts or hold-owner data.
	 *
	 * @param DoctorCalendarSaveResult $result Saved calendar outcome.
	 * @return array<string, mixed>
	 */
	public static function doctor_calendar_save_result( DoctorCalendarSaveResult $result ): array {
		return [
			'changed'             => $result->changed(),
			'previous_revision'   => $result->previous_revision(),
			'current_revision'    => $result->current_revision(),
			'scheduling_revision' => $result->scheduling_revision(),
			'draft_deleted'       => $result->draft_deleted(),
			'invalidation'        => self::invalidation_summary( $result->invalidation() ),
			'calendar'            => $result->grid()->to_array(),
		];
	}
}
