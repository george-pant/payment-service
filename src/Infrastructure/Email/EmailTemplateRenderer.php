<?php

declare(strict_types=1);

namespace App\Infrastructure\Email;

final class EmailTemplateRenderer
{
    public function __construct(private readonly string $directory)
    {
    }

    /**
     * Renders a plain-text PHP email template.
     *
     * @param string $template Template filename without the .php extension.
     * @param array<string, mixed> $data Variables available inside the template.
     *
     * @throws \RuntimeException If the template does not exist.
     */
    public function render(string $template, array $data): string
    {
        $file = $this->directory . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Email template not found: ' . $template);
        }

        return (static function (string $file, array $data): string {
            extract($data, EXTR_SKIP);
            ob_start();
            try {
                require $file;
                return trim((string) ob_get_contents()) . "\n";
            } finally {
                ob_end_clean();
            }
        })($file, $data);
    }
}
