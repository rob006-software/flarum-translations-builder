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

use app\components\extensions\exceptions\UnprocessableExtensionExceptionInterface;

/**
 * Common operations on extension repositories, implemented by each supported git hosting.
 *
 * @author Robert Korulczyk <robert@korulczyk.pl>
 */
interface GitHostingApi {

	public function isSupportedRepository(string $repositoryUrl): bool;

	/**
	 * Returns canonical `https://` URL of repository (lowercase domain, `git@` URLs converted to `https://`).
	 */
	public function normalizeRepositoryUrl(string $repositoryUrl): string;

	/**
	 * @return string[] Names of all tags pointing to given commit.
	 * @throws UnprocessableExtensionExceptionInterface
	 */
	public function findTagsForCommit(string $repositoryUrl, string $commitHash): array;

	/**
	 * @param string $ref Branch name, tag name or commit hash.
	 */
	public function generateRawUrl(string $repositoryUrl, string $file, string $ref): string;

	/**
	 * Reverse of `generateRawUrl()`.
	 *
	 * @return array|null Array with `repository`, `branch` and `file` keys, or `null` if URL does not belong to this
	 * hosting.
	 */
	public function parseRawUrl(string $url): ?array;

	/**
	 * @return string[] Names of files (without subdirectories) in given directory.
	 * @throws UnprocessableExtensionExceptionInterface
	 */
	public function listDirectoryFiles(string $repositoryUrl, string $path, string $ref): array;
}
