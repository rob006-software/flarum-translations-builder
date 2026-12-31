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

namespace app\commands;

use app\components\ConsoleController;
use Yii;

/**
 * Pauses and resumes automated work (queue and cron) of this instance.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
final class AutomationController extends ConsoleController {

	public $defaultAction = 'status';

	/**
	 * Stops processing of queue and cron batches until `automation/resume` is called. Jobs can be still added to queue
	 * (by webhook or commands executed manually) - they will be processed after resuming. Work which has already
	 * started is not interrupted.
	 */
	public function actionPause(string $reason = '') {
		if (Yii::$app->automationLock->isPaused()) {
			echo 'Automation is already paused: ', Yii::$app->automationLock->getDescription(), "\n";
			return;
		}

		Yii::$app->automationLock->pause($reason);
		echo "Automation paused.\n";
		$this->printRunningJobs();
	}

	/**
	 * Restores normal operation after `automation/pause`.
	 */
	public function actionResume() {
		if (!Yii::$app->automationLock->isPaused()) {
			echo "Automation is not paused.\n";
			return;
		}

		Yii::$app->automationLock->resume();
		echo "Automation resumed.\n";
	}

	public function actionStatus() {
		$description = Yii::$app->automationLock->getDescription();
		echo $description === null ? "Automation is running.\n" : "Automation is paused: $description\n";
		$this->printRunningJobs();
	}

	private function printRunningJobs(): void {
		$count = Yii::$app->queue->getReservedCount();
		if ($count > 0) {
			echo "Jobs being processed right now (or waiting for retry): $count.\n";
		}
	}
}
