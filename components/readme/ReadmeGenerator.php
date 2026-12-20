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

namespace app\components\readme;

use app\models\Extension;
use app\models\PremiumExtension;
use Dont\DontCall;
use Dont\DontCallStatic;
use Dont\DontGet;
use Dont\DontSet;
use function in_array;

/**
 * Class ReadmeGenerator.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
abstract class ReadmeGenerator {

	use DontCall;
	use DontCallStatic;
	use DontGet;
	use DontSet;

	/** Groups of extensions lists in READMEs, used in `<!-- {group}-extensions-list-start -->` markers. */
	public const GROUPS = [
		'all',
		'flarum',
		'fof',
		'various',
		'premium',
	];

	private $extensions = [];

	public static function isValidForGroup(Extension $extension, string $group): bool {
		if ($group === 'all') {
			return true;
		}

		if ($group === 'premium') {
			return $extension instanceof PremiumExtension;
		}
		if ($extension instanceof PremiumExtension) {
			return false;
		}

		if (in_array($group, ['flarum', 'fof'], true)) {
			return $group === $extension->getVendor();
		}
		return !in_array($extension->getVendor(), ['flarum', 'fof'], true);
	}

	public function addExtension(Extension $extension): void {
		$this->extensions[] = $extension;
	}

	/**
	 * @return Extension[]
	 */
	protected function getExtensions(): array {
		return $this->extensions;
	}

	abstract public function generate(): string;
}
