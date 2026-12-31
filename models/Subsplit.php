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

use app\components\readme\ReadmeGenerator;
use app\components\readme\ReadmeSectionsGenerator;
use app\components\release\ReleaseGenerator;
use app\helpers\FlarumVersion;
use app\helpers\StringHelper;
use Dont\DontCall;
use Dont\DontCallStatic;
use Dont\DontGet;
use Dont\DontSet;
use Yii;
use yii\base\InvalidConfigException;
use function array_keys;
use function arsort;
use function basename;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function in_array;
use function is_array;
use function json_decode;
use function preg_match;
use function strpos;
use const JSON_THROW_ON_ERROR;

/**
 * Class Subsplit.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
abstract class Subsplit {

	use DontCall;
	use DontCallStatic;
	use DontGet;
	use DontSet;

	private $id;
	private $repository;
	private $branch;
	private $path;
	private $releaseVersion;
	private $repositoryUrl;
	private $locale;
	private $defaultLocale;
	private $maintainers;
	private $weblateMaintainers;
	private $discussThreadId;
	private $localeCode;
	private $customExtendPhp;

	public function __construct(
		string $id,
		$repository,
		string $branch,
		string $path,
		?string $releaseVersion,
		array $maintainers,
		array $weblateMaintainers,
		?int $discussThreadId = null,
		?string $localeCode = null,
		array $customExtendPhp = []
	) {
		$this->id = $id;
		$this->branch = $branch;
		$this->path = $path;
		$this->releaseVersion = $releaseVersion;
		if (is_array($repository)) {
			$this->repositoryUrl = $repository[0];
			$this->repository = $repository;
		} elseif ($repository instanceof Repository) {
			$this->repositoryUrl = $repository->getRemote();
			$this->repository = $repository;
		} else {
			$this->repositoryUrl = $repository;
			$this->repository = [$repository, $branch, static::generateRepositoryPath($id, $repository)];
		}
		$this->maintainers = $maintainers;
		$this->weblateMaintainers = $weblateMaintainers;
		$this->discussThreadId = $discussThreadId;
		$this->localeCode = $localeCode;
		$this->customExtendPhp = $customExtendPhp;
	}

	/**
	 * Creates subsplit from its config (from `config/translations/subsplits.php`).
	 *
	 * @param array $config Subsplit config with `branch` from `metadata/branches.json` of translations repository.
	 * @param string|null $releaseVersion Version from `metadata/versions.json` of translations repository.
	 */
	abstract public static function createFromConfig(string $id, array $config, ?string $releaseVersion): Subsplit;

	public static function generateRepositoryPath(string $subsplitId, string $repositoryUrl): string {
		$repoDirectory = $subsplitId . '__' . strtr($repositoryUrl, [
				'/' => '-',
				':' => '-',
				'.' => '-',
				'@' => '-',
				'?' => '-',
			]);
		return APP_ROOT . "/runtime/subsplits/$repoDirectory";
	}

	public function setRepository(Repository $repository): void {
		$this->repository = $repository;
	}

	public function getRepository(): Repository {
		if (is_array($this->repository)) {
			Yii::$app->locks->acquireRepoLock($this->repository[2]);
			$this->repository = new Repository(...$this->repository);
		}
		return $this->repository;
	}

	public function getRepositoryUrl(): string {
		return $this->repositoryUrl;
	}

	/**
	 * @return string Branch used by this subsplit (from `metadata/branches.json` of translations repository).
	 */
	public function getBranch(): string {
		return $this->branch;
	}

	public function getLocale(): SubsplitLocale {
		if ($this->locale === null) {
			$this->locale = new SubsplitLocale($this->getLanguage(),self::getLocalePath($this->id), self::getLocalePath('en'));
		}
		return $this->locale;
	}

	/**
	 * Locale with default (English) phrases, ignoring subsplit-specific translations.
	 */
	public function getDefaultLocale(): SubsplitLocale {
		if ($this->defaultLocale === null) {
			$this->defaultLocale = new SubsplitLocale('en', null, self::getLocalePath('en'));
		}
		return $this->defaultLocale;
	}

	/**
	 * @return string[] Codes of all languages included in this subsplit.
	 */
	abstract public function getLanguages(): array;

	/**
	 * @return string Code of main language of this subsplit. Also used for formatting localized phrases (plural rules etc.).
	 */
	abstract public function getLanguage(): string;

	private static function getLocalePath(string $id): string {
		return APP_ROOT . "/resources/locale/subsplits/$id.json";
	}

	public function getId(): string {
		return $this->id;
	}

	public function getPath(): string {
		return $this->path;
	}

	public function getDir(): string {
		return $this->getRepository()->getPath();
	}

	public function getMaintainers(): array {
		return $this->maintainers;
	}

	/**
	 * @return string[] Usernames of maintainers on Weblate.
	 */
	public function getWeblateMaintainers(): array {
		return $this->weblateMaintainers;
	}

	/**
	 * ID of discussion on Flarum forum, where releases of this language pack are announced.
	 */
	public function getDiscussThreadId(): ?int {
		return $this->discussThreadId;
	}

	/**
	 * @return string Locale code registered by language pack in Flarum (`extra.flarum-locale.code` in `composer.json`).
	 * Forums store it in settings and users preferences, so it must never change for existing language pack.
	 */
	public function getLocaleCode(): string {
		return $this->localeCode ?? $this->id;
	}

	/**
	 * @return bool Whether language pack has custom `extend.php` for current Flarum version (`customExtendPhp` in
	 * subsplits config) - such file is not generated by `readme/update-extend` command.
	 */
	public function hasCustomExtendPhp(): bool {
		return in_array(FlarumVersion::version(), $this->customExtendPhp, true);
	}

	abstract public function isValidForComponent(Component $component): bool;

	abstract public function getTranslationsHash(Translations $translations): string;

	abstract public function split(Translations $translations): void;

	abstract public function createReadmeGenerator(SubsplitLocale $locale): ReadmeGenerator;

	/**
	 * @return SubsplitLocale[] Locales of README files indexed by file path: `README.md` is always in English, optional
	 * translated copies (like `README-pl.md`) use phrases from `resources/locale/subsplits/`.
	 */
	public function getReadmeFiles(): array {
		$files = [$this->getDir() . '/README.md' => $this->getDefaultLocale()];
		foreach (glob($this->getDir() . '/README-*.md') as $path) {
			$files[$path] = $this->getLocale();
		}

		return $files;
	}

	/**
	 * Updates generated parts of README files: translations status tables (between
	 * `<!-- {group}-extensions-list-start -->` and `<!-- {group}-extensions-list-stop -->` markers) and sections
	 * supported by {@see ReadmeSectionsGenerator}. Does not update, commit or push repository.
	 */
	public function updateReadme(Translations $translations): void {
		foreach ($this->getReadmeFiles() as $path => $locale) {
			$readme = file_get_contents($path);
			$updated = $this->updateReadmeStatus($translations, $readme, $locale);
			$updated = (new ReadmeSectionsGenerator($this, $translations, $locale))->update($updated);
			if ($updated !== $readme) {
				file_put_contents($path, $updated);
			}
		}
	}

	private function updateReadmeStatus(Translations $translations, string $readme, SubsplitLocale $locale): string {
		foreach (ReadmeGenerator::GROUPS as $group) {
			$start = "<!-- {$group}-extensions-list-start -->";
			$end = "<!-- {$group}-extensions-list-stop -->";
			if (strpos($readme, $start) === false || strpos($readme, $end) === false) {
				continue;
			}

			$generator = $this->createReadmeGenerator($locale);
			foreach ($translations->getExtensionsComponents() as $component) {
				if ($this->isValidForComponent($component) && $this->hasTranslationForComponent($component)) {
					$extension = Yii::$app->extensionsRepository->getExtension($component->getId());
					if ($extension !== null && ReadmeGenerator::isValidForGroup($extension, $group)) {
						$generator->addExtension($extension);
					}
				}
			}

			$readme = StringHelper::replaceBetween($readme, $start, $end, $generator->generate());
		}

		return $readme;
	}

	/**
	 * @return LanguageSubsplit[] Subsplit itself or its variants (for multi-language subsplit), which have Day.js
	 * translations in `config.js` managed by `translations/update-dayjs` command. Does not initialize repository.
	 */
	abstract public function getDayjsTargets(): array;

	public function hasReleaseGenerator(): bool {
		return $this->releaseVersion !== null;
	}

	/**
	 * @return string|null Major and minor version (like `1.4`) used for new releases, or `null` if releases are not
	 * enabled for this subsplit.
	 * @see Translations::getReleaseVersion()
	 */
	public function getReleaseVersion(): ?string {
		return $this->releaseVersion;
	}

	public function createReleaseGenerator(Translations $translations): ReleaseGenerator {
		if ($this->releaseVersion === null) {
			throw new InvalidConfigException('Release version is not configured for this subsplit.');
		}

		return new ReleaseGenerator($this, $translations);
	}

	/**
	 * @return string[]
	 */
	abstract protected function getSourcesPaths(Translations $translations): array;

	public function hasTranslationForComponent(Component $component): bool {
		return file_exists($this->getDir() . $this->getPath() . "/{$component->getId()}.yml");
	}

	public function processCommitMessage(Translations $translations, string $commitMessage): string {
		$authors = $this->getAuthorsSinceLastChange($translations);
		if (empty($authors)) {
			return $commitMessage;
		}

		$commitMessage .= "\n\n";
		foreach ($authors as $author) {
			$commitMessage .= "\nCo-authored-by: $author";
		}

		return $commitMessage;
	}

	private function getAuthorsSinceLastChange(Translations $translations): array {
		$lastCommit = $this->getLastProcessedHash();
		if ($lastCommit === null) {
			return [];
		}

		$authors = [];
		foreach ($this->getSourcesPaths($translations) as $path) {
			$response = $translations->getRepository()
				->getShortlog('-sne', '--no-merges', "$lastCommit..HEAD", '--', $path);
			$authors = $this->processAuthors($response, $authors);
		}

		// no need to include bot - he is already author of the commit
		unset($authors[$this->getRepository()->getCurrentAuthor()]);
		arsort($authors);
		return array_keys($authors);
	}

	private function processAuthors(string $input, array $authors): array {
		foreach (explode("\n", $input) as $row) {
			$row = trim($row);
			if (preg_match('/\s*(\d+)\s*(.*)/', $row, $matches)) {
				$count = (int) trim($matches[1]);
				$author = trim($matches[2]);
				$authors[$author] = $count + ($authors[$author] ?? 0);
			}
		}

		return $authors;
	}

	protected function getLastProcessedHash(): ?string {
		$cache = Yii::$app->cache->get($this->getLastProcessedHashCacheKey());
		return $cache === false ? null : $cache;
	}

	protected function setLastProcessedHash(string $hash): void {
		Yii::$app->cache->set($this->getLastProcessedHashCacheKey(), $hash, 30 * 24 * 3600);
	}

	private function getLastProcessedHashCacheKey(): string {
		return static::class . '#' . basename($this->getRepository()->getPath());
	}

	public function markAsProcessed(Translations $translations): void {
		$this->setLastProcessedHash($translations->getRepository()->getCurrentRevisionHash());
	}

	public function getPackageName(): string {
		return $this->getComposerJsonContent()['name'];
	}

	public function getThreadUrl(): ?string {
		return $this->discussThreadId === null ? null : "https://discuss.flarum.org/d/{$this->discussThreadId}";
	}

	public function getComposerJsonContent(): array {
		return json_decode(file_get_contents($this->getRepository()->getPath() . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
	}
}
