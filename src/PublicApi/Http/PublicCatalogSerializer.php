<?php
/**
 * Secret-free public serializer for services, published compatible extras, and active doctors (IMP-035).
 *
 * @package MahanClinic\Booking\PublicApi\Http
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\PublicApi\Http;

use MahanClinic\Booking\Booking\Catalog\DoctorRecord;
use MahanClinic\Booking\Booking\Catalog\ServiceExtraField;
use MahanClinic\Booking\Booking\Catalog\ServiceRecord;

/**
 * Normalizes domain catalog entities for public REST responses with zero Didar keys, mapping IDs, or private fields.
 */
final class PublicCatalogSerializer {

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
			'serviceId'  => $service->service_id(),
			'names'      => $service->names()->to_array(),
			'genderRule' => $service->gender_rule(),
			'minAge'     => $service->min_age(),
			'maxAge'     => $service->max_age(),
			'extras'     => $extras,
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
			'doctorId' => $doctor->doctor_id(),
			'names'    => $doctor->names()->to_array(),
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
}
