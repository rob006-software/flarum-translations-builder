<?php

/*
 * This file is part of the flarum-translations-builder.
 *
 * Copyright (c) 2022 Robert Korulczyk <robert@korulczyk.pl>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

declare(strict_types=1);

namespace app\helpers;

use mindplay\readable;
use yii\base\InvalidArgumentException;
use yii\helpers\StringHelper as BaseStringHelper;
use function explode;
use function strpos;
use function substr;

/**
 * Class StringHelper.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
class StringHelper extends BaseStringHelper {

	public static function getBetween(string $string, string $start, string $end): ?string {
		$parts = explode($start, $string, 2);
		if (isset($parts[1])) {
			return explode($end, $parts[1], 2)[0];
		}

		return null;
	}

	/**
	 * Replaces content between `$start` and `$end` markers (markers are kept).
	 *
	 * @throws InvalidArgumentException If `$string` does not contain markers.
	 */
	public static function replaceBetween(string $string, string $start, string $end, string $replacement): string {
		$positionStart = strpos($string, $start);
		if ($positionStart === false) {
			throw new InvalidArgumentException('$string does not contain ' . readable::value($start) . '.');
		}
		$positionEnd = strpos($string, $end, $positionStart);
		if ($positionEnd === false) {
			throw new InvalidArgumentException('$string does not contain ' . readable::value($end) . '.');
		}

		return substr($string, 0, $positionStart) . $start . $replacement . substr($string, $positionEnd);
	}
}
