<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Controller;

use OCA\RdeNextcloudAdministration\AppInfo\Application;
use OCA\RdeNextcloudAdministration\Service\BackupService;
use OCA\RdeNextcloudAdministration\Service\BackupSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Adresse für den Cronjob des Anbieters. Stößt nur Fälliges an und verrät nichts. */
final class CronController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly BackupSettings $settings,
		private readonly BackupService $backup,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 20, period: 600)]
	#[BruteForceProtection(action: 'rde_nca_cron')]
	#[FrontpageRoute(verb: 'GET', url: '/cron/{key}', requirements: ['key' => '[0-9a-f]{48}'])]
	public function run(string $key): Response {
		if (!hash_equals($this->settings->cronKey(), $key)) {
			$response = new Response(Http::STATUS_NOT_FOUND);
			$response->throttle();
			return $response;
		}
		try {
			$this->backup->tick();
		} catch (\Throwable $e) {
			$this->logger->error('Cron-Aufruf des Datenbank-Backups ist fehlgeschlagen', ['exception' => $e]);
		}
		return new Response(Http::STATUS_NO_CONTENT);
	}
}
