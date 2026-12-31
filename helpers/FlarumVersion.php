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

namespace app\helpers;

use Yii;

/**
 * Class Version.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
class FlarumVersion {

	public const V1 = 'v1';
	public const V2 = 'v2';

	public const LATEST = self::V2;

	/**
	 * Versions supported by language packs, from the oldest one. Remove old version from this list when it is no longer
	 * supported - READMEs of language packs will stop mentioning it after running `readme/update-subsplits`.
	 */
	public const SUPPORTED = [
		self::V1,
		self::V2,
	];

	public static function version(): string {
		return Yii::$app->params['flarumVersion'];
	}

	public static function majorVersion(): int {
		switch (Yii::$app->params['flarumVersion']) {
			case self::V2:
				return 2;
			case self::V1:
				return 1;
		}
	}

	/**
	 * @param string|null $version One of version constants, `null` for current version.
	 */
	public static function branch(?string $version = null): string {
		switch ($version ?? self::version()) {
			case self::V2:
				return 'flarum2';
			case self::V1:
				return 'master';
		}
	}

	public static function newPrPrefix(string $prefix = ''): string {
		switch (Yii::$app->params['flarumVersion']) {
			case self::V2:
				return "new2/{$prefix}";
			case self::V1:
				return "new/{$prefix}";
		}
	}

	/**
	 * @param string|null $version One of version constants, `null` for current version.
	 */
	public static function lineName(?string $version = null): string {
		switch ($version ?? self::version()) {
			case self::V2:
				return '2.x';
			case self::V1:
				return '1.x';
		}
	}

	public static function weblateProject(): string {
		switch (Yii::$app->params['flarumVersion']) {
			case self::V2:
				return 'flarum2';
			case self::V1:
				return 'flarum';
		}
	}

	/**
	 * @param string|null $version One of version constants, `null` for current version.
	 * @return string Major and minor version used for the first release of a new language pack.
	 * @see Translations::getReleaseVersion()
	 */
	public static function defaultReleaseVersion(?string $version = null): string {
		switch ($version ?? self::version()) {
			case self::V2:
				return '2.0';
			case self::V1:
				return '1.0';
		}
	}

	public static function composerConstraint(): string {
		switch (Yii::$app->params['flarumVersion']) {
			case self::V2:
				return '^2.0';
			case self::V1:
				return '^1.0';
		}
	}
}
