<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Service;

use OCA\RdeNextcloudAdministration\Exception\SortException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IUser;
use OCP\IUserSession;

/** PDFs ohne Tags finden und taggen, für das angemeldete Sortierkonto. Ändert nur Tags, nie Dateien. */
class TaggingService {
	/** Mehr zeigt die Oberfläche nicht auf einmal. */
	private const LIMIT = 500;
	/** Mehr Dateien nimmt ein Aufruf nicht an, damit er kurz bleibt. */
	public const BATCH = 50;

	public function __construct(
		private readonly IRootFolder $root,
		private readonly IUserSession $session,
		private readonly TagService $tags,
	) {
	}

	/**
	 * @return array{files: list<array{id: int, name: string, path: string, mtime: int}>, total: int}
	 * @throws SortException
	 */
	public function untagged(int $folderId, bool $recursive): array {
		$home = $this->home();
		$folder = $folderId === $home->getId() ? $home : $home->getFirstNodeById($folderId);
		if (!$folder instanceof Folder) {
			throw new SortException(SortException::GONE, 'Den Ordner gibt es nicht mehr.');
		}
		$files = [];
		foreach ($recursive ? $folder->searchByMime('application/pdf') : $folder->getDirectoryListing() as $node) {
			if ($this->isTaggable($node)) {
				$files[$node->getId()] = $node;
			}
		}
		$files = array_intersect_key($files, array_flip($this->tags->untagged(array_keys($files), $this->user())));
		$result = array_map(static fn (File $file): array => [
			'id' => $file->getId(),
			'name' => $file->getName(),
			'path' => (string)$home->getRelativePath($file->getPath()),
			'mtime' => $file->getMTime(),
		], array_values($files));
		usort($result, static fn (array $a, array $b): int => strnatcasecmp($a['path'], $b['path']));
		return ['files' => array_slice($result, 0, self::LIMIT), 'total' => count($result)];
	}

	/** @throws SortException */
	public function file(int $fileId): File {
		$file = $this->home()->getFirstNodeById($fileId);
		if (!$this->isTaggable($file)) {
			throw new SortException(SortException::GONE, 'Die Datei gibt es nicht mehr.');
		}
		return $file;
	}

	/**
	 * Taggt nur Dateien, die immer noch keinen Tag haben. So lässt sich der Vorgang durch Entfernen genau zurücknehmen.
	 *
	 * @param list<int> $fileIds
	 * @param list<string> $tagIds vorhandene Tags
	 * @param list<string> $newTags neu anzulegende Tags
	 * @return array{tags: list<array{id: string, name: string}>, done: list<int>, skipped: list<int>, failed: list<int>}
	 * @throws SortException
	 */
	public function tag(array $fileIds, array $tagIds, array $newTags): array {
		ignore_user_abort(true);
		$this->checkBatch($fileIds);
		foreach ($newTags as $name) {
			$error = $this->tags->nameError($name);
			if ($error !== null) {
				throw new SortException(SortException::INVALID, $error);
			}
		}
		$tags = $this->tags->resolve($tagIds, $newTags, $this->user());
		if ($tags === []) {
			throw new SortException(SortException::INVALID, 'Bitte mindestens einen Tag wählen.');
		}
		$result = ['tags' => $tags, 'done' => [], 'skipped' => [], 'failed' => []];
		$untagged = array_flip($this->tags->untagged($fileIds, $this->user()));
		foreach ($fileIds as $id) {
			if (!isset($untagged[$id])) {
				$result['skipped'][] = $id;
				continue;
			}
			$ok = $this->isTaggable($this->home()->getFirstNodeById($id));
			foreach ($ok ? $tags : [] as $tag) {
				$ok = $this->tags->assign($id, $tag['id'], $this->user()) && $ok;
			}
			if (!$ok) {
				// Alles oder nichts: Halb getaggt würde die Datei unbemerkt aus der Liste verschwinden.
				foreach ($tags as $tag) {
					$this->tags->unassign($id, $tag['id']);
				}
			}
			$result[$ok ? 'done' : 'failed'][] = $id;
		}
		return $result;
	}

	/**
	 * @param list<int> $fileIds
	 * @param list<string> $tagIds
	 * @return array{failed: list<int>}
	 * @throws SortException
	 */
	public function untag(array $fileIds, array $tagIds): array {
		ignore_user_abort(true);
		$this->checkBatch($fileIds);
		$tags = $this->tags->resolve($tagIds, [], $this->user());
		$failed = [];
		foreach ($fileIds as $id) {
			$ok = $this->isTaggable($this->home()->getFirstNodeById($id));
			foreach ($ok ? $tags : [] as $tag) {
				$ok = $this->tags->unassign($id, $tag['id']) && $ok;
			}
			if (!$ok) {
				$failed[] = $id;
			}
		}
		return ['failed' => $failed];
	}

	private function checkBatch(array $fileIds): void {
		if ($fileIds === [] || count($fileIds) > self::BATCH) {
			throw new SortException(SortException::INVALID, 'Bitte zwischen 1 und ' . self::BATCH . ' Dateien angeben.');
		}
	}

	/** Wie in „Dateien“: Taggen darf nur, wer die Datei ändern darf. */
	private function isTaggable(?Node $node): bool {
		return $node instanceof File && $node->isUpdateable() && strtolower(pathinfo($node->getName(), PATHINFO_EXTENSION)) === 'pdf';
	}

	private function home(): Folder {
		return $this->root->getUserFolder($this->user()->getUID());
	}

	private function user(): IUser {
		return $this->session->getUser() ?? throw new \LogicException('Kein Konto angemeldet.');
	}
}
