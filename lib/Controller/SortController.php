<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Controller;

use OCA\RdeNextcloudAdministration\AppInfo\Application;
use OCA\RdeNextcloudAdministration\Attribute\SortAccountRequired;
use OCA\RdeNextcloudAdministration\Service\SortService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

final class SortController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly SortService $sort,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/sort/inboxes')]
	public function inboxes(): JSONResponse {
		return new JSONResponse($this->sort->inboxes());
	}

	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/sort/files')]
	public function files(?int $inbox = null): JSONResponse {
		return new JSONResponse($this->sort->files($inbox));
	}

	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/sort/files/{id}/content', requirements: ['id' => '\d+'])]
	public function content(int $id): Response {
		$response = new FileDisplayResponse($this->sort->inboxFile($id), Http::STATUS_OK, [
			'Content-Type' => 'application/pdf',
			'X-Content-Type-Options' => 'nosniff',
		]);
		$response->cacheFor(0);
		return $response;
	}

	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/sort/files/{id}/tags', requirements: ['id' => '\d+'])]
	public function fileTags(int $id): JSONResponse {
		return new JSONResponse($this->sort->fileTags($id));
	}

	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/sort/tags')]
	public function tags(): JSONResponse {
		return new JSONResponse($this->sort->availableTags());
	}

	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/sort/folders')]
	public function folders(): JSONResponse {
		return new JSONResponse($this->sort->folders());
	}

	/**
	 * @param string[] $tags IDs vorhandener Tags
	 * @param string[] $newTags Namen neuer Tags
	 */
	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/sort/files/{id}', requirements: ['id' => '\d+'])]
	public function sort(int $id, string $version, string $name, int $folder, string $newFolder = '', array $tags = [], array $newTags = [], bool $number = false): JSONResponse {
		$strings = static fn (array $values): array => array_values(array_unique(array_map(strval(...), array_filter($values, is_scalar(...)))));
		return new JSONResponse($this->sort->sort($id, $version, $name, $folder, $newFolder, $strings($tags), $strings($newTags), $number));
	}

	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/sort/history')]
	public function history(?int $before = null): JSONResponse {
		return new JSONResponse($this->sort->history($before));
	}

	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/sort/history/{id}/undo', requirements: ['id' => '\d+'])]
	public function undo(int $id, bool $acceptMoved = false, bool $number = false): JSONResponse {
		return new JSONResponse($this->sort->undo($id, $acceptMoved, $number));
	}

	#[NoAdminRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'POST', url: '/api/sort/history/{id}/tags', requirements: ['id' => '\d+'])]
	public function retryTags(int $id): JSONResponse {
		return new JSONResponse($this->sort->retryTags($id));
	}
}
