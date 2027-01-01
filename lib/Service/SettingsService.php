<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Service;

use OCP\AppFramework\Services\IAppConfig;
use OCP\IUserManager;

class SettingsService {
	private const SORT_ACCOUNT = 'sort_account';

	public function __construct(
		private readonly IAppConfig $config,
		private readonly IUserManager $userManager,
	) {
	}

	/** Liefert null, solange kein Konto festgelegt ist. */
	public function getSortAccount(): ?string {
		$userId = $this->config->getAppValueString(self::SORT_ACCOUNT);
		return $userId === '' ? null : $userId;
	}

	/** @throws \InvalidArgumentException wenn es das Konto nicht gibt */
	public function setSortAccount(?string $userId): void {
		if ($userId === null || $userId === '') {
			$this->config->deleteAppValue(self::SORT_ACCOUNT);
			return;
		}
		// Die echte Schreibweise übernehmen: Die Anmeldung unterscheidet nicht zwischen Groß und Klein.
		$user = $this->userManager->get($userId);
		if ($user === null) {
			throw new \InvalidArgumentException('Dieses Konto gibt es nicht.');
		}
		$this->config->setAppValueString(self::SORT_ACCOUNT, $user->getUID());
	}

	/** @return array{sortAccount: ?array{id: string, displayName: string, exists: bool}} */
	public function toArray(): array {
		$userId = $this->getSortAccount();
		if ($userId === null) {
			return ['sortAccount' => null];
		}
		$user = $this->userManager->get($userId);
		return ['sortAccount' => [
			'id' => $userId,
			'displayName' => $user?->getDisplayName() ?? $userId,
			'exists' => $user !== null,
		]];
	}
}
