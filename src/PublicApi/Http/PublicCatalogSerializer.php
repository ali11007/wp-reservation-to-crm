<?php
/**
 * Secret-free public serializer for services, published compatible extras, and active doctors (IMP-035).
 *
 * @package MahanClinic\Booking\PublicApi\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi\Http;

use MahanClinic\Booking\Booking\Catalog\CatalogThumbnailSupport;
use MahanClinic\Booking\Booking\Catalog\DoctorRecord;
use MahanClinic\Booking\Booking\Catalog\ServiceExtraField;
use MahanClinic\Booking\Booking\Catalog\ServiceRecord;

/**
 * Normalizes domain catalog entities for public REST responses with zero Didar keys, mapping IDs, or private fields.
 */
final class PublicCatalogSerializer {

	/**
	 * Optional thumbnail URL resolver callable(?int): ?string.
	 *
	 * @var callable|null
	 */
	private $thumbnail_url_resolver;

	/**
	 * Constructor.
	 *
	 * @param callable|null $thumbnail_url_resolver Optional callable(?int): ?string overriding URL resolution.
	 */
	public function __construct( ?callable $thumbnail_url_resolver = null ) {
		$this->thumbnail_url_resolver = $thumbnail_url_resolver;
	}

	/**
	 * Serializes a single active public service and its published compatible extras.
	 *
	 * @param ServiceRecord       $service          Active service entity.
	 * @param ServiceExtraField[] $published_extras Compatible, mapped, public extra fields.
	 * @return array<string, mixed>
	 */
	public function serialize_service( ServiceRecord $service, array $published_extras ): array {
		$extras = [];
		foreach ( $published_extras as $extra ) {
			$extras[] = [
				'key'      => $extra->key(),
				'type'     => $extra->type(),
				'labels'   => $extra->labels()->to_array(),
				'required' => $extra->is_required(),
			];
		}

		return [
			'serviceId'    => $service->service_id(),
			'names'        => $service->names()->to_array(),
			'thumbnailUrl' => $this->resolve_thumbnail_url( $service->thumbnail_id() ),
			'genderRule'   => $service->gender_rule(),
			'minAge'       => $service->min_age(),
			'maxAge'       => $service->max_age(),
			'extras'       => $extras,
		];
	}

	/**
	 * Serializes a single active eligible public doctor.
	 *
	 * @param DoctorRecord $doctor Active assigned doctor entity.
	 * @return array<string, mixed>
	 */
	public function serialize_doctor( DoctorRecord $doctor ): array {
		return [
			'doctorId'     => $doctor->doctor_id(),
			'names'        => $doctor->names()->to_array(),
			'thumbnailUrl' => $this->resolve_thumbnail_url( $doctor->thumbnail_id() ),
		];
	}

	/**
	 * Serializes an ordered list of active doctors.
	 *
	 * @param DoctorRecord[] $doctors Active eligible doctors.
	 * @return array<int, array<string, mixed>>
	 */
	public function serialize_doctors( array $doctors ): array {
		$result = [];
		foreach ( $doctors as $doctor ) {
			$result[] = $this->serialize_doctor( $doctor );
		}

		return $result;
	}

	/**
	 * Resolves a public thumbnail URL without exposing WordPress attachment IDs.
	 *
	 * @param int|null $thumbnail_id Nullable attachment ID.
	 * @return string|null
	 */
	private function resolve_thumbnail_url( ?int $thumbnail_id ): ?string {
		if ( null === $thumbnail_id ) {
			return null;
		}

		if ( null !== $this->thumbnail_url_resolver ) {
			$url = ( $this->thumbnail_url_resolver )( $thumbnail_id );

			return is_string( $url ) && '' !== $url ? $url : null;
		}

		return CatalogThumbnailSupport::resolve_url( $thumbnail_id );
	}
}
