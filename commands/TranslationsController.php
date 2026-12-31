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
use app\components\release\ReleasePullRequestGenerator;
use app\components\translations\TranslationsImporter;
use app\helpers\FlarumVersion;
use app\models\Repository;
use app\models\Subsplit;
use Throwable;
use Yii;
use yii\helpers\Console;
use function array_merge;
use function file_exists;
use function file_get_contents;
use function file_put_contents;

/**
 * Class TranslationsController.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
final class TranslationsController extends ConsoleController {

	public $defaultAction = 'update';

	public function options($actionID) {
		return array_merge(parent::options($actionID), [
			'commit',
			'push',
			'verbose',
			'frequency',
			'update',
		]);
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
				$subsplit->split($translations);
				$this->commitRepository(
					$repository,
					$subsplit->processCommitMessage($translations, 'Sync translations with main repository')
				);
				// update README in the same run, so release PR created below never misses status update
				$subsplit->updateReadme($translations);
				$this->commitRepository($repository, 'Update README');
				$this->pushRepository($repository);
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

	public function actionCleanupOutdatedTranslations(string $range = '-1 year', string $configFile = '@app/translations/config.php') {
		$translations = $this->getTranslations($configFile);
		foreach ($translations->getLanguages() as $language) {
			$translations->cleanupOutdatedTranslations($language, $range);
		}

		$flarumVersion = FlarumVersion::lineName();
		$this->postProcessRepository(
			$translations->getRepository(),
			"[{$flarumVersion}] Cleanup outdated translations"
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

	public function actionCleanupOutdatedSubsplits(string $range = '-1 year', string $configFile = '@app/translations/config.php') {
		$translations = $this->getTranslations($configFile);
		// release lock early, since we're only using config, and these actions can take a while
		Yii::$app->locks->releaseRepoLock($translations->getRepository()->getPath());

		foreach ($translations->getSubsplits() as $subsplit) {
			try {
				$repository = $subsplit->getRepository();
			} catch (Throwable $exception) {
				$this->reportError($subsplit, $exception);
				continue;
			}

			try {
				$repository->update();
				$translations->cleanupOutdatedSubsplit($subsplit, $range);

				$this->postProcessRepository(
					$repository,
					'Cleanup outdated components'
				);
			} catch (Throwable $exception) {
				$this->reportError($subsplit, $exception);
			} finally {
				Yii::$app->locks->releaseRepoLock($repository->getPath());
			}
		}
	}

	// @todo add bumping flarum version (could be required parameter or maybe we could fetch it from `config.php`)
	/**
	 * Removes outdated translations and outdated components from subsplits, and bumps minor version used for new
	 * releases, so these removals will be released as a new minor version. Minor version is bumped only if there
	 * was already a release with the current version - otherwise the next release will use the current version anyway.
	 *
	 * This action is intended to be run once a year.
	 */
	public function actionCleanupOutdated(string $range = '-1 year', string $configFile = '@app/translations/config.php') {
		$translations = $this->getTranslations($configFile);
		foreach ($translations->getLanguages() as $language) {
			$translations->cleanupOutdatedTranslations($language, $range);
		}

		foreach ($translations->getSubsplits() as $subsplit) {
			try {
				$repository = $subsplit->getRepository();
			} catch (Throwable $exception) {
				$this->reportError($subsplit, $exception);
				continue;
			}

			try {
				$repository->update();
				$translations->cleanupOutdatedSubsplit($subsplit, $range);
				$this->postProcessRepository(
					$repository,
					'Cleanup outdated components'
				);
				if ($subsplit->hasReleaseGenerator() && $subsplit->createReleaseGenerator($translations)->isCurrentVersionReleased()) {
					$version = $translations->bumpReleaseMinorVersion($subsplit->getId());
					if ($this->verbose) {
						echo "{$subsplit->getId()}: release version bumped to $version.\n";
					}
				}
			} catch (Throwable $exception) {
				$this->reportError($subsplit, $exception);
			} finally {
				Yii::$app->locks->releaseRepoLock($repository->getPath());
			}
		}
		$translations->saveReleaseVersions();

		$flarumVersion = FlarumVersion::lineName();
		$this->postProcessRepository(
			$translations->getRepository(),
			"[{$flarumVersion}] Cleanup outdated translations and bump release versions"
		);
	}

	private function reportError(Subsplit $subsplit, Throwable $exception): void {
		Yii::warning("An error occurred while processing {$subsplit->getId()} subsplit: {$exception->getMessage()}");
		Yii::error($exception);
		echo Console::renderColoredString("%r{$subsplit->getId()}: {$exception->getMessage()}%n"), "\n";
	}
}
