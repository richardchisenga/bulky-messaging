<?php
declare(strict_types=1);
namespace App\Core;

final class Router
{
    private array $routes = [];

    public function add(string $method, string $path, string $handler, array $opts = []): void
    {
        $regex = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $path) . '$#';
        $this->routes[] = [$method, $regex, $handler, $opts];
    }

    public function get(string $p, string $h, array $o = []): void { $this->add('GET', $p, $h, $o); }
    public function post(string $p, string $h, array $o = []): void { $this->add('POST', $p, $h, $o); }

    public function dispatch(string $method, string $uri): void
    {
        $path = rtrim(parse_url($uri, PHP_URL_PATH) ?: '/', '/') ?: '/';
        foreach ($this->routes as [$m, $regex, $handler, $opts]) {
            if ($m !== $method || !preg_match($regex, $path, $mt)) { continue; }
            if ($method === 'POST' && ($opts['csrf'] ?? true) && !Csrf::verify()) { http_response_code(419); exit('Session expired. Go back, refresh and try again.'); }
            if (!empty($opts['auth']) && !Auth::check()) { View::redirect('/login'); }
            if (!empty($opts['platform']) && !Auth::isPlatform()) { http_response_code(403); exit('Forbidden'); }
            if (!empty($opts['perm']) && !Auth::can($opts['perm'])) { http_response_code(403); exit('Forbidden'); }
            [$class, $fn] = explode('@', $handler);
            $class = 'App\\Controllers\\' . $class;
            $params = array_filter($mt, 'is_string', ARRAY_FILTER_USE_KEY);
            (new $class())->$fn(...array_values($params));
            return;
        }
        http_response_code(404);
        View::render('public/404', ['title' => 'Not found']);
    }
}
