<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Controller;

use OCA\RdeNextcloudAdministration\AppInfo\Application;
use OCA\RdeNextcloudAdministration\Service\AccessService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\Util;

final class PageController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly AccessService $access,
		private readonly IInitialState $initialState,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(): TemplateResponse {
		if (!$this->access->mayOpenApp()) {
			return new TemplateResponse(
				'core', '403',
				['message' => 'Dieses Konto darf die App nicht verwenden.'],
				TemplateResponse::RENDER_AS_ERROR,
				Http::STATUS_FORBIDDEN,
			);
		}
		// Steuert nur die Anzeige. Die Rechte prüft jeder Aufruf selbst.
		$this->initialState->provideInitialState('access', [
			'admin' => $this->access->isAdmin(),
			'sort' => $this->access->isSortAccount(),
		]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-main');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-main');
		return new TemplateResponse(Application::APP_ID, 'index');
	}
}
