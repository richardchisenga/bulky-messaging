<?php
declare(strict_types=1);
namespace App\Core;

final class View
{
    public static function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

    public static function render(string $view, array $data = [], string $layout = 'layouts/public'): void
    {
        $base = dirname(__DIR__) . '/Views/';
        extract($data, EXTR_SKIP);
        ob_start();
        require $base . $view . '.php';
        $content = ob_get_clean();
        require $base . $layout . '.php';
    }

    public static function redirect(string $path): never
    {
        header('Location: ' . $path); exit;
    }

    public static function pager(int $total, int $page, int $per): string
    {
        $pages = (int) max(1, ceil($total / $per));
        if ($pages <= 1) { return ''; }
        $q = $_GET; $out = '<div class="pager">';
        foreach (array_unique([1, max(1, $page - 1), $page, min($pages, $page + 1), $pages]) as $p) {
            $q['page'] = $p;
            $out .= '<a class="' . ($p === $page ? 'on' : '') . '" href="?' . self::e(http_build_query($q)) . '">' . $p . '</a>';
        }
        return $out . '<span class="muted small">' . $total . ' total</span></div>';
    }

    /** Format a UTC DB timestamp in Africa/Lusaka. */
    public static function dt(?string $utc): string
    {
        if (!$utc) { return '—'; }
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Africa/Lusaka'))->format('d M Y H:i');
    }
}
