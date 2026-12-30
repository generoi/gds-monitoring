<?php

/**
 * Stands in for Laravel's app(), like roots-app.php where Acorn is installed.
 */
function app(string $abstract): mixed
{
    return $GLOBALS['roots_app'][$abstract] ?? throw new RuntimeException("Nothing bound for {$abstract}");
}
