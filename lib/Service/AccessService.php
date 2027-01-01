<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Service;

use OCP\IGroupManager;
use OCP\IUserSession;

/** Einzige Stelle, die entscheidet, wer welchen Bereich nutzen darf. */
class AccessService {
	public function __construct(
		private readonly IUserSession $userSession,
		private readonly IGroupManager $groupManager,
		private readonly SettingsService $settings,
	) {
	}

	public function currentUserId(): ?string {
		return $this->userSession->getUser()?->getUID();
	}

	public function isAdmin(): bool {
		$userId = $this->currentUserId();
		return $userId !== null && $this->groupManager->isAdmin($userId);
	}

	public function isSortAccount(): bool {
		$userId = $this->currentUserId();
		return $userId !== null && $userId === $this->settings->getSortAccount();
	}

	public function mayOpenApp(): bool {
		return $this->isAdmin() || $this->isSortAccount();
	}
}
