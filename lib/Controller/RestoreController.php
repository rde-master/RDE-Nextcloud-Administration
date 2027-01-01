<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Controller;

use OCA\RdeNextcloudAdministration\AppInfo\Application;
use OCA\RdeNextcloudAdministration\Core\BackupException;
use OCA\RdeNextcloudAdministration\Service\RestoreService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/** Ohne NoAdminRequired lässt Nextcloud hier nur Admins zu. Folgenreiches verlangt zusätzlich das Nextcloud-Passwort. */
final class RestoreController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly RestoreService $restore,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/restore')]
	public function status(): JSONResponse {
		return $this->answer(static fn () => null);
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/restore')]
	public function begin(int $backup, #[\SensitiveParameter] string $password): JSONResponse {
		return $this->answer(fn () => $this->restore->begin($backup, $password));
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/restore/step')]
	public function step(#[\SensitiveParameter] string $password): JSONResponse {
		return $this->answer(fn () => $this->restore->step($password));
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/restore/swap')]
	public function swap(): JSONResponse {
		return $this->answer($this->restore->swap(...));
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/restore/undo')]
	public function undo(): JSONResponse {
		return $this->answer($this->restore->undo(...));
	}

	#[PasswordConfirmationRequired(strict: true)]
	#[FrontpageRoute(verb: 'POST', url: '/api/restore/finish')]
	public function finish(): JSONResponse {
		return $this->answer($this->restore->finish(...));
	}

	#[FrontpageRoute(verb: 'POST', url: '/api/restore/cancel')]
	public function cancel(): JSONResponse {
		return $this->answer($this->restore->cancel(...));
	}

	private function answer(callable $action): JSONResponse {
		try {
			$action();
			return new JSONResponse($this->restore->status());
		} catch (BackupException $e) {
			return new JSONResponse(['message' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (\PDOException $e) {
			// Die Meldung selbst kann Inhalte der Datenbank enthalten, deshalb nur der Code.
			$this->logger->error('Datenbankfehler bei der Wiederherstellung: ' . $e->getCode() . ' ' . ($e->errorInfo[1] ?? ''));
			return new JSONResponse(['message' => 'Die Datenbank meldet einen Fehler (' . $e->getCode() . ' ' . ($e->errorInfo[1] ?? '') . '). Möglicherweise reicht der Platz nicht.'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
