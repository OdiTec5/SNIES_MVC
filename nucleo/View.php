<?php

declare(strict_types=1);

namespace Nucleo;

/**
 * Mecanismo de renderizado sencillo: incluye un archivo PHP plano de
 * vista/ con las variables de $data extraídas al scope local.
 */
class View
{
    public static function render(string $view, array $data = []): void
    {
        $viewPath = base_path('vista/' . str_replace('.', '/', $view) . '.php');

        if (!is_file($viewPath)) {
            throw new \RuntimeException("Vista no encontrada: {$view}");
        }

        extract($data, EXTR_SKIP);
        require $viewPath;
    }
}
