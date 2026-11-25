<?php

declare(strict_types=1);

namespace App\Http\Controllers\Automations;

use App\Domain\Automations\AutomationWebhookReceiver;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Endereço público que sistemas externos chamam para disparar uma automação (antes
 * public/api/automation-webhook.php). Sem sessão; a autorização é o token da URL.
 */
final class AutomationWebhookController extends Controller
{
    public function __invoke(Request $request, AutomationWebhookReceiver $receiver): Response
    {
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = (string) ($values[0] ?? '');
        }
        $reply = $receiver->receive(
            $request->getMethod(),
            $request->query(),
            $headers,
            (string) $request->header('Content-Type', ''),
            $request->getContent(),
            $request->request->all(),
            // A guarda de arquivos confere is_uploaded_file e move_uploaded_file, que exigem o formato de $_FILES.
            $_FILES,
        );

        $response = new Response($reply['body'], $reply['status'], [
            'Content-Type' => $reply['content_type'],
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        // Cabeçalhos permitidos da resposta personalizada do workflow substituem os padrões (como Cache-Control).
        foreach ($reply['headers'] as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
