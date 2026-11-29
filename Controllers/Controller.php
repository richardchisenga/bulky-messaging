<?php
declare(strict_types=1);
namespace App\Controllers;

use App\Core\{Auth, Session, View};

abstract class Controller
{
    /** Tenant id from the session only. Never read from request input. */
    protected function tid(): int
    {
        $t = Auth::tenantId();
        if ($t === null) { http_response_code(403); exit('Forbidden'); }
        return $t;
    }

    protected function page(): int { return max(1, (int) ($_GET['page'] ?? 1)); }

    protected function go(string $path, ?string $msg = null, string $type = 'success'): never
    {
        if ($msg !== null) { Session::flash($type, $msg); }
        View::redirect($path);
    }

    protected function show(string $view, array $data = []): void
    {
        View::render($view, $data, 'layouts/app');
    }

    /** @return int[] */
    protected function ids(string $key): array
    {
        $v = $_POST[$key] ?? [];
        return is_array($v) ? array_values(array_unique(array_filter(array_map('intval', $v), fn($i) => $i > 0))) : [];
    }
}
