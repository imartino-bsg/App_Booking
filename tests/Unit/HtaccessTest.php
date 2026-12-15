<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Nessun Apache nei test: si controlla l'ordine delle regole nel file .htaccess della radice. */
final class HtaccessTest extends TestCase
{
    private const WELL_KNOWN = 'RewriteRule ^\.well-known/ - [L]';

    /** @return list<string> righe con una regola o una condizione, senza commenti */
    private static function rules(): array
    {
        $lines = file(__DIR__ . '/../../.htaccess', FILE_IGNORE_NEW_LINES) ?: [];

        return array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => str_starts_with($l, 'Rewrite')));
    }

    public function test_well_known_is_served_before_https_redirect_dotfile_block_and_front_controller(): void
    {
        $rules = self::rules();
        $wellKnown = array_search(self::WELL_KNOWN, $rules, true);
        $this->assertIsInt($wellKnown, 'manca la regola per /.well-known/ (rinnovo dei certificati HTTPS)');

        $httpsRedirect = array_search('RewriteCond %{HTTPS} !=on', $rules, true);
        $dotfiles = array_search('RewriteRule (^|/)\. - [F,L]', $rules, true);
        $frontController = array_search('RewriteRule ^ index.php [L]', $rules, true);
        $this->assertIsInt($httpsRedirect);
        $this->assertIsInt($dotfiles);
        $this->assertIsInt($frontController);
        $this->assertLessThan($httpsRedirect, $wellKnown);
        $this->assertLessThan($dotfiles, $wellKnown);
        $this->assertLessThan($frontController, $wellKnown);
        $this->assertStringStartsNotWith('RewriteCond', $rules[$wellKnown - 1] ?? '', 'nessuna condizione deve applicarsi alla regola');
    }
}
