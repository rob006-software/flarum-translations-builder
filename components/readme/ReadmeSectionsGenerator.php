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

namespace app\components\readme;

use app\helpers\FlarumVersion;
use app\helpers\StringHelper;
use app\models\Subsplit;
use app\models\SubsplitLocale;
use app\models\Translations;
use Composer\Semver\VersionParser;
use Dont\DontCall;
use Dont\DontCallStatic;
use Dont\DontGet;
use Dont\DontSet;
use mindplay\readable;
use RuntimeException;
use Yii;
use function implode;
use function preg_match;
use function strpos;

/**
 * Generates sections of language pack README which depend on config: supported Flarum versions, maintainers and install
 * commands. Only content between `<!-- {section}-start -->` and `<!-- {section}-stop -->` markers is replaced.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
final class ReadmeSectionsGenerator {

	use DontCall;
	use DontCallStatic;
	use DontGet;
	use DontSet;

	private const MAINTAINERS_DISCUSSION_URL = 'https://discuss.flarum.org/d/27519-the-flarum-language-project';

	private $subsplit;
	private $translations;
	private $locale;

	public function __construct(Subsplit $subsplit, Translations $translations, SubsplitLocale $locale) {
		$this->subsplit = $subsplit;
		$this->translations = $translations;
		$this->locale = $locale;
	}

	public function update(string $readme): string {
		$sections = [
			'flarum-lines' => function (): string {
				return $this->generateFlarumLines();
			},
			'flarum-version' => function (): string {
				return $this->generateFlarumVersion();
			},
			'maintainers' => function (): string {
				return $this->generateMaintainers();
			},
			'install-command' => function (): string {
				return $this->generateInstallCommand();
			},
			'unstable-command' => function (): string {
				return $this->generateUnstableCommand();
			},
		];
		foreach ($sections as $section => $generator) {
			$start = "<!-- $section-start -->";
			$stop = "<!-- $section-stop -->";
			if (strpos($readme, $start) !== false && strpos($readme, $stop) !== false) {
				$readme = StringHelper::replaceBetween($readme, $start, $stop, $generator());
			}
		}

		return $readme;
	}

	private function generateFlarumLines(): string {
		$links = [];
		foreach (FlarumVersion::SUPPORTED as $version) {
			$branch = $this->translations->getSubsplitBranch($this->subsplit->getId(), $version);
			if ($version !== FlarumVersion::version() && $branch !== null) {
				$links[] = $this->locale->t('readme.other-version', [
					'version' => FlarumVersion::lineName($version),
					'url' => "https://github.com/{$this->getPackageName()}/tree/$branch",
				]);
			}
		}
		if (empty($links)) {
			// there is only one supported version, so there is nothing to choose from
			return "\n";
		}

		$current = $this->locale->t('readme.current-version', ['version' => FlarumVersion::lineName()]);
		return "\n\n$current\n\n" . implode("\n\n", $links) . "\n\n";
	}

	private function generateFlarumVersion(): string {
		$constraint = $this->subsplit->getComposerJsonContent()['require']['flarum/core'];
		$version = (new VersionParser())->parseConstraints($constraint)->getLowerBound()->getVersion();
		if (!preg_match('/^\d+\.\d+\.\d+/', $version, $matches)) {
			throw new RuntimeException('Unable to detect minimal Flarum version from ' . readable::value($constraint) . ' constraint.');
		}

		return "`$matches[0]`";
	}

	private function generateMaintainers(): string {
		$maintainers = [];
		foreach ($this->subsplit->getMaintainers() as $maintainer) {
			$maintainers[] = "[@$maintainer](https://github.com/$maintainer)";
		}
		if (!empty($maintainers)) {
			return "\n\n{$this->locale->t('readme.maintained', ['maintainers' => implode(', ', $maintainers)])}\n\n";
		}

		return "\n\n{$this->locale->t('readme.unmaintained')}\n\n"
			. "{$this->locale->t('readme.unmaintained-help', ['url' => self::MAINTAINERS_DISCUSSION_URL])}\n\n";
	}

	private function generateInstallCommand(): string {
		return $this->generateCommands("composer require \"{$this->getPackageName()}:*\"");
	}

	/**
	 * `@dev` constraint would not work here - Flarum uses `prefer-stable`, so Composer would install stable release anyway.
	 */
	private function generateUnstableCommand(): string {
		$constraints = [];
		foreach (FlarumVersion::SUPPORTED as $version) {
			if ($this->translations->getSubsplitBranch($this->subsplit->getId(), $version) !== null) {
				$constraints[] = "{$this->translations->getSubsplitMajorVersion($this->subsplit->getId(), $version)}.x-dev";
			}
		}

		return $this->generateCommands(
			"composer require \"{$this->getPackageName()}:" . implode('|', $constraints) . '"',
			'php flarum cache:clear'
		);
	}

	private function generateCommands(string ...$commands): string {
		return "\n\n```console\n" . implode("\n", $commands) . "\n```\n\n";
	}

	private function getPackageName(): string {
		return implode('/', Yii::$app->githubApi->explodeRepoUrl($this->subsplit->getRepositoryUrl()));
	}
}
