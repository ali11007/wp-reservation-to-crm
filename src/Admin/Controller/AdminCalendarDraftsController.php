<?php
/**
 * Administrator HTTP boundary controller for owner+tab private calendar draft lifecycle and If-Match CAS (IMP-048 / D1-D5).
 *
 * @package MahanClinic\Booking\Admin\Controller
 */

declare( strict_types=1 );

namespace MahanClinic\Booking\Admin\Controller;

use MahanClinic\Booking\Admin\Dto\AdminCatalogSerializer;
use MahanClinic\Booking\Admin\Dto\CalendarDraftWriteRequest;
use MahanClinic\Booking\Admin\Dto\DraftTabSecretRequest;
use MahanClinic\Booking\Admin\Http\AdminInputValidationException;
use MahanClinic\Booking\Admin\Http\AdminRequestInput;
use MahanClinic\Booking\Admin\Http\AdminRestResponse;
use MahanClinic\Booking\Booking\Scheduling\CalendarDraftService;
use MahanClinic\Booking\Http\RequestSecurityMiddleware;

/**
 * Enforces owner+tab isolation, HttpOnly/header tab secret binding, If-Match draft_revision CAS, and 409 conflicts.
 */
final class AdminCalendarDraftsController extends AbstractAdminController {

	/**
	 * Calendar draft lifecycle domain service.
	 *
	 * @var CalendarDraftService
	 */
	private CalendarDraftService $drafts;

	/**
	 * Constructor.
	 *
	 * @param RequestSecurityMiddleware $security HTTP request security middleware.
	 * @param CalendarDraftService      $drafts   Calendar draft domain service.
	 */
	public function __construct( RequestSecurityMiddleware $security, CalendarDraftService $drafts ) {
		parent::__construct( $security );
		$this->drafts = $drafts;
	}

	/**
	 * Returns handler for starting a tab draft or resuming only the matching owner+tab's unexpired draft.
	 *
	 * @return callable
	 */
	public function start_or_resume_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$input->assert_allowed_body_keys( [ 'tab_nonce' ] );
				$doctor_id     = $input->require_uuid( 'doctor_id' );
				$raw_tab_nonce = DraftTabSecretRequest::extract_optional_secret( $input );

				$result  = $this->drafts->start_or_resume_draft( $doctor_id, $raw_tab_nonce );
				$draft   = $result->draft();
				$headers = [
					'ETag'          => '"' . $draft->draft_revision() . '"',
					'Cache-Control' => 'no-store',
				];

				$minted = $result->minted_tab_nonce();
				if ( null !== $minted ) {
					$headers[ DraftTabSecretRequest::HEADER_TAB_SECRET ] = $minted;
					$headers['Set-Cookie']                               = sprintf(
						'%s=%s; Path=/; HttpOnly; SameSite=Strict; Secure',
						DraftTabSecretRequest::cookie_name( $draft->draft_id() ),
						rawurlencode( $minted )
					);
				}

				return new AdminRestResponse(
					$result->to_array(),
					$result->resumed() ? 200 : 201,
					$headers
				);
			}
		);
	}

	/**
	 * Returns handler for loading an unexpired draft strictly matching owner + tab secret (404 otherwise).
	 *
	 * @return callable
	 */
	public function load_draft_handler(): callable {
		return $this->read_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$auth  = DraftTabSecretRequest::from_input( $input );
				$draft = $this->drafts->load_draft( $auth->draft_id(), $auth->raw_tab_nonce() );

				return AdminRestResponse::ok(
					[
						'draft' => $draft->to_array(),
					],
					[
						'ETag'          => '"' . $draft->draft_revision() . '"',
						'Cache-Control' => 'no-store',
					]
				);
			}
		);
	}

	/**
	 * Returns handler for updating a private draft selection enforcing If-Match draft_revision CAS.
	 *
	 * @return callable
	 */
	public function update_draft_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$dto     = CalendarDraftWriteRequest::from_input( $input, false );
				$auth    = $dto->auth();
				$updated = $this->drafts->update_draft(
					$auth->draft_id(),
					$auth->raw_tab_nonce(),
					$dto->selection(),
					$dto->if_match_revision(),
					$dto->base_revision(),
					$dto->base_scheduling_revision()
				);

				return AdminRestResponse::ok(
					[
						'draft' => $updated->to_array(),
					],
					[
						'ETag'          => '"' . $updated->draft_revision() . '"',
						'Cache-Control' => 'no-store',
					]
				);
			}
		);
	}

	/**
	 * Returns handler for rebasing a stale private draft onto reloaded saved revisions with If-Match CAS.
	 *
	 * @return callable
	 */
	public function rebase_draft_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$dto     = CalendarDraftWriteRequest::from_input( $input, true );
				$auth    = $dto->auth();
				$rebased = $this->drafts->rebase_draft(
					$auth->draft_id(),
					$auth->raw_tab_nonce(),
					$dto->selection(),
					$dto->if_match_revision(),
					(int) $dto->base_revision(),
					(int) $dto->base_scheduling_revision()
				);

				return AdminRestResponse::ok(
					[
						'draft' => $rebased->to_array(),
					],
					[
						'ETag'          => '"' . $rebased->draft_revision() . '"',
						'Cache-Control' => 'no-store',
					]
				);
			}
		);
	}

	/**
	 * Returns handler for discarding only the caller's owner+tab draft without touching slots or revisions.
	 *
	 * @return callable
	 */
	public function discard_draft_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$auth = DraftTabSecretRequest::from_input( $input );
				$this->drafts->discard_draft( $auth->draft_id(), $auth->raw_tab_nonce() );

				return AdminRestResponse::ok(
					[
						'discarded' => true,
						'draft_id'  => $auth->draft_id(),
					],
					[
						'Cache-Control' => 'no-store',
					]
				);
			}
		);
	}

	/**
	 * Returns handler for saving a private draft into saved calendar slots atomically (deleting draft on success only).
	 *
	 * @return callable
	 */
	public function save_draft_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$auth   = DraftTabSecretRequest::from_input( $input );
				$result = $this->drafts->save_draft( $auth->draft_id(), $auth->raw_tab_nonce() );

				return AdminRestResponse::ok(
					AdminCatalogSerializer::doctor_calendar_save_result( $result ),
					[
						'ETag'                     => '"' . $result->current_revision() . ':' . $result->scheduling_revision() . '"',
						'X-MC-Calendar-Revision'   => (string) $result->current_revision(),
						'X-MC-Scheduling-Revision' => (string) $result->scheduling_revision(),
						'Cache-Control'            => 'no-store',
					]
				);
			}
		);
	}

	/**
	 * Returns handler for bounded idempotent expired draft cleanup without touching saved slots.
	 *
	 * @return callable
	 */
	public function cleanup_expired_drafts_handler(): callable {
		return $this->mutation_handler(
			function ( AdminRequestInput $input ): AdminRestResponse {
				$input->assert_allowed_body_keys( [ 'batch_limit' ] );
				$batch_limit = $input->optional_nullable_int( 'batch_limit' ) ?? 100;

				if ( $batch_limit < 1 || $batch_limit > 500 ) {
					throw new AdminInputValidationException( 'Parameter "batch_limit" must be between 1 and 500.', 'mc_admin_invalid_input', 400, 'batch_limit' );
				}

				return AdminRestResponse::ok(
					[
						'deleted_count' => $this->drafts->cleanup_expired_drafts( $batch_limit ),
					]
				);
			}
		);
	}
}
