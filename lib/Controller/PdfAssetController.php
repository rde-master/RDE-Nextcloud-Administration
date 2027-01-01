<?php

declare(strict_types=1);

namespace OCA\RdeNextcloudAdministration\Controller;

use OCA\RdeNextcloudAdministration\AppInfo\Application;
use OCA\RdeNextcloudAdministration\Attribute\SortAccountRequired;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\NotFoundResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/**
 * Schriften und Zeichentabellen für pdf.js. Nextclouds .htaccess liefert
 * Dateien mit diesen Endungen nicht direkt aus.
 */
final class PdfAssetController extends Controller {
	public function __construct(IRequest $request) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[SortAccountRequired]
	#[FrontpageRoute(verb: 'GET', url: '/pdfjs/{folder}/{file}', requirements: [
		'folder' => 'cmaps|standard_fonts|iccs',
		'file' => '[A-Za-z0-9_-]+\.(bcmap|pfb|ttf|icc)',
	])]
	public function get(string $folder, string $file): Response {
		$path = dirname(__DIR__, 2) . '/js/pdfjs/' . $folder . '/' . $file;
		$content = is_file($path) ? file_get_contents($path) : false;
		if ($content === false) {
			return new NotFoundResponse();
		}
		$response = new DataDisplayResponse($content, Http::STATUS_OK, ['Content-Type' => 'application/octet-stream']);
		$response->cacheFor(86400);
		return $response;
	}
}
