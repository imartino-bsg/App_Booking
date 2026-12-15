<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

final class View
{
    /** @param array<string,mixed> $globals */
    public function __construct(
        private readonly string $templateDir,
        private readonly array $globals = [],
    ) {
    }

    /** @param array<string,mixed> $data */
    public function render(string $template, array $data = []): string
    {
        $file = rtrim($this->templateDir, '/\\') . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new RuntimeException("Template non trovato: {$template}");
        }

        return (static function (string $__file, array $__vars): string {
            $e = static fn(?string $s): string => View::e($s);
            extract($__vars, EXTR_SKIP);
            ob_start();
            try {
                include $__file;
            } catch (\Throwable $t) {
                ob_end_clean();
                throw $t;
            }

            return (string) ob_get_clean();
        })($file, array_merge($this->globals, $data));
    }

    public static function e(?string $s): string
    {
        return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
