<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Unit;

use Drupal\spamtroll\Service\Verdict;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Rules that hold the fail-open guarantee up, checked as rules.
 *
 * Each of these encodes a property that behavioural tests can only sample.
 * A test proving that a timeout allows the content through says nothing
 * about the next failure path somebody adds; these say something about all
 * of them.
 *
 * @group spamtroll_failopen
 */
#[Group('spamtroll_failopen')]
final class ArchTest extends TestCase {

  /**
   * A blocking verdict can only come from a successful API response.
   *
   * With a private constructor and exactly one public factory that takes a
   * CheckSpamResponse, there is no code path from an error branch to a
   * blocking action. Fail-open stops being something a contributor has to
   * remember and becomes something the type system enforces.
   */
  public function testVerdictConstructorIsPrivate(): void {
    $constructor = (new \ReflectionClass(Verdict::class))->getConstructor();

    self::assertNotNull($constructor);
    self::assertTrue($constructor->isPrivate(), 'Verdict must not be constructible from outside.');
  }

  /**
   * Nothing outside Verdict itself constructs one directly.
   *
   * The reflection check above can be defeated by a static helper inside
   * Verdict that takes an action as a string, so this looks at the calls too.
   */
  public function testNothingElseConstructsVerdictDirectly(): void {
    foreach (self::sourceFiles() as $path => $source) {
      if (basename($path) === 'Verdict.php') {
        continue;
      }
      self::assertDoesNotMatchRegularExpression(
        '/\bnew\s+Verdict\s*\(/',
        $source,
        sprintf('%s constructs a Verdict directly; use Verdict::allow() or ::fromResponse().', $path),
      );
    }
  }

  /**
   * Every hook in the .module file contains a catch-all.
   *
   * Procedural hooks run in the outermost frame Drupal calls, and for
   * hook_entity_presave() that frame is inside the transaction of an entity
   * save. A hook whose body can throw does not degrade spam protection, it
   * destroys the visitor's submission.
   */
  public function testEveryModuleHookCatchesThrowable(): void {
    $source = (string) file_get_contents(self::moduleRoot() . '/spamtroll.module');

    preg_match_all('/^function\s+(spamtroll_\w+)\s*\(/m', $source, $matches, PREG_OFFSET_CAPTURE);
    self::assertNotSame([], $matches[1], 'No hooks found; the regex has drifted from the file.');

    $bodies = preg_split('/^function\s+spamtroll_\w+\s*\(/m', $source);
    self::assertIsArray($bodies);
    array_shift($bodies);

    foreach ($matches[1] as $index => [$name]) {
      // hook_help() returns a string and touches nothing that can fail;
      // spamtroll_log_hook_failure() is the guard itself.
      if (in_array($name, ['spamtroll_help', 'spamtroll_log_hook_failure'], TRUE)) {
        continue;
      }
      self::assertStringContainsString(
        'catch (\Throwable',
        $bodies[$index],
        sprintf('%s() can let a throwable reach Drupal.', $name),
      );
    }
  }

  /**
   * The service layer knows nothing about Drupal entities.
   *
   * Scanner is given content, not a User or a Comment. Keeping it that way
   * is what lets the whole decision surface be tested without a Drupal
   * bootstrap, which is why the unit suite covers every failure path at all.
   */
  public function testServiceLayerDoesNotDependOnEntities(): void {
    foreach (self::sourceFiles() as $path => $source) {
      if (!str_contains($path, '/Service/')) {
        continue;
      }
      self::assertDoesNotMatchRegularExpression(
        '/^use\s+Drupal\\\\Core\\\\Entity\\\\/m',
        $source,
        sprintf('%s imports an entity class; the scanner must stay entity-agnostic.', $path),
      );
    }
  }

  /**
   * Nothing in src/ reaches for the container statically.
   *
   * A static \Drupal:: call is untestable and, in the quota bookkeeping,
   * used to be an uncaught ContainerNotInitializedException away from
   * losing a comment.
   */
  public function testNoStaticContainerAccessInServices(): void {
    foreach (self::sourceFiles() as $path => $source) {
      self::assertDoesNotMatchRegularExpression(
        '/\\\\Drupal::(state|service|config|logger|entityTypeManager)\(/',
        $source,
        sprintf('%s reaches for the container statically; inject it instead.', $path),
      );
    }
  }

  /**
   * Every PHP file under src/.
   *
   * @return array<string, string>
   *   Contents keyed by path.
   */
  private static function sourceFiles(): array {
    $files = [];
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator(self::moduleRoot() . '/src', \FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
      if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
        $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
      }
    }

    return $files;
  }

  /**
   * Absolute path to the module root.
   */
  private static function moduleRoot(): string {
    return dirname(__DIR__, 3);
  }

}
