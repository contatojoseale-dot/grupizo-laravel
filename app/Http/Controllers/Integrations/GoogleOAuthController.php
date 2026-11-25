<?php

declare(strict_types=1);

namespace App\Http\Controllers\Integrations;

use App\Domain\Automations\AutomationRepository;
use App\Domain\Automations\Integrations\Google\GoogleApiClient;
use App\Domain\Automations\Integrations\Google\GoogleConnectionRepository;
use App\Domain\Automations\Integrations\Google\GoogleOAuth;
use App\Domain\Clients\ClientContext;
use App\Domain\Security\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Conexão de uma conta Google ao cliente ativo, para os nodes de Planilhas e Agenda das automações (antes
 * public/integrations/google/connect.php e callback.php). O state guardado na sessão é o hash do enviado ao Google,
 * vale por 10 minutos e só para a mesma pessoa.
 */
final class GoogleOAuthController extends Controller
{
    private const SESSION_KEY = '_google_oauth';
    private const LIFETIME = 600;

    public function __construct(private readonly GoogleOAuth $oauth)
    {
    }

    public function connect(Request $request, ClientContext $clientContext, AutomationRepository $automations): RedirectResponse
    {
        $userId = $this->userId($request);
        $client = $clientContext->current($userId, $request);
        $automationId = filter_var($request->query('automation'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $returnTo = is_int($automationId) ? route('automations.show', ['automation' => $automationId], false) : route('automations.index', [], false);
        try {
            if ($client === null || !$this->oauth->configured()) {
                throw new LogicException(__('settings.google_oauth.not_configured'));
            }
            if (is_int($automationId) && !is_array($automations->findOwned($automationId, $client['id'], $userId))) {
                throw new LogicException(__('settings.google_oauth.automation_missing'));
            }
            $state = bin2hex(random_bytes(32));
            $request->session()->put(self::SESSION_KEY, [
                'state' => hash('sha256', $state),
                'user_id' => $userId,
                'client_id' => $client['id'],
                'return_to' => $returnTo,
                'created_at' => time(),
            ]);

            return redirect()->away($this->oauth->authorizationUrl($state));
        } catch (LogicException $exception) {
            return redirect($returnTo)->with('error', $exception->getMessage());
        }
    }

    public function callback(Request $request, GoogleApiClient $api, GoogleConnectionRepository $connections, AuditLogger $audit): RedirectResponse
    {
        $userId = $this->userId($request);
        $pending = $request->session()->pull(self::SESSION_KEY);
        $returnTo = is_array($pending) && is_string($pending['return_to'] ?? null) ? $pending['return_to'] : route('automations.index', [], false);
        try {
            $state = (string) $request->query('state', '');
            $code = (string) $request->query('code', '');
            if (!is_array($pending) || (int) ($pending['user_id'] ?? 0) !== $userId
                || time() - (int) ($pending['created_at'] ?? 0) > self::LIFETIME || $state === '' || $code === ''
                || !hash_equals((string) ($pending['state'] ?? ''), hash('sha256', $state))) {
                throw new LogicException(__('settings.google_oauth.expired'));
            }
            $tokens = $this->oauth->exchangeCode($code);
            $profile = $api->userInfo(trim((string) ($tokens['access_token'] ?? '')));
            $email = filter_var((string) ($profile['email'] ?? ''), FILTER_VALIDATE_EMAIL);
            if (!is_string($email)) {
                throw new LogicException(__('settings.google_oauth.invalid_email'));
            }
            $scopes = preg_split('/\s+/', trim((string) ($tokens['scope'] ?? implode(' ', GoogleOAuth::SCOPES)))) ?: GoogleOAuth::SCOPES;
            $clientId = (int) $pending['client_id'];
            $connections->save($clientId, $userId, $email, $tokens, $scopes);
            $audit->record('automation_google_connected', $userId, ['client_id' => $clientId, 'account_email' => $email], $request);

            return redirect($returnTo)->with('success', __('settings.google_oauth.success'));
        } catch (Throwable $exception) {
            Log::error('Falha no OAuth Google.', ['exception' => $exception::class]);

            return redirect($returnTo)->with('error', $exception instanceof LogicException ? $exception->getMessage() : __('settings.google_oauth.failed'));
        }
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
