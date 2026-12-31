<?php

// phpcs:ignoreFile

namespace Mobipaid\PrestaShop\Test\Unit;

use Mobipaid\PrestaShop\Test\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class LanguageTest extends TestCase
{
 /** Translation key => English text of every l() call. */
 private static function texts(): array
 {
  preg_match_all("/->l\\('((?:[^'\\\\]|\\\\.)*)'/", (string)file_get_contents(MOBIPAID_MODULE . '/mobipaid.php'), $matches);
  $texts = [];
  foreach ($matches[1] as $text) {
   $texts['<{mobipaid}prestashop>mobipaid_' . md5($text)] = stripslashes($text);
  }

  return $texts;
 }

 public static function files(): array
 {
  $files = [];
  foreach (glob(MOBIPAID_MODULE . '/translations/*.php') as $file) {
   if ('index.php' !== basename($file)) {
    $files[basename($file, '.php')] = [$file];
   }
  }

  return $files;
 }

 #[DataProvider('files')]
 public function test_translation_is_complete(string $file): void
 {
  $_MODULE = [];
  require $file;
  $texts = self::texts();

  $this->assertGreaterThan(40, count($texts));
  $this->assertSame([], array_diff_key($texts, $_MODULE), 'missing');
  $this->assertSame([], array_diff_key($_MODULE, $texts), 'unused');
  foreach ($texts as $key => $text) {
   $this->assertNotSame('', $_MODULE[$key]);
   $this->assertSame(self::placeholders($text), self::placeholders($_MODULE[$key]), $_MODULE[$key]);
   $this->assertSame(substr_count($text, 'Mobipaid'), substr_count($_MODULE[$key], 'Mobipaid'), $_MODULE[$key]);
  }
 }

 private static function placeholders(string $text): array
 {
  preg_match_all('/%(\d\$)?s/', $text, $matches);
  sort($matches[0]);

  return $matches[0];
 }
}
