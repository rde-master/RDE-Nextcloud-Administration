<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Service;

use OCA\RdeNextcloudAdministration\Core\BackupException;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class BackupSettings {
	public const FOLDER_NAME = 'Datenbank-Backup';
	public const MIN_PASSWORD = 16;
	private const TIMES = ['start' => '01:30', 'retryUntil' => '02:30', 'alarm' => '02:45'];

	public function __construct(
		private readonly IAppConfig $config,
		private readonly \OCP\IAppConfig $globalConfig,
		private readonly IUserManager $users,
		private readonly IRootFolder $root,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Liest die Einstellungen neu aus der Datenbank. Nextcloud merkt sie sich einige Sekunden,
	 * und eine gleichzeitige Anfrage kann dabei einen Stand von vor der letzten Änderung ablegen.
	 */
	public function refresh(): void {
		$this->globalConfig->clearCache();
	}

	/** Ordner des Backup-Kontos. Kontrolliert jedes Mal, ob er noch da und beschreibbar ist. */
	public function folder(): Folder {
		$account = $this->account();
		if ($account === '' || !$this->users->userExists($account)) {
			throw new BackupException('Das Backup-Konto fehlt. Bitte in der App neu festlegen.');
		}
		$folder = $this->root->getUserFolder($account)->getFirstNodeById($this->config->getAppValueInt('backup_folder'));
		if (!$folder instanceof Folder) {
			throw new BackupException('Der Ordner für die Sicherungen fehlt. Bitte in der App neu festlegen.');
		}
		if (!$folder->isCreatable()) {
			throw new BackupException('In den Ordner für die Sicherungen darf nicht geschrieben werden.');
		}
		return $folder;
	}

	public function account(): string {
		return $this->config->getAppValueString('backup_account');
	}

	/**
	 * Speichert alles oder nichts.
	 *
	 * @param list<string> $recipients
	 */
	public function update(string $account, string $path, string $start, string $retryUntil, string $alarm, array $recipients): void {
		$this->checkTimes($start, $retryUntil, $alarm);
		$this->checkRecipients($recipients);
		$this->setTarget($account, $path);
		$this->config->setAppValueArray('backup_times', ['start' => $start, 'retryUntil' => $retryUntil, 'alarm' => $alarm]);
		$this->config->setAppValueArray('backup_recipients', array_values(array_unique($recipients)));
	}

	/** Legt den Ordner im Backup-Konto an, falls er fehlt. */
	private function setTarget(string $account, string $path): void {
		$user = $this->users->get($account);
		if ($user === null) {
			throw new BackupException('Dieses Konto gibt es nicht.');
		}
		$path = trim($path, '/');
		if ($path === '') {
			throw new BackupException('Bitte einen Ordner angeben.');
		}
		try {
			$folder = $this->root->getUserFolder($user->getUID());
			foreach (explode('/', $path) as $name) {
				// Nicht getOrCreateFolder: Es scheitert bei Konten, die sich noch nie angemeldet haben.
				$folder = $folder->nodeExists($name) ? $folder->get($name) : $folder->newFolder($name);
				if (!$folder instanceof Folder) {
					throw new BackupException("„$name“ ist eine Datei und kein Ordner.");
				}
			}
		} catch (BackupException $e) {
			throw $e;
		} catch (\Exception $e) {
			$this->logger->warning('Der Ordner für die Sicherungen wurde nicht angelegt', ['exception' => $e]);
			throw new BackupException('Der Ordner konnte nicht angelegt werden.', 0, $e);
		}
		// Nur der eigene Speicher des Kontos hat keinen Typ. Freigaben und externe Speicher nennen ihren.
		if ($folder->getMountPoint()->getMountType() !== '') {
			throw new BackupException('Der Ordner muss im Backup-Konto selbst liegen, nicht in einer Freigabe oder einem externen Speicher.');
		}
		$this->config->setAppValueString('backup_account', $user->getUID());
		$this->config->setAppValueInt('backup_folder', $folder->getId());
	}

	/** @return array{start: string, retryUntil: string, alarm: string} */
	public function times(): array {
		return $this->config->getAppValueArray('backup_times') + self::TIMES;
	}

	private function checkTimes(string $start, string $retryUntil, string $alarm): void {
		foreach ([$start, $retryUntil, $alarm] as $time) {
			if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
				throw new BackupException('Uhrzeiten bitte als HH:MM angeben.');
			}
		}
		if ($start >= $retryUntil || $retryUntil >= $alarm) {
			throw new BackupException('Die Uhrzeiten müssen aufeinander folgen: Start, letzter Versuch, Meldung.');
		}
	}

	/** @return list<string> Konten, die Meldungen bekommen */
	public function recipients(): array {
		return array_values($this->config->getAppValueArray('backup_recipients'));
	}

	/** @param list<string> $accounts */
	private function checkRecipients(array $accounts): void {
		foreach ($accounts as $account) {
			if (!$this->users->userExists($account)) {
				throw new BackupException('Das Konto „' . $account . '“ gibt es nicht.');
			}
		}
	}

	/**
	 * Erzeugt oder prüft ein neues Passwort. Gespeichert und gültig wird es erst mit
	 * confirmPassword(), bis dahin laufen Sicherungen mit dem alten weiter.
	 */
	public function preparePassword(#[\SensitiveParameter] ?string $password): string {
		if ($password === null || $password === '') {
			// Ohne leicht verwechselbare Zeichen, in Gruppen zum Abschreiben. Rund 138 Bit.
			$alphabet = 'abcdefghijkmnpqrstuvwxyz23456789';
			$groups = [];
			for ($i = 0; $i < 7; $i++) {
				$group = '';
				for ($j = 0; $j < 4; $j++) {
					$group .= $alphabet[random_int(0, strlen($alphabet) - 1)];
				}
				$groups[] = $group;
			}
			$password = implode('-', $groups);
		}
		$this->checkPassword($password);
		return $password;
	}

	private function checkPassword(#[\SensitiveParameter] string $password): void {
		if (mb_strlen($password) < self::MIN_PASSWORD) {
			throw new BackupException('Das Passwort braucht mindestens ' . self::MIN_PASSWORD . ' Zeichen.');
		}
	}

	/**
	 * Der Admin bestätigt, das Passwort außerhalb der Nextcloud gespeichert zu haben.
	 * Es kommt aus der Anzeige mit, damit genau das notierte gilt und kein früherer Vorschlag.
	 */
	public function confirmPassword(#[\SensitiveParameter] string $password): void {
		$this->checkPassword($password);
		$this->refresh();
		$this->config->setAppValueString('backup_password', $password, sensitive: true);
		// Zufällig, also ohne Rückschluss auf das Passwort.
		$this->config->setAppValueString('backup_password_id', strtoupper(bin2hex(random_bytes(3))));
		$this->config->setAppValueInt('backup_password_since', $this->time->getTime());
		// Bis Version 1.1.0 lag der Vorschlag hier.
		$this->config->deleteAppValue('backup_password_new');
	}

	public function password(): string {
		$password = $this->config->getAppValueString('backup_password');
		if ($password === '') {
			throw new BackupException('Es ist noch kein Backup-Passwort festgelegt.');
		}
		return $password;
	}

	public function passwordId(): string {
		return $this->config->getAppValueString('backup_password_id');
	}

	public function isReady(): bool {
		return $this->account() !== '' && $this->passwordId() !== '';
	}

	/** Ab wann Sicherungen erwartet werden. */
	public function readySince(): int {
		return $this->config->getAppValueInt('backup_password_since');
	}

	public function cronKey(): string {
		$key = $this->config->getAppValueString('cron_key');
		return $key !== '' ? $key : $this->renewCronKey();
	}

	public function renewCronKey(): string {
		$key = bin2hex(random_bytes(24));
		$this->config->setAppValueString('cron_key', $key, sensitive: true);
		return $key;
	}

	public function rememberTick(): void {
		$this->config->setAppValueInt('last_tick', $this->time->getTime());
	}

	public function lastTick(): int {
		return $this->config->getAppValueInt('last_tick');
	}

	/** @return array<string, string> Problem => Tag der letzten Meldung */
	public function problems(): array {
		return $this->config->getAppValueArray('problems');
	}

	/** @param array<string, string> $problems */
	public function setProblems(array $problems): void {
		$this->config->setAppValueArray('problems', $problems);
	}
}
