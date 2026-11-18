<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Domain\Clients\ClientContext;
use App\Domain\I18n\LocaleResolver;
use App\Domain\Reports\ReportPdfService;
use App\Domain\Reports\ReportRenderer;
use App\Domain\Reports\ReportRepository;
use App\Domain\Reports\ReportService;
use App\Domain\Security\AuditLogger;
use App\Domain\Security\PasswordPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use DateTimeImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Relatórios de performance (antes public/reports.php, report.php, report-pdf.php e report-print.php): biblioteca do
 * cliente ativo, geração, visualização fiel, download em PDF e a página assinada que o WeasyPrint converte.
 */
final class ReportsController extends Controller
{
    private const SECTIONS = ['summary', 'analysis', 'growth', 'communities', 'contacts', 'broadcasts', 'health', 'incidents', 'insights'];

    public function __construct(
        private readonly ReportRepository $reports,
        private readonly ReportService $service,
    ) {
    }

    public function index(Request $request, ClientContext $clientContext): View|RedirectResponse
    {
        $userId = $this->userId($request);
        $client = $clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('dashboard');
        }

        $campaigns = $this->reports->campaignsForClientOwned($client['id'], $userId);
        $reports = $this->reports->allForClientOwned($client['id'], $userId);
        $currentMonth = (new DateTimeImmutable('first day of this month 00:00:00'))->format('Y-m-d H:i:s');
        $preset = filter_var($request->query('campaign'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $campaignPreset = is_int($preset) && in_array($preset, array_column($campaigns, 'id'), true) ? $preset : null;

        $sectionLabels = [];
        foreach (self::SECTIONS as $section) {
            $sectionLabels[$section] = [__('reports.sections.' . $section . '.label'), __('reports.sections.' . $section . '.description')];
        }

        return view('reports.index', [
            'client' => $client,
            'campaigns' => $campaigns,
            'reports' => $reports,
            'completedCount' => count(array_filter($reports, static fn (array $report): bool => $report['status'] === 'completed')),
            'monthCount' => count(array_filter($reports, static fn (array $report): bool => (string) $report['created_at'] >= $currentMonth)),
            'campaignPreset' => $campaignPreset,
            'autoOpen' => $request->query('new') === '1' || $campaignPreset !== null,
            'sectionLabels' => $sectionLabels,
        ]);
    }

    public function store(Request $request, ClientContext $clientContext, PasswordPolicy $passwords, AuditLogger $audit): RedirectResponse
    {
        $userId = $this->userId($request);
        $client = $clientContext->current($userId, $request);
        if ($client === null) {
            return redirect()->route('dashboard');
        }

        try {
            if ($this->text($request, 'action') !== 'generate') {
                throw new LogicException(__('reports.feedback.invalid_action'));
            }
            $campaignValue = $this->text($request, 'campaign_id');
            $campaignId = ctype_digit($campaignValue) && (int) $campaignValue > 0 ? (int) $campaignValue : null;
            if ($campaignId === null) {
                throw new LogicException(__('reports.feedback.select_campaign'));
            }
            $period = ReportService::resolvePeriod(
                $this->text($request, 'period', 'last_30_days'),
                is_string($request->input('period_start')) ? $request->input('period_start') : null,
                is_string($request->input('period_end')) ? $request->input('period_end') : null,
            );
            $title = trim($this->text($request, 'title'));
            if ($title === '') {
                $title = __('reports.default_title', ['month' => (new DateTimeImmutable($period['end']))->format('m/Y')]);
            }
            $titleLength = $passwords->stringLength($title);
            if ($titleLength < 3 || $titleLength > 160 || preg_match('/[\p{C}]/u', $title) === 1) {
                throw new LogicException(__('reports.feedback.invalid_title'));
            }
            $sections = $request->input('sections', []);
            $sections = is_array($sections) ? array_values(array_filter($sections, 'is_string')) : [];

            $reportId = $this->reports->create($userId, $client['id'], $campaignId, $title, $period['start'], $period['end'], $sections);
            try {
                $report = $this->reports->findOwned($reportId, $userId);
                if ($report === null) {
                    throw new RuntimeException(__('reports.feedback.new_report_missing'));
                }
                $this->service->generate($report);
                $this->reports->markCompleted($reportId, $userId);
            } catch (Throwable $exception) {
                $this->reports->markFailed($reportId, $userId, $exception->getMessage());

                throw $exception;
            }
            $audit->record('performance_report_generated', $userId, [
                'report_id' => $reportId, 'client_id' => $client['id'], 'campaign_id' => $campaignId,
            ], $request);

            return redirect()->route('reports.show', ['report' => $reportId]);
        } catch (LogicException $exception) {
            return redirect()->route('reports.index')->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('Falha ao gerar relatório de performance.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return redirect()->route('reports.index')->with('error', __('reports.feedback.generation_failed'));
        }
    }

    public function show(Request $request, ReportRenderer $renderer): View|RedirectResponse|Response
    {
        $report = $this->ownedReport($request);
        if ($report === null) {
            return response(__('reports.view.not_found'), 404);
        }
        if ((string) $report['status'] !== 'completed') {
            return redirect()->route('reports.index')->with('error', __('reports.view.not_available'));
        }
        try {
            $data = $this->service->generate($report);
        } catch (Throwable $exception) {
            Log::error('Falha ao visualizar relatório.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return redirect()->route('reports.index')->with('error', __('reports.view.load_failed'));
        }

        return view('reports.show', ['report' => $report, 'document' => $renderer->renderDocument($data)]);
    }

    public function pdf(Request $request, ReportPdfService $pdfService): BinaryFileResponse|RedirectResponse|Response
    {
        $report = $this->ownedReport($request);
        if ($report === null || (string) $report['status'] !== 'completed') {
            return response(__('reports.view.not_found'), 404);
        }
        // A geração do PDF demora; a sessão é gravada antes para não travar as outras abas do usuário.
        $request->session()->save();
        try {
            $path = $pdfService->render($report);
        } catch (Throwable $exception) {
            Log::error('Falha ao gerar PDF de relatório.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return redirect()->route('reports.show', ['report' => (int) $report['id']])->with('error', __('reports.view.pdf_failed'));
        }

        return response()->download($path, ReportPdfService::downloadFilename($report), [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'no-store, private',
        ])->deleteFileAfterSend();
    }

    /** Página sem login, só com assinatura válida e curta: é o que o WeasyPrint abre para montar o PDF. */
    public function print(Request $request, ReportPdfService $pdfService, ReportRenderer $renderer): Response
    {
        $reportId = filter_var($request->query('report'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $expires = filter_var($request->query('expires'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $signature = is_string($request->query('signature')) ? $request->query('signature') : '';
        $locale = is_string($request->query('locale')) ? $request->query('locale') : 'pt-BR';
        if (!is_int($reportId) || !is_int($expires) || !$pdfService->verifyRenderToken($reportId, $expires, $signature, $locale)) {
            return response(__('reports.view.access_expired'), 403);
        }
        App::setLocale(LocaleResolver::toAppLocale($locale));
        $report = $this->reports->findForSignedRender($reportId);
        if ($report === null) {
            return response(__('reports.view.not_found'), 404);
        }
        try {
            $data = $this->service->generate($report);
        } catch (Throwable $exception) {
            Log::error('Falha na renderização assinada do relatório.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return response(__('reports.view.report_unavailable'), 500);
        }

        return response($renderer->renderStandalone($data), 200, ['Cache-Control' => 'no-store, private']);
    }

    /** @return array<string, mixed>|null */
    private function ownedReport(Request $request): ?array
    {
        $reportId = filter_var($request->query('report'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($reportId) ? $this->reports->findOwned($reportId, $this->userId($request)) : null;
    }

    private function text(Request $request, string $field, string $default = ''): string
    {
        $value = $request->input($field, $default);

        return is_string($value) ? $value : $default;
    }

    private function userId(Request $request): int
    {
        $user = $request->user();

        return $user instanceof User ? (int) $user->id : 0;
    }
}
