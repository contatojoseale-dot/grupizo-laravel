<?php

declare(strict_types=1);

use App\Http\Controllers\Accounts\AccountsController;
use App\Http\Controllers\Auth\AcceptInviteController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\Auth\TwoFactorLoginController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\Automations\AutomationApiController;
use App\Http\Controllers\Automations\AutomationController;
use App\Http\Controllers\Automations\AutomationsController;
use App\Http\Controllers\Blacklist\BlacklistController;
use App\Http\Controllers\Campaigns\CampaignBroadcastController;
use App\Http\Controllers\Campaigns\CampaignController;
use App\Http\Controllers\Campaigns\CampaignDataController;
use App\Http\Controllers\Campaigns\CampaignEngagementController;
use App\Http\Controllers\Campaigns\CampaignJoinController;
use App\Http\Controllers\Campaigns\CampaignMediaController;
use App\Http\Controllers\Campaigns\CampaignPollExportController;
use App\Http\Controllers\Campaigns\CampaignsController;
use App\Http\Controllers\Campaigns\CampaignTargetsController;
use App\Http\Controllers\ClientContextController;
use App\Http\Controllers\Contacts\ContactsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Groups\GroupInviteController;
use App\Http\Controllers\Groups\GroupsController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\TasksController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Integrations\GoogleOAuthController;
use App\Http\Controllers\Mcp\McpApprovalController;
use App\Http\Controllers\Mcp\McpAuthorizeController;
use App\Http\Controllers\Mcp\McpServerController;
use App\Http\Controllers\Numbers\NumberConnectionController;
use App\Http\Controllers\Numbers\NumbersController;
use App\Http\Controllers\Preferences\LocaleController;
use App\Http\Controllers\Preferences\ThemeController;
use App\Http\Controllers\Reports\ReportsController;
use App\Http\Controllers\Settings\AccountSettingsController;
use App\Http\Controllers\Settings\CompanyLogoController;
use App\Http\Controllers\Settings\CompanySettingsController;
use App\Http\Controllers\Settings\DomainsSettingsController;
use App\Http\Controllers\Settings\InstallationSettingsController;
use App\Http\Controllers\Settings\McpSettingsController;
use App\Http\Controllers\Settings\IntegrationsSettingsController;
use App\Http\Controllers\Settings\ProfileImageController;
use App\Http\Controllers\Settings\SecuritySettingsController;
use App\Http\Controllers\Settings\TeamSettingsController;
use App\Http\Controllers\Settings\WorkersSettingsController;
use App\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
    Route::get('/login/two-factor', [TwoFactorLoginController::class, 'show'])->name('login.two-factor');
    Route::post('/login/two-factor', [TwoFactorLoginController::class, 'store'])->name('login.two-factor.store');
    Route::get('/forgot-password', [ForgotPasswordController::class, 'show'])->name('password.request');
    Route::post('/forgot-password', [ForgotPasswordController::class, 'store'])->name('password.email');
    Route::get('/reset-password', [ResetPasswordController::class, 'show'])->name('password.reset');
    Route::post('/reset-password', [ResetPasswordController::class, 'store'])->name('password.update');
    Route::post('/reset-password/link', [ResetPasswordController::class, 'startLink'])->middleware('throttle:20,1')->name('password.reset.link');
    Route::get('/reset-password/codes', [ResetPasswordController::class, 'showRecoveryCodes'])->name('password.recover');
    Route::post('/reset-password/codes', [ResetPasswordController::class, 'store'])->middleware('throttle:password-recovery')->name('password.recover.store');
});

Route::get('/verify-email', [VerifyEmailController::class, 'verify'])->name('verification.verify');
Route::get('/accept-invite', [AcceptInviteController::class, 'show'])->name('invite.accept');
Route::post('/accept-invite', [AcceptInviteController::class, 'store'])->name('invite.accept.store');
Route::post('/logout', [LogoutController::class, 'destroy'])->name('logout');

Route::post('/locale', [LocaleController::class, 'update'])->name('preferences.locale');

// Consentimento OAuth do MCP (antes public/oauth/authorize.php). O GET aceita visitante para mandá-lo ao login e
// trazê-lo de volta; o endereço sem .php é o que o login usa no retorno.
Route::get('/oauth/authorize.php', [McpAuthorizeController::class, 'show'])->name('mcp.authorize');
Route::get('/oauth/authorize', [McpAuthorizeController::class, 'show']);
Route::post('/oauth/authorize.php', [McpAuthorizeController::class, 'store'])->name('mcp.authorize.store');

// Aberta pelo WeasyPrint ao gerar o PDF: sem login, protegida por assinatura curta (ReportPdfService::signedRenderUrl).
Route::get('/reports/print', [ReportsController::class, 'print'])->name('reports.print');

Route::middleware(['auth', 'grupizo.auth'])->group(function (): void {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/tasks', [TasksController::class, 'index'])->name('tasks.index');
    // Demonstração dos componentes de feedback (docs/feedback-visual.md): só existe em ambiente local.
    if (app()->isLocal()) {
        Route::view('/dev/feedback', 'dev.feedback')->name('dev.feedback');
    }
    Route::post('/theme', [ThemeController::class, 'update'])->name('preferences.theme');
    Route::post('/client-context', [ClientContextController::class, 'update'])->name('client-context.update');

    Route::get('/contacts', [ContactsController::class, 'index'])->name('contacts.index');
    Route::post('/contacts', [ContactsController::class, 'update'])->name('contacts.update');
    Route::get('/contacts/details', [ContactsController::class, 'details'])->name('contacts.details');
    Route::get('/accounts', [AccountsController::class, 'index'])->name('accounts.index');
    Route::post('/accounts', [AccountsController::class, 'update'])->name('accounts.update');
    Route::get('/numbers', [NumbersController::class, 'index'])->name('numbers.index');
    Route::post('/numbers', [NumbersController::class, 'update'])->name('numbers.update');
    Route::get('/numbers/connection-status', [NumberConnectionController::class, 'status'])->name('numbers.connection-status');
    Route::get('/whatsapp/profile-image', [NumberConnectionController::class, 'profileImage'])->name('whatsapp.profile-image');
    Route::get('/reports', [ReportsController::class, 'index'])->name('reports.index');
    Route::post('/reports', [ReportsController::class, 'store'])->name('reports.store');
    Route::get('/reports/view', [ReportsController::class, 'show'])->name('reports.show');
    Route::get('/reports/pdf', [ReportsController::class, 'pdf'])->name('reports.pdf');
    Route::get('/groups', [GroupsController::class, 'index'])->name('groups.index');
    Route::post('/groups', [GroupsController::class, 'update'])->name('groups.update');
    Route::get('/groups/invite', [GroupInviteController::class, 'show'])->name('groups.invite');
    Route::get('/campaigns', [CampaignsController::class, 'index'])->name('campaigns.index');
    Route::post('/campaigns', [CampaignsController::class, 'update'])->name('campaigns.update');
    Route::get('/automations', [AutomationsController::class, 'index'])->name('automations.index');
    Route::post('/automations', [AutomationsController::class, 'update'])->name('automations.update');
    Route::get('/automation', [AutomationController::class, 'show'])->name('automations.show');
    Route::post('/automation', [AutomationController::class, 'update'])->name('automations.act');
    // Chamadas do editor de automações: os caminhos são os do original, que o JavaScript do editor usa diretamente.
    Route::prefix('/api')->name('automations.api.')->group(function (): void {
        Route::post('/automation-draft.php', [AutomationApiController::class, 'draft'])->name('draft');
        Route::post('/automation-status.php', [AutomationApiController::class, 'status'])->name('status');
        Route::post('/automation-node-run.php', [AutomationApiController::class, 'nodeRun'])->name('node-run');
        Route::post('/automation-execution-start.php', [AutomationApiController::class, 'executionStart'])->name('execution-start');
        Route::post('/automation-execution-cancel.php', [AutomationApiController::class, 'executionCancel'])->name('execution-cancel');
        Route::post('/automation-execution-retry.php', [AutomationApiController::class, 'executionRetry'])->name('execution-retry');
        Route::get('/automation-execution.php', [AutomationApiController::class, 'execution'])->name('execution');
        Route::get('/automation-execution-stream.php', [AutomationApiController::class, 'executionStream'])->name('execution-stream');
        Route::match(['GET', 'POST'], '/automation-webhook-test.php', [AutomationApiController::class, 'webhookTest'])->name('webhook-test');
        Route::get('/automation-binary.php', [AutomationApiController::class, 'binary'])->name('binary');
    });
    Route::get('/campaign', [CampaignController::class, 'show'])->name('campaigns.show');
    Route::get('/campaign/engagement', [CampaignController::class, 'engagement'])->name('campaigns.engagement-page');
    Route::post('/campaign', [CampaignController::class, 'update'])->name('campaigns.act');
    Route::get('/campaigns/image', [CampaignMediaController::class, 'campaignImage'])->name('campaigns.image');
    Route::prefix('/campaigns')->name('campaigns.')->group(function (): void {
        Route::get('/community-image', [CampaignMediaController::class, 'communityImage'])->name('community-image');
        Route::get('/community-instance-image', [CampaignMediaController::class, 'communityInstanceImage'])->name('community-instance-image');
        Route::get('/broadcast-media', [CampaignMediaController::class, 'broadcastMedia'])->name('broadcast-media');
        Route::get('/broadcast-audio', [CampaignMediaController::class, 'broadcastAudio'])->name('broadcast-audio');
        Route::get('/evasion', [CampaignDataController::class, 'evasion'])->name('evasion');
        Route::get('/live-metrics', [CampaignDataController::class, 'liveMetrics'])->name('live-metrics');
        Route::get('/link-availability', [CampaignDataController::class, 'linkAvailability'])->name('link-availability');
        Route::get('/community-members', [CampaignDataController::class, 'communityMembers'])->name('community-members');
        Route::get('/polls', [CampaignDataController::class, 'polls'])->name('polls');
        Route::get('/poll', [CampaignDataController::class, 'poll'])->name('poll');
        Route::get('/poll-export', CampaignPollExportController::class)->name('poll-export');
        Route::get('/broadcasts', [CampaignDataController::class, 'broadcasts'])->name('broadcasts');
        Route::get('/broadcast', [CampaignBroadcastController::class, 'show'])->name('broadcast');
        Route::post('/broadcast', [CampaignBroadcastController::class, 'update'])->name('broadcast.update');
        Route::get('/operation-progress', [CampaignDataController::class, 'operationProgress'])->name('operation-progress');
        Route::get('/engagement', [CampaignEngagementController::class, 'index'])->name('engagement');
        Route::post('/engagement', [CampaignEngagementController::class, 'tag'])->name('engagement.tag');
        Route::get('/engagement-export', [CampaignEngagementController::class, 'export'])->name('engagement-export');
        Route::get('/available-groups', [CampaignTargetsController::class, 'availableGroups'])->name('available-groups');
        Route::get('/available-communities', [CampaignTargetsController::class, 'availableCommunities'])->name('available-communities');
        Route::get('/community-invite', [CampaignTargetsController::class, 'communityInvite'])->name('community-invite');
    });
    Route::middleware('grupizo.full-access')->group(function (): void {
        Route::get('/blacklist', [BlacklistController::class, 'index'])->name('blacklist.index');
        Route::post('/blacklist', [BlacklistController::class, 'update'])->name('blacklist.update');
    });
    Route::get('/settings', static fn (): RedirectResponse => redirect()->to(route('settings.account'), 303))->name('settings.index');
    Route::get('/settings/account', [AccountSettingsController::class, 'show'])->name('settings.account');
    Route::post('/settings/account', [AccountSettingsController::class, 'update'])->name('settings.account.update');
    Route::get('/settings/profile-image', [ProfileImageController::class, 'show'])->name('settings.profile-image');

    Route::get('/settings/security', [SecuritySettingsController::class, 'show'])->name('settings.security');
    Route::post('/settings/security', [SecuritySettingsController::class, 'update'])->name('settings.security.update');

    Route::get('/settings/integrations', [IntegrationsSettingsController::class, 'show'])->name('settings.integrations');
    // GOOGLE_REDIRECT_URI aponta para o callback no endereço antigo, registrado no console do Google.
    Route::get('/integrations/google/connect.php', [GoogleOAuthController::class, 'connect'])->name('integrations.google.connect');
    Route::get('/integrations/google/callback.php', [GoogleOAuthController::class, 'callback'])->name('integrations.google.callback');
    Route::get('/settings/company-logo', [CompanyLogoController::class, 'show'])->name('settings.company-logo');
    Route::get('/settings/mcp', [McpSettingsController::class, 'show'])->name('settings.mcp');
    // O endereço é o que McpApprovals::request envia ao aplicativo de IA.
    Route::get('/mcp-approval.php', [McpApprovalController::class, 'show'])->name('mcp.approval');
    Route::post('/mcp-approval.php', [McpApprovalController::class, 'update'])->name('mcp.approval.update');
    Route::post('/settings/mcp', [McpSettingsController::class, 'update'])->name('settings.mcp.update');

    Route::middleware('grupizo.owner')->group(function (): void {
        Route::get('/settings/company', [CompanySettingsController::class, 'show'])->name('settings.company');
        Route::post('/settings/company', [CompanySettingsController::class, 'update'])->name('settings.company.update');
        Route::get('/settings/team', [TeamSettingsController::class, 'show'])->name('settings.team');
        Route::post('/settings/team', [TeamSettingsController::class, 'update'])->name('settings.team.update');
        Route::get('/settings/domains', [DomainsSettingsController::class, 'show'])->name('settings.domains');
        Route::post('/settings/domains', [DomainsSettingsController::class, 'update'])->name('settings.domains.update');
    });

    Route::middleware('grupizo.admin')->group(function (): void {
        Route::get('/settings/installation', [InstallationSettingsController::class, 'show'])->name('settings.installation');
        Route::post('/settings/installation', [InstallationSettingsController::class, 'update'])->name('settings.installation.update');
        Route::get('/settings/workers', [WorkersSettingsController::class, 'show'])->name('settings.workers');
        Route::post('/settings/workers', [WorkersSettingsController::class, 'update'])->name('settings.workers.update');
        Route::get('/settings/workers/status', [WorkersSettingsController::class, 'status'])->name('settings.workers.status');
    });
});

// Link público de campanha (antes public/join.php): aberto por milhares de visitantes, sem sessão. O slug fica por
// último para que nenhuma rota do painel seja tomada por ele; nomes reservados ficam em CampaignSmartLinkRepository.
Route::withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])->group(function (): void {
    // Healthcheck do compose da VPS e do instalador (antes public/health.php).
    Route::get('/health.php', HealthController::class)->name('health');
    // Servidor MCP e OAuth para clientes de IA (antes public/mcp.php e public/oauth/*), sem sessão.
    Route::any('/mcp/{suffix?}', [McpServerController::class, 'server'])->where('suffix', '[a-z0-9-]{1,32}')->name('mcp.server');
    Route::get('/.well-known/oauth-authorization-server', [McpServerController::class, 'metadata'])->defaults('type', 'authorization')->name('mcp.metadata.authorization');
    Route::get('/.well-known/oauth-protected-resource/{path?}', [McpServerController::class, 'metadata'])
        ->where('path', 'mcp(?:/[a-z0-9-]{1,32})?')->defaults('type', 'resource')->name('mcp.metadata.resource');
    Route::get('/oauth/metadata.php', [McpServerController::class, 'metadata'])->name('mcp.metadata');
    Route::post('/oauth/token.php', [McpServerController::class, 'token'])->name('mcp.token');
    Route::any('/mcp-report-pdf.php', [McpServerController::class, 'reportPdf'])->name('mcp.report-pdf');
    Route::get('/join', [CampaignJoinController::class, 'token'])->name('campaigns.join');
    Route::get('/{slug}', [CampaignJoinController::class, 'slug'])
        ->where('slug', '[A-Za-z0-9](?:[A-Za-z0-9-]{0,62}[A-Za-z0-9])?')
        ->name('campaigns.join-slug');
});
