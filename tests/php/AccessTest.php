<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Tests;

use OCA\RdeNextcloudAdministration\Controller\SortController;
use OCA\RdeNextcloudAdministration\Exception\AccessDeniedException;
use OCA\RdeNextcloudAdministration\Middleware\SortAccountMiddleware;
use OCA\RdeNextcloudAdministration\Service\AccessService;
use OCA\RdeNextcloudAdministration\Service\SettingsService;
use OCA\RdeNextcloudAdministration\Service\SortService;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccessTest extends TestCase {
	private function access(?string $userId, bool $admin, ?string $sortAccount): AccessService {
		$user = null;
		if ($userId !== null) {
			$user = $this->createStub(IUser::class);
			$user->method('getUID')->willReturn($userId);
		}
		$session = $this->createStub(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groups = $this->createStub(IGroupManager::class);
		$groups->method('isAdmin')->willReturn($admin);
		$settings = $this->createStub(SettingsService::class);
		$settings->method('getSortAccount')->willReturn($sortAccount);
		return new AccessService($session, $groups, $settings);
	}

	private function controller(): SortController {
		return new SortController($this->createStub(IRequest::class), $this->createStub(SortService::class));
	}

	public static function accounts(): array {
		return [
			'nicht angemeldet, kein Sortierkonto' => [null, false, null, false, false],
			'normales Konto' => ['bob', false, 'anna', false, false],
			'Sortierkonto' => ['anna', false, 'anna', true, true],
			'Admin ist nicht automatisch Sortierkonto' => ['admin', true, 'anna', false, true],
			'Schreibweise zählt' => ['Anna', false, 'anna', false, false],
		];
	}

	#[DataProvider('accounts')]
	public function testAreas(?string $userId, bool $admin, ?string $sortAccount, bool $sort, bool $open): void {
		$access = $this->access($userId, $admin, $sortAccount);
		self::assertSame($sort, $access->isSortAccount());
		self::assertSame($open, $access->mayOpenApp());
	}

	public function testMiddlewareBlocksOtherAccounts(): void {
		$middleware = new SortAccountMiddleware($this->access('admin', true, 'anna'));
		$controller = $this->controller();
		try {
			$middleware->beforeController($controller, 'inboxes');
			self::fail('Zugriff wurde nicht verweigert.');
		} catch (AccessDeniedException $e) {
			self::assertSame(403, $middleware->afterException($controller, 'inboxes', $e)->getStatus());
		}
	}

	public function testMiddlewareAllowsSortAccount(): void {
		$this->expectNotToPerformAssertions();
		$middleware = new SortAccountMiddleware($this->access('anna', false, 'anna'));
		$middleware->beforeController($this->controller(), 'inboxes');
	}
}
