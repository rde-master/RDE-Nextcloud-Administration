<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Controller;

use OCA\RdeNextcloudAdministration\AppInfo\Application;
use OCA\RdeNextcloudAdministration\Attribute\SortAccountRequired;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

final class SortController extends Controller {
	public function __construct(IRequest $request) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Eingangsordner kommen in Phase 2; bis dahin ist die Liste leer. */
	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/sort/inboxes')]
	public function inboxes(): JSONResponse {
		return new JSONResponse([]);
	}
}
