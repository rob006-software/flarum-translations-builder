<?php

/*
 * This file is part of the flarum-translations-builder.
 *
 * Copyright (c) 2026 Robert Korulczyk <robert@korulczyk.pl>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

declare(strict_types=1);

namespace app\components;

use app\components\extensions\exceptions\ForgejoApiException;
use app\helpers\HttpClient;
use mindplay\readable;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Yii;
use yii\base\Component;
use yii\base\InvalidArgumentException;
use function array_merge;
use function count;
use function explode;
use function in_array;
use function preg_match;
use function preg_quote;
use function rawurlencode;
use function strpos;
use function strtolower;
use function substr;
use function trim;

/**
 * Client for Forgejo (and Gitea) installations, like Codeberg.
 *
 * Only installations listed in `$domains` are supported.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
final class ForgejoApi extends Component implements GitHostingApi {

	/** @var string[] Domains of supported Forgejo installations (lowercase). */
	public $domains = [
		'codeberg.org',
		'linkrobins.com',
	];
	/** @var int Should not exceed `max_response_items` of the installation (50 by default). */
	public $pageSize = 50;

	private $_client;

	public function isSupportedRepository(string $repositoryUrl): bool {
		return $this->parseRepositoryUrl($repositoryUrl) !== null;
	}

	public function normalizeRepositoryUrl(string $repositoryUrl): string {
		[$domain, $owner, $repoName, $suffix] = $this->explodeRepoUrl($repositoryUrl);
		return "https://$domain/$owner/$repoName$suffix";
	}

	public function getTags(string $repoUrl): array {
		return Yii::$app->arrayCache->getOrSet(__METHOD__ . '#' . $repoUrl, function () use ($repoUrl) {
			$apiUrl = $this->getApiUrl($repoUrl, 'tags');
			try {
				$tags = [];
				$page = 1;
				do {
					$response = $this->getClient()->request('GET', $apiUrl, [
						'query' => ['limit' => $this->pageSize, 'page' => $page],
					]);
					$tags[] = $response->toArray();
					$page++;
				} while (strpos($response->getHeaders()['link'][0] ?? '', 'rel="next"') !== false);

				return array_merge(...$tags);
			} catch (HttpExceptionInterface $exception) {
				throw new ForgejoApiException(
					"Unable to get Forgejo API data for $apiUrl.",
					$exception->getCode(),
					$exception
				);
			}
		});
	}

	public function findTagsForCommit(string $repositoryUrl, string $commitHash): array {
		$tags = [];
		foreach ($this->getTags($repositoryUrl) as $tag) {
			if ($tag['commit']['sha'] === $commitHash) {
				$tags[] = $tag['name'];
			}
		}

		return $tags;
	}

	public function generateRawUrl(string $repositoryUrl, string $file, string $ref): string {
		[$domain, $owner, $repoName] = $this->explodeRepoUrl($repositoryUrl);
		// Short format redirects to `raw/branch/`, `raw/tag/` or `raw/commit/`, so we don't need to know type of ref.
		return "https://$domain/$owner/$repoName/raw/$ref/$file";
	}

	public function parseRawUrl(string $url): ?array {
		foreach ($this->domains as $domain) {
			$pattern = '/^https:\/\/' . preg_quote($domain, '/') . '\/([^\/]+\/[^\/]+)\/raw\/([^\/]+)\/(.+)$/i';
			if (preg_match($pattern, $url, $matches)) {
				return [
					'repository' => "https://$domain/{$matches[1]}",
					'branch' => $matches[2],
					'file' => $matches[3],
				];
			}
		}

		return null;
	}

	public function listDirectoryFiles(string $repositoryUrl, string $path, string $ref): array {
		$apiUrl = $this->getApiUrl($repositoryUrl, 'contents/' . trim($path, '/'));
		try {
			$items = $this->getClient()->request('GET', $apiUrl, ['query' => ['ref' => $ref]])->toArray();
		} catch (HttpExceptionInterface $exception) {
			throw new ForgejoApiException(
				"Unable to list Forgejo directory $apiUrl: {$exception->getMessage()}",
				$exception->getCode(),
				$exception
			);
		}

		$files = [];
		foreach ($items as $item) {
			if (($item['type'] ?? null) === 'file') {
				$files[] = $item['name'];
			}
		}

		return $files;
	}

	/**
	 * @return string[] Domain, owner, repository name and optional `.git` suffix.
	 */
	public function explodeRepoUrl(string $repoUrl): array {
		$parsed = $this->parseRepositoryUrl($repoUrl);
		if ($parsed === null) {
			throw new InvalidArgumentException('Invalid Forgejo repo URL: ' . readable::value($repoUrl) . '.');
		}

		return $parsed;
	}

	private function parseRepositoryUrl(string $repoUrl): ?array {
		if (!preg_match('/^(?:https:\/\/([^\/]+)\/|git@([^:\/]+):)(.+)$/i', $repoUrl, $matches)) {
			return null;
		}

		$domain = strtolower($matches[1] !== '' ? $matches[1] : $matches[2]);
		$path = $matches[3];
		if (!in_array($domain, $this->domains, true)) {
			return null;
		}

		$path = trim($path, '/');
		$suffix = '';
		if (substr($path, -4) === '.git') {
			$path = substr($path, 0, -4);
			$suffix = '.git';
		}
		$parts = explode('/', $path);
		if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
			return null;
		}

		return [$domain, $parts[0], $parts[1], $suffix];
	}

	private function getApiUrl(string $repoUrl, string $endpoint): string {
		[$domain, $owner, $repoName] = $this->explodeRepoUrl($repoUrl);
		return 'https://' . $domain . '/api/v1/repos/' . rawurlencode($owner) . '/' . rawurlencode($repoName) . '/' . $endpoint;
	}

	private function getClient(): HttpClientInterface {
		if ($this->_client === null) {
			$this->_client = HttpClient::create();
		}

		return $this->_client;
	}
}
