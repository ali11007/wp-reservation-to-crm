<?php
/**
 * Transactional revision-update callback contract invoked by AdministrativeSlotInvalidator (IMP-019 / CAL).
 *
 * @package MahanClinic\Booking\Booking\Slots
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Booking\Slots;

/**
 * Coordinates global scheduling or doctor calendar revision updates inside the active invalidation transaction.
 */
interface RevisionUpdateCoordinatorInterface {

	/**
	 * Executes revision updates atomically inside the active invalidation transaction after hold/slot mutations.
	 *
	 * Throwing any exception aborts the transaction cleanly so holds, slot changes, and revisions roll back together.
	 *
	 * @param InvalidationResult $result Hold deletions, durable slot changes, and preserved terminal slots.
	 * @return void
	 */
	public function coordinate_revisions( InvalidationResult $result ): void;
}
