<?php

namespace Roots;

/**
 * Stands in for Acorn's app(): returns the bindings a test put in
 * $GLOBALS['roots_app'].
 */
function app(string $abstract): mixed
{
    return $GLOBALS['roots_app'][$abstract] ?? throw new \RuntimeException("Nothing bound for {$abstract}");
}
