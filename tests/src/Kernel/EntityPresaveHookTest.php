<?php

declare(strict_types=1);

namespace Drupal\Tests\spamtroll\Kernel;

use Drupal\comment\Entity\Comment;
use Drupal\comment\Tests\CommentTestTrait;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\spamtroll\Support\ThrowingPresaveHook;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;

/**
 * A failing Spamtroll service must not cost the visitor their submission.
 *
 * These assertions are made against real User and Comment entities on
 * purpose. The pre-fix EntityPresaveHook was built out of method_exists()
 * checks — getAccountName, getEmail, block, setUnpublished, hasField — so any
 * anonymous class carrying methods with those names walked through every
 * gate. A test on such a stub would have proved only that the stub was named
 * correctly, which is the trap the phpBB port fell into.
 *
 * @group spamtroll
 * @group spamtroll_failopen
 */
final class EntityPresaveHookTest extends KernelTestBase {

  use CommentTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<int, string>
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'comment',
    'dblog',
    'spamtroll',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('comment');
    $this->installSchema('spamtroll', ['spamtroll_log']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installSchema('comment', ['comment_entity_statistics']);
    $this->installConfig(['field', 'filter', 'node', 'comment', 'spamtroll']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->addDefaultCommentField('node', 'article');
  }

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);

    if ($container->hasDefinition('spamtroll.entity_presave_hook')) {
      $container->getDefinition('spamtroll.entity_presave_hook')
        ->setClass(ThrowingPresaveHook::class)
        ->setArguments([\RuntimeException::class]);
    }
  }

  /**
   * A registration still completes when the scanner blows up.
   */
  public function testRegistrationSurvivesThrowingService(): void {
    $user = User::create([
      'name' => 'legitimate_visitor',
      'mail' => 'visitor@example.com',
      'status' => 1,
    ]);

    $user->save();

    self::assertNotNull($user->id(), 'The account must exist after the scanner failed.');
    self::assertTrue($user->isActive(), 'A scanner failure must never block an account.');

    $reloaded = User::load((int) $user->id());
    self::assertNotNull($reloaded);
    self::assertSame('legitimate_visitor', $reloaded->getAccountName());
  }

  /**
   * An \Error, which core's own catch does not cover, is contained too.
   *
   * SqlContentEntityStorage::save() catches \Exception. An \Error therefore
   * never reaches its rollBack() at all — the transaction unwinds through the
   * destructor instead, which is a worse failure than the one the audit
   * described.
   */
  public function testRegistrationSurvivesAnError(): void {
    $this->container->set('spamtroll.entity_presave_hook', new ThrowingPresaveHook(\Error::class));

    $user = User::create([
      'name' => 'another_visitor',
      'mail' => 'another@example.com',
      'status' => 1,
    ]);

    $user->save();

    self::assertNotNull($user->id());
    self::assertTrue($user->isActive());
  }

  /**
   * A comment still saves, and stays published, when the scanner blows up.
   */
  public function testCommentSurvivesThrowingService(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Hello']);
    $node->save();

    $comment = Comment::create([
      'entity_type' => 'node',
      'entity_id' => $node->id(),
      'field_name' => 'comment',
      'comment_type' => 'comment',
      'subject' => 'A perfectly ordinary comment',
      'comment_body' => ['value' => 'Thanks for the write-up.', 'format' => 'plain_text'],
      'status' => 1,
      'uid' => 0,
      'name' => 'Anonymous reader',
    ]);

    $comment->save();

    self::assertNotNull($comment->id(), 'The comment must exist after the scanner failed.');
    self::assertTrue($comment->isPublished(), 'A scanner failure must never unpublish a comment.');
  }

  /**
   * The containment is recorded, so operators can still see what broke.
   */
  public function testFailureIsLogged(): void {
    User::create(['name' => 'logged_visitor', 'mail' => 'logged@example.com', 'status' => 1])->save();

    $count = (int) $this->container->get('database')
      ->select('watchdog', 'w')
      ->condition('type', 'spamtroll')
      ->condition('severity', 3, '<=')
      ->countQuery()
      ->execute()
      ->fetchField();

    self::assertGreaterThan(0, $count, 'The contained throwable must leave a trace in the spamtroll channel.');
  }

}
