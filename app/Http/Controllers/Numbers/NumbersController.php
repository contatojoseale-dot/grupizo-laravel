<?php

declare(strict_types=1);

namespace App\Http\Controllers\Numbers;

use App\Domain\Accounts\InstallationPolicy;
use App\Domain\Clients\ClientContext;
use App\Domain\Media\ManagedMedia;
use App\Domain\Security\AuditLogger;
use App\Domain\WhatsApp\WhatsAppAccountRepository;
use App\Domain\WhatsApp\WhatsAppConnectionSynchronizer;
use App\Domain\WhatsApp\WhatsAppConnector;
use App\Domain\WhatsApp\WhatsAppProfilePictureCache;
use App\Http\Controllers\Controller;
use App\Http\Requests\Numbers\NumberActionRequest;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Números do WhatsApp do cliente ativo (antes public/numbers.php): cadastro, conexão por QR Code, perfil e remoção.
 */
final class NumbersController extends Controller
{
    private const PROFILE_UPLOADS = 'whatsapp-profile-uploads';

    public function __construct(
        private readonly ClientContext $clientContext,
        private readonly WhatsAppAccountRepository $accounts,
        private readonly WhatsAppConnectionSynchronizer $synchronizer,
        private readonly WhatsAppConnector $connector,
        private readonly WhatsAppProfilePictureCache $pictures,
        private readonly AuditLogger $audit,
    ) {
    }

    public function index(Request $request): View|RedirectResponse
    {
        $userId = $this->userId($request);
        // Os cartões da central de contas abrem os números de um cliente pelo parâmetro "client".
        $requestedClient = filter_var($request->query('client'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($requestedClient !== false) {
            $this->clientContext->select($userId, (int) $requestedClient, $request);
        }
        $client = $this->clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('accounts.index');
        }

        $accounts = $this->synchronizer->synchronize($this->accounts->allForClientOwned($client['id'], $userId));
        $requested = $request->query('connection');
        $selected = is_string($requested) && preg_match('/^[a-f0-9]{32}$/', $requested) === 1
            ? $this->ownedAccount($requested, $userId, $client['id'])
            : null;

        $pictureUrls = [];
        foreach ($accounts as $account) {
            $connectionId = (string) $account['connection_id'];
            $pictureUrls[$connectionId] = !empty($account['connected_at']) ? $this->pictures->publicUrl($connectionId) : null;
        }

        return view('numbers.index', [
            'client' => $client,
            'accounts' => $accounts,
            'usageStats' => $this->accounts->usageStatsForClientOwned($client['id'], $userId),
            'connectedAccounts' => array_values(array_filter($accounts, static fn (array $account): bool => $account['connection_status'] === 'connected')),
            'numberLimitReached' => !InstallationPolicy::allows('whatsapp'),
            'bulkAllowed' => InstallationPolicy::allows('whatsapp'),
            'selectedConnection' => $selected,
            'pictureUrls' => $pictureUrls,
        ]);
    }

    public function update(NumberActionRequest $request, ManagedMedia $media): RedirectResponse
    {
        $userId = $this->userId($request);
        $client = $this->clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('accounts.index');
        }

        try {
            return match ($request->action()) {
                'register_number' => $this->register($request, $client['id'], $userId),
                'rename_number' => $this->rename($request, $client['id'], $userId),
                'edit_number' => $this->edit($request, $client['id'], $userId),
                'connect_whatsapp' => $this->connect($request, $client['id'], $userId),
                'refresh_qr' => $this->refreshQr($request, $client['id'], $userId),
                'configure_whatsapp' => $this->configure($request, $client['id'], $userId, $media),
                'bulk_configure_whatsapp' => $this->bulkConfigure($request, $client['id'], $userId, $media),
                'disconnect_whatsapp' => $this->disconnect($request, $client['id'], $userId),
                'delete_number' => $this->delete($request, $client['id'], $userId),
                default => throw new LogicException(__('accounts.errors.action')),
            };
        } catch (LogicException $exception) {
            return $this->fail($exception->getMessage());
        } catch (UniqueConstraintViolationException) {
            return $this->fail(__('accounts.errors.duplicate_phone'));
        } catch (Throwable $exception) {
            Log::error('Falha ao gerenciar números do WhatsApp.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->fail(__('accounts.errors.action'));
        }
    }

    private function register(NumberActionRequest $request, int $clientId, int $userId): RedirectResponse
    {
        $this->assertNoProblem($request->nameProblem(), $request->phoneProblem());
        $this->accounts->registerNumber($clientId, bin2hex(random_bytes(16)), $request->displayName(), $request->phone());
        $this->audit->record('whatsapp_number_registered', $userId, [], $request);

        return $this->done(__('accounts.success.registered'));
    }

    private function rename(NumberActionRequest $request, int $clientId, int $userId): RedirectResponse
    {
        [$connectionId, $account] = $this->requireOwned($request, $clientId, $userId);
        $this->assertNoProblem($request->nameProblem('accounts.validation.identifier'));
        if (!$this->accounts->updateOwnedByConnectionId($connectionId, $userId, $request->displayName(), (string) $account['phone_number'], false)) {
            throw new LogicException(__('accounts.errors.rename_failed'));
        }
        $this->audit->record('whatsapp_number_updated', $userId, [], $request);

        return $this->done(__('accounts.success.renamed'));
    }

    private function edit(NumberActionRequest $request, int $clientId, int $userId): RedirectResponse
    {
        [$connectionId, $account] = $this->requireOwned($request, $clientId, $userId);
        $this->assertNoProblem($request->nameProblem(), $request->phoneProblem(), $this->duplicatePhoneProblem($clientId, $request->phone(), $connectionId));

        $phoneChanged = !hash_equals((string) $account['phone_number'], $request->phone());
        if (!$phoneChanged) {
            if (!$this->accounts->updateOwnedByConnectionId($connectionId, $userId, $request->displayName(), $request->phone(), false)) {
                throw new LogicException(__('accounts.errors.number_missing'));
            }
            $this->audit->record('whatsapp_number_updated', $userId, [], $request);

            return $this->done(__('accounts.success.updated'));
        }

        return $this->changePhone($request, $account, $connectionId, $userId, false);
    }

    private function connect(NumberActionRequest $request, int $clientId, int $userId): RedirectResponse
    {
        [$connectionId, $account] = $this->requireOwned($request, $clientId, $userId);
        if ($account['connection_status'] === 'connected') {
            throw new LogicException(__('accounts.errors.already_connected'));
        }
        // Conectar de novo pode levar o número para outro worker, se o atual estiver fora do ar.
        $connection = $this->connector->startConnection($connectionId, true);
        if ($connection === null) {
            throw new LogicException(__('accounts.errors.start_failed'));
        }
        $this->synchronizer->synchronizeAccount($account, $connection);
        $this->audit->record('whatsapp_connection_started', $userId, [], $request);

        return $this->doneWithQr(__('accounts.success.scan_qr'), $connectionId);
    }

    private function refreshQr(NumberActionRequest $request, int $clientId, int $userId): RedirectResponse
    {
        [$connectionId, $account] = $this->requireOwned($request, $clientId, $userId);
        if ($account['connection_status'] === 'connected') {
            throw new LogicException(__('accounts.errors.connected_no_qr'));
        }
        if ($this->connector->refreshConnectionQr($connectionId) === null) {
            throw new LogicException(__('accounts.errors.refresh_qr'));
        }
        $this->accounts->updateStatus((int) $account['id'], 'connecting');
        $this->audit->record('whatsapp_qr_refreshed', $userId, [], $request);

        return $this->doneWithQr(__('accounts.success.qr_requested'), $connectionId);
    }

    private function configure(NumberActionRequest $request, int $clientId, int $userId, ManagedMedia $media): RedirectResponse
    {
        [$connectionId, $account] = $this->requireOwned($request, $clientId, $userId);
        $hasPicture = $request->profilePicture() !== null;
        $removePicture = $request->removePicture();
        $whatsappName = $request->whatsappName();
        $displayName = $request->displayName();
        $phone = $request->phone();
        $localNameChanged = !hash_equals((string) $account['display_name'], $displayName);
        $phoneChanged = !hash_equals((string) $account['phone_number'], $phone);
        $profileChanged = $whatsappName !== '' || $hasPicture || $removePicture;

        $this->assertNoProblem(
            $request->nameProblem(),
            $request->phoneProblem(),
            $this->duplicatePhoneProblem($clientId, $phone, $connectionId),
            $hasPicture && $removePicture ? __('accounts.validation.picture_choice') : null,
            !$localNameChanged && !$phoneChanged && !$profileChanged ? __('accounts.validation.change_required') : null,
            $phoneChanged && $profileChanged ? __('accounts.validation.phone_before_profile') : null,
            $request->profileNameProblem(),
            $request->pictureReceiveProblem(),
        );

        if ($phoneChanged) {
            return $this->changePhone($request, $account, $connectionId, $userId, true);
        }
        if (!$profileChanged) {
            if (!$this->accounts->updateOwnedByConnectionId($connectionId, $userId, $displayName, $phone)) {
                throw new LogicException(__('accounts.errors.number_missing'));
            }
            $this->audit->record('whatsapp_number_updated', $userId, [], $request);

            return $this->done(__('accounts.success.updated'));
        }

        $connection = $this->connector->connectionStatus($connectionId) ?? $this->connector->startConnection($connectionId);
        if (is_array($connection)) {
            $this->synchronizer->synchronizeAccount($account, $connection);
        }
        if (!is_array($connection) || (string) ($connection['status'] ?? '') !== 'connected') {
            throw new LogicException(__('accounts.errors.profile_not_ready'));
        }

        $picturePath = $hasPicture ? $this->stagePicture($request, $media) : null;
        try {
            if ($this->connector->updateProfile($connectionId, $whatsappName, $picturePath, $removePicture) === null) {
                throw new LogicException(__('accounts.errors.profile_update'));
            }
        } finally {
            $this->removeFile($picturePath);
        }
        if ($removePicture) {
            $this->pictures->forget($connectionId);
        }
        if ($localNameChanged) {
            $this->accounts->updateOwnedByConnectionId($connectionId, $userId, $displayName, $phone);
            $this->audit->record('whatsapp_number_updated', $userId, [], $request);
        }
        $this->audit->record('whatsapp_profile_updated', $userId, [
            'name_changed' => $whatsappName !== '',
            'picture_changed' => $hasPicture,
            'picture_removed' => $removePicture,
        ], $request);

        return $this->done($localNameChanged
            ? __('accounts.success.settings_updated')
            : ($removePicture ? __('accounts.success.picture_removed') : __('accounts.success.profile_updated')));
    }

    private function bulkConfigure(NumberActionRequest $request, int $clientId, int $userId, ManagedMedia $media): RedirectResponse
    {
        $hasPicture = $request->profilePicture() !== null;
        $removePicture = $request->removePicture();
        $whatsappName = $request->whatsappName();
        $this->assertNoProblem(
            InstallationPolicy::allows('whatsapp') ? null : __('accounts.errors.bulk_plan'),
            $request->bulkConfirmed() ? null : __('accounts.validation.bulk_confirm'),
            $request->bulkSelectionProblem(),
            $hasPicture && $removePicture ? __('accounts.validation.picture_choice') : null,
            $whatsappName === '' && !$hasPicture && !$removePicture ? __('accounts.validation.bulk_change') : null,
            $request->profileNameProblem(),
            $request->pictureReceiveProblem(),
        );

        $connectionIds = (array) $request->bulkConnectionIds();
        $selected = $this->accounts->findOwnedForClientByConnectionIds($clientId, $userId, $connectionIds);
        if (count($selected) !== count($connectionIds)) {
            throw new LogicException(__('accounts.errors.bulk_ownership'));
        }

        $source = $hasPicture ? $this->stagePicture($request, $media) : null;
        try {
            [$updated, $skipped, $failed] = $this->applyProfileToEach($selected, $whatsappName, $source, $removePicture, $media);
        } finally {
            $this->removeFile($source);
        }
        if ($updated === 0) {
            throw new LogicException(__('accounts.errors.bulk_none_updated'));
        }
        $this->audit->record('whatsapp_profile_bulk_updated', $userId, [
            'updated' => $updated, 'skipped' => $skipped, 'failed' => $failed,
            'name_changed' => $whatsappName !== '', 'picture_changed' => $hasPicture, 'picture_removed' => $removePicture,
        ], $request);

        $summary = trans_choice('accounts.bulk.updated', $updated);
        if ($skipped > 0 || $failed > 0) {
            $summary .= ' ' . __('accounts.bulk.failed', ['count' => $skipped + $failed]);
        }

        return $this->done($summary);
    }

    /**
     * Aplica nome e foto a cada número conectado; os desconectados são pulados.
     *
     * @param list<array<string, mixed>> $accounts
     * @return array{int, int, int} atualizados, pulados e falhos
     */
    private function applyProfileToEach(array $accounts, string $whatsappName, ?string $source, bool $removePicture, ManagedMedia $media): array
    {
        $updated = $skipped = $failed = 0;
        foreach ($accounts as $account) {
            $connectionId = (string) $account['connection_id'];
            if ((string) $account['connection_status'] !== 'connected') {
                $skipped++;
                continue;
            }
            $connection = $this->connector->connectionStatus($connectionId) ?? $this->connector->startConnection($connectionId);
            if (is_array($connection)) {
                $this->synchronizer->synchronizeAccount($account, $connection);
            }
            if (!is_array($connection) || (string) ($connection['status'] ?? '') !== 'connected') {
                $skipped++;
                continue;
            }

            // Cada número recebe a própria cópia da foto, porque o conector consome o arquivo enviado.
            $picturePath = null;
            try {
                if ($source !== null) {
                    $picturePath = $media->directoryPath(self::PROFILE_UPLOADS) . DIRECTORY_SEPARATOR . bin2hex(random_bytes(24)) . '.' . pathinfo($source, PATHINFO_EXTENSION);
                    if (!copy($source, $picturePath)) {
                        throw new RuntimeException('Não foi possível copiar a foto do perfil.');
                    }
                }
                if ($this->connector->updateProfile($connectionId, $whatsappName, $picturePath, $removePicture) === null) {
                    $failed++;
                    continue;
                }
                if ($removePicture) {
                    $this->pictures->forget($connectionId);
                }
                $updated++;
            } catch (Throwable) {
                $failed++;
            } finally {
                $this->removeFile($picturePath);
            }
        }

        return [$updated, $skipped, $failed];
    }

    private function disconnect(NumberActionRequest $request, int $clientId, int $userId): RedirectResponse
    {
        [$connectionId, $account] = $this->requireOwned($request, $clientId, $userId);
        if (!$this->connector->deleteConnection($connectionId)) {
            throw new LogicException(__('accounts.errors.disconnect'));
        }
        $this->accounts->updateStatus((int) $account['id'], 'disconnected');
        $this->audit->record('whatsapp_disconnected', $userId, [], $request);

        return $this->done(__('accounts.success.disconnected'));
    }

    private function delete(NumberActionRequest $request, int $clientId, int $userId): RedirectResponse
    {
        [$connectionId] = $this->requireOwned($request, $clientId, $userId);
        if (!$this->connector->deleteConnection($connectionId)) {
            throw new LogicException(__('accounts.errors.delete_session'));
        }
        if (!$this->accounts->deleteOwnedByConnectionId($connectionId, $userId)) {
            throw new LogicException(__('accounts.errors.delete'));
        }
        $this->pictures->forget($connectionId);
        $this->audit->record('whatsapp_number_deleted', $userId, [], $request);

        return $this->done(__('accounts.success.deleted'));
    }

    /**
     * Troca o telefone: encerra a sessão atual, grava o número novo e abre o QR Code para conectar de novo.
     *
     * @param array<string, mixed> $account
     */
    private function changePhone(NumberActionRequest $request, array $account, string $connectionId, int $userId, bool $forgetPicture): RedirectResponse
    {
        if (!$this->connector->deleteConnection($connectionId)) {
            throw new LogicException(__('accounts.errors.close_session'));
        }
        if (!$this->accounts->updateOwnedByConnectionId($connectionId, $userId, $request->displayName(), $request->phone(), true)) {
            throw new LogicException(__('accounts.errors.number_missing'));
        }
        if ($forgetPicture) {
            $this->pictures->forget($connectionId);
        }
        $this->audit->record('whatsapp_number_changed', $userId, [], $request);

        $connection = $this->connector->startConnection($connectionId);
        if ($connection === null) {
            throw new LogicException(__('accounts.errors.phone_updated_qr_failed'));
        }
        $this->synchronizer->synchronizeAccount($account, $connection);

        return $this->doneWithQr(__('accounts.success.phone_updated'), $connectionId);
    }

    /**
     * O número precisa existir, ser do usuário e do cliente ativo.
     *
     * @return array{string, array<string, mixed>}
     */
    private function requireOwned(NumberActionRequest $request, int $clientId, int $userId): array
    {
        $connectionId = $request->connectionId();
        $account = $connectionId === null ? null : $this->ownedAccount($connectionId, $userId, $clientId);
        if ($connectionId === null || $account === null) {
            throw new LogicException(__('accounts.errors.number_missing'));
        }

        return [$connectionId, $account];
    }

    /** @return array<string, mixed>|null */
    private function ownedAccount(string $connectionId, int $userId, int $clientId): ?array
    {
        $account = $this->accounts->findOwnedByConnectionId($connectionId, $userId);

        return $account !== null && (int) $account['client_id'] === $clientId ? $account : null;
    }

    private function duplicatePhoneProblem(int $clientId, string $phone, string $connectionId): ?string
    {
        return $this->accounts->phoneExistsForClientExceptConnection($clientId, $phone, $connectionId)
            ? __('accounts.errors.duplicate_phone')
            : null;
    }

    private function stagePicture(NumberActionRequest $request, ManagedMedia $media): string
    {
        $path = $media->stageUploadedImage($request->profilePicture(), self::PROFILE_UPLOADS, __('accounts.profile.photo'), [
            'receive' => __('accounts.errors.picture_receive'),
            'invalid' => __('accounts.validation.picture'),
        ]);
        if ($path === null) {
            throw new LogicException(__('accounts.errors.picture_receive'));
        }

        return $path;
    }

    /** A primeira regra quebrada, na ordem em que foram passadas, vira a mensagem de erro. */
    private function assertNoProblem(?string ...$problems): void
    {
        foreach ($problems as $problem) {
            if ($problem !== null) {
                throw new LogicException($problem);
            }
        }
    }

    private function removeFile(?string $path): void
    {
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    private function done(string $message): RedirectResponse
    {
        return redirect()->route('numbers.index')->with('success', $message);
    }

    private function doneWithQr(string $message, string $connectionId): RedirectResponse
    {
        return redirect()->route('numbers.index', ['connection' => $connectionId])->with('success', $message);
    }

    private function fail(string $message): RedirectResponse
    {
        return back()->withErrors(['action' => $message]);
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
