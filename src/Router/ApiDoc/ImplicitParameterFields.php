<?php

declare(strict_types=1);

/* 职责：展开隐式依赖构造器中的来源参数，不把普通服务依赖声明为请求字段。 */

namespace Viswoole\Router\ApiDoc;

use Closure;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use Viswoole\Router\ApiDoc\Structure\FieldStructure;

/**
 * 隐式DTO注入参数的文档展开器。
 */
final class ImplicitParameterFields
{
  /**
   * 展开隐式构造器的HTTP来源字段
   *
   * 来源与运行时构造器注入一致；循环依赖仅停止文档展开，不改变容器行为。
   *
   * @param ReflectionParameter $parameter 无显式来源的依赖参数
   * @param Closure $parse 子参数解析回调
   * @param array<int,string> $visited 当前递归链
   * @return array<string,array<string,FieldStructure>>|null HTTP来源分组，无来源字段时为空
   */
  public static function parse(
    ReflectionParameter $parameter,
    Closure             $parse,
    array               $visited
  ): ?array
  {
    $type = $parameter->getType();
    if (!$type instanceof ReflectionNamedType || $type->isBuiltin() || !class_exists(
        $type->getName()
      )) {
      return null;
    }
    $name = $type->getName();
    if (in_array($name, $visited, true)) {
      return null;
    }
    $class = new ReflectionClass($name);
    $constructor = $class->getConstructor();
    if ($constructor === null) {
      return null;
    }
    $fields = [];
    foreach ($constructor->getParameters() as $child) {
      $result = $parse($child, $constructor->getDocComment() ?: '', [...$visited, $name]);
      foreach ($result ?? [] as $source => $items) {
        $fields[$source] = array_merge($fields[$source] ?? [], $items);
      }
    }
    return $fields === [] ? null : $fields;
  }
}
