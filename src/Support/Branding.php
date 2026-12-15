<?php

declare(strict_types=1);

namespace App\Support;

use App\Config\InstallConfig;

final class Branding
{
    private const FONTS = [
        'moderno' => 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
        'elegante' => 'Georgia, "Times New Roman", serif',
        'classico' => '"Palatino Linotype", Palatino, "Book Antiqua", serif',
    ];

    public function __construct(private readonly InstallConfig $config)
    {
    }

    public function salonName(): string
    {
        $n = trim((string) $this->config->get('branding.salon_name', ''));

        return $n === '' ? 'Salone' : $n;
    }

    public function primaryColor(): string
    {
        return $this->color('branding.color_primary', '#1f2937');
    }

    public function accentColor(): string
    {
        return $this->color('branding.color_accent', '#d4a373');
    }

    public function fontStack(): string
    {
        return self::FONTS[(string) $this->config->get('branding.font', 'moderno')] ?? self::FONTS['moderno'];
    }

    public function logoUrl(string $basePath): ?string
    {
        $logo = (string) $this->config->get('branding.logo', '');

        return $logo === '' ? null : $basePath . '/media/' . rawurlencode($logo);
    }

    /**
     * Blocco `:root{...}` da stampare NON escapato dentro <style> (il contenuto di <style> è testo grezzo,
     * htmlspecialchars romperebbe le virgolette del font). Sicuro per costruzione: usa solo colori
     * validati con regex #rrggbb e stack di font costanti della mappa FONTS, mai testo libero.
     */
    public function cssVariables(): string
    {
        return ':root{--color-primary:' . $this->primaryColor()
            . ';--color-accent:' . $this->accentColor()
            . ';--font-body:' . $this->fontStack() . '}';
    }

    private function color(string $key, string $default): string
    {
        $c = (string) $this->config->get($key, '');

        return preg_match('/^#[0-9a-fA-F]{6}$/', $c) === 1 ? $c : $default;
    }
}
