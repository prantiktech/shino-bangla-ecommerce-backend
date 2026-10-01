<?php

/*
 * Prints, for every api/v1 route, the validation rules its FormRequest
 * declares, as JSON: {"POST api/v1/cart/items": {"class": ..., "rules": {field: [rule, ...]}}}.
 * Evaluated as a visitor (no signed-in user); rules that need a bound model
 * are reported with the error instead.
 *
 * Usage: php postman/extract-rules.php <project root>. Run by
 * postman/build-api-docs.py against its throwaway copy of the project.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

$base = $argv[1] ?? dirname(__DIR__);

require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function describeRule(mixed $rule): string
{
    if (is_string($rule)) {
        return $rule;
    }
    if ($rule instanceof Closure) {
        return 'custom check';
    }
    if ($rule instanceof Illuminate\Validation\Rules\Enum) {
        $type = (new ReflectionProperty($rule, 'type'))->getValue($rule);
        $values = array_map(static fn ($case) => $case->value, $type::cases());

        return 'in:'.implode(',', $values);
    }
    if ($rule instanceof Illuminate\Validation\Rules\Password) {
        return 'password';
    }
    if ($rule instanceof Illuminate\Validation\Rules\File || $rule instanceof Illuminate\Validation\Rules\ImageFile) {
        return 'file';
    }
    if ($rule instanceof Stringable || method_exists($rule, '__toString')) {
        return (string) $rule;
    }

    return 'custom:'.class_basename($rule);
}

$out = [];

foreach (Route::getRoutes() as $route) {
    if (! str_starts_with($route->uri(), 'api/v1')) {
        continue;
    }
    $action = $route->getActionName();
    if (! str_contains($action, '@')) {
        $action .= '@__invoke';
    }
    [$controller, $method] = explode('@', $action);
    if (! method_exists($controller, $method)) {
        continue;
    }

    foreach ((new ReflectionMethod($controller, $method))->getParameters() as $parameter) {
        $type = $parameter->getType();
        if (! $type instanceof ReflectionNamedType || ! is_subclass_of($type->getName(), FormRequest::class)) {
            continue;
        }

        foreach (array_diff($route->methods(), ['HEAD']) as $verb) {
            $key = $verb.' '.$route->uri();
            $class = $type->getName();
            try {
                $base = Request::create('/'.$route->uri(), $verb);
                /** @var FormRequest $request */
                $request = $class::createFrom($base);
                $request->setContainer($app)->setRedirector($app->make('redirect'));
                $request->setUserResolver(static fn () => null);
                $bound = clone $route;
                $bound->bind($base);
                $request->setRouteResolver(static fn () => $bound);
                $rules = method_exists($request, 'rules') ? $app->call([$request, 'rules']) : [];
                $described = [];
                foreach ($rules as $field => $fieldRules) {
                    $list = is_string($fieldRules) ? explode('|', $fieldRules) : (array) $fieldRules;
                    $described[$field] = array_values(array_map('describeRule', $list));
                }
                $out[$key] = ['class' => class_basename($class), 'rules' => $described];
            } catch (Throwable $e) {
                $out[$key] = ['class' => class_basename($class), 'error' => $e->getMessage()];
            }
        }
    }
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
