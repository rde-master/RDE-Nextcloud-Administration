<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Service;

use OCA\RdeNextcloudAdministration\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDateTimeZone;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Notification\IManager;
use Psr\Log\LoggerInterface;

/** Meldungen per E-Mail und in Nextcloud: je Problem eine pro Tag, danach eine Entwarnung. */
class AlertService {
	public const FAILED = 'failed';
	public const MISSING = 'missing';
	public const SPACE = 'space';

	private const TITLES = [
		self::FAILED => 'Datenbank-Backup fehlgeschlagen',
		self::MISSING => 'Datenbank-Backup fehlt',
		self::SPACE => 'Zu wenig Speicherplatz für das Datenbank-Backup',
	];

	public function __construct(
		private readonly BackupSettings $settings,
		private readonly IManager $notifications,
		private readonly IMailer $mailer,
		private readonly IUserManager $users,
		private readonly IURLGenerator $urls,
		private readonly ITimeFactory $time,
		private readonly IDateTimeZone $timeZone,
		private readonly LoggerInterface $logger,
	) {
	}

	public function problem(string $problem, string $text): void {
		$problems = $this->settings->problems();
		$today = $this->time->getDateTime()->setTimezone($this->timeZone->getDefaultTimeZone())->format('Y-m-d');
		if (($problems[$problem] ?? '') === $today) {
			return;
		}
		$this->settings->setProblems([$problem => $today] + $problems);
		$this->send(self::TITLES[$problem], $text);
	}

	/** Nach einer geprüften Sicherung ist alles wieder in Ordnung. */
	public function resolved(): void {
		if ($this->settings->problems() === []) {
			return;
		}
		$this->settings->setProblems([]);
		$this->send('Datenbank-Backup läuft wieder', 'Die letzte Sicherung wurde erstellt und geprüft.');
	}

	/** @return list<string> Hinweise, was nicht zugestellt werden konnte */
	public function test(): array {
		return $this->send('Testmeldung', 'So sehen Meldungen zum Datenbank-Backup aus. Es ist alles in Ordnung.');
	}

	/** @return list<string> */
	private function send(string $title, string $text): array {
		$recipients = $this->settings->recipients();
		$link = $this->urls->linkToRouteAbsolute(Application::APP_ID . '.page.index') . '#/backup';
		$issues = $recipients === [] ? ['Es ist kein Empfänger festgelegt.'] : [];
		foreach ($recipients as $account) {
			$user = $this->users->get($account);
			if ($user === null) {
				$issues[] = "Das Konto „{$account}“ gibt es nicht mehr.";
				continue;
			}
			try {
				$notification = $this->notifications->createNotification();
				$notification->setApp(Application::APP_ID)
					->setUser($account)
					->setDateTime($this->time->getDateTime())
					->setObject('backup', (string)$this->time->getTime())
					->setSubject('backup', ['title' => $title])
					->setMessage('backup', ['text' => $text])
					->setLink($link);
				$this->notifications->notify($notification);
			} catch (\Throwable $e) {
				$this->logger->error('Nextcloud-Meldung zum Backup nicht zugestellt', ['exception' => $e]);
				$issues[] = "Nextcloud-Meldung an „{$account}“ nicht zugestellt.";
			}
			$address = (string)$user->getEMailAddress();
			if ($address === '') {
				$issues[] = "Das Konto „{$account}“ hat keine E-Mail-Adresse.";
				continue;
			}
			try {
				$template = $this->mailer->createEMailTemplate(Application::APP_ID . '.backup');
				$template->setSubject('Nextcloud: ' . $title);
				$template->addHeader();
				$template->addHeading($title);
				$template->addBodyText($text);
				$template->addBodyButton('Backup ansehen', $link);
				$template->addFooter();
				$message = $this->mailer->createMessage();
				$message->setTo([$address => $user->getDisplayName()]);
				$message->useTemplate($template);
				if ($this->mailer->send($message) !== []) {
					throw new \RuntimeException('Empfänger abgelehnt');
				}
			} catch (\Throwable $e) {
				$this->logger->error('E-Mail zum Backup nicht zugestellt', ['exception' => $e]);
				$issues[] = "E-Mail an „{$account}“ nicht zugestellt. Bitte die Mail-Einstellungen der Nextcloud prüfen.";
			}
		}
		return $issues;
	}
}
