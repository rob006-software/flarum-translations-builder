<?php

/*
 * This file is part of the flarum-translations-builder.
 *
 * Copyright (c) 2020 Robert Korulczyk <robert@korulczyk.pl>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

declare(strict_types=1);

namespace app\components;

use app\components\extensions\exceptions\GitlabApiException;
use app\helpers\HttpClient;
use mindplay\readable;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Yii;
use yii\base\Component;
use yii\base\InvalidArgumentException;
use function array_merge;
use function in_array;
use function preg_match;
use function preg_quote;
use function strpos;
use function strtolower;
use function substr;
use function trim;
use function urlencode;

/**
 * Class GitlabApi.
 *
 * Only installations listed in `$domains` are supported.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
final class GitlabApi extends Component implements GitHostingApi {

	/** @var string[] Domains of supported GitLab installations (lowercase). */
	public $domains = [
		'gitlab.com',
	];

	private $_client;

	public function isSupportedRepository(string $repositoryUrl): bool {
		return $this->parseRepositoryUrl($repositoryUrl) !== null;
	}

	public function normalizeRepositoryUrl(string $repositoryUrl): string {
		[$domain, $path, $suffix] = $this->explodeRepoUrl($repositoryUrl);
		return "https://$domain/$path$suffix";
	}

	public function getTags(string $repoUrl): array {
		return Yii::$app->arrayCache->getOrSet(__METHOD__ . '#' . $repoUrl, function () use ($repoUrl) {
			$apiUrl = $this->getApiUrl($repoUrl, 'repository/tags');
			try {
				return $this->fetchAllPages($apiUrl, []);
			} catch (HttpExceptionInterface $exception) {
				throw new GitlabApiException(
					"Unable to get GitLab API data for $apiUrl.",
					$exception->getCode(),
					$exception
				);
			}
		});
	}

	public function findTagsForCommit(string $repositoryUrl, string $commitHash): array {
		$tags = [];
		foreach ($this->getTags($repositoryUrl) as $tag) {
			if ($tag['commit']['id'] === $commitHash) {
				$tags[] = $tag['name'];
			}
		}

		return $tags;
	}

	public function generateRawUrl(string $repositoryUrl, string $file, string $ref): string {
		[$domain, $path] = $this->explodeRepoUrl($repositoryUrl);
		return "https://$domain/$path/raw/$ref/$file";
	}

	public function parseRawUrl(string $url): ?array {
		foreach ($this->domains as $domain) {
			// GitLab projects may be nested in subgroups, so path may have more than 2 segments
			$pattern = '/^https:\/\/' . preg_quote($domain, '/') . '\/([^\/]+(?:\/[^\/]+)+?)\/(?:-\/)?raw\/([^\/]+)\/(.+)$/i';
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
		$apiUrl = $this->getApiUrl($repositoryUrl, 'repository/tree');
		try {
			$items = $this->fetchAllPages($apiUrl, ['path' => trim($path, '/'), 'ref' => $ref]);
		} catch (HttpExceptionInterface $exception) {
			throw new GitlabApiException(
				"Unable to list GitLab directory $apiUrl: {$exception->getMessage()}",
				$exception->getCode(),
				$exception
			);
		}

		$files = [];
		foreach ($items as $item) {
			if (($item['type'] ?? null) === 'blob') {
				$files[] = $item['name'];
			}
		}

		return $files;
	}

	private function fetchAllPages(string $apiUrl, array $query): array {
		$items = [];
		$page = '1';
		while ($page !== '') {
			$response = $this->getClient()->request('GET', $apiUrl, [
				'query' => $query + ['per_page' => 100, 'page' => $page],
			]);
			$items[] = $response->toArray();
			$page = $response->getHeaders()['x-next-page'][0] ?? '';
		}

		return array_merge(...$items);
	}

	private function getApiUrl(string $repoUrl, string $endpoint): string {
		[$domain, $path] = $this->explodeRepoUrl($repoUrl);
		return "https://$domain/api/v4/projects/" . urlencode($path) . "/$endpoint";
	}

	private function getClient(): HttpClientInterface {
		if ($this->_client === null) {
			$this->_client = HttpClient::create();
		}

		return $this->_client;
	}

	/**
	 * @return string[] Domain, project path (may contain subgroups) and optional `.git` suffix.
	 */
	public function explodeRepoUrl(string $repoUrl): array {
		$parsed = $this->parseRepositoryUrl($repoUrl);
		if ($parsed === null) {
			throw new InvalidArgumentException('Invalid GitLab repo URL: ' . readable::value($repoUrl) . '.');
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
		if (strpos($path, '/') === false) {
			return null;
		}

		return [$domain, $path, $suffix];
	}
}
