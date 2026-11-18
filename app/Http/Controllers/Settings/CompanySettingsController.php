<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Accounts\AccountContext;
use App\Domain\Accounts\AccountService;
use App\Domain\Media\ManagedMedia;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\IdentityDocumentValidator;
use App\Domain\Security\PasswordPolicy;
use App\Domain\Security\PersonalData;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

final class CompanySettingsController extends Controller
{
    public function show(
        Request $request,
        AccountService $accounts,
        PersonalData $personalData,
        ManagedMedia $media,
    ): View {
        /** @var User $user */
        $user = $request->user();
        $context = $this->resolveContext($request, $accounts, $user);
        $company = $accounts->company($context->organizationId);

        $documentValue = '';
        if (is_string($company['document_encrypted']) && $company['document_encrypted'] !== '') {
            try {
                $documentValue = $personalData->decrypt($company['document_encrypted']);
            } catch (Throwable) {
                $documentValue = '';
            }
        }

        $resolvedLogo = $media->resolveStoredPath($company['logo_path'], 'company-logos');

        return view('settings.company', [
            'company' => $company,
            'documentValue' => $documentValue,
            'companyLogoUrl' => $resolvedLogo !== null
                ? route('settings.company-logo', ['v' => (int) filemtime($resolvedLogo)])
                : null,
            'settingsSuccess' => $request->session()->get('settings_success'),
            'settingsError' => $request->session()->get('settings_error'),
        ]);
    }

    public function update(
        Request $request,
        AccountService $accounts,
        PasswordPolicy $passwords,
        IdentityDocumentValidator $validator,
        ManagedMedia $media,
        AuditLogger $audit,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();
        $userId = (int) $user->id;
        $context = $this->resolveContext($request, $accounts, $user);
        $organizationId = $context->organizationId;

        try {
            $name = trim((string) $request->input('name', ''));
            $legalName = trim((string) $request->input('legal_name', ''));
            $document = $validator->normalizeDocument($request->input('document', ''));
            $adminEmail = $passwords->normalizeEmail($request->input('admin_email', ''));
            $phone = $validator->normalizePhone($request->input('phone', ''));

            $nameLength = $passwords->stringLength($name);
            if ($nameLength < 2 || $nameLength > 255) {
                throw new LogicException(__('settings.company.invalid_name'));
            }
            if ($legalName !== '' && $passwords->stringLength($legalName) > 255) {
                throw new LogicException(__('settings.company.legal_name_long'));
            }
            if (!$passwords->isValidEmail($adminEmail)) {
                throw new LogicException(__('settings.company.invalid_admin_email'));
            }
            if ($document !== '' && !$validator->isValidCpfOrCnpj($document)) {
                throw new LogicException(__('settings.company.invalid_document'));
            }
            if ($phone !== '' && !$validator->isValidPhone($phone)) {
                throw new LogicException(__('settings.company.invalid_phone'));
            }

            $logoPath = $media->stageUploadedImage($request->file('logo'), 'company-logos', 'logo');
            $accounts->updateCompany(
                $organizationId,
                $name,
                $legalName !== '' ? $legalName : null,
                $document !== '' ? $document : null,
                $adminEmail,
                $phone !== '' ? $phone : null,
                $logoPath
            );

            $audit->record('organization_updated', $userId, [
                'organization_id' => $organizationId,
            ], $request);
            $request->session()->flash('settings_success', __('settings.company.updated'));
        } catch (LogicException $exception) {
            $request->session()->flash('settings_error', $exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('Failed to update company settings.', ['error' => $exception->getMessage()]);
            $request->session()->flash('settings_error', __('settings.common.save_failed'));
        }

        return redirect()->to(route('settings.company'), 303);
    }

    private function resolveContext(Request $request, AccountService $accounts, User $user): AccountContext
    {
        $context = $request->attributes->get('account_context');

        return $context instanceof AccountContext ? $context : $accounts->ensureForUser($user);
    }
}
