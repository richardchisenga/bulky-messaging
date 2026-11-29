<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\View;

final class PublicController
{
    private const PAGES = [
        'about' => 'About the platform', 'features' => 'Features', 'pricing' => 'Pricing',
        'sms' => 'SMS messaging', 'whatsapp' => 'WhatsApp messaging', 'how-it-works' => 'How it works',
        'faq' => 'Frequently asked questions', 'contact' => 'Contact us',
        'terms' => 'Terms and conditions', 'privacy' => 'Privacy policy',
    ];

    public function home(): void
    {
        View::render('public/home', ['title' => 'Bulk SMS & WhatsApp Messaging']);
    }

    public function page(): void
    {
        $slug = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
        View::render('public/page', ['title' => self::PAGES[$slug] ?? 'Page', 'slug' => $slug]);
    }
}
