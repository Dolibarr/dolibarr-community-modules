#!/usr/bin/php
<?php
/* Copyright (C) 2026    MDW    <mdeweerd@users.noreply.github.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file       dev/translation/check_translations_differ.php
 * \brief      Checks that every language file differs from en_US on at least one key
 * \remarks    Catches the regression of issue #1062: a Transifex sync replaced translated
 *             values with English source text, leaving a language file identical to en_US.
 *             Also detects language files never initialised on Transifex.
 *             Exits 0 when all files differ, 1 otherwise.
 *             Usage: php dev/translation/check_translations_differ.php
 */

if (PHP_SAPI !== 'cli') {
	echo "Error: this script must be run from the command line.\n";
	exit(1);
}

$root = dirname(__DIR__, 2);

/**
 * Parse a .lang file into a key => value map.
 * Comment lines (starting with #) and lines without = are skipped.
 *
 * @param  string  $path  Path to the .lang file
 * @return array<string,string>
 */
function parseLangFile(string $path): array
{
	$entries = array();
	foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
		$line = trim($line);
		if ($line === '' || $line[0] === '#') {
			continue;
		}
		$pos = strpos($line, '=');
		if ($pos === false) {
			continue;
		}
		$key = trim(substr($line, 0, $pos));
		$value = trim(substr($line, $pos + 1));
		$entries[$key] = $value;
	}
	return $entries;
}

/**
 * Read the Transifex organization and project from .tx/config.
 *
 * @param  string  $root  Repository root directory
 * @return array{string,string}  [organization, project]
 */
function transifexOrgProject(string $root): array
{
	$config = $root . '/.tx/config';
	$org = 'dolibarr-association';
	$project = 'dolibarr-community-modules';
	if (is_file($config)) {
		$content = file_get_contents($config);
		if (preg_match('/\[o:([^:]+):p:([^:\]]+)/', $content, $m)) {
			$org = $m[1];
			$project = $m[2];
		}
	}
	return array($org, $project);
}

/**
 * Build the Transifex translate URL for a given language.
 *
 * @param  string  $lang      Language code (e.g. fr_FR)
 * @param  string  $org       Transifex organization
 * @param  string  $project   Transifex project
 * @return string
 */
function transifexUrl(string $lang, string $org, string $project): string
{
	return "https://app.transifex.com/$org/$project/translate/#$lang/";
}

// Discover all modules that have a langs/ directory with an en_US subdirectory.
$modules = array();
foreach (glob($root . '/*', GLOB_ONLYDIR) as $dir) {
	$name = basename($dir);
	if ($name === 'dev' || $name === '.github' || $name === '.agents') {
		continue;
	}
	if (is_dir($dir . '/langs/en_US')) {
		$modules[$name] = $dir . '/langs';
	}
}

if (empty($modules)) {
	echo "No module with langs/en_US found.\n";
	exit(1);
}

list($org, $project) = transifexOrgProject($root);
$failures = array();

foreach ($modules as $module => $langsDir) {
	$enUsFile = $langsDir . '/en_US/' . $module . '.lang';
	if (!is_file($enUsFile)) {
		$candidates = glob($langsDir . '/en_US/*.lang');
		if (empty($candidates)) {
			$failures[] = "$module: no en_US .lang file found";
			continue;
		}
		$enUsFile = $candidates[0];
	}
	$enUs = parseLangFile($enUsFile);

	foreach (glob($langsDir . '/*', GLOB_ONLYDIR) as $langDir) {
		$lang = basename($langDir);
		if ($lang === 'en_US') {
			continue;
		}
		foreach (glob($langDir . '/*.lang') as $file) {
			$entries = parseLangFile($file);
			$differCount = 0;
			foreach ($entries as $key => $value) {
				if (isset($enUs[$key]) && $enUs[$key] !== $value) {
					$differCount++;
				}
			}
			if ($differCount === 0) {
				$failures[] = "$module/$lang/" . basename($file)
					. ': all ' . count($entries) . ' keys identical to en_US'
					. "\n    Translations must be added on Transifex: " . transifexUrl($lang, $org, $project);
			}
		}
	}
}

if (!empty($failures)) {
	echo "Language files identical to en_US (translations lost, see issue #1062):\n";
	foreach ($failures as $failure) {
		echo " - $failure\n";
	}
	echo "\nFix: add the missing translations on Transifex, then run dev/translation/txpull.sh\n";
	exit(1);
}

echo "OK: all language files differ from en_US on at least one key.\n";
exit(0);
