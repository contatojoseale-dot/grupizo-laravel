<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Domain\Mcp\McpApprovalPresenter;
use App\Domain\Mcp\McpApprovals;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\LegacyConfig;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Aprovação, no painel, de uma operação pedida por um aplicativo de IA (antes public/mcp-approval.php). Só a pessoa
 * que autorizou o aplicativo vê o pedido; depois da decisão, a página mostra o resultado e oferece voltar ao app.
 */
final class McpApprovalController extends Controller
{
    public function __construct(private readonly McpApprovals $approvals)
    {
    }

    public function show(Request $request, McpApprovalPresenter $presenter): View
    {
        $approvalId = $this->approvalId($request);
        $approval = $this->approvals->forUser($approvalId, $this->userId($request));
        if (!is_array($approval)) {
            abort(404);
        }
        $data = ['approval' => $approval, 'approvalId' => $approvalId, ...$presenter->present($approval, $approvalId)];
        // Depois de uma decisão (ou num link já decidido ou vencido) a página mostra só o resultado.
        $result = $request->session()->get('mcp_approval_result');
        if (!in_array($result, ['approved', 'denied'], true)) {
            $result = $data['pending'] ? null : 'unavailable';
        }

        return $result === null ? view('mcp.approval', $data) : view('mcp.approval-result', [...$data, 'result' => $result]);
    }

    public function update(Request $request): RedirectResponse
    {
        $approvalId = $this->approvalId($request);
        $back = redirect()->route('mcp.approval', ['id' => $approvalId]);
        $decision = $request->input('decision');
        if (!in_array($decision, ['approve', 'deny'], true)) {
            return $back->with('mcp_approval_error', __('settings.mcp.approval_failed'));
        }
        try {
            $this->approvals->decide($approvalId, $this->userId($request), $decision === 'approve');
        } catch (Throwable $exception) {
            Log::error('Falha na aprovação de operação MCP.', ['exception' => $exception::class]);

            return $back->with('mcp_approval_error', __('settings.mcp.approval_failed'));
        }

        return $back->with('mcp_approval_result', $decision === 'approve' ? 'approved' : 'denied');
    }

    /** O pedido só existe com MCP e aprovações ligados e um identificador válido; fora disso, 404. */
    private function approvalId(Request $request): string
    {
        $approvalId = $request->query('id');
        if (
            !LegacyConfig::bool('MCP_ENABLED', false) || !LegacyConfig::bool('MCP_WRITE_APPROVALS_ENABLED', false)
            || !is_string($approvalId) || preg_match('/^[a-f0-9]{48}$/D', $approvalId) !== 1
        ) {
            abort(404);
        }

        return $approvalId;
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
