<?php

declare(strict_types=1);

namespace App\Http\Controllers\Campaigns;

use App\Domain\Campaigns\CampaignRepository;
use App\Domain\Exports\SpreadsheetExport;
use App\Http\Controllers\Campaigns\Concerns\ReadsCampaignRequest;
use App\Http\Controllers\Controller;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Respostas de uma enquete em CSV ou XLS (antes public/campaign-poll-export.php).
 */
final class CampaignPollExportController extends Controller
{
    use ReadsCampaignRequest;

    public function __invoke(Request $request, CampaignRepository $campaigns, SpreadsheetExport $export): Response
    {
        $campaignId = $this->positiveQuery($request, 'campaign');
        $pollId = $this->positiveQuery($request, 'poll');
        $userId = $this->userId($request);
        $poll = $campaignId !== null && $pollId !== null ? $campaigns->pollDetailsForUser($pollId, $campaignId, $userId) : false;
        $rows = is_array($poll) && $campaignId !== null && $pollId !== null ? $campaigns->pollResponsesForExport($pollId, $campaignId, $userId) : false;
        if (!is_array($poll) || !is_array($rows)) {
            abort(404, __('campaigns.exports.poll.not_found'));
        }

        $columns = [
            __('campaigns.detail.interaction.participant'), __('settings.common.phone'), __('campaigns.structure.community'),
            __('campaigns.exports.poll.answers'), __('campaigns.exports.poll.answered_at'),
        ];
        $exportRows = array_values(array_map(static function (array $row): array {
            $name = trim((string) (($row['contact_name'] ?? null) ?: ($row['participant_name'] ?? null) ?: __('campaigns.detail.interaction.participant')));
            $answers = is_array($row['selected_options'] ?? null) ? implode(' | ', $row['selected_options']) : '';
            try {
                $answeredAt = \App\Support\LocaleFormat::dateTime(
                    new DateTimeImmutable((string) ($row['voted_at'] ?? '')),
                    true,
                    null,
                    'America/Sao_Paulo',
                );
            } catch (Throwable) {
                $answeredAt = (string) ($row['voted_at'] ?? '');
            }

            return [$name, trim((string) ($row['participant_phone'] ?? '')), (string) ($row['community_name'] ?? ''), $answers, $answeredAt];
        }, $rows));
        $format = SpreadsheetExport::format($request->query('format'));

        return $export->download(
            $format,
            'respostas-enquete-' . $pollId . '-' . gmdate('Y-m-d') . '.' . $format,
            __('campaigns.exports.poll.title'),
            $columns,
            $exportRows,
            (string) $poll['message_text'],
        );
    }
}
