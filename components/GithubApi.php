<?php

/*
 * This file is part of the flarum-translations-builder.
 *
 * Copyright (c) 2019 Robert Korulczyk <robert@korulczyk.pl>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

declare(strict_types=1);

namespace app\components;

use app\components\extensions\exceptions\GithubApiException;
use app\helpers\HttpClient;
use Github\AuthMethod;
use Github\Client;
use Github\Exception\RuntimeException as GithubRuntimeException;
use Github\HttpClient\Builder;
use Github\ResultPager;
use Http\Client\Common\Plugin\HeaderSetPlugin;
use mindplay\readable;
use Symfony\Component\HttpClient\HttplugClient;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Yii;
use yii\base\Component;
use yii\base\InvalidArgumentException;
use function array_merge;
use function count;
use function in_array;
use function preg_match;
use function strncasecmp;
use function urlencode;

/**
 * Class GithubApi.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
final class GithubApi extends Component implements GitHostingApi {

	public $authToken;
	public $authPassword;
	public $authMethod = AuthMethod::ACCESS_TOKEN;

	/** @var Client */
	private $githubApiClient;

	public function init(): void {
		parent::init();

		$httpClient = new HttplugClient(HttpClient::create());
		$httpBuilder = new Builder($httpClient);
		$httpBuilder->addPlugin(new HeaderSetPlugin(['User-Agent' => HttpClient::USER_AGENT]));
		$this->githubApiClient = new Client($httpBuilder);
		$this->githubApiClient->authenticate($this->authToken, $this->authPassword, $this->authMethod);
	}

	public function getRepoInfo(string $repoUrl): array {
		[$userName, $repoName] = $this->explodeRepoUrl($repoUrl);
		try {
			return Yii::$app->arrayCache->getOrSet(__METHOD__ . '#' . $repoUrl, function () use ($userName, $repoName) {
				return $this->githubApiClient->repo()->show($userName, $repoName);
			});
		} catch (GithubRuntimeException $exception) {
			throw new GithubApiException(
				'Unable to get GitHub API data for ' . readable::value($repoUrl) . '.',
				$exception->getCode(),
				$exception
			);
		}
	}

	public function getTags(string $repoUrl): array {
		[$userName, $repoName] = $this->explodeRepoUrl($repoUrl);
		try {
			return Yii::$app->arrayCache->getOrSet(__METHOD__ . '#' . $repoUrl, function () use ($userName, $repoName) {
				return (new ResultPager($this->githubApiClient, 100))
					->fetchAll($this->githubApiClient->repo(), 'tags', [$userName, $repoName]);
			});
		} catch (GithubRuntimeException $exception) {
			throw new GithubApiException(
				'Unable to get GitHub API data for ' . readable::value($repoUrl) . '.',
				$exception->getCode(),
				$exception
			);
		}
	}

	public function isSupportedRepository(string $repositoryUrl): bool {
		return strncasecmp('https://github.com/', $repositoryUrl, 19) === 0
			|| strncasecmp('git@github.com:', $repositoryUrl, 15) === 0;
	}

	public function normalizeRepositoryUrl(string $repositoryUrl): string {
		// make sure that domain name has correct case - some extensions uses https://GitHub.com
		if (strncasecmp('https://github.com/', $repositoryUrl, 19) === 0) {
			return 'https://github.com/' . substr($repositoryUrl, 19);
		}
		if (strncasecmp('git@github.com:', $repositoryUrl, 15) === 0) {
			return 'https://github.com/' . substr($repositoryUrl, 15);
		}

		throw new InvalidArgumentException('Invalid GitHub repo URL: ' . readable::value($repositoryUrl) . '.');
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
		[$userName, $repoName] = $this->explodeRepoUrl($repositoryUrl);
		return "https://raw.githubusercontent.com/$userName/$repoName/$ref/$file";
	}

	public function parseRawUrl(string $url): ?array {
		if (preg_match('/^https:\/\/raw\.githubusercontent\.com\/([^\/]+\/[^\/]+)\/([^\/]+)\/(.+)$/', $url, $matches)) {
			return [
				'repository' => "https://github.com/{$matches[1]}",
				'branch' => $matches[2],
				'file' => $matches[3],
			];
		}

		return null;
	}

	public function listDirectoryFiles(string $repositoryUrl, string $path, string $ref): array {
		[$userName, $repoName] = $this->explodeRepoUrl($repositoryUrl);
		$apiUrl = "https://api.github.com/repos/$userName/$repoName/contents/" . trim($path, '/') . '?ref=' . urlencode($ref);
		try {
			$items = HttpClient::create()->request('GET', $apiUrl)->toArray();
		} catch (HttpExceptionInterface $exception) {
			throw new GithubApiException(
				"Unable to list GitHub directory $apiUrl: {$exception->getMessage()}",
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

	public function getPullRequestUrl(string $repoUrl, int $number): string {
		[$userName, $repoName] = $this->explodeRepoUrl($repoUrl);
		return "https://github.com/$userName/$repoName/pull/$number";
	}

	public function openPullRequest(string $targetRepository, string $sourceRepository, string $branch, array $settings): array {
		[$targetUserName, $targetRepoName] = $this->explodeRepoUrl($targetRepository);
		[$sourceUserName,] = $this->explodeRepoUrl($sourceRepository);
		return $this->githubApiClient->pullRequests()
			->create($targetUserName, $targetRepoName, [
				'base' => $settings['base'],
				'head' => $sourceUserName === $targetUserName ? $branch : "$sourceUserName:$branch",
				'maintainer_can_modify' => true,
				'title' => $settings['title'],
				'body' => $settings['body'],
				'draft' => $settings['draft'] ?? false,
			]);
	}

	public function updatePullRequest(string $targetRepository, int $number, array $parameters): array {
		[$targetUserName, $targetRepoName] = $this->explodeRepoUrl($targetRepository);
		return $this->githubApiClient->pullRequests()
			->update($targetUserName, $targetRepoName, $number, $parameters);
	}

	public function markPullRequestAsReadyForReview(string $nodeId) {
		// REST API does not allow to change draft status, so we need to use GraphQL
		$this->githubApiClient->graphql()->execute(
			<<<'GRAPHQL'
				mutation($prId: ID!) {
					markPullRequestReadyForReview(input: {pullRequestId: $prId}){
						clientMutationId 
					}
				}
			GRAPHQL,
			[
				'prId' => $nodeId,
			]
		);
	}

	public function mergePullRequest(string $targetRepository, int $number, array $settings): array {
		[$targetUserName, $targetRepoName] = $this->explodeRepoUrl($targetRepository);
		return $this->githubApiClient->pullRequests()
			->merge(
				$targetUserName,
				$targetRepoName,
				$number,
				$settings['message'] ?? '',
				$settings['sha'] ?? '',
				$settings['mergeMethod'] ?? 'merge',
				$settings['title'] ?? null
			);
	}

	public function addPullRequestRequestedReviewers(string $targetRepository, int $number, array $reviewers): array {
		[$targetUserName, $targetRepoName] = $this->explodeRepoUrl($targetRepository);
		return $this->githubApiClient->pullRequests()->reviewRequests()
			->create($targetUserName, $targetRepoName, $number, $reviewers);
	}

	public function addPullRequestAssignees(string $targetRepository, int $number, array $assignees): array {
		[$targetUserName, $targetRepoName] = $this->explodeRepoUrl($targetRepository);
		return $this->githubApiClient->issues()->assignees()
			->add($targetUserName, $targetRepoName, (string) $number, ['assignees' => $assignees]);
	}

	public function createRelease(string $repository, string $tagName, array $settings): array {
		[$username, $repositoryName] = $this->explodeRepoUrl($repository);
		return $this->githubApiClient->repos()->releases()
			->create($username, $repositoryName, ['tag_name' => $tagName] + $settings);
	}

	public function addPullRequestLabels(string $targetRepository, int $number, array $labels): array {
		[$targetUserName, $targetRepoName] = $this->explodeRepoUrl($targetRepository);
		try {
			return $this->githubApiClient->issues()->labels()
				->add($targetUserName, $targetRepoName, $number, $labels);
		} catch (GithubRuntimeException $exception) {
			// labels which do not exist in repository may be rejected - create them and try again
			foreach ($labels as $label) {
				$this->createLabelIfNotExist($targetRepository, $label);
			}

			return $this->githubApiClient->issues()->labels()
				->add($targetUserName, $targetRepoName, $number, $labels);
		}
	}

	public function removePullRequestLabel(string $targetRepository, int $number, string $label): void {
		[$targetUserName, $targetRepoName] = $this->explodeRepoUrl($targetRepository);
		$this->githubApiClient->issues()->labels()->remove($targetUserName, $targetRepoName, $number, $label);
	}

	private function createLabelIfNotExist(string $repository, string $label): void {
		[$userName, $repoName] = $this->explodeRepoUrl($repository);
		try {
			$this->githubApiClient->issues()->labels()->show($userName, $repoName, $label);
		} catch (GithubRuntimeException $exception) {
			$this->githubApiClient->issues()->labels()->create($userName, $repoName, [
				'name' => $label,
				'color' => 'ededed',
			]);
		}
	}

	public function addPullRequestComment(string $targetRepository, int $number, array $settings): array {
		[$targetUserName, $targetRepoName] = $this->explodeRepoUrl($targetRepository);
		return $this->githubApiClient->issues()->comments()
			->create($targetUserName, $targetRepoName, $number, $settings);
	}

	public function getPullRequestComments(string $repository, int $number): array {
		[$userName, $repoName] = $this->explodeRepoUrl($repository);
		return (new ResultPager($this->githubApiClient))
			->fetchAll($this->githubApiClient->issues()->comments(), 'all', [$userName, $repoName, $number]);
	}

	public function getPullRequest(string $repository, int $number): ?array {
		[$targetUserName, $targetRepoName] = $this->explodeRepoUrl($repository);
		return $this->githubApiClient->pullRequests()->show($targetUserName, $targetRepoName, $number);
	}

	public function getPullRequestForBranch(string $targetRepository, string $sourceRepository, string $branch): ?array {
		[$targetUserName, $targetRepoName] = $this->explodeRepoUrl($targetRepository);
		[$sourceUserName,] = $this->explodeRepoUrl($sourceRepository);
		$info = $this->githubApiClient->pullRequests()->all($targetUserName, $targetRepoName, [
			'head' => "$sourceUserName:$branch",
			'state' => 'all',
		]);

		// in case of multiple PRs for the same branch, we pick the most recent one (newest first is default GitHub sorting)
		return $info[0] ?? null;
	}

	public function getReviewsForPullRequest(string $targetRepository, int $number): array {
		[$targetUserName, $targetRepoName] = $this->explodeRepoUrl($targetRepository);
		$page = 1;
		$result = [];
		do {
			$response = $this->githubApiClient->pullRequests()->reviews()
				->all($targetUserName, $targetRepoName, $number, ['per_page' => 100, 'page' => $page]);
			$result = array_merge($result, $response);
			$page++;
		} while (count($response) === 100);

		return $result;
	}

	/**
	 * Returns `labeled` and `unlabeled` events for given label on the pull request, from the oldest to the newest one.
	 */
	public function getLabelEvents(string $repository, int $number, string $label): array {
		[$userName, $repoName] = $this->explodeRepoUrl($repository);
		$result = [];
		$paginator = new ResultPager($this->githubApiClient);
		$events = $paginator->fetchAllLazy($this->githubApiClient->issues()->events(), 'all', [$userName, $repoName, $number]);
		foreach ($events as $event) {
			if (($event['label']['name'] ?? null) === $label && in_array($event['event'], ['labeled', 'unlabeled'], true)) {
				$result[] = $event;
			}
		}

		return $result;
	}

	public function createIssueIfNotExist(string $repository, string $title, array $settings = []): ?array {
		[$userName, $repoName] = $this->explodeRepoUrl($repository);
		$issues = $this->githubApiClient->issues()->all($userName, $repoName);
		foreach ($issues as $issue) {
			if ($issue['title'] === $title) {
				return null;
			}
		}

		$settings['title'] = $title;
		return $this->githubApiClient->issues()->create($userName, $repoName, $settings);
	}

	public function createIssue(string $repository, array $settings): array {
		[$userName, $repoName] = $this->explodeRepoUrl($repository);
		return $this->githubApiClient->issues()->create($userName, $repoName, $settings);
	}

	public function explodeRepoUrl(string $repoUrl): array {
		if (strncasecmp($repoUrl, 'https://github.com/', 19) === 0) {
			$path = trim(parse_url($repoUrl, PHP_URL_PATH), '/');
		} elseif (strncasecmp($repoUrl, 'git@github.com:', 15) === 0) {
			$path = trim(substr($repoUrl, 15), '/');
		} else {
			throw new InvalidArgumentException('Invalid GitHub repo URL: ' . readable::value($repoUrl) . '.');
		}

		if (substr($path, -4) === '.git') {
			$path = substr($path, 0, -4);
		}
		return explode('/', trim($path, '/'), 2);
	}
}
