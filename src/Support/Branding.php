<?php

declare(strict_types=1);

namespace App\Support;

use App\Config\InstallConfig;

final class Branding
{
    public const EMAIL_LOGO_CID = 'logo';
    private const EMAIL_LOGO_MAX_BYTES = 1048576;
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
     * Logo da incorporare nelle email HTML come allegato inline (Content-ID "logo", nel layout <img src="cid:logo">):
     * le immagini remote sono spesso bloccate dai programmi di posta. Null se non c'è un logo, se il file manca o se
     * supera EMAIL_LOGO_MAX_BYTES (non lo alleghiamo a ogni email).
     * @return array{name:string,content:string,mime:string,cid:string}|null
     */
    public function emailLogo(): ?array
    {
        $logo = (string) $this->config->get('branding.logo', '');
        if (preg_match('/^[0-9a-f]{32}\.(jpg|png|webp)$/D', $logo, $m) !== 1) {
            return null;
        }
        $path = (string) $this->config->get('paths.data', dirname(__DIR__, 2) . '/data') . '/uploads/' . $logo;
        if (!is_file($path) || filesize($path) > self::EMAIL_LOGO_MAX_BYTES) {
            return null;
        }
        $content = @file_get_contents($path);
        if ($content === false) {
            return null;
        }
        $ext = $m[1];

        return [
            'name' => 'logo.' . $ext,
            'content' => $content,
            'mime' => ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext],
            'cid' => self::EMAIL_LOGO_CID,
        ];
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
