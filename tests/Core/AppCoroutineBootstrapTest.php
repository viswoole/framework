<?php

declare(strict_types=1);

/* 文件职责：通过全新 CLI 进程验证应用启动与请求容器的生命周期。 */

namespace Viswoole\Tests\Core;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * 协程首次启动应用的回归测试
 */
final class AppCoroutineBootstrapTest extends TestCase
{
  /**
   * 验证应用启动绑定跨请求可见，请求对象仍随根协程回收
   *
   * 默认 PHPUnit 引导预先启动应用，因此通过新的 PHP 进程覆盖首次调用。
   *
   * @return void 应用绑定和请求绑定具有各自的生命周期
   */
  #[RunInSeparateProcess]
  #[PreserveGlobalState(false)]
  public function testCoroutineBootstrapKeepsApplicationBindings(): void
  {
    $script = <<<'PHP'
      require 'vendor/autoload.php';

      $app = null;
      $firstRequest = null;
      $rootBinds = [];
      Swoole\Coroutine\run(static function () use (&$app, &$firstRequest, &$rootBinds): void {
        $app = Viswoole\Core\App::factory();
        $firstRequest = new stdClass();
        $app->bind('test.request', $firstRequest);
        $rootBinds = [$app->has(Viswoole\Core\App::class), $app->get('test.request') === $firstRequest];
      });
      $cliBinds = [$app->has(Viswoole\Core\App::class), $app->has('test.request')];
      $nextBinds = [];
      Swoole\Coroutine\run(static function () use ($app, &$nextBinds): void {
        $nextBinds = [$app->has(Viswoole\Core\App::class), $app->has('test.request')];
      });
      echo json_encode([$rootBinds, $cliBinds, $nextBinds], JSON_THROW_ON_ERROR);
      PHP;

    self::assertSame([[true, true], [true, false], [true, false]], $this->runScript($script));
  }

  /**
   * 并发调用须等到启动完成，并收到同一启动结果
   *
   * 启动线程递归查找应用时必须继续执行，否则服务提供者无法加载配置。
   *
   * @param bool $fails 是否模拟应用启动失败
   * @return void 两个等待者均收到已就绪容器或同一次启动异常
   */
  #[RunInSeparateProcess]
  #[PreserveGlobalState(false)]
  #[TestWith([false], '启动成功')]
  #[TestWith([true], '启动失败')]
  public function testConcurrentFactoryWaitsForInitialization(bool $fails): void
  {
    $script = <<<'PHP'
      require 'vendor/autoload.php';

      class ConcurrentBootstrapApp extends Viswoole\Core\App
      {
        public static Swoole\Coroutine\Channel $barrier;
        public static bool $fails;
        public static bool $reentered = false;

        protected function initialize(): void
        {
          self::$reentered = Viswoole\Core\App::factory() === $this;
          self::$barrier->pop();
          if (self::$fails) {
            throw new RuntimeException('bootstrap failed');
          }
          $this->bind('test.ready', new stdClass());
        }
      }

      $results = [];
      $early = null;
      ConcurrentBootstrapApp::$fails = $argv[1] === '1';
      Swoole\Coroutine\run(static function () use (&$results, &$early): void {
        ConcurrentBootstrapApp::$barrier = new Swoole\Coroutine\Channel(1);
        for ($index = 0; $index < 3; $index++) {
          Swoole\Coroutine::create(static function () use ($index, &$results): void {
            try {
              $app = ConcurrentBootstrapApp::factory();
              $results[$index] = [$app->has('test.ready'), spl_object_id($app)];
            } catch (RuntimeException $failure) {
              $results[$index] = [$failure->getMessage(), spl_object_id($failure)];
            }
          });
        }
        $early = count($results);
        ConcurrentBootstrapApp::$barrier->push(true);
      });
      ksort($results);
      $same = count(array_unique(array_column($results, 1))) === 1;
      echo json_encode([$early, ConcurrentBootstrapApp::$reentered, array_column($results, 0), $same], JSON_THROW_ON_ERROR);
      PHP;

    $result = $fails ? 'bootstrap failed' : true;
    self::assertSame([0, true, [$result, $result, $result], true], $this->runScript($script, [$fails ? '1' : '0']));
  }

  /**
   * 在独立 PHP 进程读取引导实验结果
   *
   * @param string $script 仅由本测试定义的 PHP 程序
   * @param array<int,string> $arguments 场景参数
   * @return array<int,mixed> 进程报告
   */
  private function runScript(string $script, array $arguments = []): array
  {
    $command = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' -- '
      . implode(' ', array_map(escapeshellarg(...), $arguments));
    exec($command, $output, $status);
    self::assertSame(0, $status);
    return json_decode(implode("\n", $output), true, flags: JSON_THROW_ON_ERROR);
  }
}
