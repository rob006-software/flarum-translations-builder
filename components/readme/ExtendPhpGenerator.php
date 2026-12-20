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

use app\models\MultiLanguageSubsplit;
use app\models\Subsplit;
use Dont\DontCall;
use Dont\DontCallStatic;
use Dont\DontGet;
use Dont\DontSet;
use Yii;
use function implode;
use function var_export;

/**
 * Class ExtendPhpGenerator.
 *
 * Generates `extend.php` for language pack repository: plain `LanguagePack` extender, or `LanguagePackWithVariants`
 * from `flarum-lang/utils` for multi-language packs.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
final class ExtendPhpGenerator {

	use DontCall;
	use DontCallStatic;
	use DontGet;
	use DontSet;

	public const FILE = 'extend.php';

	private $subsplit;

	public function __construct(Subsplit $subsplit) {
		$this->subsplit = $subsplit;
	}

	public function generate(): string {
		[$vendor, $repositoryName] = Yii::$app->githubApi->explodeRepoUrl($this->subsplit->getRepositoryUrl());
		$extender = $this->generateExtender();

		return <<<PHP
			<?php

			/*
			 * This file is part of $vendor/$repositoryName.
			 *
			 * For detailed copyright and license information, please view the
			 * LICENSE file that was distributed with this source code.
			 */

			return [
			$extender
			];

			PHP;
	}

	private function generateExtender(): string {
		// @todo add `code()`, `title()` and `direction()` (moved from `composer.json`) when language packs require Flarum 2.1
		if (!$this->subsplit instanceof MultiLanguageSubsplit) {
			return "\tnew Flarum\\Extend\\LanguagePack(),";
		}

		$variants = [];
		foreach ($this->subsplit->getVariantsNativeNames() as $variantId => $name) {
			$variants[] = "\t\t\t" . var_export($variantId, true) . ' => ' . var_export($name, true) . ',';
		}
		$variants = implode("\n", $variants);
		$label = var_export($this->subsplit->getVariantsLabel(), true);
		$defaultVariant = var_export($this->subsplit->getMainVariantId(), true);

		return <<<PHP
				new FlarumLang\\Utils\\Extend\\LanguagePackWithVariants([
					'label' => $label,
					'variants' => [
			$variants
					],
					'defaultVariant' => $defaultVariant,
				]),
			PHP;
	}
}
