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

namespace app\components\extensions;

use app\components\extensions\exceptions\InvalidPackageNameException;
use app\components\extensions\exceptions\InvalidRepositoryUrlException;
use app\components\extensions\exceptions\SoftFailureInterface;
use app\components\extensions\exceptions\UnprocessableExtensionExceptionInterface;
use app\components\GitHostingApi;
use app\components\translations\YamlLoader;
use app\helpers\HttpClient;
use app\models\Extension;
use app\models\packagist\ListResult;
use app\models\PremiumExtension;
use app\models\RegularExtension;
use app\models\Translations;
use Composer\MetadataMinifier\MetadataMinifier;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use mindplay\readable;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use UnexpectedValueException;
use Yii;
use yii\base\Component;
use function array_filter;
use function count;
use function in_array;
use function is_array;
use function reset;
use function strlen;
use function strpos;
use function strtotime;

/**
 * Class ExtensionsFinder.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
final class ExtensionsRepository extends Component {

	public const NO_TRANSLATION_FILE = 'no-translation-source.yml';

	/** @var int */
	public $cacheDuration = 3600;
	/** @var int */
	public $packagistCacheDuration = 3600;
	/** @var string[] */
	public $ignoredExtensions = [];

	private $_extensions;
	private $_client;

	/**
	 * @param bool $useCache
	 * @return Extension[]
	 */
	public function getAllExtensions(bool $useCache = true): array {
		if ($this->_extensions === null) {
			if ($useCache) {
				$this->_extensions = Yii::$app->cache->getOrSet(__METHOD__, function () {
					return $this->fetchExtensions();
				}, $this->cacheDuration);
			} else {
				$this->_extensions = $this->fetchExtensions();
			}
		}

		return $this->_extensions;
	}

	/**
	 * @param bool $useCache
	 * @return Extension[]
	 */
	public function getValidExtensions(bool $useCache = true): array {
		$extensions = $this->getAllExtensions($useCache);
		foreach ($extensions as $index => $extension) {
			try {
				if (
					in_array($extension->getPackageName(), Translations::$instance->getIgnoredExtensions(), true)
					|| $this->isExtensionRateLimited($extension->getPackageName())
				) {
					unset($extensions[$index]);
				} elseif ($extension instanceof PremiumExtension && empty($extension->getSubscriptionPlansCount())) {
					unset($extensions[$index]);
				} elseif ($extension->isAbandoned()) {
					unset($extensions[$index]);
				} elseif ($extension->isLanguagePack()) {
					$this->registerLanguagePackDetection($extension->getPackageName());
					unset($extensions[$index]);
				} elseif ($extension->isOutdated() !== false) {
					if ($extension instanceof RegularExtension) {
						$this->registerOutdatedExtensionDetection($extension);
					}
					unset($extensions[$index]);
				}
			} catch (UnprocessableExtensionExceptionInterface $exception) {
				if (!$exception instanceof SoftFailureInterface) {
					Yii::warning($exception->getMessage());
					$this->registerExtensionUpdateFailure($extension->getPackageName());
				}
				unset($extensions[$index]);
			}
		}

		return $extensions;
	}

	private function isExtensionRateLimited(string $name): bool {
		return Yii::$app->cache->get(__CLASS__ . '#rateLimit#' . $name) !== false
			|| Yii::$app->cache->get(__CLASS__ . '#languagePackDetected#' . $name) !== false
			|| Yii::$app->cache->get(__CLASS__ . '#outdatedExtensionDetected#' . $name) !== false;
	}

	public function resetRateLimitCache(string $extensionName): int {
		$count = 0;
		if (Yii::$app->cache->get(__CLASS__ . '#rateLimit#' . $extensionName) !== false) {
			Yii::$app->cache->delete(__CLASS__ . '#rateLimit#' . $extensionName);
			$count++;
		}
		if (Yii::$app->cache->get(__CLASS__ . '#languagePackDetected#' . $extensionName) !== false) {
			Yii::$app->cache->delete(__CLASS__ . '#languagePackDetected#' . $extensionName);
			$count++;
		}
		if (Yii::$app->cache->get(__CLASS__ . '#outdatedExtensionDetected#' . $extensionName) !== false) {
			Yii::$app->cache->delete(__CLASS__ . '#outdatedExtensionDetected#' . $extensionName);
			$count++;
		}

		return $count;
	}

	private function registerExtensionUpdateFailure(string $name): void {
		if (!Yii::$app->frequencyLimiter->run(__METHOD__ . '#' . $name, 7 * 24 * 3600, null, 5)) {
			if (Yii::$app->mutex->acquire(__METHOD__ . "#$name", 10)) {
				try {
					$monthsCount = Yii::$app->cache->get(__CLASS__ . '#rateLimitFailuresCounter#' . $name) ?: 0;
					$monthsCount++;
					Yii::$app->cache->set(
						__CLASS__ . '#rateLimitFailuresCounter#' . $name,
						$monthsCount,
						($monthsCount + 1) * 31 * 24 * 3600
					);
					if ($monthsCount > 6) {
						$monthsCount = 6;
					}
					Yii::warning("Ignore $name extension for next $monthsCount months due to exceeding failures threshold.");
					Yii::$app->cache->set(__CLASS__ . '#rateLimit#' . $name, true, $monthsCount * 31 * 24 * 3600);
				} finally {
					Yii::$app->mutex->release(__METHOD__ . "#$name");
				}
			} else {
				Yii::warning('Cannot acquire lock "' . __METHOD__ . "#$name\"");
			}
		}
	}

	private function registerLanguagePackDetection(string $name): void {
		Yii::$app->cache->set(__CLASS__ . '#languagePackDetected#' . $name, true, 31 * 24 * 3600);
	}

	private function registerOutdatedExtensionDetection(RegularExtension $extension): void {
		$rateLimitKey = __METHOD__ . '#' . $extension->getPackageName();
		if (Yii::$app->cache->get($rateLimitKey) === false) {
			$versionData = $this->getPackagistLastReleaseData($extension->getPackageName());
			$time = $versionData === null ? 0 : strtotime($versionData['time']);
			$cacheKey = __CLASS__ . '#outdatedExtensionDetected#' . $extension->getPackageName();
			if ($time < strtotime('-6 months')) {
				Yii::$app->cache->set($cacheKey, true, 7 * 24 * 3600);
			} else {
				Yii::$app->cache->set($rateLimitKey, true, 24 * 3600);
			}
		}
	}

	private function getClient(): HttpClientInterface {
		if ($this->_client === null) {
			$this->_client = HttpClient::create();
		}

		return $this->_client;
	}

	private function fetchExtensions(): array {
		$extensions = [];
		foreach (Yii::$app->extiverseApi->getCachedExtensions() as $result) {
			$extension = PremiumExtension::createFromExtiverseCache($result);
			if (
				!isset($extensions[$extension->getId()])
				// handle ID conflicts
				|| $this->compareExtensions($extension, $extensions[$extension->getId()]) > 0
			) {
				$extensions[$extension->getId()] = $extension;
			}
		}

		foreach ($this->getPackagesList() as $result) {
			assert($result instanceof ListResult);
			$extension = RegularExtension::createFromPackagistListResult($result);
			if (in_array($extension->getPackageName(), $this->ignoredExtensions, true)) {
				continue;
			}
			if (
				!isset($extensions[$extension->getId()])
				// handle ID conflicts
				|| $this->compareExtensions($extension, $extensions[$extension->getId()]) > 0
			) {
				$extensions[$extension->getId()] = $extension;
			}
		}

		return $extensions;
	}

	private function compareExtensions(Extension $a, Extension $b): int {
		if ($b->isAbandoned() && !$a->isAbandoned()) {
			return 1;
		}
		if ($a->isAbandoned() && !$b->isAbandoned()) {
			return -1;
		}

		if ($b instanceof PremiumExtension && !$a instanceof PremiumExtension) {
			return 1;
		}
		if ($a instanceof PremiumExtension && !$b instanceof PremiumExtension) {
			return -1;
		}

		// `a-b-c` ID could be created by `a/b-c` package or `a-b/c` package. Prefer this one with shorter vendor - it
		// will be harder to create malicious package with conflicting ID.
		if ($a->getVendor() !== $b->getVendor()) {
			return strlen($b->getVendor()) - strlen($a->getVendor());
		}

		// If vendor is the same, prefer this one with shorter name - it is probably migration from
		// `vendor/flarum-ext-name` to `vendor/name`.
		return strlen($b->getPackageName()) - strlen($a->getPackageName());
	}

	public function getExtension(string $id, bool $useCache = true): ?Extension {
		return $this->getAllExtensions($useCache)[$id] ?? null;
	}

	public function getPackagistData(string $name): ?array {
		return Yii::$app->cache->getOrSet(__METHOD__ . '#' . $name, function () use ($name) {
			try {
				$response = $this->getClient()->request('GET', "https://packagist.org/packages/$name.json")->toArray();
			} catch (HttpExceptionInterface $exception) {
				Yii::warning("Unable to get Packagist data for $name: {$exception->getMessage()}");
				return null;
			}

			return $response['package'] ?? null;
		}, $this->packagistCacheDuration);
	}

	public function getPackagistLastReleaseData(string $name): ?array {
		return $this->getPackagistReleasesData($name)[0] ?? null;
	}

	public function getPackagistReleasesData(string $name): array {
		return Yii::$app->arrayCache->getOrSet(__METHOD__ . '#' . $name, function () use ($name) {
			try {
				$result = $this->getClient()->request('GET', "https://repo.packagist.org/p2/{$name}.json")->toArray();
				return MetadataMinifier::expand($result['packages'][$name]);
			} catch (HttpExceptionInterface $exception) {
				throw new InvalidPackageNameException(
					"Unable to get Packagist data from: https://repo.packagist.org/p2/{$name}.json.",
					$exception->getCode(),
					$exception
				);
			}
		});
	}

	public function detectTranslationSourceUrl(string $repositoryUrl, string $branch, ?array $possiblePaths = null): string {
		$possiblePaths = $possiblePaths ?? [
			'resources/locale/en.yml',
			'locale/en.yml',
			'resources/locale/en.yaml',
			'locale/en.yaml',
		];
		foreach ($possiblePaths as $possiblePath) {
			$url = $this->generateRawUrl($repositoryUrl, $possiblePath, $branch);
			if ($this->testSourceUrl($url)) {
				return $url;
			}
		}

		return $this->generateRawUrl($repositoryUrl, self::NO_TRANSLATION_FILE, 'master');
	}

	public function testSourceUrl(string $url, int $tries = 5): bool {
		while ($tries-- > 0) {
			$response = $this->getClient()->request('GET', $url);
			if ($response->getStatusCode() < 300) {
				if ($response->getContent() === '') {
					return false;
				}
				try {
					$parsed = Yaml::parse($response->getContent());
					if (is_array($parsed)) {
						return !empty(YamlLoader::filter($parsed, $url));
					}
				} catch (ParseException $exception) {
					// ignore exception, we will log warning bellow
				}
				Yii::warning(
					"Cannot load YAML from $url: " . readable::value($response->getContent()),
					__METHOD__ . ':' . $response->getStatusCode()
				);
				return false;
			}
			if (in_array($response->getStatusCode(), [404, 403], true)) {
				return false;
			}
			Yii::warning(
				"Cannot load $url: " . readable::values($response->getInfo()),
				__METHOD__ . ':' . $response->getStatusCode()
			);
			sleep(1);
		}

		return false;
	}

	public function findBuiltInLanguages(string $repositoryUrl, string $ref, string $path): array {
		$hostingApi = $this->findHostingApi($repositoryUrl);
		if ($hostingApi === null) {
			return [];
		}

		try {
			$files = $hostingApi->listDirectoryFiles($repositoryUrl, trim($path, '/'), $ref);
		} catch (UnprocessableExtensionExceptionInterface $exception) {
			Yii::warning($exception->getMessage(), __METHOD__);
			return [];
		}

		$languages = [];
		foreach ($files as $name) {
			if (preg_match('/^([A-Za-z0-9_\-]+)\.(ya?ml)$/', $name, $m)) {
				$languages[$this->normalizeLanguage($m[1])] = true;
			}
		}

		ksort($languages);
		return array_values(array_keys($languages));
	}

	private function normalizeLanguage(string $language): string {
		if (Translations::$instance === null) {
			return $language;
		}

		static $aliases = [
			'zh' => 'zh_Hans',
		];

		foreach (Translations::$instance->getLanguages() as $supportedLanguage) {
			if (strcasecmp($language, $supportedLanguage) === 0) {
				return $supportedLanguage;
			}
			$normalizedSupported = str_replace('_', '-', strtolower($supportedLanguage));
			$normalizedInput = str_replace('_', '-', strtolower($language));
			if ($normalizedInput === $normalizedSupported) {
				return $supportedLanguage;
			}
			if (isset($aliases[$normalizedInput])) {
				return $aliases[$normalizedInput];
			}
		}

		$normalizedInput = str_replace('_', '-', strtolower($language));
		if (strpos($normalizedInput, '-') !== false) {
			$normalizedInput = explode('-', $normalizedInput)[0];
			foreach (Translations::$instance->getLanguages() as $supportedLanguage) {
				if (strcasecmp($normalizedInput, $supportedLanguage) === 0) {
					return $supportedLanguage;
				}
				if (isset($aliases[$normalizedInput])) {
					return $aliases[$normalizedInput];
				}
			}
		}

		return $language;
	}

	public function findTagForCommit(string $repositoryUrl, string $commitHash): ?string {
		$tags = $this->getHostingApi($repositoryUrl)->findTagsForCommit($repositoryUrl, $commitHash);

		// remove non-semver tags
		$parser = new VersionParser();
		$tags = array_filter($tags, static function ($name) use ($parser) {
			try {
				$parser->normalize($name);
				return true;
			} catch (UnexpectedValueException $exception) {
				return false;
			}
		});

		if (empty($tags)) {
			return null;
		}
		if (count($tags) === 1) {
			return reset($tags);
		}

		return Semver::rsort($tags)[0];
	}

	private function generateRawUrl(string $repositoryUrl, string $file, string $branch): string {
		return $this->getHostingApi($repositoryUrl)->generateRawUrl($repositoryUrl, $file, $branch);
	}

	/**
	 * @return GitHostingApi[]
	 */
	private function getHostingApis(): array {
		return [
			Yii::$app->githubApi,
			Yii::$app->gitlabApi,
			Yii::$app->forgejoApi,
		];
	}

	public function findHostingApi(string $repositoryUrl): ?GitHostingApi {
		foreach ($this->getHostingApis() as $hostingApi) {
			if ($hostingApi->isSupportedRepository($repositoryUrl)) {
				return $hostingApi;
			}
		}

		return null;
	}

	private function getHostingApi(string $repositoryUrl): GitHostingApi {
		$hostingApi = $this->findHostingApi($repositoryUrl);
		if ($hostingApi === null) {
			throw new InvalidRepositoryUrlException('Invalid repository URL: ' . readable::value($repositoryUrl) . '.');
		}

		return $hostingApi;
	}

	public function isGithubRepo(string $url): bool {
		return Yii::$app->githubApi->isSupportedRepository($url);
	}

	public function parseRawUrl(string $url): ?array {
		foreach ($this->getHostingApis() as $hostingApi) {
			$parsed = $hostingApi->parseRawUrl($url);
			if ($parsed !== null) {
				return $parsed;
			}
		}

		return null;
	}

	private function getPackagesList(): array {
		$response = $this->getClient()
			->request('GET', 'https://packagist.org/packages/list.json?type=flarum-extension&fields[]=repository&fields[]=abandoned')
			->toArray();
		$results = [];
		foreach ($response['packages'] as $name => ['repository' => $repository, 'abandoned' => $abandoned]) {
			$hostingApi = $this->findHostingApi($repository);
			if ($hostingApi !== null) {
				$results[$name] = new ListResult($name, $hostingApi->normalizeRepositoryUrl($repository), $abandoned);
			} else {
				Yii::$app->frequencyLimiter->run(
					__METHOD__ . '#Unsupported repository: ' . readable::value($repository),
					31 * 24 * 3600,
					static function () use ($repository) {
						Yii::warning('Unsupported repository: ' . readable::value($repository));
					}
				);
			}
		}

		return $results;
	}
}
