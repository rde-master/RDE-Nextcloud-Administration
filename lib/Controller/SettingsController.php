<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Controller;

use OCA\RdeNextcloudAdministration\AppInfo\Application;
use OCA\RdeNextcloudAdministration\Service\SettingsService;
use OCA\RdeNextcloudAdministration\Service\SortService;
use OCA\RdeNextcloudAdministration\Service\SystemCheckService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserManager;

/** Ohne NoAdminRequired lässt Nextcloud hier nur Admins zu. */
final class SettingsController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly SettingsService $settings,
		private readonly SystemCheckService $systemCheck,
		private readonly SortService $sort,
		private readonly IUserManager $userManager,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/settings')]
	public function get(): JSONResponse {
		return new JSONResponse($this->settings->toArray());
	}

	#[FrontpageRoute(verb: 'PUT', url: '/api/settings')]
	public function update(?string $sortAccount = null): JSONResponse {
		try {
			$this->settings->setSortAccount($sortAccount);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		return new JSONResponse($this->settings->toArray());
	}

	/** Ordner des Sortierkontos, damit der Admin die Eingangsordner wählen kann. */
	#[FrontpageRoute(verb: 'GET', url: '/api/settings/folders')]
	public function folders(): JSONResponse {
		$account = $this->settings->getSortAccount();
		if ($account === null || !$this->userManager->userExists($account)) {
			return new JSONResponse([]);
		}
		return new JSONResponse($this->sort->foldersOfAccount($account));
	}

	/** @param int[] $inboxes */
	#[FrontpageRoute(verb: 'PUT', url: '/api/settings/inboxes')]
	public function updateInboxes(array $inboxes): JSONResponse {
		$account = $this->settings->getSortAccount();
		$known = $account === null ? [] : array_column($this->sort->foldersOfAccount($account), 'id');
		$ids = array_map(intval(...), array_filter($inboxes, is_numeric(...)));
		if (array_diff($ids, $known) !== []) {
			return new JSONResponse(['message' => 'Einen dieser Ordner gibt es nicht, oder das Sortierkonto darf nicht hineinschreiben.'], Http::STATUS_UNPROCESSABLE_ENTITY);
		}
		$this->settings->setInboxes($ids);
		return new JSONResponse($this->settings->toArray());
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/accounts')]
	public function accounts(string $search = ''): JSONResponse {
		$accounts = [];
		foreach ($this->userManager->searchDisplayName($search, 25) as $user) {
			$accounts[] = ['id' => $user->getUID(), 'displayName' => $user->getDisplayName()];
		}
		return new JSONResponse($accounts);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/systemcheck')]
	public function systemCheck(): JSONResponse {
		return new JSONResponse($this->systemCheck->run());
	}
}
