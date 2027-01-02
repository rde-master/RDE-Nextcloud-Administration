<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Service;

use OCA\RdeNextcloudAdministration\Db\SortEntry;
use OCA\RdeNextcloudAdministration\Db\SortEntryMapper;
use OCA\RdeNextcloudAdministration\Exception\SortException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IFilenameValidator;
use OCP\Files\InvalidPathException;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use Psr\Log\LoggerInterface;

/** Sortieren, Rückgängig und Verlauf für das angemeldete Sortierkonto. Überschreibt und löscht nie Dateien. */
class SortService {
	private const PAGE = 50;

	public function __construct(
		private readonly IRootFolder $root,
		private readonly IUserSession $session,
		private readonly SettingsService $settings,
		private readonly TagService $tags,
		private readonly SortEntryMapper $entries,
		private readonly IFilenameValidator $filenames,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	/** @return list<array{id: int, path: ?string, count: int}> path ist null, wenn der Ordner fehlt */
	public function inboxes(): array {
		$result = [];
		foreach ($this->settings->getInboxes() as $id) {
			$folder = $this->folder($id);
			$result[] = [
				'id' => $id,
				'path' => $folder === null ? null : $this->path($folder),
				'count' => $folder === null ? 0 : count($this->pdfs($folder)),
			];
		}
		return $result;
	}

	/** @return list<array<string, mixed>> älteste zuerst */
	public function files(?int $inboxId): array {
		$files = [];
		foreach ($this->settings->getInboxes() as $id) {
			if ($inboxId !== null && $inboxId !== $id) {
				continue;
			}
			$folder = $this->folder($id);
			foreach ($folder === null ? [] : $this->pdfs($folder) as $file) {
				$files[$file->getId()] = [
					'id' => $file->getId(),
					'inboxId' => $id,
					'name' => pathinfo($file->getName(), PATHINFO_FILENAME),
					'extension' => pathinfo($file->getName(), PATHINFO_EXTENSION),
					'version' => $this->version($file),
					'mtime' => $file->getMTime(),
					'size' => $file->getSize(),
				];
			}
		}
		$files = array_values($files);
		usort($files, static fn (array $a, array $b): int => [$a['mtime'], $a['name'], $a['id']] <=> [$b['mtime'], $b['name'], $b['id']]);
		return $files;
	}

	/** @throws SortException */
	public function inboxFile(int $fileId): File {
		$file = $this->home()->getFirstNodeById($fileId);
		if (!$file instanceof File || !self::isPdf($file) || !in_array($file->getParent()->getId(), $this->settings->getInboxes(), true)) {
			throw new SortException(SortException::GONE, 'Die Datei liegt nicht mehr im Eingang.');
		}
		return $file;
	}

	/** @return list<array{id: string, name: string}> */
	public function fileTags(int $fileId): array {
		return $this->tags->ofFile($this->inboxFile($fileId)->getId(), $this->user());
	}

	/** @return array{tags: list<array{id: string, name: string}>, mayCreate: bool} */
	public function availableTags(): array {
		return $this->tags->available($this->user());
	}

	/** @return list<array{id: int, path: string}> Ordner, in die das Konto schreiben darf */
	public function folders(): array {
		return $this->foldersOf($this->home());
	}

	/** @return list<array{id: int, path: string}> */
	public function foldersOfAccount(string $userId): array {
		return $this->foldersOf($this->root->getUserFolder($userId));
	}

	/**
	 * @param list<string> $tagIds
	 * @param list<string> $newTags
	 * @throws SortException
	 */
	public function sort(int $fileId, string $version, string $name, int $folderId, string $newFolder, array $tagIds, array $newTags, bool $number): SortEntry {
		// Bricht der Browser ab, soll der Vorgang trotzdem samt Verlauf zu Ende laufen.
		ignore_user_abort(true);

		$file = $this->inboxFile($fileId);
		if ($this->version($file) !== $version) {
			throw new SortException(SortException::CHANGED, 'Die Datei wurde inzwischen geändert. Bitte noch einmal ansehen.');
		}
		$filename = $name . '.' . pathinfo($file->getName(), PATHINFO_EXTENSION);
		$this->checkName($name, $filename);
		foreach ($newTags as $tag) {
			$error = $this->tags->nameError($tag);
			if ($error !== null) {
				throw new SortException(SortException::INVALID, $error);
			}
		}

		$target = $this->folder($folderId);
		if ($target === null) {
			throw new SortException(SortException::GONE, 'Den Zielordner gibt es nicht mehr.');
		}
		$createFolder = false;
		if ($newFolder !== '') {
			$this->checkName($newFolder, $newFolder);
			if (!$target->nodeExists($newFolder)) {
				$createFolder = true;
			} else {
				$target = $target->get($newFolder);
				if (!$target instanceof Folder) {
					throw new SortException(SortException::INVALID, 'Im Zielordner gibt es schon eine Datei mit dem Namen des neuen Ordners.');
				}
			}
		}
		if (!$target->isCreatable()) {
			throw new SortException(SortException::FORBIDDEN, 'In diesen Ordner darf das Konto nicht schreiben.');
		}
		if (!$file->isDeletable() && !$file->isUpdateable()) {
			throw new SortException(SortException::FORBIDDEN, 'Diese Datei darf das Konto nicht verschieben.');
		}
		if (!$createFolder) {
			if ($target->getPath() . '/' . $filename === $file->getPath()) {
				throw new SortException(SortException::INVALID, 'Die Datei liegt schon unter diesem Namen in diesem Ordner.');
			}
			$filename = $this->freeName($target, $filename, $number);
		}

		// Der Verlauf entsteht vor dem Verschieben. So lässt sich der Vorgang auch nach einem Abbruch zurücknehmen.
		$entry = new SortEntry();
		$entry->setUserId($this->user()->getUID());
		$entry->setFileId($file->getId());
		$entry->setOldFolderId($file->getParent()->getId());
		$entry->setOldPath($this->path($file));
		$entry->setNewPath(rtrim($this->path($target), '/') . ($createFolder ? '/' . $newFolder : '') . '/' . $filename);
		$entry->setCreatedAt($this->time->getTime());
		$entry->recordTags(['added' => [], 'removed' => [], 'failed' => []]);
		$entry = $this->entries->insert($entry);

		$created = null;
		try {
			if ($createFolder) {
				$created = $target = $target->newFolder($newFolder);
				$entry->setCreatedFolderId($created->getId());
			}
			$moved = $this->move($file, $target, $filename);
		} catch (\Throwable $e) {
			if ($created !== null) {
				$this->deleteIfEmpty($created);
			}
			$this->entries->delete($entry);
			throw $this->failed($e);
		}

		// Ab hier liegt die Datei am neuen Ort. Was jetzt scheitert, macht das nicht ungeschehen.
		// Zwischen zwei Speichern kann sich die Datei-ID geändert haben.
		$entry->setFileId($moved->getId());
		$entry->recordTags($this->tags->replace($moved->getId(), $tagIds, $newTags, $this->user()));
		return $this->entries->update($entry);
	}

	/** Versucht die Tags noch einmal, die beim Sortieren gescheitert sind. */
	public function retryTags(int $entryId): SortEntry {
		$entry = $this->activeEntry($entryId);
		$this->sortedFile($entry);
		$added = $entry->added();
		$failed = [];
		foreach ($entry->failed() as $tag) {
			try {
				if ($tag['id'] === '') {
					$tag['id'] = (string)$this->tags->findOrCreate($tag['name'], $this->user())->getId();
				}
				$ok = $this->tags->assign($entry->getFileId(), $tag['id'], $this->user());
			} catch (\Throwable $e) {
				$this->logger->warning('Tag wurde auch im zweiten Versuch nicht gesetzt', ['exception' => $e]);
				$ok = false;
			}
			$ok ? $added[] = $tag : $failed[] = $tag;
		}
		$entry->recordTags(['added' => $added, 'removed' => $entry->removed(), 'failed' => $failed]);
		return $this->entries->update($entry);
	}

	/**
	 * @param bool $acceptMoved auch zurücknehmen, wenn die Datei inzwischen woanders liegt
	 * @param bool $number eine Nummer anhängen, wenn der alte Name belegt ist
	 * @return array{entry: SortEntry, fileId: int, path: string, warnings: list<string>}
	 * @throws SortException
	 */
	public function undo(int $entryId, bool $acceptMoved, bool $number): array {
		ignore_user_abort(true);
		$entry = $this->activeEntry($entryId);
		$file = $this->sortedFile($entry);
		if (!$acceptMoved && $this->path($file) !== $entry->getNewPath()) {
			throw new SortException(SortException::MOVED, 'Die Datei wurde inzwischen verschoben oder umbenannt.', ['path' => $this->path($file)]);
		}
		$target = $this->folder($entry->getOldFolderId());
		if ($target === null) {
			throw new SortException(SortException::GONE, 'Den ursprünglichen Ordner gibt es nicht mehr.');
		}
		$oldName = basename($entry->getOldPath());
		if ($target->getPath() . '/' . $oldName !== $file->getPath()) {
			$oldName = $this->freeName($target, $oldName, $number);
			try {
				$file = $this->move($file, $target, $oldName);
			} catch (\Throwable $e) {
				throw $this->failed($e);
			}
		}

		$warnings = [];
		foreach ($entry->added() as $tag) {
			if (!$this->tags->unassign($file->getId(), $tag['id'])) {
				$warnings[] = 'Der Tag „' . $tag['name'] . '“ konnte nicht entfernt werden.';
			}
		}
		foreach ($entry->removed() as $tag) {
			if (!$this->tags->assign($file->getId(), $tag['id'], $this->user())) {
				$warnings[] = 'Der Tag „' . $tag['name'] . '“ konnte nicht wieder gesetzt werden.';
			}
		}
		if ($entry->getCreatedFolderId() !== null) {
			$folder = $this->folder($entry->getCreatedFolderId());
			if ($folder !== null) {
				$this->deleteIfEmpty($folder);
			}
		}
		$entry->setFileId($file->getId());
		$entry->setUndoneAt($this->time->getTime());
		return ['entry' => $this->entries->update($entry), 'fileId' => $file->getId(), 'path' => $this->path($file), 'warnings' => $warnings];
	}

	/** @return array{entries: list<SortEntry>, more: bool} */
	public function history(?int $before): array {
		$entries = $this->entries->page($this->user()->getUID(), self::PAGE + 1, $before);
		return ['entries' => array_slice($entries, 0, self::PAGE), 'more' => count($entries) > self::PAGE];
	}

	/** Verschieben und Umbenennen in einem Schritt. */
	private function move(File $file, Folder $target, string $name): Node {
		// Node::move würde eine vorhandene Datei ersetzen, deshalb direkt davor noch einmal prüfen.
		if ($target->nodeExists($name)) {
			throw $this->exists($target, $name);
		}
		return $file->move($target->getPath() . '/' . $name);
	}

	private function freeName(Folder $target, string $name, bool $number): string {
		if (!$target->nodeExists($name)) {
			return $name;
		}
		if (!$number) {
			throw $this->exists($target, $name);
		}
		return $target->getNonExistingName($name);
	}

	private function exists(Folder $target, string $name): SortException {
		return new SortException(SortException::EXISTS, 'Im Ordner gibt es schon „' . $name . '“.', ['suggestion' => $target->getNonExistingName($name)]);
	}

	private function failed(\Throwable $e): SortException {
		if ($e instanceof SortException) {
			return $e;
		}
		$this->logger->error('Verschieben ist fehlgeschlagen', ['exception' => $e]);
		return new SortException(SortException::FAILED, $e instanceof LockedException
			? 'Die Datei wird gerade verwendet. Bitte gleich noch einmal versuchen.'
			: 'Die Datei konnte nicht verschoben werden. Sie liegt unverändert am alten Ort.', [], $e);
	}

	private function checkName(string $name, string $filename): void {
		try {
			if (trim($name) === '') {
				throw new InvalidPathException('Der Name darf nicht leer sein.');
			}
			if (trim($name) !== $name) {
				throw new InvalidPathException('Der Name darf nicht mit einem Leerzeichen beginnen oder enden.');
			}
			$this->filenames->validateFilename($filename);
		} catch (InvalidPathException $e) {
			throw new SortException(SortException::INVALID, $e->getMessage() ?: 'Dieser Name ist nicht erlaubt.', [], $e);
		}
	}

	private function activeEntry(int $id): SortEntry {
		try {
			$entry = $this->entries->find($id, $this->user()->getUID());
		} catch (DoesNotExistException $e) {
			throw new SortException(SortException::GONE, 'Diesen Vorgang gibt es nicht.', [], $e);
		}
		if ($entry->getUndoneAt() !== null) {
			throw new SortException(SortException::INVALID, 'Dieser Vorgang ist schon zurückgenommen.');
		}
		return $entry;
	}

	private function sortedFile(SortEntry $entry): File {
		$file = $this->home()->getFirstNodeById($entry->getFileId());
		if (!$file instanceof File) {
			throw new SortException(SortException::GONE, 'Die Datei gibt es nicht mehr.');
		}
		return $file;
	}

	private function deleteIfEmpty(Folder $folder): void {
		try {
			if ($folder->getDirectoryListing() === []) {
				$folder->delete();
			}
		} catch (\Throwable $e) {
			$this->logger->warning('Leerer Ordner wurde nicht gelöscht', ['exception' => $e]);
		}
	}

	/** @return list<File> */
	private function pdfs(Folder $folder): array {
		return array_values(array_filter($folder->getDirectoryListing(), fn (Node $node): bool => $node instanceof File && self::isPdf($node)));
	}

	/** Der ETag allein genügt nicht: Er bleibt bei zwei Änderungen in derselben Sekunde oft gleich. */
	private function version(File $file): string {
		return $file->getEtag() . '-' . $file->getSize() . '-' . $file->getMTime();
	}

	/** „._Name.pdf“ legt macOS als Beiwerk neben die eigentliche Datei. Das ist kein PDF und wird ausgeblendet. */
	public static function isPdf(File $file): bool {
		return !str_starts_with($file->getName(), '._') && strtolower(pathinfo($file->getName(), PATHINFO_EXTENSION)) === 'pdf';
	}

	/** @return list<array{id: int, path: string}> */
	private function foldersOf(Folder $home): array {
		$folders = [['id' => $home->getId(), 'path' => '/']];
		foreach ($home->searchByMime('httpd/unix-directory') as $folder) {
			if ($folder instanceof Folder && $folder->isCreatable() && $folder->getId() !== $home->getId()) {
				$folders[] = ['id' => $folder->getId(), 'path' => (string)$home->getRelativePath($folder->getPath())];
			}
		}
		usort($folders, static fn (array $a, array $b): int => strnatcasecmp($a['path'], $b['path']));
		return $folders;
	}

	private function folder(int $id): ?Folder {
		$home = $this->home();
		if ($id === $home->getId()) {
			return $home;
		}
		$node = $home->getFirstNodeById($id);
		return $node instanceof Folder ? $node : null;
	}

	private function path(Node $node): string {
		return (string)$this->home()->getRelativePath($node->getPath());
	}

	private function home(): Folder {
		return $this->root->getUserFolder($this->user()->getUID());
	}

	private function user(): IUser {
		return $this->session->getUser() ?? throw new \LogicException('Kein Konto angemeldet.');
	}
}
