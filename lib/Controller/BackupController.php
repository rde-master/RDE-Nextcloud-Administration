<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Controller;

use OCA\RdeNextcloudAdministration\AppInfo\Application;
use OCA\RdeNextcloudAdministration\Core\BackupException;
use OCA\RdeNextcloudAdministration\Service\AlertService;
use OCA\RdeNextcloudAdministration\Service\BackupService;
use OCA\RdeNextcloudAdministration\Service\BackupSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IDateTimeZone;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;

/** Ohne NoAdminRequired lässt Nextcloud hier nur Admins zu. */
final class BackupController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly BackupService $backup,
		private readonly BackupSettings $settings,
		private readonly AlertService $alerts,
		private readonly IURLGenerator $urls,
		private readonly IUserManager $users,
		private readonly IDateTimeZone $timeZone,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/backup')]
	public function index(): JSONResponse {
		$name = fn (string $id): array => ['id' => $id, 'displayName' => $this->users->getDisplayName($id) ?? $id];
		$targetError = null;
		$path = BackupSettings::FOLDER_NAME;
		try {
			$folder = $this->settings->folder();
			// /konto/files/Ordner → Ordner
			$path = explode('/', $folder->getPath(), 4)[3];
		} catch (BackupException $e) {
			$targetError = $this->settings->account() === '' ? null : $e->getMessage();
		}
		return new JSONResponse([
			'ready' => $this->settings->isReady(),
			'warning' => $this->backup->warning(),
			'account' => $this->settings->account() === '' ? null : $name($this->settings->account()),
			'path' => $path,
			'targetError' => $targetError,
			'times' => $this->settings->times(),
			'timeZone' => $this->timeZone->getDefaultTimeZone()->getName(),
			'recipients' => array_map($name, $this->settings->recipients()),
			'passwordId' => $this->settings->passwordId() ?: null,
			'cronUrl' => $this->urls->linkToRouteAbsolute(Application::APP_ID . '.cron.run', ['key' => $this->settings->cronKey()]),
			'backups' => $this->backup->list(),
		]);
	}

	/** @param string[] $recipients */
	#[FrontpageRoute(verb: 'PUT', url: '/api/backup/settings')]
	public function update(string $account, string $path, string $start, string $retryUntil, string $alarm, array $recipients = []): JSONResponse {
		$recipients = array_values(array_filter($recipients, is_string(...)));
		return $this->answer(fn () => $this->settings->update($account, $path, $start, $retryUntil, $alarm, $recipients));
	}

	/** Die einzige Antwort, die das Passwort enthält. Danach zeigt die App es nie wieder. */
	#[FrontpageRoute(verb: 'POST', url: '/api/backup/password')]
	public function password(#[\SensitiveParameter] ?string $password = null): JSONResponse {
		try {
			$response = new JSONResponse(['password' => $this->settings->preparePassword($password)]);
			$response->addHeader('Cache-Control', 'no-store');
			return $response;
		} catch (BackupException $e) {
			return $this->error($e);
		}
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/backup/password/confirm')]
	public function confirmPassword(#[\SensitiveParameter] string $password = ''): JSONResponse {
		return $this->answer(fn () => $this->settings->confirmPassword($password));
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/backup/cronkey')]
	public function renewCronKey(): JSONResponse {
		return $this->answer($this->settings->renewCronKey(...));
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/backup/test')]
	public function testAlert(): JSONResponse {
		return new JSONResponse(['issues' => $this->alerts->test()]);
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/backup/run')]
	public function run(): JSONResponse {
		return $this->answer($this->backup->runNow(...));
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/backup/{id}/verify', requirements: ['id' => '\d+'])]
	public function verify(int $id): JSONResponse {
		return $this->answer(fn () => $this->backup->verify($id));
	}

	#[FrontpageRoute(verb: 'PUT', url: '/api/backup/{id}/keep', requirements: ['id' => '\d+'])]
	public function keep(int $id, bool $keep): JSONResponse {
		return $this->answer(fn () => $this->backup->setKeep($id, $keep));
	}

	/** Führt etwas aus und liefert danach den neuen Gesamtstand. */
	private function answer(callable $action): JSONResponse {
		try {
			$action();
		} catch (BackupException $e) {
			return $this->error($e);
		}
		return $this->index();
	}

	private function error(BackupException $e): JSONResponse {
		return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
	}
}
