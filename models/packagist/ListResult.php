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

namespace app\models\packagist;

use Dont\DontCall;
use Dont\DontCallStatic;
use Dont\DontGet;
use Dont\DontSet;

/**
 * Class ListResult.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
final class ListResult {

	use DontCall;
	use DontCallStatic;
	use DontGet;
	use DontSet;

	/** @var string */
	private $name;
	/** @var string */
	private $repository;
	/** @var bool|string */
	private $abandoned;

	/**
	 * @param bool|string $abandoned
	 */
	public function __construct(string $name, string $repository, $abandoned) {
		$this->name = $name;
		$this->repository = $repository;
		$this->abandoned = $abandoned;
	}

	public function getName(): string {
		return $this->name;
	}

	public function getRepository(): string {
		return $this->repository;
	}

	public function getAbandoned(): ?string {
		if ($this->abandoned === false) {
			return null;
		}

		if ($this->abandoned === true) {
			return '';
		}

		return $this->abandoned;
	}
}
