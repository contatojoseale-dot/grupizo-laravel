<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Clients\ClientContext;
use App\Domain\Clients\ClientService;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\PasswordPolicy;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

final class ClientContextController extends Controller
{
    public function update(
        Request $request,
        ClientService $clients,
        ClientContext $clientContext,
        PasswordPolicy $passwords,
        AuditLogger $audit,
    ): RedirectResponse {
        $user = $request->user();
        if (!$user instanceof User) {
            return redirect()->route('login');
        }

        $userId = (int) $user->id;
        $action = (string) $request->input('action', '');
        $returnTo = $this->sanitizeReturnPath($request->input('return_to'));

        try {
            if ($action === 'select') {
                $clientId = filter_var($request->input('client_id'), FILTER_VALIDATE_INT);
                if ($clientId === false || $clientContext->select($userId, (int) $clientId, $request) === null) {
                    throw new LogicException(__('sidebar.clients.errors.not_found'));
                }
                $request->session()->flash('client_context_success', __('sidebar.clients.success.selected'));
            } elseif ($action === 'create') {
                $name = $this->validateClientName($request->input('client_name'), $passwords);
                $clientId = $clients->create($userId, $name);
                $clientContext->select($userId, $clientId, $request);
                $audit->record('client_created', $userId, ['client_id' => $clientId], $request);
                $request->session()->flash('client_context_success', __('sidebar.clients.success.created'));
            } elseif ($action === 'update') {
                $clientId = filter_var($request->input('client_id'), FILTER_VALIDATE_INT);
                if ($clientId === false || $clients->findAccessible((int) $clientId, $userId) === null) {
                    throw new LogicException(__('sidebar.clients.errors.not_found'));
                }
                $name = $this->validateClientName($request->input('client_name'), $passwords);
                if (!$clients->updateOwned((int) $clientId, $userId, $name)) {
                    throw new LogicException(__('sidebar.clients.errors.no_changes'));
                }
                $audit->record('client_updated', $userId, ['client_id' => (int) $clientId], $request);
                $request->session()->flash('client_context_success', __('sidebar.clients.success.updated'));
            } elseif ($action === 'delete') {
                $clientId = filter_var($request->input('client_id'), FILTER_VALIDATE_INT);
                $existing = $clientId === false ? null : $clients->findAccessible((int) $clientId, $userId);
                if ($existing === null) {
                    throw new LogicException(__('sidebar.clients.errors.not_found'));
                }
                if (!$clients->deleteOwned($existing['id'], $userId)) {
                    throw new LogicException(__('sidebar.clients.errors.delete_failed'));
                }
                if ((int) $request->session()->get(ClientContext::SESSION_KEY, 0) === $existing['id']) {
                    $clientContext->clear($request);
                }
                $remaining = $clients->allForUser($userId);
                if ($remaining !== []) {
                    $clientContext->select($userId, $remaining[0]['id'], $request);
                }
                $audit->record('client_deleted', $userId, ['client_id' => $existing['id']], $request);
                $request->session()->flash('client_context_success', __('sidebar.clients.success.deleted'));
                $returnTo = route('dashboard', [], false);
            } else {
                throw new LogicException(__('sidebar.clients.errors.invalid_action'));
            }
        } catch (UniqueConstraintViolationException) {
            $request->session()->flash('client_context_error', __('sidebar.clients.errors.duplicate'));
        } catch (QueryException $exception) {
            $isUnique = (string) $exception->getCode() === '23505';
            $request->session()->flash(
                'client_context_error',
                $isUnique ? __('sidebar.clients.errors.duplicate') : __('sidebar.clients.errors.action_failed')
            );
        } catch (LogicException $exception) {
            $request->session()->flash('client_context_error', $exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('Failed to update active client context.', ['error' => $exception->getMessage()]);
            $request->session()->flash('client_context_error', __('sidebar.clients.errors.unavailable'));
        }

        return redirect()->to($returnTo, 303);
    }

    private function validateClientName(mixed $rawName, PasswordPolicy $passwords): string
    {
        $name = is_scalar($rawName) ? trim((string) $rawName) : '';
        $length = $passwords->stringLength($name);
        if ($length < 2 || $length > 120 || preg_match('/[\p{C}]/u', $name) === 1) {
            throw new LogicException(__('sidebar.clients.errors.name'));
        }

        return $name;
    }

    private function sanitizeReturnPath(mixed $candidate): string
    {
        $fallback = route('dashboard', [], false);
        $raw = is_string($candidate) ? trim($candidate) : '';
        if ($raw === '' || strlen($raw) > 2048 || preg_match('/[\r\n]/', $raw) === 1 || str_starts_with($raw, '//')) {
            return $fallback;
        }

        $parts = parse_url($raw);
        $path = is_array($parts) && is_string($parts['path'] ?? null) ? $parts['path'] : '';
        if (
            !is_array($parts)
            || isset($parts['scheme'])
            || isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || preg_match('#^/[a-z0-9/_-]+$#i', $path) !== 1
        ) {
            return $fallback;
        }

        $query = is_string($parts['query'] ?? null) && $parts['query'] !== '' ? '?' . $parts['query'] : '';

        return $path . $query;
    }
}
