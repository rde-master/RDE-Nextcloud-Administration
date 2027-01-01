<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Core;

/**
 * Spielt eine Sicherung in Tabellen mit vorläufigem Namen ein und tauscht sie dann aus.
 *
 * Jeder Schritt lässt sich nach einem Abbruch wiederholen. Der Stand liegt in
 * einer Datei, weil die Datenbank selbst ersetzt wird. Nur der Zähler beim
 * Einspielen steht in der Datenbank: Er muss zusammen mit den Zeilen gespeichert
 * werden, sonst kämen nach einem Abbruch Zeilen doppelt vor.
 */
final class Restorer {
	public const NEW = 'rdenew_';
	public const OLD = 'rdeold_';
	public const IMPORT = 'import';
	public const READY = 'ready';
	public const SWAPPED = 'swapped';

	private const PROGRESS = self::NEW . 'progress';
	private const APP = 'rde_nextcloud_administration';

	/** @var array<string, mixed>|null */
	private ?array $state;

	public function __construct(
		private readonly Database $database,
		private readonly string $stateFile,
	) {
		$content = is_file($stateFile) ? file_get_contents($stateFile) : false;
		$this->state = $content === false ? null : json_decode($content, true, 16, JSON_THROW_ON_ERROR);
	}

	/** @return array<string, mixed>|null */
	public function state(): ?array {
		return $this->state;
	}

	/**
	 * @param array<string, mixed> $index geprüftes Inhaltsverzeichnis der Sicherung
	 * @param string $version Version der laufenden Nextcloud
	 * @param array<string, mixed> $extra weitere Angaben für den Aufrufer
	 */
	public function begin(array $index, string $version, array $extra = []): void {
		if ($this->state !== null) {
			throw new BackupException('Es gibt schon eine angefangene Wiederherstellung. Bitte zuerst abschließen oder abbrechen.');
		}
		self::checkVersion($index, $version);
		// Reste eines Laufs, dessen Stand verloren ging. Alte Originaltabellen werden nie ungefragt gelöscht.
		if ($this->leftovers(self::OLD) !== []) {
			throw new BackupException('In der Datenbank liegen noch Tabellen einer früheren Wiederherstellung (' . self::OLD . '…). Bitte zuerst aufräumen.');
		}
		$this->drop(self::NEW);
		$this->save($extra + [
			'phase' => self::IMPORT,
			'created' => $index['created'],
			'instance' => $index['instance'] ?? '',
			'tables' => array_map(static fn (array $table): array => ['name' => $table['name'], 'rows' => $table['rows']], $index['tables']),
			'rows' => array_sum(array_column($index['tables'], 'rows')),
			'imported' => 0,
		]);
	}

	/** @param array<string, mixed> $extra */
	public function note(array $extra): void {
		$this->save($extra + ($this->state ?? throw new BackupException('Es gibt keine angefangene Wiederherstellung.')));
	}

	/** @param array<string, mixed> $index */
	public static function checkVersion(array $index, string $version): void {
		if ((int)$index['nextcloud'] !== (int)$version) {
			throw new BackupException('Die Sicherung stammt von Nextcloud ' . (int)$index['nextcloud'] . ', hier läuft Nextcloud ' . (int)$version . '. Nötig ist dieselbe Hauptversion.');
		}
	}

	/**
	 * Spielt weiter ein, bis die Zeit um ist.
	 *
	 * @param resource $stream
	 * @return bool true, wenn alles eingespielt und geprüft ist
	 */
	public function import($stream, #[\SensitiveParameter] string $password, float $seconds): bool {
		$this->expect(self::IMPORT);
		$pdo = $this->database->pdo;
		$pdo->exec('SET SESSION foreign_key_checks = 0, unique_checks = 0');
		$pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::PROGRESS . ' (id INT PRIMARY KEY, records BIGINT NOT NULL, imported BIGINT NOT NULL) ENGINE=InnoDB');
		$pdo->exec('INSERT IGNORE INTO ' . self::PROGRESS . ' VALUES (1, 0, 0)');
		[$done, $imported] = array_map(intval(...), $this->database->rows('SELECT records, imported FROM ' . self::PROGRESS)[0]);
		// Auch große Zeilen müssen in eine Anweisung passen.
		$packet = (int)$this->database->rows('SELECT @@max_allowed_packet')[0][0];

		$deadline = microtime(true) + $seconds;
		$position = 0;
		$number = -1;
		$columns = [];
		$reader = new BackupReader($stream);
		if (($reader->header['created'] ?? null) !== $this->state['created']) {
			throw new BackupException('Das ist nicht die Sicherung, mit der die Wiederherstellung begonnen wurde.');
		}
		foreach ($reader->records($password) as [$type, $payload]) {
			$position++;
			if ($type === BackupFormat::TABLE) {
				$number++;
				$table = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
				$columns = $table['columns'];
			}
			// Schon Erledigtes nur überlesen. Das geht viel schneller als das Einspielen.
			if ($position <= $done) {
				continue;
			}
			if ($type === BackupFormat::TABLE) {
				$pdo->exec('DROP TABLE IF EXISTS ' . self::name(self::NEW, $number));
				$pdo->exec($this->createStatement($table['create'], $number));
			}
			$pdo->beginTransaction();
			if ($type === BackupFormat::ROWS) {
				$imported += $this->insert($number, $columns, $payload, $packet);
			}
			$pdo->exec('UPDATE ' . self::PROGRESS . " SET records = $position, imported = $imported");
			$pdo->commit();
			if (microtime(true) > $deadline) {
				$this->save(['imported' => $imported] + $this->state);
				return false;
			}
		}
		$this->checkTables();
		$this->save(['phase' => self::READY, 'imported' => $imported] + $this->state);
		return true;
	}

	/** Tauscht alle Tabellen in einer einzigen Anweisung. Den Wartungsmodus schaltet der Aufrufer. */
	public function swap(): void {
		$this->expect(self::READY);
		$this->checkTables();
		$old = array_column($this->database->tables(), 0);
		$renames = [];
		foreach ($old as $i => $name) {
			$renames[] = Database::quote($name) . ' TO ' . self::name(self::OLD, $i);
		}
		foreach ($this->state['tables'] as $i => $table) {
			$renames[] = self::name(self::NEW, $i) . ' TO ' . Database::quote($this->database->prefix . $table['name']);
		}
		$this->keepAppData($old);
		$this->forgetRunning();
		// Vor dem Tausch festhalten, wie er sich zurücknehmen lässt.
		$this->save(['old' => $old] + $this->state);
		$this->database->pdo->exec('RENAME TABLE ' . implode(', ', $renames));
		$this->save(['phase' => self::SWAPPED] + $this->state);
		$this->database->pdo->exec('DROP TABLE IF EXISTS ' . self::PROGRESS);
	}

	/** Nimmt den Tausch zurück. Was seitdem passiert ist, geht verloren. */
	public function undo(): void {
		$this->expect(self::SWAPPED);
		$renames = [];
		foreach (array_column($this->database->tables(), 0) as $i => $name) {
			$renames[] = Database::quote($name) . ' TO ' . self::name(self::NEW, $i);
		}
		foreach ($this->state['old'] as $i => $name) {
			$renames[] = self::name(self::OLD, $i) . ' TO ' . Database::quote($name);
		}
		$this->database->pdo->exec('RENAME TABLE ' . implode(', ', $renames));
		$this->clear();
		$this->drop(self::NEW);
	}

	/** Löscht die alten Tabellen endgültig. Danach gibt es kein Zurück mehr. */
	public function finish(): void {
		$this->expect(self::SWAPPED);
		$this->drop(self::OLD);
		$this->clear();
	}

	/** Bricht vor dem Tausch ab. Die laufende Nextcloud ist davon nicht betroffen. */
	public function cancel(): void {
		if ($this->state !== null && $this->state['phase'] === self::SWAPPED) {
			throw new BackupException('Die Tabellen sind schon getauscht. Möglich ist jetzt nur noch Zurücknehmen.');
		}
		$this->clear();
		$this->drop(self::NEW);
	}

	/** Nach einem Absturz genau während des Tauschs zeigt die Datenbank, ob er stattfand. */
	public function repair(): void {
		if (($this->state['phase'] ?? null) === self::READY && isset($this->state['old']) && $this->leftovers(self::OLD) !== []) {
			$this->save(['phase' => self::SWAPPED] + $this->state);
		}
	}

	private function insert(int $number, array $columns, string $payload, int $packet): int {
		$start = 'INSERT INTO ' . self::name(self::NEW, $number) . ' (' . implode(', ', array_map(Database::quote(...), $columns)) . ') VALUES ';
		$sql = '';
		$count = 0;
		foreach (BackupFormat::unpackRows($payload, count($columns)) as $row) {
			$values = '(' . implode(',', array_map($this->database->literal(...), $row)) . ')';
			if ($sql !== '' && strlen($start) + strlen($sql) + strlen($values) + 2 > $packet) {
				$this->database->pdo->exec($start . $sql);
				$sql = '';
			}
			$sql .= ($sql === '' ? '' : ',') . $values;
			$count++;
		}
		if ($sql !== '') {
			$this->database->pdo->exec($start . $sql);
		}
		return $count;
	}

	/** Setzt den vorläufigen Namen ein. Namen von Fremdschlüsseln gelten datenbankweit und brauchen neue. */
	private function createStatement(string $create, int $number): string {
		$create = preg_replace('/^CREATE TABLE `(?:[^`]|``)+`/', 'CREATE TABLE ' . self::name(self::NEW, $number), $create, 1, $count);
		if ($count !== 1) {
			throw new BackupException('Die Sicherung enthält eine unbekannte Tabellenbeschreibung.');
		}
		if (!str_contains($create, ' FOREIGN KEY ')) {
			return $create;
		}
		$numbers = array_flip(array_column($this->state['tables'], 'name'));
		// Fortlaufend, weil die Datenbank Fremdschlüssel nach Namen sortiert anzeigt.
		$unique = 'rde_' . bin2hex(random_bytes(6)) . '_';
		$lines = explode("\n", $create);
		foreach ($lines as $i => $line) {
			if (!preg_match('/^\s*CONSTRAINT `/', $line)) {
				continue;
			}
			$line = preg_replace('/CONSTRAINT `(?:[^`]|``)+`/', 'CONSTRAINT `' . $unique . sprintf('%04d', $i) . '`', $line, 1);
			$lines[$i] = preg_replace_callback('/REFERENCES `((?:[^`]|``)+)`/', function (array $match) use ($numbers): string {
				// Der Name enthält das Präfix der gesicherten Nextcloud.
				foreach ($numbers as $name => $number) {
					if (str_ends_with($match[1], (string)$name) && strlen($match[1]) - strlen((string)$name) <= 32 && $match[1] === $this->sourcePrefix() . $name) {
						return 'REFERENCES ' . self::name(self::NEW, $number);
					}
				}
				throw new BackupException('Ein Fremdschlüssel zeigt auf eine Tabelle außerhalb der Sicherung.');
			}, $line);
		}
		return implode("\n", $lines);
	}

	private function sourcePrefix(): string {
		return (string)($this->state['prefix'] ?? $this->database->prefix);
	}

	private function checkTables(): void {
		foreach ($this->state['tables'] as $i => $table) {
			$rows = (int)$this->database->rows('SELECT COUNT(*) FROM ' . self::name(self::NEW, $i))[0][0];
			if ($rows !== $table['rows']) {
				throw new BackupException("In der Tabelle {$table['name']} fehlen Zeilen: $rows statt {$table['rows']}.");
			}
		}
	}

	/**
	 * Die Liste der Sicherungen und die Einstellungen dieser App sollen zum
	 * heutigen Stand passen: Die Dateien liegen ja noch da, und der Cronjob
	 * beim Anbieter kennt nur den heutigen Schlüssel.
	 *
	 * @param list<string> $old
	 */
	private function keepAppData(array $old): void {
		$prefix = $this->database->prefix;
		$numbers = array_flip(array_column($this->state['tables'], 'name'));
		if (!isset($numbers['rde_nca_backup'], $numbers['appconfig']) || !in_array($prefix . 'rde_nca_backup', $old, true) || !in_array($prefix . 'appconfig', $old, true)) {
			return;
		}
		$where = " WHERE appid = '" . self::APP . "' AND configkey NOT IN ('installed_version', 'enabled', 'types')";
		if ((int)$this->database->rows('SELECT COUNT(*) FROM ' . Database::quote($prefix . 'appconfig') . $where . " AND configkey = 'backup_password'")[0][0] === 0) {
			return;
		}
		$pdo = $this->database->pdo;
		$pdo->beginTransaction();
		foreach (['rde_nca_backup' => '', 'appconfig' => $where] as $table => $condition) {
			$from = Database::quote($prefix . $table);
			$to = self::name(self::NEW, $numbers[$table]);
			$columns = implode(', ', array_map(Database::quote(...), array_intersect(
				array_column($this->database->rows("SHOW COLUMNS FROM $from"), 0),
				array_column($this->database->rows("SHOW COLUMNS FROM $to"), 0),
			)));
			$pdo->exec("DELETE FROM $to$condition");
			$pdo->exec("INSERT INTO $to ($columns) SELECT $columns FROM $from$condition");
		}
		$pdo->commit();
		$this->recount(['rde_nca_backup', 'appconfig']);
	}

	/** Jede Sicherung enthält sich selbst als „läuft“. Ohne das hier würde die App sie als abgebrochen melden. */
	private function forgetRunning(): void {
		$number = array_search('rde_nca_backup', array_column($this->state['tables'], 'name'), true);
		if ($number !== false) {
			$this->database->pdo->exec('DELETE FROM ' . self::name(self::NEW, $number) . " WHERE status = 'running'");
			$this->recount(['rde_nca_backup']);
		}
	}

	/** Hält die geänderten Zeilenzahlen fest. */
	private function recount(array $names): void {
		$tables = $this->state['tables'];
		foreach ($tables as $i => $table) {
			if (in_array($table['name'], $names, true)) {
				$tables[$i]['rows'] = (int)$this->database->rows('SELECT COUNT(*) FROM ' . self::name(self::NEW, $i))[0][0];
			}
		}
		$this->save(['tables' => $tables] + $this->state);
	}

	/** @return list<string> */
	private function leftovers(string $prefix): array {
		return array_column($this->database->rows(
			'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND LEFT(table_name, ?) = ?',
			[strlen($prefix), $prefix],
		), 0);
	}

	private function drop(string $prefix): void {
		$this->database->pdo->exec('SET SESSION foreign_key_checks = 0');
		foreach ($this->leftovers($prefix) as $table) {
			$this->database->pdo->exec('DROP TABLE ' . Database::quote($table));
		}
	}

	private function expect(string $phase): void {
		if (($this->state['phase'] ?? null) !== $phase) {
			throw new BackupException('Dieser Schritt ist jetzt nicht möglich.');
		}
	}

	/** Nummern statt Namen, damit die vorläufigen Namen nie zu lang werden. */
	private static function name(string $prefix, int $number): string {
		return sprintf('`%s%04d`', $prefix, $number);
	}

	/** @param array<string, mixed> $state */
	private function save(array $state): void {
		$directory = dirname($this->stateFile);
		if (!is_dir($directory) && !@mkdir($directory, 0700, true)) {
			throw new BackupException('Der Ordner für den Stand der Wiederherstellung konnte nicht angelegt werden.');
		}
		$temporary = $this->stateFile . '.neu';
		if (@file_put_contents($temporary, json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)) === false || !chmod($temporary, 0600) || !rename($temporary, $this->stateFile)) {
			throw new BackupException('Der Stand der Wiederherstellung konnte nicht gespeichert werden.');
		}
		$this->state = $state;
	}

	private function clear(): void {
		if (is_file($this->stateFile) && !unlink($this->stateFile)) {
			throw new BackupException('Der Stand der Wiederherstellung konnte nicht gelöscht werden.');
		}
		$this->state = null;
	}
}
