<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Domains\CustomDomainRepository;
use App\Domain\Domains\CustomDomainService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use LogicException;
use Throwable;

final class DomainsSettingsController extends Controller
{
    public function show(Request $request, CustomDomainRepository $repository): View
    {
        /** @var User $user */
        $user = $request->user();

        return view('settings.domains', [
            'clients' => $repository->clientsForOwner((int) $user->id),
            'cnameTarget' => CustomDomainService::cnameTarget(),
            'flashSuccess' => $request->session()->get('success'),
            'errorsList' => [],
        ]);
    }

    public function update(
        Request $request,
        CustomDomainService $domains,
        CustomDomainRepository $repository,
    ): View|RedirectResponse {
        /** @var User $user */
        $user = $request->user();
        $userId = (int) $user->id;
        $action = (string) $request->input('action', '');
        $errors = [];

        try {
            if ($action === 'save_domain') {
                $clientId = filter_var($request->input('client_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($clientId === false) {
                    throw new LogicException(__('settings.domains.select_client'));
                }
                $domain = $domains->register($userId, (int) $clientId, (string) $request->input('hostname', ''));
                $this->signalDomainWorker((int) $domain['id']);
                $request->session()->flash('success', __('settings.domains.saved'));
            } elseif ($action === 'verify_domain') {
                $domainId = filter_var($request->input('domain_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($domainId === false) {
                    throw new LogicException(__('settings.domains.invalid_domain'));
                }
                $domain = $domains->refreshOwned((int) $domainId, $userId);
                $this->signalDomainWorker((int) $domain['id']);
                $message = ($domain['status'] ?? '') === 'active'
                    ? __('settings.domains.verified')
                    : __('settings.domains.verification_updated');
                $request->session()->flash('success', $message);
            } elseif ($action === 'remove_domain') {
                $domainId = filter_var($request->input('domain_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($domainId === false) {
                    throw new LogicException(__('settings.domains.invalid_domain'));
                }
                $domains->removeOwned((int) $domainId, $userId);
                $request->session()->flash('success', __('settings.domains.removed'));
            } else {
                throw new LogicException(__('settings.domains.invalid_action'));
            }

            return redirect()->to(route('settings.domains'), 303);
        } catch (LogicException $exception) {
            $errors[] = $exception->getMessage();
        } catch (Throwable $exception) {
            Log::error('Custom domain settings update failed.', ['error' => $exception->getMessage()]);
            $errors[] = __('settings.domains.configuration_failed');
        }

        return view('settings.domains', [
            'clients' => $repository->clientsForOwner($userId),
            'cnameTarget' => CustomDomainService::cnameTarget(),
            'flashSuccess' => null,
            'errorsList' => $errors,
        ]);
    }

    private function signalDomainWorker(int $domainId): void
    {
        if (!(bool) config('grupizo.redis_throttles', false)) {
            return;
        }

        try {
            Redis::connection()->command('rpush', ['worker-signal:domains', (string) $domainId]);
            Redis::connection()->command('ltrim', ['worker-signal:domains', -1000, -1]);
            Redis::connection()->command('expire', ['worker-signal:domains', 300]);
        } catch (Throwable) {
            // Domain checks remain scheduled in PostgreSQL even if Redis wake-up is unavailable.
        }
    }
}
