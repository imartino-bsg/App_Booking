<?php

declare(strict_types=1);

namespace App\Web;

use App\Config\Settings;
use App\Http\Request;
use App\Http\Response;
use App\Support\Branding;
use App\View;

/** Informativa privacy (modello), pubblica. */
final class PrivacyController
{
    public function __construct(
        private readonly Settings $settings,
        private readonly View $view,
        private readonly Branding $branding,
    ) {
    }

    public function page(Request $r): Response
    {
        $content = $this->view->render('privacy', [
            'legalName' => trim($this->settings->get('legal_name')) ?: $this->branding->salonName(),
            'vatNumber' => trim($this->settings->get('vat_number')),
            'address' => trim($this->settings->get('salon_address')),
            'email' => trim($this->settings->get('salon_email')),
        ]);

        return Response::html($this->view->render('layout/public', [
            'title' => 'Informativa privacy · ' . $this->branding->salonName(),
            'content' => $content,
            'branding' => $this->branding,
        ]));
    }
}
