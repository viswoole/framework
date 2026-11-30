<?php

declare(strict_types=1);

/* 职责：验证控制器隐式DTO的来源参数展开，不调用HTTP或真实业务服务。 */

namespace Viswoole\Tests\Router\ApiDoc;

use PHPUnit\Framework\TestCase;
use Viswoole\Router\ApiDoc\ParamParseTool;
use Viswoole\HttpServer\AutoInject\InjectGet;
use Viswoole\HttpServer\AutoInject\InjectHeader;
use Viswoole\HttpServer\AutoInject\InjectPost;

/**
 * 隐式DTO文档解析回归。
 */
final class ImplicitParameterFieldsTest extends TestCase
{
  /**
   * 隐式DTO的来源字段应平铺，与运行时参数一致
   *
   * @return void 查询与请求头字段均可见，DTO依赖名不应成为请求字段
   */
  public function testImplicitDtoSourcesAreFlattened(): void
  {
    $result = ParamParseTool::parse(static function (ImplicitQueryInput $input): void {});
    self::assertArrayHasKey('sessionId', $result['params']['query']);
    self::assertArrayHasKey('size', $result['params']['query']);
    self::assertArrayHasKey('token', $result['params']['header']);
    self::assertArrayNotHasKey('input', $result['params']['query']);
  }

  /**
   * 隐式依赖递归展开且循环不会阻塞文档
   *
   * @return void 嵌套字段可见，循环构造依赖安全终止
   */
  public function testNestedAndCyclicDependencies(): void
  {
    $nested = ParamParseTool::parse(static function (NestedImplicitInput $input): void {});
    self::assertArrayHasKey('sessionId', $nested['params']['query']);
    $cycle = ParamParseTool::parse(static function (CyclicImplicitInput $input): void {});
    self::assertArrayNotHasKey('input', $cycle['params']['query']);
  }

  /**
   * 显式请求体DTO仍保留原始结构
   *
   * @return void 不错误展开显式来源
   */
  public function testExplicitDtoRemainsNested(): void
  {
    $result = ParamParseTool::parse(static function (#[InjectPost] ImplicitQueryInput $input): void {});
    self::assertArrayHasKey('input', $result['params']['body']);
    self::assertArrayNotHasKey('sessionId', $result['params']['query']);
  }
}

/**
 * 真实来源属性的测试DTO。
 */
final readonly class ImplicitQueryInput
{
  /**
   * 构造查询DTO
   *
   * @param int $sessionId 接待单ID
   * @param int $size 分页数量
   * @param string $token 请求头凭据
   */
  public function __construct(
    /**
     * @var int 接待单ID
     */ #[InjectGet] public int $sessionId,
    /**
     * @var int 分页条数
     */ #[InjectGet] public int $size = 30,
    /**
     * @var string 请求头凭据
     */ #[InjectHeader] public string $token = '',
  ) {}
}

/**
 * 构造器嵌套的隐式DTO。
 */
final readonly class NestedImplicitInput
{
  /**
   * 构造嵌套依赖
   *
   * @param ImplicitQueryInput $query 实际查询来源
   */
  public function __construct(
    /**
     * @var ImplicitQueryInput 查询参数
     */ public ImplicitQueryInput $query,
  ) {}
}

/**
 * 模拟循环构造依赖，仅用于文档反射。
 */
final class CyclicImplicitInput
{
  /**
   * 声明循环依赖
   *
   * @param CyclicImplicitInput $next 循环目标
   */
  public function __construct(CyclicImplicitInput $next) {}
}
