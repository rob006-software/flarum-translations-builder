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
use app\helpers\FlarumVersion;
use app\models\Repository;
use Symfony\Component\Process\Process;
use Yii;
use yii\console\ExitCode;
use function array_merge;
use const APP_ROOT;

/**
 * Class SelfUpdateController.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
final class SelfUpdateController extends ConsoleController {

	public $defaultAction = 'run';

	/** @var bool Run even if automation is paused. */
	public $force = false;

	public function options($actionID) {
		return array_merge(parent::options($actionID), [
			'update',
			'force',
		]);
	}

	/**
	 * Updates builder and translations repository. Every cron batch starts with this command and continues only if it
	 * succeeds, so it fails when automation is paused - this blocks the whole batch.
	 */
	public function actionRun() {
		if (!$this->force && Yii::$app->automationLock->isPaused()) {
			echo 'Automation is paused: ', Yii::$app->automationLock->getDescription(), "\n",
				"Use `./yii automation/resume` to resume it, or `--force=1` to update anyway.\n";
			return ExitCode::TEMPFAIL;
		}

		$repository = new Repository(Yii::$app->params['repository'], 'master', APP_ROOT);
		$repository->update();

		$process = new Process(['/usr/local/bin/composer', 'install'], APP_ROOT);
		$process->setTimeout(5 * 60);
		$process->mustRun();

		if ($this->update) {
			Yii::$app->locks->acquireRepoLock(APP_ROOT . '/translations');
			$translationsRepository = new Repository(
				Yii::$app->params['translationsRepository'],
				FlarumVersion::branch(),
				APP_ROOT . '/translations'
			);
			$translationsRepository->update();
		}
	}
}
