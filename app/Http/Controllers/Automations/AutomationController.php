<?php

declare(strict_types=1);

namespace App\Http\Controllers\Automations;

use App\Domain\Automations\AutomationCatalog;
use App\Domain\Automations\AutomationEditorOptions;
use App\Domain\Automations\AutomationEventBus;
use App\Domain\Automations\AutomationRepository;
use App\Domain\Automations\AutomationWebhook;
use App\Domain\Automations\AutomationWorkflow;
use App\Domain\Automations\Execution\AutomationExecutionStore;
use App\Domain\Automations\Integrations\Google\GoogleOAuth;
use App\Domain\Clients\ClientContext;
use App\Domain\Security\AuditLogger;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

/**
 * Editor de uma automação (antes public/automation.php): canvas, nodes, execuções e as ações do formulário
 * (salvar rascunho, publicar, executar e cancelar execução).
 */
final class AutomationController extends Controller
{
    public function __construct(
        private readonly ClientContext $clientContext,
        private readonly AutomationRepository $automations,
        private readonly AutomationWorkflow $workflows,
    ) {
    }

    public function show(
        Request $request,
        AutomationCatalog $catalog,
        AutomationEditorOptions $options,
        AutomationWebhook $webhooks,
        GoogleOAuth $google,
        AutomationExecutionStore $executionStore,
    ): View|RedirectResponse {
        $context = $this->context($request);
        if ($context instanceof RedirectResponse) {
            return $context;
        }
        [$clientId, $userId, $automationId, $automation] = $context;
        try {
            $workflow = $this->workflows->decode((string) $automation['draft_workflow_json']);
        } catch (Throwable $exception) {
            Log::error('Falha ao abrir a automação.', ['automation_id' => $automationId, 'message' => $exception->getMessage()]);

            return redirect()->route('automations.index')->with('error', __('automations.editor.feedback.invalid_connections'));
        }
        $targets = $options->targets($clientId, $userId);

        return view('automations.show', [
            'automation' => $automation,
            'automationId' => $automationId,
            'workflow' => $workflow,
            'catalog' => $this->translatedCatalog($catalog->nodes()),
            'executions' => $this->automations->recentExecutions($automationId, $clientId, $userId, 100),
            'executionStore' => $executionStore,
            'latestNodeLogs' => $this->automations->latestDevelopmentNodeExecutions($automationId, $clientId, $userId),
            'accounts' => $options->accounts($clientId, $userId),
            'googleConnections' => $options->googleConnections($clientId, $userId),
            'automationTags' => $targets['tags'],
            'automationGroups' => $targets['groups'],
            'automationCommunities' => $targets['communities'],
            'automationCampaigns' => $targets['campaigns'],
            'isManual' => (string) $automation['trigger_type'] === 'manual',
            'meta' => [
                'automationId' => $automationId,
                'csrfToken' => csrf_token(),
                'webhookUrl' => $webhooks->productionUrl($automationId),
                'productionWebhookUrl' => $webhooks->productionUrl($automationId),
                'testWebhookUrl' => $webhooks->testUrl($automationId),
                'webhookTestWindow' => AutomationWebhook::TEST_WINDOW_SECONDS,
                'googleConfigured' => $google->configured(),
                // A conexão com o Google chega com as telas da Etapa 9; o endereço é o do original.
                'googleConnectUrl' => route('integrations.google.connect', ['automation' => $automationId], false),
            ],
        ]);
    }

    public function update(Request $request, AutomationEventBus $events, AuditLogger $audit): RedirectResponse
    {
        $context = $this->context($request);
        if ($context instanceof RedirectResponse) {
            return $context;
        }
        [$clientId, $userId, $automationId] = $context;
        $back = redirect()->route('automations.show', ['automation' => $automationId]);
        $action = is_string($request->input('action')) ? $request->input('action') : '';

        try {
            if (in_array($action, ['save', 'publish'], true)) {
                $workflow = $this->workflows->decode($this->text($request, 'workflow_json'));
                if (!$this->automations->saveDraft($automationId, $clientId, $userId, trim($this->text($request, 'name')), trim($this->text($request, 'description')), $workflow)) {
                    throw new LogicException(__('automations.feedback.a_automacao_nao_foi_encontrada'));
                }
                if ($action === 'publish') {
                    $version = $this->automations->publish($automationId, $clientId, $userId);
                    $audit->record('automation_published', $userId, ['automation_id' => $automationId, 'client_id' => $clientId, 'version' => $version], $request);

                    return $back->with('success', __('automations.editor.feedback.published', ['version' => $version]));
                }
                $audit->record('automation_draft_saved', $userId, ['automation_id' => $automationId, 'client_id' => $clientId], $request);

                return $back->with('success', __('automations.editor.feedback.draft_saved'));
            }
            if ($action === 'execute') {
                if ($events->publishManual($automationId, $clientId, $userId) < 1) {
                    throw new LogicException(__('automations.editor.feedback.execution_not_queued'));
                }
                $audit->record('automation_manual_execution_queued', $userId, ['automation_id' => $automationId, 'client_id' => $clientId], $request);

                return $back->with('success', __('automations.editor.feedback.test_queued'));
            }
            if ($action === 'cancel_execution') {
                $executionId = filter_var($request->input('execution_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!is_int($executionId) || !$this->automations->cancelExecution($executionId, $clientId, $userId)) {
                    throw new LogicException(__('automations.editor.feedback.execution_finished_or_missing'));
                }

                return $back->with('success', __('automations.editor.feedback.execution_cancelled'));
            }
            throw new LogicException(__('automations.feedback.acao_nao_reconhecida'));
        } catch (LogicException $exception) {
            return $back->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('Falha no editor de Automações.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $back->with('error', __('automations.feedback.nao_foi_possivel_concluir_esta_acao_agora'));
        }
    }

    /**
     * Cliente ativo, usuário e a automação, que precisa ser do cliente ativo.
     *
     * @return array{0: int, 1: int, 2: int, 3: array<string, mixed>}|RedirectResponse
     */
    private function context(Request $request): array|RedirectResponse
    {
        $user = $request->user();
        $userId = $user instanceof User ? (int) $user->id : 0;
        $client = $this->clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('dashboard');
        }
        $automationId = filter_var($request->query('automation') ?? $request->input('automation_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!is_int($automationId)) {
            return redirect()->route('automations.index');
        }
        $automation = $this->automations->findOwned($automationId, $client['id'], $userId);
        if (!is_array($automation)) {
            return redirect()->route('automations.index')->with('error', __('automations.editor.feedback.not_found_for_client'));
        }

        return [$client['id'], $userId, $automationId, $automation];
    }

    /**
     * Rótulos e descrições do catálogo de nodes no idioma da pessoa.
     *
     * @param array<string, array<string, mixed>> $catalog
     * @return array<string, array<string, mixed>>
     */
    private function translatedCatalog(array $catalog): array
    {
        foreach ($catalog as $type => $definition) {
            $key = 'automations.editor.catalog.' . str_replace('.', '_', $type);
            foreach (['label', 'description'] as $field) {
                if (($definition[$field] ?? '') !== '') {
                    $definition[$field] = __($key . '.' . $field);
                }
            }
            foreach (['category', 'container', 'section'] as $field) {
                if (($definition[$field] ?? '') !== '') {
                    $definition[$field . 'Label'] = __($key . '.' . $field);
                }
            }
            $catalog[$type] = $definition;
        }

        return $catalog;
    }

    private function text(Request $request, string $field): string
    {
        $value = $request->input($field);

        return is_string($value) ? $value : '';
    }
}
