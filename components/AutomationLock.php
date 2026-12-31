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

namespace app\components;

use Yii;
use yii\base\Component;
use function clearstatcache;
use function date;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function trim;
use function unlink;

/**
 * Switch for pausing all automated work (queue and cron) of this instance, see `automation/*` commands.
 *
 * Existence of the lock file means that automation is paused. `./cron` script checks this file directly, so path needs
 * to be changed in both places.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
class AutomationLock extends Component {

	/** @var string */
	public $path = '@runtime/automation-paused';

	public function init(): void {
		parent::init();

		$this->path = Yii::getAlias($this->path);
	}

	public function isPaused(): bool {
		// PHP caches information about existing files - without this, queue worker would never notice that lock was removed
		clearstatcache(true, $this->path);
		return file_exists($this->path);
	}

	public function pause(string $reason = ''): void {
		file_put_contents($this->path, trim(date('Y-m-d H:i:s') . " $reason") . "\n");
	}

	public function resume(): void {
		if ($this->isPaused()) {
			unlink($this->path);
		}
	}

	/**
	 * @return string|null Date and reason of the pause, or `null` if automation is not paused.
	 */
	public function getDescription(): ?string {
		return $this->isPaused() ? trim(file_get_contents($this->path)) : null;
	}
}
