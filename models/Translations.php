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

namespace app\models;

use app\commands\ConfigController;
use app\components\extensions\ExtensionsRepository;
use app\components\inheritors\InheritorInterface;
use app\components\inheritors\MergeInheritor;
use app\components\inheritors\SerbianCyrillicToLatinTranslationsInheritor;
use app\components\inheritors\TranslationsInheritor;
use app\components\translations\JsonFileDumper;
use app\components\translations\JsonFileLoader;
use app\components\translations\YamlLoader;
use app\helpers\FlarumVersion;
use app\helpers\HttpClient;
use Composer\Semver\Semver;
use Dont\DontCall;
use Dont\DontCallStatic;
use Dont\DontGet;
use Dont\DontSet;
use Locale;
use mindplay\readable;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\Translator;
use Symfony\Component\Translation\Util\ArrayConverter;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Yii;
use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\base\InvalidConfigException;
use yii\caching\TagDependency;
use yii\helpers\ArrayHelper;
use yii\helpers\FileHelper;
use function array_diff;
use function array_diff_key;
use function array_filter;
use function array_key_exists;
use function array_reverse;
use function assert;
use function count;
use function date;
use function dir;
use function explode;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function in_array;
use function is_array;
use function is_dir;
use function is_subclass_of;
use function json_decode;
use function json_encode;
use function ksort;
use function md5;
use function md5_file;
use function pathinfo;
use function sleep;
use function strlen;
use function strpos;
use function strtotime;
use function time;
use function unlink;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Class Translations.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
final class Translations {

	use DontCall;
	use DontCallStatic;
	use DontGet;
	use DontSet;

	public static $instance;

	private $hash;
	private $dir;
	private $sourcesDir;
	private $translationsDir;
	private $metadataDir;
	private $components = [];
	private $subsplits;
	private $releaseVersions;
	private $inheritors;
	private $ignoredExtensions;
	private $languages;
	private $languagesConfig;
	private $supportedVersions;
	private $unsupportedVersions;

	private $repository;

	private $_sourcesContents = [];
	private $_versionsMetadata = [];
	private $_versionsBranches = [];

	public function __construct(string $repository, string $branch, array $config) {
		$this->repository = [$repository, $branch, $config['dir']];
		$this->dir = $config['dir'];
		$this->sourcesDir = $config['sourcesDir'];
		$this->translationsDir = $config['translationsDir'];
		$this->metadataDir = $config['metadataDir'] ?? ($config['sourcesDir'] . '/metadata');
		if (file_exists($this->getReleaseVersionsPath())) {
			$this->releaseVersions = json_decode(file_get_contents($this->getReleaseVersionsPath()), true, 512, JSON_THROW_ON_ERROR);
		} else {
			// old versions of translations repository do not have this metadata - releases are not supported there
			$this->releaseVersions = null;
		}
		// languages and subsplits are the same for all Flarum versions, so they are stored in builder - only branches of
		// subsplits are specific for Flarum version, and they are stored in metadata of translations repository
		$config['languages'] = require APP_ROOT . '/config/translations/languages.php';
		$config['subsplits'] = $this->loadSubsplitsConfig();
		$this->hash = md5(json_encode([$config, $this->releaseVersions], JSON_THROW_ON_ERROR));
		$this->languages = array_keys($config['languages']);
		$this->languagesConfig = $config['languages'];
		$this->ignoredExtensions = $config['ignoredExtensions'] ?? [];
		$this->subsplits = $config['subsplits'];
		$this->inheritors = $config['inheritors'] ?? [];
		$this->supportedVersions = $config['supportedVersions'];
		$this->unsupportedVersions = $config['unsupportedVersions'] ?? [];
		foreach ($config['components'] as $componentId => $componentConfig) {
			if (is_array($componentConfig)) {
				$builtInLanguages = ArrayHelper::remove($componentConfig, '__builtInLanguages', []);
				$languages = array_diff($this->languages, $builtInLanguages);
				$this->components[$componentId] = new Component($componentConfig, $componentId, $languages);
			} else {
				throw new InvalidConfigException('Invalid $config: ' . readable::value($componentConfig) . '.');
			}
		}

		self::$instance = $this;
	}

	/**
	 * @return Component[]
	 */
	public function getComponents(): array {
		return $this->components;
	}

	/**
	 * @return Component[]
	 */
	public function getExtensionsComponents(): array {
		return array_filter($this->components, static function (Component $component) {
			return $component->isExtension();
		});
	}

	public function getComponent(string $id): Component {
		if (!isset($this->components[$id])) {
			throw new InvalidArgumentException('There is no component with ' . readable::value($id) . ' ID.');
		}

		return $this->components[$id];
	}

	public function hasComponent(string $id): bool {
		return isset($this->components[$id]);
	}

	public function getComponentSourcePath(string $componentId): string {
		return "$this->sourcesDir/{$componentId}.json";
	}

	public function getComponentTranslationPath(string $componentId, string $language): string {
		return "$this->translationsDir/$language/{$componentId}.json";
	}

	public function getTranslationsPath(string $language): string {
		return "$this->translationsDir/$language";
	}

	/**
	 * @return Subsplit[]
	 */
	public function getSubsplits(): iterable {
		foreach ($this->subsplits as $id => $config) {
			yield $id => $this->getSubsplit($id);
		}
	}

	private function loadSubsplitsConfig(): array {
		$branchesPath = "{$this->metadataDir}/branches.json";
		$branches = file_exists($branchesPath)
			? json_decode(file_get_contents($branchesPath), true, 512, JSON_THROW_ON_ERROR)
			: [];
		$subsplits = require APP_ROOT . '/config/translations/subsplits.php';
		foreach ($subsplits as $id => $config) {
			// there is no fallback - pushing to wrong branch could mess up language pack for other Flarum version
			$subsplits[$id]['branch'] = $branches[$id] ?? null;
		}

		return $subsplits;
	}

	public function hasSubsplit(string $id): bool {
		return isset($this->subsplits[$id]);
	}

	public function getSubsplit(string $id): Subsplit {
		if (!isset($this->subsplits[$id])) {
			throw new InvalidArgumentException('There is no subsplit with ' . readable::value($id) . ' ID.');
		}

		if (!$this->subsplits[$id] instanceof Subsplit) {
			$config = $this->subsplits[$id];
			if ($config['branch'] === null) {
				throw new InvalidConfigException('There is no branch for ' . readable::value($id) . ' subsplit in metadata/branches.json.');
			}
			if (!is_subclass_of($config['class'], Subsplit::class)) {
				throw new InvalidConfigException('Invalid subsplit class for ' . readable::value($id) . ': ' . readable::value($config['class']) . '.');
			}
			$this->subsplits[$id] = $config['class']::createFromConfig($id, $config, $this->getReleaseVersion($id));
		}

		return $this->subsplits[$id];
	}

	private function getReleaseVersionsPath(): string {
		return "{$this->metadataDir}/versions.json";
	}

	/**
	 * @return string|null Major and minor version (like `1.4`) used for new releases of given subsplit. A newly added
	 * subsplit does not have an entry in metadata and falls back to the first version for the current Flarum line.
	 * Explicit `null` in metadata disables releases for the subsplit, and so does a missing metadata file - releases
	 * are not supported for old versions of translations repository, which do not have this metadata yet.
	 */
	public function getReleaseVersion(string $subsplitId): ?string {
		if ($this->releaseVersions === null) {
			return null;
		}
		if (!array_key_exists($subsplitId, $this->releaseVersions)) {
			return FlarumVersion::defaultReleaseVersion();
		}

		return $this->releaseVersions[$subsplitId];
	}

	/**
	 * @return string|null Branch used by subsplit for given Flarum version, or `null` if subsplit does not support it.
	 */
	public function getSubsplitBranch(string $subsplitId, string $flarumVersion): ?string {
		return $this->getVersionMetadata($flarumVersion, 'branches')[$subsplitId] ?? null;
	}

	/**
	 * @return string Major version of subsplit releases for given Flarum version.
	 */
	public function getSubsplitMajorVersion(string $subsplitId, string $flarumVersion): string {
		$version = $this->getVersionMetadata($flarumVersion, 'versions')[$subsplitId]
			?? FlarumVersion::defaultReleaseVersion($flarumVersion);
		return explode('.', $version, 2)[0];
	}

	/**
	 * Working copy contains metadata only for the current Flarum version - for other versions it is read from their remote
	 * branches.
	 */
	private function getVersionMetadata(string $flarumVersion, string $name): array {
		if (!isset($this->_versionsMetadata[$flarumVersion][$name])) {
			$content = $flarumVersion === FlarumVersion::version()
				? file_get_contents("{$this->metadataDir}/$name.json")
				: $this->getRepository()->getFileContent($this->fetchVersionBranch($flarumVersion), "metadata/$name.json");
			$this->_versionsMetadata[$flarumVersion][$name] = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
		}

		return $this->_versionsMetadata[$flarumVersion][$name];
	}

	/**
	 * Fetches branch of given Flarum version explicitly - `Repository::update()` does not do this if repository was cloned
	 * with `--single-branch`.
	 *
	 * @return string Name of fetched remote-tracking branch.
	 */
	private function fetchVersionBranch(string $flarumVersion): string {
		if (!isset($this->_versionsBranches[$flarumVersion])) {
			$branch = FlarumVersion::branch($flarumVersion);
			$remote = $this->getRepository()->getRemoteName();
			$this->getRepository()->fetch($remote, "+refs/heads/$branch:refs/remotes/$remote/$branch");
			$this->_versionsBranches[$flarumVersion] = "$remote/$branch";
		}

		return $this->_versionsBranches[$flarumVersion];
	}

	/**
	 * Bumps minor version used for new releases of given subsplit. Call {@link saveReleaseVersions()} to persist
	 * the change.
	 */
	public function bumpReleaseMinorVersion(string $subsplitId): string {
		$version = $this->getReleaseVersion($subsplitId);
		if ($version === null) {
			throw new InvalidArgumentException('Releases are disabled for ' . readable::value($subsplitId) . ' subsplit.');
		}
		[$major, $minor] = explode('.', $version, 2);
		$this->releaseVersions[$subsplitId] = $major . '.' . ((int) $minor + 1);

		return $this->releaseVersions[$subsplitId];
	}

	public function saveReleaseVersions(): void {
		if ($this->releaseVersions === null) {
			throw new InvalidConfigException('There is no ' . readable::value($this->getReleaseVersionsPath()) . ' file.');
		}
		ksort($this->releaseVersions);
		file_put_contents(
			$this->getReleaseVersionsPath(),
			json_encode($this->releaseVersions, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
		);
	}

	public function findSubsplitIdForRepository(string $gitUrl, string $branch): ?string {
		foreach ($this->subsplits as $id => $subsplit) {
			if ($subsplit instanceof Subsplit) {
				if ($subsplit->getRepositoryUrl() === $gitUrl && $subsplit->getRepository()->getBranch() === $branch) {
					return $id;
				}
			} elseif ($subsplit['repository'] === $gitUrl && $subsplit['branch'] === $branch) {
				return $id;
			}
		}

		return null;
	}

	/**
	 * @return TranslationsInheritor[]
	 */
	public function getInheritors(): iterable {
		foreach ($this->inheritors as $id => $config) {
			yield $id => $this->getInheritor($id);
		}
	}

	public function hasInheritor(string $id): bool {
		return isset($this->inheritors[$id]);
	}

	public function getInheritor(string $id): InheritorInterface {
		if (!isset($this->inheritors[$id])) {
			throw new InvalidArgumentException('There is no inheritor with ' . readable::value($id) . ' ID.');
		}

		if (!$this->inheritors[$id] instanceof InheritorInterface) {
			$config = $this->inheritors[$id];
			$className = $config['class'];
			assert(is_a($className, InheritorInterface::class, true));
			switch ($config['class']) {
				case TranslationsInheritor::class:
					$this->inheritors[$id] = new TranslationsInheritor(
						$id,
						$config['inheritFromLabel'],
						$config['inheritFromSources'],
						$config['inheritFromTranslations'],
						$config['inheritToSources'],
						$config['inheritToTranslations'],
						"{$this->metadataDir}/inheritors/{$id}.json",
					);
					break;
				case SerbianCyrillicToLatinTranslationsInheritor::class:
					$this->inheritors[$id] = new SerbianCyrillicToLatinTranslationsInheritor(
						$id,
						$config['inheritFromLabel'],
						$config['inheritFromSources'],
						$config['inheritFromTranslations'],
						$config['inheritToSources'],
						$config['inheritToTranslations'],
						"{$this->metadataDir}/inheritors/{$id}.json",
					);
					break;
				case MergeInheritor::class:
					$this->inheritors[$id] = new MergeInheritor(
						$id,
						$config['inheritFromLabel'],
						new Repository(
							Yii::$app->params['translationsRepository'],
							$config['inheritFromBranch'],
							APP_ROOT . "/runtime/inheritors/{$id}",
						),
						$this->getRepository(),
						"{$this->metadataDir}/inheritors/{$id}/{language}.json",
					);
					break;
				default:
					throw new InvalidConfigException('Invalid inheritor class for ' . readable::value($id) . '.');
			}
		}

		return $this->inheritors[$id];
	}

	/**
	 * @return string[]
	 */
	public function getLanguages(): array {
		return $this->languages;
	}

	public function getLanguageName(string $language): string {
		if (!isset($this->languagesConfig[$language])) {
			throw new InvalidArgumentException('There is no language with ' . readable::value($language) . ' ID.');
		}

		return $this->languagesConfig[$language]['name'] ?? Locale::getDisplayName($language, 'en');
	}

	/**
	 * @return string Name of language written in this language (like `Polski`), from `nativeName` in languages config.
	 */
	public function getLanguageNativeName(string $language): string {
		if (!isset($this->languagesConfig[$language]['nativeName'])) {
			throw new InvalidArgumentException('There is no native name for ' . readable::value($language) . ' language.');
		}

		return $this->languagesConfig[$language]['nativeName'];
	}

	/**
	 * @return string Direction of text in this language: `ltr` (default) or `rtl`.
	 */
	public function getLanguageDirection(string $language): string {
		if (!isset($this->languagesConfig[$language])) {
			throw new InvalidArgumentException('There is no language with ' . readable::value($language) . ' ID.');
		}

		return $this->languagesConfig[$language]['direction'] ?? 'ltr';
	}

	public function getDir(): string {
		return $this->dir;
	}

	public function getSourcesDir(): string {
		return $this->sourcesDir;
	}

	public function getTranslationsDir(): string {
		return $this->translationsDir;
	}

	public function getRepository(): Repository {
		if (is_array($this->repository)) {
			Yii::$app->locks->acquireRepoLock($this->repository[2]);
			$this->repository = new Repository(...$this->repository);
		}
		return $this->repository;
	}

	public function getHash(): string {
		return $this->hash;
	}

	public function getSourcesHash(): string {
		return $this->getDirectoryHash($this->sourcesDir, 'json');
	}

	public function getTranslationsHash(): string {
		return $this->getDirectoryHash($this->translationsDir, 'json');
	}

	private function getDirectoryHash(string $directory, string $extension): string {
		if (!is_dir($directory)) {
			throw new InvalidArgumentException(readable::value($directory) . ' is not a valid directory.');
		}

		$dir = dir($directory);
		$hashes = [];
		while (($file = $dir->read()) !== false) {
			if (!in_array($file, ['.', '..'], true)) {
				if (is_dir($directory . '/' . $file)) {
					$hashes[$file] = $this->getDirectoryHash("$directory/$file", $extension);
				} elseif (pathinfo($file, PATHINFO_EXTENSION) === $extension) {
					$hashes[$file] = md5_file("$directory/$file");
				}
			}
		}

		$dir->close();

		// `dir()->read()` returns entries in filesystem order, which is not guaranteed to be stable, so they need
		// to be sorted to always get the same hash for the same content. Names are a part of the hash too - without
		// them renaming a file would not be detected as a change.
		ksort($hashes);

		return md5(json_encode($hashes, JSON_THROW_ON_ERROR));
	}

	public function getIgnoredExtensions(): array {
		return $this->ignoredExtensions;
	}

	public function getSupportedVersions(): array {
		return $this->supportedVersions;
	}

	public function getUnsupportedVersions(): array {
		return $this->unsupportedVersions;
	}

	public function updateSources(): MessageCatalogue {
		$translator = $this->fetchSources();
		$catalogue = $translator->getCatalogue();
		assert($catalogue instanceof MessageCatalogue);
		$this->validateSourcesChanges($catalogue);
		$this->saveTranslations($catalogue, $this->sourcesDir);

		return $catalogue;
	}

	private function fetchSources(): Translator {
		$translator = new Translator('en');
		$translator->addLoader('json_file', new JsonFileLoader());
		$translator->addLoader('yaml', new YamlLoader());
		foreach ($this->getComponents() as $component) {
			// @todo there should be more efficient way of ensuring order and precedence than loading everything twice,
			//       but it probably does not matter that much, so we can keep it in that way for now

			// First, fetch all sources to make sure that we won't call `addResource()` on a incomplete data.
			$contents = [];
			foreach ($component->getSources() as $source) {
				// don't try to download URLs with placeholder for missing translation
				if (strpos($source, ExtensionsRepository::NO_TRANSLATION_FILE) === false) {
					try {
						$contents[] = $this->getSourceContent($source, $component->getId());
					} catch (ClientExceptionInterface $exception) {
						// echo error so it will be visible in cron output
						echo $exception->getMessage(), "\n";
						// use an empty contents list to skip updating this component - sources will untouched
						$contents = [];
						break;
					}
				} else {
					Yii::warning("Skipped downloading $source.", __METHOD__ . '.skip');
				}
			}
			// extension might have been removed - fallback to the existing source (if exist)
			if (empty($contents)) {
				$oldSourcePath = $this->getComponentSourcePath($component->getId());
				if (file_exists($oldSourcePath)) {
					$translator->addResource('json_file', $oldSourcePath, 'en', $component->getId());
				}
			}

			// Initial load to ensure a correct order of elements (the first source is a base and additional phrases are
			// added at the end).
			foreach ($contents as $content) {
				$translator->addResource('yaml', $content, 'en', $component->getId());
			}

			// Load everything again in reverse order to make sure that phrases from more important sources (from the top)
			// overwrite the less important sources (from the bottom).
			// We can skip this if a component has only one source.
			if (count($contents) > 1) {
				foreach (array_reverse($contents) as $content) {
					$translator->addResource('yaml', $content, 'en', $component->getId());
				}
			}

			// free memory
			$this->_sourcesContents = [];
		}

		return $translator;
	}

	private function getSourceContent(string $url, string $componentId): string {
		if (!isset($this->_sourcesContents[$url])) {
			$this->_sourcesContents[$url] = $this->fetchUrl($url, $componentId);
		}

		return $this->_sourcesContents[$url];
	}

	private function fetchUrl(string $url, string $componentId): string {
		$tries = 3;
		while ($tries-- > 0) {
			$response = HttpClient::get($url);
			if ($response->getStatusCode() < 300) {
				return $response->getContent();
			}
			if (in_array($response->getStatusCode(), [404, 403], true)) {
				// it should be done by queue, but there is no queue support at the moment, so this must be enough for now
				ConfigController::resetFrequencyLimit($this);
				$extension = Yii::$app->extensionsRepository->getExtension($componentId);
				if ($extension !== null) {
					TagDependency::invalidate(Yii::$app->cache, $extension->getRepositoryUrl());
				}
				Yii::warning("Unable to load URL $url ({$response->getStatusCode()} HTTP status code).");
				return $response->getContent();
			}
			Yii::warning(
				"Cannot load $url: " . readable::values($response->getInfo()),
				__METHOD__ . ':' . $response->getStatusCode()
			);
			sleep(1);
		}

		/* @noinspection PhpUndefinedVariableInspection */
		return $response->getContent();
	}

	public function updateComponents(string $language, MessageCatalogue $sourcesCatalogue): void {
		$translator = new Translator($language);
		$translator->addLoader('json_file', new JsonFileLoader(['skipEmpty' => true]));
		$translator->addLoader('array', new ArrayLoader());

		foreach ($this->getComponents() as $component) {
			$filePath = $this->getComponentTranslationPath($component->getId(), $language);
			if (!$component->isValidForLanguage($language)) {
				if (file_exists($filePath)) {
					unlink($filePath);
				}
			} else {
				$sources = $sourcesCatalogue->all($component->getId());
				foreach ($sources as $key => $source) {
					$sources[$key] = '';
				}
				$translator->addResource('array', $sources, $language, $component->getId());
				if (file_exists($filePath)) {
					$translator->addResource('json_file', $filePath, $language, $component->getId());
				}
			}
		}

		$catalogue = $translator->getCatalogue();
		assert($catalogue instanceof MessageCatalogue);
		$this->saveTranslations($catalogue, $this->getTranslationsPath($language));
	}

	public function updateOutdatedTranslationsMetadata(string $language): void {
		$metadataPath = "{$this->metadataDir}/outdated-translations/{$language}.json";
		if (file_exists($metadataPath)) {
			$oldDates = json_decode(file_get_contents($metadataPath), true, 512, JSON_THROW_ON_ERROR);
		} else {
			$oldDates = [];
		}

		$newDates = [];

		$translator = new Translator($language);
		$translator->addLoader('json_file', new JsonFileLoader());
		$translator->addLoader('array', new ArrayLoader());

		foreach ($this->getComponents() as $component) {
			$componentId = $component->getId();
			$translationFilePath = $this->getComponentTranslationPath($componentId, $language);
			if (file_exists($translationFilePath)) {
				$translator->addResource('json_file', $translationFilePath, $language, $componentId);
			}
			$sourceFilePath = $this->getComponentSourcePath($componentId);
			$translator->addResource('json_file', $sourceFilePath, 'en', $componentId);
		}
		foreach ($this->getComponents() as $component) {
			$componentId = $component->getId();
			$translations = $translator->getCatalogue($language)->all($componentId);
			if (!empty($translations)) {
				$sources = $translator->getCatalogue('en')->all($componentId);
				foreach (array_diff_key($translations, $sources) as $key => $_) {
					$newDates[$componentId][$key] = $oldDates[$componentId][$key] ?? date('Y-m-d');
				}
			}
			if (!empty($newDates[$componentId])) {
				ksort($newDates[$componentId]);
			}
		}

		file_put_contents(
			$metadataPath,
			json_encode($newDates, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
		);
	}

	public function cleanupOutdatedTranslations(string $language, string $range): void {
		$metadataPath = "{$this->metadataDir}/outdated-translations/{$language}.json";
		if (file_exists($metadataPath)) {
			$oldDates = json_decode(file_get_contents($metadataPath), true, 512, JSON_THROW_ON_ERROR);
		} else {
			$oldDates = [];
		}
		$toRemove = [];
		foreach ($oldDates as $componentId => $dates) {
			$toRemove[$componentId] = $this->filterOutdated($dates, $range);
		}
		$toRemove = array_filter($toRemove);
		if (empty($toRemove)) {
			return;
		}

		$translator = new Translator($language);
		$translator->addLoader('json_file', new JsonFileLoader());
		$translator->addLoader('array', new ArrayLoader());

		foreach ($toRemove as $componentId => $toRemoveTranslations) {
			$translationFilePath = $this->getComponentTranslationPath($componentId, $language);
			if (file_exists($translationFilePath)) {
				$translator->addResource('json_file', $translationFilePath, $language, $componentId);
			}
		}
		foreach ($toRemove as $componentId => $toRemoveTranslations) {
			$translations = $translator->getCatalogue($language)->all($componentId);
			$translator->getCatalogue($language)->replace(array_diff_key($translations, $toRemoveTranslations), $componentId);
		}

		$catalogue = $translator->getCatalogue($language);
		assert($catalogue instanceof MessageCatalogue);
		$this->saveTranslations($catalogue, $this->getTranslationsPath($language));
	}

	public function updateOutdatedSubsplitMetadata(Subsplit $subsplit): void {
		$files = [];
		$variants = $subsplit instanceof MultiLanguageSubsplit ? $subsplit->getVariants() : [$subsplit];
		foreach ($variants as $variant) {
			foreach (FileHelper::findFiles($variant->getDir() . $variant->getPath(), ['only' => ['/*.yml', '/*.yaml']]) as $file) {
				$files[substr($file, strlen($variant->getDir()) + 1)] = true;
			}
			foreach ($this->getComponents() as $component) {
				if ($variant->isValidForComponent($component)) {
					unset($files[ltrim("{$variant->getPath()}/{$component->getId()}.yml", '/')]);
				}
			}
		}

		$metadataPath = "{$this->metadataDir}/outdated-subsplits/{$subsplit->getId()}.json";
		if (file_exists($metadataPath)) {
			$oldDates = json_decode(file_get_contents($metadataPath), true, 512, JSON_THROW_ON_ERROR);
		} else {
			$oldDates = [];
		}

		$newDates = [];
		foreach ($files as $key => $_) {
			$newDates[$key] = $oldDates[$key] ?? date('Y-m-d');
		}

		ksort($newDates);
		file_put_contents(
			$metadataPath,
			json_encode($newDates, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
		);
	}

	public function cleanupOutdatedSubsplit(Subsplit $subsplit, string $range): void {
		$metadataPath = "{$this->metadataDir}/outdated-subsplits/{$subsplit->getId()}.json";
		if (file_exists($metadataPath)) {
			$oldDates = json_decode(file_get_contents($metadataPath), true, 512, JSON_THROW_ON_ERROR);
		} else {
			$oldDates = [];
		}
		foreach ($this->filterOutdated($oldDates, $range) as $filePath => $_) {
			$path = $subsplit->getDir() . '/' . $filePath;
			// metadata may be older than the last cleanup
			if (file_exists($path)) {
				unlink($path);
			}
		}
	}

	/**
	 * @param string[] $dates Dates (`Y-m-d`) when items became outdated, indexed by item ID.
	 * @param string $range Relative date (like `-1 year`).
	 * @return string[] Items which became outdated before given range.
	 */
	private function filterOutdated(array $dates, string $range): array {
		$timestamp = strtotime($range);
		if ($timestamp === false || $timestamp > time()) {
			throw new InvalidArgumentException('Range must be a date in the past (like `-1 year`), ' . readable::value($range) . ' given.');
		}
		$maxDate = date('Y-m-d', $timestamp);
		return array_filter($dates, static function (string $date) use ($maxDate) {
			return $date <= $maxDate;
		});
	}

	public function saveTranslations(MessageCatalogue $catalogue, string $path): void {
		$dumper = new JsonFileDumper();
		$dumper->setRelativePathTemplate('%domain%.%extension%');
		$dumper->dump($catalogue, [
			'path' => $path,
			'as_tree' => true,
			'json_encoding' => JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
		]);
	}

	private function validateSourcesChanges(MessageCatalogue $catalogue): void {
		if (getenv('CI')) {
			return;
		}
		foreach ($this->getExtensionsComponents() as $component) {
			if (!file_exists($this->getComponentSourcePath($component->getId()))) {
				continue;
			}
			$new = ArrayConverter::expandToTree($catalogue->all($component->getId()));
			if (empty($new)) {
				// this may happen when the extension repo is removed
				continue;
			}
			$old = json_decode(file_get_contents($this->getComponentSourcePath($component->getId())), true, 512, JSON_THROW_ON_ERROR);
			if ($old !== $new) {
				$extension = Yii::$app->extensionsRepository->getExtension($component->getId());
				if ($extension === null) {
					throw new Exception("Unable to find extension for '{$component->getId()}' component.");
				}
				if (!$extension->verifyName()) {
					// If name was changed, ignore new source. Such cases should be handled manually - verifyName()
					// will open issue about it on issue tracker.
					// @see https://github.com/rob006-software/flarum-translations-builder/issues/6
					$catalogue->replace(
						(new ArrayLoader())->load($old, 'en', $component->getId())->all($component->getId()),
						$component->getId()
					);
				}
			}
		}
	}

	public function isConstraintSupported(string $constraint): ?bool {
		$unclear = false;
		foreach ($this->getUnsupportedVersions() as $release) {
			if (Semver::satisfies($release, $constraint)) {
				$unclear = true;
			}
		}
		foreach ($this->getSupportedVersions() as $release) {
			if (Semver::satisfies($release, $constraint)) {
				return $unclear ? null : true;
			}
		}

		return false;
	}
}
