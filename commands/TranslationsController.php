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

namespace app\commands;

use app\components\ConsoleController;
use app\components\dayjs\DayjsConfigGenerator;
use app\components\dayjs\DayjsLocaleProvider;
use app\components\inheritors\InheritorInterface;
use app\components\inheritors\InheritorsStatusGenerator;
use app\components\readme\ComposerJsonGenerator;
use app\components\release\ReleasePullRequestGenerator;
use app\components\translations\TranslationsImporter;
use app\helpers\FlarumVersion;
use app\models\Repository;
use app\models\Subsplit;
use app\models\Translations;
use Composer\Semver\VersionParser;
use mindplay\readable;
use Throwable;
use Yii;
use yii\base\Exception;
use yii\base\InvalidArgumentException;
use yii\console\ExitCode;
use yii\helpers\Console;
use function array_merge;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function ltrim;
use function preg_match;
use function version_compare;

/**
 * Class TranslationsController.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
final class TranslationsController extends ConsoleController {

	public $defaultAction = 'update';

	/** @var string Age of outdated translations removed by `translations/prepare-minor-release`. */
	public $range = '-1 year';

	public function options($actionID) {
		$options = array_merge(parent::options($actionID), [
			'commit',
			'push',
			'verbose',
			'frequency',
			'update',
		]);
		if ($actionID === 'prepare-minor-release') {
			$options[] = 'range';
		}

		return $options;
	}

	public function actionUpdate(string $configFile = '@app/translations/config.php') {
		$translations = $this->getTranslations($configFile);
		$token = __METHOD__ . '#' . $translations->getHash();
		if ($this->isLimited($token)) {
			return;
		}
		$catalogue = $translations->updateSources();
		foreach ($translations->getLanguages() as $language) {
			$translations->updateComponents($language, $catalogue);
		}

		$flarumVersion = FlarumVersion::lineName();
		$this->postProcessRepository(
			$translations->getRepository(),
			"[{$flarumVersion}] Update sources from extensions"
		);
		$this->updateLimit($token);
	}

	public function actionSplit(array $subsplits = [], string $configFile = '@app/translations/config.php') {
		$translations = $this->getTranslations($configFile);
		$token = __METHOD__ . '#' . $translations->getTranslationsHash() . $translations->getHash();
		if ($this->isLimited($token)) {
			return;
		}

		if (empty($subsplits)) {
			$subsplits = $translations->getSubsplits();
		} else {
			foreach ($subsplits as $key => $subsplitId) {
				$subsplits[$key] = $translations->getSubsplit($subsplitId);
			}
		}

		$hasErrors = false;
		foreach ($subsplits as $subsplit) {
			$subsplitToken = __METHOD__ . '#' . $subsplit->getId() . '#' . $subsplit->getTranslationsHash($translations);
			if ($this->isLimited($subsplitToken)) {
				continue;
			}

			try {
				// acquire repository lock outside of try/finally below - there is nothing to release if this fails
				$repository = $subsplit->getRepository();
			} catch (Throwable $exception) {
				$hasErrors = true;
				$this->reportError($subsplit, $exception);
				continue;
			}

			try {
				$repository->update();
				$this->syncSubsplit($subsplit, $repository, $translations);
				$subsplit->markAsProcessed($translations);
				if ($subsplit->hasReleaseGenerator()) {
					(new ReleasePullRequestGenerator($subsplit, $translations))->generate();
				}
			} catch (Throwable $exception) {
				$hasErrors = true;
				$this->reportError($subsplit, $exception);
				continue;
			} finally {
				Yii::$app->locks->releaseRepoLock($repository->getPath());
			}

			$this->updateLimit($subsplitToken);
		}

		// do not mark the whole run as done if some subsplits failed - they should be retried on the next run
		if (!$hasErrors) {
			$this->updateLimit($token);
		}
	}

	/**
	 * Updates Day.js locale in `config.js` of language packs to the latest Day.js 1.x release. Only language packs (or
	 * variants of multi-language packs) with `dayjsLocale` in config are updated, and only if the locale has actually
	 * changed (new Day.js release alone does not change anything). Links to Day.js locale source in README are updated
	 * together with `config.js`.
	 */
	public function actionUpdateDayjs(array $subsplits = [], string $configFile = '@app/translations/config.php') {
		$translations = $this->getTranslations($configFile);
		$provider = new DayjsLocaleProvider();
		$version = $provider->getLatestVersion();
		$subsplits = (static function (iterable $subsplits) {
			foreach ($subsplits as $subsplit) {
				if (!empty($subsplit->getDayjsTargets())) {
					yield $subsplit;
				}
			}
		})($this->resolveSubsplits($translations, $subsplits));

		$this->updateSubsplitsFiles(
			$subsplits,
			'Day.js translations',
			"Update Day.js translations to $version",
			function (Subsplit $subsplit, Repository $repository) use ($provider, $version) {
				$changed = false;
				$hasReadmeLink = false;
				$readmes = [];
				foreach ($subsplit->getReadmeFiles() as $path => $_) {
					$readmes[$path] = file_get_contents($path);
				}
				foreach ($subsplit->getDayjsTargets() as $target) {
					$locale = $target->getDayjsLocale();
					$generator = new DayjsConfigGenerator($version, $locale, $provider->getLocaleScript($version, $locale));
					$configPath = $repository->getPath() . $target->getPath() . '/config.js';
					if (file_exists($configPath) && $generator->isUpToDate(file_get_contents($configPath))) {
						continue;
					}

					$changed = true;
					file_put_contents($configPath, $generator->generate());
					foreach ($readmes as $path => $readme) {
						$updatedReadme = $generator->updateReadme($readme);
						if ($updatedReadme !== null) {
							$readmes[$path] = $updatedReadme;
							$hasReadmeLink = true;
						}
					}
				}

				if ($changed) {
					foreach ($readmes as $path => $readme) {
						file_put_contents($path, $readme);
					}
					if (!$hasReadmeLink) {
						echo Console::renderColoredString("%y{$subsplit->getId()}: README does not contain link to Day.js locale source.%n"), "\n";
					}
				}
				if ($this->verbose) {
					echo $changed
						? "{$subsplit->getId()}: Day.js translations updated to $version.\n"
						: "{$subsplit->getId()}: Day.js translations are up to date.\n";
				}
			}
		);
	}

	public function actionInherit(array $inheritors = [], string $configFile = '@app/translations/config.php') {
		$translations = $this->getTranslations($configFile);

		if (empty($inheritors)) {
			$inheritors = $translations->getInheritors();
		} else {
			foreach ($inheritors as $key => $inheritorId) {
				$inheritors[$key] = $translations->getInheritor($inheritorId);
			}
		}

		foreach ($inheritors as $inheritor) {
			assert($inheritor instanceof InheritorInterface);
			$inheritorToken = __METHOD__ . '#' . $inheritor->getId() . '#' . $inheritor->getHash();
			if ($this->isLimited($inheritorToken)) {
				continue;
			}
			$inheritor->inherit();
			$this->postProcessRepository(
				$translations->getRepository(),
				strtr('[{flarumVersion}] Inherit translations from {sourceLabel}', [
					'{flarumVersion}' => FlarumVersion::lineName(),
					'{sourceLabel}' => $inheritor->getInheritFromLabel(),
				])
			);

			// generate hash again, since inheritance may change the `inheritToTranslations` directory, and hash depends on it
			$inheritorToken = __METHOD__ . '#' . $inheritor->getId() . '#' . $inheritor->getHash();
			$this->updateLimit($inheritorToken);
		}
	}

	public function actionUpdateInheritorsStatus(string $configFile = '@app/translations/config.php') {
		$translations = $this->getTranslations($configFile);

		$token = __METHOD__ . '#' . $translations->getHash() . '#' . $translations->getSourcesHash();
		$inheritors = [];
		foreach ($translations->getInheritors() as $inheritor) {
			$inheritors[] = $inheritor;
			$token .= '#' . $inheritor->getHash();
		}
		if ($this->isLimited($token)) {
			return;
		}

		$generator = new InheritorsStatusGenerator($translations->getRepository()->getPath() . '/status/inheritors');
		$generator->generate($inheritors);

		$flarumVersion = FlarumVersion::lineName();
		$this->postProcessRepository(
			$translations->getRepository(),
			"[{$flarumVersion}] Update inherited translations status"
		);
		$this->updateLimit($token);
	}

	public function actionImport(string $source, string $component, string $language, string $configFile = '@app/translations/config.php') {
		$translations = $this->getTranslations($configFile);
		$importer = new TranslationsImporter($translations, $translations->getComponent($component));
		$importer->import(Yii::getAlias($source), $language);

		$this->postProcessRepository(
			$translations->getRepository(),
			strtr('[{flarumVersion}] Importing "{component}" component from "{source}"', [
				'{flarumVersion}' => FlarumVersion::lineName(),
				'{component}' => $component,
				'{source}' => $source,
			])
		);
	}

	public function actionUpdateOutdatedTranslationsMetadata(string $configFile = '@app/translations/config.php') {
		$translations = $this->getTranslations($configFile);
		foreach ($translations->getLanguages() as $language) {
			$translations->updateOutdatedTranslationsMetadata($language);
		}

		$flarumVersion = FlarumVersion::lineName();
		$this->postProcessRepository(
			$translations->getRepository(),
			"[{$flarumVersion}] Update outdated translations metadata"
		);
	}

	public function actionUpdateOutdatedSubsplitsMetadata(string $configFile = '@app/translations/config.php') {
		$translations = $this->getTranslations($configFile);
		foreach ($translations->getSubsplits() as $subsplit) {
			try {
				$repository = $subsplit->getRepository();
			} catch (Throwable $exception) {
				$this->reportError($subsplit, $exception);
				continue;
			}

			try {
				$repository->update();
				$translations->updateOutdatedSubsplitMetadata($subsplit);
			} catch (Throwable $exception) {
				$this->reportError($subsplit, $exception);
			} finally {
				Yii::$app->locks->releaseRepoLock($repository->getPath());
			}
		}

		$flarumVersion = FlarumVersion::lineName();
		$this->postProcessRepository(
			$translations->getRepository(),
			"[{$flarumVersion}] Update outdated subsplits metadata"
		);
	}

	/**
	 * Prepares a new minor release of language packs:
	 *
	 * 1. Removes translations and files of language packs which became outdated before `--range` (a year ago by default).
	 * 2. Bumps minor version in `metadata/versions.json`. This is skipped if the current minor version was not released
	 *    yet, so it is safe to run this command again (for example if it failed for some language packs).
	 * 3. Changes required Flarum version in `composer.json` and README.
	 * 4. Creates release pull requests, or updates existing ones. Nothing is released until they are merged.
	 *
	 * Without `--push` everything is changed only in local repositories and pull requests are not created. It is
	 * recommended to use `automation/pause` first.
	 *
	 * @param string $flarumVersion Minimal required Flarum version (like `2.1` or `^2.1.3`).
	 */
	public function actionPrepareMinorRelease(string $flarumVersion, array $subsplits = [], string $configFile = '@app/translations/config.php') {
		$constraint = $this->createFlarumConstraint($flarumVersion);
		$translations = $this->getTranslations($configFile);
		foreach ($translations->getComponents() as $component) {
			if (!file_exists($translations->getComponentSourcePath($component->getId()))) {
				throw new Exception("There are no sources for '{$component->getId()}' component yet. Run `./yii translations/update --push` first.");
			}
		}

		$subsplitIds = [];
		foreach ($this->resolveSubsplits($translations, $subsplits) as $subsplit) {
			try {
				$repository = $subsplit->getRepository();
			} catch (Throwable $exception) {
				$this->reportError($subsplit, $exception);
				continue;
			}

			try {
				$repository->update();
				$this->validateFlarumConstraint($subsplit, $constraint);
				// refresh metadata, to not remove files and translations which are used again since its last update
				$translations->updateOutdatedSubsplitMetadata($subsplit);
				foreach ($subsplit->getLanguages() as $language) {
					$translations->updateOutdatedTranslationsMetadata($language);
					$translations->cleanupOutdatedTranslations($language, $this->range);
				}
				if ($subsplit->hasReleaseGenerator() && $subsplit->createReleaseGenerator($translations)->isCurrentVersionReleased()) {
					$version = $translations->bumpReleaseMinorVersion($subsplit->getId());
					if ($this->verbose) {
						echo "{$subsplit->getId()}: release version bumped to $version.\n";
					}
				}
				$subsplitIds[] = $subsplit->getId();
			} catch (Throwable $exception) {
				$this->reportError($subsplit, $exception);
			} finally {
				Yii::$app->locks->releaseRepoLock($repository->getPath());
			}
		}
		if (empty($subsplitIds)) {
			return ExitCode::UNSPECIFIED_ERROR;
		}
		$translations->saveReleaseVersions();

		// versions need to be pushed before language packs - otherwise these changes could be released as a patch version
		$flarumLine = FlarumVersion::lineName();
		$this->postProcessRepository(
			$translations->getRepository(),
			"[{$flarumLine}] Cleanup outdated translations and bump release versions"
		);

		// Load everything again to use new versions and to acquire locks for repositories of language packs again.
		// Do not update repository - it would discard changes if they were not committed.
		Yii::$app->locks->releaseRepoLock($translations->getRepository()->getPath());
		$this->update = false;
		$translations = $this->getTranslations($configFile);
		$translations->getRepository();

		foreach ($subsplitIds as $subsplitId) {
			$subsplit = $translations->getSubsplit($subsplitId);
			try {
				$repository = $subsplit->getRepository();
			} catch (Throwable $exception) {
				$this->reportError($subsplit, $exception);
				continue;
			}

			try {
				$repository->update();
				$translations->cleanupOutdatedSubsplit($subsplit, $this->range);
				$this->commitRepository($repository, 'Cleanup outdated components');

				$composerJson = $subsplit->getComposerJsonContent();
				$composerJson['require']['flarum/core'] = $constraint;
				file_put_contents(
					$repository->getPath() . '/' . ComposerJsonGenerator::FILE,
					(new ComposerJsonGenerator($subsplit, $translations, $composerJson))->generate()
				);
				$this->commitRepository($repository, "Require Flarum $constraint");

				$this->syncSubsplit($subsplit, $repository, $translations);
				if ($this->push) {
					$subsplit->markAsProcessed($translations);
					if ($subsplit->hasReleaseGenerator()) {
						(new ReleasePullRequestGenerator($subsplit, $translations))->generate();
					}
				}
			} catch (Throwable $exception) {
				$this->reportError($subsplit, $exception);
			} finally {
				Yii::$app->locks->releaseRepoLock($repository->getPath());
			}
		}
	}

	private function createFlarumConstraint(string $version): string {
		$constraint = '^' . ltrim($version, '^');
		if (!preg_match('/^\^(\d+)\.\d+(\.\d+)?$/', $constraint, $matches)) {
			throw new InvalidArgumentException('Invalid Flarum version: ' . readable::value($version) . '. Use `x.y` or `x.y.z` format.');
		}
		if ((int) $matches[1] !== FlarumVersion::majorVersion()) {
			throw new InvalidArgumentException("Flarum $version does not belong to " . FlarumVersion::lineName() . ' line.');
		}

		return $constraint;
	}

	/**
	 * Makes sure that required Flarum version is not lowered by mistake.
	 */
	private function validateFlarumConstraint(Subsplit $subsplit, string $constraint): void {
		$parser = new VersionParser();
		$current = $subsplit->getComposerJsonContent()['require']['flarum/core'];
		$currentVersion = $parser->parseConstraints($current)->getLowerBound()->getVersion();
		$newVersion = $parser->parseConstraints($constraint)->getLowerBound()->getVersion();
		if (version_compare($newVersion, $currentVersion, '<')) {
			throw new InvalidArgumentException("Language pack already requires newer version of Flarum ($current).");
		}
	}

	/**
	 * Updates translations and README in language pack, and pushes these changes.
	 */
	private function syncSubsplit(Subsplit $subsplit, Repository $repository, Translations $translations): void {
		$subsplit->split($translations);
		$this->commitRepository(
			$repository,
			$subsplit->processCommitMessage($translations, 'Sync translations with main repository')
		);
		// update README in the same run, so release PR created later never misses status update
		$subsplit->updateReadme($translations);
		$this->commitRepository($repository, 'Update README');
		$this->pushRepository($repository);
	}

	private function reportError(Subsplit $subsplit, Throwable $exception): void {
		Yii::warning("An error occurred while processing {$subsplit->getId()} subsplit: {$exception->getMessage()}");
		Yii::error($exception);
		echo Console::renderColoredString("%r{$subsplit->getId()}: {$exception->getMessage()}%n"), "\n";
	}
}
