<?php

declare(strict_types=1);

namespace App\Http\Controllers\Campaigns;

use App\Domain\Campaigns\CampaignEngagementRepository;
use App\Domain\Exports\SpreadsheetExport;
use App\Http\Controllers\Campaigns\Concerns\ReadsCampaignRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Central de engajamento da campanha: lista paginada por classificação, aplicação de tag aos participantes
 * escolhidos (antes public/api/campaign-engagement.php) e exportação em CSV ou XLS
 * (antes public/campaign-engagement-export.php).
 */
final class CampaignEngagementController extends Controller
{
    use ReadsCampaignRequest;

    private const HEADERS = ['Cache-Control' => 'private, no-store, max-age=0', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(private readonly CampaignEngagementRepository $engagement)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        if ($campaignId === null) {
            return $this->json(['error' => 'validation_failed', 'message' => __('campaigns.errors.not_found')], 422);
        }
        $result = $this->engagement->forUser(
            $campaignId,
            $this->userId($request),
            $this->positiveQuery($request, 'community'),
            $this->classification($request),
            $this->positiveQuery($request, 'page') ?? 1,
            25,
        );

        return is_array($result) ? $this->json($result) : $this->json(['error' => 'not_found'], 404);
    }

    public function tag(Request $request): JsonResponse
    {
        $campaignId = filter_var($request->query('campaign') ?? $request->input('campaign'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        try {
            if (!is_int($campaignId)) {
                throw new LogicException(__('campaigns.errors.not_found'));
            }
            $tagId = filter_var($request->input('tag_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($tagId)) {
                throw new LogicException(__('campaigns.client_api.select_tag'));
            }
            $memberIds = $request->input('member_ids');
            $count = $this->engagement->applyTag($campaignId, $this->userId($request), is_array($memberIds) ? array_values($memberIds) : [], $tagId);

            return $this->json(['tagged' => $count]);
        } catch (LogicException $exception) {
            return $this->json(['error' => 'validation_failed', 'message' => $exception->getMessage()], 422);
        } catch (Throwable $exception) {
            Log::error('Falha na central de engajamento.', ['exception' => $exception::class, 'message' => $exception->getMessage()]);

            return $this->json(['error' => 'request_failed', 'message' => __('settings.common.action_failed')], 500);
        }
    }

    public function export(Request $request, SpreadsheetExport $export): Response
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        $rows = $campaignId !== null
            ? $this->engagement->exportForUser($campaignId, $this->userId($request), $this->positiveQuery($request, 'community'), $this->classification($request))
            : false;
        if (!is_array($rows)) {
            abort(404, __('campaigns.errors.not_found'));
        }
        $labels = ['high' => __('campaigns.detail.interaction.high'), 'medium' => __('campaigns.detail.interaction.medio'), 'low' => __('campaigns.detail.interaction.low')];
        $columns = [
            __('common.name'), __('campaigns.exports.engagement.number'), __('campaigns.structure.community'), __('campaigns.exports.engagement.subgroup'),
            __('campaigns.exports.engagement.read_rate'), __('campaigns.detail.interface.reacoes'), __('campaigns.exports.engagement.polls'),
            __('campaigns.exports.engagement.score'), __('campaigns.detail.interface.classificacao'),
        ];
        $exportRows = array_values(array_map(static function (array $row) use ($labels): array {
            $readRate = (int) ($row['read_opportunities'] ?? 0) > 0 ? round(100 * (int) $row['read_count'] / (int) $row['read_opportunities'], 2) : 0;

            return [
                (string) (($row['contact_name'] ?? null) ?: ($row['participant_name'] ?? null) ?: __('campaigns.detail.interaction.participant')),
                (string) ($row['participant_phone'] ?? ''), (string) ($row['community_name'] ?? ''), (string) ($row['subgroup_name'] ?? ''),
                \App\Support\LocaleFormat::percent($readRate, 2), (int) ($row['reaction_count'] ?? 0), (int) ($row['poll_response_count'] ?? 0),
                \App\Support\LocaleFormat::percent((float) ($row['engagement_score'] ?? 0), 2),
                $labels[(string) ($row['engagement_classification'] ?? '')] ?? __('campaigns.detail.interaction.low'),
            ];
        }, $rows));
        $format = SpreadsheetExport::format($request->query('format'));

        return $export->download($format, 'engajamento-campanha-' . $campaignId . '-' . gmdate('Y-m-d') . '.' . $format, __('campaigns.exports.engagement.title'), $columns, $exportRows);
    }

    private function classification(Request $request): ?string
    {
        $classification = $request->query('classification');

        return is_string($classification) ? $classification : null;
    }

    /** @param array<mixed> $body */
    private function json(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, self::HEADERS, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
