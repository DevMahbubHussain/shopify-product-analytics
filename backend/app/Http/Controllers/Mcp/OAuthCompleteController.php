<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Mcp\Support\McpOAuthCompletionService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class OAuthCompleteController extends Controller
{
    public function __construct(
        private readonly McpOAuthCompletionService $completion,
    ) {}

    public function __invoke(Request $request): Response
    {
        try {
            $response = $this->completion->complete(
                self::stringOrNull($request->query('request')) ?? '',
                self::stringOrNull($request->query('token')),
                self::stringOrNull($request->cookie(OAuthAuthorizeController::BROWSER_BINDING_COOKIE)),
            );
        } catch (HttpExceptionInterface $exception) {
            $response = $this->errorPage($exception->getStatusCode(), $exception->getMessage());
        }

        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private function errorPage(int $status, string $message): Response
    {
        $text = e($message);

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Connection not completed</title>
</head>
<body>
    <main>
        <h1>Connection not completed</h1>
        <p>{$text}</p>
    </main>
</body>
</html>
HTML;

        return response($html, $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
