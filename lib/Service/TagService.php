<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Service;

use OCA\RdeNextcloudAdministration\Exception\SortException;
use OCP\IUser;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use OCP\SystemTag\TagAlreadyExistsException;
use Psr\Log\LoggerInterface;

/** Nextcloud-Tags aus Sicht eines Kontos. Für das Konto unsichtbare Tags bleiben immer unberührt. */
class TagService {
	private const FILES = 'files';
	private const MAX_BYTES = 64;

	public function __construct(
		private readonly ISystemTagManager $manager,
		private readonly ISystemTagObjectMapper $mapper,
		private readonly LoggerInterface $logger,
	) {
	}

	/** @return array{tags: list<array{id: string, name: string}>, mayCreate: bool} */
	public function available(IUser $user): array {
		$tags = array_filter($this->manager->getAllTags(true), fn (ISystemTag $tag): bool => $this->manager->canUserAssignTag($tag, $user));
		$tags = array_map(self::describe(...), array_values($tags));
		usort($tags, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
		return ['tags' => $tags, 'mayCreate' => $this->manager->canUserCreateTag($user)];
	}

	/** @return list<array{id: string, name: string}> Tags der Datei, die das Konto ändern darf */
	public function ofFile(int $fileId, IUser $user): array {
		$ids = $this->mapper->getTagIdsForObjects([(string)$fileId], self::FILES)[(string)$fileId] ?? [];
		if ($ids === []) {
			return [];
		}
		$tags = array_filter($this->manager->getTagsByIds($ids), fn (ISystemTag $tag): bool => $this->manager->canUserAssignTag($tag, $user));
		return array_map(self::describe(...), array_values($tags));
	}

	/**
	 * Dateien ohne Tags. Tags, die das Konto nicht sehen kann, zählen nicht mit.
	 *
	 * @param list<int> $fileIds
	 * @return list<int>
	 */
	public function untagged(array $fileIds, IUser $user): array {
		$visible = [];
		foreach ($this->manager->getAllTags() as $tag) {
			if ($this->manager->canUserSeeTag($tag, $user)) {
				$visible[] = (string)$tag->getId();
			}
		}
		$found = $this->mapper->getTagIdsForObjects(array_map(strval(...), $fileIds), self::FILES);
		return array_values(array_filter($fileIds, static fn (int $id): bool => array_intersect($found[$id] ?? [], $visible) === []));
	}

	/**
	 * Vorhandene und neue Tags, die das Konto vergeben darf.
	 *
	 * @param list<string> $ids
	 * @param list<string> $names
	 * @return list<array{id: string, name: string}>
	 * @throws SortException
	 */
	public function resolve(array $ids, array $names, IUser $user): array {
		$tags = [];
		try {
			foreach ($ids === [] ? [] : $this->manager->getTagsByIds($ids, $user) as $tag) {
				if (!$this->manager->canUserAssignTag($tag, $user)) {
					throw new SortException(SortException::FORBIDDEN, 'Den Tag „' . $tag->getName() . '“ darf dieses Konto nicht vergeben.');
				}
				$tags[(string)$tag->getId()] = self::describe($tag);
			}
			foreach ($names as $name) {
				$tag = self::describe($this->findOrCreate($name, $user));
				$tags[$tag['id']] = $tag;
			}
		} catch (SortException $e) {
			throw $e;
		} catch (\Throwable $e) {
			$this->logger->warning('Tags sind nicht verfügbar', ['exception' => $e]);
			throw new SortException(SortException::INVALID, 'Einen dieser Tags gibt es nicht, oder er ließ sich nicht anlegen.', [], $e);
		}
		return array_values($tags);
	}

	/** Liefert eine Erklärung, wenn der Name nicht geht, sonst null. */
	public function nameError(string $name): ?string {
		return match (true) {
			trim($name) === '' => 'Ein Tag braucht einen Namen.',
			strlen($name) > self::MAX_BYTES => 'Der Tag „' . $name . '“ ist zu lang.',
			default => null,
		};
	}

	/**
	 * Setzt genau die gewünschten Tags. Jeder Tag wird einzeln behandelt, damit
	 * ein Fehler die übrigen nicht aufhält.
	 *
	 * @param list<string> $ids vorhandene Tags
	 * @param list<string> $names neu anzulegende Tags
	 * @return array{added: list<array{id: string, name: string}>, removed: list<array{id: string, name: string}>, failed: list<array{id: string, name: string}>}
	 */
	public function replace(int $fileId, array $ids, array $names, IUser $user): array {
		$result = ['added' => [], 'removed' => [], 'failed' => []];
		try {
			$current = array_column($this->ofFile($fileId, $user), null, 'id');
		} catch (\Throwable $e) {
			$this->logger->error('Tags einer Datei sind nicht lesbar', ['exception' => $e]);
			$current = [];
		}

		$wanted = [];
		foreach ($names as $name) {
			try {
				$tag = self::describe($this->findOrCreate($name, $user));
				$wanted[$tag['id']] = $tag;
			} catch (\Throwable $e) {
				$this->logger->warning('Tag wurde nicht angelegt', ['exception' => $e]);
				$result['failed'][] = ['id' => '', 'name' => $name];
			}
		}
		foreach ($ids as $id) {
			$wanted[$id] ??= ['id' => $id, 'name' => $current[$id]['name'] ?? $this->nameOf($id)];
		}

		foreach (array_diff_key($wanted, $current) as $tag) {
			$result[$this->assign($fileId, $tag['id'], $user) ? 'added' : 'failed'][] = $tag;
		}
		foreach (array_diff_key($current, $wanted) as $tag) {
			if ($this->unassign($fileId, $tag['id'])) {
				$result['removed'][] = $tag;
			}
		}
		return $result;
	}

	public function assign(int $fileId, string $tagId, IUser $user): bool {
		try {
			$tag = array_values($this->manager->getTagsByIds([$tagId], $user))[0] ?? null;
			if ($tag === null || !$this->manager->canUserAssignTag($tag, $user)) {
				return false;
			}
			$this->mapper->assignTags((string)$fileId, self::FILES, [$tagId]);
			return true;
		} catch (\Throwable $e) {
			$this->logger->warning('Tag wurde nicht gesetzt', ['exception' => $e]);
			return false;
		}
	}

	public function unassign(int $fileId, string $tagId): bool {
		try {
			$this->mapper->unassignTags((string)$fileId, self::FILES, [$tagId]);
			return true;
		} catch (\Throwable $e) {
			$this->logger->warning('Tag wurde nicht entfernt', ['exception' => $e]);
			return false;
		}
	}

	/** Nextcloud vergleicht Tag-Namen ohne Groß- und Kleinschreibung. */
	public function findOrCreate(string $name, IUser $user): ISystemTag {
		return $this->find($name, $user) ?? $this->create($name, $user);
	}

	private function create(string $name, IUser $user): ISystemTag {
		try {
			return $this->manager->createTag($name, true, true, $user);
		} catch (TagAlreadyExistsException $e) {
			// Gleichzeitig angelegt oder von Nextcloud beim Bereinigen angeglichen.
			return $this->find($name, $user) ?? throw $e;
		}
	}

	private function find(string $name, IUser $user): ?ISystemTag {
		foreach ($this->manager->getAllTags(true, $name) as $tag) {
			if (mb_strtolower($tag->getName()) === mb_strtolower(trim($name)) && $this->manager->canUserAssignTag($tag, $user)) {
				return $tag;
			}
		}
		return null;
	}

	private function nameOf(string $id): string {
		try {
			return array_values($this->manager->getTagsByIds([$id]))[0]->getName();
		} catch (\Throwable) {
			return 'Tag ' . $id;
		}
	}

	private static function describe(ISystemTag $tag): array {
		return ['id' => (string)$tag->getId(), 'name' => $tag->getName()];
	}
}
