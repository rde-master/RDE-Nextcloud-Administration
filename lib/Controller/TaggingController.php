<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Controller;

use OCA\RdeNextcloudAdministration\AppInfo\Application;
use OCA\RdeNextcloudAdministration\Attribute\SortAccountRequired;
use OCA\RdeNextcloudAdministration\Service\TaggingService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

final class TaggingController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly TaggingService $tagging,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/tagging/files')]
	public function files(int $folder, bool $recursive = true): JSONResponse {
		return new JSONResponse($this->tagging->untagged($folder, $recursive));
	}

	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/tagging/files/{id}/content', requirements: ['id' => '\d+'])]
	public function content(int $id): Response {
		$response = new FileDisplayResponse($this->tagging->file($id), Http::STATUS_OK, [
			'Content-Type' => 'application/pdf',
			'X-Content-Type-Options' => 'nosniff',
		]);
		$response->cacheFor(0);
		return $response;
	}

	/**
	 * @param int[] $files
	 * @param string[] $tags IDs vorhandener Tags
	 * @param string[] $newTags Namen neuer Tags
	 */
	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/tagging')]
	public function tag(array $files, array $tags = [], array $newTags = []): JSONResponse {
		return new JSONResponse($this->tagging->tag(self::ids($files), self::strings($tags), self::strings($newTags)));
	}

	/**
	 * @param int[] $files
	 * @param string[] $tags
	 */
	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/tagging/undo')]
	public function untag(array $files, array $tags): JSONResponse {
		return new JSONResponse($this->tagging->untag(self::ids($files), self::strings($tags)));
	}

	/** @return list<int> */
	private static function ids(array $values): array {
		return array_values(array_unique(array_map(intval(...), array_filter($values, is_numeric(...)))));
	}

	/** @return list<string> */
	private static function strings(array $values): array {
		return array_values(array_unique(array_map(strval(...), array_filter($values, is_scalar(...)))));
	}
}
